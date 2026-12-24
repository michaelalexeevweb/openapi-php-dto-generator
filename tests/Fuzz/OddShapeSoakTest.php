<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use ErrorException;
use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Random OpenAPI oddities ({@see OddSchemaGrammar}) in every place a schema stands — an optional and a required
 * property, a list item, a map value, a component of its own; a query and a header parameter, a JSON body, a
 * form field, a response item — through all five modes. What the fixed list of `tests/Cli/OddShapeGenerationTest`
 * asks, asked of a grammar: the generator either refuses the document cleanly (a `RuntimeException` with a
 * message — never a `TypeError`, an `Error`, a PHP warning) or writes classes that all pass `php -l` and load in
 * a fresh process. Runtime's classes then judge a few bodies, which may be accepted or refused (a refusal with
 * well-formed violations, {@see ViolationShape}) and never crash, and what is accepted is written back.
 *
 *     SOAK_SCHEMAS=400 SOAK_SEED=7 vendor/bin/phpunit tests/Fuzz/OddShapeSoakTest.php
 *
 * `SOAK_BATCH` schemas share one document per mode (default 12), each batch in a process of its own; a document
 * that does not generate is split in halves down to the schema it refuses. A document that takes longer than
 * `SOAK_GENERATION_BUDGET` seconds to generate or refuse (default 60) is a finding too, split down the same way:
 * a chain of inline objects held laravel for hours (5.4.0). `SOAK_REPORT` names a file every
 * finding is appended to.
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class OddShapeSoakTest extends TestCase
{
    private const int DEFAULT_SCHEMAS = 24;
    private const int DEFAULT_BATCH = 12;

    /** Seconds one document may take to generate or be refused, on the slowest CI runner. */
    private const int DEFAULT_GENERATION_BUDGET = 60;

    /** Bodies of every kind for a holder's properties: right for some shapes, wrong for most. */
    private const array VALUES = [
        'null', 'true', '0', '-1', '1.5', '""', '"a"', '"cat"', '"2024-02-29"', '[]', '[1,"a",null]', '{}',
        '{"t":"cat","m":true}', '{"t":"Dog","b":2}', '{"a":1,"b":["x"]}', '{"t":1}', '[{"t":"cat"}]', '{"k":{"a":1}}',
    ];

    private string $outputDirectory = '';

    protected function setUp(): void
    {
        $this->outputDirectory = (string)realpath(sys_get_temp_dir()) . '/opg-odd-soak-' . bin2hex(random_bytes(6));
        mkdir($this->outputDirectory, 0o755, true);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testEveryOddShapeIsRefusedCleanlyOrLoadsAndJudges(int $seed, int $count): void
    {
        $grammar = new OddSchemaGrammar(new FuzzRandom($seed));
        $schemas = [];
        $versions = [];
        for ($index = 0; $index < $count; $index++) {
            $versions[$index] = $grammar->version();
            $schemas[$index] = $grammar->schema();
        }

        $findings = [];
        $refused = 0;
        $generated = [];
        foreach (GenerationMode::cases() as $mode) {
            foreach (array_unique($versions) as $version) {
                $indexes = array_keys(array_filter($versions, static fn(string $of): bool => $of === $version));
                $generated[$mode->value] = ($generated[$mode->value] ?? []) + $this->generateBisecting(
                    mode: $mode,
                    schemas: $schemas,
                    indexes: $indexes,
                    version: $version,
                    prefix: 'Odd' . substr(md5($seed . $version), 0, 8) . $mode->tag(),
                    findings: $findings,
                    refused: $refused,
                );
            }
            foreach ($this->unloadable(mode: $mode, namespaces: $generated[$mode->value], schemas: $schemas, versions: $versions) as $finding) {
                $findings[] = $finding;
            }
        }
        foreach ($this->runtimeVerdicts(namespaces: $generated[GenerationMode::Runtime->value] ?? [], schemas: $schemas) as $finding) {
            $findings[] = $finding;
        }
        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '' && $findings !== []) {
            file_put_contents($report, implode("\n", array_map(static fn(string $finding): string => str_replace("\n", ' ', $finding), $findings)) . "\n", FILE_APPEND);
        }
        $this->assertSame([], $findings, sprintf('seed %d: %d of %d schemas refused cleanly', $seed, $refused, $count));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function batches(): iterable
    {
        $total = (int)(getenv('SOAK_SCHEMAS') ?: self::DEFAULT_SCHEMAS);
        $size = max(1, (int)(getenv('SOAK_BATCH') ?: self::DEFAULT_BATCH));
        $seed = (int)(getenv('SOAK_SEED') ?: 1);
        for ($first = 0; $first < $total; $first += $size) {
            yield sprintf('seed %d, schemas %d-%d', $seed, $first, min($total, $first + $size) - 1) => [$seed * 1_000_003 + $first, min($size, $total - $first)];
        }
    }

    /**
     * Generates the schemas' document in one mode; where that fails, in halves, down to the one schema that
     * does not generate — a refusal when it is a clean one, a finding otherwise.
     *
     * @param array<int, mixed> $schemas
     * @param list<int> $indexes
     * @param list<string> $findings
     * @return array<int, string> schema index => the namespace it was generated in
     */
    private function generateBisecting(GenerationMode $mode, array $schemas, array $indexes, string $version, string $prefix, array &$findings, int &$refused): array
    {
        $namespace = $prefix . 'B' . $indexes[0] . 'N' . count($indexes);
        $target = $this->outputDirectory . '/' . $mode->value . '/' . $namespace;
        $started = hrtime(true);
        $failure = self::generationFailure(document: self::document(schemas: array_intersect_key($schemas, array_flip($indexes)), version: $version), target: $target, namespace: $namespace, mode: $mode);
        $seconds = (hrtime(true) - $started) / 1e9;
        $budget = (int)(getenv('SOAK_GENERATION_BUDGET') ?: self::DEFAULT_GENERATION_BUDGET);
        if ($seconds > $budget && count($indexes) === 1) {
            $findings[] = sprintf('%s %s: generation took %.1fs, over the %ds budget — %s', $mode->value, $version, $seconds, $budget, self::encode($schemas[$indexes[0]]));
        }
        if ($failure === null && ($seconds <= $budget || count($indexes) === 1)) {
            return array_fill_keys($indexes, $namespace);
        }
        SoakHarness::deleteRecursively($target);
        if ($failure === null) {
            // Over the budget: the halves name the schema that holds the generator.
            $half = intdiv(count($indexes), 2);

            return $this->generateBisecting(mode: $mode, schemas: $schemas, indexes: array_slice($indexes, 0, $half), version: $version, prefix: $prefix . 'T', findings: $findings, refused: $refused)
                + $this->generateBisecting(mode: $mode, schemas: $schemas, indexes: array_slice($indexes, $half), version: $version, prefix: $prefix . 'T', findings: $findings, refused: $refused);
        }
        if (count($indexes) === 1) {
            if ($failure instanceof RuntimeException && !$failure instanceof ErrorException && trim($failure->getMessage()) !== '') {
                ++$refused;
            } else {
                $findings[] = sprintf(
                    '%s %s: generation crashed (%s: %s @ %s:%d) — %s',
                    $mode->value,
                    $version,
                    $failure::class,
                    $failure->getMessage(),
                    basename($failure->getFile()),
                    $failure->getLine(),
                    self::encode($schemas[$indexes[0]]),
                );
            }

            return [];
        }
        $half = intdiv(count($indexes), 2);

        return $this->generateBisecting(mode: $mode, schemas: $schemas, indexes: array_slice($indexes, 0, $half), version: $version, prefix: $prefix, findings: $findings, refused: $refused)
            + $this->generateBisecting(mode: $mode, schemas: $schemas, indexes: array_slice($indexes, $half), version: $version, prefix: $prefix, findings: $findings, refused: $refused);
    }

    /**
     * What does not pass `php -l` or load in a fresh process, by schema: a namespace that fails is generated
     * again one schema at a time, so the finding names the schema that wrote it.
     *
     * @param array<int, string> $namespaces
     * @param array<int, mixed> $schemas
     * @param array<int, string> $versions
     * @return list<string>
     */
    private function unloadable(GenerationMode $mode, array $namespaces, array $schemas, array $versions): array
    {
        $findings = [];
        foreach (array_unique($namespaces) as $namespace) {
            $directory = $this->outputDirectory . '/' . $mode->value . '/' . $namespace;
            $failure = self::loadFailure(directory: $directory, mode: $mode);
            if ($failure === null) {
                continue;
            }
            $culprits = 0;
            foreach (array_keys($namespaces, $namespace, true) as $index) {
                $single = $namespace . 'S' . $index;
                $target = $this->outputDirectory . '/' . $mode->value . '-single/' . $single;
                if (self::generationFailure(document: self::document(schemas: [$index => $schemas[$index]], version: $versions[$index]), target: $target, namespace: $single, mode: $mode) !== null) {
                    continue;
                }
                $singleFailure = self::loadFailure(directory: $target, mode: $mode);
                if ($singleFailure !== null) {
                    ++$culprits;
                    $findings[] = sprintf('%s %s: generated classes do not load (%s) — %s', $mode->value, $versions[$index], $singleFailure, self::encode($schemas[$index]));
                }
            }
            if ($culprits === 0) {
                $findings[] = sprintf('%s: the classes of %s do not load together (%s)', $mode->value, $namespace, $failure);
            }
        }

        return $findings;
    }

    /**
     * Runtime's holder of each schema judging a few bodies: accepted or refused, never a crash; a refusal's
     * violations well-formed; an accepted body written back.
     *
     * @param array<int, string> $namespaces
     * @param array<int, mixed> $schemas
     * @return list<string>
     */
    private function runtimeVerdicts(array $namespaces, array $schemas): array
    {
        $findings = [];
        foreach (array_unique($namespaces) as $namespace) {
            SoakHarness::autoload(namespace: $namespace, target: $this->outputDirectory . '/' . GenerationMode::Runtime->value . '/' . $namespace);
            foreach (GeneratedOutputInvariants::violations(directory: $this->outputDirectory . '/' . GenerationMode::Runtime->value . '/' . $namespace, namespace: $namespace, mode: GenerationMode::Runtime->value) as $violation) {
                $findings[] = $violation;
            }
        }
        $deserializer = new DtoDeserializer();
        $normalizer = new DtoNormalizer();
        foreach ($namespaces as $index => $namespace) {
            $class = $namespace . '\Holder' . $index;
            if (!class_exists($class)) {
                $findings[] = sprintf('runtime: no class %s — %s', $class, self::encode($schemas[$index]));
                continue;
            }
            foreach (self::VALUES as $value) {
                foreach (['{"r":%1$s}', '{"r":%1$s,"p":%1$s,"l":[%1$s,%1$s],"m":{"k":%1$s}}'] as $body) {
                    $json = sprintf($body, $value);
                    $request = Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json);
                    try {
                        $dto = $deserializer->deserialize($request, $class);
                    } catch (RuntimeException $refusal) {
                        foreach (ViolationShape::problems(refusal: $refusal, class: $class) as $problem) {
                            $findings[] = sprintf('runtime %s: violation shape: %s — %s', $json, $problem, self::encode($schemas[$index]));
                        }
                        continue;
                    } catch (Throwable $crash) {
                        $findings[] = sprintf('runtime %s: crashed (%s: %s @ %s:%d) — %s', $json, $crash::class, $crash->getMessage(), basename($crash->getFile()), $crash->getLine(), self::encode($schemas[$index]));
                        continue;
                    }
                    try {
                        $normalizer->toJson($dto);
                    } catch (RuntimeException) {
                        // A response holds only the keys its class declares (5.0): what a branch counted on may be gone.
                    } catch (Throwable $crash) {
                        $findings[] = sprintf('runtime %s: writing back crashed (%s: %s @ %s:%d) — %s', $json, $crash::class, $crash->getMessage(), basename($crash->getFile()), $crash->getLine(), self::encode($schemas[$index]));
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * One document of every schema in its places: `Holder<i>` (an optional and a required property, a list
     * item, a map value), `Shape<i>` (a component of its own), and the operation `postShape<i>` (a query and a
     * header parameter, the JSON body, a form field, a response item).
     *
     * @param array<int, mixed> $schemas
     * @return array<string, mixed>
     */
    private static function document(array $schemas, string $version): array
    {
        $components = OddSchemaGrammar::helperComponents();
        $paths = [];
        foreach ($schemas as $index => $schema) {
            $components['Holder' . $index] = [
                'type' => 'object',
                'required' => ['r'],
                'properties' => ['p' => $schema, 'r' => $schema, 'l' => ['type' => 'array', 'items' => $schema], 'm' => ['type' => 'object', 'additionalProperties' => $schema]],
            ];
            $components['Shape' . $index] = $schema;
            $paths['/api/test/shapes' . $index] = ['post' => [
                'operationId' => 'postShape' . $index,
                'parameters' => [
                    ['name' => 'q', 'in' => 'query', 'schema' => $schema],
                    ['name' => 'X-Shape', 'in' => 'header', 'required' => true, 'schema' => $schema],
                ],
                'requestBody' => ['required' => true, 'content' => [
                    'application/json' => ['schema' => $schema],
                    'application/x-www-form-urlencoded' => ['schema' => ['type' => 'object', 'properties' => ['f' => $schema]]],
                ]],
                'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => $schema]]]]],
            ]];
        }

        return ['openapi' => $version, 'info' => ['title' => 'T', 'version' => '1'], 'paths' => $paths, 'components' => ['schemas' => $components]];
    }

    /**
     * What generating the document threw — a PHP warning or notice included — or null when it generated.
     *
     * @param array<string, mixed> $document
     */
    private static function generationFailure(array $document, string $target, string $namespace, GenerationMode $mode): ?Throwable
    {
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });
        ob_start();
        try {
            // Through JSON, as a document read from a file is: `{}` an empty array, `stdClass` nowhere.
            $decoded = json_decode((string)json_encode($document, JSON_PRESERVE_ZERO_FRACTION), true);
            (new GenerateDtoCommand())->generateFromArray(is_array($decoded) ? $decoded : [], $target, $namespace, $mode->value);
        } catch (Throwable $failure) {
            return $failure;
        } finally {
            ob_end_clean();
            restore_error_handler();
        }

        return null;
    }

    /**
     * Why the PHP files below a directory do not lint or load in a fresh process, or null when they do.
     */
    private static function loadFailure(string $directory, GenerationMode $mode): ?string
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        if ($files === []) {
            return null;
        }
        $lint = self::processOutcome(['php', '-l', ...$files]);
        if ($lint['status'] !== 0) {
            return 'php -l: ' . self::clip($lint['output']);
        }
        $load = self::processOutcome(['php', dirname(__DIR__) . '/fixtures/load-generated-classes.php', dirname(__DIR__, 2), $directory, $mode->value]);
        if ($load['status'] !== 0 || !str_contains($load['output'], 'LOADED ' . count($files))) {
            return self::clip($load['output']);
        }

        return null;
    }

    /**
     * @param list<string> $command
     * @return array{status: int, output: string}
     */
    private static function processOutcome(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('The process could not be started.');
        }
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return ['status' => proc_close($process), 'output' => $output];
    }

    private static function clip(string $text): string
    {
        $lines = array_values(array_filter(explode("\n", $text), static fn(string $line): bool => trim($line) !== '' && !str_starts_with($line, 'No syntax errors')));

        return mb_substr(implode(' | ', $lines), 0, 400);
    }

    private static function encode(mixed $schema): string
    {
        return (string)json_encode($schema instanceof stdClass ? new stdClass() : $schema, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
