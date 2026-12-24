<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A run that fails leaves nothing behind for the next one.
 *
 * One command generates the corpus (A), then a document that fails only at the very end — after every
 * class is registered and rendered, when an unresolvable `$ref` is found (B) — then the corpus again.
 * The second A has to write exactly what A writes in a fresh PHP process, warnings included: no registry
 * entry, cache or warning of the failed run, and no static state of either run, may reach it.
 */
final class FailedRunInChainTest extends TestCase
{
    private const string SPEC = __DIR__ . '/../../OpenApiExamples/example-3.0.yaml';
    private const string NAMESPACE = 'ChainCorpus';
    private const string WARNINGS = '(warnings)';

    private string $outputDirectory = '';

    protected function setUp(): void
    {
        $this->outputDirectory = sys_get_temp_dir() . '/openapi-dto-chain-' . getmypid();
        $this->deleteRecursively($this->outputDirectory);
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
        $this->deleteRecursively($this->outputDirectory . '-failed');
        $this->deleteRecursively($this->outputDirectory . '-fresh');
    }

    #[DataProvider('modeProvider')]
    public function testCorpusAfterAFailedRunEqualsAFreshProcess(string $mode): void
    {
        $specFile = realpath(self::SPEC);
        self::assertIsString($specFile);
        $command = new GenerateDtoCommand();

        $command->generateFromFile(filePath: $specFile, outputDirectory: $this->outputDirectory, namespace: self::NAMESPACE, mode: $mode);
        $first = $this->outputOf(directory: $this->outputDirectory, warnings: $command->getGenerationWarnings());

        $failed = false;
        try {
            $command->generateFromArray(openApi: self::failingDocument(), outputDirectory: $this->outputDirectory . '-failed', namespace: 'Failing', mode: $mode);
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Unresolvable reference', $exception->getMessage());
            $failed = true;
        }
        self::assertTrue($failed, 'the second document was expected to fail');
        self::assertDirectoryDoesNotExist($this->outputDirectory . '-failed', 'a failed run published its output');

        $this->deleteRecursively($this->outputDirectory);
        $command->generateFromFile(filePath: $specFile, outputDirectory: $this->outputDirectory, namespace: self::NAMESPACE, mode: $mode);
        $again = $this->outputOf(directory: $this->outputDirectory, warnings: $command->getGenerationWarnings());

        $fresh = $this->generateInFreshProcess(specFile: $specFile, mode: $mode);
        self::assertGreaterThan(1, count($fresh));
        self::assertSame($fresh, $first, 'the first run differs from a fresh process');
        self::assertSame($fresh, $again, 'the run after a failed one differs from a fresh process');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modeProvider(): array
    {
        $cases = [];
        foreach (GenerationMode::cases() as $mode) {
            $cases[$mode->value] = [$mode->value];
        }

        return $cases;
    }

    /**
     * A document whose last component points at a schema it does not declare: refused only once every
     * class is rendered, by `assertEveryLocalReferenceResolved()`.
     *
     * @return array<string, mixed>
     */
    private static function failingDocument(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Failing', 'version' => '1'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Widget' => [
                        'type' => 'object',
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'tone' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                            'gadget' => ['$ref' => '#/components/schemas/Gadget'],
                        ],
                    ],
                    'Gadget' => [
                        'type' => 'object',
                        'properties' => ['nowhere' => ['$ref' => '#/components/schemas/Nowhere']],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function generateInFreshProcess(string $specFile, string $mode): array
    {
        $directory = $this->outputDirectory . '-fresh';
        $this->deleteRecursively($directory);
        $script = sprintf(
            'require %s; $c = new %s(); $c->generateFromFile(filePath: %s, outputDirectory: %s, namespace: %s, mode: %s); echo json_encode($c->getGenerationWarnings(), JSON_THROW_ON_ERROR);',
            var_export(__DIR__ . '/../../vendor/autoload.php', true),
            '\\' . GenerateDtoCommand::class,
            var_export($specFile, true),
            var_export($directory, true),
            var_export(self::NAMESPACE, true),
            var_export($mode, true),
        );
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));
        $warnings = json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($warnings);
        $files = $this->outputOf(directory: $directory, warnings: array_map(strval(...), $warnings));

        return str_replace($directory, $this->outputDirectory, $files);
    }

    /**
     * Relative path => contents of every file in `$directory`, and the warnings under a key no path can take.
     *
     * @param array<int, string> $warnings
     * @return array<string, string>
     */
    private function outputOf(string $directory, array $warnings): array
    {
        $files = [];
        $walk = static function (string $current, string $prefix) use (&$walk, &$files): void {
            $entries = scandir($current) ?: [];
            sort($entries, SORT_STRING);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $current . DIRECTORY_SEPARATOR . $entry;
                if (is_dir($path)) {
                    $walk($path, $prefix . $entry . '/');
                    continue;
                }
                $files[$prefix . $entry] = (string)file_get_contents($path);
            }
        };
        $walk($directory, '');
        $files[self::WARNINGS] = implode("\n", $warnings);

        return $files;
    }

    private function deleteRecursively(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->deleteRecursively($path . DIRECTORY_SEPARATOR . $entry);
        }
        rmdir($path);
    }
}
