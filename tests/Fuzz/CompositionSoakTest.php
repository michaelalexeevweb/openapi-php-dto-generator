<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Schema\SchemaKinds;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use Opis\JsonSchema\Validator as OpisValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Thousands of random compositions — `allOf` / `anyOf` / `oneOf` nested up to three deep, over object
 * components and inline objects, with `required`, `additionalProperties`, `unevaluatedProperties`,
 * `minProperties`, `not`, `if` / `then`, `enum` and null in type lists — each written four ways (inline,
 * a component named by `$ref`, one object deeper, as list items) and judged against a pool of payloads.
 * Every spelling's verdict must be what the schema says — asked of an independent JSON Schema implementation
 * (`opis/json-schema`, a dev dependency) on the same schema with the references inlined — and so must
 * `DtoValidator`'s, the interpreter every spelling is judged by: a defect of the interpreter itself shows
 * there, where comparing the spellings with each other could not see it.
 *
 * The grammar writes plain JSON Schema 2020-12 — every object schema says `type: object`, null is a type
 * list member, no `nullable`, no discriminator, no `additionalProperties` on or in an `allOf` — so none of
 * the generator's documented OpenAPI readings takes part, and any difference is a defect.
 *
 * Seeded and reproducible. By default a small budget runs in the suite; a soak run is
 *
 *     SOAK_SCHEMAS=100000 SOAK_SEED=7 vendor/bin/phpunit --filter CompositionSoakTest
 *
 * `SOAK_BATCH` schemas share one generated document (default 250), and each batch runs in a process of
 * its own.
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class CompositionSoakTest extends TestCase
{
    private const int DEFAULT_SCHEMAS = 500;
    private const int DEFAULT_BATCH = 250;
    private const string REF_PREFIX = '#/components/schemas/';
    private const string MODE = 'runtime';

    /** Where each spelling puts the value: `%s` is the payload. */
    private const array SPELLINGS = [
        'inline' => '{"f":%s}',
        'component' => '{"f":%s}',
        'nested' => '{"f":{"g":%s}}',
        'item' => '{"f":[%s]}',
    ];

    /** The components every composition may name. */
    private const array HELPERS = [
        'One' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
        'Two' => ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'integer']]],
        'Three' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => ['integer', 'null']]], 'additionalProperties' => false],
        'Four' => ['type' => 'object', 'properties' => ['y' => ['enum' => [1, 'one', null]]], 'minProperties' => 1],
    ];

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-soak';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        self::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testEverySpellingAnswersAsTheSchemaSays(int $seed, int $count): void
    {
        mt_srand($seed);
        $schemas = [];
        for ($index = 0; $index < $count; $index++) {
            $schemas[] = self::composition(depth: 0);
        }
        $payloads = self::payloads();
        mt_srand();

        $findings = [];
        $namespaces = $this->generateBisecting(schemas: $schemas, indexes: array_keys($schemas), prefix: 'Soak' . substr(md5((string)$seed), 0, 10), findings: $findings);

        $reference = (new DtoValidator())->judgingTheWire();
        $independent = new OpisValidator();
        foreach ($schemas as $index => $schema) {
            $inlined = self::withHelpersInlined($schema);
            // A component the generator wrote as a class holds an object (README.support-matrix).
            $asAComponent = SchemaKinds::asAClass($inlined);
            $componentObject = json_decode((string)json_encode($asAComponent, JSON_PRESERVE_ZERO_FRACTION), false);
            // A JSON Schema implementation that is not ours: what the schema says, asked of no code of this
            // package. Our own interpreter must agree with it too — a disagreement there is a defect of the
            // interpreter itself, which comparing the spellings with each other could never see.
            $schemaObject = json_decode((string)json_encode($inlined, JSON_PRESERVE_ZERO_FRACTION), false);
            // opis/json-schema 2.6 keeps what a FAILED nested subschema evaluated: under `{oneOf: [{oneOf:
            // [{anyOf: [{minProperties: 1}]}, {oneOf: [{properties: {a: {type: integer}}}, {properties: {z:
            // {enum: []}}}]}], unevaluatedProperties: false}]}` it takes `{"a": 2}`, which 2020-12 refuses —
            // the second branch fails (both members match), its annotations go with it, and `a` is unevaluated.
            // Where a schema reads `unevaluatedProperties`, the reference is our interpreter, which the
            // JSON-Schema-Test-Suite holds to that keyword group by group.
            $readsUnevaluated = str_contains((string)json_encode($inlined), '"unevaluatedProperties"');
            foreach ($payloads as $json) {
                $ours = $reference->validate('f', json_decode($json, false), $inlined) === [];
                $expected = $readsUnevaluated ? $ours : $independent->validate(json_decode($json, false), $schemaObject)->isValid();
                if ($ours !== $expected) {
                    $findings[] = sprintf(
                        'interpreter %s: DtoValidator %s, the schema %s it — %s',
                        $json,
                        $ours ? 'accepts' : 'refuses',
                        $expected ? 'accepts' : 'refuses',
                        json_encode($schema, JSON_UNESCAPED_SLASHES),
                    );
                }
            }
            $namespace = $namespaces[$index] ?? null;
            if ($namespace === null) {
                continue;
            }
            foreach ($payloads as $json) {
                $expected = $readsUnevaluated
                    ? $reference->validate('f', json_decode($json, false), $inlined) === []
                    : $independent->validate(json_decode($json, false), $schemaObject)->isValid();
                // Judged as the class only where the component's wire schema names the class (`x-php-schema-of`): a
                // union the generator inlines is judged as written, whatever class it also writes.
                $probeClass = $namespace . '\\' . self::probeName('component', $index);
                $probeWire = class_exists($probeClass) ? $probeClass::getOpenApiSchema() : [];
                $isAClass = is_array($probeWire) && is_array($probeWire['properties']['f'] ?? null) && array_key_exists('x-php-schema-of', $probeWire['properties']['f']);
                $asComponentExpected = !$isAClass || $asAComponent === $inlined ? $expected : (
                    $readsUnevaluated
                        ? $reference->validate('f', json_decode($json, false), $asAComponent) === []
                        : $independent->validate(json_decode($json, false), $componentObject)->isValid()
                );
                foreach (self::SPELLINGS as $spelling => $body) {
                    $answer = $this->accepts(class: $namespace . '\\' . self::probeName($spelling, $index), json: sprintf($body, $json));
                    if ($answer !== ($spelling === 'component' ? $asComponentExpected : $expected)) {
                        $findings[] = sprintf(
                            '%s %s: %s, the schema %s it — %s',
                            $spelling,
                            $json,
                            is_string($answer) ? 'crashed (' . $answer . ')' : ($answer ? 'accepted' : 'refused'),
                            ($spelling === 'component' ? $asComponentExpected : $expected) ? 'accepts' : 'refuses',
                            json_encode($schema, JSON_UNESCAPED_SLASHES),
                        );
                    }
                }
            }
        }

        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '') {
            file_put_contents($report, implode("\n", $findings) . "\n", FILE_APPEND);
        }
        $generation = array_values(array_filter($findings, static fn(string $finding): bool => str_starts_with($finding, 'generation fails')));
        $verdicts = array_values(array_diff($findings, $generation));
        $this->assertSame(
            expected: [],
            actual: [...array_slice($verdicts, 0, 15), ...array_slice($generation, 0, 10)],
            message: sprintf(
                '%d of %d verdicts differ from the schema, and %d of %d schemas do not generate (first 15 and 10 shown)',
                count($verdicts),
                $count * count($payloads) * count(self::SPELLINGS),
                count($generation),
                $count,
            ),
        );
    }

    /**
     * @return iterable<string, array{0: int, 1: int}>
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
     * A random composition. Object schemas always say `type: object`, so the plain JSON Schema reading is
     * the only one. Three deep by default; {@see FrameworkCompositionSoakTest} asks for deeper ones now and then.
     *
     * @return array<string, mixed>
     */
    private static function composition(int $depth, bool $memberOfAnAllOf = false, int $maxDepth = 3): array
    {
        if ($depth >= $maxDepth || ($depth > 0 && mt_rand(0, 2) === 0)) {
            return self::leaf(closable: !$memberOfAnAllOf);
        }
        $keyword = ['allOf', 'anyOf', 'oneOf'][mt_rand(0, 2)];
        $members = [];
        $count = mt_rand(2, 3);
        for ($index = 0; $index < $count; $index++) {
            $members[] = self::composition(depth: $depth + 1, memberOfAnAllOf: $keyword === 'allOf', maxDepth: $maxDepth);
        }
        $schema = [$keyword => $members];
        if (mt_rand(0, 3) === 0) {
            $schema['type'] = mt_rand(0, 3) === 0 ? ['object', 'null'] : 'object';
        }
        switch (mt_rand(0, 9)) {
            case 0:
                // Not on an `allOf` or a member of one: there a closed object sees the names the other
                // members declare — the generator's documented reading ("inherited properties are no
                // extra ones"), where plain JSON Schema refuses them.
                if ($keyword !== 'allOf' && !$memberOfAnAllOf) {
                    $schema['additionalProperties'] = false;
                }
                break;
            case 1:
                $schema['unevaluatedProperties'] = false;
                break;
            case 2:
                $schema['minProperties'] = mt_rand(1, 2);
                break;
            case 3:
                $schema['not'] = ['type' => 'object', 'required' => [self::key()]];
                break;
            case 4:
                $key = self::key();
                $schema['if'] = ['type' => 'object', 'required' => [$key]];
                $schema['then'] = ['type' => 'object', 'properties' => [$key => ['type' => 'integer']]];
                break;
            case 5:
                $schema['properties'] = [self::key() => self::value()];
                break;
            default:
                break;
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private static function leaf(bool $closable): array
    {
        if (mt_rand(0, 1) === 0) {
            return ['$ref' => self::REF_PREFIX . array_keys(self::HELPERS)[mt_rand(0, count(self::HELPERS) - 1)]];
        }
        $leaf = ['type' => 'object'];
        $properties = [];
        for ($index = mt_rand(1, 2); $index > 0; $index--) {
            $properties[self::key()] = self::value();
        }
        $leaf['properties'] = $properties;
        if (mt_rand(0, 1) === 0) {
            $leaf['required'] = [array_key_first($properties)];
        }
        if ($closable && mt_rand(0, 5) === 0) {
            $leaf['additionalProperties'] = mt_rand(0, 1) === 0 ? false : ['type' => 'integer'];
        }

        return $leaf;
    }

    private static function key(): string
    {
        return ['a', 'b', 'x', 'y', 'z'][mt_rand(0, 4)];
    }

    /**
     * @return array<string, mixed>|bool
     */
    private static function value(): array|bool
    {
        return match (mt_rand(0, 6)) {
            0 => ['type' => 'integer'],
            1 => ['type' => 'string'],
            2 => ['type' => ['integer', 'null']],
            3 => ['type' => 'integer', 'minimum' => 0],
            4 => ['enum' => [1, 'one']],
            5 => true,
            default => ['type' => 'string', 'maxLength' => 1],
        };
    }

    /**
     * Objects over the keys the grammar writes, with values of every kind, and a few non-objects.
     *
     * @return list<string>
     */
    private static function payloads(): array
    {
        $values = ['1', '-1', '"s"', '"one"', 'null', '{}', '[]', '2'];
        $payloads = ['{}', 'null', '1', '"s"', '[]'];
        while (count($payloads) < 20) {
            $object = [];
            foreach (['a', 'b', 'x', 'y', 'z'] as $key) {
                if (mt_rand(0, 2) === 0) {
                    $object[] = sprintf('"%s":%s', $key, $values[mt_rand(0, count($values) - 1)]);
                }
            }
            $payloads[] = '{' . implode(',', $object) . '}';
        }

        return array_values(array_unique($payloads));
    }

    /**
     * Generates the schemas in one document; where that fails, in halves, down to the one schema that
     * cannot be generated — a finding of its own.
     *
     * @param list<array<string, mixed>> $schemas
     * @param list<int> $indexes
     * @param list<string> $findings
     * @return array<int, string> schema index => the namespace its probes were generated in
     */
    private function generateBisecting(array $schemas, array $indexes, string $prefix, array &$findings): array
    {
        $namespace = $prefix . 'B' . $indexes[0] . 'N' . count($indexes);
        try {
            $this->generate(schemas: array_intersect_key($schemas, array_flip($indexes)), namespace: $namespace);

            return array_fill_keys($indexes, $namespace);
        } catch (Throwable $throwable) {
            if (count($indexes) === 1) {
                $findings[] = sprintf('generation fails (%s) — %s', $throwable->getMessage(), json_encode($schemas[$indexes[0]], JSON_UNESCAPED_SLASHES));

                return [];
            }
            $half = intdiv(count($indexes), 2);

            return $this->generateBisecting($schemas, array_slice($indexes, 0, $half), $prefix, $findings)
                + $this->generateBisecting($schemas, array_slice($indexes, $half), $prefix, $findings);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $schemas
     */
    private function generate(array $schemas, string $namespace): void
    {
        $components = self::HELPERS;
        foreach ($schemas as $index => $schema) {
            $components['Sx' . $index] = $schema;
            $components[self::probeName('inline', $index)] = self::probe($schema);
            $components[self::probeName('component', $index)] = self::probe(['$ref' => self::REF_PREFIX . 'Sx' . $index]);
            $components[self::probeName('nested', $index)] = self::probe(['type' => 'object', 'required' => ['g'], 'properties' => ['g' => $schema]]);
            $components[self::probeName('item', $index)] = self::probe(['type' => 'array', 'items' => $schema]);
        }
        $document = ['openapi' => '3.1.0', 'info' => ['title' => 'T', 'version' => '1.0.0'], 'paths' => new stdClass(), 'components' => ['schemas' => $components]];
        $target = $this->outputDirectory . '/' . $namespace;
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray(json_decode((string)json_encode($document), true), $target, $namespace, self::MODE);
        } finally {
            ob_end_clean();
        }
        SoakHarness::autoload(namespace: $namespace, target: $target);
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private static function probe(array $value): array
    {
        return ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $value]];
    }

    private static function probeName(string $spelling, int $index): string
    {
        return 'P' . ucfirst($spelling) . 'N' . $index;
    }

    /**
     * True or false, or what went wrong when it was no refusal. Two invariants of 5.0 beside the verdict:
     * a body the wire schema accepts is BUILT — building checks nothing, so it cannot refuse — and what the DTO
     * holds survives a round trip: the JSON it is written as, read back, is written the same.
     *
     * A key the class does not declare is not held, so the JSON it writes may lack what `required`,
     * `minProperties` or a branch of the request schema counted on — refused when read back, as a response is
     * refused that leaves such a key out (owner's decision for 5.0). Only what it does hold must come back.
     *
     * @param class-string|string $class
     */
    private function accepts(string $class, string $json): bool|string
    {
        try {
            /** @var class-string $class */
            $dto = $this->deserialize(class: $class, json: $json);
        } catch (RuntimeException $refusal) {
            // Every refusal met on the way keeps the shape of its violations (`ViolationShape`).
            $problems = ViolationShape::problems(refusal: $refusal, class: $class);

            return $problems === [] ? false : 'violation shape: ' . implode('; ', $problems);
        } catch (Throwable $throwable) {
            return $throwable::class . ': ' . $throwable->getMessage();
        }
        try {
            $written = (new DtoNormalizer())->toJson($dto);
        } catch (Throwable $throwable) {
            return 'round trip: ' . $throwable::class . ': ' . $throwable->getMessage();
        }
        try {
            $readBack = $this->deserialize(class: $class, json: $written);
        } catch (RuntimeException $refusal) {
            $problems = ViolationShape::problems(refusal: $refusal, class: $class);

            return $problems === [] ? true : 'round trip, violation shape: ' . implode('; ', $problems);
        } catch (Throwable $throwable) {
            return 'round trip: ' . $throwable::class . ': ' . $throwable->getMessage();
        }
        $again = (new DtoNormalizer())->toJson($readBack);
        if (!SoakHarness::sameJson($again, $written)) {
            return sprintf('round trip: written as %s, read back and written as %s', $written, $again);
        }

        return true;
    }

    /**
     * @param class-string $class
     */
    private function deserialize(string $class, string $json): object
    {
        $request = Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json);

        return (new DtoDeserializer())->deserialize($request, $class);
    }

    private static function withHelpersInlined(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $ref = $node['$ref'] ?? null;
        if (is_string($ref)) {
            return self::HELPERS[substr($ref, strlen(self::REF_PREFIX))];
        }
        $inlined = [];
        foreach ($node as $key => $value) {
            $inlined[$key] = in_array($key, ['enum', 'const'], true) ? $value : self::withHelpersInlined($value);
        }

        return $inlined;
    }

    private static function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? self::deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
