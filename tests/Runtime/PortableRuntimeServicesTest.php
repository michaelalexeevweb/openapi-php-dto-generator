<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `--runtime-services-directory` is the way to drop the generator from an application's dependencies:
 * the DTOs and the services they use are then the application's own files. That holds only if nothing
 * generated or copied still reaches into this package. The demo corpus is generated in runtime mode with
 * the services copied beside it, and a request is deserialized in a fresh PHP process that autoloads the
 * generated files and the vendor packages — but not this package's `src/`.
 */
final class PortableRuntimeServicesTest extends TestCase
{
    private const string SPEC = __DIR__ . '/../../OpenApiExamples/example-3.0.yaml';
    private const string CHILD = __DIR__ . '/../fixtures/portable-runtime.php';
    private const string PACKAGE_NAMESPACE = 'OpenapiPhpDtoGenerator\\';

    private string $root;

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-portable-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testTheCopiedRuntimeDeserializesWithoutTheGenerator(): void
    {
        $command = new CommandTester(new GenerateDtoCommand());
        $exitCode = $command->execute([
            '--file' => (string)realpath(self::SPEC),
            '--directory' => $this->root . '/Dto',
            '--namespace' => 'Portable\Dto',
            '--mode' => 'runtime',
            '--runtime-services-directory' => $this->root . '/Services',
            '--runtime-services-namespace' => 'Portable\Services',
        ]);
        $this->assertSame(0, $exitCode, $command->getDisplay());
        $this->assertFileExists($this->root . '/Services/DtoDeserializer.php');

        $naming = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php' && str_contains((string)file_get_contents($file->getPathname()), self::PACKAGE_NAMESPACE)) {
                $naming[] = substr($file->getPathname(), strlen($this->root) + 1);
            }
        }
        $this->assertSame([], $naming, 'generated or copied files that still name this package\'s namespace');

        $process = proc_open(
            command: [PHP_BINARY, self::CHILD, $this->root, dirname(__DIR__, 2) . '/vendor'],
            descriptor_spec: [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            pipes: $pipes,
        );
        $this->assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $output . $errors);

        /** @var array{answers: array<string, array{0: string, 1: string, 2: mixed}>, asked: list<string>, loaded: list<string>} $result */
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([], $result['asked'], 'classes of this package the copied runtime asked for');
        $this->assertSame([], $result['loaded']);
        $this->assertSame(
            ['accepted', 'Portable\Dto\TestPostRequest', ['id' => 1, 'name' => 'gear', 'code' => 42]],
            $result['answers']['valid'],
        );
        [$verdict, $refusal, $message] = $result['answers']['invalid'];
        $this->assertSame('refused', $verdict);
        $this->assertStringStartsWith('Portable\Services\\', $refusal, 'the refusal is the copied runtime\'s own exception');
        $this->assertIsString($message);
        $this->assertStringContainsString('code', $message);
    }

    /**
     * The services copied into the DTO directory beside a schema named like one of them in another case: a
     * filesystem that ignores case keeps one of `Dtodeserializer.php` and `DtoDeserializer.php`, and the run
     * reported success with the class gone. Refused before anything is written, on every filesystem — the
     * paths are told apart by their letters, not by what this one does with them.
     */
    public function testAClassNamedLikeACopiedServiceInAnotherCaseIsRefused(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                'dtodeserializer' => ['type' => 'object', 'properties' => ['e' => ['type' => 'integer']]],
                'Gadget' => ['type' => 'object', 'properties' => ['w' => ['$ref' => '#/components/schemas/dtodeserializer']]],
            ]],
        ];
        $command = new CommandTester(new GenerateDtoCommand());
        file_put_contents($this->root . '/api.json', (string)json_encode($openApi));
        $exitCode = $command->execute([
            '--file' => $this->root . '/api.json',
            '--directory' => $this->root . '/Dto',
            '--namespace' => 'Portable\Dto',
            '--mode' => 'runtime',
            '--runtime-services-directory' => $this->root . '/Dto',
            '--runtime-services-namespace' => 'Portable\Dto',
        ]);
        $this->assertNotSame(0, $exitCode);
        $this->assertStringContainsString('differ only in letter case', (string)preg_replace('/\s+/', ' ', $command->getDisplay()));
        $this->assertDirectoryDoesNotExist($this->root . '/Dto');

        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: $openApi,
                outputDirectory: $this->root . '/Api',
                namespace: 'Portable\Api',
                runtimeServicesDirectory: $this->root . '/Api',
            );
            $this->fail('generated');
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString('Dtodeserializer.php and ', $refusal->getMessage());
            $this->assertStringContainsString('DtoDeserializer.php differ only in letter case', $refusal->getMessage());
        }
        $this->assertDirectoryDoesNotExist($this->root . '/Api');
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
