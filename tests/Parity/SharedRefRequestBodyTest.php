<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Illuminate\Foundation\Http\FormRequest;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * A request body that `$ref`s a class of ANOTHER document (`--ref`): `main.json` posts `ext.json`'s `Dog`,
 * which `ext.json`'s own operation posts too. The referring run did not read `Dog` as a payload — no
 * `DogFormRequest`, no `#[FromBody]`, no root-array check, no media-type mark — while the owning run did,
 * so the shared `Ext/Dog.php` was whatever the last run wrote, and the referring operation had no request
 * class when its run came last.
 *
 * A class of a shared place now reads as a payload by its OWN document's operations, in both runs: the
 * referring run writes it — and its FormRequest — exactly as the owning run does, and the referring
 * operation uses that class. A body whose class its own document never receives as a body is reported.
 */
final class SharedRefRequestBodyTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-shared-ref-bodies';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    public function testBothRunOrdersWriteTheSameSharedFiles(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $namespace = 'SharedBodies' . substr(md5('files ' . $mode->value), 0, 10);
            $root = $this->documents($namespace);
            foreach (['main first' => ['main', 'ext'], 'ext first' => ['ext', 'main']] as $order => $runs) {
                $directory = $root . '/' . str_replace(' ', '-', $order);
                foreach ($runs as $document) {
                    $this->runDocument(root: $root, document: $document, directory: $directory, namespace: $namespace, mode: $mode->value);
                }
            }

            $byMainFirst = $this->filesOf($root . '/main-first/Ext');
            $this->assertArrayHasKey('Dog.php', $byMainFirst, $mode->value);
            $this->assertSame($byMainFirst, $this->filesOf($root . '/ext-first/Ext'), $mode->value . ': the last run decides the shared files');
        }
    }

    /**
     * The referring run ALONE — the order in which it used to write the class last — gives its operation
     * a working request class: the shared `Dog` as its own document reads it.
     */
    public function testTheReferringOperationBuildsTheSharedClassThroughTheFramework(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $namespace = 'SharedBodies' . substr(md5('verdicts ' . $mode->value), 0, 10);
            $root = $this->documents($namespace);
            $directory = $root . '/out';
            $this->runDocument(root: $root, document: 'main', directory: $directory, namespace: $namespace, mode: $mode->value);
            $this->registerGeneratedAutoloader(namespace: $namespace . '\Main', target: $directory . '/Main');
            $this->registerGeneratedAutoloader(namespace: $namespace . '\Ext', target: $directory . '/Ext');
            if ($mode === GenerationMode::LaravelData) {
                LaravelDataContainer::boot();
            }
            $dog = $namespace . '\Ext\Dog';

            $built = match ($mode) {
                GenerationMode::Laravel => $this->laravelFormRequestOutcome($dog . 'FormRequest', '{"name":"Rex","age":3}')->dto,
                GenerationMode::Yii3 => (new Yii3Container())->hydrateValidatedInput(class: $dog, payload: ['name' => 'Rex', 'age' => 3]),
                default => $this->payloadOutcome($mode, $dog, '{"name":"Rex","age":3}')->dto,
            };
            if ($mode !== GenerationMode::Runtime) {
                $this->assertInstanceOf($dog, $built, $mode->value);
                // laravel-data holds the property itself; every other mode reads it through a getter.
                $name = method_exists($built, 'getName') ? $built->getName() : $built->name;
                $this->assertSame('Rex', $name, $mode->value . ': built from the body');
            }

            $refused = match ($mode) {
                GenerationMode::Laravel => fn(string $json): bool => !$this->laravelFormRequestOutcome($dog . 'FormRequest', $json)->isAccepted(),
                GenerationMode::Yii3 => static fn(string $json): bool => !(new Yii3Container())->hydrateValidated($dog, (array)json_decode($json, true))->isValid(),
                default => fn(string $json): bool => !$this->payloadOutcome($mode, $dog, $json)->isAccepted(),
            };
            $this->assertFalse($refused('{"name":"Rex","age":3}'), $mode->value);
            $this->assertTrue($refused('{"name":"R"}'), $mode->value . ': minLength');
            if (in_array($mode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)) {
                $this->assertTrue($refused('[{"name":"Rex"}]'), $mode->value . ': the body is an object, not a list');
            }
        }

        // runtime: the class is the JSON body its own document declares, so a form post is refused.
        $namespace = 'SharedBodies' . substr(md5('verdicts runtime'), 0, 10);
        $form = Request::create(
            uri: '/',
            method: 'POST',
            parameters: ['name' => 'Rex'],
            server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be application/json');
        (new DtoDeserializer())->deserialize($form, $namespace . '\Ext\Dog');
    }

    /**
     * `Cat` is a class `ext.json`'s own operations never receive as a body: written as its document reads
     * it, it has no entry point for the referring operation, and the run says so.
     */
    public function testABodyItsOwnDocumentNeverReceivesIsReported(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $namespace = 'SharedBodies' . substr(md5('warning ' . $mode->value), 0, 10);
            $root = $this->documents($namespace);
            $display = $this->runDocument(root: $root, document: 'main', directory: $root . '/out', namespace: $namespace, mode: $mode->value);

            $this->assertStringContainsString('POST /api/test/cats', $display, $mode->value);
            $this->assertStringNotContainsString('POST /api/test/adoptions', $display, $mode->value);
        }
    }

    /**
     * `ext.json` posts `Dog` as JSON and declares `Cat`, which none of its operations receives; `main.json`,
     * which `--ref`s it, posts both. Returns the directory they are written in.
     */
    private function documents(string $namespace): string
    {
        $root = $this->outputDirectory . '/' . $namespace;
        mkdir($root . '/documents', 0o755, true);
        $body = static fn(string $ref): array => ['post' => [
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => $ref]]]],
            'responses' => ['204' => ['description' => 'OK']],
        ]];
        $document = static fn(array $paths, array $schemas): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1'],
            'paths' => $paths,
            'components' => ['schemas' => $schemas],
        ];
        $animal = ['type' => 'object', 'properties' => [
            'name' => ['type' => 'string', 'minLength' => 2],
            'age' => ['type' => 'integer'],
        ]];
        $documents = [
            'ext.json' => $document(
                paths: ['/api/test/dogs' => $body('#/components/schemas/Dog')],
                schemas: ['Dog' => $animal, 'Cat' => $animal],
            ),
            'main.json' => $document(
                paths: [
                    '/api/test/adoptions' => $body('ext.json#/components/schemas/Dog'),
                    '/api/test/cats' => $body('ext.json#/components/schemas/Cat'),
                ],
                schemas: ['Note' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]]],
            ),
        ];
        foreach ($documents as $fileName => $contents) {
            file_put_contents($root . '/documents/' . $fileName, json_encode($contents, JSON_THROW_ON_ERROR));
        }

        return $root;
    }

    private function runDocument(string $root, string $document, string $directory, string $namespace, string $mode): string
    {
        // A FormRequest extends a class of laravel/framework: the stub stands in for it where it is absent.
        if ($mode === 'laravel' && !class_exists(FormRequest::class)) {
            require_once dirname(__DIR__) . '/Laravel/Stub/form-request.php';
        }
        $options = [
            '--file' => $root . '/documents/' . $document . '.json',
            '--directory' => $directory . '/' . ucfirst($document),
            '--namespace' => $namespace . '\\' . ucfirst($document),
            '--mode' => $mode,
        ];
        if ($document === 'main') {
            $options['--ref'] = [$root . '/documents/ext.json=' . $directory . '/Ext=' . $namespace . '\Ext'];
        }
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        return $tester->getDisplay();
    }

    /**
     * @return array<string, string> file name => contents
     */
    private function filesOf(string $directory): array
    {
        $files = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if (str_ends_with($entry, '.php')) {
                $files[$entry] = (string)file_get_contents($directory . '/' . $entry);
            }
        }

        return $files;
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
