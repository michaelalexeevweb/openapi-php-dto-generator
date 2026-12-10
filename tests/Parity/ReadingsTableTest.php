<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Every documented reading the generator gives an OpenAPI schema where plain JSON Schema 2020-12 would say
 * something else — or where the reading is a choice worth pinning — as one row: the schema of a property
 * `f`, a payload, the verdict and the reason (README.validation.md, README.support-matrix.md,
 * `SchemaNormalizer`). Each row is generated into a runtime document of its OpenAPI version and driven
 * through the real `DtoDeserializer`, so the table is measured, not believed. Rows come in pairs where one
 * side alone would pass for a keyword that accepts everything.
 */
final class ReadingsTableTest extends TestCase
{
    private const array HELPERS = [
        'Hue' => ['type' => 'string', 'enum' => ['red', 'teal']],
        'Bag' => ['properties' => ['a' => ['type' => 'integer']]],
        'Base' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
        'Child' => ['allOf' => [['$ref' => '#/components/schemas/Base']], 'type' => 'object', 'properties' => ['b' => ['type' => 'integer']], 'additionalProperties' => false],
    ];

    /** @var array<string, string> OpenAPI version => namespace generated in this process */
    private static array $namespaces = [];

    public static function tearDownAfterClass(): void
    {
        SoakHarness::deleteRecursively(self::outputDirectory());
        self::$namespaces = [];
    }

    #[DataProvider('readings')]
    public function testTheReadingHolds(string $version, array $schema, string $payload, bool $accepted, string $reason): void
    {
        $harness = new SoakHarness(self::outputDirectory());
        $namespace = self::generated(harness: $harness, version: $version);
        $row = 'Row' . self::rowIndex(version: $version, schema: $schema);

        $answer = $harness->accepts(class: $namespace . '\\' . $row, json: sprintf('{"f":%s}', $payload));

        $this->assertSame(
            expected: $accepted,
            actual: $answer,
            message: sprintf('%s %s for f: %s — %s', $version, $payload, json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $reason),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string, 3: bool, 4: string}>
     */
    public static function readings(): iterable
    {
        foreach (self::rows() as $name => $row) {
            yield $name => $row;
        }
    }

    /**
     * version, schema of `f`, payload of `f` (JSON), accepted, reason.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: bool, 4: string}>
     */
    private static function rows(): array
    {
        $hue = ['$ref' => '#/components/schemas/Hue'];

        return [
            '3.0 nullable admits null' => ['3.0.3', ['type' => 'string', 'nullable' => true], 'null', true, '3.0 `nullable: true` adds null to the type'],
            '3.0 without nullable refuses null' => ['3.0.3', ['type' => 'string'], 'null', false, 'no `nullable`, no null'],
            '3.0 nullable beside an enum admits null' => ['3.0.3', ['type' => 'string', 'nullable' => true, 'enum' => ['red']], 'null', true, 'deliberate deviation: `nullable` beside an `enum` means "one of these, or null" (README.validation)'],
            '3.0 nullable enum still checks its members' => ['3.0.3', ['type' => 'string', 'nullable' => true, 'enum' => ['red']], '"blue"', false, 'members other than null are still checked'],
            '3.1 null in the type list, not in the enum' => ['3.1.0', ['type' => ['string', 'null'], 'enum' => ['red']], 'null', false, 'plain JSON Schema: the `enum` must list null itself'],
            '3.1 null in the type list and the enum' => ['3.1.0', ['type' => ['string', 'null'], 'enum' => ['red', null]], 'null', true, 'the `enum` lists null'],
            '3.0 nullable beside a $ref is honoured' => ['3.0.3', $hue + ['nullable' => true], 'null', true, 'deliberate deviation: keywords beside a 3.0 `$ref` are honoured, not ignored'],
            '3.0 $ref without nullable refuses null' => ['3.0.3', $hue, 'null', false, 'the referenced enum has no null'],
            '3.0 nullable fragment beside a lone $ref' => ['3.0.3', ['allOf' => [$hue, ['nullable' => true]]], 'null', true, '`allOf: [{$ref}, {nullable: true}]` reads as the nullable reference'],
            '3.1 null pair of a $ref' => ['3.1.0', ['anyOf' => [$hue, ['type' => 'null']]], 'null', true, '`anyOf: [{$ref: X}, {type: null}]` is the nullable reference'],
            '3.1 null pair of a $ref checks the reference' => ['3.1.0', ['anyOf' => [$hue, ['type' => 'null']]], '"blue"', false, 'a non-null value is the referenced enum'],
            '3.0 exclusiveMinimum true excludes the bound' => ['3.0.3', ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true], '5', false, '3.0 boolean `exclusiveMinimum: true` beside `minimum` is the numeric `exclusiveMinimum`'],
            '3.0 exclusiveMinimum true admits above the bound' => ['3.0.3', ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true], '6', true, 'only the bound itself is excluded'],
            '3.0 exclusiveMaximum true excludes the bound' => ['3.0.3', ['type' => 'number', 'maximum' => 5, 'exclusiveMaximum' => true], '5', false, '3.0 boolean `exclusiveMaximum: true` beside `maximum`'],
            '3.0 exclusiveMinimum false keeps the bound inclusive' => ['3.0.3', ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => false], '5', true, 'a `false` flag says nothing'],
            '3.0 a lone exclusiveMinimum flag says nothing' => ['3.0.3', ['type' => 'integer', 'exclusiveMinimum' => true], '-100', true, 'a flag without its `minimum` bounds nothing'],
            '3.1 a lone exclusiveMinimum flag says nothing' => ['3.1.0', ['type' => 'integer', 'exclusiveMinimum' => true], '-100', true, 'the flag has one reading in a 3.1 document too'],
            '3.1 numeric exclusiveMinimum excludes the bound' => ['3.1.0', ['type' => 'integer', 'exclusiveMinimum' => 5], '5', false, '2020-12 numeric `exclusiveMinimum`'],
            'a bound written as a string is the number' => ['3.1.0', ['type' => 'integer', 'minimum' => '5'], '4', false, '`minimum: "5"` is `minimum: 5` (`DtoSchemaKeywords::withCanonicalNumbers()`)'],
            'a bound written as a string admits the bound' => ['3.1.0', ['type' => 'integer', 'minimum' => '5'], '5', true, 'inclusive as the number is'],
            // Pinned for a COMPONENT only: written inline, the same schema still takes "abc" as plain JSON
            // Schema does (an open soak finding — the spelling decides the verdict).
            'properties without type reads as an object' => ['3.1.0', ['$ref' => '#/components/schemas/Bag'], '"abc"', false, 'a component with `properties` and no `type` is a class, read as an object; plain JSON Schema would accept a string'],
            'properties without type checks the object' => ['3.1.0', ['$ref' => '#/components/schemas/Bag'], '{"a":"x"}', false, 'its properties are checked'],
            'properties without type accepts its object' => ['3.1.0', ['$ref' => '#/components/schemas/Bag'], '{"a":1}', true, 'a valid object'],
            'inherited properties are no extra ones' => ['3.1.0', ['$ref' => '#/components/schemas/Child'], '{"a":1,"b":2}', true, '`additionalProperties: false` beside an `allOf` sees the names its parents declare; plain JSON Schema would refuse `a`'],
            'an allOf child still refuses a truly extra key' => ['3.1.0', ['$ref' => '#/components/schemas/Child'], '{"a":1,"c":3}', false, '`c` is declared by no member'],
            'a format on a non-string type says nothing' => ['3.1.0', ['type' => 'integer', 'format' => 'email'], '5', true, 'a string format on a schema whose `type` admits no string says nothing'],
            'an integer with a zero fraction is an integer' => ['3.1.0', ['type' => 'integer'], '42.0', true, '2020-12 §6.1.1: `42.0` is a valid integer'],
            'an integer with a fraction is not' => ['3.1.0', ['type' => 'integer'], '42.5', false, 'a real fraction'],
            'multipleOf is decimal' => ['3.1.0', ['type' => 'number', 'multipleOf' => 0.1], '0.3', true, '0.3 is a multiple of 0.1 at its shortest decimal spelling'],
            'multipleOf is decimal and still refuses' => ['3.1.0', ['type' => 'number', 'multipleOf' => 0.1], '0.35', false, '0.35 is not'],
            'an integer bound is exact past 2^53' => ['3.1.0', ['type' => 'integer', 'maximum' => 9007199254740992], '9007199254740993', false, 'compared as integers, not through a float'],
            'a lowercase t and z date-time is accepted' => ['3.1.0', ['type' => 'string', 'format' => 'date-time'], '"2026-03-10t12:00:00z"', true, 'RFC 3339 §5.6 allows `t` and `z` in lower case'],
            'a date-time offset without a colon is refused' => ['3.1.0', ['type' => 'string', 'format' => 'date-time'], '"2026-03-10T12:00:00+0200"', false, 'an offset must be HH:MM'],
            'a date-time with no offset is accepted' => ['3.1.0', ['type' => 'string', 'format' => 'date-time'], '"2026-03-10T12:00:00"', true, 'documented lenient reading: no offset accepted (README.support-matrix)'],
            'a false property schema refuses the key' => ['3.1.0', ['type' => 'object', 'properties' => ['a' => false]], '{"a":1}', false, 'a boolean is a schema: `false` accepts nothing'],
            'a false property schema allows its absence' => ['3.1.0', ['type' => 'object', 'properties' => ['a' => false]], '{}', true, 'nothing to judge when the key is absent'],
            'items false closes a tuple' => ['3.1.0', ['type' => 'array', 'prefixItems' => [['type' => 'integer']], 'items' => false], '[1,2]', false, 'an item past the declared positions is refused'],
            'items false admits the tuple itself' => ['3.1.0', ['type' => 'array', 'prefixItems' => [['type' => 'integer']], 'items' => false], '[1]', true, 'the declared position'],
            'an empty schema marks its keys evaluated' => ['3.1.0', ['type' => 'object', 'additionalProperties' => new stdClass(), 'unevaluatedProperties' => false], '{"z":1}', true, '`additionalProperties: {}` evaluates `z`, so `unevaluatedProperties: false` passes'],
            'const compares 1 and 1.0 as one number' => ['3.1.0', ['const' => 1], '1.0', true, 'JSON values: 1 and 1.0 are equal'],
            'const tells a number from a string' => ['3.1.0', ['const' => 1], '"1"', false, 'strings are distinct from numbers'],
            'a PCRE-only escape keeps its PCRE meaning' => ['3.1.0', ['type' => 'string', 'pattern' => '^\h$'], '" "', true, '`\h` is horizontal whitespace, as PHP reads it (with a warning)'],
            'idn-email takes a Unicode domain' => ['3.1.0', ['type' => 'string', 'format' => 'idn-email'], '"a@пример.рф"', true, '`idn-email` means the domain too'],
            'email stays ASCII' => ['3.1.0', ['type' => 'string', 'format' => 'email'], '"a@пример.рф"', false, 'plain `email` is ASCII-only'],
            'uri-reference is permissive' => ['3.1.0', ['type' => 'string', 'format' => 'uri-reference'], '"not_a_uri"', true, 'a relative reference is legal'],
            'uri is strict' => ['3.1.0', ['type' => 'string', 'format' => 'uri'], '"not_a_uri"', false, 'an absolute URI needs a scheme'],
            '3.0 example is an annotation' => ['3.0.3', ['type' => 'integer', 'example' => 'x'], '5', true, '`example` asserts nothing'],
            '3.1 examples is an annotation' => ['3.1.0', ['type' => 'integer', 'examples' => ['x']], '5', true, '`examples` asserts nothing'],
        ];
    }

    private static function rowIndex(string $version, array $schema): int
    {
        $index = 0;
        foreach (self::rows() as $row) {
            if ($row[0] !== $version) {
                continue;
            }
            if (json_encode($row[1]) === json_encode($schema)) {
                return $index;
            }
            $index++;
        }

        return -1;
    }

    private static function generated(SoakHarness $harness, string $version): string
    {
        if (array_key_exists($version, self::$namespaces)) {
            return self::$namespaces[$version];
        }
        $components = self::HELPERS;
        $index = 0;
        $seen = [];
        foreach (self::rows() as $row) {
            if ($row[0] !== $version) {
                continue;
            }
            // Rows sharing a schema share its class: the index is the schema's first row of this version.
            $key = json_encode($row[1]);
            if (array_key_exists((string)$key, $seen)) {
                $index++;
                continue;
            }
            $seen[(string)$key] = true;
            $components['Row' . $index] = ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $row[1]]];
            $index++;
        }
        $namespace = 'Readings' . str_replace('.', '', $version) . getmypid();
        $harness->generate(components: $components, namespace: $namespace, openApiVersion: $version);

        return self::$namespaces[$version] = $namespace;
    }

    private static function outputDirectory(): string
    {
        return __DIR__ . '/output-readings';
    }
}
