<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use BackedEnum;
use DateTimeImmutable;
use Error;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Spatie\LaravelData\Optional;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Throwable;

/**
 * Every generation mode must agree on what a payload means.
 *
 * Each case is generated once per `GenerationMode` from the same spec and fed the same valid/invalid JSON
 * — runtime through `DtoDeserializer` + `DtoNormalizer`, Symfony through the serializer + validator,
 * Laravel through the emitted rules and `withValidator()` — and the verdicts are compared. A keyword
 * implemented in only one mode (or implemented differently) fails here, which is how the four
 * historical divergences (dependentRequired/dependentSchemas on DTO values, uint32/uint64 bounds,
 * scalar `allOf`) were found.
 *
 * The modes come from `GenerationMode::cases()`, so a mode added there is enrolled in every case below
 * without touching them; a mode that genuinely cannot give the common answer says so through
 * `diverges()`, with the reason.
 *
 * The cases continue in `ValidationParityContinuedTest`; the providers and helpers both halves use live
 * in `ValidationParityCases`. The file is split only so CI can run the halves as separate jobs.
 */
final class ValidationParityTest extends TestCase
{
    use ValidationParityCases;

    /**
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('keywordProvider')]
    public function testEveryModeAgrees(string $key, array $propertySchema, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);

        // The expectation is the DISCRIMINATING verdict, not merely "the modes agree": a case where
        // every mode accepts everything would compare equal for the wrong reason, and a rule that
        // enforces nothing is invisible otherwise.
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $validJson, $invalidJson),
            diverges: self::declaredDivergences()[$key] ?? [],
            context: $key,
        );
    }

    /**
     * A schema that admits NO value refuses both payloads, in every mode.
     *
     * `false` is the subschema nothing satisfies, and an `allOf` holding one can never pass; an `anyOf`
     * or `oneOf` whose every branch is `false` has nothing to match. README.validation promises boolean
     * branches in every mode, and runtime kept the `allOf` one — symfony, laravel, laravel-data and yii3
     * dropped it with the `true` beside it, and accepted `"alpha"` against `allOf: [true, false]`. An
     * `enum: []` lists no member, so it is the same schema in another spelling.
     *
     * There is no valid payload to contrast with, so both slots of the verdict carry one the document
     * refuses, and the expectation is that neither is accepted.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('unsatisfiableSchemas')]
    public function testAnUnsatisfiableSchemaRefusesEveryValue(string $key, array $propertySchema): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);

        $this->assertEveryModeYields(
            expected: ['valid' => false, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'unsatisfiable-' . $key, '{"f":"alpha"}', '{"f":5}'),
            context: $key,
        );
    }

    /**
     * OpenAPI 3.0 `nullable: true` inside a union branch: the branch's `type` alone kept null out, so
     * the null the document allows was refused as "does not match any oneOf branch".
     */
    public function testNullableUnionBranchAcceptsNull(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        foreach (['oneOf', 'anyOf'] as $keyword) {
            $spec = self::probeSpec([$keyword => [['type' => 'string', 'nullable' => true], ['type' => 'integer']]]);
            $spec['openapi'] = '3.0.3';

            $this->assertEveryModeYields(
                expected: ['valid' => true, 'invalid' => false],
                observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'nullable ' . $keyword, '{"f":null}', '{"f":[1]}'),
                diverges: [],
                context: 'nullable ' . $keyword,
            );
        }
    }

    /**
     * `nullable` on the property AND on a branch — a common way to write one thing in 3.0 — made
     * null match two `oneOf` branches, and `oneOf` refused it.
     */
    public function testNullableOnThePropertyAndOnABranchAdmitsNullOnce(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['nullable' => true, 'oneOf' => [['type' => 'string', 'nullable' => true], ['type' => 'integer']]]);
        $spec['openapi'] = '3.0.3';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'nullable twice', '{"f":null}', '{"f":[1]}'),
            context: 'nullable twice',
        );
    }

    /**
     * OpenAPI 3.0 `nullable: true` inside an `allOf` — on an OPTIONAL property, where the constraints
     * and not "required" decide. The runtime read `nullable` and `type` at the top and one level into
     * `oneOf`/`anyOf` only, so the null the document allows was refused as `expects string, got null`.
     *
     * @param array<string, mixed> $schema
     */
    #[DataProvider('nullableInsideAllOfCases')]
    public function testNullableInsideAllOfOnAnOptionalProperty(string $key, array $schema, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($schema);
        $spec['openapi'] = '3.0.3';
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => ['f' => $schema]];

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $validJson, $invalidJson),
            context: $key,
        );
    }

    /**
     * A `uuid` is checked for its shape. Version and variant nibbles were pinned in the interpreter
     * and refused the Microsoft-variant GUIDs .NET writes, which yii3 had accepted until 2.15.124.
     */
    public function testUuidIsCheckedForItsShapeOnly(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid']]);

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: 'uuid shape',
                validJson: '{"f":["3f2504e0-4f89-41d3-da0c-0305e82c3301","3f2504e0-4f89-01d3-9a0c-0305e82c3301"]}',
                invalidJson: '{"f":["3f2504e0-4f89-41d3-da0c-0305e82c330"]}',
            ),
            context: 'uuid shape',
        );
    }

    /**
     * An inline `allOf` branch closed with `additionalProperties: false` beside a `$ref` parent: Symfony
     * merged the branch into the class and refused every property the parent brought.
     */
    public function testClosedBranchBesideAParentKeepsTheInheritedProperties(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Base' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
                'Probe' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Base'],
                    ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => ['type' => 'string']], 'additionalProperties' => false],
                ]],
            ]],
        ];

        foreach ([GenerationMode::Symfony, GenerationMode::Runtime] as $mode) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $spec, 'closed branch beside a parent', '{"id":"a","f":"b"}', '{"f":1}'),
                message: $mode->value,
            );
        }
    }

    /**
     * `additionalProperties` / `unevaluatedProperties` beside `allOf: [$ref Parent, inline]` — on the class
     * itself, or as a schema on the inline branch — speak about the keys the class does not declare.
     * Symfony merged the inline branch into the class and counted every inherited key as an extra one.
     * The parent's own rules still apply to its keys.
     *
     * An `unevaluatedProperties` INSIDE the branch is the exception JSON Schema 2020-12 makes: a branch
     * reads only what it evaluated itself, never a sibling branch's keys (the suite's "can't see inside
     * cousins"), so the parent's `id` is unevaluated there and has to be a string as well as an integer
     * — no payload carrying it passes.
     *
     * @param array<string, mixed> $closing
     * @param array<string, mixed> $branchClosing
     */
    #[DataProvider('closedCompositionSpellings')]
    public function testInheritedPropertiesAreNotExtraOnesBesideAParent(
        string $key,
        array $closing,
        array $branchClosing,
        bool $validAccepted = true,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Base' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]],
                'Probe' => [...$closing, 'allOf' => [
                    ['$ref' => '#/components/schemas/Base'],
                    ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], ...$branchClosing],
                ]],
            ]],
        ];

        foreach ([GenerationMode::Symfony, GenerationMode::Runtime] as $mode) {
            $this->assertSame(
                expected: ['valid' => $validAccepted, 'invalid' => false],
                actual: $this->verdict($mode, $spec, $key, '{"id":5,"name":"n"}', '{"id":"x","name":"n"}'),
                message: $mode->value . ' ' . $key,
            );
        }
    }

    /**
     * Symfony writes an `allOf` child as one flat class holding the parent's properties, and the
     * parent's rules for them — a format, a `const`, `uniqueItems` — were checked by nothing there.
     * Open or closed, the child refuses what the parent refuses.
     *
     * @param array<string, mixed> $closing
     */
    #[DataProvider('inheritedRuleCases')]
    public function testAnAllOfChildChecksTheRulesOfItsParentsProperties(string $key, array $closing, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Base' => ['type' => 'object', 'required' => ['id'], 'properties' => [
                    'id' => ['type' => 'integer'],
                    'u' => ['type' => 'string', 'format' => 'uuid'],
                    'k' => ['const' => 'x'],
                    't' => ['type' => 'array', 'items' => ['type' => 'string'], 'uniqueItems' => true],
                ]],
                'Probe' => [...$closing, 'allOf' => [
                    ['$ref' => '#/components/schemas/Base'],
                    ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                ]],
            ]],
        ];

        foreach ([GenerationMode::Symfony, GenerationMode::Runtime] as $mode) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict(
                    mode: $mode,
                    spec: $spec,
                    key: $key,
                    validJson: '{"id":1,"u":"3f2504e0-4f89-41d3-9a0c-0305e82c3301","k":"x","t":["a","b"],"name":"n"}',
                    invalidJson: $invalidJson,
                ),
                message: $mode->value . ' ' . $key,
            );
        }
    }

    /**
     * A uuid in a property-level `anyOf` branch is checked for its shape, like one in a `oneOf` branch:
     * Symfony turned it into `Assert\Uuid`, which pins version and variant.
     */
    public function testUuidInAnAnyOfBranchIsCheckedForItsShapeOnly(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            $spec = self::probeSpec([$keyword => [['type' => 'string', 'format' => 'uuid'], ['type' => 'integer']]]);

            $this->assertEveryModeYields(
                expected: ['valid' => true, 'invalid' => false],
                observe: fn(GenerationMode $mode): array => $this->verdict(
                    mode: $mode,
                    spec: $spec,
                    key: 'uuid branch ' . $keyword,
                    validJson: '{"f":"12345678-1234-0234-c234-123456789012"}',
                    invalidJson: '{"f":"nope"}',
                ),
                context: 'uuid branch ' . $keyword,
            );
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('schemaAssertionCases')]
    public function testSchemaAssertionsAcrossModes(
        GenerationMode $mode,
        string $key,
        array $schema,
        string $validJson,
        string $invalidJson,
    ): void {
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, self::probeSpec($schema), 'schema-assertion-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('numericAndEqualityCases')]
    public function testNumericAndEqualityAssertions(
        GenerationMode $mode,
        string $key,
        array $schema,
        string $validJson,
        string $invalidJson,
    ): void {
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, self::probeSpec($schema), 'numeric-equality-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * Plain keywords written a second way (normalizer rule 6): every mode judges them as the canonical
     * spelling — a 3.0 boolean flag modifies only the bound in its own schema, `multipleOf: 1` and a
     * string format beside a non-string type say nothing, a vacuous `items` / `additionalProperties` /
     * `required` asserts nothing, `type: [T]` is T, and a boolean `const` is the one-value `enum`.
     *
     * @param array<string, mixed> $schema
     */
    #[DataProvider('plainRespellingCases')]
    public function testAPlainRespellingIsJudgedAsTheCanonicalSpelling(
        GenerationMode $mode,
        string $key,
        string $openApi,
        array $schema,
        string $validJson,
        string $invalidJson,
    ): void {
        $spec = ['openapi' => $openApi] + self::probeSpec($schema);

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'plain-respelling-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('patternAndNullCases')]
    public function testPatternAndNullAssertions(
        GenerationMode $mode,
        string $key,
        array $schema,
        string $validJson,
        string $invalidJson,
    ): void {
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, self::probeSpec($schema), 'pattern-null-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * A keyword that speaks about ONE JSON type says nothing about a value of another: `pattern`
     * ignores `true`, `minimum` ignores `"x"`, `minItems` ignores a string. The official
     * JSON-Schema-Test-Suite found the framework modes applying their native rule to whatever the
     * value was when `type` did not pin it — `Assert\Regex`, Laravel's `regex:` and `multiple_of:`,
     * yii3's `Length` and `Count` — and refusing values the document allows. Each case pairs a value
     * of another type, which must pass, with a value of the keyword's own type that breaks it, which
     * must still be refused: the keyword moved to the interpreter, it did not disappear.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('typeSpecificKeywordCases')]
    public function testTypeSpecificKeywordIgnoresOtherTypes(string $key, array $propertySchema, string $validJson, string $invalidJson): void
    {
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, self::probeSpec($propertySchema), 'type-specific-' . $key, $validJson, $invalidJson),
            context: $key,
        );
    }

    /**
     * A schema with no `type` that describes no object KEY admits any value, and the official
     * JSON-Schema-Test-Suite found it generated as an object DTO: `allOf: [{maximum: 30}, {minimum:
     * 20}]` refused 25 with "Cannot deserialize nested DTO … from non-array value", a `$ref` to
     * `{maximum: 5}` refused every number, an untyped tuple refused every list. Below such a value
     * nothing is materialized, and three more holes sat there: a `$ref` under it was dropped unchecked
     * in every mode, its `properties` were checked by runtime alone, and Laravel's `field.*` rules hit
     * the members of an object an untyped `items` says nothing about. The object keywords ignore a
     * JSON LIST, which was counted as an object; a count written `2.0` is the integer 2. Each case
     * pairs a value that must pass with one that must be refused, in every mode.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, mixed> $components
     */
    #[DataProvider('untypedSchemaCases')]
    public function testUntypedSchemasHoldAnyValueAndStillConstrain(
        string $key,
        array $propertySchema,
        array $components,
        string $validJson,
        string $invalidJson,
    ): void {
        $spec = self::probeSpec($propertySchema);
        $spec['components']['schemas'] = [...$spec['components']['schemas'], ...$components];

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'untyped-' . $key, $validJson, $invalidJson),
            context: $key,
        );
    }

    /**
     * Where the convention that keeps a class stops. A component describing KEYS is an object DTO
     * with `type: object` or without it — ordinary OpenAPI documents leave the type out, and the
     * class is what an application types its code with. An untyped component that describes no key
     * becomes an alias of `mixed`, with no class file of its own — the one that writes no keyword at
     * all included (see testAKeywordlessComponentAdmitsAnyValue).
     */
    public function testUntypedComponentKeepsItsClassOnlyWhereItDescribesAnObject(): void
    {
        $spec = self::probeSpec(['$ref' => '#/components/schemas/Pet']);
        $spec['components']['schemas']['Probe']['properties'] += [
            'anything' => ['$ref' => '#/components/schemas/Anything'],
            'small' => ['$ref' => '#/components/schemas/Small'],
        ];
        $spec['components']['schemas']['Probe']['required'] = ['f', 'anything', 'small'];
        $spec['components']['schemas'] += [
            'Pet' => ['properties' => ['name' => ['type' => 'string']]],
            'Anything' => ['description' => 'any value at all'],
            'Small' => ['maximum' => 5],
        ];
        $namespace = $this->namespaceFor(GenerationMode::Runtime, 'untyped-component-classes');
        $fqcn = $this->generate(spec: $spec, namespace: $namespace, mode: 'runtime');

        $listed = scandir($this->outputDirectory . '/' . $namespace);
        $this->assertIsArray($listed);
        $this->assertContains('Pet.php', $listed);
        $this->assertNotContains('Anything.php', $listed);
        $this->assertNotContains('Small.php', $listed);

        $types = [];
        foreach (['f', 'anything', 'small'] as $property) {
            $types[$property] = (string)(new ReflectionProperty($fqcn, $property))->getType();
        }
        $this->assertSame(
            expected: ['f' => $namespace . '\Pet', 'anything' => 'mixed', 'small' => 'mixed'],
            actual: $types,
        );
    }

    /**
     * `format` is asserted on a STRING in this generator — a documented deviation from 2020-12, where it
     * is an annotation by default — and only on a string. `{"format": "email"}` said nothing about `12`,
     * yet Laravel's `email` rule and yii3's `Email` refused it, and `date_format:` refused even null.
     * The numeric formats are the mirror image: `int32` bounds a number and ignores a string, where
     * Symfony's `Range` refused `"x"`.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('formatOnOtherTypeCases')]
    public function testFormatIgnoresOtherTypes(string $key, array $propertySchema, string $validJson, string $invalidJson): void
    {
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, self::probeSpec($propertySchema), 'format-other-' . $key, $validJson, $invalidJson),
            context: $key,
        );
    }

    /**
     * ECMA-262 names a Unicode property in full under the `u` flag — `\p{Letter}`, `\p{Script=Greek}`,
     * `\p{gc=Lu}` — where PCRE knows the short General_Category names and the bare script names. A
     * long name did not compile: `pattern` refused every value as an invalid regex in all five modes,
     * and a `patternProperties` key raised `preg_match(): Compilation failed` on every request in the
     * framework modes.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('unicodePropertyNameCases')]
    public function testUnicodePropertyNamesCompile(string $key, array $propertySchema, string $validJson, string $invalidJson): void
    {
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array|string => $this->verdictRaisingWarnings(
                mode: $mode,
                spec: self::probeSpec($propertySchema),
                key: 'unicode-property-' . $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    public function testRuntimeRootPatternPreservesEscapedDelimiter(): void
    {
        $spec = self::probeSpec(['type' => 'string']);
        $spec['components']['schemas']['Probe']['patternProperties'] = ['^a\#b$' => ['type' => 'integer']];
        $spec['components']['schemas']['Probe']['additionalProperties'] = false;
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->runtimeVerdict($spec, 'root-escaped-pattern', '{"f":"ok","a#b":1}', '{"f":"ok","other":1}'),
        );
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('emptySchemaCases')]
    public function testEmptySchemasKeepTheirMeaning(
        GenerationMode $mode,
        string $key,
        array $schema,
        mixed $accepted,
        mixed $rejected,
        bool $hasAcceptedValue,
    ): void {
        $this->assertSame(
            expected: ['valid' => $hasAcceptedValue, 'invalid' => false],
            actual: $this->verdict(
                mode: $mode,
                spec: self::probeSpec($schema),
                key: 'empty-schema-' . $key,
                validJson: json_encode(['f' => $accepted], JSON_THROW_ON_ERROR),
                invalidJson: json_encode(['f' => $rejected], JSON_THROW_ON_ERROR),
            ),
        );
    }

    #[DataProvider('interpreterPropertyNames')]
    public function testLaravelInterpreterSeparatesObjectAndPropertySchemas(GenerationMode $mode, string $name, bool $withRoot): void
    {
        $spec = self::probeSpec(['type' => 'string']);
        $root = [
            'type' => 'object',
            'required' => [$name],
            'properties' => [
                $name => ['type' => 'string', 'not' => ['const' => 'bad']],
                'marker' => ['type' => 'integer'],
            ],
        ];
        if ($withRoot) {
            $root['not'] = ['required' => ['marker'], 'properties' => ['marker' => ['const' => 0]]];
        }
        $spec['components']['schemas']['Probe'] = $root;
        $valid = json_encode([$name => 'good', 'marker' => 1], JSON_THROW_ON_ERROR);
        $invalid = json_encode([$name => 'bad', 'marker' => 1], JSON_THROW_ON_ERROR);
        $key = 'interpreter-name-' . $name . '-' . (int)$withRoot;
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, $key, $valid, $invalid),
        );
        if ($withRoot) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $spec, $key . '-root', $valid, json_encode([$name => 'good', 'marker' => 0], JSON_THROW_ON_ERROR)),
            );
        }
    }

    public function testNullOnlyPresenceAcrossModes(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $required = self::probeSpec(['type' => 'null']);
            // Symfony's serializer supplies null for an omitted TYPED nullable constructor argument; the
            // Symfony DTO leaves a required nullable one untyped, so the missing key is reported there too.
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $required, 'required-null-presence', '{"f":null}', '{}'),
                message: $mode->value,
            );
            $optional = $required;
            $optional['components']['schemas']['Probe']['required'] = [];
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $optional, 'optional-null-presence', '{}', '{"f":"red"}'),
                message: $mode->value,
            );
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $optional, 'optional-null-value', '{"f":null}', '{"f":false}'),
                message: $mode->value,
            );
        }
    }

    /**
     * A nullable `$ref` enum: the member check is `Rule::enum()`, the only one it has. Dropping that rule
     * for nullable properties still refused `"x"` — at hydration, as a `CannotCastEnum` 500 instead of a
     * 422 — so the verdict alone cannot see it; the exception class is what is asserted.
     */
    public function testLaravelDataRejectsANullableRefEnumMemberInValidation(): void
    {
        $spec = self::probeSpec(['oneOf' => [['$ref' => '#/components/schemas/Shade'], ['type' => 'null']]]);
        $spec['components']['schemas']['Shade'] = ['type' => 'string', 'enum' => ['red', 'blue']];
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::LaravelData, 'nullable-ref-enum'), 'laravel-data');
        LaravelDataContainer::boot();

        $outcome = static fn(string $json): string => (string)LaravelDataContainer::withRequest(
            json: $json,
            work: static function (LaravelRequest $request) use ($fqcn): string {
                try {
                    $fqcn::from($request);
                } catch (Throwable $exception) {
                    return $exception::class;
                }

                return 'accepted';
            },
        );

        $this->assertSame('accepted', $outcome('{"f":"red"}'));
        $this->assertSame('accepted', $outcome('{"f":null}'));
        $this->assertSame(ValidationException::class, $outcome('{"f":"x"}'));
    }

    /**
     * laravel-data copies a mapped wire key to its PHP name and keeps both, so the root object counted
     * `wire-name` twice and `{"wire-name":"good"}` met `minProperties: 2`.
     */
    public function testAMappedPropertyCountsOnceTowardsTheObject(): void
    {
        $spec = self::probeSpec(['type' => 'string']);
        $spec['components']['schemas']['Probe'] = [
            'type' => 'object',
            'minProperties' => 2,
            'required' => ['wire-name'],
            'properties' => ['wire-name' => ['type' => 'string'], 'marker' => ['type' => 'integer']],
        ];
        foreach (GenerationMode::cases() as $mode) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $spec, 'mapped-root-count', '{"wire-name":"good","marker":1}', '{"wire-name":"good"}'),
                message: $mode->value,
            );
        }
    }

    /**
     * A `$ref` to a whole file, or to a pointer outside `components.schemas` of another file, names
     * a schema like any component does. Both used to be read as "no constraint": the property became
     * `mixed`, and every mode accepted whatever arrived.
     */
    public function testAnExternalReferenceToAWholeFileOrAnyPointerIsValidated(): void
    {
        $this->siblingDocuments = [
            'Animal.json' => [
                'type' => 'object',
                'properties' => ['legs' => ['type' => 'integer']],
                'required' => ['legs'],
            ],
            'shapes.json' => [
                'Side' => ['type' => 'integer', 'minimum' => 3],
                'definitions' => [
                    'Corner' => [
                        'type' => 'object',
                        'properties' => ['angle' => ['$ref' => '#/Side']],
                        'required' => ['angle'],
                    ],
                ],
            ],
            'Box.json' => [
                'type' => 'object',
                'properties' => [
                    'inner' => ['$ref' => '#'],
                    'tag' => ['$ref' => 'shapes.json#/Side'],
                ],
            ],
            'tiles.json' => [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => ['Tile' => ['type' => 'string', 'minLength' => 2]]],
            ],
        ];
        $cases = [
            'whole-file' => [['$ref' => 'Animal.json'], '{"f":{"legs":4}}', ['"text"', '{}', '{"legs":"four"}']],
            'whole-file-relative' => [['$ref' => './Animal.json'], '{"f":{"legs":4}}', ['"text"', '{"legs":"four"}']],
            'root-pointer' => [['$ref' => 'shapes.json#/Side'], '{"f":5}', ['"text"', '2']],
            'nested-pointer' => [['$ref' => 'shapes.json#/definitions/Corner'], '{"f":{"angle":4}}', ['{}', '{"angle":1}']],
            // A scalar is left out: Symfony lets one through to a self-referencing DTO whatever
            // spelling names it — `#/components/schemas/Box` too.
            'self-reference' => [['$ref' => 'Box.json'], '{"f":{"inner":{"tag":3}}}', ['{"tag":1}', '{"inner":{"tag":1}}']],
            // The neighbour that always worked keeps working.
            'component' => [['$ref' => 'tiles.json#/components/schemas/Tile'], '{"f":"ab"}', ['"a"', '5']],
            'pointer-through-a-local-pointer' => [['$ref' => 'shapes.json#/definitions/Corner/properties/angle'], '{"f":4}', ['1', '"text"']],
        ];
        foreach ($cases as $name => [$propertySchema, $validJson, $invalidJsons]) {
            $spec = self::probeSpec($propertySchema);
            foreach (GenerationMode::cases() as $mode) {
                foreach ($invalidJsons as $index => $invalidJson) {
                    $this->assertSame(
                        expected: ['valid' => true, 'invalid' => false],
                        actual: $this->verdict($mode, $spec, 'external-' . $name . '-' . $index, $validJson, '{"f":' . $invalidJson . '}'),
                        message: $mode->value . ' ' . $name . ' ' . $invalidJson,
                    );
                }
            }
        }
    }

    /**
     * A property `$ref`s an ARRAY alias of another document (`other.json#/components/schemas/Colours`,
     * `Colours: {type: array, maxItems: 2, items: {type: string}}`). It was typed as a class `Colours` that
     * no run ever wrote, and generation reported success: runtime refused every payload with
     * `Unsupported type`, laravel and laravel-data crashed on the missing class, symfony crashed in the
     * serializer, yii3 refused the property as missing — valid and invalid alike. It is now inlined as
     * the list a local array alias gives. The cross-file object, map and scalar references, and an
     * array alias used inside the other document, already worked and are pinned here.
     */
    public function testACrossFileArrayAliasIsInlinedAsTheList(): void
    {
        $this->siblingDocuments = self::crossFileAliasDocuments();
        $other = static fn(string $name): array => ['$ref' => 'other.json#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'required' => ['colours'],
                    'properties' => [
                        'colours' => $other('Colours'),
                        'spare' => ['type' => 'array', 'items' => $other('Colours')],
                        'circle' => $other('Circle'),
                        'tags' => $other('Tags'),
                        'label' => $other('Label'),
                        'bag' => $other('Bag'),
                    ],
                ],
            ]],
        ];
        $payloads = [
            '{"colours":["a"]}' => true,
            '{"colours":[]}' => true,
            '{"colours":["a","b"]}' => true,
            '{"colours":[1]}' => false,
            '{"colours":["a","b","c"]}' => false,
            '{"colours":"a"}' => false,
            '{}' => false,
            '{"colours":["a"],"spare":[["a"],["b","c"]]}' => true,
            '{"colours":["a"],"spare":[[1]]}' => false,
            '{"colours":["a"],"spare":[["a","b","c"]]}' => false,
            '{"colours":["a"],"circle":{"radius":1}}' => true,
            '{"colours":["a"],"circle":{"radius":"x"}}' => false,
            '{"colours":["a"],"tags":{"k":"v"}}' => true,
            '{"colours":["a"],"tags":{"k":1}}' => false,
            '{"colours":["a"],"label":"abc"}' => true,
            '{"colours":["a"],"label":"abcd"}' => false,
            '{"colours":["a"],"bag":{"shades":["a"]}}' => true,
            '{"colours":["a"],"bag":{"shades":["a","b"]}}' => false,
            '{"colours":["a"],"bag":{"shades":[1]}}' => false,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'cross-file array alias', payloads: $payloads),
        );
    }

    /**
     * An alias in a file spelled with a directory — `./shared/colours.json#/…/FrameSize`, `FrameSize: {$ref:
     * ../widgets.json#/…/Size}` — names the end of its chain (normalizer rule 5). The loader refused any
     * spelling with a `/`, so the alias was left as written and typed as a class `FrameSize` no run wrote:
     * runtime, symfony and yii3 refused every value, both Laravel modes crashed on every payload. `Shade`, an alias of its own file's
     * enum, went through another path and is pinned beside it.
     */
    public function testAnAliasInAFileSpelledWithADirectoryIsFollowed(): void
    {
        $this->siblingDocuments = [
            'shared/colours.json' => ['openapi' => '3.0.3', 'info' => ['title' => 'C', 'version' => '1.0.0'], 'paths' => [], 'components' => ['schemas' => [
                'Colour' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                'Shade' => ['$ref' => '#/components/schemas/Colour'],
                'FrameSize' => ['$ref' => '../widgets.json#/components/schemas/Size'],
            ]]],
            'widgets.json' => ['openapi' => '3.0.3', 'info' => ['title' => 'W', 'version' => '1.0.0'], 'paths' => [], 'components' => ['schemas' => [
                'Size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ]]],
        ];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => [
                'shade' => ['$ref' => './shared/colours.json#/components/schemas/Shade'],
                'frameSize' => ['$ref' => './shared/colours.json#/components/schemas/FrameSize'],
            ]]]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'alias in a file spelled with a directory',
                payloads: [
                    '{"frameSize":5}' => true,
                    '{"frameSize":0}' => false,
                    '{"frameSize":"x"}' => false,
                    '{"shade":"azure"}' => true,
                    '{"shade":"green"}' => false,
                ],
            ),
        );
    }

    /**
     * A LOCAL component that only names a schema of another document — `LocalCircle: {$ref:
     * other.json#/components/schemas/Circle}`, with or without a `description` beside it — is an alias of
     * that schema, as the same alias of a local component already was. A property `$ref LocalCircle` failed
     * generation in every mode (`Unresolvable reference`), and the annotated alias was written as an EMPTY
     * class, which took `{"radius":"x"}` and dropped `radius` from what it kept. References now go to the
     * class written for the external schema, the alias's `nullable` is carried over, and an alias whose
     * target is an array alias is inlined as the list. An alias the OTHER document declares — of one of
     * its own components or of a third document's — named across files the same way, typed as a class
     * that was never written. The alias of a local component and the direct cross-file reference are
     * pinned here.
     */
    public function testALocalAliasOfAnotherDocumentsSchemaIsThatSchema(): void
    {
        $this->siblingDocuments = self::crossFileAliasDocuments();
        $local = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $other = static fn(string $name): array => ['$ref' => 'other.json#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'bare' => $local('LocalCircle'),
                        'annotated' => $local('NotedCircle'),
                        'nullable' => $local('MaybeCircle'),
                        'maybe' => $local('NullCircle'),
                        'list' => $local('LocalColours'),
                        'tags' => $local('LocalTags'),
                        'direct' => $other('Circle'),
                        'inner' => $local('InnerRing'),
                        'halo' => $other('Halo'),
                        'disc' => $other('Disc'),
                    ],
                ],
                'LocalCircle' => $other('Circle'),
                'NotedCircle' => $other('Circle') + ['description' => 'A circle of the other document.'],
                'MaybeCircle' => ['allOf' => [$other('Circle')], 'nullable' => true],
                'NullCircle' => $other('Circle') + ['nullable' => true],
                'LocalColours' => $other('Colours'),
                'LocalTags' => $other('Tags'),
                'InnerRing' => $local('Ring'),
                'Ring' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'integer']]],
            ]],
        ];
        $payloads = [
            '{}' => true,
            '{"bare":{"radius":1}}' => true,
            '{"bare":{"radius":"x"}}' => false,
            '{"bare":"x"}' => false,
            '{"annotated":{"radius":1}}' => true,
            '{"annotated":{"radius":"x"}}' => false,
            '{"nullable":null}' => true,
            '{"nullable":{"radius":1}}' => true,
            '{"nullable":{"radius":"x"}}' => false,
            '{"maybe":null}' => true,
            '{"maybe":{"radius":"x"}}' => false,
            '{"list":["a","b"]}' => true,
            '{"list":["a","b","c"]}' => false,
            '{"list":[1]}' => false,
            '{"tags":{"k":"v"}}' => true,
            '{"tags":{"k":1}}' => false,
            '{"direct":{"radius":1}}' => true,
            '{"direct":{"radius":"x"}}' => false,
            '{"inner":{"radius":1}}' => true,
            '{"inner":{"radius":"x"}}' => false,
            '{"halo":{"radius":1}}' => true,
            '{"halo":{"radius":"x"}}' => false,
            '{"disc":{"depth":1}}' => true,
            '{"disc":{"depth":"x"}}' => false,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'local alias of another document', payloads: $payloads),
        );

        // What the runtime keeps of the aliased object is the object, not an empty class.
        $json = '{"bare":{"radius":1},"annotated":{"radius":2}}';
        $this->assertSame($json, $this->runtimeRoundTrip($spec, 'local alias of another document kept', $json));
    }

    /**
     * A pointer outside `components.schemas` of the document itself names a schema too.
     */
    public function testALocalReferenceOutsideTheComponentsIsValidated(): void
    {
        $cases = [
            'definitions' => [['$ref' => '#/definitions/Corner'], '{"f":{"angle":4}}', ['"text"', '{}', '{"angle":1}']],
            'root-entry' => [['$ref' => '#/shapes/Side'], '{"f":5}', ['"text"', '2']],
        ];
        foreach ($cases as $name => [$propertySchema, $validJson, $invalidJsons]) {
            $spec = self::probeSpec($propertySchema);
            $spec['shapes'] = ['Side' => ['type' => 'integer', 'minimum' => 3]];
            $spec['definitions'] = [
                'Corner' => ['type' => 'object', 'properties' => ['angle' => ['$ref' => '#/shapes/Side']], 'required' => ['angle']],
            ];
            foreach (GenerationMode::cases() as $mode) {
                foreach ($invalidJsons as $index => $invalidJson) {
                    $this->assertSame(
                        expected: ['valid' => true, 'invalid' => false],
                        actual: $this->verdict($mode, $spec, 'local-pointer-' . $name . '-' . $index, $validJson, '{"f":' . $invalidJson . '}'),
                        message: $mode->value . ' ' . $name . ' ' . $invalidJson,
                    );
                }
            }
        }
    }

    /**
     * A reference that names nothing stops generation: a missing file, a pointer the file does not
     * contain, or a whole OpenAPI document used as a schema. Each used to generate `mixed`.
     */
    public function testAnExternalReferenceToNothingStopsGeneration(): void
    {
        $this->siblingDocuments = [
            'shapes.json' => ['Side' => ['type' => 'integer']],
            'tiles.json' => [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => ['Tile' => ['type' => 'string']]],
            ],
        ];
        $cases = [
            'missing.json' => 'Referenced OpenAPI file not found: missing.json',
            'missing.json#/Side' => 'Referenced OpenAPI file not found: missing.json#/Side',
            'sub/../missing.yaml#/Side' => 'Referenced OpenAPI file not found: sub/../missing.yaml#/Side',
            'shapes.json#/Nothing' => 'Unresolvable reference "shapes.json#/Nothing"',
            'tiles.json' => 'Unresolvable reference "tiles.json"',
        ];
        foreach ($cases as $ref => $message) {
            foreach (GenerationMode::cases() as $mode) {
                $refusal = 'generated';
                try {
                    $this->generate(self::probeSpec(['$ref' => $ref]), 'App\ExternalNothing' . md5($ref . $mode->value), $mode->value);
                } catch (RuntimeException $exception) {
                    $refusal = $exception->getMessage();
                }
                $this->assertStringContainsString(needle: $message, haystack: $refusal, message: $mode->value . ' ' . $ref);
            }
        }
    }

    /**
     * A `$ref` to a component that is `{type: null}` is the null schema, not an empty object.
     */
    public function testAReferencedNullSchemaAcceptsOnlyNull(): void
    {
        foreach (['null', ['null']] as $index => $type) {
            $spec = self::probeSpec(['$ref' => '#/components/schemas/Nothing']);
            $spec['components']['schemas']['Nothing'] = ['type' => $type];
            foreach (GenerationMode::cases() as $mode) {
                foreach (['"x"', '{}', '0'] as $invalid) {
                    $this->assertSame(
                        expected: ['valid' => true, 'invalid' => false],
                        actual: $this->verdict($mode, $spec, 'ref-null-' . $index . '-' . $invalid, '{"f":null}', '{"f":' . $invalid . '}'),
                        message: $mode->value . ' ' . $invalid,
                    );
                }
            }
        }
    }

    /**
     * A pattern PCRE cannot compile is refused as a validation error in every mode. The native rules
     * of Laravel and Yii3 raised a `preg_match()` warning instead — a 500 under Laravel.
     */
    public function testAnUncompilablePatternIsAValidationError(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            foreach ([['pattern' => '^(a$'], ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^(a$']]] as $index => $schema) {
                $spec = self::probeSpec($schema + ['type' => 'string']);
                $value = $index === 0 ? '"a"' : '["a"]';
                $this->assertSame(
                    expected: ['valid' => false, 'invalid' => false],
                    actual: $this->verdict($mode, $spec, 'uncompilable-' . $index, '{"f":' . $value . '}', '{"f":' . $value . '}'),
                    message: $mode->value . ' ' . $index,
                );
            }
        }
    }

    /**
     * Null where the schema does not allow it, and null where it does, inside a list.
     */
    public function testNullIsJudgedByTheSchemaNotTheMode(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            // yii3: the hydrator casts `null` to the declared `string`, and the raw `#[Validate]` is
            // what still sees the null and refuses it.
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, self::probeSpec(['type' => 'string']), 'required-string-null', '{"f":"a"}', '{"f":null}'),
                message: $mode->value . ' required string',
            );
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, self::probeSpec(['type' => 'array', 'items' => ['type' => ['string', 'null']]]), 'nullable-items', '{"f":[null,"a"]}', '{"f":[1]}'),
                message: $mode->value . ' nullable items',
            );
        }
    }

    /**
     * Mode divergences found by the 2.15.49 audit — each pair is the spec's own verdict, asked of all
     * five modes.
     *
     * @param array<string, mixed> $spec
     */
    #[DataProvider('modeDivergenceCases')]
    public function testModeDivergencesFoundByTheAudit(GenerationMode $mode, string $key, array $spec, string $validJson, string $invalidJson): void
    {
        // yii3 used to cast `null` to a declared `string` member before any rule ran; the raw check over
        // the union's members now sees the null first.
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'divergence-' . $key, $validJson, $invalidJson),
        );
    }

    /**
     * Object shapes the runtime refused or emptied while the other modes took them: a property-level
     * union with an object branch (`[map, null]`, `[{type: object}, string]`) refused every JSON
     * object as "expects array, got object"; keys beside a `$ref` were merged at property level only,
     * not in items, map values or a union branch; and `type: [object, null]` became an empty class.
     *
     * @param array<string, mixed> $spec
     */
    #[DataProvider('objectShapeCases')]
    public function testObjectShapesAreJudgedAlikeInEveryPosition(GenerationMode $mode, string $key, array $spec, string $validJson, string $invalidJson): void
    {
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'object-shape-' . $key, $validJson, $invalidJson),
        );
    }

    /**
     * Shapes judged differently by one mode or two: an unsent container whose `default` breaks its
     * own count keyword (symfony refused `{}`); a nullable container alias or nullable inline map,
     * whose inside nothing checked (symfony, and yii3 for the 3.0 `allOf` spelling); a numeric
     * `format` on a `type: string` (symfony applied the integer range to the string); keys beside
     * a `$ref` that admit null the referenced schema refuses; a string `format` on a number
     * (laravel, laravel-data and yii3 applied it); `minProperties` and its neighbours on a class,
     * which the runtime counted on the declared properties only.
     *
     * @param array<string, mixed> $spec
     * @param array{valid: bool, invalid: bool} $expected
     */
    #[DataProvider('modeSpecificShapeCases')]
    public function testModeSpecificShapesAreJudgedByTheSchema(GenerationMode $mode, string $key, array $spec, string $validJson, string $invalidJson, array $expected): void
    {
        $this->assertSame(
            expected: $expected,
            actual: $this->verdict($mode, $spec, 'mode-shape-' . $key, $validJson, $invalidJson),
        );
    }

    /**
     * What the runtime writes back is what it read: keys beside a `$ref` in items or map values, a
     * `type: [object, null]` free-form object, an empty object in a union whose only container is an
     * object. Each was accepted and came back emptied — `{"size":2}` as `{}`, `{}` as `[]`.
     */
    #[DataProvider('runtimeRoundTrips')]
    public function testTheRuntimeWritesBackWhatItRead(array $spec, string $key, string $json): void
    {
        $this->assertSame(expected: $json, actual: $this->runtimeRoundTrip($spec, 'round-trip-' . $key, $json));
    }

    /**
     * The values of a map inside a union are checked once the union takes the object: before, the
     * object never got that far.
     *
     * @param array<string, mixed> $spec
     */
    #[DataProvider('unionMapValues')]
    public function testTheRuntimeChecksTheValuesOfAMapInAUnion(array $spec, string $key, string $validJson, string $invalidJson): void
    {
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->runtimeVerdict($spec, 'union-map-values-' . $key, $validJson, $invalidJson),
        );
    }

    /**
     * A JSON array is no object at any depth the runtime decoded itself. The cast checks the levels it
     * types; an undeclared key under `additionalProperties: {type: object}` and the items of a list of
     * lists were only asked of the validator, which reads any PHP array as a possible map, and `[1, 2]`
     * came back as `{"0":1,"1":2}`.
     *
     * @param array<string, mixed> $spec
     */
    #[DataProvider('arraysWhereObjectsBelong')]
    public function testTheRuntimeRefusesAnArrayWhereAnObjectBelongs(array $spec, string $key, string $json, bool $accepted): void
    {
        $verdict = $this->runtimeVerdict($spec, 'array-for-object-' . $key, $json, $json);
        $this->assertSame(expected: $accepted, actual: $verdict['valid'], message: $json);
    }

    /**
     * An enum ITEM is refused by Laravel's validator, not by the hydrator afterwards: no `field.*`
     * rule existed, so `["z"]` passed validation and died in `fromValidated()` — a 500, not a 422.
     */
    public function testLaravelRefusesAnEnumItemInValidation(): void
    {
        $fqcn = $this->generate(
            spec: self::probeSpec(['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]]),
            namespace: $this->namespaceFor(GenerationMode::Laravel, 'enum-item-validation'),
            mode: 'laravel',
        );
        $factory = new Factory(new Translator(new ArrayLoader(), 'en'));
        foreach (['{"f":["a"]}' => false, '{"f":["z"]}' => true] as $json => $fails) {
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$fqcn, 'rules']);
            $validator = $factory->make(json_decode($json, true), $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, $json);
            $this->assertSame($fails, $validator->fails(), $json);
        }
    }

    /**
     * The documented deviation from OpenAPI 3.0.3 (README.validation): the 3.0 `nullable: true`
     * keyword admits null next to an `enum` / `const` that does not list it, inline and through a
     * `$ref`. The 3.1 spelling stays JSON Schema: there `enum` decides alone.
     */
    #[DataProvider('nullableEnumSpellings')]
    public function testNullableKeywordAdmitsNullBesideEnum(GenerationMode $mode, string $key, string $version, array $property, bool $nullAccepted): void
    {
        $spec = self::probeSpec($property);
        $spec['openapi'] = $version;
        $spec['components']['schemas']['EnumView'] = ['nullable' => true, 'type' => 'string', 'enum' => ['a', 'b']];
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'nullable-enum-' . $key, '{"f":"a"}', '{"f":"z"}'),
            message: $key . ' members',
        );
        $this->assertSame(
            expected: ['valid' => $nullAccepted, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'nullable-enum-null-' . $key, '{"f":null}', '{"f":"z"}'),
            message: $key . ' null',
        );
    }

    /**
     * OpenAPI 3.0 has no nullable `$ref`; a document writes one as `nullable: true` beside a one-branch
     * `allOf`. Where the reference is inlined — two containers down, nothing materializes — the
     * `nullable` stayed above the branch, and the branch refused the null it was meant to admit.
     */
    #[DataProvider('everyMode')]
    public function testANullableAllOfReferenceAdmitsNullWhereItIsInlined(GenerationMode $mode): void
    {
        $spec = self::probeSpec([
            'type' => 'array',
            'items' => ['type' => 'array', 'items' => ['nullable' => true, 'allOf' => [['$ref' => '#/components/schemas/Person']]]],
        ]);
        $spec['openapi'] = '3.0.3';
        $spec['components']['schemas']['Person'] = ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'nullable-allof-ref', '{"f":[[null, {"name":"a"}]]}', '{"f":[[{}]]}'),
        );
    }

    /**
     * The same through a component that IS the 3.0 nullable wrapper — `Teala: {nullable: true, allOf:
     * [{$ref: Person}]}` named two containers down. Symfony marks an inlined member with its class
     * (`x-php-inlined-member`), so the wrapper and the member it was inlined into both carried the key,
     * and the fold that lifted the member beside its `nullable` refused: `[[null]]` was refused there.
     */
    #[DataProvider('everyMode')]
    public function testANullableAllOfReferenceComponentAdmitsNullWhereItIsInlined(GenerationMode $mode): void
    {
        $spec = self::probeSpec([
            'type' => 'array',
            'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Teala']],
        ]);
        $spec['openapi'] = '3.0.3';
        $spec['components']['schemas']['Person'] = ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]];
        $spec['components']['schemas']['Teala'] = ['nullable' => true, 'allOf' => [['$ref' => '#/components/schemas/Person']]];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'nullable-allof-ref-component', '{"f":[[null, {"name":"a"}]]}', '{"f":[[{}]]}'),
        );
    }

    /**
     * The value of a key that `additionalProperties: {schema}` admits beside named properties is judged
     * against that schema where the raw body is reachable — runtime and both Laravel modes. The Symfony
     * serializer and the yii3 hydrator drop the undeclared key before any validator runs, so neither
     * sees the value: pinned as accepted there (README.support-matrix), to notice if that ever changes.
     *
     * @param array<string, mixed> $property
     */
    #[DataProvider('additionalKeyCases')]
    public function testTheValueOfAnAdditionalKeyBesideNamedProperties(GenerationMode $mode, string $key, array $property): void
    {
        $spec = self::probeSpec($property);
        $spec['components']['schemas']['Bag'] = [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'integer']],
            'additionalProperties' => ['type' => 'string', 'maxLength' => 3],
        ];
        $frameworkDrops = in_array($mode, [GenerationMode::Symfony, GenerationMode::Yii3], true);

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => $frameworkDrops],
            actual: $this->verdict($mode, $spec, 'additional-key-' . $key, '{"f":{"a":1,"k":"abc"}}', '{"f":{"a":1,"k":"abcd"}}'),
        );
    }

    /**
     * A schema that holds itself — a tree — is checked at every depth the data reaches. Laravel's rules
     * are written out ahead of the data, so the cycle guard stopped them one level down: a wrong value
     * deeper than that passed validation and failed in hydration — a 500 (`fromValidated(): Argument #1
     * must be of type array`) where a 422 was due. The deeper levels are checked as they are reached.
     */
    #[DataProvider('everyMode')]
    public function testASelfReferringSchemaIsCheckedAtEveryDepth(GenerationMode $mode): void
    {
        $spec = self::probeSpec(['$ref' => '#/components/schemas/Node']);
        $spec['components']['schemas']['Node'] = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string'], 'child' => ['$ref' => '#/components/schemas/Node']],
        ];
        $deep = static fn(string $leaf): string => '{"f":{"name":"a","child":{"name":"b","child":{"name":"c","child":' . $leaf . '}}}}';

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'tree-leaf-type', $deep('{"name":"d"}'), $deep('{"name":4}')),
        );
        // A scalar where a class is due is the serializer's to refuse in symfony mode, and whether it does
        // depends on its release — README.support-matrix, "a scalar for a property typed as a generated
        // class": 7.4.10 built an empty object, 7.4.23 and 8.1 refuse it. Only the valid tree is asserted
        // there; every other mode must refuse.
        $verdict = $this->verdict($mode, $spec, 'tree-leaf-shape', $deep('{"name":"d"}'), $deep('false'));
        $this->assertTrue($verdict['valid']);
        if ($mode !== GenerationMode::Symfony) {
            $this->assertFalse($verdict['invalid']);
        }
    }

    /**
     * A `$ref` to an object class with keys described beside it is both (JSON Schema 2020-12, OpenAPI
     * 3.1): the property was typed by the named class alone, and `properties` / `required` beside the
     * `$ref` were dropped — `{"foo": "x"}` passed a `foo: {type: integer}`, and a missing required
     * `foo` was not noticed. The keys of the named class still apply.
     */
    #[DataProvider('everyMode')]
    public function testKeysBesideAnObjectReferenceApply(GenerationMode $mode): void
    {
        $spec = self::probeSpec([
            '$ref' => '#/components/schemas/Inner',
            'properties' => ['foo' => ['type' => 'integer']],
            'required' => ['foo'],
        ]);
        $spec['components']['schemas']['Inner'] = ['type' => 'object', 'properties' => ['bar' => ['type' => 'string']]];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'ref-siblings-own-key', '{"f":{"bar":"a","foo":1}}', '{"f":{"bar":"a","foo":"x"}}'),
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'ref-siblings-required', '{"f":{"foo":1}}', '{"f":{"bar":"a"}}'),
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'ref-siblings-target-key', '{"f":{"bar":"a","foo":2}}', '{"f":{"bar":1,"foo":2}}'),
        );
    }

    /**
     * The keys beside an object `$ref` apply inside an `allOf` fragment too: `quokka: {allOf: [{properties:
     * {raven: {$ref: Ochre, properties: {puffin: {type: 'null'}}}}}]}` typed `raven` as the bare `Ochre`
     * in every hydrating mode — `puffin` was dropped on the way in and checked nowhere, so a string
     * passed and a valid `null` vanished on write-back — where the same `raven` declared directly
     * (`lark`) got a merged class. A fragment that IS such a `$ref` (`fox`, `owl`) lost both the target's
     * keys and the ones beside it.
     */
    public function testKeysBesideAnObjectReferenceApplyInsideAnAllOfFragment(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $raven = $ref('Ochre') + ['properties' => ['puffin' => ['type' => 'null']]];
        $fragment = ['type' => 'object', 'properties' => ['raven' => $raven]];
        $referenceFragment = $ref('Ochre') + ['properties' => ['puffin' => ['type' => 'null']], 'required' => ['puffin']];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Ochre' => ['type' => 'object', 'properties' => ['tern' => ['type' => 'string']]],
                'Beige' => ['allOf' => [$fragment]],
                'Teal' => ['allOf' => [$referenceFragment, ['properties' => ['mole' => ['type' => 'integer']]]]],
                'Probe' => ['type' => 'object', 'properties' => [
                    // The control: the same property declared directly always had its merged class.
                    'lark' => ['type' => 'object', 'properties' => ['raven' => $raven]],
                    'quokka' => ['type' => 'object', 'allOf' => [$fragment]],
                    'heron' => $ref('Beige'),
                    'fox' => $ref('Teal'),
                    'owl' => ['allOf' => [$referenceFragment]],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'ref siblings in an allOf fragment',
                payloads: [
                    '{"lark":{"raven":{"puffin":"x"}}}' => false,
                    '{"lark":{"raven":{"puffin":null}}}' => true,
                    '{"quokka":{"raven":{"puffin":"x"}}}' => false,
                    '{"quokka":{"raven":{"puffin":5}}}' => false,
                    '{"quokka":{"raven":{"puffin":null}}}' => true,
                    '{"quokka":{"raven":{"tern":"a"}}}' => true,
                    '{"quokka":{"raven":{"tern":1}}}' => false,
                    '{"heron":{"raven":{"puffin":"x"}}}' => false,
                    '{"heron":{"raven":{"puffin":null,"tern":"a"}}}' => true,
                    '{"fox":{"tern":"a","puffin":null,"mole":1}}' => true,
                    '{"fox":{"puffin":"x"}}' => false,
                    '{"fox":{"tern":"a"}}' => false,
                    '{"fox":{"tern":1,"puffin":null}}' => false,
                    '{"owl":{"tern":"a","puffin":null}}' => true,
                    '{"owl":{"puffin":1}}' => false,
                    '{"owl":{"tern":"a"}}' => false,
                ],
            ),
        );

        // The key beside the reference is kept on the way back out, the target's keys with it — in
        // every mode that writes the DTO back.
        foreach (['{"quokka":{"raven":{"puffin":null}}}', '{"heron":{"raven":{"tern":"a","puffin":null}}}', '{"fox":{"tern":"a","puffin":null,"mole":1}}'] as $json) {
            $this->assertSame(expected: $json, actual: $this->runtimeRoundTrip($spec, 'ref siblings in an allOf fragment', $json));
            foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
                $this->assertSame(
                    expected: $json,
                    actual: $this->writtenBack($mode, $spec, 'ref siblings in an allOf fragment', $json),
                    message: $mode->value,
                );
            }
        }
    }

    /**
     * A map value that is a date OR null — `additionalProperties: {anyOf: [{type: string, format: date},
     * {type: 'null'}]}`, the date also behind an `allOf` wrapper — is a date. The runtime read a map
     * value's format from the getter's docblock alone, the generator wrote none for this shape, and the
     * value was parsed as a date-time: every date refused, every date-time accepted. The list of the
     * same items and the map typed `[string, null]` always worked.
     */
    public function testANullableDateMapValueIsADate(): void
    {
        $date = ['type' => 'string', 'format' => 'date'];
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'bison' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [$date, ['type' => 'null']]]],
            'heron' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [['allOf' => [$date]], ['type' => 'null']]]],
            'lynx' => ['type' => 'object', 'additionalProperties' => ['oneOf' => [['allOf' => [['format' => 'date'], ['type' => 'string']]], ['type' => 'null']]]],
            // The controls.
            'okapi' => ['type' => 'array', 'items' => ['anyOf' => [$date, ['type' => 'null']]]],
            'puma' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null'], 'format' => 'date']],
        ]];

        $payloads = [];
        foreach (['bison', 'heron', 'lynx', 'puma'] as $name) {
            $payloads['{"' . $name . '":{"k":"2018-02-19"}}'] = true;
            $payloads['{"' . $name . '":{"k":null}}'] = true;
            $payloads['{"' . $name . '":{"k":"2018-02-19T10:00:00Z"}}'] = false;
        }
        $payloads['{"okapi":["2018-02-19",null]}'] = true;
        $payloads['{"okapi":["2018-02-19T10:00:00Z"]}'] = false;
        // Symfony holds a nullable date value as its string since 3.0, so its null is accepted; how much
        // of a date-time its parser lets through for a `Y-m-d` value is its own business — the row "a
        // loose `format: date-time` string". Unasserted there.
        $symfonyParsesFirst = [];
        foreach (['bison', 'heron', 'lynx', 'puma'] as $name) {
            $symfonyParsesFirst['{"' . $name . '":{"k":"2018-02-19T10:00:00Z"}}'] = null;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'nullable date map value',
                payloads: $payloads,
                diverging: ['symfony' => $symfonyParsesFirst],
            ),
        );

        // Written back as the date it came in as, not as a midnight date-time.
        foreach (['{"bison":{"k":"2018-02-19"}}', '{"heron":{"k":"2018-02-19","m":null}}', '{"lynx":{"k":"2018-02-19"}}', '{"puma":{"k":"2018-02-19"}}'] as $json) {
            $this->assertSame(expected: $json, actual: $this->runtimeRoundTrip($spec, 'nullable date map value', $json));
            foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
                $this->assertSame(
                    expected: $json,
                    actual: $this->writtenBack($mode, $spec, 'nullable date map value', $json),
                    message: $mode->value,
                );
            }
        }
    }

    /**
     * A `$ref` that points INSIDE a component — at one of its properties, into its `$defs` — names that
     * schema. It read as a class called `Pet/properties/code` and stopped generation as unresolvable. A
     * boolean component is the schema it spells: `true` admits every value, `false` none — so for those
     * two cases both payloads share one verdict.
     *
     * @param array<string, mixed> $property
     * @param array<string, mixed> $extra
     * @param array{valid: bool, invalid: bool} $expected the verdicts on the first and the second payload
     */
    #[DataProvider('componentSubschemaCases')]
    public function testAReferenceIntoAComponentNamesTheSchemaThere(GenerationMode $mode, string $key, array $property, array $extra, string $first, string $second, array $expected): void
    {
        $spec = self::probeSpec($property);
        $spec['components']['schemas'] = [...$spec['components']['schemas'], ...$extra];

        $this->assertSame(
            expected: $expected,
            actual: $this->verdict($mode, $spec, 'component-subschema-' . $key, $first, $second),
        );
    }

    /**
     * Pointers at every level of one chain: each pointed schema becomes one class, and the classes a
     * pointed subtree contains are written once — a schema below another pointer is that pointer's
     * class, not a fresh copy of it. Copied per pointer, ten pointers into a ten-level chain wrote
     * sixty-odd classes; every file name stays short enough to be written.
     */
    public function testPointersIntoOneChainShareTheirClasses(): void
    {
        $depth = 10;
        $properties = [];
        for ($level = 1; $level <= $depth; $level++) {
            $properties['p' . $level] = ['$ref' => '#/components/schemas/Deep/' . implode('/', array_fill(0, $level, 'properties/a'))];
        }
        $spec = self::probeSpec(['type' => 'string']);
        $spec['components']['schemas']['Probe']['properties'] += $properties;
        $spec['components']['schemas']['Deep'] = self::propertyChain($depth + 1);

        $namespace = $this->namespaceFor(GenerationMode::Runtime, 'pointer-chain');
        $this->generate($spec, $namespace, 'runtime');
        $files = glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [];

        // Deep with its eleven levels, one class per pointer, Probe — and nothing duplicated.
        $this->assertLessThanOrEqual(2 * ($depth + 1) + 1, count($files));
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(
                GenerationMode::Runtime,
                $spec,
                'pointer-chain-verdict',
                '{"f":"x","p9":{"a":{"a":"ab"}}}',
                '{"f":"x","p9":{"a":{"a":"a"}}}',
            ),
        );
    }

    /**
     * A component that only names another — beside a `$comment`, an `$id`, its own `$defs` — is that
     * other schema. Read as more than an alias it became an empty class that validated nothing (and
     * yii3 died calling a method that class did not have): `{"bar": 1}` passed a `type: string`.
     */
    #[DataProvider('everyMode')]
    public function testAnAliasBesideResourceKeywordsIsTheSchemaItNames(GenerationMode $mode): void
    {
        $spec = self::probeSpec(['$ref' => '#/components/schemas/Entry']);
        $spec['components']['schemas']['Entry'] = ['$comment' => 'the entry point', '$ref' => '#/components/schemas/Inner'];
        $spec['components']['schemas']['Inner'] = ['type' => 'object', 'properties' => ['bar' => ['type' => 'string']]];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'alias-beside-resource-keywords', '{"f":{"bar":"a"}}', '{"f":{"bar":1}}'),
        );
    }

    /**
     * "A scalar alias, or null" in the OpenAPI 3.1 spelling — `anyOf` / `oneOf` of the `$ref` and
     * `{type: null}`, inline or as a component of its own — is the alias, nullable. Inline, the property
     * was typed by the alias's class, which is never written; as a component it became an empty union
     * interface, and the runtime refused every string with `Unsupported type`, laravel could not hydrate
     * it and laravel-data died on the constructor. The alias's own keywords still apply.
     *
     * @param array<string, mixed> $property
     */
    #[DataProvider('nullableScalarAliasCases')]
    public function testANullableScalarAliasUnionIsTheAliasOrNull(GenerationMode $mode, string $key, array $property): void
    {
        $spec = self::probeSpec($property);
        $spec['components']['schemas']['Code'] = ['type' => 'string', 'minLength' => 2];
        $spec['components']['schemas']['CodeOrNull'] = ['anyOf' => [['type' => 'null'], ['$ref' => '#/components/schemas/Code']]];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'nullable-alias-' . $key, '{"f":"ab"}', '{"f":"a"}'),
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'nullable-alias-null-' . $key, '{"f":null}', '{"f":5}'),
        );
    }

    /**
     * A scalar alias named where a value sits — a branch of a union beside other branches, a branch of
     * an `allOf`, the value of a map — is the schema it names. The reference typed the property by the
     * alias's class, which is never written: the runtime refused every value with `Unsupported type` or
     * `unknown type`, laravel died on the constructor or on `Class not found` before any payload was
     * read, and the alias's own keywords went unchecked where the value was accepted.
     *
     * @param array<string, mixed> $property
     * @param list<array{string, string}> $pairs valid payload, invalid payload
     */
    #[DataProvider('scalarAliasPositionCases')]
    public function testAScalarAliasIsTheSchemaItNamesWhereverAValueSits(GenerationMode $mode, string $key, array $property, array $pairs): void
    {
        $spec = self::probeSpec($property);
        $spec['components']['schemas']['Code'] = ['type' => 'string', 'minLength' => 2, 'maxLength' => 3];
        $spec['components']['schemas']['Count'] = ['type' => 'integer', 'minimum' => 0];
        $spec['components']['schemas']['Any'] = true;
        $spec['components']['schemas']['Never'] = false;
        $spec['components']['schemas']['CodeOrCount'] = ['anyOf' => [['$ref' => '#/components/schemas/Code'], ['$ref' => '#/components/schemas/Count']]];

        foreach ($pairs as $index => [$valid, $invalid]) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $spec, 'alias-position-' . $key . '-' . $index, $valid, $invalid),
                message: $valid . ' / ' . $invalid,
            );
        }
    }

    /**
     * A list whose `items` name a scalar alias (`Num: {type: integer}`) checks each item's type. The
     * reference was left to the PHP type, and Symfony 7's serializer does not type-check inside a
     * collection: `["a"]` passed. Symfony 8 refuses it on its own, which is how it surfaced — the same
     * suite case answered differently on the two.
     */
    #[DataProvider('everyMode')]
    public function testAListOfAScalarAliasChecksItsItems(GenerationMode $mode): void
    {
        $spec = self::probeSpec(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Num']]);
        $spec['components']['schemas']['Num'] = ['type' => 'integer', 'minimum' => 0];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'list-of-scalar-alias', '{"f":[1,2]}', '{"f":["a"]}'),
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'list-of-scalar-alias-bound', '{"f":[0]}', '{"f":[-1]}'),
        );
    }

    /**
     * An alias of a value that refers to another alias of a value — `F: {$ref: Pair, maxItems: 2}`,
     * `Pair: {prefixItems: […]}` — is a value too. One level was inlined and the inner `$ref` left in
     * place: the property was typed by the class of `Pair`, a class that is never written, and the
     * DTO could not be loaded. Both schemas apply, the tuple and the bound.
     */
    #[DataProvider('everyMode')]
    public function testAnAliasOfAnAliasIsAValue(GenerationMode $mode): void
    {
        $spec = self::probeSpec(['$ref' => '#/components/schemas/Bounded']);
        $spec['components']['schemas']['Bounded'] = ['$ref' => '#/components/schemas/Pair', 'maxItems' => 2];
        $spec['components']['schemas']['Pair'] = ['prefixItems' => [['type' => 'string'], ['type' => 'integer']]];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'alias-of-alias', '{"f":["a",1]}', '{"f":["a","b"]}'),
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'alias-of-alias-bound', '{"f":"any value"}', '{"f":["a",1,true]}'),
        );
    }

    /**
     * A `default` is not validated: with the key absent, `{maximum: 3, default: 5}` holds nothing to
     * check. Symfony's attribute checked the property, which held the default, and refused `{}`. A
     * value SENT is checked as ever, the default's own value included.
     */
    #[DataProvider('everyMode')]
    public function testADefaultIsNotValidatedWhenTheKeyIsAbsent(GenerationMode $mode): void
    {
        $spec = self::probeSpec(['type' => 'number', 'maximum' => 3, 'default' => 5]);
        $spec['components']['schemas']['Probe']['required'] = [];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'unvalidated-default', '{}', '{"f":5}'),
        );
    }

    /**
     * JSON has one number type: `1.0` is the integer 1, so it matches `type: integer` and an integer
     * `enum`, typed or not. PHP decodes it to a float, which never strict-equals the int a backed enum
     * case holds: the runtime and yii3 refused it for an enum, and laravel-data let `1.5` through as
     * the case 1. A real fraction is still no integer.
     *
     * Symfony's serializer reads a number by the PHP type and refuses a float for an `int` and an
     * int-backed enum alike — a documented limitation (README.support-matrix), pinned here so a change
     * in Symfony is noticed: it refuses the valid `1.0`, never accepts the invalid `1.5`.
     *
     * @param array<string, mixed> $property
     */
    #[DataProvider('integralFloatCases')]
    public function testAnIntegralFloatIsTheInteger(GenerationMode $mode, string $key, array $property): void
    {
        $spec = self::probeSpec($property);
        $spec['components']['schemas']['Level'] = ['type' => 'integer', 'enum' => [1, 2, 3]];

        $this->assertSame(
            expected: ['valid' => $mode !== GenerationMode::Symfony, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'integral-float-' . $key, '{"f":1.0}', '{"f":1.5}'),
        );
    }

    /**
     * `null` for an object the schema does not let be null is refused, sent or not required alike.
     * Symfony's serializer denormalized the `null` into an empty object — `new Inner()` — and the
     * setter took it, so `{"f": null}` passed wherever `Inner` required nothing; it failed only by
     * accident, on the constructor, where `Inner` did. Where the schema admits null, null passes.
     *
     * @param array<string, mixed> $property
     */
    #[DataProvider('nullForAnObjectCases')]
    public function testNullForAnObjectIsJudgedByTheSchema(GenerationMode $mode, string $key, string $version, array $property, bool $required, bool $nullAccepted): void
    {
        $spec = self::probeSpec($property);
        $spec['openapi'] = $version;
        $spec['components']['schemas']['Probe']['required'] = $required ? ['f'] : [];
        $spec['components']['schemas']['Inner'] = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => $nullAccepted],
            actual: $this->verdict($mode, $spec, 'null-object-' . $key, '{"f":{"a":1}}', '{"f":null}'),
        );
    }

    /**
     * A reference by `$anchor`, by an `$id` (relative to the resource it sits in, absolute, or a URN),
     * a JSON pointer INTO an embedded `$id` resource and a `$dynamicRef` all name a schema the
     * document declares, so each must constrain the value like a `#/components/schemas/…` pointer
     * does. They used to resolve to nothing and the constraint vanished: every mode accepted the
     * invalid payload. The plain pointers are pinned beside them — the same resolution path handles
     * both now.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, mixed> $extraComponents
     */
    #[DataProvider('schemaResourceReferenceCases')]
    public function testSchemaResourceReferencesConstrainInEveryMode(
        string $key,
        array $propertySchema,
        array $extraComponents,
        string $validJson,
        string $invalidJson,
    ): void {
        $spec = self::probeSpec($propertySchema);
        foreach ($extraComponents as $name => $component) {
            $spec['components']['schemas'][$name] = $component;
        }

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * `unevaluatedProperties` and `unevaluatedItems` read what every in-place applicator beside them
     * evaluated: `properties`, `patternProperties`, `additionalProperties`, `prefixItems`, `items` and
     * `contains` of the schema itself, of every `allOf` branch, of each `anyOf`/`oneOf` branch that
     * matched, of the `if`/`then`/`else` arm that applied, of a triggered `dependentSchemas` entry and
     * of a `$ref` target — and nothing from a branch that failed. Runtime, laravel and laravel-data
     * refused valid payloads here: the keys an `allOf` branch, a `$ref` or an `additionalProperties:
     * true` evaluated came out unevaluated, because the class closed itself on its own declared names
     * or the reference was gone from the constraints.
     *
     * Symfony and yii3 hydrate first, and a key no class declares does not survive that — the closed
     * object limitation README.support-matrix documents. Only there do they accept the invalid payload.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $extraComponents
     */
    #[DataProvider('unevaluatedAnnotationCases')]
    public function testUnevaluatedKeywordsSeeWhatInPlaceApplicatorsEvaluated(
        string $key,
        array $schema,
        array $extraComponents,
        string $validJson,
        string $invalidJson,
        bool $atRoot,
        bool $closedObjectDiverges,
    ): void {
        if ($atRoot) {
            $spec = self::probeSpec(['type' => 'string']);
            $spec['components']['schemas']['Probe'] = $schema;
        } else {
            $spec = self::probeSpec($schema);
        }
        foreach ($extraComponents as $name => $component) {
            $spec['components']['schemas'][$name] = $component;
        }

        $diverges = [];
        if ($closedObjectDiverges) {
            $reason = 'documented: a closed object is not enforceable once hydrated (README.support-matrix) — '
                . 'the undeclared key is dropped before any generated check runs';
            $diverges = [
                ...self::diverges(mode: GenerationMode::Symfony, expected: ['valid' => true, 'invalid' => true], reason: $reason),
                ...self::diverges(mode: GenerationMode::Yii3, expected: ['valid' => true, 'invalid' => true], reason: $reason),
            ];
        }

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            diverges: $diverges,
            context: $key,
        );
    }

    /**
     * An `enum` beside a scalar keyword (`minimum`, `minLength`, `pattern`): both apply, the keyword
     * to the member that was sent. yii3 put the keyword's rule on the property the hydrator had already
     * turned into the generated backed enum, so `GreaterThanOrEqual(0)` judged the enum OBJECT and
     * refused every member, the valid ones included. The keyword is still enforced: a member it rules
     * out is refused.
     *
     * @param array<string, mixed> $schema
     */
    #[DataProvider('enumBesideAScalarKeywordCases')]
    public function testAnEnumBesideAScalarKeywordKeepsItsValidMembers(
        GenerationMode $mode,
        string $key,
        array $schema,
        bool $required,
        string $validJson,
        string $invalidJson,
    ): void {
        $spec = self::probeSpec($schema);
        if (!$required) {
            $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => ['f' => $schema]];
        }
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'enum-beside-keyword-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * `additionalProperties: false` on a class one of whose DECLARED properties is a nested class. yii3
     * dropped such a property from the interpreter's `properties` — its own class validates it — and
     * with it the name, so the closed object refused the key as "additional property" for every value
     * it could hold. The value is still checked by its own class.
     */
    #[DataProvider('closedClassWithANestedPropertyCases')]
    public function testADeclaredNestedPropertyIsNotAnAdditionalOne(
        GenerationMode $mode,
        string $key,
        bool $onlyNested,
        string $validJson,
        string $invalidJson,
    ): void {
        $schemas = $onlyNested
            ? [
                'Flags' => ['type' => 'object', 'properties' => ['a' => ['type' => 'boolean']]],
                'Probe' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => ['flags' => ['$ref' => '#/components/schemas/Flags']],
                ],
            ]
            : [
                'Leaf' => ['type' => 'object', 'properties' => ['v' => ['type' => 'string']]],
                'Probe' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'leaf' => ['$ref' => '#/components/schemas/Leaf'],
                        'parent' => ['$ref' => '#/components/schemas/Probe'],
                        'leaves' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Leaf']],
                        'tags' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                    ],
                ],
            ];
        $spec = ['openapi' => '3.1.0', 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => $schemas]];
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'closed-nested-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * An optional object property with a schema `default` PHP cannot spell as a constant. laravel mode
     * read "has a default" and declared it non-nullable with nothing to fall back on, so a payload that
     * left the key out died in `fromValidated()` with a TypeError — every one of them.
     */
    #[DataProvider('objectDefaultCases')]
    public function testAnAbsentObjectWithADefaultIsAccepted(GenerationMode $mode, string $key, string $validJson, string $invalidJson): void
    {
        $inner = ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Inner' => $inner,
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'e' => [...$inner, 'default' => ['x' => 1]],
                            'g' => ['$ref' => '#/components/schemas/Inner', 'default' => ['x' => 2]],
                            'n' => ['type' => 'integer', 'default' => 4],
                        ],
                    ],
                ],
            ],
        ];
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, $spec, 'object-default-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * The `type: object` wire check (support matrix "a JSON array for a `type: object` property") at
     * every depth of a self-referring schema, in the modes that make it. The Laravel modes stopped at
     * the first level that refers back: `{"meta": [1]}` was refused and `{"next": {"meta": [1]}}`
     * accepted, hydrated as an empty object.
     */
    #[DataProvider('wireShapeBelowRecursionCases')]
    public function testTheWireShapeIsCheckedBelowASelfReferringLevel(
        GenerationMode $mode,
        string $key,
        bool $throughAnotherClass,
        string $validJson,
        string $invalidJson,
    ): void {
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(
                mode: $mode,
                spec: $throughAnotherClass ? self::recursionBelowARootSpec() : self::selfReferringSpec(),
                key: 'wire-below-recursion-' . $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * A JSON array where an object belongs, below a `oneOf`/`anyOf`/`allOf` member (support matrix
     * "a JSON array for a `type: object` property"). The runtime walk of the raw shapes read only
     * `type`, `items` and the property keywords and never stepped into composition, so `[[1, 2]]` for
     * a union of a list of objects and `null` was accepted and written back unchanged. A union keeps
     * the list when one of its members takes it, and `null` stays `null`.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, mixed> $extraSchemas
     */
    #[DataProvider('listBelowACompositionMemberCases')]
    public function testAListWhereAnObjectBelongsIsRefusedBelowACompositionMember(
        string $key,
        array $propertySchema,
        array $extraSchemas,
        string $validJson,
        string $invalidJson,
    ): void {
        $spec = self::probeSpec($propertySchema);
        $spec['components']['schemas'] += $extraSchemas;

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->runtimeVerdict(spec: $spec, key: 'list-below-composition-' . $key, validJson: $validJson, invalidJson: $invalidJson),
            message: $key,
        );
    }

    /**
     * Below a self-referring level the Laravel modes report each problem once, under the path it is
     * about — README.laravel "a violation is reported once" and "an error sits under the field it is
     * about". The rule that checks such a level folded the inner messages into one error on the outer
     * key (`child: child.child: child.child: validation.array`), and a mistake the interpreter also saw
     * came back a second time under its own key.
     */
    #[DataProvider('laravelModes')]
    public function testASelfReferringLevelReportsEachErrorOnceAtItsPath(GenerationMode $mode): void
    {
        $cases = [
            '{"value":"x"}' => ['value' => ['validation.integer']],
            '{"value":1,"child":{"value":"x"}}' => ['child.value' => ['validation.integer']],
            '{"value":1,"child":{"value":2,"child":{"value":3,"child":"str"}}}' => ['child.child.child' => ['validation.array']],
            '{"value":1,"kids":[{"value":1,"kids":[{"value":1},{"value":"x"}]}]}' => ['kids.0.kids.1.value' => ['validation.integer']],
            '{"value":1,"child":{"value":1,"child":{"value":1,"shape":[1]}}}' => ['child.child.shape' => ['child.child.shape expects object, got array.']],
            '{"value":1,"child":{"value":1,"child":{"value":1}}}' => [],
        ];
        foreach ($cases as $json => $expected) {
            $this->assertSame(
                expected: $expected,
                actual: $this->laravelModeErrors($mode, self::selfReferringSpec(), 'recursive-error-paths', $json),
                message: $mode->value . ': ' . $json,
            );
        }
    }

    /**
     * A JSON number past the float range (`1e400`) decodes to INF. Laravel's `multiple_of` threw
     * `MathException` on it — a 500 for any client — and `numeric` took it into the DTO, where no JSON
     * encoder could write it back. Every mode refuses it now — a plain property, one bounded on a
     * single side, a list item and a map value, either sign — and still takes the largest finite
     * double. Symfony took it on a property of the class until 3.0 (a finite `Range` for the missing
     * side now), and Symfony and yii3 in a plain list or map (the interpreter's `number` check now asks
     * `is_finite()`). Beside a `multipleOf` a finite `Range` runs before `DivisibleBy` under
     * `Sequentially`: `fmod(INF, …)` is a NAN PHP 8.5 warns about — the support matrix row "a number
     * past the float range". The number member of an `anyOf` beside a string took it too: Symfony's
     * `AtLeastOneOf` branch was `Type('float')` alone (a finite `Range` follows it now), and runtime's
     * `number` check of a union list item did not ask `is_finite()`.
     */
    #[DataProvider('overflowingNumberCases')]
    public function testANumberPastTheFloatRangeIsRefused(GenerationMode $mode, string $key, string $invalidJson): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'step' => ['type' => 'number', 'multipleOf' => 0.01],
                            'count' => ['type' => 'integer', 'multipleOf' => 3],
                            'halves' => ['type' => 'array', 'items' => ['type' => 'number', 'multipleOf' => 0.5]],
                            'weights' => ['type' => 'object', 'additionalProperties' => ['type' => 'number', 'multipleOf' => 0.5]],
                            'ratio' => ['type' => 'number'],
                            'limit' => ['type' => 'number', 'maximum' => 10],
                            'floor' => ['type' => 'number', 'minimum' => 0],
                            'ratios' => ['type' => 'array', 'items' => ['type' => 'number']],
                            'scores' => ['type' => 'object', 'additionalProperties' => ['type' => 'number']],
                            'either' => ['anyOf' => [['type' => 'number'], ['type' => 'string']]],
                            'eithers' => ['type' => 'array', 'items' => ['anyOf' => [['type' => 'number'], ['type' => 'string']]]],
                            'single' => ['oneOf' => [['type' => 'number', 'maximum' => 5], ['type' => 'string']]],
                        ],
                    ],
                ],
            ],
        ];
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(
                mode: $mode,
                spec: $spec,
                key: 'overflowing-number-' . $key,
                validJson: '{"step":0.02,"count":3,"halves":[0.5],"weights":{"a":1},"ratio":1.7976931348623157e308,'
                    . '"limit":-1.7976931348623157e308,"floor":1.7976931348623157e308,"ratios":[-1.7976931348623157e308,2],'
                    . '"scores":{"a":1.7976931348623157e308},"either":1.7976931348623157e308,"eithers":["a",-1.7976931348623157e308],'
                    . '"single":-1.7976931348623157e308}',
                invalidJson: $invalidJson,
            ),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * An enum component named with keywords beside it, as a branch of a property's union —
     * `gibbon: {anyOf: [{$ref: Rank, multipleOf: 2}, {type: null}]}` — on an inline object member of a
     * union Symfony holds as the decoded array. The held schema kept the branch as "is a Rank", the PHP
     * enum the array never holds, so Symfony refused every valid `-10` (metamorphic seed 130379,
     * `extractComponent`). The enum is spelled as its members there now, the keywords beside it kept.
     */
    #[DataProvider('everyMode')]
    public function testAnEnumReferenceBranchBelowAHeldUnionIsJudgedByItsMembers(GenerationMode $mode): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Rank' => ['type' => 'integer', 'enum' => [-10, 4]],
                    'Olive' => ['type' => 'object', 'required' => ['hyena'], 'properties' => ['hyena' => ['type' => 'boolean']], 'additionalProperties' => false],
                    'Probe' => ['type' => 'object', 'properties' => ['vole' => ['oneOf' => [
                        ['anyOf' => [
                            [
                                'type' => 'object',
                                'required' => ['hyena', 'gibbon'],
                                'additionalProperties' => false,
                                'properties' => [
                                    'hyena' => ['type' => 'boolean'],
                                    'gibbon' => ['anyOf' => [['$ref' => '#/components/schemas/Rank', 'multipleOf' => 2, 'exclusiveMinimum' => -12], ['type' => 'null']]],
                                ],
                            ],
                            ['$ref' => '#/components/schemas/Olive'],
                        ]],
                        ['type' => 'array', 'items' => ['type' => 'boolean'], 'maxItems' => 2],
                    ]]]],
                ],
            ],
        ];
        foreach (['{"vole":{"hyena":false,"gibbon":-10}}' => '{"vole":{"hyena":false,"gibbon":5}}', '{"vole":{"hyena":true,"gibbon":null}}' => '{"vole":{"hyena":false,"gibbon":"x"}}'] as $valid => $invalid) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict(
                    mode: $mode,
                    spec: $spec,
                    key: 'enum-reference-branch-below-a-held-union',
                    validJson: $valid,
                    invalidJson: $invalid,
                ),
                message: $mode->value . ': ' . $valid,
            );
        }
    }

    /**
     * A union member that wraps an annotated reference in `allOf` — `{allOf: [{$ref: Amber, description:
     * inner}], description: outer}` — is the reference, whatever the two descriptions say. The normalizer
     * merged the wrapper only when its prose agreed with the reference's; otherwise the member stayed
     * wrapped, Amber implemented no union interface, and runtime and both Laravel modes refused every
     * payload ("Unsupported type: Indigo"). Prose that disagrees now merges, the outer side's kept
     * (metamorphic seed 130376, `annotateRef`).
     */
    #[DataProvider('everyMode')]
    public function testAUnionMemberWrappingAnAnnotatedReferenceIsThatReference(GenerationMode $mode): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Crimson' => ['type' => 'object', 'required' => ['tapir'], 'properties' => ['tapir' => ['type' => 'integer']]],
                    'Amber' => ['type' => 'object', 'required' => ['egret'], 'properties' => ['egret' => ['type' => 'number']]],
                    'Indigo' => ['anyOf' => [
                        ['$ref' => '#/components/schemas/Crimson'],
                        ['allOf' => [['$ref' => '#/components/schemas/Amber', 'description' => 'The inner word.']], 'description' => 'The outer word.', 'title' => 'Object'],
                    ]],
                    'Probe' => ['type' => 'object', 'properties' => ['toucan' => ['$ref' => '#/components/schemas/Indigo']]],
                ],
            ],
        ];
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(
                mode: $mode,
                spec: $spec,
                key: 'union-member-wrapping-an-annotated-reference',
                validJson: '{"toucan":{"egret":4}}',
                invalidJson: '{"toucan":{"egret":"x"}}',
            ),
            message: $mode->value,
        );
    }

    /**
     * An inline `oneOf` of two object members wrapped in the 3.1 "X or null" (`anyOf: [{oneOf: [{…},
     * $ref Mauve]}, {type: null}]`) still refuses an object both members accept. Runtime read the outer
     * `anyOf` alone: it built the first class that took the payload and never tried the second, so
     * `{"urchin": 0}` passed — the bare `oneOf` refused it. Found by the fuzzer (seed 120022). The same
     * `oneOf` as one branch of a wider `anyOf` (beside a null and a boolean) took it too: the generator
     * now lists the classes of such a branch (`x-php-one-of-members`), and two of them accepting the value
     * fail the branch. A list item and a map value are controls.
     */
    #[DataProvider('nullWrappedOneOfCases')]
    public function testANullWrappedOneOfOfObjectsRefusesAValueTwoMembersAccept(GenerationMode $mode, string $property): void
    {
        $twoMembers = static fn(array $third): array => ['oneOf' => [
            ['type' => 'object', 'properties' => ['urchin' => ['type' => 'integer']]],
            ['$ref' => '#/components/schemas/Mauve'],
            ...$third,
        ]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Mauve' => ['type' => 'object', 'required' => ['urchin'], 'properties' => ['urchin' => ['type' => 'integer']]],
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'panda' => ['anyOf' => [$twoMembers([]), ['type' => 'null']]],
                            'koala' => ['anyOf' => [['type' => 'null'], $twoMembers([['type' => 'boolean']])]],
                            'pandas' => ['type' => 'array', 'items' => ['anyOf' => [$twoMembers([]), ['type' => 'null']]]],
                            // Not a null pair: the `oneOf` beside a null AND a boolean.
                            'lemur' => ['anyOf' => [$twoMembers([]), ['type' => 'null'], ['type' => 'boolean']]],
                            'lemurs' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'boolean'], $twoMembers([])]]],
                        ],
                    ],
                ],
            ],
        ];
        $wrap = static fn(string $value): string => match ($property) {
            'pandas' => '[' . $value . ']',
            'lemurs' => '{"a":' . $value . '}',
            default => $value,
        };
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(
                mode: $mode,
                spec: $spec,
                key: 'null-wrapped-one-of-' . $property,
                validJson: '{"' . $property . '":' . $wrap('{"other":1}') . '}',
                invalidJson: '{"' . $property . '":' . $wrap('{"urchin":0}') . '}',
            ),
            message: $mode->value . ': ' . $property,
        );
    }

    /**
     * "One of M, or null" for an inline union M, in its 3.1 spelling (the null pair of the union) and its
     * 3.0 one (`{allOf: [{oneOf|anyOf: M}], nullable: true}`): both normalize to the union with an honoured
     * `nullable` beside it, and the verdicts are those of the union — null and a value one member takes
     * pass, a value no member takes fails, a value both members take fails a `oneOf` and passes an `anyOf`.
     */
    #[DataProvider('nullableInlineUnionCases')]
    public function testANullableInlineUnionJudgesAlikeInBothSpellings(GenerationMode $mode, string $outer, string $inner, string $version): void
    {
        $union = [$inner => [
            ['type' => 'object', 'properties' => ['urchin' => ['type' => 'integer']]],
            ['$ref' => '#/components/schemas/Mauve'],
        ]];
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Mauve' => ['type' => 'object', 'required' => ['urchin'], 'properties' => ['urchin' => ['type' => 'integer']]],
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'panda' => $version === '3.0.3'
                                ? ['allOf' => [$union], 'nullable' => true]
                                : [$outer => [$union, ['type' => 'null']]],
                        ],
                    ],
                ],
            ],
        ];
        $key = 'nullable-inline-union-' . $outer . '-' . $inner . '-' . $version;

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(mode: $mode, spec: $spec, key: $key, validJson: '{"panda":null}', invalidJson: '{"panda":5}'),
            message: $mode->value . ': null / none',
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => $inner === 'anyOf'],
            actual: $this->verdict(mode: $mode, spec: $spec, key: $key, validJson: '{"panda":{"other":1}}', invalidJson: '{"panda":{"urchin":0}}'),
            message: $mode->value . ': one member / two members',
        );
    }

    /**
     * The same "one of M, or null" with keywords asserting on the union's value beside it — in 3.1 on the
     * union inside the null pair, in 3.0 beside the union under the idiom's `nullable`. Null passes them;
     * any other value is judged by the union AND them: a value one member takes but the keyword refuses
     * (`{}` below `minProperties: 1`) fails. `not` judges null under a 3.0 `nullable` (README.validation)
     * and never beside the 3.1 null member: there the two spellings are two schemas and stay apart.
     *
     * @param array<string, mixed> $siblings
     */
    #[DataProvider('nullableAssertedInlineUnionCases')]
    public function testANullableInlineUnionWithAssertingSiblingsJudgesAlikeInBothSpellings(
        GenerationMode $mode,
        string $outer,
        string $inner,
        string $version,
        array $siblings,
        string $bothJson,
        string $refusedJson,
    ): void {
        $union = [$inner => [
            ['type' => 'object', 'properties' => ['urchin' => ['type' => 'integer'], 'other' => ['type' => 'integer'], 'tint' => ['type' => 'integer']]],
            ['$ref' => '#/components/schemas/Mauve'],
        ]] + $siblings;
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Mauve' => ['type' => 'object', 'required' => ['urchin'], 'properties' => ['urchin' => ['type' => 'integer'], 'other' => ['type' => 'integer']]],
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'panda' => $version === '3.0.3'
                                ? ['allOf' => [$union], 'nullable' => true]
                                : [$outer => [$union, ['type' => 'null']]],
                        ],
                    ],
                ],
            ],
        ];
        $key = 'nullable-asserted-union-' . $outer . '-' . $inner . '-' . $version . '-' . implode('-', array_keys($siblings));
        $nullJudged = $version === '3.0.3' && array_key_exists('not', $siblings);

        $this->assertSame(
            expected: ['valid' => !$nullJudged, 'invalid' => false],
            actual: $this->verdict(mode: $mode, spec: $spec, key: $key, validJson: '{"panda":null}', invalidJson: '{"panda":5}'),
            message: $mode->value . ': null / none',
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => $inner === 'anyOf'],
            actual: $this->verdict(mode: $mode, spec: $spec, key: $key, validJson: '{"panda":{"other":1}}', invalidJson: '{"panda":' . $bothJson . '}'),
            message: $mode->value . ': one member / two members',
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(mode: $mode, spec: $spec, key: $key, validJson: '{"panda":{"other":1}}', invalidJson: '{"panda":' . $refusedJson . '}'),
            message: $mode->value . ': one member / one member the sibling refuses',
        );
    }

    /**
     * A key-counting keyword beside a union counts the keys the body sent, also those the member class
     * built from it does not declare: the runtime counted what the object held, and `{"other": 1}`, built
     * as a member with no property of that name, failed `minProperties: 1`. Symfony drops such a key before
     * anything validates (README.symfony) and is not asked.
     */
    #[DataProvider('modesButSymfony')]
    public function testAKeyCountBesideAUnionCountsTheUndeclaredKeysSent(GenerationMode $mode): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Mauve' => ['type' => 'object', 'required' => ['urchin'], 'properties' => ['urchin' => ['type' => 'integer']]],
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'panda' => [
                                'oneOf' => [
                                    ['type' => 'object', 'properties' => ['urchin' => ['type' => 'integer']]],
                                    ['$ref' => '#/components/schemas/Mauve'],
                                ],
                                'minProperties' => 1,
                                'maxProperties' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(mode: $mode, spec: $spec, key: 'union-key-count-undeclared', validJson: '{"panda":{"other":1}}', invalidJson: '{"panda":{}}'),
            message: $mode->value . ': one undeclared key / none',
        );
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(mode: $mode, spec: $spec, key: 'union-key-count-undeclared', validJson: '{"panda":{"other":1}}', invalidJson: '{"panda":{"other":1,"more":2}}'),
            message: $mode->value . ': one undeclared key / two',
        );
    }

    /**
     * laravel-data reports an object-level error under a usable key, without a leading space.
     */
    public function testLaravelDataKeysObjectLevelErrors(): void
    {
        $spec = self::probeSpec(['type' => 'string']);
        $spec['components']['schemas']['Probe'] = [
            'type' => 'object',
            'additionalProperties' => false,
            'minProperties' => 1,
            'properties' => ['code' => ['type' => 'string']],
        ];
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::LaravelData, 'object-error-keys'), 'laravel-data');
        LaravelDataContainer::boot();
        $errors = static fn(string $json): mixed => LaravelDataContainer::withRequest(
            json: $json,
            work: static function (LaravelRequest $request) use ($fqcn): array {
                try {
                    $fqcn::from($request);
                } catch (ValidationException $exception) {
                    return $exception->errors();
                }

                return [];
            },
        );

        $this->assertSame(['bad' => ['payload has additional property "bad" which is not allowed.']], $errors('{"bad":1}'));
        $this->assertSame(['payload' => ['payload must have at least 1 property.']], $errors('{}'));
    }

    /**
     * A JSON string or 0/1 where the schema says integer, number or boolean: refused in every mode — the
     * support matrix row "a numeric string for `type: integer`". The framework rules are lenient in the
     * Laravel modes and yii3, because a query string or a form sends exactly these; Laravel mode reads
     * the raw JSON body in `withValidator()` since 2.15.81, laravel-data since 3.0, and yii3's raw
     * `#[Validate]` of a class that arrives as JSON takes a JSON number and boolean alone since 3.0.
     */
    public function testAJsonScalarIsReadStrictlyInEveryMode(): void
    {
        foreach ([['integer', '5', '"5"'], ['number', '1.5', '"1.5"'], ['boolean', 'true', '1'], ['boolean', 'false', '"0"']] as [$type, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                $this->assertSame(
                    expected: ['valid' => true, 'invalid' => false],
                    actual: $this->verdict($mode, self::probeSpec(['type' => $type]), 'lenient-' . $type . $invalid, '{"f":' . $valid . '}', '{"f":' . $invalid . '}'),
                    message: $mode->value . ' ' . $type . ' ' . $invalid,
                );
            }
        }
    }

    public function testSymfonyStrictContextRequiresNullableKeys(): void
    {
        foreach (['null', ['string', 'null']] as $index => $type) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->symfonyVerdict(
                    spec: self::probeSpec(['type' => $type]),
                    key: 'strict-null-presence-' . $index,
                    validJson: '{"f":null}',
                    invalidJson: '{}',
                    context: ['require_all_properties' => true],
                ),
            );
        }
    }

    /**
     * A JSON array is not an object, and `{"f":[1,2]}` used to be accepted in every mode — read as a map
     * keyed 0..n-1. The distinction only exists in the RAW body: once PHP has decoded it, an object whose
     * keys are exactly 0..n-1 and an array are the same value.
     *
     * So the check lives wherever the raw shape is still reachable: the runtime deserializer decodes the
     * body itself, and a Laravel FormRequest hands `withValidator()` the undecoded body. Symfony mode
     * cannot — `#[MapRequestPayload]` denormalizes first and a constraint only ever sees the array — so
     * it is the one mode that still accepts it, pinned here rather than left to be discovered.
     */
    public function testAJsonArrayIsRefusedForATypeObjectPropertyWhereverTheRawBodyIsReachable(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'object', 'additionalProperties' => ['type' => 'integer']]);
        $key = 'object vs array';
        $asArray = '{"f":[1,2]}';

        // The two modes that build the object before validating it: by then the array IS the map, and
        // nothing downstream can tell the two apart again.
        $symfonyIsBlind = array_merge(
            self::diverges(
                mode: GenerationMode::Symfony,
                expected: ['valid' => true, 'invalid' => true],
                reason: 'the serializer denormalizes before any constraint runs, so the array IS the map by then',
            ),
            self::diverges(
                mode: GenerationMode::Yii3,
                expected: ['valid' => true, 'invalid' => true],
                reason: 'the hydrator fills the object before the validator runs, and it reads the object, not the body',
            ),
        );

        // A plain map is accepted, the array is not.
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, '{"f":{"a":1}}', $asArray),
            diverges: $symfonyIsBlind,
            context: $key,
        );

        // And a JSON object whose keys are 0..n-1 stays an object — the check must not overreach.
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key . ' dense', '{"f":{"0":1,"1":2}}', $asArray),
            diverges: $symfonyIsBlind,
            context: $key . ' dense',
        );

        // The same question for a SCHEMA-shaped object, which becomes a nested DTO: with no required
        // property, `[1,2]` used to hydrate an object with everything absent.
        $nested = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => ['$ref' => '#/components/schemas/Inner']],
                    ],
                    'Inner' => [
                        'type' => 'object',
                        'properties' => ['a' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $nested, 'nested object', '{"f":{"a":1}}', $asArray),
            diverges: $symfonyIsBlind,
            context: 'nested object',
        );
    }

    /**
     * JSON Schema 2020-12 §6.1.1: a number with a ZERO fractional part is an integer. So `42.0` is a
     * valid `type: integer` payload and `42.5` is not — while PHP decodes both to a float, which is why
     * all three modes used to reject both alike.
     *
     * Runtime and Laravel mode now follow the spec, hydration included. Symfony mode cannot: the
     * serializer type-checks `int $f` before any generated constraint is reached, and that check lives
     * in the caller's serializer rather than in emitted code. It rejects cleanly (a denormalization
     * error, not a TypeError), and the deviation is pinned here so it stays a known boundary.
     */
    public function testAnIntegralFloatIsAnIntegerWhereverTheGeneratorOwnsTheCheck(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'integer', 'minimum' => 10]);
        $key = 'integral float';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, '{"f":42.0}', '{"f":42.5}'),
            diverges: array_merge(
                // Both rejected — the serializer never hands the value to a constraint.
                self::diverges(
                    mode: GenerationMode::Symfony,
                    expected: ['valid' => false, 'invalid' => false],
                    reason: 'the serializer type-checks `int $f` first, so 42.0 is refused before generated code runs',
                ),
            ),
            context: $key,
        );
    }

    /**
     * The keyword matrix above cannot host `additionalProperties: false` or
     * `unevaluatedProperties: false` on a DTO-shaped schema, because the modes do not agree on the
     * payload the keyword forbids — the case would fail the "must discriminate" sanity check in two
     * modes and pass in the third. That is worth stating explicitly rather than leaving as a hole.
     *
     * Runtime and Symfony bind the payload into a typed object BEFORE validating it, and an undeclared
     * key has nowhere to go: the Symfony serializer drops it, and the runtime deserializer only reads
     * the properties the schema declares. So for them the rule can only fire where the value stays an
     * array — a map (`additionalProperties: {…}`), which the matrix does cover.
     *
     * Laravel mode does reject it, and that surfaced only once this suite iterated its modes instead of
     * naming two of them: the emitted interpreter runs over the raw payload before anything is
     * hydrated, so `extra` is still there to be seen (`f has additional property "extra" which is not
     * allowed`). It is the reading the schema asked for; the other two are the ones falling short, and
     * closing that gap is a change to the runtime deserializer, not to this test.
     *
     * A rule that reads the declared keys still works on a DTO value; see
     * `GeneratedConstraintsIntegrationTest::testDeclaredPropertiesAreNotReportedAsUnevaluatedOnADtoValue`,
     * where dropping those names made a valid payload fail.
     */
    public function testAClosedObjectRefusesAnUndeclaredKeyWhereverTheRawBodyIsReachable(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => [
                            'f' => [
                                'type' => 'object',
                                'properties' => ['known' => ['type' => 'string']],
                                'additionalProperties' => false,
                                'unevaluatedProperties' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $key = 'unknown keys are dropped';
        $withExtra = '{"f":{"known":"a","extra":"b"}}';

        // The CONFORMANT answer is refusal: the document closed the object. Every mode that can
        // still see the raw body gives it — runtime holds the body, and the two rule-based modes
        // run their interpreter over it. The two that cannot are named below.
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, '{"f":{"known":"a"}}', $withExtra),
            diverges: [
                ...self::diverges(
                    mode: GenerationMode::Symfony,
                    expected: ['valid' => true, 'invalid' => true],
                    reason: 'the serializer denormalizes before any constraint runs, so the undeclared key is '
                        . 'already gone by the time generated code is reached',
                ),
                ...self::diverges(
                    mode: GenerationMode::Yii3,
                    expected: ['valid' => true, 'invalid' => true],
                    reason: 'the hydrator fills the object first and the validator reads the OBJECT, so a key '
                        . 'the schema never declared has nowhere to survive',
                ),
            ],
            context: $key,
        );

        // The same keyword at the TOP of the component, which is the shape the support matrix's row
        // actually names ("on a DTO-shaped schema") and the shape nothing here used to drive. Laravel
        // and laravel-data accepted the undeclared key: the interpreter's literal is keyed by property,
        // so a keyword belonging to the object itself had nowhere to travel, and the object slot beside
        // it did not carry the closed flag. Runtime refused the same payload, one level of nesting
        // away from an identical document.
        $rootSpec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['known'],
                        'additionalProperties' => false,
                        'properties' => ['known' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $rootKey = 'unknown keys are dropped at the root';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $rootSpec,
                key: $rootKey,
                validJson: '{"known":"a"}',
                invalidJson: '{"known":"a","extra":"b"}',
            ),
            diverges: [
                ...self::diverges(
                    mode: GenerationMode::Symfony,
                    expected: ['valid' => true, 'invalid' => true],
                    reason: 'the same reason as the nested shape above: the serializer denormalizes first',
                ),
                ...self::diverges(
                    mode: GenerationMode::Yii3,
                    expected: ['valid' => true, 'invalid' => true],
                    reason: 'the same reason as the nested shape above: the hydrator fills the object first',
                ),
            ],
            context: $rootKey,
        );

        // Closed AND patterned. A key the patterns claim is not additional — JSON Schema evaluates
        // `patternProperties` before deciding — so the VALID payload here carries one, and refusing it
        // is the failure this pins. Runtime did refuse it: its root check compared body keys against
        // the declared parameters alone and never read the patterns, which is the one shape where
        // being strict is simply wrong. The invalid payload's key matches no pattern and no property,
        // so it must still be refused; a fix that stopped closing the object would pass the first
        // assertion and fail this one.
        $patternedSpec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['known'],
                        'additionalProperties' => false,
                        'patternProperties' => ['^x_' => ['type' => 'string']],
                        'properties' => ['known' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $patternedKey = 'a patterned key is not an undeclared one';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $patternedSpec,
                key: $patternedKey,
                validJson: '{"known":"a","x_extra":"b"}',
                invalidJson: '{"known":"a","nope":"b"}',
            ),
            diverges: [
                ...self::diverges(
                    mode: GenerationMode::Symfony,
                    expected: ['valid' => true, 'invalid' => true],
                    reason: 'the same reason as the two shapes above: the serializer denormalizes first',
                ),
                ...self::diverges(
                    mode: GenerationMode::Yii3,
                    expected: ['valid' => true, 'invalid' => true],
                    reason: 'the same reason as the two shapes above: the hydrator fills the object first',
                ),
            ],
            context: $patternedKey,
        );
    }

    /**
     * OPTIONAL is not NULLABLE, and the keyword matrix cannot say so: every probe there makes the
     * property required, so a present-but-null value for an optional property was measured by nobody.
     *
     * It was accepted in laravel mode, because the rule builder emitted `nullable` for every property
     * that was not required — `sometimes` already covers the absent key, so all `nullable` added was
     * permission to send a value the schema never allowed. Runtime mode rejects it, and that is the
     * verdict this pins.
     *
     * Symfony mode cannot: the property is optional, therefore its PHP type is nullable, therefore no
     * `#[Assert\NotNull]` is emitted — a known boundary, asserted here rather than left to be found.
     */
    public function testAnOptionalPropertyIsNotNullable(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['keep'],
                        'properties' => [
                            'keep' => ['type' => 'string'],
                            // Optional, and `nullable` is nowhere in the schema.
                            'f' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
        ];

        $key = 'optional is not nullable';
        $valid = '{"keep":"x","f":["a"]}';
        $asNull = '{"keep":"x","f":null}';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $valid, $asNull),
            // Symfony agrees since its setter admits null only where the schema does.
            diverges: [],
            context: $key,
        );

        // The same property WITH `nullable` must accept the null in every mode, or the assertion above
        // would read as "laravel rejects null", which is not what the schema asked for.
        $nullableSpec = $spec;
        $nullableSpec['components']['schemas']['Probe']['properties']['f']['nullable'] = true;
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => true],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $nullableSpec, $key . ' nullable', $valid, $asNull),
            context: $key . ' nullable',
        );
    }

    /**
     * `nullable: true` NEXT TO a union means the same as a `{type: null}` variant INSIDE it, and only the
     * spelled form used to reach the emitted interpreter.
     *
     * So a document written the first way had its own `null` refused — "does not match any oneOf branch
     * (expected integer or string, got null)" — in symfony, laravel and laravel-data mode, while runtime
     * mode read the schema directly and always accepted it. Three modes wrong about a value the document
     * explicitly allows, and no case in the matrix could see it: every probe there is either a union
     * without `nullable` or a `nullable` without a union.
     */
    public function testNullableNextToAUnionMeansTheSameAsANullBranch(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        // Both spellings, held to the same verdict — that equivalence IS the assertion.
        $spellings = [
            'nullable beside the union' => [
                'oneOf' => [['type' => 'integer', 'minimum' => 10], ['type' => 'string']],
                'nullable' => true,
            ],
            'a null branch inside the union' => [
                'oneOf' => [['type' => 'integer', 'minimum' => 10], ['type' => 'string'], ['type' => 'null']],
            ],
            // The 3.0 spelling of that branch: it extracted to the bare permission, which the
            // interpreter dropped, so Symfony refused the null the branch stands for.
            'a 3.0 nullable branch inside the union' => [
                'oneOf' => [['type' => 'integer', 'minimum' => 10], ['type' => 'string'], ['nullable' => true]],
            ],
        ];

        foreach ($spellings as $key => $propertySchema) {
            $spec = self::probeSpec($propertySchema);

            // `null` is allowed; an integer below the branch's own minimum is not.
            $this->assertEveryModeYields(
                expected: ['valid' => true, 'invalid' => false],
                observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, '{"f":null}', '{"f":5}'),
                context: $key,
            );
        }

        // The same branch beside a `$ref`, which Symfony matches by class rather than by schema.
        $key = 'a 3.0 nullable branch beside a reference';
        $spec = self::probeSpec(['oneOf' => [['$ref' => '#/components/schemas/Widget'], ['nullable' => true]]]);
        $spec['components']['schemas']['Widget'] = [
            'type' => 'object',
            'required' => ['id'],
            'properties' => ['id' => ['type' => 'integer', 'minimum' => 10]],
        ];
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, '{"f":null}', '{"f":{"id":5}}'),
            context: $key,
        );
    }

    /**
     * A property that is a `$ref` to a `type: array` component means the same as the array written inline.
     *
     * The property was TYPED through the alias (`array<Item>`), but its constraints were read from the
     * bare `$ref`, which carries none. Laravel and laravel-data then emitted `['sometimes']` with no
     * `array`/`list` rule: `{"f": "x"}` passed validation and hydration died on `array_map()` — a 500
     * after the validator said yes — while an object or a list of the wrong scalars was accepted outright.
     * Symfony, runtime and Yii3 read a class's constraints from its registered schema, where the same
     * bare `$ref` was scrubbed, so Symfony accepted the list of wrong scalars too.
     *
     * Held to the inline spelling in every mode, directly on the property and one container down.
     * `Items` is the component referenced; the provider may route it through further components.
     *
     * @param array<string, mixed> $aliasSchema the array the reference stands for, written inline
     * @param array<string, array<string, mixed>> $components
     * @param array<int, string> $invalidValues
     */
    #[DataProvider('arrayAliasProvider')]
    public function testAnArrayAliasValidatesLikeTheInlineArray(
        array $aliasSchema,
        array $components,
        string $validValue,
        array $invalidValues,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $item = [
            'type' => 'object',
            'required' => ['value'],
            'properties' => ['value' => ['type' => 'string', 'format' => 'email']],
        ];
        $containers = [
            'property' => [static fn(array $schema): array => $schema, '%s'],
            'list item' => [static fn(array $schema): array => ['type' => 'array', 'items' => $schema], '[%s]'],
            'map value' => [static fn(array $schema): array => ['type' => 'object', 'additionalProperties' => $schema], '{"k":%s}'],
        ];

        foreach ($containers as $container => [$wrap, $payload]) {
            $inline = self::probeSpec($wrap($aliasSchema));
            $inline['components']['schemas']['Item'] = $item;
            $aliased = self::probeSpec($wrap(['$ref' => '#/components/schemas/Items']));
            $aliased['components']['schemas'] += $components + ['Item' => $item];
            $validJson = '{"f":' . sprintf($payload, $validValue) . '}';

            foreach ($invalidValues as $index => $invalidValue) {
                $invalidJson = '{"f":' . sprintf($payload, $invalidValue) . '}';
                $key = 'array-alias-' . md5(json_encode([$aliasSchema, $container], JSON_THROW_ON_ERROR)) . '-' . $index;
                foreach (GenerationMode::cases() as $mode) {
                    $expected = $this->verdict($mode, $inline, $key . '-inline', $validJson, $invalidJson);
                    $this->assertSame(
                        expected: $expected,
                        actual: $this->verdict($mode, $aliased, $key . '-alias', $validJson, $invalidJson),
                        message: $mode->value . ' ' . $invalidJson,
                    );
                    // The equivalence alone would hold if both spellings accepted everything.
                    if ($container === 'property' && in_array($mode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)) {
                        $this->assertSame(['valid' => true, 'invalid' => false], $expected, $mode->value . ' ' . $invalidJson);
                    }
                }
            }
        }
    }

    /**
     * An array alias in the other places a reference can stand: a union branch, an `allOf` item, beside
     * a keyword of the property's own, and as the values of a map. Each was measured correct when 2.15.58
     * shipped; these pin it.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, array<string, mixed>> $components
     */
    #[DataProvider('arrayAliasPositionProvider')]
    public function testAnArrayAliasIsCheckedWhereverItIsReferenced(
        array $propertySchema,
        array $components,
        string $validJson,
        string $invalidJson,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $spec['components']['schemas'] += $components;
        $key = 'array-alias-position-' . md5(json_encode([$propertySchema, $components], JSON_THROW_ON_ERROR));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $validJson, $invalidJson),
            context: $key,
        );
    }

    /**
     * Bounds no value can meet are a refusal, not a crash. yiisoft throws "$min must be lower than $max."
     * while validating, so yii3 mode answered every payload with an exception until it left the pair to
     * the interpreter.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('crossedBoundsProvider')]
    public function testCrossedBoundsAreAViolationInYii3(array $propertySchema, string $json): void
    {
        $key = 'crossed-bounds-' . md5(json_encode($propertySchema, JSON_THROW_ON_ERROR));
        $fqcn = $this->generate(self::probeSpec($propertySchema), $this->namespaceFor(GenerationMode::Yii3, $key), 'yii3');
        $this->skipYii3WithoutIntl($fqcn, $json, $key);

        $container = new Yii3Container();
        $payload = json_decode($json, true);
        $this->assertIsArray($payload);

        $this->assertFalse($container->validate($container->hydrate($fqcn, $payload))->isValid());
    }

    /**
     * A list with no `items` below the first container holds anything a JSON array can. Runtime mode
     * refused all of it before 2.15.61: the declaration said `array<array>`, and a bare `array` item is
     * the map form, so `[[1]]` was "expects object, got array" while every other mode accepted it.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('itemlessNestedListProvider')]
    public function testAnItemlessNestedListAcceptsAnyJsonArray(
        array $propertySchema,
        string $validJson,
        string $invalidJson,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $key = 'itemless-list-' . md5(json_encode([$propertySchema, $validJson], JSON_THROW_ON_ERROR));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $validJson, $invalidJson),
            context: $key,
        );
    }

    /**
     * A component that only names another one — `X: {$ref: Y}`, or `allOf: [{$ref: Y}]` around a
     * non-object — is Y. Until 2.15.63 it became an empty class: a scalar or enum alias refused every
     * valid value in four modes while Symfony accepted anything, and an object alias validated nothing.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, array<string, mixed>> $components
     * @param array<string, array{expected: mixed, reason: string}> $diverges
     */
    #[DataProvider('pureAliasProvider')]
    public function testAComponentThatOnlyNamesAnotherIsThatSchema(
        array $propertySchema,
        array $components,
        string $validJson,
        string $invalidJson,
        array $diverges = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $spec['components']['schemas'] += $components;
        $key = 'pure-alias-' . md5(json_encode([$propertySchema, $components, $validJson], JSON_THROW_ON_ERROR));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $validJson, $invalidJson),
            diverges: $diverges,
            context: $key,
        );
    }

    /**
     * Shapes that crashed or refused a valid payload until 2.15.62: a `type` list in yii3 stopped the
     * generation, an optional `anyOf: [{$ref}, {type: null}]` refused its null, a nullable date or DTO
     * item was a TypeError in laravel's `fromValidated()`, and runtime refused null in a `{}` map.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, array<string, mixed>> $components
     * @param array<string, array{expected: mixed, reason: string}> $diverges
     */
    #[DataProvider('crashShapeProvider')]
    public function testShapesThatCrashedAreAnsweredInEveryMode(
        array $propertySchema,
        array $components,
        string $validJson,
        string $invalidJson,
        array $diverges = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $spec['components']['schemas'] += $components;
        // Optional, which is where the folded null branch was lost.
        $spec['components']['schemas']['Probe']['required'] = [];
        $key = 'crash-shape-' . md5(json_encode([$propertySchema, $components, $validJson], JSON_THROW_ON_ERROR));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $validJson, $invalidJson),
            diverges: $diverges,
            context: $key,
        );
    }

    /**
     * A null that the document allows below the first container: a list of lists of nullable strings,
     * and a map of nullable lists written inline. 2.15.59 typed the first `array<array<string>>`, and the
     * second never reached the list typing at all.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('nestedNullProvider')]
    public function testANestedNullIsAcceptedWhereTheDocumentAllowsIt(
        array $propertySchema,
        string $validJson,
        string $invalidJson,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $key = 'nested-null-' . md5(json_encode([$propertySchema, $validJson], JSON_THROW_ON_ERROR));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $validJson, $invalidJson),
            context: $key,
        );
    }

    /**
     * An array alias whose items lead back to it has no finite inline form. Generation has to stop at
     * the repeat limit instead of inlining it forever, and the levels it does inline are still checked.
     */
    public function testASelfReferentialArrayAliasGenerates(): void
    {
        $spec = self::probeSpec(['$ref' => '#/components/schemas/Nodes']);
        $spec['components']['schemas']['Nodes'] = [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => ['children' => ['$ref' => '#/components/schemas/Nodes']],
            ],
        ];

        foreach (GenerationMode::cases() as $mode) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $spec, 'self-alias', '{"f":[{"children":[]}]}', '{"f":"x"}'),
                message: $mode->value,
            );
        }
    }

    /**
     * A REQUIRED property that is nullable through a `$ref` — `oneOf: [$ref, {type: null}]`, the only way
     * a document can say "this nested object may be null".
     *
     * The keyword matrix cannot host it: its probes are scalars, and the nullability of a `$ref` is not
     * visible in the property's constraint map at all — there is no `type` there to carry a `null` member.
     * Reading it instead off `$property['nullable']` is wrong for the opposite reason: the walker sets that
     * flag for every OPTIONAL property, so it cannot be trusted unless the property is required.
     *
     * Which is exactly the case this pins, and it is not hypothetical: laravel-data mode needs the answer
     * for its property TYPE (`Child|null` versus `Child`, where a wrong answer is a TypeError on a payload
     * the schema allows), and the fix moved laravel mode's emitted rules too — `['present']` became
     * `['present', 'nullable']`.
     */
    public function testARequiredPropertyNullableThroughARefIsAcceptedAsNullInEveryMode(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['child'],
                        'properties' => [
                            'child' => [
                                'oneOf' => [
                                    ['$ref' => '#/components/schemas/Child'],
                                    ['type' => 'null'],
                                ],
                            ],
                        ],
                    ],
                    'Child' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'integer', 'minimum' => 5]],
                    ],
                ],
            ],
        ];

        // `null` is what the schema allows; an object missing the child's own required key is not.
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'nullable ref', '{"child":null}', '{"child":{}}'),
            context: 'required property nullable through a $ref',
        );
    }

    /**
     * A schema that refers to itself, enforced at EVERY depth in every mode.
     *
     * The other two get this for free: Symfony cascades through `#[Assert\Valid]` into each nested DTO's
     * own constraints, and the runtime validator walks the schema it holds in memory. Laravel mode has one
     * flat rule map and one emitted schema literal, and a recursive schema has no finite inline form — so
     * the walk used to stop at the first turn of the cycle. Measured then: a CHILD violating `minimum: 1`
     * was accepted while the identical violation at the root was reported, and `laravelNestedRules()`
     * emitted no `children.*.id` path to cover it either. Nothing reported it at all.
     *
     * Now the fold is emitted once and re-entered through a marker, so this walks as deep as the payload.
     */
    #[DataProvider('recursiveDepthProvider')]
    public function testARecursiveSchemaIsEnforcedAtEveryDepthInEveryMode(string $key, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => ['$ref' => '#/components/schemas/TreeNode']],
                    ],
                    'TreeNode' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer', 'minimum' => 1],
                            'label' => ['type' => 'string', 'not' => ['const' => 'forbidden']],
                            'parent' => ['$ref' => '#/components/schemas/TreeNode'],
                            'children' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/TreeNode'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $valid = '{"f":{"id":1,"label":"ok","children":[{"id":2}]}}';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'rec ' . $key, $valid, $invalidJson),
            context: 'recursive ' . $key,
        );
    }

    /**
     * A union branch `{type: object, allOf: [{$ref: Teal}]}` is typed as `Teal` — no class of its own is
     * written for it — yet runtime and Symfony read the `type: object` beside the reference as a sibling
     * that the branch's own class checks, and kept that sibling alone: any object matched the branch, and
     * the `oneOf` refused every valid value of its other branch as matching twice. A bare `$ref` (`pear`)
     * always kept the class check; a reference beside keys of its own (`fig`) is a class of its own.
     */
    public function testARefBranchBesideANonNarrowingSiblingIsStillThatClass(): void
    {
        $ref = ['$ref' => '#/components/schemas/Teal'];
        $stoat = ['type' => 'object', 'properties' => ['stoat' => ['type' => 'integer']]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Teal' => ['type' => 'object', 'properties' => ['marten' => ['type' => 'integer']], 'required' => ['marten']],
                'Probe' => ['type' => 'object', 'properties' => [
                    'kiwi' => ['oneOf' => [$stoat, ['type' => 'object', 'allOf' => [$ref]]]],
                    'pear' => ['oneOf' => [$stoat, $ref]],
                    'fig' => ['oneOf' => [
                        ['type' => 'object', 'properties' => ['stoat' => ['type' => 'integer']], 'required' => ['stoat']],
                        ['allOf' => [$ref, ['properties' => ['lynx' => ['type' => 'string']], 'required' => ['lynx']]]],
                    ]],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'ref branch beside a non-narrowing sibling',
                payloads: [
                    '{"kiwi":{"stoat":9}}' => true,
                    '{"kiwi":{"marten":1}}' => false,
                    '{"kiwi":{"marten":1,"stoat":9}}' => false,
                    '{"kiwi":{"stoat":"x"}}' => false,
                    '{"pear":{"stoat":9}}' => true,
                    '{"pear":{"marten":1,"stoat":9}}' => false,
                    '{"fig":{"stoat":9}}' => true,
                    '{"fig":{"marten":1,"lynx":"a"}}' => true,
                    '{"fig":{"marten":1,"lynx":"a","stoat":9}}' => false,
                    '{"fig":{"lynx":"a"}}' => false,
                ],
                // Symfony's serializer builds ONE member of the class union, and the validator judges
                // the object it was handed: a second match is not seen, and a payload only a later
                // member accepts depends on the serializer release (README.support-matrix.md).
                diverging: ['symfony' => [
                    '{"kiwi":{"marten":1}}' => null,
                    '{"kiwi":{"marten":1,"stoat":9}}' => null,
                    '{"pear":{"marten":1,"stoat":9}}' => null,
                    '{"fig":{"marten":1,"lynx":"a"}}' => null,
                    '{"fig":{"marten":1,"lynx":"a","stoat":9}}' => null,
                ]],
            ),
        );
    }

    /**
     * A `$ref` to a union COMPONENT (`Shape: {anyOf: [$ref Circle, $ref Square]}`) as one branch of a
     * wider union. Laravel and laravel-data spelled such a branch as nothing, so the whole union was
     * pruned and the rules said only `sometimes`: `{"newt": 5}` reached the constructor (a TypeError,
     * laravel) or was written back as `"5"` (laravel-data), and a value two `oneOf` members match
     * (`toad`, `pair`) went through. laravel-data also never built such a member — the array reached the
     * constructor, or `Shape::from()` was called on the interface — and beside a scalar a discriminated
     * morph base (`Pet|string`) died in laravel-data's own `DataMorphClassResolver` on the string.
     * The bare `$ref` (`fern`), a list of the same union (`list`), the union written inline (`inl`) and
     * the component beside null (`nul`) are the neighbours that already worked. `{"pair": {"radius":
     * "x"}}` is valid: Square has no required key and allows the extra one.
     */
    public function testARefToAUnionComponentAsOneBranchOfAWiderUnionIsChecked(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $integerField = static fn(string $name, bool $required): array => [
            'type' => 'object',
            'properties' => [$name => ['type' => 'integer']],
        ] + ($required ? ['required' => [$name]] : []);
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => $integerField('radius', false),
                'Square' => $integerField('side', false),
                'Shape' => ['anyOf' => [$ref('Circle'), $ref('Square')]],
                'Disc' => $integerField('radius', true),
                'Tile' => $integerField('side', true),
                'Form' => ['oneOf' => [$ref('Disc'), $ref('Tile')]],
                'Cat' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'lives' => ['type' => 'integer']], 'required' => ['kind']],
                'Dog' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'string']], 'required' => ['kind']],
                'Pet' => [
                    'oneOf' => [$ref('Cat'), $ref('Dog')],
                    'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog'],
                    ],
                ],
                'Hue' => ['type' => 'string', 'enum' => ['red', 'teal']],
                'Probe' => ['type' => 'object', 'properties' => [
                    'newt' => ['oneOf' => [$ref('Shape'), ['type' => 'string']]],
                    'moth' => ['anyOf' => [$ref('Shape'), ['type' => 'string']]],
                    'toad' => ['oneOf' => [$ref('Form'), ['type' => 'integer']]],
                    'pair' => ['oneOf' => [$ref('Shape'), $ref('Disc')]],
                    'pet' => ['oneOf' => [$ref('Pet'), ['type' => 'string']]],
                    'tint' => ['oneOf' => [$ref('Pet'), $ref('Hue')]],
                    'fern' => $ref('Shape'),
                    'list' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Shape'), ['type' => 'string']]]],
                    'inl' => ['oneOf' => [['anyOf' => [$ref('Circle'), $ref('Square')]], ['type' => 'string']]],
                    'nul' => ['oneOf' => [$ref('Shape'), ['type' => 'null']]],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'ref to a union component as a union branch',
                payloads: [
                    '{"newt":{"radius":1}}' => true,
                    '{"newt":{"side":2}}' => true,
                    '{"newt":"x"}' => true,
                    '{"newt":5}' => false,
                    '{"newt":{"radius":"x","side":"y"}}' => false,
                    '{"moth":{"radius":1}}' => true,
                    '{"moth":"x"}' => true,
                    '{"moth":5}' => false,
                    '{"toad":{"radius":1}}' => true,
                    '{"toad":3}' => true,
                    '{"toad":{"radius":1,"side":2}}' => false,
                    '{"toad":{}}' => false,
                    '{"toad":{"radius":"x"}}' => false,
                    '{"pair":{"side":2}}' => true,
                    '{"pair":{"radius":"x"}}' => true,
                    '{"pair":{"radius":1}}' => false,
                    '{"pair":5}' => false,
                    '{"pair":{"radius":"x","side":"y"}}' => false,
                    '{"pet":"s"}' => true,
                    '{"pet":{"kind":"cat","lives":9}}' => true,
                    '{"pet":{"kind":"dog","bark":"w"}}' => true,
                    '{"pet":5}' => false,
                    '{"pet":{"kind":"cat","lives":"x"}}' => false,
                    '{"pet":{"kind":"dog","bark":5}}' => false,
                    '{"pet":{"kind":"zzz"}}' => false,
                    '{"tint":"red"}' => true,
                    '{"tint":{"kind":"cat","lives":9}}' => true,
                    '{"tint":"x"}' => false,
                    '{"tint":{"kind":"zzz"}}' => false,
                    '{"fern":{"radius":1}}' => true,
                    '{"fern":5}' => false,
                    '{"list":[{"radius":1},"s"]}' => true,
                    '{"list":[5]}' => false,
                    '{"list":[{"radius":"x","side":"y"}]}' => false,
                    '{"inl":{"side":2}}' => true,
                    '{"inl":"s"}' => true,
                    '{"inl":5}' => false,
                    '{"nul":null}' => true,
                    '{"nul":{"radius":1}}' => true,
                    '{"nul":5}' => false,
                ],
                diverging: [
                    // Outside the Laravel modes this test is about, and unasserted here: Symfony's
                    // serializer builds ONE member of the class union, which depends on the serializer
                    // release (README.support-matrix.md).
                    'symfony' => [
                        '{"pair":{"side":2}}' => null,
                        '{"pair":{"radius":"x"}}' => null,
                    ],
                ],
            ),
        );
    }

    /**
     * A discriminated `oneOf` nested as one member of a wider union beside a scalar, reached through
     * `allOf` with one `$ref`, whose member requires nothing and declares the discriminator as an EMPTY
     * schema (`kind: {}`). An object without `kind` matches that member alone, and the emitted
     * interpreter then looked for the tag: `property_exists()` answered for the member's PRIVATE
     * `$kind`, and Symfony died reading it ("Cannot access private property"). The tag is looked up
     * among the properties the interpreter may read now. Whether an object the untyped member accepts
     * but its tag does not route there is valid differs by reading (JSON Schema `oneOf` or the OpenAPI
     * discriminator), so those payloads are unasserted — but none may crash. The same union by a bare
     * `$ref` (`bare`) is the neighbour.
     */
    public function testANestedDiscriminatedUnionWithAnUntypedTagIsCheckedInEveryMode(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Hexa' => ['type' => 'object', 'properties' => [
                    'kind' => [],
                    'size' => ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true],
                    'solid' => ['type' => 'boolean'],
                ]],
                'Disc' => ['type' => 'object', 'required' => ['kind', 'radius', 'depth']],
                'Figure' => ['oneOf' => [
                    ['type' => 'string', 'maxLength' => 0],
                    [
                        'oneOf' => [$ref('Hexa'), $ref('Disc')],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['hexagon' => '#/components/schemas/Hexa', 'circle' => '#/components/schemas/Disc'],
                        ],
                    ],
                ]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'plover' => ['allOf' => [$ref('Figure')]],
                    'bare' => $ref('Figure'),
                ]],
            ]],
        ];

        $payloads = [];
        $unasserted = [];
        foreach (['plover', 'bare'] as $property) {
            $payloads += [
                sprintf('{"%s":{"kind":"hexagon","size":6,"solid":true}}', $property) => true,
                sprintf('{"%s":{"kind":"hexagon","size":5}}', $property) => false,
                sprintf('{"%s":""}', $property) => true,
                sprintf('{"%s":"x"}', $property) => false,
                sprintf('{"%s":5}', $property) => false,
            ];
            foreach (['{"solid":true}', '{"size":7,"solid":true}', '{"kind":"circle","radius":1}', '{"kind":"zzz"}'] as $object) {
                $json = sprintf('{"%s":%s}', $property, $object);
                $payloads[$json] = false;
                $unasserted[$json] = null;
            }
        }
        $diverging = [];
        foreach (GenerationMode::cases() as $mode) {
            $diverging[$mode->value] = $unasserted;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'nested discriminated union untyped tag', payloads: $payloads, diverging: $diverging),
        );
    }

    /**
     * A union COMPONENT whose first member is itself a `oneOf` of scalars — one of them a 3.1 `$ref`
     * with an `enum` and a bound beside it — and whose other members are classes. The `$ref` with
     * siblings was not read as a scalar, so the component became a union interface of its classes
     * alone: runtime tried to build every class from `-3.5`, yii3 refused it as "must be an object",
     * the Laravel modes as "must be an array". Its scalar members make it a value union now, inlined
     * where it is used. The annotated `$ref` (`kiwi`), the bare one (`bare`) and the same union written
     * flat on the property (`flat`) answer alike.
     */
    public function testScalarMembersOfANestedOneOfBesideClassesAreAccepted(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Amount' => ['type' => 'number'],
                'Flag' => ['type' => 'boolean'],
                'Badge' => [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string', 'maxLength' => 4],
                        'shiny' => ['type' => 'boolean'],
                        'weight' => ['type' => 'number', 'maximum' => 5.5],
                    ],
                    'required' => ['label', 'shiny', 'weight'],
                ],
                'Token' => ['oneOf' => [
                    ['oneOf' => [
                        $ref('Amount') + ['enum' => [-5, -3.5], 'exclusiveMinimum' => -5.5],
                        ['type' => 'boolean'],
                        ['type' => 'string', 'format' => 'uuid'],
                    ]],
                    [
                        'type' => 'object',
                        'properties' => [
                            'stamp' => ['type' => 'string', 'format' => 'date-time'],
                            'flag' => ['allOf' => [$ref('Flag')]],
                        ],
                        'required' => ['stamp', 'flag'],
                        'additionalProperties' => false,
                    ],
                    $ref('Badge'),
                ]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'kiwi' => $ref('Token') + ['title' => 'Union', 'deprecated' => false],
                    'bare' => $ref('Token'),
                    'flat' => ['oneOf' => [
                        $ref('Amount') + ['enum' => [-5, -3.5], 'exclusiveMinimum' => -5.5],
                        ['type' => 'boolean'],
                        ['type' => 'string', 'format' => 'uuid'],
                        $ref('Badge'),
                    ]],
                ]],
            ]],
        ];

        $payloads = [];
        foreach (['kiwi', 'bare'] as $property) {
            $payloads += [
                sprintf('{"%s":-3.5}', $property) => true,
                sprintf('{"%s":-5}', $property) => true,
                sprintf('{"%s":true}', $property) => true,
                sprintf('{"%s":"6f1c1b3e-6a7e-4b8e-9c3e-2f4f5a6b7c8d"}', $property) => true,
                sprintf('{"%s":{"stamp":"2024-01-02T03:04:05Z","flag":true}}', $property) => true,
                sprintf('{"%s":{"label":"ab","shiny":true,"weight":1}}', $property) => true,
                sprintf('{"%s":-4}', $property) => false,
                sprintf('{"%s":"x"}', $property) => false,
                sprintf('{"%s":{"label":"abcdef","shiny":true,"weight":1}}', $property) => false,
                sprintf('{"%s":{"stamp":"2024-01-02T03:04:05Z"}}', $property) => false,
            ];
        }
        $payloads += [
            '{"flat":-3.5}' => true,
            '{"flat":true}' => true,
            '{"flat":{"label":"ab","shiny":true,"weight":1}}' => true,
            '{"flat":-4}' => false,
            '{"flat":"x"}' => false,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'scalar members of a nested oneOf beside classes',
                payloads: $payloads,
                diverging: [
                    // Inlined where it is used, the union is a union of classes written on the property:
                    // Symfony's serializer builds the member whose class name sorts first
                    // (README.support-matrix.md), and that is `Badge`, not the inline object.
                    'symfony' => [
                        '{"kiwi":{"stamp":"2024-01-02T03:04:05Z","flag":true}}' => null,
                        '{"bare":{"stamp":"2024-01-02T03:04:05Z","flag":true}}' => null,
                    ],
                ],
            ),
        );
    }

    /**
     * A `$ref` to a union COMPONENT beside a scalar, inside `items` or `additionalProperties`. Symfony
     * spelled that branch as "is a Shape", but the container stays an untyped `array`: the serializer
     * never builds the item, so every object item was refused under `oneOf` and waved through under
     * `anyOf`, a wrong member body of a discriminated union (`tagged`) included. The neighbours are
     * pinned by `testUnionComponentNeighboursInsideAContainerAreChecked()`.
     */
    public function testAUnionComponentBesideAScalarInsideAContainerIsChecked(): void
    {
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: self::containedUnionComponentSpec(),
                key: 'union component beside a scalar in a container',
                payloads: [
                    '{"list":[{"radius":1},"s"]}' => true,
                    '{"list":[{"radius":1}]}' => true,
                    '{"list":[{"side":2}]}' => true,
                    '{"list":[5]}' => false,
                    '{"list":[{"radius":"x"}]}' => false,
                    '{"list":[{}]}' => false,
                    '{"tagged":[{"kind":"c","radius":1},"s"]}' => true,
                    '{"tagged":[{"kind":"s","side":2}]}' => true,
                    '{"tagged":[{"kind":"c","radius":"a"}]}' => false,
                    '{"tagged":[{"kind":"zzz"}]}' => false,
                    '{"tagged":[5]}' => false,
                    '{"bag":{"a":{"radius":1},"b":3}}' => true,
                    '{"bag":{"a":{"kind":"x"}}}' => false,
                    '{"bag":{"a":"s"}}' => false,
                    '{"mix":[{"kind":"s","side":2}]}' => true,
                    '{"mix":[{"kind":"s","side":"x"}]}' => false,
                    '{"mix":["s"]}' => false,
                    '{"deep":[[{"kind":"c","radius":1},"s"]]}' => true,
                    '{"deep":[[{"kind":"c","radius":"a"}]]}' => false,
                    '{"either":[{"kind":"s","side":2},"s"]}' => true,
                    '{"either":7}' => true,
                    '{"either":[{"kind":"s","side":"x"}]}' => false,
                ],
            ),
        );
    }

    /**
     * The neighbours of `testAUnionComponentBesideAScalarInsideAContainerIsChecked()` that already
     * worked: the union component beside only null in `items`, a plain class beside a string in `items`,
     * and a typed list of the union.
     */
    public function testUnionComponentNeighboursInsideAContainerAreChecked(): void
    {
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: self::containedUnionComponentSpec(),
                key: 'union component neighbours in a container',
                payloads: [
                    '{"plain":[{"radius":1},null]}' => true,
                    '{"plain":[{"radius":"x"}]}' => false,
                    '{"plain":["s"]}' => false,
                    '{"roster":[{"radius":1},"s"]}' => true,
                    '{"roster":[{"radius":"x"}]}' => false,
                    '{"roster":[5]}' => false,
                    '{"shapes":[{"side":2}]}' => true,
                    '{"shapes":[{"side":"x"}]}' => false,
                    '{"shapes":["s"]}' => false,
                ],
            ),
        );
    }

    /**
     * A tuple whose `items` is a `$ref` to a union COMPONENT, under `anyOf` beside null. Symfony typed
     * the property `?array<Coral>` off `items` alone, so the serializer built the tuple's leading
     * integer as a Coral too and refused `[5]` as "Type property kind not found". The neighbours (the
     * same tuple as a plain `type: array` or `type: [array, null]`, and items of a union without a
     * discriminator) are pinned in the same table.
     */
    public function testATupleOfAUnionComponentBesideNullKeepsItsLeadingPositions(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $tuple = static fn(string $item): array => [
            'type' => 'array',
            'prefixItems' => [['type' => 'integer']],
            'items' => $ref($item),
        ];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'tuple of a union', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'lemur' => ['anyOf' => [$tuple('Coral'), ['type' => 'null']]],
                        'otter' => ['type' => ['array', 'null']] + $tuple('Coral'),
                        'heron' => $tuple('Coral'),
                        'swan' => ['anyOf' => [$tuple('Mauve'), ['type' => 'null']]],
                    ],
                ],
                'Ochre' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
                'Teal' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'gecko' => ['type' => 'string']]],
                'Coral' => ['anyOf' => [$ref('Ochre'), $ref('Teal')], 'discriminator' => ['propertyName' => 'kind']],
                'Mauve' => ['anyOf' => [$ref('Ochre'), $ref('Teal')]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'tuple of a union component beside null',
                payloads: [
                    '{"lemur":[5]}' => true,
                    '{"lemur":[-28]}' => true,
                    '{"lemur":[1,{"kind":"Teal"}]}' => true,
                    '{"lemur":null}' => true,
                    '{"lemur":["x"]}' => false,
                    '{"otter":[5]}' => true,
                    '{"otter":[1,{"kind":"Teal"}]}' => true,
                    '{"otter":["x"]}' => false,
                    '{"heron":[5]}' => true,
                    '{"heron":[1,{"kind":"Teal"}]}' => true,
                    '{"heron":["x"]}' => false,
                    '{"swan":[5]}' => true,
                    '{"swan":null}' => true,
                    '{"swan":["x"]}' => false,
                ],
            ),
        );
    }

    /**
     * `format: date` on a property, a list item, a map value, a nested object, a nullable property and
     * a union member. Symfony typed it `DateTimeImmutable` and let the serializer parse it with
     * `new DateTimeImmutable($data)`, which takes any phrase PHP understands: `"x"` became today,
     * `"tomorrow"` and a full date-time passed. The neighbours (a valid date written back unchanged,
     * `format: time`) are pinned beside them.
     */
    public function testAFormatDateIsParsedStrictly(): void
    {
        $date = ['type' => 'string', 'format' => 'date'];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'strict date', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'day' => $date,
                        'maybe' => ['type' => ['string', 'null'], 'format' => 'date'],
                        'days' => ['type' => 'array', 'items' => $date],
                        'dayMap' => ['type' => 'object', 'additionalProperties' => $date],
                        'nested' => ['type' => 'object', 'properties' => ['day' => $date]],
                        'either' => ['oneOf' => [$date, ['type' => 'integer']]],
                        'hour' => ['type' => 'string', 'format' => 'time'],
                    ],
                ],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'strict format date',
                payloads: [
                    '{"day":"2020-01-02"}' => true,
                    '{"day":"x"}' => false,
                    '{"day":"tomorrow"}' => false,
                    '{"day":"2020-01-02T10:00:00Z"}' => false,
                    '{"maybe":"2020-01-02"}' => true,
                    '{"maybe":null}' => true,
                    '{"maybe":"x"}' => false,
                    '{"days":["2020-01-02"]}' => true,
                    '{"days":["x"]}' => false,
                    '{"dayMap":{"a":"2020-01-02"}}' => true,
                    '{"dayMap":{"a":"x"}}' => false,
                    '{"nested":{"day":"2020-01-02"}}' => true,
                    '{"nested":{"day":"x"}}' => false,
                    '{"either":"2020-01-02"}' => true,
                    '{"either":5}' => true,
                    '{"either":"x"}' => false,
                    '{"hour":"10:00:00Z"}' => true,
                    '{"hour":"x"}' => false,
                ],
            ),
        );
    }

    /**
     * Shapes the Symfony and yii3 renderers each got wrong in one spelling while the plain one worked: a
     * date a lenient reader took, a union member the strict date reading or a list never reached, a
     * number list refusing an integer, an email checked more loosely in a union branch, a class the PHP
     * type folded into `array`, a discriminated union nested in a union, and a `$ref` with a sibling
     * keyword dropping its member's `allOf`.
     *
     * @param array<string, mixed> $properties the Probe component's properties
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('rendererSpellingProvider')]
    public function testEachSpellingOfAShapeIsJudgedAsThePlainOne(
        array $properties,
        array $components,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => $properties]] + $components],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'renderer spelling ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A property, or a map value, typed with a union INTERFACE whose "is that class" branches the
     * generator writes one level down: under `allOf`, or as the inner `anyOf` of a `oneOf`/`anyOf`
     * branch beside null. Runtime read the members only off the direct branches of a top-level union,
     * found none, and refused every object as "Unsupported type" (a map value as "unknown type"). The
     * neighbours that already worked are pinned by `testUnionInterfaceNeighboursOfANestedSpellingAreBuilt()`.
     */
    public function testAUnionInterfaceSpelledOneLevelDownIsBuilt(): void
    {
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: self::nestedUnionInterfaceSpec(),
                key: 'union interface spelled one level down',
                payloads: [
                    '{"nul":{"radius":1}}' => true,
                    '{"nul":{"side":2}}' => true,
                    '{"nul":{"radius":"x","side":"y"}}' => false,
                    '{"any":{"side":2}}' => true,
                    '{"any":{"radius":"x","side":"y"}}' => false,
                    '{"dove":{"radius":1}}' => true,
                    '{"dove":{"side":2}}' => true,
                    '{"dove":{"radius":"x","side":"y"}}' => false,
                    '{"wrap":{"radius":1}}' => true,
                    '{"wrap":{"radius":"x","side":"y"}}' => false,
                    '{"herd":{"a":{"side":1}}}' => true,
                    '{"herd":{"a":{"side":1},"b":{"radius":2}}}' => true,
                    '{"herd":{"a":{"radius":"x","side":"y"}}}' => false,
                    '{"herd":{"a":5}}' => false,
                ],
            ),
        );
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: self::nestedUnionInterfaceSpec(required: true),
                key: 'required union interface beside null',
                payloads: [
                    '{"req":{"radius":1}}' => true,
                    '{"req":null}' => true,
                    '{"req":{"radius":"x","side":"y"}}' => false,
                    '{"req":5}' => false,
                    '{}' => false,
                ],
            ),
        );
    }

    /**
     * OpenAPI 3.0: `{oneOf: [$ref Shape], nullable: true}` and `{allOf: [$ref Shape], nullable: true}`
     * are typed `?Shape`. Runtime could build neither from an object (the members sit one level down),
     * and it refused null for the `allOf` spelling: the `nullable` beside it short-circuited only the
     * checks of its own level, and the `allOf` branch, handed the null, said "must be Circle".
     */
    public function testANullableUnionInterfaceOfOpenApi30IsBuiltAndAcceptsNull(): void
    {
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: self::nestedUnionInterfaceSpec30(),
                key: 'nullable union interface of 3.0',
                payloads: [
                    '{"wren":{"radius":1}}' => true,
                    '{"wren":{"side":2}}' => true,
                    '{"wren":{"radius":"x","side":"y"}}' => false,
                    '{"lark":{"radius":1}}' => true,
                    '{"lark":{"side":2}}' => true,
                    '{"lark":null}' => true,
                    '{"lark":{"radius":"x","side":"y"}}' => false,
                    '{"lark":5}' => false,
                    '{"dove":{"radius":1}}' => true,
                    '{"dove":5}' => false,
                ],
            ),
        );
    }

    /**
     * The neighbours of the nested spellings, which already worked: a bare `$ref` to the union, one with
     * a `description` beside it, a list of `allOf: [$ref Shape]` items, a list and a map of `oneOf:
     * [Shape, null]`, a union of the component with a string and null, and the 3.0 nullable spellings
     * that accepted null.
     */
    public function testUnionInterfaceNeighboursOfANestedSpellingAreBuilt(): void
    {
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: self::nestedUnionInterfaceSpec(),
                key: 'neighbours of a nested union interface',
                payloads: [
                    '{"nul":null}' => true,
                    '{"any":null}' => true,
                    '{"wrap":null}' => true,
                    '{"plain":{"radius":1}}' => true,
                    '{"plain":5}' => false,
                    '{"owl":{"side":2}}' => true,
                    '{"owl":5}' => false,
                    '{"flock":[{"radius":1}]}' => true,
                    '{"flock":[5]}' => false,
                    '{"arr":[{"radius":1},null]}' => true,
                    '{"arr":[5]}' => false,
                    '{"tri":{"radius":1}}' => true,
                    '{"tri":"s"}' => true,
                    '{"tri":null}' => true,
                    '{"tri":5}' => false,
                    '{"map":{"a":{"side":1},"b":null}}' => true,
                    '{"map":{"a":5}}' => false,
                ],
                diverging: [
                    // Outside the runtime mode this test is about, and unasserted here: Symfony leaves the
                    // items of the untyped `flock` list unchecked.
                    'symfony' => ['{"flock":[5]}' => null],
                ],
            ),
        );
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: self::nestedUnionInterfaceSpec30(),
                key: 'neighbours of a nullable union interface of 3.0',
                payloads: [
                    '{"wren":null}' => true,
                    '{"kite":null}' => true,
                    '{"kite":{"side":1}}' => true,
                    '{"kite":5}' => false,
                    '{"hawk":null}' => true,
                    '{"hawk":{"radius":1}}' => true,
                    '{"hawk":{"radius":"x"}}' => false,
                ],
            ),
        );
    }

    /**
     * Runtime refuses a value no member accepts as a member mismatch, not as a type it cannot build.
     */
    public function testRuntimeRefusesAScalarForANestedUnionInterfaceAsAMemberMismatch(): void
    {
        $fqcn = $this->generate(
            spec: self::nestedUnionInterfaceSpec(),
            namespace: $this->namespaceFor(GenerationMode::Runtime, 'nested union interface message'),
            mode: GenerationMode::Runtime->value,
        );
        foreach (['{"nul":5}', '{"dove":5}', '{"any":5}', '{"wrap":5}'] as $json) {
            $outcome = $this->payloadOutcome(GenerationMode::Runtime, $fqcn, $json);
            $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $json . ': ' . $outcome->detail);
            $this->assertStringNotContainsString('Unsupported type', $outcome->detail, $json);
            $this->assertStringContainsString('Circle', $outcome->detail, $json);
        }
    }

    /**
     * A union branch `{allOf: [{$ref: Teal}]}` is Teal wrapped: typed `Teal` and checked as "is a Teal",
     * as a bare `$ref` is. Runtime read the wrapper as a branch of no class, so the inline object beside
     * it was never marked as its own class either, and its open spelling matched the built Teal: a
     * payload only Teal accepts (`stoat` is no integer) was refused as matching two `oneOf` branches.
     * The payloads both branches accept stay refused, and `anyOf` (`elk`) always agreed.
     */
    public function testAnAllOfWrappedRefBranchLetsTheInlineObjectBesideItBeItsOwnClass(): void
    {
        $wrapped = ['allOf' => [['$ref' => '#/components/schemas/Teal']]];
        $stoat = ['type' => 'object', 'properties' => ['stoat' => ['type' => 'integer']]];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Teal' => ['type' => 'object', 'properties' => ['marten' => ['type' => 'integer']], 'required' => ['marten']],
                'Probe' => ['type' => 'object', 'properties' => [
                    'fox' => ['oneOf' => [$stoat, $wrapped]],
                    'owl' => ['oneOf' => [$stoat + ['required' => ['stoat']], $wrapped]],
                    'elk' => ['anyOf' => [$stoat, $wrapped]],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'allOf-wrapped ref branch beside an inline object',
                payloads: [
                    '{"fox":{"marten":1,"stoat":"x"}}' => true,
                    '{"fox":{"stoat":1}}' => true,
                    '{"fox":{"marten":1}}' => false,
                    '{"fox":{"stoat":"x"}}' => false,
                    '{"owl":{"marten":1,"stoat":"x"}}' => true,
                    '{"owl":{"marten":1}}' => true,
                    '{"owl":{"marten":1,"stoat":1}}' => false,
                    '{"owl":{"stoat":"x"}}' => false,
                    '{"elk":{"marten":1,"stoat":"x"}}' => true,
                    '{"elk":{"marten":1}}' => true,
                    '{"elk":{"stoat":"x"}}' => false,
                ],
                // Symfony's serializer builds ONE member of the class union, and the validator judges
                // the object it was handed: a second match is not seen, and a payload only a later
                // member accepts depends on the serializer release (README.support-matrix.md).
                diverging: ['symfony' => [
                    '{"fox":{"marten":1,"stoat":"x"}}' => null,
                    '{"fox":{"marten":1}}' => null,
                    '{"owl":{"marten":1,"stoat":"x"}}' => null,
                    '{"owl":{"marten":1}}' => null,
                    '{"owl":{"marten":1,"stoat":1}}' => null,
                    '{"elk":{"marten":1,"stoat":"x"}}' => null,
                ]],
            ),
        );
    }

    /**
     * A list item or map value that names a NULLABLE array component of dates or enums (`items: {$ref:
     * Days}` over `Days: {type: array, nullable: true, items: {format: date}}`) admits null like the
     * component does. Symfony typed it as the component's own list, `array<?array<DateTimeImmutable>>`,
     * and its `ArrayDenormalizer` handed the null item to the inner date denormalization, which refused
     * it. The same list written inline (`figs`, `tints`, `dateMap`) is held as strings the callback
     * checks, and always accepted the null; a non-nullable component (`chives`) keeps its dates.
     */
    public function testANullableListComponentOfDatesOrEnumsOneContainerDeepAdmitsNull(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $dates = ['type' => 'array', 'nullable' => true, 'items' => ['type' => 'string', 'format' => 'date']];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Days' => $dates,
                'Stamps' => ['type' => 'array', 'nullable' => true, 'items' => ['type' => 'string', 'format' => 'date-time']],
                'Hue' => ['type' => 'string', 'enum' => ['red', 'teal']],
                'Hues' => ['type' => 'array', 'nullable' => true, 'items' => $ref('Hue')],
                'Sprouts' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
                'Probe' => ['type' => 'object', 'properties' => [
                    'plums' => ['type' => 'array', 'items' => $ref('Days')],
                    'stamps' => ['type' => 'array', 'items' => $ref('Stamps')],
                    'hues' => ['type' => 'array', 'items' => $ref('Hues')],
                    'dayMap' => ['type' => 'object', 'additionalProperties' => $ref('Days')],
                    'chives' => ['type' => 'array', 'items' => $ref('Sprouts')],
                    'figs' => ['type' => 'array', 'items' => $dates],
                    'tints' => ['type' => 'array', 'items' => ['type' => 'array', 'nullable' => true, 'items' => $ref('Hue')]],
                    'dateMap' => ['type' => 'object', 'additionalProperties' => $dates],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'nullable list component of dates or enums in a container',
                payloads: [
                    '{"plums":[null]}' => true,
                    '{"plums":[["2020-01-02"],null]}' => true,
                    '{"plums":[["x"]]}' => false,
                    '{"stamps":[null]}' => true,
                    '{"stamps":[["2020-01-02T10:00:00Z"]]}' => true,
                    '{"stamps":[["x"]]}' => false,
                    '{"hues":[null]}' => true,
                    '{"hues":[["red"],null]}' => true,
                    '{"hues":[["blue"]]}' => false,
                    '{"dayMap":{"a":null}}' => true,
                    '{"dayMap":{"a":["2020-01-02"],"b":null}}' => true,
                    '{"dayMap":{"a":["x"]}}' => false,
                    '{"chives":[["2020-01-02"]]}' => true,
                    '{"chives":[null]}' => false,
                    '{"chives":[["x"]]}' => false,
                    '{"figs":[null]}' => true,
                    '{"figs":[["x"]]}' => false,
                    '{"tints":[null]}' => true,
                    '{"tints":[["blue"]]}' => false,
                    '{"dateMap":{"a":null}}' => true,
                    '{"dateMap":{"a":["x"]}}' => false,
                ],
            ),
        );
    }

    /**
     * Symfony holds a property `$ref` to a union component with a list member as the decoded `array`, so
     * no class is built for the items. An item written `{$ref: Indigo, properties: {ferret: …}}` kept the
     * keys beside the reference and lost Indigo's own: a `kiwi` off its `multipleOf` passed. The same
     * union written inline on the property (`heron`), and the same list on a plain property (`otter`),
     * always checked both.
     */
    public function testAListMemberOfAUnionComponentChecksItsItemReferenceAndTheKeysBesideIt(): void
    {
        $items = ['$ref' => '#/components/schemas/Indigo', 'properties' => ['ferret' => ['type' => 'string']]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Indigo' => ['type' => 'object', 'properties' => ['kiwi' => ['type' => 'number', 'multipleOf' => 0.5]]],
                'Teal' => ['anyOf' => [['type' => 'array', 'items' => $items]]],
                'Mauve' => ['anyOf' => [['type' => 'array', 'items' => $items], ['type' => 'string']]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'walrus' => ['$ref' => '#/components/schemas/Teal'],
                    'puffin' => ['$ref' => '#/components/schemas/Mauve'],
                    'heron' => ['anyOf' => [['type' => 'array', 'items' => $items]]],
                    'otter' => ['type' => 'array', 'items' => $items],
                ]],
            ]],
        ];

        $payloads = [];
        foreach (['walrus', 'puffin', 'heron', 'otter'] as $name) {
            $payloads[sprintf('{"%s":[{"kiwi":-30.875}]}', $name)] = false;
            $payloads[sprintf('{"%s":[{"ferret":5}]}', $name)] = false;
            $payloads[sprintf('{"%s":[{"kiwi":1.5,"ferret":"a"}]}', $name)] = true;
        }
        $payloads['{"puffin":"a"}'] = true;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'union component list item ref siblings', payloads: $payloads),
        );
    }

    /**
     * `oneOf: [{$ref: Teal}, {type: object, additionalProperties: false}]`: Symfony holds the property as
     * the decoded `array` (the closed member has no class), yet the `$ref` branch stayed "is a Teal",
     * which an array never is. `{"panda": -12}` matched no branch and was refused; `{}` matched only the
     * closed member and passed, though Teal admits it too. The `anyOf` spelling (`koala`) always agreed.
     */
    public function testARefBranchOfAUnionHeldAsAnArrayIsSpelledOut(): void
    {
        $branches = [['$ref' => '#/components/schemas/Teal'], ['type' => 'object', 'additionalProperties' => false]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Teal' => ['type' => 'object', 'properties' => ['panda' => ['type' => 'integer']]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'wombat' => ['oneOf' => $branches],
                    'koala' => ['anyOf' => $branches],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'ref branch of a union held as array',
                payloads: [
                    '{"wombat":{"panda":-12}}' => true,
                    '{"wombat":{}}' => false,
                    '{"wombat":{"panda":"x"}}' => false,
                    '{"koala":{"panda":-12}}' => true,
                    '{"koala":{}}' => true,
                    '{"koala":{"panda":"x"}}' => false,
                ],
            ),
        );
    }

    /**
     * A `$ref` chain under a UNION BRANCH below a container, enforced at every hop in every mode.
     *
     * The recursive case above is the other shape: there the chain repeats, a class materializes at the
     * first hop, and each mode's own cascade carries the rest. Here nothing materializes anywhere —
     * under a container the branch type collapses to `array` — so every level of the chain reaches the
     * consumer ONLY through the constraints the generator inlines, and each mode then has to read those
     * constraints with a different machine: Symfony builds `Assert` specs from them, Laravel a flat rule
     * map, laravel-data its own, runtime walks the schema it holds.
     *
     * 2.15.8 and 2.15.9 were measured on runtime alone, which is exactly the gap that let a recursive
     * schema go unchecked in Laravel mode once before. This is the same question asked of all five.
     *
     * Both branch keywords, because they were broken and fixed a release apart: `oneOf` in 2.15.6-9,
     * `allOf` only in 2.15.11, where it had been skipped on the rule that its `$ref` gets a class —
     * true on a property, false under a container.
     *
     * @param string $invalidJson a payload violating the chain at ONE level
     * @param string $branchKeyword `oneOf` or `allOf`, the two spellings of the same chain
     */
    #[DataProvider('unionChainDepthProvider')]
    public function testARefChainUnderAUnionBranchIsEnforcedAtEveryHopInEveryMode(
        string $key,
        string $invalidJson,
        string $branchKeyword,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'ChainTag' => [
                        'type' => 'object',
                        'required' => ['label'],
                        'properties' => ['label' => ['type' => 'string', 'minLength' => 2]],
                    ],
                    'ChainLink' => [
                        'type' => 'object',
                        'required' => ['code'],
                        'properties' => [
                            'code' => ['type' => 'string', 'minLength' => 3],
                            'tags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ChainTag']],
                        ],
                    ],
                    'ChainMiddle' => [
                        'type' => 'object',
                        'required' => ['links'],
                        'properties' => [
                            'links' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ChainLink']],
                        ],
                    ],
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => [
                            'f' => ['type' => 'array', 'items' => [$branchKeyword => [
                                ['$ref' => '#/components/schemas/ChainMiddle'],
                            ]]],
                        ],
                    ],
                ],
            ],
        ];

        $valid = '{"f":[{"links":[{"code":"abc","tags":[{"label":"ok"}]}]}]}';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            // The branch keyword belongs in the namespace key: without it both spellings generate into
            // one namespace, PHP keeps the classes it loaded first, and the second spelling silently
            // re-tests the first one's classes — green and proving nothing.
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: 'chain ' . $branchKeyword . ' ' . $key,
                validJson: $valid,
                invalidJson: $invalidJson,
            ),
            diverges: self::declaredUnionChainDivergences()[$key] ?? [],
            context: $branchKeyword . ' chain ' . $key,
        );
    }

    /**
     * An `allOf` under a keyword that materializes nothing is enforced in every mode.
     *
     * Symfony, Laravel, laravel-data and yii3 share one constraint filter, and the flag that says
     * "nothing materializes here, keep the composition" was set for the container keys and lost at the
     * first hop into `contentSchema`, `not`, `if`/`then` and `contains`. Those four modes emitted `{}`
     * for a branch carrying `required` and a bound while runtime kept it — measured per key before the
     * flag was threaded through.
     *
     * @param array<string, mixed> $extra the keyword under test, wrapping the same `allOf`
     */
    #[DataProvider('allOfUnderKeywordProvider')]
    public function testAnAllOfUnderANonMaterializingKeywordIsEnforcedInEveryMode(
        string $key,
        array $extra,
        string $validJson,
        string $invalidJson,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $extra]],
            ]],
        ];

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'allofunder ' . $key, $validJson, $invalidJson),
            context: 'allOf under ' . $key,
        );
    }

    /**
     * What a document states about the OBJECT ITSELF, enforced in every mode.
     *
     * These keywords have no property to hang off, so each mode has to carry them at the class level or
     * lose them. Measured before 2.15.16: runtime, laravel and laravel-data carried none of them and
     * accepted every violation; Symfony carried three of four, losing `minProperties` because on a
     * property that one becomes `#[Assert\Count]` and was dropped from the interpreter to avoid
     * doubling — with no attribute at the class level to take over.
     *
     * @param array<string, mixed> $extra the object-wide keyword under test
     */
    #[DataProvider('objectWideProvider')]
    public function testObjectWideKeywordsAreEnforcedInEveryMode(
        string $key,
        array $extra,
        string $validJson,
        string $invalidJson,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string'],
                            'code' => ['type' => 'string'],
                            'extra' => ['type' => 'string'],
                        ],
                    ] + $extra,
                ],
            ],
        ];

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'objectwide ' . $key, $validJson, $invalidJson),
            context: 'object-wide ' . $key,
        );
    }

    /**
     * A `$ref` under an APPLICATOR, enforced in every mode.
     *
     * The generator's inlining is what makes these keywords work at all — nothing materializes for
     * `contains`, `prefixItems` or `unevaluatedItems`, so each mode reads the same emitted constraints
     * with its own machine. Runtime was measured first and fixed in 2.15.14; this is the same question
     * asked of all five, because the last two rounds of this bug answered differently per mode: `allOf`
     * needed a second fix in Symfony (its interpreter had no such keyword) and a third in Laravel (its
     * rule map already covered part of it).
     *
     * @param string $invalidJson a payload the referenced component forbids
     */
    #[DataProvider('applicatorRefProvider')]
    public function testARefUnderAnApplicatorIsEnforcedInEveryMode(string $key, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Marked' => [
                        'type' => 'object',
                        'required' => ['marker'],
                        'properties' => ['marker' => ['type' => 'string', 'minLength' => 7]],
                    ],
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => self::applicatorProperty($key)],
                    ],
                ],
            ],
        ];

        $valid = match ($key) {
            'unevaluatedItems' => '{"f":["x",{"marker":"loooong"}]}',
            'not' => '{"f":{"other":"y"}}',
            'then' => '{"f":{"marker":"loooong"}}',
            'dependentSchemas' => '{"f":{"kind":"x","marker":"loooong"}}',
            default => '{"f":[{"marker":"loooong"}]}',
        };

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'applicator ' . $key, $valid, $invalidJson),
            context: 'applicator ' . $key,
        );
    }

    /**
     * The same cycle, entered from the class that IS the cycle: `Probe.children` is a list of `Probe`.
     *
     * The case above always reaches the recursive schema through a non-recursive root, and that is the
     * only shape the suite ever measured — which hid a hole the same size as the one it was written for.
     * Seen from the root, the first `$ref` back to the root looked like a fresh class: it was expanded
     * one level and PRUNED of everything the dotted rules were assumed to cover, while
     * `laravelNestedRules()` had emitted no `children.*` path at all, because it cannot expand a cycle
     * either. Measured: a child violating `minimum: 1` was ACCEPTED in laravel and laravel-data mode, and
     * a child sending a string for an integer died as a `TypeError` in the constructor rather than as a
     * 422. Runtime and Symfony walk the real schema and were right all along.
     */
    #[DataProvider('rootRecursiveDepthProvider')]
    public function testARecursiveSchemaIsEnforcedWhenItIsTheRootClassItself(string $key, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer', 'minimum' => 1],
                            'label' => ['type' => 'string', 'not' => ['const' => 'forbidden']],
                            'children' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Probe'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $valid = '{"id":1,"label":"ok","children":[{"id":2,"children":[{"id":3}]}]}';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'rootrec ' . $key, $valid, $invalidJson),
            context: 'root-recursive ' . $key,
        );
    }

    /**
     * `format: date-time` accepts exactly the four patterns every mode agrees on
     * (`GeneratedDtoInterface::DATE_TIME_FORMATS`). Symfony mode cannot hold that line: the property is a
     * `DateTimeImmutable`, so the serializer parses the string before any constraint runs — and PHP's
     * parser is generous enough to accept `"yesterday"`.
     *
     * Same shape as the `42.0` and JSON-array boundaries: the serializer decides before generated code
     * gets a say. Pinned rather than left to be discovered, and the reason it is not in the agreeing
     * keyword matrix.
     */
    public function testALooseDateTimeStringIsRefusedWhereverTheGeneratorOwnsTheCheck(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => ['type' => 'string', 'format' => 'date-time']],
                    ],
                ],
            ],
        ];

        $key = 'loose date-time';
        $valid = '{"f":"2026-03-10T12:00:00+00:00"}';
        $loose = '{"f":"yesterday"}';

        // Every mode, not the three this used to name. The support matrix's row claims all five, and
        // laravel-data and yii3 were asserted by nobody — measured since, and both refuse, but an
        // unmeasured cell is a claim either way.
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, $valid, $loose),
            diverges: self::diverges(
                mode: GenerationMode::Symfony,
                expected: ['valid' => true, 'invalid' => true],
                reason: 'the property is a DateTimeImmutable, so the serializer parses the string before any '
                    . "generated constraint runs, and PHP's parser accepts \"yesterday\"",
            ),
            context: $key,
        );
    }

    /**
     * The RFC 3339 spellings the four shared patterns (`GeneratedDtoInterface::DATE_TIME_FORMATS`) do
     * not settle, measured on a `format: date-time` PROPERTY. The common answer is what most modes do;
     * every other mode states why. Each row is a README.support-matrix.md row ("RFC 3339 spellings of a
     * `format: date-time` property").
     *
     * `DtoValidator` itself follows RFC 3339 since 2.15.161 (`DtoValidatorTest::testFormatDateTimeFollowsRfc3339`),
     * but a runtime DTO hands it the PARSED value written back as ATOM: what reaches it is decided by
     * the deserializer's four patterns, so the runtime column here is the deserializer's.
     *
     * @param array<string, bool> $diverging accepted or not, by mode value, for the modes that differ
     */
    #[DataProvider('rfc3339DateTimeSpellings')]
    public function testRfc3339DateTimeSpellingsArePinnedPerMode(string $value, bool $accepted, array $diverging): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'string', 'format' => 'date-time']);
        $key = 'rfc3339 ' . $value;
        $diverges = [];
        foreach ($diverging as $modeValue => $modeAccepted) {
            $diverges += self::diverges(
                mode: GenerationMode::from($modeValue),
                expected: ['valid' => true, 'invalid' => $modeAccepted],
                reason: self::RFC3339_DIVERGENCE_REASONS[$modeValue],
            );
        }

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => $accepted],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, '{"f":"2026-03-10T12:00:00+00:00"}', '{"f":"' . $value . '"}'),
            diverges: $diverges,
            context: $key,
        );
    }

    /**
     * A closed class (`additionalProperties: false`) beside an object branch it cannot be told from in a
     * `oneOf`: the value is held as the decoded object, and the class branch was counted undecided — not
     * refuted — whatever key the object carried, so `{"stray": "x"}` matched nothing and was let in.
     * The other branch inline or behind a `$ref`.
     *
     * @param array<string, mixed> $otherBranch
     */
    #[DataProvider('closedClassBesideAnObjectBranchCases')]
    public function testAClosedClassBranchRefusesAnExtraKeyOfAHeldObject(array $otherBranch, string $case): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas'] = [
            'Probe' => ['type' => 'object', 'properties' => [
                'raven' => ['oneOf' => [['$ref' => '#/components/schemas/Corala'], $otherBranch]],
            ]],
            'Corala' => ['type' => 'object', 'properties' => ['yak' => ['type' => 'number']], 'additionalProperties' => false],
            'Umbera' => ['type' => 'object', 'required' => ['llama']],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'closed class beside an object branch ' . $case,
                payloads: [
                    '{"raven":{"stray":"x"}}' => false,
                    '{"raven":{"yak":"x"}}' => false,
                    '{"raven":{"yak":1}}' => true,
                    '{"raven":{"llama":1}}' => true,
                    '{"raven":{"yak":1,"llama":2}}' => true,
                    '{}' => true,
                ],
            ),
        );
    }

    /**
     * A lowercase `t` is one answer per mode wherever the date-time sits. Symfony's serializer parses a
     * property and a list's items with PHP's free-form parser, which reads it; a list of lists stays a
     * list of strings there, and the emitted interpreter judged those case-sensitively — the same value
     * accepted one level up was refused. Runtime reads it everywhere since 2.15.163: its deserializer refused
     * it on the parsed property while `DtoValidator` took it in a held list. Laravel, laravel-data and yii3
     * refuse it everywhere (README.support-matrix, "RFC 3339 spellings").
     */
    public function testALowercaseDateTimeIsOneAnswerPerModeAtAnyDepth(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $dateTime = ['type' => 'string', 'format' => 'date-time'];
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'plain' => $dateTime,
            'owl' => ['type' => 'array', 'items' => ['format' => 'date-time']],
            'yak' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $dateTime]],
        ]];

        $payloads = [];
        $lowercase = [];
        // Runtime holds an untyped item and a list of lists as the decoded strings, and `DtoValidator`
        // judges decoded data by RFC 3339, which allows the lower case (since 2.15.161); since 2.15.163
        // the deserializer reads the parsed property's `t` and `z` as their upper case too.
        foreach (['"%s"', '["%s"]', '[["%s"]]'] as $index => $shape) {
            $property = ['plain', 'owl', 'yak'][$index];
            $payloads[sprintf('{"%s":' . $shape . '}', $property, '2010-11-28T16:04:43+02:00')] = true;
            $payloads[sprintf('{"%s":' . $shape . '}', $property, '2010-11-28T16:04:43Z')] = true;
            $payloads[sprintf('{"%s":' . $shape . '}', $property, '2010-11-30T16:04:43+0x:00')] = false;
            $lowercaseT = sprintf('{"%s":' . $shape . '}', $property, '2010-11-28t16:04:43+02:00');
            $lowercaseBoth = sprintf('{"%s":' . $shape . '}', $property, '2010-11-28t16:04:43z');
            $payloads[$lowercaseT] = false;
            $payloads[$lowercaseBoth] = false;
            $lowercase[$lowercaseT] = true;
            $lowercase[$lowercaseBoth] = true;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'lowercase date-time at any depth',
                payloads: $payloads,
                diverging: ['symfony' => $lowercase, 'runtime' => $lowercase],
            ),
        );
    }

    /**
     * A `format: date-time` wrapped in a union — a single-member `oneOf` / `anyOf`, a `oneOf` of a list
     * of them, a pair with an integer — is judged as the plain property is. The union forms are checked
     * by the emitted interpreter, which tried the shared patterns with PHP's `p` and took `+0200`, `+02`
     * and `+25:00` as offsets, so laravel and laravel-data accepted what the plain property refused;
     * laravel-data crashed on a single-member union of a valid date-time (no cast, the global ATOM one
     * took it), and laravel built a `DateTimeImmutable` from `+25:00` after `date_format` let it through.
     */
    public function testADateTimeInsideAUnionIsJudgedAsThePlainProperty(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $dateTime = ['type' => 'string', 'format' => 'date-time'];
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'plain' => $dateTime,
            'one' => ['oneOf' => [$dateTime]],
            'any' => ['anyOf' => [$dateTime]],
            'arr' => ['oneOf' => [['type' => 'array', 'items' => $dateTime]]],
            'pair' => ['oneOf' => [$dateTime, ['type' => 'integer']]],
            'nul' => ['oneOf' => [$dateTime, ['type' => 'null']]],
            // The plain property's own forms: Laravel's rule sits on a nullable property and on `list.*`.
            'nullable' => ['type' => ['string', 'null'], 'format' => 'date-time'],
            'list' => ['type' => 'array', 'items' => $dateTime],
        ]];

        $payloads = [];
        $wrap = static fn(string $property, string $value): string => in_array($property, ['arr', 'list'], true)
            ? sprintf('{"%s":["%s"]}', $property, $value)
            : sprintf('{"%s":"%s"}', $property, $value);
        $properties = ['plain', 'one', 'any', 'arr', 'pair', 'nul', 'nullable', 'list'];
        // RFC 3339 also allows a lowercase `z`, the unknown local offset `-00:00` (§4.3) and a fraction of
        // any length; a union took all three and laravel's and laravel-data's plain property refused them
        // until 2.15.163, judged by a `date_format` round-trip instead of the interpreter's reader.
        $rfc3339Spellings = ['2024-01-02T10:00:00z', '2024-01-02T10:00:00.123z', '2024-01-02T10:00:00-00:00', '2024-01-02T10:00:00.5Z', '2024-01-02T10:00:00.12345+02:00'];
        foreach ($properties as $property) {
            foreach (['2024-01-02T10:00:00Z', '2024-01-02T10:00:00+02:00', '2024-01-02T10:00:00.585-05:30', '2024-01-02 10:00:00', '2024-01-02T10:00:00', ...$rfc3339Spellings] as $value) {
                $payloads[$wrap($property, $value)] = true;
            }
            foreach (['2024-01-02T10:00:00+0200', '2024-01-02T10:00:00+02', '2024-01-02T10:00:00+25:00', '2024-01-02T10:00:00+24:00', '2024-01-02T10:00:00+02:60', '2024-01-02T23:59:60Z', '2024-01-02T10:00:00EST', '2024-02-30T10:00:00Z', 'x'] as $value) {
                $payloads[$wrap($property, $value)] = false;
            }
        }
        $payloads['{"pair":7}'] = true;
        $payloads['{"nul":null}'] = true;
        // RFC 3339's lower case: symfony's parser and runtime read it in every form (runtime's deserializer
        // since 2.15.163 — it refused the parsed value while `DtoValidator` took it in a held list).
        $lowercase = [];
        foreach ($properties as $property) {
            foreach (['2024-01-02t10:00:00z', '2024-01-02t10:00:00+02:00'] as $value) {
                $payloads[$wrap($property, $value)] = false;
                $lowercase[$wrap($property, $value)] = true;
            }
        }

        // The documented per-mode answers for the plain property (README.support-matrix.md, rows "a loose
        // `format: date-time` string", "RFC 3339 spellings", "an impossible calendar date"): symfony's
        // serializer parses with PHP's free-form parser before any generated constraint runs. Unasserted
        // there: it depends on how the parser is reached. yii3 is asserted since 2.15.163: the raw string
        // is matched against the RFC 3339 shape before `#[ToDateTime]`'s `P`, which took all four offsets.
        $diverging = ['symfony' => $lowercase, 'runtime' => $lowercase];
        foreach ($properties as $property) {
            foreach (['2024-01-02T10:00:00+0200', '2024-01-02T10:00:00+02', '2024-01-02T10:00:00+25:00', '2024-01-02T10:00:00+24:00', '2024-01-02T10:00:00+02:60', '2024-01-02T23:59:60Z', '2024-01-02T10:00:00EST', '2024-02-30T10:00:00Z', 'x'] as $value) {
                $diverging['symfony'][$wrap($property, $value)] = null;
            }
        }
        // A list inside a union is held as the decoded strings in runtime mode; `DtoValidator` judges them
        // with the deserializer's own reader since 2.15.163, so the offset-less spellings are taken there too.

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'date-time inside a union',
                payloads: $payloads,
                diverging: $diverging,
            ),
        );

        // Written back as the string the plain property is; laravel wrote a single-member union, collapsed
        // to `?DateTimeImmutable`, as `{"date": …, "timezone_type": …}`.
        $spec['components']['schemas']['Probe']['properties']['day'] = ['oneOf' => [['type' => 'string', 'format' => 'date']]];
        $spec['components']['schemas']['Probe']['properties']['dawn'] = ['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'null']]];
        $writtenBack = [
            '{"plain":"2024-01-02T10:00:00Z"}' => '{"plain":"2024-01-02T10:00:00+00:00"}',
            '{"one":"2024-01-02T10:00:00Z"}' => '{"one":"2024-01-02T10:00:00+00:00"}',
            '{"any":"2024-01-02T10:00:00+02:00"}' => '{"any":"2024-01-02T10:00:00+02:00"}',
            '{"nul":"2024-01-02T10:00:00Z"}' => '{"nul":"2024-01-02T10:00:00+00:00"}',
            '{"plain":"2024-01-02T10:00:00z"}' => '{"plain":"2024-01-02T10:00:00+00:00"}',
            '{"nullable":"2024-01-02T10:00:00-00:00"}' => '{"nullable":"2024-01-02T10:00:00+00:00"}',
            '{"one":"2024-01-02T10:00:00-00:00"}' => '{"one":"2024-01-02T10:00:00+00:00"}',
            '{"day":"2024-01-02"}' => '{"day":"2024-01-02"}',
            '{"dawn":"2024-01-02"}' => '{"dawn":"2024-01-02"}',
        ];
        // Only the key the payload sent: an absent nullable property is written as `null` by some modes.
        $sentKey = static function (string $written, string $json): string {
            $key = (string)array_key_first((array)json_decode($json, true));
            $decoded = json_decode($written, true);

            return is_array($decoded) && array_key_exists($key, $decoded) ? (string)json_encode([$key => $decoded[$key]]) : $written;
        };
        foreach ($writtenBack as $json => $expected) {
            $this->assertSame(
                expected: $expected,
                actual: $sentKey($this->runtimeRoundTrip($spec, 'date-time inside a union, written back', $json), $json),
                message: 'runtime ' . $json,
            );
            foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
                $this->assertSame(
                    expected: $expected,
                    actual: $sentKey($this->writtenBack($mode, $spec, 'date-time inside a union, written back', $json), $json),
                    message: $mode->value . ' ' . $json,
                );
            }
        }

        // Runtime reads RFC 3339's lower case as the same instant the upper case spells, and writes it back
        // the same way.
        $lowercaseWrittenBack = [
            '{"plain":"2024-01-02t10:00:00z"}' => '{"plain":"2024-01-02T10:00:00+00:00"}',
            '{"one":"2024-01-02t10:00:00+02:00"}' => '{"one":"2024-01-02T10:00:00+02:00"}',
            '{"pair":"2024-01-02T10:00:00.5z"}' => '{"pair":"2024-01-02T10:00:00.500000+00:00"}',
        ];
        foreach ($lowercaseWrittenBack as $json => $expected) {
            $this->assertSame(
                expected: $expected,
                actual: $sentKey($this->runtimeRoundTrip($spec, 'date-time inside a union, written back', $json), $json),
                message: 'runtime ' . $json,
            );
        }
    }

    #[DataProvider('dateOrDateTimeUnionCases')]
    public function testADateOrDateTimeUnionAcceptsBothShapesInEveryMode(
        string $firstFormat,
        string $secondFormat,
        string $values,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        [$validValue, $invalidValue] = explode('|', $values);
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => [
                            'f' => [
                                'nullable' => true,
                                'oneOf' => [
                                    ['type' => 'string', 'format' => $firstFormat],
                                    ['type' => 'string', 'format' => $secondFormat],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $key = "date|date-time {$firstFormat} first, {$validValue} / {$invalidValue}";
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: '{"f":' . $validValue . '}',
                invalidJson: '{"f":' . $invalidValue . '}',
            ),
            diverges: $invalidValue === '"2026-02-30"'
                ? self::diverges(
                    mode: GenerationMode::Symfony,
                    expected: ['valid' => true, 'invalid' => true],
                    reason: 'the serializer parses the date before any generated constraint runs, and PHP rolls '
                        . '2026-02-30 over to 2 March — as for a plain `format: date`',
                )
                : [],
            context: $key,
        );
    }

    /**
     * An impossible calendar date under a plain `format: date`. Symfony mode's serializer parses the string
     * before any generated constraint runs, and PHP's date parsing rolls an overflowing day forward instead
     * of failing — the same serializer-decides-first gap as the loose date-time above, found while pinning
     * the date-or-date-time union. Read as `!Y-m-d` (2.15.160), an overflowing MONTH rolls over as well.
     */
    public function testAnImpossibleCalendarDateIsRefusedWhereverTheGeneratorOwnsTheCheck(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => ['type' => 'string', 'format' => 'date']],
                    ],
                ],
            ],
        ];

        $key = 'impossible calendar date';
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key, '{"f":"2026-12-01"}', '{"f":"2026-02-30"}'),
            diverges: self::diverges(
                mode: GenerationMode::Symfony,
                expected: ['valid' => true, 'invalid' => true],
                reason: 'the serializer parses the date before any generated constraint runs, and PHP rolls '
                    . '2026-02-30 over to 2 March',
            ),
            context: $key,
        );
        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, $key . ' month', '{"f":"2026-12-01"}', '{"f":"2026-13-45"}'),
            diverges: self::diverges(
                mode: GenerationMode::Symfony,
                expected: ['valid' => true, 'invalid' => true],
                reason: 'the serializer reads the date as `!Y-m-d` before any generated constraint runs, and PHP '
                    . 'rolls 2026-13-45 over to 14 February 2027',
            ),
            context: $key . ' month',
        );
    }

    /**
     * MUTUAL recursion — `A.b` is a `B` and `B.a` is an `A` — which is where a per-class fold could have
     * looped forever while being built. It terminates because the fold is registered under its class name
     * before it is computed, and the marker branch finds the key already there.
     */
    public function testMutuallyRecursiveSchemasAreEnforcedInEveryMode(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => ['$ref' => '#/components/schemas/A']],
                    ],
                    'A' => [
                        'type' => 'object',
                        'required' => ['aid'],
                        'properties' => [
                            'aid' => ['type' => 'integer', 'minimum' => 1],
                            'b' => ['$ref' => '#/components/schemas/B'],
                        ],
                    ],
                    'B' => [
                        'type' => 'object',
                        'required' => ['bid'],
                        'properties' => [
                            'bid' => ['type' => 'integer', 'minimum' => 10],
                            'a' => ['$ref' => '#/components/schemas/A'],
                        ],
                    ],
                ],
            ],
        ];

        $valid = '{"f":{"aid":1,"b":{"bid":10,"a":{"aid":2,"b":{"bid":11}}}}}';

        // The violation sits three hops in, past two turns of the A -> B -> A cycle.
        $invalid = '{"f":{"aid":1,"b":{"bid":10,"a":{"aid":2,"b":{"bid":9}}}}}';

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict($mode, $spec, 'mutual', $valid, $invalid),
            context: 'mutual recursion',
        );
    }

    /**
     * `required` binds a property of the whole object, wherever the `allOf` declares it: a `required`
     * in one branch, or beside the `allOf`, names a property another branch — often the `$ref` parent —
     * declares. Only the outer list was read, and only for the branches merged into the class, so an
     * inherited property stayed optional and `{}` went through. Every spelling of the same object must
     * refuse it; the last two pin the requirements that already held, so the fix cannot trade one for
     * the other.
     *
     * @param array<string, array<string, mixed>> $schemas
     */
    #[DataProvider('crossBranchRequiredProvider')]
    public function testARequiredNameBindsAPropertyAnotherAllOfBranchDeclares(array $schemas, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];
        $key = 'cross-branch required ' . md5((string)json_encode($schemas));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * A branch that restates a property the parent declares narrows it: under `allOf` both schemas hold,
     * so the parent's `required`, `maxLength`, `enum` and type stay in force beside the branch's own
     * `minLength`. Symfony and both Laravel modes let the branch REPLACE the parent's rules, and runtime
     * refused to generate the document at all ("Property override conflict … parent type string, child
     * type ?string") although nothing in it conflicts.
     *
     * @param array<string, mixed> $restated the branch's schema for `name`
     */
    #[DataProvider('restatedPropertyProvider')]
    public function testABranchRestatingAParentPropertyKeepsTheParentsRules(string $shape, array $restated, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        // `tag` is required so that an unknown value fails in yii3 too: there an OPTIONAL enum the
        // hydrator cannot fill is left unset and passes as absent — a gap of its own, outside `allOf`.
        $base = [
            'type' => 'object',
            'required' => ['name', 'tag'],
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 3, 'pattern' => '^[a-z]+$'],
                'tag' => ['type' => 'string', 'enum' => ['a', 'b']],
            ],
        ];
        $branch = ['type' => 'object', 'properties' => ['name' => $restated, 'tag' => ['type' => 'string'], 'flag' => ['type' => 'boolean']]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => match ($shape) {
                'inherited' => ['Base' => $base, 'Probe' => ['allOf' => [['$ref' => '#/components/schemas/Base'], $branch]]],
                // Two `$ref`s are merged into one class instead of inherited; the restatement is the same.
                'merged' => [
                    'Base' => $base,
                    'Other' => ['type' => 'object', 'properties' => ['flag' => ['type' => 'boolean']]],
                    'Probe' => ['allOf' => [['$ref' => '#/components/schemas/Base'], ['$ref' => '#/components/schemas/Other'], $branch]],
                ],
                'inline' => ['Probe' => ['allOf' => [$base, $branch]]],
            }],
        ];
        $key = 'restated ' . $shape . ' ' . json_encode($restated) . ' ' . $invalidJson;

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: '{"name":"ab","tag":"a","flag":true}',
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * The OAS polymorphism pattern: a base with a `discriminator` and no `mapping`, its variants each
     * `allOf` it. The implicit value is each variant's schema name, as for a `oneOf` of `$ref`s — but
     * the implicit map was built only from the base's own union members, which an `allOf` base does not
     * have, and generation stopped with "Discriminator mapping must be a non-empty map". The explicit
     * mapping is the control: the same document, spelled out, must give the same verdicts.
     *
     * @param string $invalidJson a payload the variant the discriminator names refuses
     */
    #[DataProvider('implicitAllOfDiscriminatorProvider')]
    public function testAnAllOfBaseWithoutMappingSelectsItsVariantsByName(bool $explicit, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => self::animalSchemas($explicit) + [
                'Probe' => ['type' => 'object', 'required' => ['pet'], 'properties' => ['pet' => ['$ref' => '#/components/schemas/Animal']]],
            ]],
        ];
        $key = 'allOf discriminator ' . ($explicit ? 'explicit' : 'implicit') . ' ' . $invalidJson;

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * A property whose union names generated classes holds one of them once it is read, and that
     * object's own rules are checked by the object, not by the property. Symfony looked for a single
     * class name in `Alpha|Beta`, found none, and left the `#[Assert\Valid]` cascade off, so `{"a":"x"}`
     * went through against `minLength: 2` while runtime refused it. The list and the map of the same
     * union already held — they are pinned beside it so the fix cannot trade one for the other.
     *
     * @param array<string, mixed> $property the schema of `f`
     * @param array<int, string> $invalidJsons
     */
    #[DataProvider('unionOfClassesProvider')]
    public function testAUnionOfClassesChecksTheBranchItHolds(array $property, string $validJson, array $invalidJsons): void
    {
        $spec = self::probeSpec($property);
        $spec['components']['schemas'] += self::unionMemberSchemas();

        $this->assertHydratingModesRefuse(spec: $spec, key: 'union of classes ' . md5((string)json_encode($property)), validJsons: [$validJson], invalidJsons: $invalidJsons);
    }

    /**
     * A union of scalar branches beside a class branch. The class branch extracted to nothing, and an
     * `anyOf` holding a branch the validator cannot read is dropped whole — so the scalar bounds went
     * with it, and `"abcd"` passed `maxLength: 3` in Symfony and in runtime, for `oneOf` as well there.
     * Every branch keeps its rules now: the scalar ones are checked as values, the class one as "is that
     * class", which checked itself — by its cascade in Symfony, while it was hydrated in runtime.
     *
     * @param array<int, string> $invalidJsons
     * @param array<int, GenerationMode> $modes
     */
    #[DataProvider('scalarBesideClassProvider')]
    public function testScalarBranchesBesideAClassBranchKeepTheirRules(string $keyword, array $invalidJsons, array $modes): void
    {
        $spec = self::probeSpec([$keyword => [
            ['type' => 'string', 'maxLength' => 3],
            ['type' => 'integer', 'minimum' => 5],
            ['$ref' => '#/components/schemas/Alpha'],
        ]]);
        $spec['components']['schemas'] += self::unionMemberSchemas();

        $this->assertHydratingModesRefuse(
            spec: $spec,
            key: 'scalar beside class ' . $keyword,
            validJsons: ['{"f":"ab"}', '{"f":7}', '{"f":{"a":"xy"}}'],
            invalidJsons: $invalidJsons,
            modes: $modes,
        );
    }

    /**
     * The same union one level down, where the class branch meets a value the runtime validator sees
     * in two states. As a list item it is hydrated, so the class is judged like the property above. As
     * a key the schema does not declare it stays the raw payload, which cannot be told from the class:
     * the union is then not judged for an object, and a scalar is still held to the scalar branches.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<int, string> $validJsons
     * @param array<int, string> $invalidJsons
     */
    #[DataProvider('classBranchBelowThePropertyProvider')]
    public function testClassBranchBelowThePropertyKeepsTheScalarRules(array $propertySchema, array $validJsons, array $invalidJsons): void
    {
        $spec = self::probeSpec($propertySchema);
        $spec['components']['schemas'] += self::unionMemberSchemas();

        $this->assertHydratingModesRefuse(
            spec: $spec,
            key: 'class branch below ' . md5((string)json_encode($propertySchema)),
            validJsons: $validJsons,
            invalidJsons: $invalidJsons,
            modes: [GenerationMode::Runtime],
        );
    }

    /**
     * A string enum beside a string branch the enum's own values do not satisfy: `red` is the enum's,
     * `123` the pattern's. Runtime holds the enum as a case, and the string branch took the case for a
     * string while skipping its `pattern` — `red` matched two `oneOf` branches and was refused.
     *
     * @param array<string, mixed> $stringBranch
     */
    #[DataProvider('enumBesideAConstrainedStringProvider')]
    public function testAnEnumCaseIsJudgedByItsValueInAStringBranch(
        string $keyword,
        array $stringBranch,
        string $validJson,
        string $invalidJson,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec([$keyword => [
            ['$ref' => '#/components/schemas/Tint'],
            $stringBranch,
            ['type' => 'integer'],
        ]]);
        $spec['components']['schemas']['Tint'] = ['type' => 'string', 'enum' => ['red', 'blue']];
        $key = sprintf('enum beside a string branch %s %s %s', $keyword, json_encode($stringBranch), $validJson);

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * A `$ref` to an enum beside a scalar branch. Runtime hydrates the enum, so the class branch holds
     * the case and the scalar branch the integer; a wire value that is neither is refused.
     */
    #[DataProvider('enumBranchBesideScalarProvider')]
    public function testEnumBranchBesideAScalarBranchKeepsBoth(string $keyword): void
    {
        $spec = self::probeSpec([$keyword => [
            ['$ref' => '#/components/schemas/Hue'],
            ['type' => 'integer', 'minimum' => 5],
        ]]);
        $spec['components']['schemas']['Hue'] = ['type' => 'string', 'enum' => ['red', 'teal']];

        $this->assertHydratingModesRefuse(
            spec: $spec,
            key: 'enum beside scalar ' . $keyword,
            validJsons: ['{"f":"red"}', '{"f":7}'],
            invalidJsons: ['{"f":"blue"}', '{"f":1}'],
            // Symfony dropped the whole `anyOf` once and accepted `1`: its branch builder knew a DTO
            // branch but not an enum one. laravel-data accepted `"blue"` in both spellings: its enum
            // branch was checked as a string and nothing more.
            modes: GenerationMode::cases(),
        );
    }

    /**
     * The mirror image of the case above, and its optional spelling: an integer-backed enum beside a
     * string branch, and a string-backed one on a property that may be absent. laravel-data's constructor
     * declared the union as the document spelled it, without the enum's backing type, so a member value
     * was a TypeError before the constructor could turn it into the case.
     */
    #[DataProvider('enumBranchBesideScalarProvider')]
    public function testEnumBranchOfEitherBackingKeepsBoth(string $keyword): void
    {
        $spec = self::probeSpec([$keyword => [
            ['$ref' => '#/components/schemas/Level'],
            ['type' => 'string', 'maxLength' => 3],
        ]]);
        $spec['components']['schemas']['Level'] = ['type' => 'integer', 'enum' => [10, 20]];
        $spec['components']['schemas']['Probe']['properties']['g'] = [$keyword => [
            ['$ref' => '#/components/schemas/Hue'],
            ['type' => 'integer', 'minimum' => 5],
        ]];
        $spec['components']['schemas']['Hue'] = ['type' => 'string', 'enum' => ['red', 'teal']];

        $this->assertHydratingModesRefuse(
            spec: $spec,
            key: 'enum of either backing ' . $keyword,
            validJsons: ['{"f":20}', '{"f":"ab"}', '{"f":10,"g":"teal"}', '{"f":"ab","g":9}'],
            invalidJsons: ['{"f":30}', '{"f":"abcd"}', '{"f":10,"g":"blue"}', '{"f":10,"g":2}'],
            modes: GenerationMode::cases(),
        );
    }

    /**
     * A union of ONE object branch and a scalar branch, with no discriminator. The object is a class
     * (a `$ref`) or an inline shape, and either way the verdict must be the schema's: laravel typed the
     * constructor `Shade|string` and handed it the validated array, a TypeError on every valid object;
     * laravel-data checked the object's `required` on a string; symfony asked `Type('array')` of the
     * hydrated class and lost the string to the class; yii3 checked nothing. The list branch beside a
     * boolean is the same question one keyword over: its items are part of the branch.
     *
     * @param array<string, mixed> $property the schema of `f`
     * @param array<int, string> $validJsons
     * @param array<int, string> $invalidJsons
     * @param array<string, array<int, string>> $frameworkDecides payloads a mode's framework judges before
     *     any generated check runs, keyed by mode — not measured there; README.support-matrix has the rows
     */
    #[DataProvider('objectBesideScalarProvider')]
    public function testAnObjectBranchBesideAScalarBranchIsJudgedByTheBranchItMatches(
        array $property,
        array $validJsons,
        array $invalidJsons,
        array $frameworkDecides = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($property);
        $spec['components']['schemas']['Shade'] = ['type' => 'object', 'required' => ['hue'], 'properties' => ['hue' => ['type' => 'string']]];
        $spec['components']['schemas']['Loose'] = ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]];
        $key = 'object beside scalar ' . md5((string)json_encode($property));

        $expected = array_fill_keys($validJsons, true) + array_fill_keys($invalidJsons, false);
        $this->assertEveryModeYields(
            expected: $expected,
            observe: function (GenerationMode $mode) use ($spec, $key, $expected, $frameworkDecides): array {
                $observed = [];
                foreach ($expected as $json => $verdict) {
                    $observed[$json] = in_array($json, $frameworkDecides[$mode->value] ?? [], true)
                        ? $verdict
                        : $this->verdict(mode: $mode, spec: $spec, key: $key, validJson: $json, invalidJson: $json)['valid'];
                }

                return $observed;
            },
            context: $key,
        );
    }

    /**
     * A component named after a class the referring file names for something else — Symfony's
     * `Context`, Laravel's `Validator`, PHP's `BackedEnum`. Both meanings sit in Probe's file, and the
     * component's own file declares the name: either the import won and the component's type was the
     * library's, or the component's file did not load. Validated and hydrated in every mode, it must
     * behave as the same component under a neutral name does.
     */
    #[DataProvider('libraryClassNameProvider')]
    public function testAComponentNamedAfterALibraryClassValidates(string $component): void
    {
        $spec = self::probeSpec(['$ref' => '#/components/schemas/' . $component]);
        $spec['components']['schemas']['Probe']['properties']['at'] = ['type' => 'string', 'format' => 'date-time'];
        $spec['components']['schemas']['Probe']['minProperties'] = 1;
        $spec['components']['schemas'][$component] = [
            'type' => 'object',
            'required' => ['at'],
            'properties' => [
                'at' => ['type' => 'string', 'format' => 'date-time'],
                'first_name' => ['type' => 'string', 'minLength' => 2],
                'tone' => ['type' => 'string', 'enum' => ['red', 'teal']],
            ],
        ];

        $this->assertHydratingModesRefuse(
            spec: $spec,
            key: 'library class name ' . $component,
            validJsons: ['{"f":{"at":"2026-03-10T12:00:00+00:00","first_name":"Ann","tone":"teal"},"at":"2026-03-10T12:00:00+03:00"}'],
            invalidJsons: [
                '{"f":{"at":"later"}}',
                '{"f":{"at":"2026-03-10T12:00:00+00:00","first_name":"A"}}',
                '{"f":{"at":"2026-03-10T12:00:00+00:00","tone":"blue"}}',
                '{"f":{"at":"2026-03-10T12:00:00+00:00"},"at":"later"}',
            ],
            modes: GenerationMode::cases(),
        );
    }

    /**
     * The smallest integer has no literal of its own in PHP: `-9223372036854775808` is unary minus on
     * `9223372036854775808`, which is already a float. Emitted bare, a default of that value was a
     * float default on an `int` parameter — a fatal on load — and an enum case backed by it made the
     * int-backed enum refuse to resolve at all. Its neighbours, which do have a literal, are pinned
     * beside it.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('integerExtremeLiteralProvider')]
    public function testTheSmallestIntegerIsEmittedAsAnInteger(array $propertySchema, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'properties' => ['f' => $propertySchema],
            ]]],
        ];
        $key = 'integer extreme ' . md5((string)json_encode([$propertySchema, $validJson, $invalidJson]));

        // Linted before anything loads it: the bug was a compile fatal, and a fatal in `require` takes
        // the whole test run down instead of failing this case.
        foreach (GenerationMode::cases() as $mode) {
            $target = $this->outputDirectory . '/' . $this->namespaceFor($mode, $key);
            (new GenerateDtoCommand())->generateFromArray(
                openApi: $spec,
                outputDirectory: $target,
                namespace: $this->namespaceFor($mode, $key),
                mode: $mode->value,
            );
            foreach (glob($target . '/*.php') ?: [] as $file) {
                $lintOutput = [];
                exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)), $lintOutput, $lintStatus);
                $this->assertSame(
                    expected: 0,
                    actual: $lintStatus,
                    message: sprintf('%s: %s', $mode->value, implode("\n", $lintOutput)),
                );
            }
        }

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * `minProperties` counts the keys of the PAYLOAD, and a schema that lets in keys it does not declare
     * lets them count. Symfony's serializer drops an undeclared key before anything validates, so the
     * object-wide callback counted only the declared ones and refused a valid body with a 422 — `{"alpha":
     * "a","x":1}` against `minProperties: 2` and `additionalProperties: {type: integer}`. Where the
     * schema is open, the count is unknowable there; where it is closed, it is exact and still enforced.
     *
     * @param array<string, mixed> $extraKeywords
     */
    #[DataProvider('minPropertiesBesideExtraKeysProvider')]
    public function testMinPropertiesCountsTheKeysTheSchemaLetsIn(array $extraKeywords, string $validJson, string $invalidJson, array $diverges): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'required' => ['alpha'],
                'properties' => ['alpha' => ['type' => 'string'], 'beta' => ['type' => 'string'], 'count' => ['type' => 'integer']],
                'minProperties' => 2,
                ...$extraKeywords,
            ]]],
        ];
        $key = 'min properties ' . md5((string)json_encode([$extraKeywords, $validJson, $invalidJson]));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            diverges: $diverges,
            context: $key,
        );
    }

    /**
     * The other ways a schema gives an undeclared key a place, measured in Symfony alone: runtime
     * accepts these bodies on the way in but its own output check then counts the extra key as gone and
     * refuses the DTO it built — a runtime question, open, and not this mode's. A schema that merely
     * does not forbid other keys keeps the bound; `testObjectWideKeywordsAreEnforcedInEveryMode` pins
     * that.
     *
     * @param array<string, mixed> $extraKeywords
     */
    #[DataProvider('symfonyOpenSchemaProvider')]
    public function testSymfonyDoesNotCountAwayAKeyTheSchemaAdmits(array $extraKeywords, string $validJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'required' => ['alpha'],
                'properties' => ['alpha' => ['type' => 'string'], 'beta' => ['type' => 'string']],
                'minProperties' => 2,
                ...$extraKeywords,
            ]]],
        ];

        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict(
                mode: GenerationMode::Symfony,
                spec: $spec,
                key: 'symfony open schema ' . md5((string)json_encode($extraKeywords)),
                validJson: $validJson,
                invalidJson: '{"beta":"b","x1":1}',
            ),
        );
    }

    /**
     * A closed component reached through a `$ref` keeps its object-wide keywords wherever it sits:
     * alone, as a list item, as a map value, beside `null` in an `anyOf`. Laravel folded such a class
     * into its `properties` and `required` only, so `maxProperties`, `dependentRequired` and
     * `additionalProperties: false` held for the class validated on its own and for nobody one level
     * up — the undeclared key was then dropped on hydration, and the output no longer matched the input.
     *
     * @param array<string, mixed> $property the schema of `f`
     * @param string $wrap how a value of the component is placed into `f`, `%s` standing for it
     */
    #[DataProvider('closedComponentPositionProvider')]
    public function testAComponentKeepsItsObjectWideKeywordsWhereverItIsReferenced(
        string $position,
        array $property,
        string $wrap,
        string $keyword,
        string $invalidValue,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($property);
        $spec['components']['schemas']['Inner'] = [
            'type' => 'object',
            'required' => ['alpha'],
            'additionalProperties' => false,
            'maxProperties' => 3,
            'dependentRequired' => ['gamma' => ['delta']],
            'properties' => [
                'alpha' => ['type' => 'string'],
                'beta' => ['type' => 'string'],
                'gamma' => ['type' => 'string'],
                'delta' => ['type' => 'string'],
            ],
        ];
        $key = 'closed component ' . $position . ' ' . $keyword;
        $validJson = sprintf('{"f":%s}', sprintf($wrap, '{"alpha":"ab","gamma":"c","delta":"d"}'));
        $invalidJson = sprintf('{"f":%s}', sprintf($wrap, $invalidValue));

        // An undeclared key is invisible to the two modes that build the object before any rule runs;
        // the same boundary `testAClosedObjectRefusesAnUndeclaredKeyWhereverTheRawBodyIsReachable` names.
        // yii3 does refuse it inside a map value (measured), so only its other positions diverge.
        $diverges = [];
        if ($keyword === 'additionalProperties') {
            $diverges = self::diverges(
                mode: GenerationMode::Symfony,
                expected: ['valid' => true, 'invalid' => true],
                reason: 'the serializer denormalizes before any constraint runs, so the undeclared key is gone',
            );
            if ($position !== 'map value') {
                $diverges += self::diverges(
                    mode: GenerationMode::Yii3,
                    expected: ['valid' => true, 'invalid' => true],
                    reason: 'the hydrator fills the object first, so the undeclared key has nowhere to survive',
                );
            }
        }

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            diverges: $diverges,
            context: $key,
        );
    }

    /**
     * A discriminated `oneOf` whose discriminator property is a plain string: the discriminator value
     * picks the variant, so a value no variant answers to is refused, and so is a payload that matches
     * one variant while naming the other. Laravel validated it as a bare `oneOf` — the discriminator
     * went nowhere — and hydration, which does dispatch on the value, then threw: a 500 for `"Cow"`,
     * and a `TypeError` for a `"Dog"` carrying a cat's fields.
     */
    #[DataProvider('plainStringDiscriminatorProvider')]
    public function testAPlainStringDiscriminatorChoosesTheVariantInEveryMode(
        bool $mapped,
        string $validJson,
        string $invalidJson,
        string $keyword = 'oneOf',
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $discriminator = ['propertyName' => 'kind'];
        if ($mapped) {
            $discriminator['mapping'] = ['c' => '#/components/schemas/Cat', 'd' => '#/components/schemas/Dog'];
        }
        $spec = self::probeSpec(['$ref' => '#/components/schemas/Animal']);
        $spec['components']['schemas'] += [
            'Cat' => [
                'type' => 'object',
                'required' => ['kind', 'lives'],
                'properties' => ['kind' => ['type' => 'string'], 'lives' => ['type' => 'integer']],
            ],
            'Dog' => [
                'type' => 'object',
                'required' => ['kind', 'bark'],
                'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'boolean']],
            ],
            'Animal' => [
                $keyword => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
                'discriminator' => $discriminator,
            ],
        ];
        $key = 'plain string discriminator ' . $keyword . ' ' . ($mapped ? 'mapped ' : '') . $invalidJson;

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * JSON `true` is not an integer. Laravel's `integer` rule reads it through `FILTER_VALIDATE_INT`,
     * which turns it into `1`, so it passed — and then either died in the typed constructor or landed
     * in an `array<int>` as `true`. Every spelling of an integer is pinned: the plain one, a nullable
     * one, a `format`, an int-backed enum, a list, a map, a list of lists and one inside a referenced
     * class — alone, as a list item, as a map value and two classes down.
     *
     * laravel-data refuses it from `withValidator()`, reading the validator's data rather than the raw
     * body: a decoded `true` is still a boolean, so no request is needed to see it.
     *
     * yii3 refuses it through the raw `#[Validate]` each integer carries, which sees the boolean before
     * the hydrator casts it to `1`.
     *
     * @param array<string, mixed> $property the schema of `f`
     */
    #[DataProvider('booleanForIntegerProvider')]
    public function testABooleanIsNotAnIntegerInEveryMode(array $property, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($property);
        $spec['components']['schemas'] += [
            'Level' => ['type' => 'integer', 'enum' => [1, 2]],
            'Inner' => ['type' => 'object', 'required' => ['n'], 'properties' => ['n' => ['type' => 'integer']]],
            'Outer' => ['type' => 'object', 'required' => ['inner'], 'properties' => ['inner' => ['$ref' => '#/components/schemas/Inner']]],
        ];
        $key = 'boolean for integer ' . $invalidJson . ' ' . md5((string)json_encode($property));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * An `additionalProperties` SCHEMA beside declared properties: the undeclared keys must match it. The
     * rule-based modes carried `additionalProperties: false` into the object slot and dropped the schema
     * form, so `{"a":"x","n":"s"}` passed where `n` must be an integer — at the root, behind a `$ref`
     * and in a list of them alike. A plain map (no declared properties) was already checked and is
     * pinned beside them.
     *
     * @param array<string, mixed>|null $property the schema of `f`, or null to put `Colors` at the root
     */
    #[DataProvider('additionalPropertiesSchemaProvider')]
    public function testAnAdditionalPropertiesSchemaIsEnforcedInEveryMode(?array $property, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $colors = [
            'type' => 'object',
            'required' => ['name'],
            'properties' => ['name' => ['type' => 'string']],
            'additionalProperties' => ['type' => 'integer'],
        ];
        $spec = $property === null ? self::probeSpec([]) : self::probeSpec($property);
        if ($property === null) {
            $spec['components']['schemas']['Probe'] = $colors;
        }
        $spec['components']['schemas']['Colors'] = $colors;
        $key = 'additionalProperties schema ' . $invalidJson . ' ' . md5((string)json_encode($property));

        // Both hydrating modes bind the payload into a typed object before anything validates it, and an
        // undeclared key has nowhere to go there — the same boundary as `additionalProperties: false`.
        $hydrated = $property === null || ($property['type'] ?? null) !== 'object';
        $diverges = $hydrated ? [
            ...self::diverges(
                mode: GenerationMode::Symfony,
                expected: ['valid' => true, 'invalid' => true],
                reason: 'the serializer denormalizes before any constraint runs, so the undeclared key is already gone',
            ),
            ...self::diverges(
                mode: GenerationMode::Yii3,
                expected: ['valid' => true, 'invalid' => true],
                reason: 'the hydrator fills the object first, so the undeclared key has nowhere to survive',
            ),
        ] : [];

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            diverges: $diverges,
            context: $key,
        );
    }

    /**
     * A property that is a discriminated union OR null. Each spelling put `nullable` beside the folded
     * union in the rule-based modes, and the union check reads nullability only from its own branches,
     * so `{"f":null}` was refused with "does not match any oneOf branch" — and every other mode accepts
     * it. The invalid payload is a member missing its required field, so a fix that stopped checking
     * the union would fail here too.
     *
     * @param array<string, mixed> $property the schema of `f`
     * @param array<string, array{expected: array{valid: bool, invalid: bool}, reason: string}> $diverges
     */
    #[DataProvider('nullableUnionProvider')]
    public function testANullableDiscriminatedUnionAdmitsNullInEveryMode(array $property, string $validJson, string $invalidJson, array $diverges = []): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($property);
        $spec['components']['schemas'] += [
            // The union sorts before its members: the parity harness loads the generated files in
            // name order, and a member needs the interface it implements already declared.
            'Animal' => [
                'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
                'discriminator' => [
                    'propertyName' => 'kind',
                    'mapping' => ['c' => '#/components/schemas/Cat', 'd' => '#/components/schemas/Dog'],
                ],
            ],
            'Cat' => ['type' => 'object', 'required' => ['kind', 'lives'], 'properties' => ['kind' => ['type' => 'string'], 'lives' => ['type' => 'integer']]],
            'Dog' => ['type' => 'object', 'required' => ['kind', 'size'], 'properties' => ['kind' => ['type' => 'string'], 'size' => ['type' => 'number']]],
        ];
        $key = 'nullable union ' . $validJson . ' ' . md5((string)json_encode($property));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            diverges: $diverges,
            context: $key,
        );
    }

    /**
     * A value the yii3 hydrator cannot hold as sent: it casts to the declared type before any rule
     * runs, or leaves the property unset when no cast fits, so only the raw `#[Validate]` checks see
     * what the payload said. Each case is a shape where that check was missing or answered wrong — an
     * optional enum or object given null, an integer read as a Unix timestamp for a date, a union of
     * scalars cast to whichever member took the value. Every other mode refuses these from the payload
     * itself. A date inside a union is pinned in yii3's own suite (`Yii3RawValueCheckTest`): the other
     * modes do not agree with one another on those yet.
     *
     * @param array<string, mixed> $property the schema of `f`
     */
    #[DataProvider('rawValueProvider')]
    public function testAValueTheHydratorWouldCastIsJudgedAsSentInEveryMode(
        array $property,
        bool $required,
        string $validJson,
        string $invalidJson,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($property);
        $spec['components']['schemas']['Probe']['required'] = $required ? ['f'] : [];
        $spec['components']['schemas'] += [
            'Color' => ['type' => 'string', 'enum' => ['red', 'blue']],
            'Widget' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]],
        ];
        $key = 'raw value ' . ($required ? 'required ' : 'optional ') . $invalidJson . ' ' . md5((string)json_encode($property));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * A composed or discriminated component two containers deep. The plain-object component at that
     * depth was already folded into the rules; an `allOf` child or a discriminated union was not, so a
     * list of lists of them validated nothing below the inner list.
     *
     * @param array<string, mixed> $property the schema of `f`
     */
    #[DataProvider('deepCompositionProvider')]
    public function testACompositionTwoContainersDeepIsEnforcedInEveryMode(array $property, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($property);
        $spec['components']['schemas'] += [
            'Base' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]],
            'Shape' => ['allOf' => [
                ['$ref' => '#/components/schemas/Base'],
                ['type' => 'object', 'required' => ['side'], 'properties' => ['side' => ['type' => 'number']]],
            ]],
            'Cat' => ['type' => 'object', 'required' => ['kind', 'lives'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['cat']], 'lives' => ['type' => 'integer']]],
            'Dog' => ['type' => 'object', 'required' => ['kind', 'bark'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['dog']], 'bark' => ['type' => 'boolean']]],
            'Animal' => [
                'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']],
            ],
            'Plain' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]],
        ];
        $key = 'composition two deep ' . $invalidJson . ' ' . md5((string)json_encode($property));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * A `$ref` to a DISCRIMINATED union component below a container held as the decoded array: a tuple's
     * `items` tail or one of its `prefixItems` slots, a list of lists, a list of maps, a map of lists, a
     * map of tuples. Symfony builds nothing there — the item is `mixed`, the tuple a bare `?array` — and
     * left the reference for the class, so it extracted to nothing and a member with no tag, a member
     * field of the wrong type or a bare string was accepted. One container down (`array<Shape>`) the
     * serializer builds the variant and refuses the same payloads; those stay as they were.
     *
     * @param array<string, mixed> $property the schema of `f`
     */
    #[DataProvider('discriminatedComponentBelowRawContainerProvider')]
    public function testADiscriminatedUnionComponentWhereNothingIsBuiltIsEnforcedInEveryMode(array $property, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($property);
        $spec['components']['schemas'] += [
            'Teal' => [
                'type' => 'object',
                'required' => ['kind'],
                'properties' => ['kind' => ['type' => 'string', 'enum' => ['oval']], 'vole' => ['type' => 'string', 'maxLength' => 2]],
            ],
            'Olive' => [
                'type' => 'object',
                'required' => ['kind', 'vole'],
                'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']], 'vole' => ['type' => 'null']],
            ],
            'Shape' => [
                'oneOf' => [['$ref' => '#/components/schemas/Teal'], ['$ref' => '#/components/schemas/Olive']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['oval' => '#/components/schemas/Teal', 'circle' => '#/components/schemas/Olive']],
            ],
        ];
        $key = 'discriminated below raw ' . md5((string)json_encode([$property, $validJson, $invalidJson]));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * An object WITHOUT the tag of a discriminated union whose members do not require it is refused at
     * the tag in every mode — the OpenAPI reading of a discriminator, which the runtime and a root
     * laravel-data union already followed. Laravel and laravel-data judged such an object by the union
     * as written, passed it when exactly one member took it, and the hydration — which dispatches by
     * the tag alone — then had no class to build: `Unknown kind ""` in laravel, `CannotCreateAbstractClass`
     * in laravel-data, a 500 either way. As a property, wrapped in an `allOf`, as a list item, as the
     * discriminated half of an outer undiscriminated union, and through a `$ref` to such a union.
     */
    public function testAnUntaggedObjectOfADiscriminatedUnionIsRefusedAtTheTag(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $discriminated = [
            'oneOf' => [$ref('Circle'), $ref('Square')],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['round' => '#/components/schemas/Circle', 'boxy' => '#/components/schemas/Square']],
        ];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => ['type' => 'object', 'properties' => [
                    'kind' => ['type' => 'string'],
                    'radius' => ['type' => 'integer'],
                    'shiny' => ['type' => 'boolean'],
                ]],
                'Square' => ['type' => 'object', 'required' => ['kind', 'side'], 'properties' => [
                    'kind' => ['type' => 'string'],
                    'side' => ['type' => 'integer'],
                ]],
                'Flat' => $discriminated,
                'Shape' => ['oneOf' => [['type' => 'string', 'maxLength' => 0], $discriminated]],
                'Wrapper' => ['type' => 'object', 'properties' => ['gecko' => $ref('Flat')]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'owl' => $ref('Flat'),
                    'wren' => ['allOf' => [$ref('Flat')]],
                    'lark' => ['type' => 'array', 'items' => $ref('Flat')],
                    'plover' => $ref('Shape'),
                    'heron' => $ref('Wrapper'),
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'untagged object of a discriminated union',
                payloads: [
                    '{"owl":{"shiny":true}}' => false,
                    '{"owl":{"kind":"round","shiny":true}}' => true,
                    '{"owl":{"kind":"boxy","side":2}}' => true,
                    '{"owl":{"kind":"oval","shiny":true}}' => false,
                    '{"wren":{"shiny":true}}' => false,
                    '{"wren":{"kind":"round","radius":3}}' => true,
                    '{"lark":[{"shiny":true}]}' => false,
                    '{"lark":[{"kind":"round","shiny":true},{"shiny":true}]}' => false,
                    '{"lark":[{"kind":"round","shiny":true},{"kind":"boxy","side":1}]}' => true,
                    '{"plover":{"shiny":true}}' => false,
                    '{"plover":""}' => true,
                    '{"plover":{"kind":"round","shiny":true}}' => true,
                    '{"heron":{"gecko":{"shiny":true}}}' => false,
                    '{"heron":{"gecko":{"kind":"round"}}}' => true,
                ],
            ),
        );
    }

    /**
     * An INLINE discriminated `oneOf` that is one branch of an outer union. The outer union holds the
     * value as the decoded array in symfony (a bare `$ref` to it) and yii3 (bare or `allOf`-wrapped),
     * and the interpreter checked the tag on objects only: an unknown tag, a missing one, or one naming
     * the member that did NOT match passed whenever plain `oneOf` found a single branch. An inner
     * `anyOf` (`ibis`) is judged the same way, its tagged member checked on its own.
     */
    public function testAnInlineDiscriminatedUnionInsideAnOuterUnionChecksTheTagOnTheDecodedValue(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Ochre' => ['type' => 'object', 'required' => ['crane'], 'properties' => [
                    'kind' => ['type' => 'string'],
                    'crane' => ['type' => 'boolean'],
                ]],
                'Teal' => ['type' => 'object', 'required' => ['kind', 'robin'], 'properties' => [
                    'kind' => ['type' => 'string'],
                    'robin' => ['type' => 'string'],
                ]],
                'Umber' => ['oneOf' => [
                    ['type' => 'string', 'maxLength' => 0],
                    [
                        'oneOf' => [$ref('Ochre'), $ref('Teal')],
                        'discriminator' => ['propertyName' => 'kind', 'mapping' => ['hexagon' => '#/components/schemas/Ochre', 'circle' => '#/components/schemas/Teal']],
                    ],
                ]],
                'Sienna' => ['oneOf' => [
                    ['type' => 'string', 'maxLength' => 0],
                    [
                        'anyOf' => [$ref('Ochre'), $ref('Teal')],
                        'discriminator' => ['propertyName' => 'kind', 'mapping' => ['hexagon' => '#/components/schemas/Ochre', 'circle' => '#/components/schemas/Teal']],
                    ],
                ]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'plover' => $ref('Umber'),
                    'egret' => ['allOf' => [$ref('Umber')]],
                    'ibis' => $ref('Sienna'),
                ]],
            ]],
        ];

        $payloads = [];
        foreach (['plover', 'egret', 'ibis'] as $property) {
            $payloads += [
                '{"' . $property . '":{"kind":"zzz","crane":true}}' => false,
                '{"' . $property . '":{"kind":"circle","crane":true}}' => false,
                '{"' . $property . '":{"crane":true}}' => false,
                '{"' . $property . '":{"kind":7,"crane":true}}' => false,
                '{"' . $property . '":{"kind":"hexagon","crane":true}}' => true,
                '{"' . $property . '":{"kind":"circle","robin":"x"}}' => true,
                '{"' . $property . '":{"kind":"hexagon","robin":"x"}}' => false,
                '{"' . $property . '":""}' => true,
                '{"' . $property . '":"x"}' => false,
            ];
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'inline discriminated union inside an outer union',
                payloads: $payloads,
                // Symfony types the `allOf` form `string|Ochre|Teal` and its serializer builds the class
                // that sorts first, collecting Ochre's missing `crane` — the README.support-matrix row on
                // an object only a member whose class name does not sort first accepts.
                diverging: [
                    GenerationMode::Symfony->value => ['{"egret":{"kind":"circle","robin":"x"}}' => null],
                ],
            ),
        );
    }

    /**
     * A discriminated `oneOf` one branch down an outer `oneOf`, its members OVERLAPPING apart from the
     * tag (`{"kind": "ochre", "fin": "x"}` fits both): the tag routes to one member, and the discriminated
     * branch is ONE match of the outer union. The runtime read the discriminator only at the top, built
     * both members, and refused the object as matching more than one `oneOf` branch — while the same
     * discriminated union on its own (`owl`) was accepted. Symfony and yii3, which judge the member as
     * the decoded array, counted both members the same way.
     */
    public function testANestedDiscriminatedUnionOfOverlappingMembersIsOneMatchOfTheOuterUnion(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $discriminated = [
            'oneOf' => [$ref('Ochrea'), $ref('Teala')],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['ochre' => '#/components/schemas/Ochrea', 'teal' => '#/components/schemas/Teala']],
        ];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Ochrea' => ['type' => 'object', 'properties' => [
                    'kind' => ['type' => 'string'],
                    'fur' => ['type' => 'integer'],
                ]],
                'Teala' => ['type' => 'object', 'required' => ['fin'], 'properties' => [
                    'kind' => ['type' => 'string'],
                    'fin' => ['type' => 'string'],
                ]],
                'Inner' => $discriminated,
                'Umbera' => ['oneOf' => [['type' => 'string', 'maxLength' => 0], $discriminated]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'gecko' => $ref('Umbera'),
                    'egret' => ['allOf' => [$ref('Umbera')]],
                    'owl' => $ref('Inner'),
                ]],
            ]],
        ];

        $payloads = [];
        foreach (['gecko', 'egret', 'owl'] as $property) {
            $payloads += [
                '{"' . $property . '":{"kind":"ochre","fin":"x"}}' => true,
                '{"' . $property . '":{"kind":"teal","fin":"x"}}' => true,
                '{"' . $property . '":{"kind":"ochre","fur":1}}' => true,
                '{"' . $property . '":{"fur":1}}' => false,
                '{"' . $property . '":{"kind":"teal","fur":1}}' => false,
            ];
        }
        $payloads += ['{"gecko":""}' => true, '{"gecko":"x"}' => false];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'nested discriminated union of overlapping members',
                payloads: $payloads,
                // Symfony types the `allOf` form `string|Ochrea|Teala` and its serializer builds the class
                // that sorts first, Ochrea, for a Teala tag — the README.support-matrix row on an object
                // only a member whose class name does not sort first accepts.
                diverging: [
                    GenerationMode::Symfony->value => ['{"egret":{"kind":"teal","fin":"x"}}' => null],
                ],
            ),
        );
    }

    /**
     * A union branch (or a conditional) that adds a rule to a property of a NESTED built DTO —
     * `oneOf: [{properties: {walrus: {properties: {crane: {minimum: 5}}}}}]` beside `allOf: [$ref Coral]`,
     * `walrus` a built Fox. The runtime kept the branch's rules at the union level, but one level down
     * stripped `crane`'s as "owned by the DTO" — and Fox never heard of them: `{"walrus": {"crane": 1},
     * "bee": 1}` matched the branch and was accepted.
     */
    public function testABranchRuleOnANestedDtoPropertyIsChecked(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $craneAtLeastFive = ['properties' => ['walrus' => ['properties' => ['crane' => ['minimum' => 5]]]]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Coral' => ['type' => 'object', 'properties' => ['walrus' => $ref('Fox'), 'bee' => ['type' => 'integer']]],
                'Fox' => ['type' => 'object', 'properties' => ['crane' => ['type' => 'integer'], 'deer' => $ref('Hen')]],
                'Hen' => ['type' => 'object', 'properties' => ['emu' => ['type' => 'integer']]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'gecko' => ['allOf' => [$ref('Coral')], 'oneOf' => [$craneAtLeastFive, ['properties' => ['bee' => ['type' => 'string']]]]],
                    'egret' => ['allOf' => [$ref('Coral')], 'oneOf' => [$craneAtLeastFive, ['properties' => ['bee' => ['minimum' => 5]]]]],
                    'owl' => ['allOf' => [$ref('Coral')], 'anyOf' => [$craneAtLeastFive, ['properties' => ['bee' => ['minimum' => 5]]]]],
                    'heron' => ['allOf' => [$ref('Coral')], 'if' => ['required' => ['bee']], 'then' => $craneAtLeastFive],
                    'kite' => ['allOf' => [$ref('Coral')], 'anyOf' => [['properties' => ['walrus' => ['properties' => ['deer' => ['properties' => ['emu' => ['minimum' => 5]]]]]]]]],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'branch rule on a nested dto property',
                payloads: [
                    '{"gecko":{"walrus":{"crane":1},"bee":1}}' => false,
                    '{"gecko":{"walrus":{"crane":5},"bee":1}}' => true,
                    '{"gecko":{"bee":1}}' => true,
                    '{"egret":{"walrus":{"crane":1},"bee":1}}' => false,
                    '{"egret":{"walrus":{"crane":5},"bee":1}}' => true,
                    '{"egret":{"walrus":{"crane":1},"bee":5}}' => true,
                    '{"egret":{"walrus":{"crane":5},"bee":5}}' => false,
                    '{"owl":{"walrus":{"crane":1},"bee":1}}' => false,
                    '{"owl":{"walrus":{"crane":5},"bee":5}}' => true,
                    '{"owl":{"walrus":{"crane":1},"bee":7}}' => true,
                    '{"heron":{"walrus":{"crane":1},"bee":1}}' => false,
                    '{"heron":{"walrus":{"crane":1}}}' => true,
                    '{"heron":{"walrus":{"crane":6},"bee":1}}' => true,
                    '{"kite":{"walrus":{"deer":{"emu":1}}}}' => false,
                    '{"kite":{"walrus":{"deer":{"emu":5}}}}' => true,
                ],
            ),
        );
    }

    /**
     * A component built as `allOf: [$ref Circle]` is bound to every object-wide keyword of Circle —
     * its `not`, `anyOf`, `if`/`then`, `minProperties`, `dependentRequired` — and so is a class built
     * from THAT one (`Pyramid allOf $ref Square`). Laravel, laravel-data and symfony
     * flatten such a class and carried none of them: `{"yak": {"size": 7}}` passed Square while `fox`,
     * holding Circle itself, refused it. An inline `{allOf: [$ref Circle]}` property already answered
     * right (`inl`).
     */
    public function testObjectKeywordsOfAnAllOfParentBindTheComponentBuiltFromIt(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $size = ['size' => ['type' => 'integer']];
        $sizeAndHue = [...$size, 'hue' => ['type' => 'string']];
        $child = static fn(string $parent): array => ['allOf' => [$ref($parent)], 'properties' => ['side' => ['type' => 'integer']]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => ['type' => 'object', 'properties' => $size, 'not' => ['properties' => ['size' => ['minimum' => 5]], 'required' => ['size']]],
                'Oval' => ['type' => 'object', 'properties' => $size, 'anyOf' => [['properties' => ['size' => ['maximum' => 3]]], ['required' => ['tag']]]],
                'Cone' => ['type' => 'object', 'properties' => $size, 'if' => ['required' => ['size']], 'then' => ['properties' => ['size' => ['maximum' => 3]]]],
                'Plum' => ['type' => 'object', 'properties' => $sizeAndHue, 'minProperties' => 2],
                'Pear' => ['type' => 'object', 'properties' => $sizeAndHue, 'dependentRequired' => ['size' => ['hue']]],
                'Square' => $child('Circle'),
                'Lone' => ['allOf' => [$ref('Circle')]],
                'Pyramid' => ['allOf' => [$ref('Square')], 'properties' => ['tip' => ['type' => 'integer']]],
                'Kite' => $child('Oval'),
                'Bell' => $child('Cone'),
                'Sloe' => $child('Plum'),
                'Quince' => $child('Pear'),
                'Probe' => ['type' => 'object', 'properties' => [
                    'yak' => $ref('Square'),
                    'elk' => $ref('Lone'),
                    'ant' => $ref('Pyramid'),
                    'kite' => $ref('Kite'),
                    'bell' => $ref('Bell'),
                    'top' => $ref('Sloe'),
                    'mid' => $ref('Quince'),
                    // Controls: the parent held directly, and an inline property built from it.
                    'fox' => $ref('Circle'),
                    'inl' => ['allOf' => [$ref('Circle')], 'properties' => ['side' => ['type' => 'integer']]],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'object keywords of an allOf parent',
                payloads: [
                    '{"yak":{"size":7}}' => false,
                    '{"yak":{"size":1,"side":9}}' => true,
                    '{"elk":{"size":7}}' => false,
                    '{"elk":{"size":1}}' => true,
                    '{"ant":{"size":7}}' => false,
                    '{"ant":{"size":1,"tip":2}}' => true,
                    '{"kite":{"size":7}}' => false,
                    '{"kite":{"size":2}}' => true,
                    '{"bell":{"size":7}}' => false,
                    '{"bell":{"size":2}}' => true,
                    '{"top":{"size":1}}' => false,
                    '{"top":{"size":1,"hue":"red"}}' => true,
                    '{"mid":{"size":1}}' => false,
                    '{"mid":{"size":1,"hue":"red"}}' => true,
                    '{"fox":{"size":7}}' => false,
                    '{"fox":{"size":1}}' => true,
                    '{"inl":{"size":7}}' => false,
                    '{"inl":{"size":1}}' => true,
                ],
            ),
        );
    }

    /**
     * An object with `properties` of its own whose `anyOf` / `oneOf` arms carry no `type` and no `$ref`
     * and only narrow a property or name a requirement (`{properties: {size: {maximum: 3}}}`,
     * `{required: [tag]}`) is ONE object, the arms a check on it — as requirement-only arms (Ring)
     * already were. Read as a union, Oval became an interface of one arm class: runtime refused
     * `{"size": 2}` as "Unsupported type: Oval", laravel threw "a union with no discriminator",
     * laravel-data a `TypeError`, and a class built from `allOf: [$ref Oval]` (Kite, Kited) lost the
     * `anyOf` in runtime and accepted `{"size": 7}`. A key only an arm names (`tag`) is kept on hydration,
     * so the arm that requires it can see it. Arms with a real `type: object` stay a union of classes.
     */
    public function testAnObjectBesideAnAnyOfOfPropertyFragmentsIsOneClass(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $size = ['size' => ['type' => 'integer']];
        $oval = ['type' => 'object', 'properties' => $size, 'anyOf' => [['properties' => ['size' => ['maximum' => 3]]], ['required' => ['tag']]]];
        $child = static fn(string $parent): array => ['allOf' => [$ref($parent)], 'properties' => ['side' => ['type' => 'integer']]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Oval' => $oval,
                'Disc' => ['type' => 'object', 'properties' => $size, 'oneOf' => [['properties' => ['size' => ['maximum' => 3]]], ['properties' => ['size' => ['minimum' => 9]]]]],
                'Vane' => ['type' => 'object', 'properties' => $size, 'anyOf' => [['properties' => ['size' => ['maximum' => 3]]], ['properties' => ['tag' => ['type' => 'string']]]]],
                'Ring' => ['type' => 'object', 'properties' => $size, 'anyOf' => [['required' => ['size']], ['required' => ['tag']]]],
                'Bare' => ['anyOf' => [['properties' => ['size' => ['maximum' => 3]]], ['required' => ['tag']]]],
                'Lid' => [
                    'type' => 'object',
                    'required' => ['kind'],
                    'additionalProperties' => false,
                    'properties' => ['kind' => ['type' => 'string'], 'size' => ['type' => 'integer']],
                    'oneOf' => [
                        ['properties' => ['kind' => ['enum' => ['tall']]], 'required' => ['size']],
                        ['properties' => ['kind' => ['enum' => ['flat']]]],
                    ],
                ],
                'Kite' => $child('Oval'),
                'Kited' => $child('Disc'),
                'Kiter' => $child('Ring'),
                'Probe' => ['type' => 'object', 'properties' => [
                    'fox' => $ref('Oval'),
                    'disc' => $ref('Disc'),
                    'vane' => $ref('Vane'),
                    'kite' => $ref('Kite'),
                    'kited' => $ref('Kited'),
                    'lid' => $ref('Lid'),
                    'inl' => $oval,
                    'ainl' => $child('Oval'),
                    // Controls that already worked: requirement-only arms, arms with no properties beside
                    // them, and a class built from the former.
                    'ring' => $ref('Ring'),
                    'bare' => $ref('Bare'),
                    'kiter' => $ref('Kiter'),
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'object beside anyOf of property fragments',
                payloads: [
                    '{"fox":{"size":2}}' => true,
                    '{"fox":{}}' => true,
                    '{"fox":{"size":7,"tag":1}}' => true,
                    '{"fox":{"size":7}}' => false,
                    '{"fox":{"size":"x"}}' => false,
                    '{"disc":{"size":2}}' => true,
                    '{"disc":{"size":10}}' => true,
                    '{"disc":{"size":5}}' => false,
                    '{"disc":{}}' => false,
                    '{"vane":{"size":7,"tag":"a"}}' => true,
                    '{"vane":{"size":7,"tag":5}}' => false,
                    '{"vane":{"size":2,"tag":5}}' => true,
                    '{"kite":{"size":2,"side":1}}' => true,
                    '{"kite":{"size":7}}' => false,
                    '{"kite":{"size":7,"tag":1}}' => true,
                    '{"kited":{"size":10}}' => true,
                    '{"kited":{"size":5}}' => false,
                    '{"lid":{"kind":"tall","size":1}}' => true,
                    '{"lid":{"kind":"flat"}}' => true,
                    '{"lid":{"kind":"tall"}}' => false,
                    '{"lid":{"kind":"wide"}}' => false,
                    '{"lid":{"kind":"flat","x":1}}' => false,
                    '{"inl":{"size":2}}' => true,
                    '{"inl":{"size":7}}' => false,
                    '{"ainl":{"size":2}}' => true,
                    '{"ainl":{"size":7}}' => false,
                    '{"ring":{"tag":1}}' => true,
                    '{"ring":{"size":1}}' => true,
                    '{"ring":{}}' => false,
                    '{"bare":{"size":2}}' => true,
                    '{"bare":{"size":7}}' => false,
                    '{"kiter":{"tag":1}}' => true,
                    '{"kiter":{}}' => false,
                ],
                // A boundary (support matrix, `additionalProperties: false` on a DTO-shaped schema): symfony
                // and yii3 fill the typed object first, and the undeclared `x` is gone before any check.
                diverging: [
                    GenerationMode::Symfony->value => ['{"lid":{"kind":"flat","x":1}}' => true],
                    GenerationMode::Yii3->value => ['{"lid":{"kind":"flat","x":1}}' => true],
                ],
            ),
        );
    }

    /**
     * The root class itself built from `allOf: [$ref Fig]` is bound to Fig's `not` as well; so is a
     * class whose `allOf` lists the parent beside an inline branch.
     */
    public function testObjectKeywordsOfAnAllOfParentBindTheRootClass(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Fig' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']], 'not' => ['required' => ['size']]],
                'Date' => ['allOf' => [$ref('Fig'), ['properties' => ['side' => ['type' => 'integer']]]]],
                'Probe' => ['allOf' => [$ref('Fig')], 'properties' => ['low' => $ref('Date')]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'object keywords of an allOf parent at the root',
                payloads: [
                    '{"size":1}' => false,
                    '{}' => true,
                    '{"low":{"size":1}}' => false,
                    '{"low":{"side":1}}' => true,
                ],
            ),
        );
    }

    /**
     * A body that IS a discriminated union — the root class is the union itself. The runtime
     * deserializer reflection-built it: `Cannot instantiate abstract class Probe`, a PHP `Error` for
     * every payload, an unknown tag included. The yii3 hydrator cannot build an interface either
     * ("Class not exist"), so the harness resolves the member the way README.yii3 ("A body that is a
     * union") tells an application to: the tag looked up in `OPENAPI_DISCRIMINATOR_MAPPING`, an
     * unknown one refused. The members extend different parents (`Base`, `Other`). laravel goes
     * through the emitted `ProbeFormRequest`, which reads the tag, and laravel-data through the
     * abstract morph base's own `from()` — both only for a request payload, hence the path.
     */
    public function testABodyThatIsADiscriminatedUnionBuildsTheTaggedMember(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/probe' => ['post' => [
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Probe')]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => [
                'Base' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string']]],
                'Other' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'ear' => ['type' => 'integer']]],
                'Cat' => ['allOf' => [$ref('Base'), ['properties' => ['tail' => ['type' => 'integer']]]]],
                'Dog' => ['allOf' => [$ref('Other'), ['properties' => ['bark' => ['type' => 'integer']]]]],
                'Probe' => [
                    'oneOf' => [$ref('Cat'), $ref('Dog')],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']],
                ],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'a body that is a discriminated union',
                payloads: [
                    '{"kind":"cat","tail":1}' => true,
                    '{"kind":"dog","bark":2}' => true,
                    '{"kind":"cat","tail":"x"}' => false,
                    '{"kind":"cow"}' => false,
                    '{"tail":1}' => false,
                ],
                // Symfony's serializer throws `NotNormalizableValueException` for a missing or unknown
                // tag at the root, which README.symfony's exception listener turns into a 422 — asked
                // below, without those two payloads.
                skippedModes: [GenerationMode::Symfony],
            ),
        );
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'a body that is a discriminated union',
                payloads: [
                    '{"kind":"cat","tail":1}' => true,
                    '{"kind":"dog","bark":2}' => true,
                    '{"kind":"cat","tail":"x"}' => false,
                ],
                skippedModes: [GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData, GenerationMode::Yii3],
            ),
        );
    }

    /**
     * The same for an undiscriminated union of classes, written as an interface: the runtime
     * deserializer refused every payload with "DTO Probe has no constructor". The interface now names
     * its members in `OPENAPI_UNION_CONSTRAINTS`, and the body is matched against them as a property
     * typed by the union is — `oneOf` exactly one, a payload both members take refused. The list
     * entry point builds each item the same way.
     *
     * The laravel modes had no entry point at all: laravel emitted no FormRequest for the interface
     * and laravel-data an empty `interface Shape {}` with no `from()`; written inline in the request
     * body, the union generated no class in any mode. laravel now gets `ShapeFormRequest`, and
     * laravel-data's interface names the members in `OPENAPI_UNION_MEMBERS` for the recipe
     * README.laravel-data gives (`UnionData::from()`), both trying every member and keeping exactly one
     * for `oneOf`, the first for `anyOf`.
     *
     * Symfony's serializer and yii3's hydrator cannot build an interface either — every payload was a
     * 500 (`Could not denormalize object of type "…\Shape"`, `Class "…\Shape" not exist.`), and the
     * interface named its members only in a docblock. It now names them in `OPENAPI_UNION_MEMBERS`, and
     * the payloads here go through the recipe README.symfony and README.yii3 give for it: every member
     * through the serializer and validator (the validating hydrator), exactly one for `oneOf`, the first
     * for `anyOf`. A member of two such unions redeclares the constant, which it would otherwise inherit
     * twice — a fatal error at load.
     */
    public function testABodyThatIsAUnionInterfaceIsMatchedAgainstItsMembers(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Flint' => ['type' => 'object', 'required' => ['edge'], 'properties' => ['edge' => ['type' => 'integer', 'maximum' => 3]]],
                'Slate' => ['type' => 'object', 'required' => ['layer'], 'properties' => ['layer' => ['type' => 'string']]],
                'Probe' => ['oneOf' => [['$ref' => '#/components/schemas/Flint'], ['$ref' => '#/components/schemas/Slate']]],
            ]],
        ];
        $fqcn = $this->generate($spec, 'RootUnionInterface' . $this->namespaceSuffix('root union interface'), GenerationMode::Runtime->value);
        $this->assertTrue(interface_exists($fqcn));

        $verdicts = [];
        foreach (['{"edge":2}', '{"layer":"a"}', '{"edge":9}', '{}', '{"edge":1,"layer":"a"}'] as $json) {
            $verdicts[$json] = $this->runtimeOutcome($fqcn, $json)->verdict;
        }
        $this->assertSame(
            expected: [
                '{"edge":2}' => PayloadVerdict::Accepted,
                '{"layer":"a"}' => PayloadVerdict::Accepted,
                '{"edge":9}' => PayloadVerdict::Refused,
                '{}' => PayloadVerdict::Refused,
                '{"edge":1,"layer":"a"}' => PayloadVerdict::Refused,
            ],
            actual: $verdicts,
        );

        $items = (new DtoDeserializer())->deserializeCollection(
            request: Request::create(
                uri: '/',
                method: 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: '[{"edge":1},{"layer":"b"}]',
            ),
            itemType: $fqcn,
        );
        $this->assertSame(
            expected: [substr($fqcn, 0, -strlen('Probe')) . 'Flint', substr($fqcn, 0, -strlen('Probe')) . 'Slate'],
            actual: array_map(static fn(object $item): string => $item::class, $items),
        );

        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $members = [
            'Circle' => ['type' => 'object', 'required' => ['radius'], 'properties' => ['radius' => ['type' => 'integer']]],
            'Square' => ['type' => 'object', 'required' => ['side'], 'properties' => ['side' => ['type' => 'integer']]],
        ];
        $body = static fn(array $schema): array => ['/probe' => ['post' => [
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]],
            'responses' => ['200' => ['description' => 'ok']],
        ]]];
        $cases = [
            'a body that is a oneOf component of classes' => [
                'keyword' => 'oneOf',
                'className' => 'Probe',
                'paths' => $body($ref('Probe')),
                'schemas' => $members + ['Probe' => ['oneOf' => [$ref('Circle'), $ref('Square')]]],
            ],
            'a body that is an anyOf component of classes' => [
                'keyword' => 'anyOf',
                'className' => 'Probe',
                'paths' => $body($ref('Probe')),
                'schemas' => $members + ['Probe' => ['anyOf' => [$ref('Circle'), $ref('Square')]]],
            ],
            'a body that is an inline anyOf of classes' => [
                'keyword' => 'anyOf',
                'className' => 'ProbePostRequest',
                'paths' => $body(['anyOf' => [$ref('Circle'), $ref('Square')]]),
                'schemas' => $members,
            ],
            'a body that is an inline oneOf of classes' => [
                'keyword' => 'oneOf',
                'className' => 'ProbePostRequest',
                'paths' => $body(['oneOf' => [$ref('Circle'), $ref('Square')]]),
                'schemas' => $members,
            ],
            // The members belong to a second union as well, so each redeclares the member list it would
            // otherwise inherit twice; each interface keeps its own.
            'a body that is a oneOf component of classes another union shares' => [
                'keyword' => 'oneOf',
                'className' => 'Probe',
                'paths' => $body($ref('Probe')),
                'schemas' => $members + [
                    'Probe' => ['oneOf' => [$ref('Circle'), $ref('Square')]],
                    'Figure' => ['anyOf' => [$ref('Circle'), $ref('Square')]],
                ],
            ],
        ];
        foreach ($cases as $key => $case) {
            $spec = [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => $case['paths'],
                'components' => ['schemas' => $case['schemas']],
            ];
            $this->assertSame(
                expected: [],
                actual: $this->payloadTableMisses(
                    spec: $spec,
                    key: $key,
                    payloads: [
                        '{"radius":1}' => true,
                        '{"side":2}' => true,
                        '{}' => false,
                        '{"radius":"x"}' => false,
                        '{"radius":1,"side":2}' => $case['keyword'] === 'anyOf',
                    ],
                    className: $case['className'],
                ),
                message: $key,
            );

            // The member built is the one the payload matched, not the first one tried.
            foreach ([GenerationMode::Symfony, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
                $union = substr($this->generate($spec, $this->namespaceFor($mode, $key), $mode->value), 0, -strlen('Probe')) . $case['className'];
                if ($mode === GenerationMode::LaravelData) {
                    LaravelDataContainer::boot();
                }
                $built = [];
                foreach (['{"radius":1}', '{"side":2}'] as $json) {
                    $dto = $this->payloadOutcome($mode, $union, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->dto;
                    $built[] = $dto === null ? null : substr($dto::class, strrpos($dto::class, '\\') + 1);
                }
                $this->assertSame(expected: ['Circle', 'Square'], actual: $built, message: $key . ' in ' . $mode->value);
            }
        }

        // The inline union makes Circle and Square members of a second interface beside a component
        // union of theirs; inheriting `OPENAPI_UNION_CONSTRAINTS` from both would be a fatal at load, so
        // the members redeclare it and each interface keeps its own — the component still builds.
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => $body(['anyOf' => [$ref('Circle'), $ref('Square')]]),
            'components' => ['schemas' => $members + ['Figure' => ['oneOf' => [$ref('Circle'), $ref('Square')]]]],
        ];
        $prefix = substr($this->generate($spec, 'RootUnionBeside' . $this->namespaceSuffix('union body beside a component union'), GenerationMode::Runtime->value), 0, -strlen('Probe'));
        $verdicts = [];
        foreach (['Figure', 'ProbePostRequest'] as $union) {
            foreach (['{"radius":1}', '{"radius":1,"side":2}'] as $json) {
                $verdicts[$union . ' ' . $json] = $this->runtimeOutcome($prefix . $union, $json)->verdict;
            }
        }
        $this->assertSame(
            expected: [
                'Figure {"radius":1}' => PayloadVerdict::Accepted,
                'Figure {"radius":1,"side":2}' => PayloadVerdict::Refused,
                'ProbePostRequest {"radius":1}' => PayloadVerdict::Accepted,
                'ProbePostRequest {"radius":1,"side":2}' => PayloadVerdict::Accepted,
            ],
            actual: $verdicts,
        );
    }

    /**
     * A union body a mode cannot try member by member — one member is itself a discriminated union —
     * gets no entry point, and says so at generation time instead of leaving a bare interface nothing
     * can build: no FormRequest (laravel), no member list for the deserializer (runtime) or for the
     * README recipe to try (the other framework modes), and the warning names that recipe. The union of
     * plain classes beside it is built by runtime and laravel and named in `OPENAPI_UNION_MEMBERS`
     * elsewhere, so it is not warned about there; symfony is told about it all the same, since `#[MapRequestPayload]` answers
     * every payload with a 500 until the application tries the members itself.
     *
     * A body that is a union of a class and a value (`oneOf: [$ref Circle, {type: string}]`, as a
     * component or inline) is a value alias: no class stands for it in any mode, and generation used to
     * report success with only `Circle` written and no word about the body.
     */
    public function testAUnionBodyWithoutAnEntryPointIsWarnedAbout(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $body = static fn(array $schema): array => ['post' => [
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]],
            'responses' => ['200' => ['description' => 'ok']],
        ]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/probe' => $body($ref('Probe')),
                '/plain' => $body($ref('Plain')),
                '/paint' => $body($ref('Colour')),
                '/pen' => $body(['oneOf' => [$ref('Circle'), ['type' => 'string']]]),
            ],
            'components' => ['schemas' => [
                'Circle' => ['type' => 'object', 'required' => ['radius'], 'properties' => ['radius' => ['type' => 'integer']]],
                'Cat' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string']]],
                'Dog' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string']]],
                'Pet' => [
                    'oneOf' => [$ref('Cat'), $ref('Dog')],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']],
                ],
                'Probe' => ['oneOf' => [$ref('Circle'), $ref('Pet')]],
                'Plain' => ['anyOf' => [$ref('Circle'), $ref('Cat')]],
                'Colour' => ['oneOf' => [$ref('Circle'), ['type' => 'string']]],
            ]],
        ];

        $entryPoints = [
            'runtime' => ['OPENAPI_UNION_CONSTRAINTS', 'DTO', null],
            'symfony' => ['OPENAPI_UNION_MEMBERS', 'payload class', 'README.symfony.md, "A body that is a union without a discriminator"'],
            'laravel' => ['ProbeFormRequest', 'FormRequest', null],
            'laravel-data' => ['OPENAPI_UNION_MEMBERS', 'DTO', 'README.laravel-data.md, "A body that is a union without a discriminator"'],
            'yii3' => ['OPENAPI_UNION_MEMBERS', 'input class', 'README.yii3.md, "A body that is a union"'],
        ];
        foreach ($entryPoints as $mode => [$probeEntryPoint, $valueEntryPoint, $recipe]) {
            $valueUnion = static fn(string $body): string => sprintf(
                'The request body of %s is a union of a class and a value (Circle|string): %s mode generates no %s for it, '
                    . 'so nothing validates or builds the payload%s. Make the body an object schema, or wrap the '
                    . 'value in a property.',
                $body,
                $mode,
                $valueEntryPoint,
                $mode === 'runtime'
                    ? ' — DtoDeserializer::deserializeValue() over the decoded body with the PHP union type checks the member types only'
                    : '',
            );
            $expected = [
                sprintf(
                    'The request body Probe is an undiscriminated union whose members are not all plain classes: %s mode '
                    . 'generates no entry point for it (no %s), so nothing validates or builds the payload%s. '
                    . 'Add a discriminator, or make every member an object schema.',
                    $mode,
                    $probeEntryPoint,
                    $recipe === null ? '' : ' — the recipe (' . $recipe . ') has no members to try',
                ),
                $valueUnion('POST /paint (Colour)'),
                $valueUnion('POST /pen'),
            ];
            if ($mode === 'symfony') {
                $expected[] = 'The request body Plain is an undiscriminated union: the Symfony serializer cannot build the '
                    . 'interface, so #[MapRequestPayload] answers every payload with a 500. Try the members in '
                    . 'Plain::OPENAPI_UNION_MEMBERS yourself (' . $recipe . '), or add a discriminator.';
            }
            $command = new GenerateDtoCommand();
            $command->generateFromArray($spec, $this->outputDirectory . '/UnionBodyWarning' . ucfirst(str_replace('-', '', $mode)), 'UnionBodyWarning', $mode);
            $actual = array_values(array_filter(
                array: $command->getGenerationWarnings(),
                callback: static fn(string $warning): bool => str_contains($warning, 'The request body'),
            ));
            sort($expected);
            sort($actual);
            $this->assertSame(expected: $expected, actual: $actual, message: $mode);
        }

        // What the warning says of runtime holds: the deserializer has no member list to build Probe from.
        $prefix = substr($this->generate($spec, 'UnionBodyWarningProbe' . $this->namespaceSuffix('union body warning probe'), GenerationMode::Runtime->value), 0, -strlen('Probe'));
        $this->assertNotSame(expected: PayloadVerdict::Accepted, actual: $this->runtimeOutcome($prefix . 'Probe', '{"radius":1}')->verdict);
        $this->assertSame(expected: PayloadVerdict::Accepted, actual: $this->runtimeOutcome($prefix . 'Plain', '{"radius":1}')->verdict);
    }

    /**
     * A `$ref` to an ARRAY ALIAS component whose unbuilt positions hold a union component — the tuple
     * tail of `prefixItems` + `items: $ref Shape`, the inner list of `items: {type: array, items: $ref
     * Shape}` — is checked as the same shape written inline (`inl`). Symfony looked for the union only
     * in the literal `items`/`prefixItems` of the property, found a bare `$ref` there, never wrote the
     * union out, and the scrubber then dropped the reference: any item passed, `5` and `{}` included.
     */
    public function testAnArrayAliasHoldingAUnionInAnUnbuiltPositionChecksIt(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'inl' => ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => $ref('Shape')],
                    'viaref' => $ref('Pack'),
                    'list' => $ref('Stack'),
                    'tlist' => ['type' => 'array', 'items' => $ref('Stack')],
                    'undisc' => $ref('Bundle'),
                ]],
                'Circle' => [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => ['kind' => ['type' => 'string'], 'radius' => ['type' => 'integer', 'multipleOf' => 2]],
                ],
                'Square' => [
                    'type' => 'object',
                    'required' => ['kind', 'side'],
                    'properties' => ['kind' => ['type' => 'string'], 'side' => ['type' => 'integer']],
                ],
                'Shape' => [
                    'oneOf' => [$ref('Circle'), $ref('Square')],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                        'circle' => '#/components/schemas/Circle',
                        'square' => '#/components/schemas/Square',
                    ]],
                ],
                'Figure' => ['oneOf' => [$ref('Circle'), $ref('Square')]],
                'Pack' => ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => $ref('Shape')],
                'Stack' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ref('Shape')]],
                'Bundle' => ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => $ref('Figure')],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'array alias holding a union unbuilt',
                payloads: [
                    '{"inl":["x",5]}' => false,
                    '{"inl":["x",{"kind":"circle","radius":3}]}' => false,
                    '{"inl":["x",{"kind":"circle","radius":2}]}' => true,
                    '{"viaref":["x",5]}' => false,
                    '{"viaref":["x",{}]}' => false,
                    '{"viaref":["x",{"kind":"circle","radius":3}]}' => false,
                    '{"viaref":["x",{"kind":"circle","radius":2}]}' => true,
                    '{"viaref":["x",{"kind":"square","side":1}]}' => true,
                    '{"list":[[5]]}' => false,
                    '{"list":[[{"kind":"circle","radius":3}]]}' => false,
                    '{"list":[[{"kind":"square","side":1}]]}' => true,
                    '{"tlist":[[[5]]]}' => false,
                    '{"tlist":[[[{"kind":"square","side":1}]]]}' => true,
                    '{"undisc":["x",5]}' => false,
                    '{"undisc":["x",{"kind":"circle","radius":2}]}' => true,
                ],
            ),
        );
    }

    /**
     * Keywords written BESIDE `allOf: [$ref Coral]` on a property held as the built Coral are the use
     * site's, not Coral's: `required`, `minProperties`, `dependentRequired`, `properties` narrowing a
     * key, `oneOf`, `anyOf`, `if`/`then`, `not`. Symfony and yii3 skipped the value as "a nested DTO
     * that checks itself" whenever Coral carried an interpreter of its own (always in yii3; in symfony
     * once Coral holds another `$ref`), so `{"owl": {}}` passed `required: [bee]`. Judged now against
     * Coral's payload view. `Shell` has no nested reference — the shape that kept symfony right.
     *
     * A `properties` narrowing beside the reference was stripped in runtime as "owned by the DTO" —
     * `lark`'s bound, `finch`'s undeclared `zeta` — and only Coral's own rules are now; an `enum` there
     * was dropped in every mode as if it had moved into a PHP enum (`wren`); and laravel dropped a
     * `required` list beside `properties` as the nested class's own (`moth`).
     */
    public function testUseSiteKeywordsBesideAnAllOfReferenceAreChecked(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $coral = static fn(array $beside): array => ['allOf' => [$ref('Coral')], ...$beside];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Fox' => ['type' => 'object', 'properties' => ['crane' => ['type' => 'integer']]],
                'Coral' => ['type' => 'object', 'properties' => ['bee' => ['type' => 'integer'], 'walrus' => $ref('Fox')]],
                'Shell' => ['type' => 'object', 'properties' => ['bee' => ['type' => 'integer']]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'owl' => $coral(['required' => ['bee']]),
                    'heron' => $coral(['minProperties' => 2]),
                    'kite' => $coral(['dependentRequired' => ['bee' => ['walrus']]]),
                    'lark' => $coral(['properties' => ['bee' => ['minimum' => 9]]]),
                    'wren' => $coral(['properties' => ['bee' => ['enum' => [3]]]]),
                    'finch' => $coral(['properties' => ['zeta' => ['minimum' => 9]]]),
                    'moth' => $coral(['properties' => ['bee' => ['minimum' => 9]], 'required' => ['bee']]),
                    'ibis' => $coral(['anyOf' => [['properties' => ['bee' => ['maximum' => 1]]], ['properties' => ['bee' => ['minimum' => 9]]]]]),
                    'plover' => $coral(['if' => ['required' => ['bee']], 'then' => ['properties' => ['bee' => ['minimum' => 9]]]]),
                    'robin' => $coral(['not' => ['required' => ['bee']]]),
                    'egret' => $coral(['oneOf' => [['properties' => ['bee' => ['maximum' => 3]]], ['properties' => ['bee' => ['minimum' => 2]]]]]),
                    'tern' => ['allOf' => [$ref('Shell')], 'oneOf' => [['properties' => ['bee' => ['maximum' => 3]]], ['properties' => ['bee' => ['minimum' => 2]]]]],
                    'swan' => ['allOf' => [$ref('Shell')], 'required' => ['bee']],
                    // Controls: the same keywords on an inline object, and beside a bare `$ref`.
                    'lynx' => ['type' => 'object', 'properties' => ['bee' => ['type' => 'integer']], 'required' => ['bee'], 'minProperties' => 1],
                    'mole' => [...$ref('Coral'), 'oneOf' => [['properties' => ['bee' => ['maximum' => 3]]], ['properties' => ['bee' => ['minimum' => 2]]]]],
                    'toad' => [...$ref('Coral'), 'properties' => ['bee' => ['minimum' => 9]]],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'use-site keywords beside an allOf reference',
                payloads: [
                    '{"owl":{}}' => false,
                    '{"owl":{"bee":1}}' => true,
                    '{"heron":{"bee":1}}' => false,
                    '{"heron":{"bee":1,"walrus":{}}}' => true,
                    '{"kite":{"bee":1}}' => false,
                    '{"kite":{"bee":1,"walrus":{"crane":2}}}' => true,
                    '{"kite":{}}' => true,
                    '{"lark":{"bee":1}}' => false,
                    '{"lark":{"bee":9}}' => true,
                    '{"wren":{"bee":1}}' => false,
                    '{"wren":{"bee":3}}' => true,
                    '{"finch":{"zeta":1}}' => false,
                    '{"finch":{"zeta":10}}' => true,
                    '{"finch":{"bee":1}}' => true,
                    '{"moth":{}}' => false,
                    '{"moth":{"bee":1}}' => false,
                    '{"moth":{"bee":9}}' => true,
                    '{"ibis":{"bee":5}}' => false,
                    '{"ibis":{"bee":9}}' => true,
                    '{"plover":{"bee":5}}' => false,
                    '{"plover":{"bee":9}}' => true,
                    '{"plover":{}}' => true,
                    '{"robin":{"bee":5}}' => false,
                    '{"robin":{}}' => true,
                    '{"egret":{"bee":2}}' => false,
                    '{"egret":{"bee":7}}' => true,
                    '{"tern":{"bee":2}}' => false,
                    '{"tern":{"bee":1}}' => true,
                    '{"swan":{}}' => false,
                    '{"swan":{"bee":1}}' => true,
                    '{"lynx":{}}' => false,
                    '{"lynx":{"bee":1}}' => true,
                    '{"mole":{"bee":2}}' => false,
                    '{"mole":{"bee":7}}' => true,
                    '{"toad":{"bee":1}}' => false,
                    '{"toad":{"bee":9}}' => true,
                ],
                // A framework boundary, README.support-matrix: the Symfony serializer and the yii3
                // hydrator build Coral without the key it does not declare, so `finch`'s `zeta` is gone
                // before any generated check runs.
                diverging: [
                    GenerationMode::Symfony->value => ['{"finch":{"zeta":1}}' => true],
                    GenerationMode::Yii3->value => ['{"finch":{"zeta":1}}' => true],
                ],
            ),
        );
    }

    /**
     * A morph member whose tag is UNTYPED (`kind: {}`) and not required: laravel-data typed its
     * constructor parameter with the base's `string|Optional` and kept the `null` default its own
     * `mixed` had — a deprecation ("implicitly marking parameter as nullable") every time the class
     * loaded, and `new Pebble(radius: 3)` a TypeError in the base constructor. The default is now the
     * base's `new Optional()`, as for a tag typed `string`.
     */
    public function testAnUntypedOptionalMorphTagDefaultsToOptional(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Pebble' => ['type' => 'object', 'properties' => ['kind' => [], 'radius' => ['type' => 'integer']]],
                'Square' => ['type' => 'object', 'required' => ['kind', 'side'], 'properties' => [
                    'kind' => ['type' => 'string'],
                    'side' => ['type' => 'integer'],
                ]],
                'Flat' => [
                    'oneOf' => [$ref('Pebble'), $ref('Square')],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['round' => '#/components/schemas/Pebble', 'boxy' => '#/components/schemas/Square']],
                ],
                'Probe' => ['type' => 'object', 'properties' => ['owl' => $ref('Flat'), 'lark' => ['type' => 'array', 'items' => $ref('Flat')]]],
            ]],
        ];
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);
        try {
            $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::LaravelData, 'untyped morph tag'), GenerationMode::LaravelData->value);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $deprecations);

        $pebbleClass = substr($fqcn, 0, -strlen('Probe')) . 'Pebble';
        $pebble = new $pebbleClass(radius: 3);
        $this->assertInstanceOf(Optional::class, $pebble->kind);

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'untyped morph tag',
                payloads: [
                    '{"owl":{"kind":"round","radius":3}}' => true,
                    '{"owl":{"radius":3}}' => false,
                    '{"lark":[{"kind":"round"},{"kind":"boxy","side":1}]}' => true,
                    '{"lark":[{"radius":3}]}' => false,
                ],
            ),
        );
    }

    /**
     * A document pattern the regex engine gives up on. `preg_match()` returns false once a subject
     * exhausts the backtrack limit or the JIT stack, and every place that read false as "did not
     * match" opened a door: a `patternProperties` key slipped past its schema, `not: {pattern}` and
     * `if: {pattern}` flipped, and a pattern run over ten thousand items held a worker for twenty
     * seconds. The attack must be refused, and quickly — the clock starts after a warm-up run, so it
     * measures the request rather than the generator.
     *
     * The neighbours in the provider are ordinary mismatches of the same shapes: they were refused
     * before and must stay refused, for the same reason.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('regexEngineLimitProvider')]
    public function testAPatternTheEngineGivesUpOnRefusesQuickly(array $propertySchema, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $key = 'regex engine limit ' . md5((string)json_encode([$propertySchema, $validJson, $invalidJson]));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false, 'quick' => true],
            observe: fn(GenerationMode $mode): array => $this->timedVerdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * The same attack spread over a long list: one engine failure must end the walk, and a list over
     * its `maxItems` must not be walked at all.
     *
     * Every spelling of "a pattern on each member" is listed — items, items of items, map values, the
     * properties of inline and of `$ref` items — because the Laravel modes reach each of them through a
     * different wildcard path (`f.*`, `f.*.*`, `f.*.name`). A native `regex:` rule on such a path is
     * applied by Laravel to every member with no way for one member to stop the others, so those
     * patterns belong to the interpreter there, whose walk stops at the first engine failure. The
     * attack on a list of OBJECTS is in the next test, which says why it is not asked of every mode.
     *
     * @param array<string, mixed> $spec
     */
    #[DataProvider('regexEngineLimitOverManyItemsProvider')]
    public function testAPatternTheEngineGivesUpOnStopsTheListWalk(array $spec, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $key = 'regex engine limit over items ' . md5((string)json_encode([$spec, $validJson, $invalidJson]));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false, 'quick' => true],
            observe: fn(GenerationMode $mode): array => $this->timedVerdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * The attack on a list of objects. In the Laravel modes the member's `pattern` is folded into the
     * interpreter of the class that owns the list, so one engine failure ends the walk; runtime
     * hydrates every member as a DTO of its own, and stops at the first member whose refusal says the
     * engine gave up (`tests/Runtime/HostileRequestTest` measures it at ten thousand members and depth).
     *
     * Not Symfony and yii3: there the walk is the framework's own cascade — `#[Assert\Valid]`, yii3's
     * nested validation — which validates every member regardless, so the same request still costs a
     * backtrack limit per member (measured: ~19 s for ten thousand members). Generating code that
     * steps outside the framework for it is not on the table; the README documents the limitation.
     *
     * Three thousand members: enough that a per-member burn (~2 ms each) blows the budget, few enough
     * that Laravel's own cost of expanding `f.*.name` stays well inside it.
     *
     * @param array<string, mixed> $spec
     */
    #[DataProvider('regexEngineLimitOverManyObjectsProvider')]
    public function testAPatternTheEngineGivesUpOnStopsTheWalkOverObjects(array $spec, string $validJson, string $invalidJson): void
    {
        $key = 'regex engine limit over objects ' . md5((string)json_encode([$spec, $validJson, $invalidJson]));

        foreach ([GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false, 'quick' => true],
                actual: $this->timedVerdict(
                    mode: $mode,
                    spec: $spec,
                    key: $key,
                    validJson: $validJson,
                    invalidJson: $invalidJson,
                ),
                message: $mode->value,
            );
        }
    }

    /**
     * An `anyOf` whose pattern branch the engine gives up on, beside a branch that would match. The
     * runtime validator dropped the "gave up" error as soon as the sibling matched, so nothing told the
     * list walk to stop, and every item paid the whole backtrack limit again (~14 s for four thousand
     * items) for a request that was then accepted — while the interpreter modes refused it at the
     * first item.
     *
     * The verdict is the one `oneOf`, `not`, `if` and `contains` already give: a branch that was run
     * and could not be finished has no answer, and the value is refused rather than waved through on
     * the strength of a sibling. That is the only reading under which the walk can stop at the first
     * item without accepting the items after it unchecked. A branch that matches EARLIER ends the
     * `anyOf` before the pattern runs at all — the neighbour pins that this costs nothing and passes.
     *
     * @param array<string, mixed> $propertySchema
     * @param array{valid: bool, invalid: bool, quick: bool} $expected
     */
    #[DataProvider('anyOfBranchTheEngineGivesUpOnProvider')]
    public function testAnAnyOfBranchTheEngineGivesUpOnRefusesQuickly(
        array $propertySchema,
        string $validJson,
        string $invalidJson,
        array $expected,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $key = 'anyOf regex engine limit ' . md5((string)json_encode([$propertySchema, $validJson, $invalidJson]));

        $this->assertEveryModeYields(
            expected: $expected,
            observe: fn(GenerationMode $mode): array => $this->timedVerdict(
                mode: $mode,
                spec: self::probeSpec($propertySchema),
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * Whether the regex engine gave up was read from the error MESSAGE, and a message carries the
     * member names the request chose: a map key spelling the phrase made an ordinary pattern mismatch
     * look like a give-up, and the anyOf stopped before the sibling that matched. The signal is now
     * carried beside the message, so no request text can forge it.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('gaveUpPhraseInTheRequestProvider')]
    public function testAMemberNamedLikeTheGiveUpIsAnOrdinaryMismatch(array $propertySchema, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $key = 'gave up phrase ' . md5((string)json_encode([$propertySchema, $validJson, $invalidJson]));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: self::probeSpec($propertySchema),
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * An anyOf branch that is an inline enum was kept in the constraints as `{type: string}` — its
     * enum moved into the generated PHP enum — so it matched every string. Only the members match it
     * now; the same enum behind a `$ref` already behaved.
     *
     * @param array<string, mixed> $spec
     */
    #[DataProvider('inlineEnumAnyOfBranchProvider')]
    public function testAnInlineEnumAnyOfBranchMatchesOnlyItsMembers(array $spec, string $validJson, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $key = 'inline enum anyOf branch ' . md5((string)json_encode([$spec, $validJson, $invalidJson]));

        $this->assertEveryModeYields(
            expected: ['valid' => true, 'invalid' => false],
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: $spec,
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * A pattern that is valid ECMA-262 but that PCRE cannot COMPILE — an unbounded lookbehind. That is a
     * property of the document, not of the value, and it keeps the meaning it had before the engine's
     * run-time failures were made to refuse: a failed branch under `anyOf` / `oneOf`, a schema that did
     * not match under `not` and `if`. 2.15.129 swept it in with the engine giving up, so a sibling branch
     * that plainly matched no longer saved the value, and the interpreter modes and runtime disagreed on
     * `anyOf`. A plain `pattern` that cannot compile refuses every value, before and after.
     *
     * @param array<string, mixed> $propertySchema
     * @param array{valid: bool, invalid: bool} $expected
     */
    #[DataProvider('uncompilablePatternProvider')]
    public function testAPatternPcreCannotCompileIsAFailedBranchNotARefusal(
        array $propertySchema,
        string $validJson,
        string $invalidJson,
        array $expected,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $key = 'uncompilable pattern ' . md5((string)json_encode([$propertySchema, $validJson, $invalidJson]));

        $this->assertEveryModeYields(
            expected: $expected,
            observe: fn(GenerationMode $mode): array => $this->verdict(
                mode: $mode,
                spec: self::probeSpec($propertySchema),
                key: $key,
                validJson: $validJson,
                invalidJson: $invalidJson,
            ),
            context: $key,
        );
    }

    /**
     * A nullable union of an enum and a date (`okapi: {anyOf: [{enum: [0]}, {format: date}, {type:
     * null}]}`) refuses an array or an object. yii3 typed it `ProbeOkapi|DateTimeImmutable|null` with no
     * `#[ToString]` in front — that one makes null `""` — so `#[ToDateTime]` left the array as it came and
     * the hydrator built the enum from it: `Cannot instantiate enum`, a 500. Pinned beside it: the same
     * union where it cannot be null, and an integer in the enum's place, which always refused it.
     *
     * @param array<string, mixed> $okapi
     * @param array<string, bool|null> $payloads JSON payload => accepted
     */
    #[DataProvider('nullableEnumBesideDateProvider')]
    public function testANullableEnumBesideADateRefusesAnArray(array $okapi, array $payloads): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['okapi' => $okapi]],
            ]],
        ];
        $key = 'nullable enum beside date ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads),
        );
    }

    /**
     * A member of a discriminated union is a class of its own too: `wolf: {$ref: Kit}` beside `pet:
     * {$ref: Pet}`, where `Pet` is `oneOf: [Kit, Dog]` on `kind`, takes a Kit with no `kind` — Kit's
     * schema does not require it. laravel-data made the member extend the abstract base, whose `from()`
     * required the tag on every call and whose constructor took it as a plain `string`: a Kit held
     * through an `anyOf` was refused for `kind`, a Kit held through a `$ref` was a TypeError on the
     * `Optional` it was handed, and Kit as the root class refused both a missing and an unlisted tag.
     * Pinned beside it: through `Pet` the tag is still required and still one of the mapping.
     *
     * @param array<string, mixed> $wolf
     */
    #[DataProvider('discriminatedMemberOnItsOwnProvider')]
    public function testADiscriminatedMemberOnItsOwnTakesNoTag(array $wolf): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'pet' => ['$ref' => '#/components/schemas/Pet'],
                    'wolf' => $wolf,
                ]],
                'Pet' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Kit'], ['$ref' => '#/components/schemas/Dog']],
                    'discriminator' => ['propertyName' => 'kind'],
                ],
                'Kit' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'paw' => ['type' => 'string']]],
                'Dog' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'string']]],
            ]],
        ];
        $key = 'discriminated member on its own ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: [
                '{"wolf":{"paw":"x"}}' => true,
                '{"pet":{"kind":"Kit","paw":"p"},"wolf":{"paw":"x"}}' => true,
                '{"wolf":{"kind":"zzz","paw":"x"}}' => true,
                '{"wolf":{"paw":5}}' => false,
                '{"pet":{"kind":"Dog","bark":"b"}}' => true,
                '{"pet":{"kind":"zzz"}}' => false,
                '{"pet":{}}' => false,
            ]),
        );

        // Kit as the root class.
        $misses = [];
        foreach (GenerationMode::cases() as $mode) {
            $kit = str_replace('\Probe', '\Kit', $this->generate($spec, $this->namespaceFor($mode, $key), $mode->value));
            if (!class_exists($kit)) {
                continue;
            }
            /** @var class-string $kit */
            foreach (['{"paw":"x"}' => true, '{"kind":"zzz","paw":"x"}' => true, '{"paw":5}' => false] as $json => $accepted) {
                $outcome = $this->payloadOutcome($mode, $kit, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                $wanted = $accepted ? PayloadVerdict::Accepted : PayloadVerdict::Refused;
                if ($outcome->verdict !== $wanted) {
                    $misses[] = sprintf('%s: Kit %s %s (%s: %s)', $mode->value, $json, $outcome->verdict->value, $outcome->stage, $outcome->detail);
                }
            }
        }
        $this->assertSame(expected: [], actual: $misses);
    }

    /**
     * A property `allOf` of one union and members that only constrain or annotate — `zebu: {allOf:
     * [{anyOf: [<map of strings>, integer]}, {maxProperties: 3}]}` — is that union with the keywords
     * beside it, as `{anyOf: […], maxProperties: 3}` already was. The extra member made the generator
     * merge the `allOf` into a class of no properties: every mode typed the property as that empty
     * class, so an integer was refused as no object, an object broke the union's rules and the
     * sibling's unseen, and what was accepted was written back as `{}`. Pinned beside it: the
     * one-member wrapper and the keyword written beside the union, which always worked.
     *
     * @param array<string, mixed> $zebu
     * @param array<string, bool|null> $payloads JSON payload => accepted
     * @param list<string> $writtenBack payloads the writing modes write back unchanged
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('allOfUnionWithConstraintMembersProvider')]
    public function testAnAllOfOfAUnionAndConstraintMembersIsTheUnion(
        array $zebu,
        array $payloads,
        array $writtenBack,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['zebu' => $zebu]],
                'Scarlet' => [
                    'type' => 'object',
                    'properties' => ['otter' => ['type' => 'string']],
                    'required' => ['otter'],
                ],
            ]],
        ];
        $key = 'allOf union with constraint members ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads, diverging: $diverging),
        );
        foreach ($writtenBack as $json) {
            $written = json_decode($json, true);
            $this->assertEquals(expected: [$written, $written, $written], actual: $this->writtenBackByTheWritingModes($spec, $key, $json), message: $json);
        }
    }

    /**
     * A component `allOf` with a member that is a union of objects — `Sepia: {allOf: [{$ref: Plum}]}`
     * where Plum is `oneOf: [Cat, Dog]`, with or without an object member beside it — is still that
     * union, every branch built and checked. Runtime rendered `final class Sepia extends Plum`, a class
     * extending an interface, which PHP refuses at load (every request touching it a 500); laravel and
     * laravel-data dropped the union and kept only the sibling's keys, so a payload of no branch or of
     * both was accepted and a branch key was not written back. Pinned beside it: the classic discriminator
     * `allOf: [$ref base, …]` variant and the single-`$ref` child.
     *
     * A branch's key the payload leaves out stays out in laravel-data too: the class holds it untyped,
     * and an untyped optional property is `Optional` when absent since 2.15.168 — it was echoed as `null`.
     *
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool|null> $payloads JSON payload => accepted
     * @param array<string, string|null> $writtenBack payload the writing modes write back unchanged => what
     *     laravel-data writes back instead (null: unchanged too)
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('componentAllOfOfAUnionProvider')]
    public function testAComponentAllOfOfAUnionIsTheUnion(
        array $components,
        array $payloads,
        array $writtenBack,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['lynx' => ['$ref' => '#/components/schemas/Sepia']]]] + $components],
        ];
        $key = 'component allOf of a union ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads, diverging: $diverging),
        );
        foreach ($writtenBack as $json => $byLaravelData) {
            $written = json_decode($json, true);
            $this->assertEquals(
                expected: [$written, $written, $byLaravelData === null ? $written : json_decode($byLaravelData, true)],
                actual: $this->writtenBackByTheWritingModes($spec, $key, $json),
                message: $json,
            );
        }
    }
}
