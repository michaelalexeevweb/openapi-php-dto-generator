<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Schema\SchemaKinds;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use Opis\JsonSchema\Validator as OpisValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;

/**
 * The composition soak's grammar widened to every validation keyword the generator supports: type lists with
 * null, `enum` / `const`, string length, `pattern` and `format`, numeric bounds (inclusive, exclusive) and
 * `multipleOf`, arrays (`items`, `prefixItems`, counts, `uniqueItems`, `contains` with its counts,
 * `unevaluatedItems`), objects (`properties`, `required`, `additionalProperties`, `patternProperties`,
 * `propertyNames`, counts, `dependentRequired`, `dependentSchemas`, `unevaluatedProperties`), `not`,
 * `if` / `then` / `else` and the three compositions — nested up to three deep. Every schema is written the
 * four ways of {@see SoakHarness::SPELLINGS} in a runtime document and judged against generic payloads and
 * instances drawn from the schema itself, so a good share of the payloads is accepted.
 *
 * Each verdict must be the schema's: asked of `opis/json-schema`, an independent JSON Schema 2020-12
 * implementation, on the same schema with the references inlined — save where the schema reads an
 * `unevaluated*` keyword, where opis keeps the annotations of a FAILED subschema and our interpreter
 * (held to the JSON-Schema-Test-Suite) is the reference, as in {@see CompositionSoakTest}. `DtoValidator`
 * in wire mode must agree with it too, and each body every spelling accepts must build and survive a
 * round trip ({@see SoakHarness::accepts()}).
 *
 * The grammar writes plain JSON Schema: every schema with a type-specific keyword states its `type`, null
 * is a type list member, no `nullable`, no `additionalProperties` on or directly in an `allOf`, no `format`
 * the generator gives an OpenAPI meaning — so none of the documented readings takes part, and a difference
 * is a defect.
 *
 *     SOAK_SCHEMAS=100000 SOAK_SEED=7 vendor/bin/phpunit tests/Fuzz/KeywordSoakTest.php
 *
 * `SOAK_BATCH` schemas share one generated document (default 100), each batch in a process of its own;
 * `SOAK_REPORT` names a file every finding is appended to.
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class KeywordSoakTest extends TestCase
{
    private const int DEFAULT_SCHEMAS = 150;
    private const int DEFAULT_BATCH = 75;
    private const int MAX_DEPTH = 3;

    private const array KEYS = ['a', 'b', 'c'];
    private const array PATTERNS = ['^[a-c]*$' => ['', 'ab', 'cab'], 'b' => ['b', 'abc', 'xbx'], '^[0-9]{2,}$' => ['12', '345'], '^.{2}$' => ['ab', 'zz']];
    private const array FORMATS = [
        'date' => ['2024-02-29', '1999-12-31'],
        'date-time' => ['2024-01-02T03:04:05Z', '2024-01-02T03:04:05+02:00'],
        'email' => ['ann@example.com', 'b.c@example.org'],
        'uuid' => ['123e4567-e89b-12d3-a456-426614174000'],
        'uri' => ['https://example.com/a?b=c', 'urn:isbn:0451450523'],
        'ipv4' => ['192.168.0.1', '8.8.8.8'],
        'hostname' => ['example.com', 'a-b.example'],
    ];

    /** Values of every kind, valid for some schemas and not for others. */
    private const array GENERIC = [
        'null', 'true', 'false', '0', '1', '-1', '2', '2.5', '3', '10', '""', '"a"', '"abc"', '"12"',
        '"2024-13-01"', '"not an email"', '"2024-02-29"', '"ann@example.com"', '[]', '[1]', '[1,1]', '["a","b"]',
        '[1,"a",null]', '{}', '{"a":1}', '{"a":"a","b":2}', '{"x1":1,"c":[]}',
    ];

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-keyword-soak';
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testEverySpellingAnswersAsTheSchemaSays(int $seed, int $count): void
    {
        mt_srand($seed);
        $schemas = [];
        $payloads = [];
        for ($index = 0; $index < $count; $index++) {
            $schemas[$index] = self::schema(depth: 0);
            $payloads[$index] = self::payloads($schemas[$index]);
        }
        mt_srand();

        $harness = new SoakHarness($this->outputDirectory);
        $findings = [];
        $componentsBySchema = [];
        foreach ($schemas as $index => $schema) {
            $componentsBySchema[$index] = SoakHarness::probes(schema: $schema, index: $index);
        }
        $namespaces = $harness->generateBisecting(
            componentsBySchema: $componentsBySchema,
            shared: [],
            indexes: array_keys($schemas),
            prefix: 'Kw' . substr(md5((string)$seed), 0, 10),
            openApiVersion: '3.1.0',
            findings: $findings,
            schemas: $schemas,
        );

        $excused = [];
        foreach ($findings as $position => $finding) {
            $known = OpenSoakFindings::explain(spelling: 'generation', message: $finding, schema: null);
            if ($known !== null) {
                $excused[$known] = ($excused[$known] ?? 0) + 1;
                $findings[$position] = null;
            }
        }
        $findings = array_values(array_filter($findings, static fn(?string $finding): bool => $finding !== null));

        $reference = (new DtoValidator())->judgingTheWire();
        $independent = new OpisValidator();
        $verdicts = 0;
        foreach ($schemas as $index => $schema) {
            $schemaObject = json_decode((string)json_encode(self::forOpis($schema), JSON_PRESERVE_ZERO_FRACTION), false);
            // A component the generator wrote as a class holds an object (README.support-matrix): judged as such,
            // written out for a validator that knows no class.
            $asAComponent = SchemaKinds::asAClass($schema);
            $componentObject = json_decode((string)json_encode(self::forOpis($asAComponent), JSON_PRESERVE_ZERO_FRACTION), false);
            $readsUnevaluated = str_contains((string)json_encode($schema), '"unevaluated');
            $namespace = $namespaces[$index] ?? null;
            foreach ($payloads[$index] as $json) {
                try {
                    $ours = $reference->validate('f', json_decode($json, false), $schema) === [];
                } catch (Throwable $throwable) {
                    $findings[] = sprintf('interpreter %s: crashed (%s: %s) — %s', $json, $throwable::class, $throwable->getMessage(), self::encode($schema));
                    continue;
                }
                $expected = $readsUnevaluated ? $ours : $independent->validate(json_decode($json, false), $schemaObject)->isValid();
                if ($ours !== $expected) {
                    $findings[] = sprintf('interpreter %s: DtoValidator %s, the schema %s it — %s', $json, $ours ? 'accepts' : 'refuses', $expected ? 'accepts' : 'refuses', self::encode($schema));
                }
                if ($namespace === null) {
                    continue;
                }
                // Judged as the class only where the component's wire schema names the class (`x-php-schema-of`): a
                // union the generator inlines is judged as written, whatever class it also writes.
                $probeClass = $namespace . '\\' . SoakHarness::probeName('component', $index);
                $probeWire = class_exists($probeClass) ? $probeClass::getOpenApiSchema() : [];
                $isAClass = is_array($probeWire) && is_array($probeWire['properties']['f'] ?? null) && array_key_exists('x-php-schema-of', $probeWire['properties']['f']);
                $asComponentExpected = !$isAClass || $asAComponent === $schema ? $expected : (
                    $readsUnevaluated
                        ? $reference->validate('f', json_decode($json, false), $asAComponent) === []
                        : $independent->validate(json_decode($json, false), $componentObject)->isValid()
                );
                foreach (SoakHarness::SPELLINGS as $spelling => $body) {
                    $verdicts++;
                    $class = $namespace . '\\' . SoakHarness::probeName($spelling, $index);
                    $answer = $harness->accepts(class: $class, json: sprintf($body, $json));
                    if ($answer === ($spelling === 'component' ? $asComponentExpected : $expected)) {
                        continue;
                    }
                    $refusal = $answer === false ? (string)$harness->refusal(class: $class, json: sprintf($body, $json)) : '';
                    $known = $answer !== true ? OpenSoakFindings::explain(spelling: $spelling, message: is_string($answer) ? $answer : $refusal, schema: $schema) : null;
                    if ($known !== null) {
                        $excused[$known] = ($excused[$known] ?? 0) + 1;
                        continue;
                    }
                    $findings[] = sprintf(
                        '%s %s: %s, the schema %s it — %s',
                        $spelling,
                        $json,
                        is_string($answer) ? 'crashed (' . $answer . ')' : ($answer ? 'accepted' : 'refused (' . $refusal . ')'),
                        ($spelling === 'component' ? $asComponentExpected : $expected) ? 'accepts' : 'refuses',
                        self::encode($schema),
                    );
                }
            }
        }

        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '') {
            $lines = array_map(static fn(string $finding): string => str_replace("\n", ' ', $finding), $findings);
            foreach ($excused as $known => $times) {
                $lines[] = sprintf('known (%dx): %s', $times, $known);
            }
            file_put_contents($report, $lines === [] ? '' : implode("\n", $lines) . "\n", FILE_APPEND);
        }
        $generation = array_values(array_filter($findings, static fn(string $finding): bool => str_starts_with($finding, 'generation fails')));
        $wrong = array_values(array_diff($findings, $generation));
        $this->assertSame(
            expected: [],
            actual: [...array_slice($wrong, 0, 15), ...array_slice($generation, 0, 10)],
            message: sprintf('%d of %d verdicts differ from the schema, and %d of %d schemas do not generate (first 15 and 10 shown)', count($wrong), $verdicts, count($generation), $count),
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
     * A random schema over the whole vocabulary.
     *
     * @return array<string, mixed>|bool
     */
    public static function schema(int $depth, bool $memberOfAnAllOf = false): array|bool
    {
        $deep = $depth >= self::MAX_DEPTH;
        $kind = mt_rand(0, $deep ? 4 : 11);

        return match ($kind) {
            0 => self::stringSchema(),
            1 => self::numberSchema(),
            2 => self::enumSchema(),
            3 => self::typeListSchema(),
            4 => $depth > 0 && mt_rand(0, 2) === 0 ? (bool)mt_rand(0, 1) : ['type' => self::maybeNullable(['boolean', 'null'][mt_rand(0, 1)])],
            5, 6 => self::arraySchema(depth: $depth),
            7, 8 => self::objectSchema(depth: $depth, memberOfAnAllOf: $memberOfAnAllOf),
            9 => self::composition(depth: $depth, memberOfAnAllOf: $memberOfAnAllOf),
            10 => self::notSchema(depth: $depth),
            default => self::conditional(depth: $depth),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringSchema(): array
    {
        $schema = ['type' => self::maybeNullable('string')];

        return $schema + self::stringKeywords();
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringKeywords(): array
    {
        $keywords = [];
        // Bounds that leave values between them: the generator refuses a document whose bounds admit nothing.
        if (mt_rand(0, 2) === 0) {
            $keywords['minLength'] = mt_rand(0, 2);
        }
        if (mt_rand(0, 2) === 0) {
            $keywords['maxLength'] = mt_rand(2, 5);
        }
        if (mt_rand(0, 3) === 0) {
            $keywords['pattern'] = array_keys(self::PATTERNS)[mt_rand(0, count(self::PATTERNS) - 1)];
        }
        if (mt_rand(0, 2) === 0) {
            $keywords['format'] = array_keys(self::FORMATS)[mt_rand(0, count(self::FORMATS) - 1)];
        }

        return $keywords;
    }

    /**
     * @return array<string, mixed>
     */
    private static function numberSchema(): array
    {
        $type = mt_rand(0, 1) === 0 ? 'integer' : 'number';

        return ['type' => self::maybeNullable($type)] + self::numberKeywords($type);
    }

    /**
     * @return array<string, mixed>
     */
    private static function numberKeywords(string $type): array
    {
        $keywords = [];
        if (mt_rand(0, 2) === 0) {
            $keywords['minimum'] = mt_rand(-1, 3);
        }
        if (mt_rand(0, 2) === 0) {
            $keywords['maximum'] = mt_rand(4, 10);
        }
        if (mt_rand(0, 4) === 0) {
            $keywords['exclusiveMinimum'] = mt_rand(-2, 2);
        }
        if (mt_rand(0, 4) === 0) {
            $keywords['exclusiveMaximum'] = mt_rand(5, 10);
        }
        if (mt_rand(0, 3) === 0) {
            $keywords['multipleOf'] = $type === 'number' && mt_rand(0, 1) === 0 ? 0.5 : [2, 3][mt_rand(0, 1)];
        }

        return $keywords;
    }

    /**
     * @return array<string, mixed>
     */
    private static function enumSchema(): array
    {
        $pool = [1, 'one', null, true, 2.5, 'a', ['k' => 1], [1, 2]];
        if (mt_rand(0, 3) === 0) {
            return ['const' => $pool[mt_rand(0, count($pool) - 1)]];
        }
        $members = [];
        for ($index = mt_rand(1, 3); $index > 0; $index--) {
            $members[] = $pool[mt_rand(0, count($pool) - 1)];
        }

        return ['enum' => array_values(array_unique($members, SORT_REGULAR))];
    }

    /**
     * @return array<string, mixed>
     */
    private static function typeListSchema(): array
    {
        $types = [['string', 'integer'], ['string', 'number'], ['integer', 'boolean'], ['string', 'array'], ['integer', 'object']][mt_rand(0, 4)];
        if (mt_rand(0, 1) === 0) {
            $types[] = 'null';
        }
        $schema = ['type' => $types];
        if (in_array('string', $types, true)) {
            $schema += self::stringKeywords();
        }
        if (in_array('integer', $types, true) || in_array('number', $types, true)) {
            $schema += self::numberKeywords(in_array('number', $types, true) ? 'number' : 'integer');
        }
        if (in_array('array', $types, true) && mt_rand(0, 1) === 0) {
            $schema['maxItems'] = mt_rand(0, 2);
        }
        if (in_array('object', $types, true) && mt_rand(0, 1) === 0) {
            $schema['minProperties'] = mt_rand(1, 2);
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private static function arraySchema(int $depth): array
    {
        $schema = ['type' => self::maybeNullable('array')];
        $tuple = mt_rand(0, 3) === 0;
        if ($tuple) {
            $schema['prefixItems'] = [self::schema(depth: $depth + 1)];
            if (mt_rand(0, 1) === 0) {
                $schema['prefixItems'][] = self::schema(depth: $depth + 1);
            }
            $choice = mt_rand(0, 2);
            if ($choice === 0) {
                $schema['items'] = false;
            } elseif ($choice === 1) {
                $schema['items'] = self::schema(depth: $depth + 1);
            }
        } elseif (mt_rand(0, 4) > 0) {
            $schema['items'] = self::schema(depth: $depth + 1);
        }
        if (mt_rand(0, 2) === 0) {
            $schema['minItems'] = mt_rand(0, 2);
        }
        if (mt_rand(0, 2) === 0) {
            $schema['maxItems'] = mt_rand(2, 4);
        }
        if (mt_rand(0, 3) === 0) {
            $schema['uniqueItems'] = true;
        }
        if (mt_rand(0, 3) === 0) {
            $schema['contains'] = self::schema(depth: $depth + 1);
            if (mt_rand(0, 1) === 0) {
                // Not 0: opis/json-schema 2.6 refuses `{contains: false, minContains: 0}` for every array,
                // which 2020-12 accepts (no match is enough).
                $schema['minContains'] = mt_rand(1, 2);
            }
            if (mt_rand(0, 1) === 0) {
                $schema['maxContains'] = mt_rand(2, 3);
            }
        }
        if (mt_rand(0, 4) === 0 && !array_key_exists('items', $schema)) {
            $schema['unevaluatedItems'] = mt_rand(0, 1) === 0 ? false : self::schema(depth: $depth + 1);
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private static function objectSchema(int $depth, bool $memberOfAnAllOf): array
    {
        $schema = ['type' => self::maybeNullable('object')];
        $properties = [];
        if (mt_rand(0, 4) > 0) {
            foreach (self::KEYS as $key) {
                if (mt_rand(0, 1) === 0) {
                    $properties[$key] = self::schema(depth: $depth + 1);
                }
            }
        }
        $declared = array_keys($properties);
        if ($properties !== []) {
            $schema['properties'] = $properties;
            $required = array_values(array_filter($declared, static fn(): bool => mt_rand(0, 2) === 0));
            if ($required !== []) {
                $schema['required'] = $required;
            }
        }
        if (mt_rand(0, 3) === 0) {
            $schema['patternProperties'] = ['^x' => self::schema(depth: $depth + 1)];
        }
        if (!$memberOfAnAllOf && mt_rand(0, 3) === 0) {
            $schema['additionalProperties'] = mt_rand(0, 1) === 0 ? false : self::schema(depth: $depth + 1);
        }
        if (mt_rand(0, 5) === 0) {
            $schema['propertyNames'] = mt_rand(0, 1) === 0 ? ['type' => 'string', 'maxLength' => 1] : ['type' => 'string', 'pattern' => '^[a-c]'];
        }
        if (mt_rand(0, 4) === 0) {
            $schema['minProperties'] = mt_rand(1, 2);
        }
        if (mt_rand(0, 4) === 0) {
            $schema['maxProperties'] = mt_rand(2, 3);
        }
        if (count($declared) >= 2 && mt_rand(0, 3) === 0) {
            $schema['dependentRequired'] = [$declared[0] => [$declared[1]]];
        }
        if ($declared !== [] && mt_rand(0, 4) === 0) {
            $schema['dependentSchemas'] = [$declared[0] => ['type' => 'object', 'properties' => [self::KEYS[mt_rand(0, 2)] => self::schema(depth: $depth + 1)], 'minProperties' => mt_rand(1, 2)]];
        }
        if (mt_rand(0, 5) === 0) {
            $schema['unevaluatedProperties'] = mt_rand(0, 1) === 0 ? false : self::schema(depth: $depth + 1);
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private static function composition(int $depth, bool $memberOfAnAllOf): array
    {
        $keyword = ['allOf', 'anyOf', 'oneOf'][mt_rand(0, 2)];
        $members = [];
        for ($index = mt_rand(2, 3); $index > 0; $index--) {
            $members[] = self::schema(depth: $depth + 1, memberOfAnAllOf: $keyword === 'allOf');
        }
        $schema = [$keyword => $members];
        if (mt_rand(0, 3) === 0) {
            $schema['type'] = ['object', 'string', 'integer', 'array'][mt_rand(0, 3)];
        }
        if (mt_rand(0, 4) === 0 && !$memberOfAnAllOf) {
            $schema['unevaluatedProperties'] = false;
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private static function notSchema(int $depth): array
    {
        $schema = ['not' => self::schema(depth: $depth + 1)];
        if (mt_rand(0, 1) === 0) {
            $schema['type'] = self::maybeNullable(['string', 'integer', 'object', 'array'][mt_rand(0, 3)]);
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private static function conditional(int $depth): array
    {
        $schema = ['if' => self::schema(depth: $depth + 1)];
        if (mt_rand(0, 3) > 0) {
            $schema['then'] = self::schema(depth: $depth + 1);
        }
        if (mt_rand(0, 2) > 0) {
            $schema['else'] = self::schema(depth: $depth + 1);
        }

        return $schema;
    }

    /**
     * @return string|list<string>
     */
    private static function maybeNullable(string $type): string|array
    {
        return $type !== 'null' && mt_rand(0, 4) === 0 ? [$type, 'null'] : $type;
    }

    /**
     * Generic values, instances drawn from the schema (valid as far as a best effort goes) and those
     * instances one step off.
     *
     * @param array<string, mixed>|bool $schema
     * @return list<string>
     */
    public static function payloads(array|bool $schema): array
    {
        $generic = self::GENERIC;
        shuffle($generic);
        $payloads = array_slice($generic, 0, 12);
        for ($index = 0; $index < 6; $index++) {
            $instance = self::instance(schema: $schema, depth: 0);
            $payloads[] = self::encode($instance);
            if ($index < 3) {
                $payloads[] = self::encode(self::nudged($instance));
            }
        }

        return array_values(array_unique($payloads));
    }

    /**
     * A value for the schema — valid where the keywords allow a simple draw, a near miss elsewhere.
     *
     * @param array<string, mixed>|bool $schema
     */
    public static function instance(array|bool $schema, int $depth): mixed
    {
        if (is_bool($schema) || $depth > 6) {
            return mt_rand(0, 1) === 0 ? 1 : 'a';
        }
        if (array_key_exists('const', $schema)) {
            return self::jsonValue($schema['const']);
        }
        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            return self::jsonValue($schema['enum'][mt_rand(0, count($schema['enum']) - 1)]);
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                return self::instance(schema: $schema[$keyword][mt_rand(0, count($schema[$keyword]) - 1)], depth: $depth + 1);
            }
        }
        if (is_array($schema['allOf'] ?? null)) {
            return self::mergedInstance(members: $schema['allOf'], depth: $depth);
        }
        if (array_key_exists('if', $schema) && !array_key_exists('type', $schema)) {
            $branch = mt_rand(0, 1) === 0 ? ($schema['then'] ?? $schema['if']) : ($schema['else'] ?? true);

            return self::instance(schema: $branch, depth: $depth + 1);
        }
        $types = (array)($schema['type'] ?? ['string', 'integer', 'object'][mt_rand(0, 2)]);
        $type = $types[mt_rand(0, count($types) - 1)];
        if ($type === 'null' && count($types) > 1 && mt_rand(0, 2) > 0) {
            $type = $types[0];
        }

        return match ($type) {
            'null' => null,
            'boolean' => (bool)mt_rand(0, 1),
            'string' => self::stringInstance($schema),
            'integer', 'number' => self::numberInstance(schema: $schema, integer: $type === 'integer'),
            'array' => self::arrayInstance(schema: $schema, depth: $depth),
            default => self::objectInstance(schema: $schema, depth: $depth),
        };
    }

    /**
     * @param list<array<string, mixed>|bool> $members
     */
    private static function mergedInstance(array $members, int $depth): mixed
    {
        $values = array_map(static fn(array|bool $member): mixed => self::instance(schema: $member, depth: $depth + 1), $members);
        $objects = array_filter($values, static fn(mixed $value): bool => $value instanceof stdClass);
        if (count($objects) < 2) {
            return $values[0];
        }
        $merged = new stdClass();
        foreach ($objects as $object) {
            foreach (get_object_vars($object) as $key => $value) {
                $merged->{$key} = $value;
            }
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function stringInstance(array $schema): string
    {
        $format = $schema['format'] ?? null;
        if (is_string($format) && array_key_exists($format, self::FORMATS) && mt_rand(0, 3) > 0) {
            return self::FORMATS[$format][mt_rand(0, count(self::FORMATS[$format]) - 1)];
        }
        $pattern = $schema['pattern'] ?? null;
        if (is_string($pattern) && array_key_exists($pattern, self::PATTERNS) && mt_rand(0, 3) > 0) {
            return self::PATTERNS[$pattern][mt_rand(0, count(self::PATTERNS[$pattern]) - 1)];
        }
        $minimum = is_int($schema['minLength'] ?? null) ? $schema['minLength'] : 0;
        $maximum = is_int($schema['maxLength'] ?? null) ? $schema['maxLength'] : 4;

        return substr('abcde', 0, mt_rand($minimum, max($minimum, $maximum)));
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function numberInstance(array $schema, bool $integer): int|float
    {
        $low = max((int)($schema['minimum'] ?? -2), is_int($schema['exclusiveMinimum'] ?? null) ? $schema['exclusiveMinimum'] + 1 : -2);
        $high = min((int)($schema['maximum'] ?? 12), is_int($schema['exclusiveMaximum'] ?? null) ? $schema['exclusiveMaximum'] - 1 : 12);
        $value = mt_rand($low, max($low, $high));
        $step = $schema['multipleOf'] ?? null;
        if (is_int($step)) {
            $value -= $value % $step;
        }
        if (!$integer && mt_rand(0, 3) === 0) {
            return $value + 0.5;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<mixed>
     */
    private static function arrayInstance(array $schema, int $depth): array
    {
        $items = [];
        foreach (is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [] as $prefix) {
            $items[] = self::instance(schema: $prefix, depth: $depth + 1);
        }
        $minimum = is_int($schema['minItems'] ?? null) ? $schema['minItems'] : 0;
        $maximum = is_int($schema['maxItems'] ?? null) ? $schema['maxItems'] : 3;
        $count = mt_rand($minimum, max($minimum, $maximum));
        $itemSchema = $schema['items'] ?? ($schema['contains'] ?? true);
        while (count($items) < $count && $itemSchema !== false) {
            $items[] = self::instance(schema: $itemSchema, depth: $depth + 1);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function objectInstance(array $schema, int $depth): stdClass
    {
        $object = new stdClass();
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        foreach ($properties as $key => $property) {
            if (in_array($key, $required, true) || mt_rand(0, 1) === 0) {
                $object->{$key} = self::instance(schema: $property, depth: $depth + 1);
            }
        }
        if (is_array($schema['patternProperties'] ?? null) && mt_rand(0, 1) === 0) {
            $object->x1 = self::instance(schema: $schema['patternProperties']['^x'], depth: $depth + 1);
        }

        return $object;
    }

    /**
     * The instance one step off: an extra key, an extra item, a number moved by one, a string grown by one.
     */
    private static function nudged(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $nudged = clone $value;
            $keys = array_keys(get_object_vars($value));
            if ($keys !== [] && mt_rand(0, 1) === 0) {
                $nudged->{$keys[0]} = self::nudged($value->{$keys[0]});
            } else {
                $nudged->{['b', 'c', 'z', 'x2'][mt_rand(0, 3)]} = [1, 'a', null][mt_rand(0, 2)];
            }

            return $nudged;
        }
        if (is_array($value)) {
            $value[] = $value === [] ? 1 : $value[0];

            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value + (mt_rand(0, 1) === 0 ? 1 : -1);
        }
        if (is_string($value)) {
            return $value . 'b';
        }

        return $value === null ? 0 : null;
    }

    /**
     * The schema as opis/json-schema parses it: a boolean member of a composition, which opis refuses to
     * parse (`allOf contains false schema`), written as the object schema it equals — `{}` for `true`,
     * `{not: {}}` for `false`.
     */
    public static function forOpis(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $rewritten = [];
        foreach ($node as $key => $value) {
            if (in_array($key, ['enum', 'const'], true)) {
                $rewritten[$key] = $value;
            } elseif (in_array($key, ['allOf', 'anyOf', 'oneOf'], true) && is_array($value)) {
                $rewritten[$key] = array_map(static fn(mixed $member): mixed => is_bool($member) ? ($member ? ['not' => ['not' => new stdClass()]] : ['not' => new stdClass()]) : self::forOpis($member), $value);
            } else {
                $rewritten[$key] = self::forOpis($value);
            }
        }

        return $rewritten;
    }

    /** A PHP array of the schema's data as a JSON value: a map as an object. */
    private static function jsonValue(mixed $value): mixed
    {
        if (is_array($value) && !array_is_list($value)) {
            return (object)$value;
        }

        return $value;
    }

    private static function encode(mixed $value): string
    {
        return (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
