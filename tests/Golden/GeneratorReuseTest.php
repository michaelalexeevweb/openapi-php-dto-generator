<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * One generator instance, run again and again, writes what a fresh instance writes.
 *
 * A long-running process — a worker, a watch task, a test suite that keeps its generator — calls
 * `generateFromFile()` on the same command many times, with a different spec or mode each time.
 * Everything one run leaves on the instance (registries, per-mode caches, warnings, a mode switch)
 * must be gone before the next one: here the demo corpora go through ONE instance in every mode,
 * forward and back, interleaved, and every run is compared with a fresh instance file by file, and
 * by the warnings it reports.
 *
 * Most per-run caches are keyed by class name, so a corpus run twice fills them with the same values and
 * a cache that survives is invisible. The 3.0 corpus is therefore also run with its schema names
 * ROTATED (each schema takes the next one's name): the same class names, every one with another shape.
 */
final class GeneratorReuseTest extends TestCase
{
    private const array SPECS = [
        '3.0' => __DIR__ . '/../../OpenApiExamples/example-3.0.yaml',
        '3.1' => __DIR__ . '/../../OpenApiExamples/example-3.1.yaml',
        'multi-file' => __DIR__ . '/../../OpenApiExamples/example-multi-file/api.yaml',
    ];
    /** The corpus whose schema names are rotated — see the class note. */
    private const string ROTATED = '3.0 rotated';
    private const string SCHEMA_POINTER = '#/components/schemas/';
    private const string NAMESPACE = 'ReuseCorpus';

    private string $outputDirectory = '';

    protected function setUp(): void
    {
        $this->outputDirectory = sys_get_temp_dir() . '/openapi-dto-reuse-' . getmypid();
        $this->deleteRecursively($this->outputDirectory);
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    public function testOneInstanceAcrossSpecsAndModesWritesWhatAFreshInstanceWrites(): void
    {
        $modes = array_map(static fn(GenerationMode $mode): string => $mode->value, GenerationMode::cases());

        $specNames = [...array_keys(self::SPECS), self::ROTATED];

        $fresh = [];
        foreach ($specNames as $specName) {
            foreach ($modes as $mode) {
                $fresh[$specName][$mode] = $this->generate(generator: new GenerateDtoCommand(), specName: $specName, mode: $mode);
            }
        }

        $shared = new GenerateDtoCommand();
        $runs = 0;
        foreach ([...$modes, ...array_reverse($modes)] as $mode) {
            foreach ($specNames as $specName) {
                $output = $this->generate(generator: $shared, specName: $specName, mode: $mode);
                self::assertSame(
                    expected: $fresh[$specName][$mode],
                    actual: $output,
                    message: sprintf('Run %d (%s, %s mode) on a reused instance differs from a fresh instance.', $runs, $specName, $mode),
                );
                $runs++;
            }
        }

        self::assertSame(2 * count($modes) * count($specNames), $runs);
    }

    /**
     * Relative path => contents of every file one run writes, and the run's warnings under a key no
     * path can take.
     *
     * @return array<string, string>
     */
    private function generate(GenerateDtoCommand $generator, string $specName, string $mode): array
    {
        $this->deleteRecursively($this->outputDirectory);
        if ($specName === self::ROTATED) {
            $generated = $generator->generateFromArray(openApi: self::rotatedCorpus(), outputDirectory: $this->outputDirectory, namespace: self::NAMESPACE, mode: $mode);
        } else {
            $specFile = realpath(self::SPECS[$specName]);
            self::assertIsString($specFile);
            $generated = $generator->generateFromFile(filePath: $specFile, outputDirectory: $this->outputDirectory, namespace: self::NAMESPACE, mode: $mode);
        }
        self::assertGreaterThan(0, $generated);

        $files = [];
        $walk = static function (string $directory, string $prefix) use (&$walk, &$files): void {
            $entries = scandir($directory) ?: [];
            sort($entries, SORT_STRING);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $directory . DIRECTORY_SEPARATOR . $entry;
                if (is_dir($path)) {
                    $walk($path, $prefix . $entry . '/');
                    continue;
                }
                $files[$prefix . $entry] = (string)file_get_contents($path);
            }
        };
        $walk($this->outputDirectory, '');
        $files['(warnings)'] = implode("\n", $generator->getGenerationWarnings());

        return $files;
    }

    /**
     * The 3.0 corpus with every component schema renamed to the next one's name, the last taking the
     * first's, and every `$ref` to a schema renamed with it.
     *
     * @return array<string, mixed>
     */
    private static function rotatedCorpus(): array
    {
        $document = Yaml::parseFile(self::SPECS['3.0']);
        self::assertIsArray($document);
        $schemas = $document['components']['schemas'];
        $names = array_keys($schemas);
        $renamed = [];
        foreach ($names as $index => $name) {
            $renamed[$name] = $names[($index + 1) % count($names)];
        }

        $rotate = static function (mixed $node) use (&$rotate, $renamed): mixed {
            if (is_string($node) && str_starts_with($node, self::SCHEMA_POINTER)) {
                $rest = substr($node, strlen(self::SCHEMA_POINTER));
                $slash = strpos($rest, '/');
                $name = $slash === false ? $rest : substr($rest, 0, $slash);
                $tail = $slash === false ? '' : substr($rest, $slash);

                return self::SCHEMA_POINTER . ($renamed[$name] ?? $name) . $tail;
            }
            if (!is_array($node)) {
                return $node;
            }
            $rotated = [];
            foreach ($node as $key => $child) {
                $rotated[$key] = $rotate($child);
            }

            return $rotated;
        };

        $rotatedSchemas = [];
        foreach ($schemas as $name => $schema) {
            $rotatedSchemas[$renamed[$name]] = $rotate($schema);
        }
        $document = $rotate($document);
        self::assertIsArray($document);
        $document['components']['schemas'] = $rotatedSchemas;

        return $document;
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
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->deleteRecursively($path);
                continue;
            }
            @unlink($path);
        }
        @rmdir($directory);
    }
}
