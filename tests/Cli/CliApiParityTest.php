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
        file_put_contents(filename: $this->directory . '/jars.json', data: (string)json_encode([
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
     * The warnings too: the document is prepared before the run begins, and what preparing it found —
     * a numeric keyword written as a string, a format no mode checks — was dropped with the run it was
     * recorded in, so the CLI printed none of what the API reported. Next to a warning of the run proper
     * (an unknown `jsonSchemaDialect`), both once each.
     */
    public function testTheConsoleCommandPrintsTheWarningsTheApiReports(): void
    {
        file_put_contents(filename: $this->directory . '/bounds.json', data: (string)json_encode([
            'openapi' => '3.1.0',
            'jsonSchemaDialect' => 'https://example.com/dialect/widget',
            'info' => ['title' => 'Bounds', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Gadget' => [
                'type' => 'object',
                'properties' => ['size' => ['type' => 'string', 'minLength' => '5', 'format' => 'phone']],
            ]]],
        ]));
        $api = new GenerateDtoCommand();
        $api->generateFromFile(
            filePath: $this->directory . '/bounds.json',
            outputDirectory: $this->directory . '/api',
            namespace: 'Bounds',
            mode: 'symfony',
        );
        $apiWarnings = array_values($api->getGenerationWarnings());
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $this->directory . '/bounds.json',
            '--directory' => $this->directory . '/cli',
            '--namespace' => 'Bounds',
            '--mode' => 'symfony',
        ]);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $this->assertCount(3, $apiWarnings);
        $this->assertStringContainsString('"minLength" at ' . $this->directory . '/bounds.json#/components/schemas/Gadget/properties/size/minLength is the string "5"', implode("\n", $apiWarnings));
        // The console wraps a warning across lines: compared without the white space.
        $display = (string)preg_replace('/\s+/', '', $tester->getDisplay());
        $this->assertSame(count($apiWarnings), substr_count($display, '[WARNING]'), $tester->getDisplay());
        foreach ($apiWarnings as $warning) {
            $this->assertSame(1, substr_count($display, (string)preg_replace('/\s+/', '', $warning)), $warning);
        }
    }

    /**
     * Every spec diagnostic the API reports — the warnings of the document as written and the one about
     * an undeclared discriminator, found while the run proper reads it — the console prints too.
     */
    public function testTheConsoleCommandPrintsEverySpecDiagnosticTheApiReports(): void
    {
        file_put_contents(filename: $this->directory . '/diagnostics.json', data: (string)json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Diagnostics', 'version' => '1.0.0'],
            'paths' => ['/widgets' => ['post' => [
                'parameters' => [
                    ['name' => 'legacy', 'in' => 'body', 'schema' => ['type' => 'string']],
                    ['name' => 'bare', 'in' => 'query'],
                ],
                'requestBody' => ['content' => ['application/xml' => ['schema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => [
                'Gadget' => ['type' => 'object', 'properties' => [
                    'size' => ['type' => 'integer', 'minimum' => '1', 'default' => '3'],
                    'mark' => ['type' => 'string', 'const' => 'x', 'format' => 'phone'],
                    'tuple' => ['type' => 'array', 'items' => [['type' => 'string']]],
                    'bare' => ['type' => 'array'],
                    'flag' => ['type' => 'integer', 'exclusiveMinimum' => true],
                    'label' => ['$ref' => '#/components/schemas/Label', 'maxLength' => 3],
                ]],
                'Label' => ['type' => 'string'],
                'Shape' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Square']],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['square' => '#/components/schemas/Square']],
                ],
                'Square' => ['type' => 'object', 'properties' => ['side' => ['type' => 'number']]],
            ]],
        ]));
        $api = new GenerateDtoCommand();
        $api->generateFromFile(filePath: $this->directory . '/diagnostics.json', outputDirectory: $this->directory . '/api', namespace: 'Diagnostics');
        $apiWarnings = array_values($api->getGenerationWarnings());
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $this->directory . '/diagnostics.json',
            '--directory' => $this->directory . '/cli',
            '--namespace' => 'Diagnostics',
        ]);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $pointed = array_filter($apiWarnings, fn(string $warning): bool => str_contains($warning, $this->directory . '/diagnostics.json#/'));
        $this->assertCount(12, $pointed, implode("\n", $apiWarnings));
        $display = (string)preg_replace('/\s+/', '', $tester->getDisplay());
        foreach ($apiWarnings as $warning) {
            $this->assertSame(1, substr_count($display, (string)preg_replace('/\s+/', '', $warning)), $warning);
        }
    }

    /**
     * A spec error stops the console command with exit code 1 and every error of the document, each with
     * the file and the JSON pointer it stands at; nothing is written.
     */
    public function testTheConsoleCommandFailsOnASpecErrorNamingWhereItStands(): void
    {
        file_put_contents(filename: $this->directory . '/broken.json', data: (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Broken', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Gadget' => ['type' => 'object', 'properties' => [
                'size' => ['type' => 'integer', 'default' => 'abc'],
                'label' => ['type' => 'string', 'minLength' => 4, 'maxLength' => 2],
            ]]]],
        ]));
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $this->directory . '/broken.json',
            '--directory' => $this->directory . '/cli',
            '--namespace' => 'Broken',
        ]);

        $this->assertSame(1, $tester->getStatusCode());
        $display = (string)preg_replace('/\s+/', '', $tester->getDisplay());
        $at = $this->directory . '/broken.json#/components/schemas/Gadget/properties/';
        foreach ([
            '"default" at ' . $at . 'size/default is "abc", which is not of the schema\'s type integer.',
            '"minLength" 4 at ' . $at . 'label is not below "maxLength" 2; no value is valid.',
        ] as $error) {
            $this->assertStringContainsString((string)preg_replace('/\s+/', '', $error), $display);
        }
        $this->assertDirectoryDoesNotExist($this->directory . '/cli');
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
