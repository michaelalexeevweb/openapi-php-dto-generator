<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `unevaluatedProperties` / `unevaluatedItems` against answers written by hand from JSON Schema 2020-12
 * (Core §11.2, §11.3; annotation collection §7.7.1): a key or an item counts as evaluated only through a
 * subschema that PASSED — a failing `anyOf` / `oneOf` branch, a failing `if` and an `else` not taken
 * contribute nothing — and through every passing subschema applied to the same instance, behind a
 * `$ref` too. A subschema does not see the keys its siblings evaluate.
 *
 * `KeywordSoakTest` takes its expected answer for these keywords from `DtoValidator`, so a bug both
 * paths share is invisible there. Here nothing is derived from the generator. Where the official
 * JSON-Schema-Test-Suite (tests/fixtures/json-schema-test-suite) has the same shape, the case names
 * its group.
 *
 * Every case is the schema of the property `f` of `Probe`; every mode answers through its real framework.
 */
final class UnevaluatedTruthTableParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string REF = '#/components/schemas/';

    /** README.support-matrix, the `additionalProperties: false` / `unevaluatedProperties: false` on a DTO-shaped schema row. */
    private const string CLOSED_OBJECT = 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)';

    /**
     * What a mode answers otherwise, and why — per case, payload and mode. Each is the closed-object
     * boundary of symfony and yii3: the serializer / hydrator fills the declared properties only (the
     * keys of `if` / `then` / `else` and of `delta` are declared nowhere on the class), a closure inside
     * an `allOf` member merged into one class is not judged, and an `unevaluatedProperties` beside a
     * class branch is left out of the interpreter (`InterpreterConstraintFilter`). README's
     * `validateOpenApiBody()` recipe judges all of them on the body.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private const array KNOWN_DIVERGENCES = [
        'keys evaluated behind nested references' => [
            '{"alpha":"x","delta":1}' => ['symfony' => self::CLOSED_OBJECT, 'yii3' => self::CLOSED_OBJECT],
        ],
        'anyOf behind a reference' => [
            '{"alpha":"x","beta":"y"}' => ['yii3' => self::CLOSED_OBJECT],
        ],
        'a declared property named by digits' => [
            '{"7":1,"8":1}' => ['symfony' => self::CLOSED_OBJECT, 'yii3' => self::CLOSED_OBJECT],
        ],
        'a property named by digits in an allOf member' => [
            '{"7":1,"8":1}' => ['symfony' => self::CLOSED_OBJECT, 'yii3' => self::CLOSED_OBJECT],
        ],
        'a pattern made of digits on a class beside additionalProperties false' => [
            '{"s":"a","a1":"x"}' => ['symfony' => self::CLOSED_OBJECT, 'yii3' => self::CLOSED_OBJECT],
            '{"s":"a","a2":1}' => ['symfony' => self::CLOSED_OBJECT, 'yii3' => self::CLOSED_OBJECT],
        ],
        'a referenced closure does not see its siblings' => [
            '{"alpha":1,"beta":1}' => ['symfony' => self::CLOSED_OBJECT, 'yii3' => self::CLOSED_OBJECT],
        ],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-unevaluated-truth-table';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('casesAndModes')]
    public function testTheModeAnswersAsTheSpecificationDoes(string $case, string $mode): void
    {
        ['schema' => $schema, 'components' => $components, 'payloads' => $payloads] = self::cases()[$case];
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(
            spec: self::spec(schema: $schema, components: $components),
            namespace: $this->namespaceFor($generationMode, 'unevaluated-truth-table ' . $case),
            mode: $mode,
        );
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $expected = [];
        $actual = [];
        $details = [];
        foreach ($payloads as $json => $valid) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, '{"f":' . $json . '}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $known = self::KNOWN_DIVERGENCES[$case][$json][$mode] ?? null;
            $specVerdict = $valid ? PayloadVerdict::Accepted : PayloadVerdict::Refused;
            $expected[$json] = $known === null ? $specVerdict->name : 'not ' . $specVerdict->name . ' (' . $known . ')';
            $actual[$json] = $outcome->verdict === $specVerdict
                ? $outcome->verdict->name
                : 'not ' . $specVerdict->name . ($known === null ? '' : ' (' . $known . ')');
            $details[$json] = $outcome->verdict->name . ' ' . $outcome->stage . ': ' . $outcome->detail;
        }

        $this->assertSame($expected, $actual, print_r($details, true));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function casesAndModes(): iterable
    {
        foreach (array_keys(self::cases()) as $case) {
            foreach (GenerationMode::cases() as $mode) {
                yield $case . ' / ' . $mode->value => [$case, $mode->value];
            }
        }
    }

    /**
     * Case => the schema of `f`, the components beside `Probe`, and JSON payload => valid per the spec.
     *
     * @return array<string, array{schema: array<string, mixed>, components: array<string, mixed>, payloads: array<string, bool>}>
     */
    private static function cases(): array
    {
        $alpha = ['properties' => ['alpha' => ['type' => 'string']], 'required' => ['alpha']];
        $beta = ['properties' => ['beta' => ['type' => 'integer']], 'required' => ['beta']];

        return [
            // JSTS unevaluatedProperties.json "unevaluatedProperties with anyOf".
            'anyOf branches name different keys' => [
                'schema' => ['type' => 'object', 'anyOf' => [$alpha, $beta], 'unevaluatedProperties' => false],
                'components' => [],
                'payloads' => [
                    '{"alpha":"x"}' => true,
                    '{"beta":1}' => true,
                    '{"alpha":"x","beta":1}' => true,
                    // the beta branch fails, so beta is not evaluated
                    '{"alpha":"x","beta":"y"}' => false,
                    // the alpha branch fails, so alpha is not evaluated
                    '{"alpha":5,"beta":1}' => false,
                    '{"alpha":"x","gamma":1}' => false,
                ],
            ],
            // JSTS unevaluatedProperties.json "unevaluatedProperties with oneOf".
            'oneOf branches name different keys' => [
                'schema' => [
                    'type' => 'object',
                    'oneOf' => [
                        ['properties' => ['alpha' => ['const' => 1]], 'required' => ['alpha']],
                        ['properties' => ['beta' => ['const' => 2]], 'required' => ['beta']],
                    ],
                    'unevaluatedProperties' => false,
                ],
                'components' => [],
                'payloads' => [
                    '{"alpha":1}' => true,
                    '{"beta":2}' => true,
                    // both branches pass: oneOf fails
                    '{"alpha":1,"beta":2}' => false,
                    // only alpha's branch passes; beta is left unevaluated
                    '{"alpha":1,"beta":3}' => false,
                ],
            ],
            // JSTS unevaluatedProperties.json "unevaluatedProperties with if/then/else".
            'if then else name different keys' => [
                'schema' => [
                    'type' => 'object',
                    'if' => ['properties' => ['kind' => ['const' => 'then']], 'required' => ['kind']],
                    'then' => ['properties' => ['tint' => ['type' => 'string']]],
                    'else' => ['properties' => ['hue' => ['type' => 'string']]],
                    'unevaluatedProperties' => false,
                ],
                'components' => [],
                'payloads' => [
                    '{"kind":"then","tint":"x"}' => true,
                    // else is not applied when if passes
                    '{"kind":"then","hue":"x"}' => false,
                    // if failed: kind is not evaluated, whatever else evaluates
                    '{"kind":"else","hue":"x"}' => false,
                    '{"hue":"x"}' => true,
                ],
            ],
            // JSTS unevaluatedProperties.json "unevaluatedProperties with nested $ref"-like: keys behind two references.
            'keys evaluated behind nested references' => [
                'schema' => [
                    '$ref' => self::REF . 'Outer',
                    'properties' => ['gamma' => ['type' => 'integer']],
                    'unevaluatedProperties' => false,
                ],
                'components' => [
                    'Outer' => ['allOf' => [['$ref' => self::REF . 'Inner']], 'properties' => ['beta' => ['type' => 'integer']]],
                    'Inner' => ['type' => 'object', 'properties' => ['alpha' => ['type' => 'string']]],
                ],
                'payloads' => [
                    '{"alpha":"x","beta":1,"gamma":2}' => true,
                    '{}' => true,
                    '{"alpha":"x","delta":1}' => false,
                ],
            ],
            'anyOf behind a reference' => [
                'schema' => ['$ref' => self::REF . 'Either', 'unevaluatedProperties' => false],
                'components' => [
                    'Either' => ['type' => 'object', 'anyOf' => [$alpha, $beta]],
                ],
                'payloads' => [
                    '{"alpha":"x","beta":1}' => true,
                    '{"alpha":"x","beta":"y"}' => false,
                    '{"beta":1}' => true,
                ],
            ],
            // JSTS unevaluatedProperties.json "unevaluatedProperties can't see inside cousins".
            'a referenced closure does not see its siblings' => [
                'schema' => ['allOf' => [['$ref' => self::REF . 'Shut'], ['properties' => ['beta' => true]]]],
                'components' => [
                    'Shut' => ['type' => 'object', 'properties' => ['alpha' => true], 'unevaluatedProperties' => false],
                ],
                'payloads' => [
                    '{"alpha":1}' => true,
                    '{"alpha":1,"beta":1}' => false,
                ],
            ],
            // JSTS unevaluatedItems.json "unevaluatedItems with anyOf".
            'anyOf branches reach different items' => [
                'schema' => [
                    'type' => 'array',
                    'anyOf' => [
                        ['prefixItems' => [['type' => 'string']]],
                        ['prefixItems' => [['type' => 'string'], ['type' => 'integer']]],
                    ],
                    'unevaluatedItems' => false,
                ],
                'components' => [],
                'payloads' => [
                    '["x"]' => true,
                    '["x",1]' => true,
                    // the two-item branch fails, so the second item is not evaluated
                    '["x","y"]' => false,
                    '["x",1,2]' => false,
                ],
            ],
            // JSTS unevaluatedItems.json "unevaluatedItems with oneOf".
            'oneOf branches reach different items' => [
                'schema' => [
                    'type' => 'array',
                    'oneOf' => [
                        ['prefixItems' => [['const' => 1]]],
                        ['prefixItems' => [['const' => 2], ['const' => 3]]],
                    ],
                    'unevaluatedItems' => false,
                ],
                'components' => [],
                'payloads' => [
                    '[1]' => true,
                    '[2,3]' => true,
                    '[1,3]' => false,
                    '[2,4]' => false,
                ],
            ],
            // JSTS unevaluatedItems.json "unevaluatedItems with if/then/else".
            'if then else reach different items' => [
                'schema' => [
                    'type' => 'array',
                    'if' => ['prefixItems' => [['const' => 'then']]],
                    'then' => ['prefixItems' => [true, ['type' => 'integer']]],
                    'else' => ['prefixItems' => [true, true, ['type' => 'integer']]],
                    'unevaluatedItems' => false,
                ],
                'components' => [],
                'payloads' => [
                    '["then",1]' => true,
                    '["then",1,2]' => false,
                    // if failed: the first item is evaluated by else's prefixItems alone
                    '["other",1,2]' => true,
                    '["other",1,2,3]' => false,
                ],
            ],
            // JSTS unevaluatedItems.json "unevaluatedItems with nested items" / "with $ref".
            'items evaluated behind nested references' => [
                'schema' => ['$ref' => self::REF . 'Pair', 'unevaluatedItems' => false],
                'components' => [
                    'Pair' => ['allOf' => [['$ref' => self::REF . 'Head']], 'prefixItems' => [true, ['type' => 'integer']]],
                    'Head' => ['type' => 'array', 'prefixItems' => [['type' => 'string']]],
                ],
                'payloads' => [
                    '["x",1]' => true,
                    '["x"]' => true,
                    '["x",1,true]' => false,
                ],
            ],
            // A name or a pattern that reads as an integer is an int key in PHP once decoded: it still
            // evaluates the key it names or matches.
            'a declared property named by digits' => [
                'schema' => ['type' => 'object', 'properties' => ['7' => ['type' => 'integer']], 'unevaluatedProperties' => false],
                'components' => [],
                'payloads' => [
                    '{"7":1}' => true,
                    '{"7":"x"}' => false,
                    '{"7":1,"8":1}' => false,
                ],
            ],
            'a property named by digits in an allOf member' => [
                'schema' => [
                    'type' => 'object',
                    'allOf' => [['properties' => ['7' => ['type' => 'integer']]]],
                    'unevaluatedProperties' => false,
                ],
                'components' => [],
                'payloads' => [
                    '{"7":1}' => true,
                    '{"7":1,"8":1}' => false,
                ],
            ],
            'a pattern made of digits' => [
                'schema' => ['type' => 'object', 'patternProperties' => ['1' => ['type' => 'integer']], 'unevaluatedProperties' => false],
                'components' => [],
                'payloads' => [
                    '{"a1":1}' => true,
                    '{"21":1}' => true,
                    '{"a1":"x"}' => false,
                    '{"a2":1}' => false,
                ],
            ],
            'a pattern made of digits beside additionalProperties false' => [
                'schema' => ['type' => 'object', 'patternProperties' => ['1' => ['type' => 'integer']], 'additionalProperties' => false],
                'components' => [],
                'payloads' => [
                    '{"a1":1}' => true,
                    '{"a1":"x"}' => false,
                    '{"a2":1}' => false,
                ],
            ],
            'a pattern made of digits on a class beside additionalProperties false' => [
                'schema' => [
                    'type' => 'object',
                    'properties' => ['s' => ['type' => 'string']],
                    'patternProperties' => ['1' => ['type' => 'integer']],
                    'additionalProperties' => false,
                ],
                'components' => [],
                'payloads' => [
                    '{"s":"a","a1":1}' => true,
                    '{"s":"a","a1":"x"}' => false,
                    '{"s":"a","a2":1}' => false,
                ],
            ],
            // A key only a union branch names is kept for the union to judge — a name of digits too.
            'a union branch names a key of digits' => [
                'schema' => [
                    'type' => 'object',
                    'properties' => ['s' => ['type' => 'string']],
                    'anyOf' => [
                        ['properties' => ['7' => ['type' => 'string', 'minLength' => 3]]],
                        ['required' => ['z']],
                    ],
                ],
                'components' => [],
                'payloads' => [
                    '{"7":"abcd"}' => true,
                    // the first branch refuses the short value, the second wants z
                    '{"7":"ab"}' => false,
                    '{"7":"ab","z":1}' => true,
                ],
            ],
            // JSTS unevaluatedItems.json "unevaluatedItems with contains" (a passing contains evaluates the items it matched).
            'contains evaluates the items it matched' => [
                'schema' => ['type' => 'array', 'contains' => ['type' => 'integer'], 'unevaluatedItems' => ['type' => 'string']],
                'components' => [],
                'payloads' => [
                    '[1,"a"]' => true,
                    '[1,2]' => true,
                    '[1,true]' => false,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $components
     * @return array<string, mixed>
     */
    private static function spec(array $schema, array $components): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                ...$components,
                'Probe' => ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $schema]],
            ]],
        ];
    }
}
