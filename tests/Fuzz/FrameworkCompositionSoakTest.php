<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The compositions of {@see CompositionSoakTest} — `allOf` / `anyOf` / `oneOf` nested up to three deep — through
 * EVERY mode, runtime the reference: each must generate where runtime does, and judge each payload as runtime
 * judges it, as a property and as a list item, through the mode's own request entry. {@see CompositionSoakTest}
 * generated runtime only, so a document the four framework modes refused to generate never showed: an `allOf`
 * branch restating a property with a class that includes the parent's (`items: WidgetRead` over `items:
 * Widget`) stopped them with a "merge conflict" until 5.3.4. The grammar here adds that family — a property
 * restated as its own class, a class that includes it, a list of either, an unrelated class, a scalar.
 *
 *     SOAK_SCHEMAS=100000 SOAK_SEED=7 vendor/bin/phpunit tests/Fuzz/FrameworkCompositionSoakTest.php
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class FrameworkCompositionSoakTest extends TestCase
{
    use JudgesEveryModeAsRuntimeDoes;

    private const int DEFAULT_SCHEMAS = 60;
    private const int DEFAULT_BATCH = 30;

    /** The classes the restatement family names: a class, one that includes it, an unrelated one, a holder. */
    private const array RESTATEMENT_HELPERS = [
        'Widget' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'tint' => ['type' => 'string']]],
        'WidgetRead' => ['allOf' => [['$ref' => self::REF_PREFIX . 'Widget'], ['type' => 'object', 'required' => ['tint']]]],
        'WidgetReadMore' => ['allOf' => [['$ref' => self::REF_PREFIX . 'WidgetRead'], ['type' => 'object', 'required' => ['name']]]],
        'Gadget' => ['type' => 'object', 'required' => ['tint'], 'properties' => ['tint' => ['type' => 'integer']]],
        // `Three` open: what a closed class means beside another `allOf` member in every framework mode — the
        // generator's documented reading, "inherited properties are no extra ones" (see `withOpenClosedAllOfMembers()`).
        'Five' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => ['integer', 'null']]]],
        // Recursive: a union branch naming its own component beside a fragment, directly and through another class.
        'Tree' => [
            'type' => 'object',
            'properties' => [
                'v' => ['type' => 'integer'],
                'child' => ['oneOf' => [['allOf' => [['$ref' => self::REF_PREFIX . 'Tree'], ['required' => ['v']]]], ['type' => 'null']]],
            ],
        ],
        'Bough' => [
            'type' => 'object',
            'properties' => [
                'v' => ['type' => 'integer'],
                'child' => ['anyOf' => [['allOf' => [['$ref' => self::REF_PREFIX . 'Bough'], ['type' => 'object', 'properties' => ['y' => ['type' => 'integer']]]]], ['type' => 'string']]],
            ],
        ],
        'Root' => [
            'type' => 'object',
            'properties' => [
                'v' => ['type' => 'integer'],
                'child' => ['oneOf' => [['allOf' => [['$ref' => self::REF_PREFIX . 'Stem'], ['required' => ['v']]]], ['type' => 'null']]],
            ],
        ],
        'Stem' => ['type' => 'object', 'properties' => ['v' => ['type' => 'integer'], 'back' => ['$ref' => self::REF_PREFIX . 'Root']]],
        'Holder' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Widget']],
                'one' => ['$ref' => self::REF_PREFIX . 'Widget'],
            ],
        ],
    ];

    /** A restated property: the same class, one that includes it, a list of either, an unrelated class, a scalar. */
    private const array RESTATEMENTS = [
        ['items', ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Widget']]],
        ['items', ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'WidgetRead']]],
        ['items', ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'WidgetReadMore']]],
        ['items', ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Gadget']]],
        ['one', ['$ref' => self::REF_PREFIX . 'WidgetRead']],
        ['one', ['$ref' => self::REF_PREFIX . 'Gadget']],
        ['one', ['type' => 'integer']],
    ];

    /** Payloads that tell the restated classes apart. */
    private const array RESTATEMENT_PAYLOADS = [
        '{"items":[{"name":"a","tint":"red"}]}',
        '{"items":[{"name":"a"}]}',
        '{"items":[{"tint":"red"}]}',
        '{"items":[{"tint":5}]}',
        '{"one":{"name":"a","tint":"red"}}',
        '{"one":{"name":"a"}}',
        '{"one":{"tint":5}}',
        '{"one":5}',
    ];

    /**
     * Every disagreement this soak found, shrunk to its schema and the body that showed it (5.3.4): each stays
     * judged as runtime judges it, in every mode, on every run of the suite. JSON, as the shrinking wrote it.
     *
     * @var list<array{string, string}>
     */
    private const array REGRESSIONS = [
        // An `allOf` declaring `a` as a string and as an integer: generated as `mixed`, any value refused.
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"string"}}},{"type":"object","properties":{"a":{"type":"integer"}}}]}', '{"a":"s"}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"string"}}},{"type":"object","properties":{"a":{"type":"integer"}}}]}', '{}'],
        // A narrower item class restated under `allOf`.
        ['{"allOf":[{"$ref":"#/components/schemas/Holder"},{"type":"object","properties":{"items":{"type":"array","items":{"$ref":"#/components/schemas/WidgetRead"}}}}]}', '{"items":[{"name":"a"}]}'],
        // laravel: union members that are nested unions with keywords beside, an `allOf` of a reference, assertions only.
        ['{"anyOf":[{"oneOf":[{"properties":{}}],"not":{"type":"object","required":["b"]}}],"type":["object","null"]}', '{"b":{},"x":[]}'],
        ['{"oneOf":[{"properties":{}},{"allOf":[{"$ref":"#/components/schemas/Two"}],"not":{"type":"object","required":["y"]}}],"type":["object","null"]}', '{"b":{},"x":[]}'],
        ['{"oneOf":[{"properties":{}},{"allOf":[{"$ref":"#/components/schemas/One"}],"type":["object","null"]}],"type":"object"}', '{"a":{},"x":2}'],
        ['{"anyOf":[{"required":["x"]},{"$ref":"#/components/schemas/Three"}],"type":"object"}', '{"a":"s"}'],
        ['{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/One"},{"anyOf":[{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/Three"}]}]},{"properties":{}}],"type":["object","null"]}', '{}'],
        // yii3: an `allOf` inside a `oneOf` branch, nested references, clashing fragments.
        ['{"allOf":[{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/Four"}],"type":["object","null"]},{"$ref":"#/components/schemas/One"}]},{"properties":{}}]}', '{}'],
        ['{"oneOf":[{"allOf":[{"oneOf":[{"properties":{}},{"$ref":"#/components/schemas/Four"}]},{"oneOf":[{"properties":{}},{"required":["x"]}]}],"type":"object"},{"properties":{}}]}', '{"y":null,"z":-1}'],
        ['{"oneOf":[{"allOf":[{"unevaluatedProperties":false}],"type":"object"},{"additionalProperties":{"type":"integer"}}]}', '{"x":2,"y":-1}'],
        // A branch asserting nothing (`{properties: {}}`) counts as matching.
        ['{"oneOf":[{"type":"string"},{"oneOf":[{"properties":{}},{"$ref":"#/components/schemas/Four"}]}]}', '{"y":1}'],
        ['{"oneOf":[{"oneOf":[{"type":"object","properties":{"x":{"type":"integer","minimum":0}},"additionalProperties":false},{"oneOf":[{"$ref":"#/components/schemas/One"}],"properties":{"b":{"type":["integer","null"]}}}]},{"$ref":"#/components/schemas/One"}]}', '{"a":1,"b":{},"z":"one"}'],
        // Both Laravel modes: `[]` beside an `allOf` or a union asking for an object.
        ['{"allOf":[{"$ref":"#/components/schemas/One"}],"minProperties":2}', '[]'],
        ['{"oneOf":[{"type":"object","properties":{"x":{"type":["integer","null"]}}},{"$ref":"#/components/schemas/Two"}],"minProperties":1}', '[]'],
        ['{"allOf":[{"properties":{}},{"anyOf":[{"type":"object"}],"minProperties":1}]}', '[]'],
        // symfony: `minProperties` beside a class, a union branch's `allOf`, nested class references, `Type('array')`.
        ['{"allOf":[{"$ref":"#/components/schemas/Three"},{"minProperties":1}]}', '{"a":"s"}'],
        ['{"allOf":[{"properties":{}},{"oneOf":[{"type":"object","properties":{"y":true}}],"minProperties":2}],"properties":{"a":{"type":"integer"}}}', '{"a":1,"y":{}}'],
        ['{"oneOf":[{"$ref":"#/components/schemas/One"},{"allOf":[{"type":"object","properties":{"y":{"type":"integer"}},"required":["y"]}],"then":{"type":"object","properties":{"a":{"type":"integer"}}}}]}', '{"a":1,"b":[]}'],
        ['{"oneOf":[{"anyOf":[{"allOf":[{"properties":{"x":{"type":"integer","minimum":0}},"required":["x"]}],"type":"object"}],"type":"object"},{"$ref":"#/components/schemas/Four"}]}', '{"y":null}'],
        ['{"oneOf":[{"type":"object","properties":{"z":{"type":"integer"}}},{"allOf":[{"$ref":"#/components/schemas/Two"},{"properties":{"y":{"type":["integer","null"]}}}]}]}', '{"z":-1}'],
        ['{"allOf":[{"$ref":"#/components/schemas/Two"},{"oneOf":[{"oneOf":[{"$ref":"#/components/schemas/Four"}],"type":"object"}],"then":{"type":"object","properties":{"x":{"type":"integer"}}}}]}', '{"x":1}'],
        ['{"anyOf":[{"$ref":"#/components/schemas/One"},{"oneOf":[{"$ref":"#/components/schemas/Three"},{"type":"object","properties":{"y":true}}],"type":"object","properties":{"a":{"type":"string","maxLength":1}}}],"unevaluatedProperties":false}', '{"a":1}'],
        // A property merged from two fragments admits null only where both do.
        ['{"anyOf":[{"allOf":[{"properties":{"a":{"type":["integer","null"]}},"required":["a"]},{"$ref":"#/components/schemas/One"}]},{"type":"object"}]}', '{"a":null,"y":1}'],
        // `unevaluatedProperties` beside fragments that evaluate keys; `if` / `then` kept together.
        ['{"allOf":[{"anyOf":[{"properties":{}},{"$ref":"#/components/schemas/Three"}]},{"anyOf":[{"anyOf":[{"type":"object","required":["z"]},{"type":"object","properties":{"a":{"type":"integer","minimum":0}}}]}],"unevaluatedProperties":false}]}', '{"a":2}'],
        ['{"allOf":[{"if":{"type":"object","required":["z"]}},{"anyOf":[{"$ref":"#/components/schemas/Four"},{"$ref":"#/components/schemas/Three"}],"if":{"type":"object","required":["b"]},"then":{"type":"object","properties":{"b":{"type":"integer"}}}}],"unevaluatedProperties":false}', '{"b":1,"y":1}'],
        ['{"allOf":[{"$ref":"#/components/schemas/Four"},{"anyOf":[{"properties":{"a":{"type":"integer"}}},{"allOf":[{"$ref":"#/components/schemas/Four"},{"$ref":"#/components/schemas/Two"}]}]}],"unevaluatedProperties":false}', '{"a":-1}'],
        ['{"allOf":[{"allOf":[{"anyOf":[{"properties":{"x":{"type":"integer"}}}],"not":{"type":"object","required":["z"]}}],"unevaluatedProperties":false},{"$ref":"#/components/schemas/Two"}]}', '{"x":-1}'],
        // symfony: a component member of two unions listing their members redeclares the list.
        ['{"anyOf":[{"$ref":"#/components/schemas/Four"},{"$ref":"#/components/schemas/Four"}]}', '{"y":1}'],
        ['{"oneOf":[{"type":"object","properties":{"x":{"type":"integer"}}},{"$ref":"#/components/schemas/Four"},{"type":"object","properties":{"z":{"type":"integer"}}}]}', '{"y":1}'],
        // A property declared `true` is no additional one; `unevaluatedProperties` where a shadow cannot know.
        ['{"oneOf":[{"allOf":[{"properties":{"a":{"enum":[1,"one"]},"x":true},"additionalProperties":false},{"oneOf":[{"$ref":"#/components/schemas/One"},{"$ref":"#/components/schemas/Three"}]}]},{"$ref":"#/components/schemas/Three"}]}', '{"a":1,"x":"one"}'],
        ['{"anyOf":[{"allOf":[{"properties":{"b":true},"additionalProperties":{"type":"integer"}},{"oneOf":[{"type":"object"}],"properties":{}}]},{"type":"object","properties":{"b":{"type":"string"}}}]}', '{"b":{}}'],
        ['{"anyOf":[{"allOf":[{"properties":{}},{"oneOf":[{"type":"object","properties":{"b":true},"additionalProperties":{"type":"integer"}},{"$ref":"#/components/schemas/Three"}]}]},{"$ref":"#/components/schemas/Five"}]}', '{"b":"one","x":-1}'],
        ['{"allOf":[{"$ref":"#/components/schemas/One"},{"anyOf":[{"$ref":"#/components/schemas/Four"},{"oneOf":[{"$ref":"#/components/schemas/Two"},{"required":["b"]}]}]}],"unevaluatedProperties":false}', '{"y":null}'],
        ['{"allOf":[{"properties":{}},{"anyOf":[{"$ref":"#/components/schemas/Two"},{"oneOf":[{"type":"object"}],"not":{"type":"object","required":["b"]}}]}],"unevaluatedProperties":false}', '{"x":2}'],
        // laravel: a union member whose fold checks nothing matches every object.
        ['{"anyOf":[{"type":"object","properties":{"z":true}},{"type":"object","properties":{"z":true}}]}', '{}'],
        ['{"oneOf":[{"$ref":"#/components/schemas/Two"},{"oneOf":[{"type":"object","properties":{"a":{"type":"integer"}}},{"type":"object","properties":{"b":{"type":"integer"}}}]}]}', '{"x":1}'],
        ['{"oneOf":[{"type":"object","properties":{"z":{"type":"integer"}}},{"$ref":"#/components/schemas/Two"}]}', '{"x":1}'],
        // Recursive components whose union branch is `allOf: [$ref to itself, fragment]`: generation overflowed the stack.
        ['{"$ref":"#/components/schemas/Tree"}', '{"v":1}'],
        ['{"$ref":"#/components/schemas/Tree"}', '{"child":{"v":2}}'],
        ['{"$ref":"#/components/schemas/Tree"}', '{"child":{"child":{"v":"x"}}}'],
        ['{"$ref":"#/components/schemas/Tree"}', '{"child":"s"}'],
        ['{"$ref":"#/components/schemas/Bough"}', '{"v":1}'],
        ['{"$ref":"#/components/schemas/Bough"}', '{"child":{"v":2}}'],
        ['{"$ref":"#/components/schemas/Bough"}', '{"child":{"child":{"v":"x"}}}'],
        ['{"$ref":"#/components/schemas/Bough"}', '{"child":"s"}'],
        ['{"$ref":"#/components/schemas/Root"}', '{"v":1}'],
        ['{"$ref":"#/components/schemas/Root"}', '{"child":{"v":2}}'],
        ['{"$ref":"#/components/schemas/Root"}', '{"child":{"child":{"v":"x"}}}'],
        ['{"$ref":"#/components/schemas/Root"}', '{"child":"s"}'],
        // Inline `allOf` fragments disagreeing on `additionalProperties`: the later one decides, over every declared key.
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]}', '{"a":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]}', '{"b":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]}', '{"b":"s"}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]}', '{"c":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":{"type":"integer"}}]}', '{"a":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":{"type":"integer"}}]}', '{"b":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":{"type":"integer"}}]}', '{"b":"s"}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":{"type":"integer"}}]}', '{"c":1}'],
        ['{"oneOf":[{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]},{"type":"string"}]}', '{"a":1}'],
        ['{"oneOf":[{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]},{"type":"string"}]}', '{"b":1}'],
        ['{"oneOf":[{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]},{"type":"string"}]}', '{"b":"s"}'],
        ['{"oneOf":[{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]},{"type":"string"}]}', '{"c":1}'],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-framework-composition-soak';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testEveryModeJudgesACompositionAsRuntimeDoes(int $seed, int $count): void
    {
        mt_srand($seed);
        $schemas = [];
        for ($index = 0; $index < $count; $index++) {
            if (mt_rand(0, 4) === 0) {
                [$name, $restated] = self::RESTATEMENTS[mt_rand(0, count(self::RESTATEMENTS) - 1)];
                $schemas[$index] = ['allOf' => [['$ref' => self::REF_PREFIX . 'Holder'], ['type' => 'object', 'properties' => [$name => $restated]]]];
                continue;
            }
            $schemas[$index] = self::withOpenClosedAllOfMembers(self::grammar('composition', 0));
        }
        $payloads = [...self::grammar('payloads'), ...self::RESTATEMENT_PAYLOADS];
        mt_srand();

        $findings = $this->findings(schemas: $schemas, payloads: array_fill_keys(array_keys($schemas), $payloads), key: (string)$seed);

        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '' && $findings !== []) {
            file_put_contents($report, implode("\n", $findings) . "\n", FILE_APPEND);
        }
        $this->assertSame([], array_slice($findings, 0, 15), sprintf('%d finding(s)', count($findings)));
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

    public function testEveryFindingStaysFixed(): void
    {
        $schemas = array_map(static fn(array $regression): mixed => json_decode($regression[0], true), self::REGRESSIONS);
        $payloads = array_values(array_unique([...array_map(static fn(array $regression): string => $regression[1], self::REGRESSIONS), '{}', '[]', '{"a":1}']));

        $this->assertSame([], $this->findings(schemas: $schemas, payloads: array_fill_keys(array_keys($schemas), $payloads), key: 'regressions'));
    }

    public function testShrinkOneFinding(): void
    {
        $this->shrinkOneFinding();
    }

    /**
     * The closed helper `Three` as a direct member of an `allOf` beside others, read as `Five`, the same class
     * open. The framework modes merge an `allOf` into one class, whose properties are no extra keys for a closed
     * member — the generator's documented reading, which plain JSON Schema and so runtime do not share
     * ({@see CompositionSoakTest} keeps closed objects out of an `allOf` for the same reason).
     */
    private static function withOpenClosedAllOfMembers(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $result = [];
        foreach ($node as $key => $value) {
            $value = self::withOpenClosedAllOfMembers($value);
            if ($key === 'allOf' && is_array($value) && count($value) > 1) {
                $value = array_map(
                    static fn(mixed $member): mixed => $member === ['$ref' => self::REF_PREFIX . 'Three'] ? ['$ref' => self::REF_PREFIX . 'Five'] : $member,
                    $value,
                );
            }
            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * The grammar of {@see CompositionSoakTest}, called as it is: one grammar, two soaks.
     */
    private static function grammar(string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod(CompositionSoakTest::class, $method))->invoke(null, ...$arguments);
    }

    /**
     * The helpers of {@see CompositionSoakTest} and the classes the restatement family names.
     *
     * @return array<string, mixed>
     */
    private static function helperComponents(): array
    {
        /** @var array<string, mixed> $helpers */
        $helpers = (new ReflectionClass(CompositionSoakTest::class))->getConstant('HELPERS');

        return [...$helpers, ...self::RESTATEMENT_HELPERS];
    }
}
