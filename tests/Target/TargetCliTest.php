<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Target;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * `--mode` / `--php` through the console command. A deprecated property keeps the
 * `@deprecated` docblock tag alone on every target: a request DTO's deprecated input is still read by
 * the server, and an attribute would warn it for doing so.
 */
final class TargetCliTest extends TestCase
{
    private const array SPEC = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Gadgets', 'version' => '1.0.0'],
        'paths' => [],
        'components' => ['schemas' => [
            'Gadget' => [
                'type' => 'object',
                'required' => ['name'],
                'properties' => [
                    'name' => ['type' => 'string'],
                    'tint' => ['type' => 'string', 'deprecated' => true],
                    'glow' => ['type' => 'integer', 'nullable' => true, 'deprecated' => true],
                ],
            ],
        ]],
    ];

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/target-cli-test-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0o755, true);
        file_put_contents($this->directory . '/gadgets.yaml', Yaml::dump(self::SPEC, 8));
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->directory);
    }

    public function testTheRemovedAttributesOptionFailsWithAPointerToMode(): void
    {
        $tester = $this->generate(['--attributes' => 'symfony']);

        $this->assertSame(1, $tester->getStatusCode());
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString('--attributes was removed in 3.0: use --mode', $display);
        $this->assertStringContainsString('UPGRADE-3.0.md', $display);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('renamedOptions')]
    public function testARenamedOptionFailsWithAPointerToItsNewName(array $options, string $message): void
    {
        $tester = $this->generate($options);

        $this->assertSame(1, $tester->getStatusCode());
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString($message, $display);
        $this->assertStringContainsString('UPGRADE-3.0.md', $display);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function renamedOptions(): iterable
    {
        $directory = 'Option --dto-generator-directory was renamed in 3.0: use --runtime-services-directory';
        yield 'directory without a value' => [['--dto-generator-directory' => null], $directory];
        yield 'directory with a value' => [['--dto-generator-directory' => 'Common'], $directory];
        yield 'namespace' => [
            ['--dto-generator-namespace' => 'Gadgets\Common'],
            'Option --dto-generator-namespace was renamed in 3.0: use --runtime-services-namespace',
        ];
    }

    public function testAnUnknownModeFails(): void
    {
        $tester = $this->generate(['--mode' => 'banana']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('--mode must be one of', $tester->getDisplay());
    }

    public function testEveryPhpKeepsTheDocblockAlone(): void
    {
        foreach (['8.3', '8.4', '8.5'] as $php) {
            $tester = $this->generate(['--php' => $php]);

            $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
            $source = $this->generated();
            $this->assertStringNotContainsString('Deprecated]', $source, $php);
            $this->assertStringContainsString('@deprecated', $source, $php);
            $this->assertStringNotContainsString('WARNING', $tester->getDisplay(), $php);
        }
    }

    /**
     * Nothing is read from a composer.json: one beside the spec and the output asking for PHP 8.5 and
     * symfony/serializer 8.2 writes the same file as none at all.
     */
    public function testAComposerJsonBesideTheOutputChangesNothing(): void
    {
        $this->assertSame(0, $this->generate(['--mode' => 'symfony'])->getStatusCode());
        $withoutComposer = $this->generated();

        file_put_contents($this->directory . '/composer.json', '{"require": {"php": "^8.5", "symfony/serializer": "^8.2"}}');
        $tester = $this->generate(['--mode' => 'symfony']);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($withoutComposer, $this->generated());
        $this->assertStringNotContainsString('WARNING', $tester->getDisplay());
    }

    public function testTheRemovedComposerJsonOptionIsUnknown(): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('"--composer-json" option does not exist');
        $this->generate(['--composer-json' => $this->directory . '/composer.json']);
    }

    public function testAnInvalidVersionFails(): void
    {
        foreach (['--mode' => 'symfony:latest', '--php' => '8.x'] as $option => $value) {
            $tester = $this->generate([$option => $value]);

            $this->assertSame(1, $tester->getStatusCode(), $option);
            $this->assertStringContainsString('is not a major or major.minor number', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()), $option);
        }
    }

    public function testAVersionBelowTheSupportedFloorFails(): void
    {
        $cases = [
            ['--php' => '8.2'],
            ['--mode' => 'symfony:7.1'],
            ['--mode' => 'laravel:10'],
            ['--mode' => 'laravel-data:3'],
        ];
        foreach ($cases as $options) {
            $tester = $this->generate($options);
            $label = (string)json_encode($options);

            $this->assertSame(1, $tester->getStatusCode(), $label);
            $this->assertStringContainsString('is below the oldest', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()), $label);
            $this->assertFileDoesNotExist($this->directory . '/out/Gadget.php', $label);
        }
    }

    public function testThePhpFloorAndAboveGenerate(): void
    {
        foreach (['8.3', '8.4'] as $php) {
            $tester = $this->generate(['--php' => $php]);

            $this->assertSame(0, $tester->getStatusCode(), $php);
            $this->assertFileExists($this->directory . '/out/Gadget.php', $php);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function generate(array $options): CommandTester
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $this->directory . '/gadgets.yaml',
            '--directory' => $this->directory . '/out',
            '--namespace' => 'Gadgets',
            ...$options,
        ]);

        return $tester;
    }

    private function generated(): string
    {
        return (string)file_get_contents($this->directory . '/out/Gadget.php');
    }

    private function deleteRecursively(string $path): void
    {
        if (is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->deleteRecursively($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
