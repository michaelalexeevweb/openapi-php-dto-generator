<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The console command and `generateFromFile()` write the same files. The command generates each
 * document on a copy of itself, and the schema classifier's resolver stayed bound to the original —
 * an empty registry — so on the CLI a `$ref` to a `type: [object, null]` component read as not
 * nullable: `array<Pebble>` where the API wrote `array<?Pebble>`, in every mode.
 */
final class CliApiParityTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = (string)realpath(sys_get_temp_dir()) . '/opg-cli-api-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0o755, true);
        file_put_contents($this->directory . '/jars.json', (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Jars', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Pebble' => [
                        'type' => ['object', 'null'],
                        'properties' => ['size' => ['type' => 'integer']],
                    ],
                    'Jar' => [
                        'type' => 'object',
                        'required' => ['lid'],
                        'properties' => [
                            'pebbles' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Pebble']],
                            'lid' => ['$ref' => '#/components/schemas/Pebble'],
                        ],
                    ],
                ],
            ],
        ]));
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->directory);
    }

    #[DataProvider('modeProvider')]
    public function testTheConsoleCommandWritesWhatTheApiWrites(string $mode): void
    {
        (new GenerateDtoCommand())->generateFromFile(
            filePath: $this->directory . '/jars.json',
            outputDirectory: $this->directory . '/api',
            namespace: 'Jars',
            mode: $mode,
        );
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $this->directory . '/jars.json',
            '--directory' => $this->directory . '/cli',
            '--namespace' => 'Jars',
            '--mode' => $mode,
        ]);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $api = $this->filesUnder($this->directory . '/api');
        $this->assertNotSame([], $api);
        $this->assertStringContainsString('?Pebble', $api['Jar.php'] ?? '', 'the API reads the nullable component');
        $this->assertSame($api, $this->filesUnder($this->directory . '/cli'));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function modeProvider(): iterable
    {
        foreach (['runtime', 'symfony', 'laravel', 'laravel-data', 'yii3'] as $mode) {
            yield $mode => [$mode];
        }
    }

    /**
     * @return array<string, string> relative path => contents
     */
    private function filesUnder(string $root): array
    {
        $files = [];
        $pending = [''];
        while ($pending !== []) {
            $relative = array_pop($pending);
            foreach (scandir($root . $relative) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $relative === '' ? $entry : $relative . '/' . $entry;
                if (is_dir($root . '/' . $path)) {
                    $pending[] = '/' . $path;

                    continue;
                }
                $files[ltrim($path, '/')] = (string)file_get_contents($root . '/' . $path);
            }
        }
        ksort($files);

        return $files;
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
