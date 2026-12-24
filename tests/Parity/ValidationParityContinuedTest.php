<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use BackedEnum;
use DateTimeImmutable;
use Error;
use Illuminate\Http\Request as LaravelRequest;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Spatie\LaravelData\Optional;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;

/**
 * The second half of the validation parity cases: see `ValidationParityTest` for what the suite checks.
 * The providers and helpers live in `ValidationParityCases`.
 */
final class ValidationParityContinuedTest extends TestCase
{
    use ValidationParityCases;

    /**
     * A mapping target of a `oneOf` discriminator base that is itself composed with `allOf` — required
     * keys in an `allOf` member, or `allOf: [$ref Fur, {…}]` — is a member of that base. Runtime left it
     * unlinked and refused its payload: "Discriminator mapping class Kit must extend or implement Hue".
     * Pinned beside it: the plain member next to it.
     *
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool|null> $payloads JSON payload => accepted
     * @param list<string> $writtenBack payloads the writing modes write back unchanged
     */
    #[DataProvider('discriminatorMemberWithAllOfProvider')]
    public function testADiscriminatorMemberComposedWithAllOfIsAMember(array $components, array $payloads, array $writtenBack): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['lynx' => $ref('Hue')]],
                'Hue' => ['oneOf' => [$ref('Kit'), $ref('Dog')], 'discriminator' => ['propertyName' => 'kind']],
                'Dog' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']], 'required' => ['kind']],
            ] + $components],
        ];
        $key = 'discriminator member with allOf ' . md5((string)json_encode($spec));

        $this->assertSame(expected: [], actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads));
        foreach ($writtenBack as $json) {
            $written = json_decode($json, true);
            $this->assertEquals(expected: [$written, $written, $written], actual: $this->writtenBackByTheWritingModes($spec, $key, $json), message: $json);
        }
    }

    /**
     * A union branch that references a pure ALIAS component (`Amber: {$ref: Azure}`) is checked as the
     * component the alias names, as a branch referencing it directly is. Symfony left the branch as
     * "is that class" where the direct reference was written out: the property is `mixed` or
     * `bool|array`, the value stays the decoded array, so an `anyOf` let any object through unjudged
     * and a `oneOf` refused every object as no branch. Pinned beside it: the direct reference.
     *
     * @param array<string, mixed> $components the components besides `Probe`
     * @param array<string, bool|null> $payloads JSON payload => accepted
     */
    #[DataProvider('unionBranchNamingAnAliasProvider')]
    public function testAUnionBranchNamingAnAliasIsCheckedAsTheAliasTarget(string $property, array $components, array $payloads): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [$property => ['$ref' => '#/components/schemas/Union']]],
                ...$components,
            ]],
        ];
        $key = 'union branch naming an alias ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads),
        );
    }

    /**
     * A union COMPONENT whose members are spelled `{allOf: [X]}` (a `$ref`, an inline object, an enum)
     * is a union of X, as the same union written on the property is; and a member that is an object of
     * no properties (`{type: object, required: [yak]}`) is held as the decoded object, as on the
     * property. Runtime wrote an empty class for an all-wrapped union, which accepted anything and
     * dropped the payload, and refused a valid payload of a wrapped member beside a bare one as
     * "Unsupported type"; a property-less member got a class the owner's constraints never named.
     *
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('componentUnionMemberProvider')]
    public function testAComponentUnionIsTheUnionOfItsMembersHoweverSpelled(
        array $components,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['$ref' => '#/components/schemas/Saffron']);
        $spec['openapi'] = '3.0.3';
        $spec['components']['schemas'] += $components;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'component union members ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Generation-core shapes from the third fuzz round: a union whose branches each name a type although
     * one reaches it through a wrapper (a `$ref` with siblings, a one-member `allOf`), a map whose values
     * are a nullable `$ref` union, a nullable `$ref` branch beside a scalar, and a class-level `anyOf`
     * beside the `allOf` that builds the class. Every mode must generate and give the document's answer.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('generationCoreShapeProvider')]
    public function testGenerationCoreShapesValidateInEveryMode(
        string $openApiVersion,
        array $propertySchema,
        array $components,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $spec['openapi'] = $openApiVersion;
        $spec['components']['schemas'] += $components;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'generation core ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Shapes reached through a `$ref`, or built from scalar members, that once broke generation or the
     * request itself: a name collision between the enums of two union members, a class referenced but
     * never written (a 500 on every request in the Laravel modes), a scalar or union component read as a
     * DTO, and `allOf` over a scalar alias inside a union typed as a class. Every mode must generate,
     * never crash, and give each payload the document's answer.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise,
     *     by the README.support-matrix divergence named beside the case; `null` leaves the payload unasserted
     *     where another parity case owns that framework answer
     */
    #[DataProvider('componentShapeProvider')]
    public function testComponentShapesGenerateAndValidateInEveryMode(
        string $openApiVersion,
        array $propertySchema,
        array $components,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $spec['openapi'] = $openApiVersion;
        $spec['components']['schemas'] += $components;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'component shape ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Shapes whose PHP type the generator used to get wrong in every mode at once — an enum name that
     * collided, a scalar alias typed as a class nobody writes, a one-object union rendered as an
     * interface nothing can hydrate, an `allOf`-wrapped scalar branch taken for a DTO, a `$ref` with
     * sibling keywords typed as the bare class, a member extending a final class, a nullable
     * discriminated union that lost its discriminator, an items-less array read as a map and a
     * temporal format lost under `oneOf` → `allOf`. Each case is a whole `components.schemas` map with
     * `Probe` as the root; no payload may crash any mode.
     *
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise,
     *     by the README.support-matrix divergence named beside the case
     */
    #[DataProvider('typeResolutionShapeProvider')]
    public function testTypeResolutionShapesValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'type resolution ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Shapes whose validation constraints the generator used to build wrong: a declared property that
     * extracts to nothing dropped from `properties` (so `additionalProperties` judged it), a union
     * `$ref` branch with sibling keywords that lost its target, a bare `$ref` branch that dropped the
     * whole union, a `$ref` fragment inside `allOf` whose enum was skipped, a branch checked as an
     * instance of a class nothing hydrates, a nullable container whose items went unchecked and an
     * enum dropped below a container nothing hydrates. Each case is a whole `components.schemas` map
     * with `Probe` as the root; no payload may crash any mode.
     *
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, bool|null> $payloads JSON payload => accepted (null: either verdict but a crash)
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise,
     *     by the README.support-matrix divergence named beside the case
     * @param array<int, GenerationMode> $skippedModes modes not run, for the reason named beside the case
     */
    #[DataProvider('constraintExtractionShapeProvider')]
    public function testConstraintExtractionShapesValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
        array $skippedModes = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'constraint extraction ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
                skippedModes: $skippedModes,
            ),
        );
    }

    /**
     * Shapes the runtime validator, the runtime deserializer and the emitted schema interpreter used to
     * read wrong — a raw array taken for any class branch of a union, a union branch the interpreter
     * dropped because it filtered to nothing, `additionalProperties` skipped for keys that look like a
     * list, a JSON list taken for an object branch, a bare `array` map value forced into the map form,
     * a nested union read one level deep and a temporal format lost under `oneOf` → `allOf`. Each case is
     * a whole `components.schemas` map with `Probe` as the root; no payload may crash any mode.
     *
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, bool|null> $payloads JSON payload => accepted (null: either verdict but a crash)
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise,
     *     by the README.support-matrix divergence named beside the case
     */
    #[DataProvider('runtimeAndInterpreterShapeProvider')]
    public function testRuntimeAndInterpreterShapesValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'runtime interpreter ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Runtime: the classes a `oneOf` / `anyOf` property is typed with, when one branch stands for more
     * than one of them — an `anyOf` nested as a branch, a `$ref` to a union component.
     *
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, bool|null> $payloads JSON payload => accepted (null: either verdict but a crash)
     */
    #[DataProvider('runtimeUnionBranchOfSeveralMembersProvider')]
    public function testRuntimeCountsAUnionBranchOfSeveralMembersOnce(string $openApiVersion, array $schemas, array $payloads): void
    {
        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'runtime union group ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                skippedModes: array_values(array_filter(
                    array: GenerationMode::cases(),
                    callback: static fn(GenerationMode $mode): bool => $mode !== GenerationMode::Runtime,
                )),
            ),
        );
    }

    /**
     * The runtime builds the class for a JSON object beside an `array` member, whichever member the
     * union names first, and a free-form object member beside both still takes any object.
     */
    public function testRuntimeBuildsTheClassBesideAnArrayMember(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'fox' => ['anyOf' => [['type' => 'array'], $ref('Lime')]],
                    'gnu' => ['anyOf' => [['type' => 'array'], $ref('Lime'), ['type' => 'object']]],
                ]],
                'Lime' => [
                    'type' => 'object',
                    'required' => ['hue'],
                    'properties' => ['hue' => ['type' => 'string', 'maxLength' => 2]],
                    'additionalProperties' => false,
                ],
            ]],
        ];
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Runtime, 'class beside array'), 'runtime');
        $deserialize = static fn(string $json): object => (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json),
            dtoClass: $fqcn,
        );

        $fox = $deserialize('{"fox":{"hue":"ab"}}');
        $this->assertTrue(method_exists($fox, 'getFox'));
        $this->assertInstanceOf(substr($fqcn, 0, -strlen('Probe')) . 'Lime', $fox->getFox());
        $this->assertSame(['x'], $deserialize('{"fox":["x"]}')->getFox());

        // `{}` and `[]` are one empty PHP array once the `array` member holds them; each goes out as it came.
        foreach (['{"gnu":{"hue":"ab"}}', '{"gnu":{"any":1}}', '{"gnu":[1]}', '{"gnu":{}}', '{"gnu":[]}', '{"fox":[]}'] as $json) {
            $this->assertSame($json, $this->runtimeRoundTrip($spec, 'class beside array', $json));
        }
        $this->assertStringStartsWith('refused', $this->runtimeRoundTrip($spec, 'class beside array', '{"gnu":5}'));
    }

    /**
     * Shapes the symfony and yii3 renderers read wrong while the other modes held: a list beside a
     * generated class built into the class by symfony, two discriminated unions sharing their members,
     * and in yii3 a union class branch held as the decoded array — an `allOf` object or an enum under
     * it left for a class nobody built — a lone `allOf`-wrapped scalar member with no type rule, and the
     * items of a `$ref` to a list component of a discriminated union. Each case is a whole
     * `components.schemas` map with `Probe` as the root.
     *
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, bool|null> $payloads JSON payload => accepted (null: either verdict but a crash)
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise
     * @param list<GenerationMode> $skippedModes modes with a defect of their own on the shape, named beside the case
     */
    #[DataProvider('symfonyAndYii3RendererShapeProvider')]
    public function testSymfonyAndYii3RendererShapesValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
        array $skippedModes = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'symfony yii3 renderer ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
                skippedModes: $skippedModes,
            ),
        );
    }

    /**
     * An object member nested in a union beside an `array` member: laravel took the property for a list
     * and wrote `{"a": 1}` back as `[1]`. Each writing mode writes the value back as it came.
     */
    public function testAnObjectInANestedUnionBesideAListIsWrittenBackKeyed(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => [
                'mole' => ['anyOf' => [
                    ['anyOf' => [['type' => 'object'], ['type' => 'boolean']]],
                    ['type' => 'array', 'items' => ['type' => 'string']],
                ]],
            ]]]],
        ];
        foreach (['{"mole":{"a":1,"b":true}}' => ['mole' => ['a' => 1, 'b' => true]], '{"mole":["x","y"]}' => ['mole' => ['x', 'y']], '{"mole":true}' => ['mole' => true]] as $json => $written) {
            $this->assertEquals(
                expected: [$written, $written, $written],
                actual: $this->writtenBackByTheWritingModes($spec, 'nested union object written back', $json),
                message: $json,
            );
        }
    }

    /**
     * Shapes whose object paths the laravel modes checked against the raw body without asking which
     * branch holds the value: every member of a discriminated union put its `type: object` paths at
     * the union's own path, so a square's list `hue` was refused as the triangle's object; and a list
     * beside an object branch asserted only through `allOf` was taken for the object, its items never
     * checked. Each case is a whole `components.schemas` map with `Probe` as the root.
     *
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, bool|null> $payloads JSON payload => accepted (null: either verdict but a crash)
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise
     */
    #[DataProvider('branchObjectShapeProvider')]
    public function testObjectShapesFollowTheBranchTheValueTakes(array $schemas, array $payloads, array $diverging = []): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'branch object shape ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Symfony keeps a valid JSON list beside a generated class as the list: the class was tried first
     * and took any PHP array, so `["amber"]` became an EMPTY class and the items were lost. A JSON object
     * is still built into the class, and an empty `[]` is too (README.support-matrix, the EMPTY JSON
     * array row).
     */
    public function testSymfonyKeepsAListBesideAGeneratedClass(): void
    {
        $spec = self::probeSpec(['anyOf' => [
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['amber']]],
            ['type' => 'object', 'properties' => ['hyena' => ['type' => 'number']]],
        ]]);
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Symfony, 'list beside class'), 'symfony');
        $held = function (string $json) use ($fqcn): mixed {
            $dto = $this->symfonyOutcome($fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->dto;
            $this->assertIsObject($dto, $json);
            $this->assertTrue(method_exists($dto, 'getF'));

            return $dto->getF();
        };

        $this->assertSame(['amber', 'amber'], $held('{"f":["amber","amber"]}'));
        $built = $held('{"f":{"hyena":2}}');
        $this->assertIsObject($built);
        $this->assertTrue(method_exists($built, 'getHyena'));
        $this->assertEquals(2, $built->getHyena());
        $this->assertIsObject($held('{"f":[]}'));
    }

    /**
     * A scalar for a union of `array` and a generated class is refused by symfony. The property refuses
     * extra attributes while it is read (`testSymfonyKeepsAListBesideAGeneratedClass`), and a
     * symfony/serializer that still casts a scalar to `[0 => value]` for the class member (7.4.10, and
     * every release before the union-member guard of 7.4.23 / 8.1.11) reports that key as an extra
     * attribute once the `array` member failed: an `ExtraAttributesException`, which
     * `#[MapRequestPayload]` answers with a 500 rather than a 422 (README.support-matrix).
     */
    public function testSymfonyRefusesAScalarBesideAListAndAClass(): void
    {
        $spec = self::probeSpec(['anyOf' => [
            ['type' => 'array', 'items' => ['type' => 'integer']],
            ['type' => 'object', 'properties' => ['hyena' => ['type' => 'number']]],
        ]]);
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Symfony, 'scalar beside list and class'), 'symfony');

        foreach (['{"f":5}', '{"f":"x"}', '{"f":true}'] as $json) {
            $outcome = $this->symfonyOutcome($fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $json . ': ' . $outcome->detail);
            if (!self::symfonySerializerGuardsUnionMembers()) {
                $this->assertInstanceOf(ExtraAttributesException::class, $outcome->throwable, $json);
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('twoObjectsBesideAListCases')]
    public function testAUnionOfTwoObjectsBesideAListLoadsAndJudgesEveryMember(
        GenerationMode $mode,
        string $key,
        array $schema,
        string $validJson,
        string $invalidJson,
    ): void {
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, self::probeSpec($schema), 'two-objects-beside-a-list-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('dateBesideTwoScalarKindsCases')]
    public function testADateBesideTwoNonStringScalarKindsHoldsEveryValueItsSchemaAccepts(
        GenerationMode $mode,
        string $key,
        array $schema,
        string $validJson,
        string $invalidJson,
    ): void {
        $this->assertSame(
            expected: ['valid' => true, 'invalid' => false],
            actual: $this->verdict($mode, self::probeSpec($schema), 'date-beside-two-scalars-' . $key, $validJson, $invalidJson),
            message: $mode->value . ': ' . $key,
        );
    }

    /**
     * Yii3 holds the boolean or the fraction beside a date and a second non-string scalar as sent: no
     * `#[ToString]` ahead of `#[ToDateTime]` there, as the cast cannot turn its `"1"` or `"2.5"` back
     * while `int` is declared. `true` became 1 and `2.5` became 2.
     */
    public function testYii3HoldsABooleanOrAFractionBesideADateAndAnotherScalarAsSent(): void
    {
        $date = ['type' => 'string', 'format' => 'date'];
        $held = function (array $propertySchema, string $key, mixed $value): mixed {
            $fqcn = $this->generate(self::probeSpec($propertySchema), $this->namespaceFor(GenerationMode::Yii3, $key), 'yii3');
            $input = (new Yii3Container())->hydrateValidatedInput(class: $fqcn, payload: ['f' => $value]);
            $this->assertTrue(method_exists($input, 'getF'));
            $this->assertTrue($input->getValidationResult()->isValid(), $key);

            return $input->getF();
        };

        $shade = ['anyOf' => [$date, ['type' => 'boolean'], ['type' => 'integer', 'maximum' => -1]]];
        $this->assertTrue($held($shade, 'held shade', true));
        $this->assertFalse($held($shade, 'held shade', false));
        $flute = ['anyOf' => [$date, ['type' => 'boolean'], ['type' => 'number', 'minimum' => 5]]];
        $this->assertTrue($held($flute, 'held flute', true));
        $this->assertFalse($held($flute, 'held flute', false));
        $this->assertSame(6.5, $held($flute, 'held flute', 6.5));
        $oboe = ['anyOf' => [$date, ['type' => 'integer', 'maximum' => 0], ['type' => 'number', 'minimum' => 2.2]]];
        $this->assertSame(2.5, $held($oboe, 'held oboe', 2.5));
        $gong = ['anyOf' => [$date, ['type' => 'integer'], ['type' => 'number', 'minimum' => 2.2]]];
        $this->assertSame(2.5, $held($gong, 'held gong', 2.5));
        $this->assertSame('2024-01-02', $held($gong, 'held gong', '2024-01-02')->format('Y-m-d'));

        // Controls: no date, and a date beside one scalar kind alone.
        $this->assertTrue($held(['anyOf' => [['type' => 'boolean'], ['type' => 'integer', 'exclusiveMaximum' => 0]]], 'held lamp', true));
        $this->assertTrue($held(['anyOf' => [['type' => 'string', 'format' => 'date-time'], ['type' => 'boolean']]], 'held drum', true));
        $this->assertSame(7, $held(['anyOf' => [$date, ['type' => 'integer']]], 'held integer', 7));
    }

    /**
     * Yii3 holds a boolean beside a date as the boolean it was. `#[ToString]`, there to keep an
     * integer from `#[ToDateTime]`'s timestamp reading, turned `true` into `"1"`, and a declared type
     * that keeps `string` held it so: read back as `"1"`, and judged as a string by the rules. Where
     * the type keeps `string`, or declares a boolean beside the integer, the integer is now the one
     * read as a timestamp — the README.support-matrix row "an integer for a `oneOf` of `format: date`,
     * `integer` and `null`": the hydrator has no attribute that tells the two apart.
     */
    public function testYii3HoldsABooleanBesideADateAsSent(): void
    {
        $spec = self::probeSpec(['anyOf' => [
            ['type' => 'boolean'],
            ['type' => 'integer'],
            ['type' => 'string', 'maxLength' => 3],
            ['type' => 'string', 'format' => 'date'],
        ]]);
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Yii3, 'boolean beside a date'), 'yii3');
        // By reference: the control below hydrates a second class through the same closure.
        $held = function (mixed $value) use (&$fqcn): mixed {
            $input = (new Yii3Container())->hydrateValidatedInput(class: $fqcn, payload: ['f' => $value]);
            $this->assertTrue(method_exists($input, 'getF'));

            return $input->getF();
        };

        $this->assertTrue($held(true));
        $this->assertFalse($held(false));
        $this->assertSame('abc', $held('abc'));
        $this->assertInstanceOf(DateTimeImmutable::class, $held('2024-01-02'));
        $this->assertInstanceOf(DateTimeImmutable::class, $held(7));

        // Without `string` in the declared type the boolean is kept too, and the integer is still
        // the one read as a timestamp: the cast cannot turn a stringified `true` back while `int` is
        // declared, so no `#[ToString]` is emitted beside a boolean and an integer.
        $spec = self::probeSpec(['oneOf' => [['type' => 'boolean'], ['type' => 'integer'], ['type' => 'string', 'format' => 'date']]]);
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Yii3, 'boolean beside an integer and a date'), 'yii3');
        $this->assertTrue($held(true));
        $this->assertFalse($held(false));
        $this->assertInstanceOf(DateTimeImmutable::class, $held(7));
        $this->assertInstanceOf(DateTimeImmutable::class, $held('2024-01-02'));
    }

    /**
     * Both Laravel modes hold a string enum beside a `format: date` string as the case or the date it
     * is, and a boolean beside them as the boolean. laravel handed the date over as the string, a
     * `TypeError` in the constructor; laravel-data ran its date cast on every value and threw
     * `CannotCastDate` on the case and the boolean.
     */
    public function testLaravelModesHoldAStringEnumBesideADateAsTheCaseOrTheDate(): void
    {
        $spec = self::probeSpec(['oneOf' => [
            ['type' => 'boolean'],
            ['type' => 'string', 'enum' => ['red']],
            ['type' => 'string', 'format' => 'date'],
        ]]);

        $laravel = $this->generate($spec, $this->namespaceFor(GenerationMode::Laravel, 'string enum beside a date'), 'laravel');
        $laravelHeld = static function (mixed $value) use ($laravel): mixed {
            $dto = call_user_func([$laravel, 'fromValidated'], ['f' => $value]);
            assert(is_object($dto) && method_exists($dto, 'getF'));

            return $dto->getF();
        };

        $laravelData = $this->generate($spec, $this->namespaceFor(GenerationMode::LaravelData, 'string enum beside a date'), 'laravel-data');
        LaravelDataContainer::boot();
        $laravelDataHeld = static fn(mixed $value): mixed => LaravelDataContainer::withRequest(
            json: (string)json_encode(['f' => $value]),
            work: static fn(LaravelRequest $request): mixed => $laravelData::from($request)->f,
        );

        foreach (['laravel' => $laravelHeld, 'laravel-data' => $laravelDataHeld] as $mode => $held) {
            $date = $held('2024-01-02');
            $this->assertInstanceOf(DateTimeImmutable::class, $date, $mode);
            $this->assertSame('2024-01-02', $date->format('Y-m-d'), $mode);
            $case = $held('red');
            $this->assertInstanceOf(BackedEnum::class, $case, $mode);
            $this->assertSame('red', $case->value, $mode);
            $this->assertTrue($held(true), $mode);
            $this->assertFalse($held(false), $mode);
        }
    }

    /**
     * Shapes one mode's renderer used to get wrong while the others held: an `anyOf` that
     * `AtLeastOneOf` cannot spell, a format inside `allOf`, an inline object branch typed as an array, a
     * union with a DTO class beside scalars, dates, enums or arrays, a discriminated union behind a
     * null wrapper, a free-form object branch fed a list, a single-member scalar union, a list of DTOs
     * fed a map, a `required` beside a `$ref` and a `bool|Class` union. Each case is a whole
     * `components.schemas` map with `Probe` as the root; no payload may crash any mode.
     *
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, bool|null> $payloads JSON payload => accepted (null: either verdict but a crash)
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise,
     *     by the README.support-matrix divergence named beside the case
     */
    #[DataProvider('perModeRendererShapeProvider')]
    public function testPerModeRendererShapesValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'per mode renderer ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * The integer alias inside `oneOf: [{anyOf: [$ref Count, {type: string}]}, null]` stays an integer:
     * typed by the class `Count` that is never written, the value was refused — and with the class
     * gone but the type left a bare `string`, it would come back as `"5"`.
     */
    public function testAScalarAliasInANestedUnionKeepsItsJsonType(): void
    {
        $count = ['$ref' => '#/components/schemas/Count'];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'c' => ['oneOf' => [['anyOf' => [$count, ['type' => 'string']]], ['type' => 'null']]],
                    'a' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [$count]]],
                ]],
                'Count' => ['type' => 'integer'],
            ]],
        ];

        $this->assertSame('{"c":5}', $this->runtimeRoundTrip($spec, 'nested alias int', '{"c":5}'));
        $this->assertSame('{"c":"5"}', $this->runtimeRoundTrip($spec, 'nested alias int', '{"c":"5"}'));
        $this->assertSame('{"a":{"k":1}}', $this->runtimeRoundTrip($spec, 'nested alias int', '{"a":{"k":1}}'));
    }

    /**
     * Discriminated unions whose variants spell the discriminator property as a one-value enum
     * (`kind: {type: string, enum: [circle]}`), listed inline on the property or behind a component, under
     * `oneOf` and `anyOf`, plus the plain-string spelling behind a component. The discriminator picks the
     * variant: a payload naming one variant is judged by that variant alone, a missing, unknown or
     * non-string tag is refused, and so are a non-object and `null` where the union is not nullable. No
     * payload may crash any mode.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param bool $required whether `f` is required; an optional one may be left out, but not sent as `null`
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise,
     *     by the README.support-matrix divergence named beside the case
     * @param list<GenerationMode> $skippedModes modes a case does not measure, for the reason named beside it
     */
    #[DataProvider('discriminatedUnionShapeProvider')]
    public function testDiscriminatedUnionShapesValidateInEveryMode(
        string $openApiVersion,
        array $propertySchema,
        array $components,
        array $payloads,
        bool $required = true,
        array $diverging = [],
        array $skippedModes = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $spec['openapi'] = $openApiVersion;
        $spec['components']['schemas'] += $components;
        if (!$required) {
            $spec['components']['schemas']['Probe']['required'] = [];
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'discriminated shape ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
                skippedModes: $skippedModes,
            ),
        );
    }

    /**
     * A temporal format reached through a composition, and a wire value of the wrong shape sent to a
     * plain enum. Each once crashed a mode or refused a valid value: the date inside an `allOf` /
     * `anyOf` was parsed as a date-time, the union of a date-time and another type was typed as a
     * `DateTimeImmutable` union the frameworks cannot hydrate, the 3.1 nullable spelling refused a
     * valid timestamp, and an object sent to an enum property was handed to `new` on the enum.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('temporalAndEnumShapeProvider')]
    public function testTemporalCompositionsAndEnumShapesNeverCrash(array $propertySchema, array $payloads, array $diverging = []): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'temporal shape ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Unions whose members disagree on type, each member carrying its own keywords: an enum, a length, a
     * map's value schema, a list's item schema, `nullable`. A member's keywords judge only the values of
     * that member's type — a string member's `minLength` says nothing about a number, an integer enum is
     * not "matched" by every object — and a value a member's type admits but its keywords refuse matches
     * no member. Every mode must give the document's answer, and never crash.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise,
     *     by the README.support-matrix divergence named beside the case
     */
    #[DataProvider('unionMemberKeywordProvider')]
    public function testUnionMemberKeywordsJudgeOnlyTheirOwnType(
        string $openApiVersion,
        array $propertySchema,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $spec['openapi'] = $openApiVersion;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union member keywords ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Containers whose members carry their own rules: positional `prefixItems` before `items`, declared
     * properties beside an `additionalProperties` schema, a map of a nullable enum, a map alias with a
     * sibling count keyword, an array alias of a string alias, and a JSON object where an array belongs.
     * Every mode must give the document's answer, and never crash.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise,
     *     by the README.support-matrix divergence named beside the case
     */
    #[DataProvider('containerShapeProvider')]
    public function testContainerMembersAreJudgedByTheirOwnSchema(
        string $openApiVersion,
        array $propertySchema,
        array $components,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec($propertySchema);
        $spec['openapi'] = $openApiVersion;
        $spec['components']['schemas'] += $components;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'container shape ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Shapes the generator normalises before any mode renders them — a `$ref` with sibling keywords as
     * a list's `items`, a null-admitting array alias as a union member, a 3.0 `nullable` beside
     * `allOf: [$ref enum]` inside a union, a component whose `anyOf` arms only name required properties,
     * a nullable list of maps of nullable numbers, a date one union deeper, and an array alias of
     * nullable discriminated-union items. Every mode must give the document's answer, and never crash.
     *
     * @param array<string, array<string, mixed>> $schemas the component schemas, `Probe` among them
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise
     */
    #[DataProvider('schemaNormalisationShapeProvider')]
    public function testSchemaNormalisationShapesValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'normalisation shape ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Shapes the laravel and laravel-data renderers answered on their own: a union member that names
     * its type one composition deeper, a `null` item of a list of a discriminated union, nullable
     * `allOf`-object items, a class beside a free-form object, the member rules of a list of a
     * discriminated union. Every mode must give the document's answer, and never crash.
     *
     * @param array<string, array<string, mixed>> $schemas the component schemas, `Probe` among them
     * @param array<string, bool|null> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise
     */
    #[DataProvider('laravelRendererShapeProvider')]
    public function testLaravelRendererShapesValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'laravel renderer ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A failure inside an object a union substituted is reported at the key that failed, not at the
     * property: `{"bee": {}}` misses `bee.zebu`, as `{"bee": {"x": 1}}` does.
     */
    public function testLaravelModesKeyAMissingKeyOfAnEmptyObjectAtItsPath(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => [
                'bee' => ['oneOf' => [
                    ['type' => 'object', 'required' => ['zebu'], 'properties' => ['zebu' => ['type' => 'string']]],
                    ['type' => 'array'],
                ]],
                'ant' => ['anyOf' => [['type' => 'object', 'required' => ['zebu']], ['type' => 'integer']]],
                'fly' => ['type' => 'object', 'required' => ['zebu'], 'not' => ['required' => ['moth']]],
            ]]]],
        ];
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            foreach (['bee', 'ant', 'fly'] as $name) {
                foreach (['{}', '{"x":1}'] as $object) {
                    $errors = $this->laravelModeErrors($mode, $spec, 'empty object key', '{"' . $name . '":' . $object . '}');
                    $this->assertContains($name . '.zebu', array_keys($errors), $mode->value . ' ' . $name . ' ' . $object . ': ' . json_encode($errors));
                }
            }
        }
    }

    /**
     * Laravel mode builds the DTO from the validated array, and a null the rules let through must stay
     * null there: `oneOf: [{$ref: Saffron}]` with a nullable array alias was read back as `[]`.
     */
    public function testLaravelKeepsTheNullOfANullableArrayAliasUnionMember(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Saffron' => ['type' => 'array', 'nullable' => true],
                'Probe' => [
                    'type' => 'object',
                    'required' => ['pink'],
                    'properties' => ['pink' => ['oneOf' => [['$ref' => '#/components/schemas/Saffron']]]],
                ],
            ]],
        ];
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Laravel, 'nullable array alias member'), 'laravel');

        $dto = call_user_func([$fqcn, 'fromValidated'], ['pink' => null]);

        $this->assertIsObject($dto);
        $this->assertNull(call_user_func([$dto, 'getPink']));
    }

    /**
     * The item of an array alias written `{$ref: Circle, properties: {tail: …}}` is both sides on the
     * way back out too: the runtime built the bare `Circle` and wrote `[{}]` for a `tail` it dropped.
     */
    public function testRuntimeWritesBackBothSidesOfAnAliasItemBesideItsReference(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'integer']]],
                'Ring' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/Circle', 'properties' => ['tail' => ['type' => 'string']]],
                ],
                'Probe' => ['type' => 'object', 'properties' => ['fox' => ['$ref' => '#/components/schemas/Ring']]],
            ]],
        ];

        $this->assertSame(
            expected: '{"fox":[{"hue":1,"tail":"a"}]}',
            actual: $this->runtimeRoundTrip($spec, 'alias item beside its reference', '{"fox":[{"hue":1,"tail":"a"}]}'),
        );
    }

    /**
     * Unions the runtime read wrong while the other modes held: a class branch of its own (an inline
     * object, a `$ref` with keys beside it, an `allOf` merged into one object) beside an `array` member,
     * which took the JSON object as a map so the class was never built; `[]` against a class branch
     * beside a list member that refuses it; a list read as an object by `{type: object}` inside an
     * `allOf` branch; an inline discriminator over members that overlap; and a member two discriminated
     * component unions share. Each case is a whole `components.schemas` map with `Probe` as the root.
     *
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise
     * @param list<GenerationMode> $skippedModes modes that refuse to generate the shape, named beside the case
     */
    #[DataProvider('runtimeUnionShapeProvider')]
    public function testRuntimeUnionShapesValidateInEveryMode(
        array $schemas,
        array $payloads,
        array $diverging = [],
        array $skippedModes = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'runtime union shape ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
                skippedModes: $skippedModes,
            ),
        );
    }

    /**
     * Union containers the symfony and yii3 constraints once let through: a numeric branch's keywords
     * beside a date branch and an array-typed member, the items of a list of a nullable `$ref` union,
     * a null item of a scalar list branch, and a container branch whose items `$ref` a union component.
     *
     * @param array<string, array<string, mixed>> $schemas the component schemas, `Probe` among them
     * @param array<string, bool|null> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise
     */
    #[DataProvider('unionContainerConstraintProvider')]
    public function testUnionContainerConstraintsValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union container ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Shapes the symfony and yii3 renderers and the interpreter tree once let through: a union member
     * written as a multi-part `allOf`, an enum member beside a class and a scalar, a `$ref` to a union
     * component of an object and an array, an optional `allOf`-wrapped inline object sent as null, and a
     * list of a discriminated union inside a null or scalar union. Every mode must give the document's
     * answer, and never crash.
     *
     * @param array<string, array<string, mixed>> $schemas the component schemas, `Probe` among them
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise
     */
    #[DataProvider('rendererShapeProvider')]
    public function testRendererShapesValidateInEveryMode(
        string $openApiVersion,
        array $schemas,
        array $payloads,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'renderer shape ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * An overlapping `oneOf` of two inline objects whose matched member carries a keyword only the
     * interpreter checks — `enum` beside `minimum`, a `not` — is still counted by the enclosing DTO. The
     * member class then had an interpreter of its own, and Symfony's skipped the whole property schema for
     * such a nested DTO, the `oneOf` around it with it: `{}` matched both branches and passed. With a member
     * whose keywords are all attributes (`lark`) the enclosing DTO judged the union, and refused.
     */
    public function testAnOverlappingOneOfIsCountedAroundAMemberThatChecksItself(): void
    {
        $urchin = ['type' => 'object', 'properties' => ['urchin' => ['type' => 'integer']]];
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'koala' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['newt' => ['type' => 'integer', 'enum' => [55], 'minimum' => 55]]],
                $urchin,
            ]],
            'heron' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['newt' => ['type' => 'integer']], 'not' => ['required' => ['zzz']]],
                $urchin,
            ]],
            // The `not` names a declared property, which the hydrated member does carry.
            'ibis' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['newt' => ['type' => 'integer']], 'not' => ['required' => ['newt']]],
                $urchin,
            ]],
            // The control: `minimum` alone is an attribute, the member has no interpreter to defer to.
            'lark' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['newt' => ['type' => 'integer', 'minimum' => 55]]],
                $urchin,
            ]],
        ]];

        $payloads = [];
        foreach (['koala', 'heron', 'lark'] as $name) {
            $payloads['{"' . $name . '":{"stray":"hd"}}'] = false;
            $payloads['{"' . $name . '":{}}'] = false;
            $payloads['{"' . $name . '":{"urchin":2}}'] = false;
            $payloads['{"' . $name . '":{"newt":55}}'] = false;
        }
        $payloads['{"heron":{"zzz":1}}'] = true;
        $payloads['{"heron":{"zzz":1,"urchin":"x"}}'] = false;
        $payloads['{"ibis":{"newt":1}}'] = true;
        $payloads['{"ibis":{}}'] = false;
        $payloads['{"ibis":{"newt":1,"urchin":"x"}}'] = false;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'overlapping oneOf around a self-checking member',
                payloads: $payloads,
                // `zzz` is no property of either member: the serializer leaves it behind before any
                // validator runs, so the hydrated member reads as `{}` and matches both branches — the
                // boundary of the "sees only the keys the class declares" divergences.
                // `{"newt":1}` may match a member whose class the serializer does not try first: README
                // .support-matrix, "an object only a member whose class name does not sort first … accepts".
                diverging: ['symfony' => ['{"heron":{"zzz":1}}' => null, '{"ibis":{"newt":1}}' => null]],
            ),
        );
    }

    /**
     * An inline object branch spelled with `allOf` keeps its constraints in a union yii3 holds as a raw
     * array — one nested in an outer nullable union, or one beside a member that is `allOf: [{type:
     * string}, {$ref: Indigo}]`. No class is built for such a branch, yet the interpreter reduced it to a
     * branch "the class checks", or to a bare `{type: object}`, or moved its `enum` into a PHP enum type
     * the array never holds: any object passed. The same branches without `allOf`, and the unions whose
     * property is hydrated into the member class, always refused.
     *
     * The same two shapes in the other modes: Symfony holds `oneOf: [{type: object, required: [gecko]},
     * {…allOf…}]` as `?array` and reduced the `allOf` branch the same way (`{}` passed, `{"gecko": 1}`
     * matched twice); nested in the nullable wrapper, the free-form member went unseen, the class stayed
     * in the type — Symfony refused `{"gecko": 1}` for the class's `crane`, both Laravel modes died in
     * its constructor.
     *
     * @param array<string, mixed> $spec
     * @param array<string, bool|null> $payloads
     */
    #[DataProvider('inlineAllOfBranchOfArrayHeldUnionProvider')]
    public function testAnInlineAllOfBranchOfAnArrayHeldUnionKeepsItsConstraints(array $spec, array $payloads): void
    {
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'inline allOf branch ' . md5((string)json_encode($spec)), payloads: $payloads),
        );
    }

    /**
     * An inline undiscriminated `oneOf` / `anyOf` of two object members is checked against its members,
     * the way a union component of the same two is: a value matching neither is refused, and one
     * matching the second member is accepted and held whole. yii3 built the FIRST class from any
     * object and checked nothing — `{}` passed, and a Teal arrived as an Olive with `dog` dropped.
     * Symfony's serializer builds the first member too and, under `#[MapRequestPayload]`, collects
     * that member's missing properties instead of trying the next (README.support-matrix, "an object
     * only a member whose class name does not sort first … accepts"); the answer is the serializer's, so
     * unasserted. The laravel modes have a table of their own.
     */
    public function testAnInlineUndiscriminatedUnionOfObjectsIsCheckedAgainstItsMembers(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $olive = ['type' => 'object', 'required' => ['cat'], 'properties' => ['cat' => ['type' => 'string']]];
        $teal = ['type' => 'object', 'required' => ['dog'], 'properties' => ['dog' => ['type' => 'integer']]];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Olive' => $olive,
                'Teal' => $teal,
                'Zebra' => ['type' => 'object', 'required' => ['stripe'], 'properties' => ['stripe' => ['type' => 'integer']]],
                'Ant' => ['type' => 'object', 'required' => ['leg'], 'properties' => ['leg' => ['type' => 'integer']]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'bison' => ['anyOf' => [$ref('Olive'), $ref('Teal')]],
                    // Declared `Zebra` first, but `Ant` sorts first by NAME — the order symfony tries.
                    'zebu' => ['oneOf' => [$ref('Zebra'), $ref('Ant')]],
                    'heron' => ['oneOf' => [$ref('Olive'), $ref('Teal')]],
                    'okapi' => ['anyOf' => [$olive, $ref('Teal')]],
                    // Two INLINE members: each is named apart, as `<Owner><Property>AnyOf1` and `…AnyOf2`.
                    'lynx' => ['anyOf' => [$olive, $teal]],
                    'puma' => ['oneOf' => [$olive, $teal]],
                    'ibex' => ['anyOf' => [['allOf' => [$olive]], ['allOf' => [$teal]]]],
                ]],
            ]],
        ];
        $symfonyUnasserted = [];
        foreach (['bison', 'heron', 'okapi', 'lynx', 'puma', 'ibex'] as $name) {
            $symfonyUnasserted['{"' . $name . '":{"dog":1}}'] = null;
        }
        // The serializer builds ONE member and drops the other's key, so a value both `oneOf` members
        // accept is no longer seen whole by the time the validator runs — as for `heron`'s references.
        $symfonyUnasserted['{"puma":{"cat":"a","dog":1}}'] = null;
        $symfonyUnasserted['{"heron":{"cat":"a","dog":1}}'] = null;
        // symfony/serializer 7.4 builds `Ant` first and refuses `stripe` for its missing `leg`.
        $symfonyUnasserted['{"zebu":{"stripe":1}}'] = null;
        $symfonyUnasserted['{"zebu":{"leg":1}}'] = null;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'inline undiscriminated union of objects',
                payloads: [
                    '{"bison":{}}' => false,
                    '{"bison":{"dog":"x"}}' => false,
                    '{"bison":{"dog":1}}' => true,
                    '{"bison":{"cat":"a"}}' => true,
                    '{"bison":5}' => false,
                    '{"heron":{}}' => false,
                    '{"heron":{"dog":"x"}}' => false,
                    '{"heron":{"dog":1}}' => true,
                    '{"heron":{"cat":"a"}}' => true,
                    // Both referenced members accept it. The runtime built the first and stopped, so the
                    // second match went unseen and `dog` was dropped on the way out.
                    '{"heron":{"cat":"a","dog":1}}' => false,
                    '{"bison":{"cat":"a","dog":1}}' => true,
                    '{"okapi":{}}' => false,
                    '{"okapi":{"dog":"x"}}' => false,
                    '{"okapi":{"dog":1}}' => true,
                    '{"okapi":{"cat":"a"}}' => true,
                    '{"lynx":{}}' => false,
                    '{"lynx":{"dog":"x"}}' => false,
                    '{"lynx":{"dog":1}}' => true,
                    '{"lynx":{"cat":"a"}}' => true,
                    '{"lynx":5}' => false,
                    '{"puma":{}}' => false,
                    '{"puma":{"dog":"x"}}' => false,
                    '{"puma":{"dog":1}}' => true,
                    '{"puma":{"cat":"a"}}' => true,
                    '{"puma":{"cat":"a","dog":1}}' => false,
                    '{"ibex":{}}' => false,
                    '{"ibex":{"dog":"x"}}' => false,
                    '{"ibex":{"dog":1}}' => true,
                    '{"ibex":{"cat":"a"}}' => true,
                    '{"zebu":{"stripe":1}}' => true,
                    '{"zebu":{"leg":1}}' => true,
                    '{"zebu":{}}' => false,
                    '{"zebu":{"stripe":"x"}}' => false,
                ],
                diverging: ['symfony' => $symfonyUnasserted],
            ),
        );

        // Held whole: runtime builds the member the payload matches, yii3 keeps the decoded object.
        $this->assertSame(
            expected: '{"bison":{"dog":1}}',
            actual: $this->runtimeRoundTrip($spec, 'inline undiscriminated union of objects', '{"bison":{"dog":1}}'),
        );
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Yii3, 'inline undiscriminated union of objects'), 'yii3');
        $held = (new Yii3Container())->hydrate($fqcn, ['bison' => ['dog' => 1]]);
        $this->assertSame(expected: ['dog' => 1], actual: $held->bison ?? null);

        // Both Laravel modes build the member the payload matches: Laravel handed the array to a
        // constructor typed `Olive|Teal` (a TypeError, a 500), laravel-data cast every value to the first
        // class and refused a Teal for Olive's `cat`.
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            foreach (['{"bison":{"dog":1}}', '{"bison":{"cat":"a"}}', '{"puma":{"dog":1}}', '{"puma":{"cat":"a"}}'] as $json) {
                $this->assertSame(
                    expected: $json,
                    actual: $this->writtenBack($mode, $spec, 'inline undiscriminated union of objects', $json),
                    message: $mode->value,
                );
            }
        }
    }

    /**
     * A union COMPONENT of classes beside a scalar — `swan: {anyOf: [$ref Shape, {type: string}]}`, Shape
     * an undiscriminated `anyOf` of two classes — is checked against the members of the component and
     * held whole. Symfony holds the object as the decoded array since 2.15.155, yet its `AtLeastOneOf`
     * still asked for `Type(Shape::class)` or a string, so every valid object was refused; the `oneOf`
     * spelling (`heron`) was the callback's and always worked. yii3 added the `array` member only when
     * the WHOLE type was the interface: the hydrator could not build `Shape`, the property was left
     * unset, and nothing was checked — `{"swan": {"radius": "a"}}` and `{"swan": 5}` passed, and
     * `{"heron": 7}` was cast to `"7"` for the string member. A lone `$ref` to the union (`crane`) is
     * the control.
     */
    public function testAUnionComponentBesideAScalarIsCheckedAgainstItsMembers(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'number']], 'required' => ['radius']],
                'Square' => ['type' => 'object', 'properties' => ['side' => ['type' => 'number']], 'required' => ['side']],
                'Shape' => ['anyOf' => [$ref('Circle'), $ref('Square')]],
                'Figure' => ['oneOf' => [$ref('Circle'), $ref('Square')]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'swan' => ['anyOf' => [$ref('Shape'), ['type' => 'string']]],
                    'heron' => ['oneOf' => [$ref('Figure'), ['type' => 'string']]],
                    'crane' => $ref('Figure'),
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union component beside a scalar',
                payloads: [
                    '{"swan":{"radius":1}}' => true,
                    '{"swan":{"side":2}}' => true,
                    '{"swan":{"radius":1,"side":2}}' => true,
                    '{"swan":"x"}' => true,
                    '{"swan":5}' => false,
                    '{"swan":{"radius":"a"}}' => false,
                    '{"heron":{"radius":1}}' => true,
                    '{"heron":{"side":1}}' => true,
                    '{"heron":"x"}' => true,
                    '{"heron":{"radius":1,"side":2}}' => false,
                    '{"heron":{"radius":"a"}}' => false,
                    '{"heron":7}' => false,
                    '{"crane":{"radius":1}}' => true,
                    '{"crane":{"radius":1,"side":2}}' => false,
                ],
            ),
        );

        // Held whole: yii3 keeps the decoded object it cannot build into the interface.
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Yii3, 'union component beside a scalar'), 'yii3');
        $container = new Yii3Container();
        $this->assertSame(expected: ['radius' => 1], actual: $container->hydrate($fqcn, ['swan' => ['radius' => 1]])->swan ?? null);
        $this->assertSame(expected: ['side' => 1], actual: $container->hydrate($fqcn, ['heron' => ['side' => 1]])->heron ?? null);
        $this->assertSame(expected: 'x', actual: $container->hydrate($fqcn, ['heron' => 'x'])->heron ?? null);
    }

    /**
     * A union of components beside a scalar is checked against its members wherever it sits: as a list
     * item, as a map value, beside `null` and inline with three classes and a boolean. Both Laravel modes
     * once typed such a property `Shape|string` and crashed on the decoded object; pinned in every mode.
     */
    public function testAUnionComponentBesideAScalarIsCheckedAgainstItsMembersInEveryPosition(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'number']], 'required' => ['radius']],
                'Square' => ['type' => 'object', 'properties' => ['side' => ['type' => 'number']], 'required' => ['side']],
                'Star' => ['type' => 'object', 'properties' => ['points' => ['type' => 'integer']], 'required' => ['points']],
                'Figure' => ['oneOf' => [$ref('Circle'), $ref('Square'), $ref('Star')]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'wrens' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Figure'), ['type' => 'string']]]],
                    'kites' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [$ref('Figure'), ['type' => 'integer']]]],
                    'robin' => ['oneOf' => [$ref('Figure'), ['type' => 'null']]],
                    'finch' => ['anyOf' => [$ref('Circle'), $ref('Square'), $ref('Star'), ['type' => 'boolean']]],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union component beside a scalar in every position',
                payloads: [
                    '{"wrens":[{"radius":1},"x",{"points":3}]}' => true,
                    '{"wrens":[5]}' => false,
                    '{"wrens":[{"radius":"a"}]}' => false,
                    '{"wrens":[{"radius":1,"side":2}]}' => false,
                    '{"kites":{"a":{"side":2},"b":4}}' => true,
                    '{"kites":{"a":"x"}}' => false,
                    '{"kites":{"a":{"points":"a"}}}' => false,
                    '{"robin":{"radius":1}}' => true,
                    '{"robin":null}' => true,
                    '{"robin":"x"}' => false,
                    '{"robin":{"radius":1,"side":2}}' => false,
                    '{"finch":{"points":3}}' => true,
                    '{"finch":true}' => true,
                    '{"finch":"x"}' => false,
                    '{"finch":{"points":"a"}}' => false,
                ],
                // The serializer builds the inline union's member whose class name sorts first (`Circle`)
                // and reports its missing `radius` — README.support-matrix, "an object only a member whose
                // class name does not sort first of an inline undiscriminated union of classes accepts".
                diverging: ['symfony' => ['{"finch":{"points":3}}' => null]],
            ),
        );
    }

    /**
     * An empty object goes out as `{}` in both Laravel modes — nested, as an item of a list or a map of
     * them, and at the root. laravel-data transforms a `Data` into a PHP array, so an empty one was
     * written `[]`: `{"owl":{}}` came back `{"owl":[]}`, and `{}` as `[]`. `json_encode()` of the
     * laravel-data object itself still writes `[]` at the root: the `jsonSerialize()` it reaches is
     * declared `: array` upstream (README.support-matrix, "an empty map on the wire").
     */
    public function testAnEmptyObjectIsWrittenBackAsAnObject(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Shape' => ['type' => 'object', 'properties' => ['tail' => ['type' => 'string']]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'owl' => $ref('Shape'),
                    'bats' => ['type' => 'array', 'items' => $ref('Shape')],
                    'yaks' => ['type' => 'object', 'additionalProperties' => $ref('Shape')],
                ]],
            ]],
        ];
        $payloads = [
            '{}',
            '{"owl":{}}',
            '{"owl":{"tail":"x"}}',
            '{"bats":[{},{"tail":"x"}]}',
            '{"yaks":{"a":{}}}',
        ];
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            foreach ($payloads as $json) {
                $this->assertSame(
                    expected: $json,
                    actual: $this->writtenBack($mode, $spec, 'empty object written back', $json),
                    message: $mode->value,
                );
            }
        }

        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::LaravelData, 'empty object written back'), 'laravel-data');
        $dto = $this->payloadOutcome(GenerationMode::LaravelData, $fqcn, '{}')->dto;
        $this->assertSame(expected: '[]', actual: json_encode($dto));
    }

    /**
     * An item or a map value that is an object only through a union or an `allOf` — `items: {anyOf:
     * [{type: object}, {type: integer}]}`, `allOf: [{type: object}]`, a `null` member beside it — or one
     * list further down (`items: {type: array, items: {type: object}}`) goes back out as `{}` when
     * empty, as the plain `items: {type: object}` already did. Plain laravel wrote it `[]`: such items
     * went through `openApiJsonValue()`, which cannot tell an empty object from an empty list, and a map of
     * `{type: object}` values lost the braces of an empty one the same way. A union that also admits an
     * array cannot say which an empty one was: the request body does, read by the wire schema since 5.4.0.
     * laravel-data writes an empty map `[]` (README.support-matrix, "an empty map on the wire").
     */
    public function testAnEmptyObjectItemOfAUnionIsWrittenBackAsAnObject(): void
    {
        $object = ['type' => 'object'];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'reeds' => ['type' => 'array', 'items' => ['anyOf' => [$object, ['type' => 'integer']]]],
                    'vines' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [$object, ['type' => 'integer']]]],
                    'ferns' => ['type' => 'array', 'items' => ['allOf' => [$object]]],
                    'moss' => ['type' => 'array', 'items' => ['oneOf' => [$object, ['type' => 'string']]]],
                    'ivies' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $object]],
                    'stems' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['anyOf' => [$object, ['type' => 'integer']]]]],
                    'lilies' => ['type' => 'array', 'items' => ['anyOf' => [['allOf' => [$object]], ['type' => 'null']]]],
                    'pods' => ['type' => 'object', 'additionalProperties' => $object],
                    // Controls, already `{}`.
                    'buds' => ['type' => 'array', 'items' => $object],
                    'twig' => $object,
                    'bark' => ['allOf' => [$object]],
                    'sap' => ['anyOf' => [$object, ['type' => 'integer']]],
                    // An array member beside the object one: the body says which an empty one was.
                    'roots' => ['type' => 'array', 'items' => ['anyOf' => [$object, ['type' => 'array']]]],
                ]],
            ]],
        ];
        $key = 'empty object item of a union written back';
        $payloads = [
            '{"reeds":[{},3]}' => '{"reeds":[{},3]}',
            '{"reeds":[{}]}' => '{"reeds":[{}]}',
            '{"reeds":[{"a":{"b":1}}]}' => '{"reeds":[{"a":{"b":1}}]}',
            '{"vines":{"a":{},"b":2}}' => '{"vines":{"a":{},"b":2}}',
            '{"vines":{}}' => '{"vines":{}}',
            '{"ferns":[{}]}' => '{"ferns":[{}]}',
            '{"moss":[{},"x"]}' => '{"moss":[{},"x"]}',
            '{"ivies":[[{}],[]]}' => '{"ivies":[[{}],[]]}',
            '{"stems":[[{},1]]}' => '{"stems":[[{},1]]}',
            '{"lilies":[{},null]}' => '{"lilies":[{},null]}',
            '{"pods":{"a":{}}}' => '{"pods":{"a":{}}}',
            '{"buds":[{}]}' => '{"buds":[{}]}',
            '{"twig":{}}' => '{"twig":{}}',
            '{"bark":{}}' => '{"bark":{}}',
            '{"sap":{}}' => '{"sap":{}}',
            '{"roots":[{},[]]}' => '{"roots":[{},[]]}',
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: [
                    ...array_fill_keys(array_keys($payloads), true),
                    '{"reeds":["x"]}' => false,
                    '{"ivies":[[1]]}' => false,
                    '{"vines":{"a":"x"}}' => false,
                ],
                // Not this test's subject: the runtime refuses an object for a property that is
                // `allOf: [{type: object}]` alone ("expects array, got object").
                diverging: ['runtime' => ['{"bark":{}}' => null]],
            ),
        );
        foreach ($payloads as $json => $written) {
            $this->assertSame(
                expected: $written,
                actual: $this->writtenBack(GenerationMode::Laravel, $spec, $key, $json),
                message: $json,
            );
        }
    }

    /**
     * A `null` item of a list of an undiscriminated union COMPONENT that admits null (`many: {items:
     * $ref Shade}`, `Shade: {oneOf: [$ref Olive, $ref Teal, {type: null}]}`) is accepted and written back
     * as `null` in laravel-data, as in plain laravel. Those items are the decoded arrays, with no
     * `#[DataCollectionOf]` since 2.15.154, but the guard that refuses a null item for that attribute
     * still reached them: `{"many":[null]}` was a 422, "many.0 expects object, got null". A null item
     * where the union does not admit one stays refused, and so does an item no member takes.
     */
    public function testANullItemOfAListOfANullableUnionComponentIsAccepted(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'shade' => $ref('Shade'),
                    'many' => ['type' => 'array', 'items' => $ref('Shade')],
                    'firm' => ['type' => 'array', 'items' => $ref('Hue')],
                ]],
                'Shade' => ['oneOf' => [$ref('Olive'), $ref('Teal'), ['type' => 'null']]],
                'Hue' => ['oneOf' => [$ref('Olive'), $ref('Teal')]],
                'Olive' => ['type' => 'object', 'required' => ['leaf'], 'properties' => ['leaf' => ['type' => 'string']]],
                'Teal' => ['type' => 'object', 'required' => ['fin'], 'properties' => ['fin' => ['type' => 'integer']]],
            ]],
        ];
        $key = 'null item of a list of a nullable union component';

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: [
                    '{"many":[null]}' => true,
                    '{"many":[{"leaf":"x"},null]}' => true,
                    '{"many":[{"leaf":1}]}' => false,
                    '{"many":[3]}' => false,
                    '{"firm":[null]}' => false,
                    '{"firm":[{"fin":2}]}' => true,
                ],
                // Not this test's subject: yii3 counts a null item as matching more than one `oneOf`
                // member of the component.
                diverging: ['yii3' => ['{"many":[null]}' => null, '{"many":[{"leaf":"x"},null]}' => null]],
            ),
        );
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            foreach (['[null]', '[{"leaf":"x"},null]'] as $items) {
                $written = json_decode($this->writtenBack($mode, $spec, $key, sprintf('{"many":%s}', $items)), true);
                $this->assertIsArray($written, $mode->value);
                $this->assertSame(expected: json_decode($items, true), actual: $written['many'] ?? 'absent', message: $mode->value);
            }
        }
    }

    /**
     * A `oneOf` of a `$ref` class and a member the PHP type spells `array` — an inline object with no
     * properties of its own, or `type: array` — refuses an object neither member takes. The runtime kept
     * the payload as the `array` member once the class could not be built from it, and the validator
     * then counted the class branch as undecided about a raw object and accepted with no branch matched:
     * `{"kiwi":{"vole":7}}` went through although `vole` must be a string. The raw object is now judged
     * against the class's own `required` and property rules. An object the class does take still is, and one both members take
     * is still more than one.
     */
    public function testARawObjectIsJudgedAgainstTheClassBesideAnArrayMember(): void
    {
        $ref = ['$ref' => '#/components/schemas/Umber'];
        $spec = static fn(array $kiwi, array $umber): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['kiwi' => $kiwi]],
                'Umber' => ['type' => 'object', ...$umber],
            ]],
        ];
        $requiredOnly = ['oneOf' => [['type' => 'object', 'required' => ['hyena']], $ref]];
        $cases = [
            'raw object beside a required-only member' => [
                $spec($requiredOnly, ['properties' => ['vole' => ['type' => 'string']]]),
                [
                    '{"kiwi":{"vole":7}}' => false,
                    '{"kiwi":{"vole":"x"}}' => true,
                    '{"kiwi":{}}' => true,
                    '{"kiwi":{"hyena":1}}' => false,
                    '{"kiwi":{"hyena":1,"vole":7}}' => true,
                ],
            ],
            'raw object in a nested union beside a list member' => [
                $spec(
                    ['oneOf' => [
                        ['oneOf' => [
                            ['type' => 'object', 'properties' => ['hyena' => ['type' => 'boolean']]],
                            ['type' => 'array'],
                            $ref,
                        ]],
                        ['type' => 'null'],
                    ]],
                    ['required' => ['panda'], 'properties' => ['panda' => ['type' => 'string']]],
                ),
                [
                    '{"kiwi":{"hyena":2.5}}' => false,
                    '{"kiwi":{"hyena":true}}' => true,
                    '{"kiwi":null}' => true,
                ],
            ],
        ];

        $misses = [];
        foreach ($cases as $key => [$caseSpec, $payloads]) {
            foreach ($this->payloadTableMisses(spec: $caseSpec, key: $key, payloads: $payloads) as $miss) {
                $misses[] = $key . ': ' . $miss;
            }
        }
        $this->assertSame(expected: [], actual: $misses);
    }

    /**
     * A raw object judged against a class branch refuses `null` on a property the class does not let
     * be null. `oneOf: [{oneOf: [{required: [gibbon]}, $ref Scarlet]}, {type: array}]` with `Scarlet.puffin:
     * string` (required) took `{"zebu":{"puffin":null}}` in runtime mode: the raw object was kept, and
     * the validator dropped the rules of every null-valued property, so nothing refused the null. A
     * property that admits null — `nullable: true`, `type: [string, "null"]` — still takes it; the class
     * directly in the outer `oneOf` was refused already and stays so.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool|null> $payloads
     */
    #[DataProvider('rawObjectNullCases')]
    public function testARawObjectRefusesNullOnAPropertyTheClassDoesNotLetBeNull(string $version, array $schemas, array $payloads): void
    {
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: (string)$this->dataName(),
                payloads: $payloads,
                // `{}` and `[]` are one decoded PHP array there, so `{}` is the empty list the `array`
                // member takes (README.support-matrix, "an EMPTY JSON container").
                diverging: [
                    GenerationMode::Symfony->value => ['{"zebu":{}}' => null],
                    GenerationMode::Yii3->value => ['{"zebu":{}}' => null],
                ],
            ),
        );
    }

    /**
     * A property typed with a union COMPONENT of classes and no `discriminator` (`comp: $ref Shade`,
     * `Shade: {anyOf: [$ref Olive, $ref Teal]}`) is built as the member the payload matches, as the
     * inline `anyOf: [$ref Olive, $ref Teal]` is — directly, as a list item, and under `oneOf` only when
     * exactly one member matches. The runtime refused every payload with `Unsupported type: Shade`: the
     * union's interface was handed to the cast as if it were a class. yii3 holds the decoded object and
     * checks it against every member. The other three still cannot build one and say so at generation
     * time (README.support-matrix, "hydration of a union of OBJECTS with no `discriminator`").
     */
    public function testAnUndiscriminatedUnionComponentOfClassesIsBuiltAsItsMatchingMember(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Olive' => ['type' => 'object', 'required' => ['cat'], 'properties' => ['cat' => ['type' => 'integer']]],
                'Teal' => ['type' => 'object', 'required' => ['dog'], 'properties' => ['dog' => ['type' => 'integer']]],
                'Shade' => ['anyOf' => [$ref('Olive'), $ref('Teal')]],
                'Hue' => ['oneOf' => [$ref('Olive'), $ref('Teal')]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'comp' => $ref('Shade'),
                    'compOne' => $ref('Hue'),
                    'many' => ['type' => 'array', 'items' => $ref('Hue')],
                ]],
            ]],
        ];
        $key = 'undiscriminated union component of classes';
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: [
                    '{"comp":{"cat":1}}' => true,
                    '{"comp":{"dog":1}}' => true,
                    '{"comp":{"cat":1,"dog":2}}' => true,
                    '{"comp":{}}' => false,
                    '{"comp":{"dog":"x"}}' => false,
                    '{"comp":5}' => false,
                    '{"compOne":{"cat":1}}' => true,
                    '{"compOne":{"dog":1}}' => true,
                    '{"compOne":{"cat":1,"dog":2}}' => false,
                    '{"compOne":{}}' => false,
                    '{"many":[{"cat":1},{"dog":2}]}' => true,
                    '{"many":[{"cat":1,"dog":2}]}' => false,
                ],
                skippedModes: [GenerationMode::Laravel, GenerationMode::LaravelData],
            ),
        );

        // The Laravel modes build a PROPERTY typed as the component as its matching member since
        // 2.15.153 — the first under `anyOf` — as the inline `Olive|Teal`. A list item of it is not
        // (README.support-matrix, "hydration of a union COMPONENT"), so `many` is left out here.
        $laravelSpec = $spec;
        $laravelSpec['components']['schemas']['Probe']['properties'] = array_diff_key(
            $spec['components']['schemas']['Probe']['properties'],
            ['many' => true],
        );
        $laravelKey = $key . ' as a property';
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $laravelSpec,
                key: $laravelKey,
                payloads: [
                    '{"comp":{"cat":1}}' => true,
                    '{"comp":{"dog":1}}' => true,
                    '{"comp":{"cat":1,"dog":2}}' => true,
                    '{"comp":{}}' => false,
                    '{"comp":{"cat":"x"}}' => false,
                    '{"comp":5}' => false,
                    '{"compOne":{"cat":1}}' => true,
                    '{"compOne":{"dog":1}}' => true,
                    '{"compOne":{"cat":1,"dog":2}}' => false,
                ],
                skippedModes: [GenerationMode::Runtime, GenerationMode::Symfony, GenerationMode::Yii3],
            ),
        );
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            foreach (['{"comp":{"cat":1},"compOne":{"dog":2}}' => '{"comp":{"cat":1},"compOne":{"dog":2}}', '{"comp":{"dog":1}}' => '{"comp":{"dog":1}}', '{"comp":{"cat":1,"dog":2}}' => '{"comp":{"cat":1}}'] as $json => $written) {
                $this->assertSame(expected: $written, actual: $this->writtenBack($mode, $laravelSpec, $laravelKey, $json), message: $mode->value);
            }
        }

        $built = function (string $json) use ($spec, $key): array {
            $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Runtime, $key), 'runtime');
            $dto = (new DtoDeserializer())->deserialize(request: Request::create(
                uri: '/',
                method: 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: $json,
            ), dtoClass: $fqcn);
            $classes = [];
            foreach (['getComp', 'getCompOne'] as $getter) {
                $member = $dto->{$getter}();
                $classes[] = is_object($member) ? substr(strrchr($member::class, '\\') ?: $member::class, 1) : null;
            }

            return $classes;
        };
        $this->assertSame(expected: ['Olive', null], actual: $built('{"comp":{"cat":1}}'));
        $this->assertSame(expected: ['Teal', 'Teal'], actual: $built('{"comp":{"dog":1},"compOne":{"dog":2}}'));
        $this->assertSame(expected: [null, 'Olive'], actual: $built('{"compOne":{"cat":1}}'));
        $this->assertSame(
            expected: '{"comp":{"dog":1},"compOne":{"cat":2}}',
            actual: $this->runtimeRoundTrip($spec, $key, '{"comp":{"dog":1},"compOne":{"cat":2}}'),
        );
    }

    /**
     * A `$ref` union branch whose class spells `additionalProperties` or `patternProperties` as a `$ref`
     * (`crane: {oneOf: [$ref Ivory, string]}`, `Ivory: {additionalProperties: {$ref: Jade}}`). The Laravel
     * modes fold the branch's class into the interpreter, and that fold ran nested in the outer extraction,
     * which does not inline references: the `$ref` scrubbed to nothing and the branch took any extra key
     * — `{"crane": {"stray": "zzq"}}` passed for a boolean `Jade`. The inline spelling (`ermine`), the
     * class as a plain property (`puma`) and the class as list items (`quail`) always refused it.
     */
    public function testAReferenceUnionBranchChecksTheReferencedValuesOfItsExtraKeys(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $branch = static fn(string $name): array => ['oneOf' => [$ref($name), ['type' => 'string']]];
        $holder = static fn(array $extra): array => ['type' => 'object', 'properties' => ['puffin' => ['type' => 'string']], ...$extra];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Jade' => ['type' => 'boolean'],
                'Short' => ['type' => 'string', 'maxLength' => 2],
                'Teal' => ['type' => 'object', 'properties' => ['panda' => ['type' => 'integer']]],
                'Ivory' => $holder(['additionalProperties' => $ref('Jade')]),
                'Amber' => $holder(['additionalProperties' => $ref('Short')]),
                'Coral' => $holder(['additionalProperties' => $ref('Teal')]),
                'Plum' => $holder(['patternProperties' => ['^s' => $ref('Jade')]]),
                'Probe' => ['type' => 'object', 'properties' => [
                    'crane' => $branch('Ivory'),
                    'heron' => $branch('Amber'),
                    'lynx' => $branch('Coral'),
                    'okapi' => $branch('Plum'),
                    // The controls.
                    'ermine' => ['oneOf' => [$holder(['additionalProperties' => ['type' => 'boolean']]), ['type' => 'string']]],
                    'puma' => $ref('Ivory'),
                    'quail' => ['type' => 'array', 'items' => $ref('Ivory')],
                ]],
            ]],
        ];

        $payloads = [];
        foreach (['crane', 'okapi', 'ermine', 'puma'] as $name) {
            $payloads['{"' . $name . '":{"stray":"zzq"}}'] = false;
            $payloads['{"' . $name . '":{"stray":true}}'] = true;
        }
        $payloads += [
            '{"quail":[{"stray":"zzq"}]}' => false,
            '{"quail":[{"stray":true}]}' => true,
            '{"heron":{"stray":"zzq"}}' => false,
            '{"heron":{"stray":"zz"}}' => true,
            '{"heron":{"stray":5}}' => false,
            '{"lynx":{"stray":{"panda":"x"}}}' => false,
            '{"lynx":{"stray":{"panda":1}}}' => true,
            '{"lynx":{"stray":5}}' => false,
            // A key the pattern does not cover is no extra one there.
            '{"okapi":{"other":"zzq"}}' => true,
            '{"crane":"s"}' => true,
        ];

        // support matrix: "a key `additionalProperties: {schema}` admits beside the named properties" —
        // the Symfony serializer and the yii3 hydrator leave the undeclared key behind unchecked.
        $unchecked = array_map(static fn(bool $accepted): bool => true, array_filter($payloads, static fn(bool $accepted): bool => !$accepted));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'ref branch extra keys',
                payloads: $payloads,
                diverging: ['symfony' => $unchecked, 'yii3' => $unchecked],
            ),
        );
    }

    /**
     * An inline `discriminator` on a property (`pet: {oneOf: [$ref Cat, $ref Dog], discriminator:
     * {propertyName: kind}}`, no component base) whose members overlap apart from the tag. laravel-data
     * ignored it: it counted the bare `oneOf`, refused every valid payload as matching both members,
     * accepted `{"kind": "Dog", "bark": "x"}` — Cat alone matches it — and built that as a Cat, `bark`
     * dropped. It dispatches by the tag as Laravel mode does: the mapping's value, else the member's name.
     */
    public function testAnInlineDiscriminatorBuildsTheMemberItsTagNames(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $member = static fn(string $field): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string'], $field => ['type' => 'integer']],
        ];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Cat' => $member('meow'),
                'Dog' => $member('bark'),
                'Probe' => ['type' => 'object', 'properties' => [
                    'pet' => ['oneOf' => [$ref('Cat'), $ref('Dog')], 'discriminator' => ['propertyName' => 'kind']],
                    'mapped' => [
                        'anyOf' => [$ref('Cat'), $ref('Dog')],
                        'discriminator' => ['propertyName' => 'kind', 'mapping' => ['c' => '#/components/schemas/Cat', 'd' => '#/components/schemas/Dog']],
                    ],
                ]],
            ]],
        ];
        $key = 'inline discriminator builds the tagged member';
        $modes = [GenerationMode::Laravel, GenerationMode::LaravelData];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: [
                    '{"pet":{"kind":"Cat","meow":1}}' => true,
                    '{"pet":{"kind":"Dog","bark":5}}' => true,
                    '{"pet":{"kind":"Dog","bark":"x"}}' => false,
                    '{"pet":{"kind":"Eel"}}' => false,
                    '{"mapped":{"kind":"d","bark":5}}' => true,
                    '{"mapped":{"kind":"d","bark":"x"}}' => false,
                    '{"mapped":{"kind":"Dog","bark":5}}' => false,
                ],
                skippedModes: array_values(array_filter(
                    array: GenerationMode::cases(),
                    callback: static fn(GenerationMode $mode): bool => !in_array($mode, $modes, true),
                )),
            ),
        );

        foreach ($modes as $mode) {
            foreach (['{"pet":{"kind":"Dog","bark":5}}', '{"pet":{"kind":"Cat","meow":1}}', '{"mapped":{"kind":"d","bark":5}}'] as $json) {
                $this->assertSame(expected: $json, actual: $this->writtenBack($mode, $spec, $key, $json), message: $mode->value);
            }
        }
    }

    /**
     * A discriminated union made nullable by wrapping it — `oneOf: [{oneOf: [$ref Cat, $ref Dog],
     * discriminator}, {type: null}]` — on a property of an inline object that is itself a union BRANCH,
     * a list item or a map value, and a plain discriminated union on a property of a list item. The
     * flattening walk followed properties alone and the symfony hoist stopped at items, so the union
     * lost its discriminator there: symfony built the first member (a valid Dog refused for Cat's enum
     * and its required `purr`), laravel and laravel-data built a Blue as a Red and wrote `wing` away.
     * The neighbours — a plain inline object, a `$ref` holder, the flat spelling — already worked.
     *
     * @param array<string, mixed> $property the schema of `fox`
     * @param array<string, bool> $payloads
     * @param list<string> $writtenBack payloads every mode must write back unchanged
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('discriminatedUnionInsideAnInlineObjectProvider')]
    public function testADiscriminatedUnionInsideAnInlineObjectKeepsItsDiscriminator(
        string $openApiVersion,
        array $property,
        array $payloads,
        array $writtenBack,
        array $diverging = [],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['fox' => $property]],
                'Box' => ['type' => 'object', 'properties' => ['pet' => self::wrappedPetUnion()]],
                'Base' => ['type' => 'object', 'properties' => ['lemur' => ['type' => 'string']]],
                'Cat' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['Cat']], 'purr' => ['type' => 'string']],
                    'required' => ['kind', 'purr'],
                ],
                'Dog' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['Dog']], 'bark' => ['type' => 'integer']],
                    'required' => ['kind'],
                ],
                'Red' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string'], 'tail' => ['type' => 'string']],
                    'required' => ['kind'],
                ],
                'Blue' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string'], 'wing' => ['type' => 'boolean']],
                    'required' => ['kind'],
                ],
            ]],
        ];
        $key = 'discriminated union inside an inline object ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads, diverging: $diverging),
        );
        foreach ($writtenBack as $json) {
            $written = json_decode($json, true);
            $this->assertEquals(expected: [$written, $written, $written], actual: $this->writtenBackByTheWritingModes($spec, $key, $json));
        }
    }

    /**
     * Discriminator mapping keys that are numeric strings — `{"1": Red, "2": Blue}`, valid OpenAPI —
     * arrive as PHP integer keys once the document is decoded. The inline union dropped them and lost its
     * discriminator (laravel, laravel-data and runtime refused every payload as matching both members),
     * and the component spelling stopped generation with "mapping key must be a non-empty string". The
     * tag is a string on the wire and is compared as one: an integer `2` is not the tag `"2"`.
     */
    #[DataProvider('numericMappingKeyProvider')]
    public function testANumericDiscriminatorMappingKeyIsATag(bool $component, array $mapping): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $union = ['oneOf' => [$ref('Red'), $ref('Blue')], 'discriminator' => ['propertyName' => 'kind', 'mapping' => $mapping]];
        [$redTag, $blueTag] = array_map(strval(...), array_keys($mapping));
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['walrus' => $component ? $ref('Shade') : $union]],
                'Red' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string'], 'tail' => ['type' => 'string']],
                    'required' => ['kind'],
                ],
                'Blue' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string'], 'wing' => ['type' => 'boolean']],
                    'required' => ['kind'],
                ],
            ]],
        ];
        if ($component) {
            $spec['components']['schemas']['Shade'] = $union;
        }
        $key = 'numeric mapping key ' . md5((string)json_encode($spec));
        $blue = '{"walrus":{"kind":"' . $blueTag . '","wing":true}}';
        $red = '{"walrus":{"kind":"' . $redTag . '","tail":"t"}}';

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: [
                    $blue => true,
                    $red => true,
                    '{"walrus":{"kind":"' . $blueTag . '","wing":"x"}}' => false,
                    '{"walrus":{"kind":"Blue","wing":true}}' => false,
                    '{"walrus":{"kind":"zz"}}' => false,
                    // The tag property is a string: an integer is not a tag, whatever it reads as.
                    '{"walrus":{"kind":2}}' => false,
                ],
            ),
        );
        foreach ([$blue, $red] as $json) {
            $written = json_decode($json, true);
            $this->assertEquals(expected: [$written, $written, $written], actual: $this->writtenBackByTheWritingModes($spec, $key, $json));
        }
    }

    /**
     * A `oneOf` of object branches where a branch is a class of its own — an inline object, an `allOf`
     * around a `$ref`, a `$ref` with keywords beside it. The deserializer builds the one class that
     * accepts the payload; the runtime validator then counted the branches again against that BUILT
     * object, where an inline branch spelled out as `{type: object, properties: …}` matched any object
     * of another class (the key it would have refused was dropped), and an `allOf` branch lost its
     * `$ref` half and matched any object. A valid payload was refused as matching two branches.
     *
     * Symfony is unasserted: its serializer builds the first member it can and reports that member's
     * gaps (README.support-matrix.md, "an object only a member whose class name does not sort first …"), a framework boundary that
     * differs between serializer releases.
     *
     * @param array<string, mixed> $plum the schema of `plum`
     * @param array<string, bool> $payloads
     */
    #[DataProvider('objectUnionBranchClassProvider')]
    public function testAnObjectUnionBranchIsJudgedAsItsOwnClass(array $plum, array $payloads): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['plum' => $plum]],
                'Olive' => [
                    'type' => 'object',
                    'properties' => ['stoat' => ['type' => 'integer']],
                    'required' => ['stoat'],
                ],
                'Teal' => [
                    'type' => 'object',
                    'properties' => ['marten' => ['type' => 'integer']],
                    'required' => ['marten'],
                ],
            ]],
        ];
        $key = 'object union branch class ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: $payloads,
                diverging: [GenerationMode::Symfony->value => array_fill_keys(array_keys($payloads), null)],
            ),
        );
    }

    /**
     * A `format: date-time` string beside TWO or more object branches — typed
     * `DateTimeImmutable|FoxA|FoxB|array` in yii3 — got `#[ToString]` before `#[ToDateTime]`: the guard
     * that keeps it off a union holding a generated class asked for exactly ONE class, so two let it
     * through. `ToString` emptied the object into `""`, the property was left unset, and the interpreter
     * and the nested validation saw no value: `{"hue":"zzq"}` was accepted and `{"tint":"a"}` held as
     * null. One object branch, a plain string and no string at all were already right.
     *
     * @param array<string, mixed> $property the schema of `fox`
     * @param array<string, bool> $payloads
     * @param list<string> $heldObjects payloads whose `fox` yii3 must hold as an object
     */
    #[DataProvider('dateBesideObjectBranchesProvider')]
    public function testADateBesideObjectBranchesKeepsTheObject(array $property, array $payloads, array $heldObjects): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['fox' => $property]]]],
        ];
        $key = 'date beside object branches ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads),
        );

        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Yii3, $key), GenerationMode::Yii3->value);
        foreach ($heldObjects as $json) {
            $payload = json_decode($json, true);
            $this->assertIsArray($payload);
            $input = (new Yii3Container())->hydrateValidatedInput(class: $fqcn, payload: $payload);
            $this->assertNotNull($input->getFox(), $json);
        }
    }

    /**
     * A union of generated classes BELOW the root — `Den.walrus: anyOf [$ref Red, $ref Blue]` reached
     * through `Probe.hyena` — had laravel-data add the FIRST member's rules at its path, while the
     * constructor built whichever member validates. A valid Blue was refused for Red's `shade: string`
     * or Red's `kind` enum. The member checks now follow the member the constructor picks; an unknown tag
     * is refused, not a `CannotCastEnum` 500. The root union was already right.
     *
     * Symfony is unasserted on a later member: its serializer builds the members of a union type in
     * class-name order, and whether it moves past the first depends on its version (README.support-matrix,
     * "an object only a member whose class name does not sort first … accepts").
     *
     * @param array<string, mixed>|null $hyena the schema of `hyena`, or null for `walrus` on the root
     * @param array<string, bool> $payloads
     * @param list<string> $laterMembers valid payloads of a later member, symfony left unasserted
     */
    #[DataProvider('unionOfClassesBelowTheRootProvider')]
    public function testAUnionOfClassesBelowTheRootChecksTheMemberItBuilds(?array $hyena, array $payloads, array $laterMembers): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $walrus = ['oneOf' => [$ref('Red'), $ref('Blue')]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => $hyena === null ? ['walrus' => $walrus] : ['hyena' => $hyena]],
                'Den' => ['type' => 'object', 'properties' => ['walrus' => $walrus]],
                'Red' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['Red']], 'tail' => ['type' => 'string']],
                    'required' => ['kind', 'tail'],
                ],
                'Blue' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['Blue']], 'wing' => ['type' => 'boolean']],
                    'required' => ['kind'],
                ],
                'Pale' => [
                    'type' => 'object',
                    'properties' => ['shade' => ['type' => 'string']],
                    'required' => ['shade'],
                ],
                'Deep' => [
                    'type' => 'object',
                    'properties' => ['shade' => ['type' => 'integer']],
                    'required' => ['shade'],
                ],
                'Vat' => ['type' => 'object', 'properties' => ['walrus' => ['anyOf' => [$ref('Pale'), $ref('Deep')]]]],
            ]],
        ];
        $key = 'union of classes below the root ' . md5((string)json_encode($spec));
        $diverging = [GenerationMode::Symfony->value => array_fill_keys($laterMembers, null)];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads, diverging: $diverging),
        );
        // Below the root the union is answered as on the root, message for message: the first member's
        // rules added a `Rule::enum` of its own there, and a Red without its `tail` got a second,
        // spurious "The selected hyena.walrus.kind is invalid." beside the union's report.
        if ($hyena !== null && array_key_exists('{"hyena":{"walrus":{"kind":"Red"}}}', $payloads)) {
            $rootSpec = $spec;
            $rootSpec['components']['schemas']['Probe']['properties'] = ['walrus' => $walrus];
            $rootKey = 'union of classes on the root ' . md5((string)json_encode($rootSpec));
            foreach (['{"kind":"Red"}', '{"kind":"Zzz"}', '{"kind":"Blue","wing":"x"}'] as $member) {
                $belowRoot = [];
                foreach ($this->laravelModeErrors(GenerationMode::LaravelData, $spec, $key, '{"hyena":{"walrus":' . $member . '}}') as $path => $messages) {
                    $belowRoot[$path] = $messages;
                }
                $onTheRoot = [];
                foreach ($this->laravelModeErrors(GenerationMode::LaravelData, $rootSpec, $rootKey, '{"walrus":' . $member . '}') as $path => $messages) {
                    // The sentence names the path from the body's root (5.0), one level deeper below it.
                    $onTheRoot['hyena.' . $path] = array_map(static fn(string $message): string => str_replace('field "walrus"', 'field "hyena".walrus', $message), $messages);
                }
                $this->assertSame(expected: $onTheRoot, actual: $belowRoot, message: $member);
            }
        }
    }

    /**
     * A list of an undiscriminated union COMPONENT — `shades: {type: array, items: $ref Shade}`,
     * `Shade: anyOf [$ref Red, $ref Blue]` — got laravel-data's `#[DataCollectionOf(Shade::class)]`.
     * `Shade` is an interface, not a Data class, and spatie resolves the attribute while it builds the
     * class's config, so every request was a `CannotFindDataClass` 500, `{}` included. The discriminated
     * union was already right.
     *
     * A list that holds valid items is not asserted in symfony and laravel without a discriminator: they
     * cannot build such an item, the README.support-matrix row on hydrating a union COMPONENT of objects
     * with no `discriminator`. laravel-data keeps the items as the decoded arrays.
     *
     * @param array<string, mixed> $shade the schema of `Shade`
     * @param array<string, bool> $payloads
     * @param list<GenerationMode> $notBuildingItems modes left out of the list of valid items
     */
    #[DataProvider('listOfAUnionComponentProvider')]
    public function testAListOfAUnionComponentIsUsable(array $shade, array $payloads, array $notBuildingItems): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'name' => ['type' => 'string'],
                    'shades' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Shade']],
                ]],
                'Shade' => $shade,
                'Red' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string'], 'tail' => ['type' => 'string']],
                    'required' => ['tail'],
                ],
                'Blue' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string'], 'wing' => ['type' => 'boolean']],
                    'required' => ['wing'],
                ],
            ]],
        ];
        $key = 'list of a union component ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads),
        );
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: ['{"shades":[{"kind":"Red","tail":"t"},{"kind":"Blue","wing":true}]}' => true],
                skippedModes: $notBuildingItems,
            ),
        );
    }

    /**
     * A free-form object spelled by an `allOf` — `allOf: [{type: object}]` — in a list item or a map
     * value, beside `null` or a scalar in an `anyOf`, has no class to build, so in the Laravel modes only
     * the raw-body check can tell a JSON list from it. That check knew an object by `type` and the
     * `anyOf` / `oneOf` branches alone, and for an item or value never asked whether a union beside a
     * scalar holds an object — `anyOf: [$ref Lynx, {type: string}]` as an item took `[1,2]` too:
     * `{"fox":[[1,2]]}` was accepted and written back as `[[1,2]]`.
     *
     * Symfony and yii3 take a JSON list for an object (README.support-matrix, "a JSON array for a `type:
     * object` property"); those payloads are not asserted there.
     *
     * @param array<string, mixed> $fox
     * @param array<string, bool> $payloads
     */
    #[DataProvider('freeFormObjectByAnAllOfProvider')]
    public function testAFreeFormObjectSpelledByAnAllOfIsNotAList(array $fox, array $payloads): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => ['fox' => $fox]];
        $spec['components']['schemas']['Lynx'] = ['type' => 'object', 'properties' => ['ear' => ['type' => 'string']]];
        $lists = array_filter(
            array: $payloads,
            callback: static fn(bool $accepted, string $json): bool => !$accepted && str_contains($json, '[1,2]'),
            mode: ARRAY_FILTER_USE_BOTH,
        );
        $unasserted = array_map(static fn(bool $accepted): ?bool => null, $lists);

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'free-form object by an allOf ' . md5((string)json_encode($fox)),
                payloads: $payloads,
                diverging: ['symfony' => $unasserted, 'yii3' => $unasserted],
            ),
        );
    }

    /**
     * A one-member `allOf` with something asserted or annotated BESIDE it is that member plus the
     * sibling, wherever it stands. Two spellings kept the wrapper and lost the member's rules: list items
     * `{allOf: [{$ref: Ochre}], description: …}` over a union component were a bare list in symfony
     * (no item class, no interpreter entry), and a property `{allOf: [{oneOf: […]}], nullable: true}`
     * (or `minProperties`) left yii3 holding an object branch as a raw array nobody checked. The bare
     * spellings beside them are the controls.
     *
     * @param array<string, mixed> $probe
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('allOfWrapperWithSiblingsProvider')]
    public function testAnAllOfWrapperWithSiblingsIsItsMemberPlusTheSiblings(array $probe, array $payloads, array $diverging = []): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['openapi'] = '3.0.3';
        $spec['components']['schemas'] = [
            'Probe' => ['type' => 'object', 'properties' => $probe],
            'Azure' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['hexagon']]]],
            'Amber' => [
                'type' => 'object',
                'required' => ['kind'],
                'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']], 'egret' => ['type' => 'integer', 'maximum' => 36]],
            ],
            'Ochre' => ['anyOf' => [['$ref' => '#/components/schemas/Azure'], ['$ref' => '#/components/schemas/Amber']]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'allOf wrapper with siblings ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A union whose class branches the PHP type cannot hold, reached through a wrapper. Until 2.15.163
     * symfony lost the branch's checks in three spellings: a property `{allOf: [$ref Crim]}` over a
     * union with a list member (typed `?array`, the class branch left "is an Ivory", which any raw
     * object passed); an array COMPONENT whose items are `{allOf: [$ref Scarlet]}` over a union
     * component (a bare list, no item checks at all); and an inline union branch `{type: object, allOf:
     * […]}` (only `type: object` kept, so it matched every object beside the other branch). The bare
     * spellings beside each are the controls.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool|null> $payloads
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('wrappedUnionBranchProvider')]
    public function testAUnionBranchReachedThroughAWrapperKeepsItsChecks(string $openapi, array $schemas, array $payloads, array $diverging = []): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['openapi'] = $openapi;
        $spec['components']['schemas'] = $schemas;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'wrapped union branch ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A union COMPONENT whose `oneOf` holds a direct member beside a branch that is itself a union —
     * `Olive: {oneOf: [{anyOf: [$ref Amber]}, $ref Scarlet]}` — has every class of both branches as a
     * member. The runtime read only the direct one: a payload only Amber accepts was refused for the
     * keys Scarlet requires, and one both accept was built as Scarlet alone, `lemur` dropped, instead of
     * refused for matching two `oneOf` branches. The one-member nested union also got no interface file,
     * so Amber implemented nothing the property could hold. Plain `$ref`s, an `allOf` wrapper and the
     * same union written on the property are the controls.
     *
     * Symfony's serializer builds an inline union's first class, so it sits out the spelling on the
     * property (README.support-matrix).
     *
     * @param array<string, mixed> $olive
     * @param array<string, bool|null> $payloads
     * @param list<GenerationMode> $skippedModes
     */
    #[DataProvider('unionComponentNestedBranchProvider')]
    public function testAUnionComponentKeepsTheMembersOfANestedUnionBranch(
        array $olive,
        bool $inline,
        bool $overlapping,
        array $payloads,
        array $skippedModes = [],
    ): void {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['openapi'] = '3.0.3';
        $spec['components']['schemas'] = [
            'Probe' => ['type' => 'object', 'properties' => ['crane' => $inline ? $olive : ['$ref' => '#/components/schemas/Olive']]],
            'Amber' => [
                'type' => 'object',
                'required' => ['macaw', 'lemur'],
                'properties' => ['macaw' => ['type' => 'string'], 'lemur' => ['type' => 'integer']],
            ],
            'Scarlet' => $overlapping
                ? ['type' => 'object', 'required' => ['macaw'], 'properties' => ['macaw' => ['type' => 'string']]]
                : ['type' => 'object', 'required' => ['ibis'], 'properties' => ['ibis' => ['type' => 'string']]],
            'Teal' => ['type' => 'object', 'required' => ['heron'], 'properties' => ['heron' => ['type' => 'string']]],
        ];
        if (!$inline) {
            $spec['components']['schemas']['Olive'] = $olive;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union component nested branch ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                skippedModes: $skippedModes,
            ),
        );
    }

    /**
     * A union COMPONENT whose branch is itself a union — an inline `anyOf` of two classes (`Shade:
     * {anyOf: [{anyOf: [$ref Amber, $ref Coral]}, $ref Scarlet]}`), a one-member wrapper (`{anyOf: [$ref
     * Amber]}`) or a `$ref` to another undiscriminated union component (`Mix`) — is built as the class a
     * payload matches, as a property, and in laravel as a list item. Laravel and laravel-data read only
     * bare `$ref` branches: the property stayed typed as the interface, and every payload the validator
     * accepted died on the "no discriminator" throw (laravel) or a TypeError (laravel-data). The same
     * nesting written on the property is the control; symfony's serializer builds an inline union's first
     * class (README.support-matrix), so it sits that one out.
     *
     * @param array<string, mixed> $fox
     * @param array<string, array<string, mixed>> $components
     * @param array<string, bool> $payloads
     * @param list<GenerationMode> $skippedModes
     */
    #[DataProvider('unionComponentOfNestedUnionsProvider')]
    public function testAUnionComponentOfNestedUnionsIsBuiltAsItsMatchingClass(
        array $fox,
        array $components,
        array $payloads,
        array $skippedModes = [],
    ): void {
        $closed = static fn(string $name, array $type): array => [
            'type' => 'object',
            'required' => [$name],
            'properties' => [$name => $type],
            'additionalProperties' => false,
        ];
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas'] = [
            'Probe' => ['type' => 'object', 'required' => ['fox'], 'properties' => ['fox' => $fox]],
            'Amber' => $closed('hue', ['type' => 'string']),
            'Coral' => $closed('tone', ['type' => 'integer']),
            'Scarlet' => $closed('shade', ['type' => 'boolean']),
        ] + $components;
        $key = 'union component of nested unions ' . md5((string)json_encode($spec));

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads, skippedModes: $skippedModes),
        );
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            foreach (array_keys(array_filter($payloads)) as $json) {
                $this->assertSame(expected: $json, actual: $this->writtenBack($mode, $spec, $key, (string)$json), message: $mode->value);
            }
        }
    }

    /**
     * A property spelled `allOf: [$ref Mauve]` over a MAP component (`Mauve: {type: object,
     * additionalProperties: …}`) is the map the bare `$ref` names: same value class or enum, same PHP
     * type, same constraints. The wrapped spelling was typed `array<string, mixed>` and its values went
     * unchecked — the runtime kept only the target's own `type: object`, symfony emitted no constraint,
     * laravel and laravel-data built no value class and ruled `'ibis.*'` nothing. `emu`, the bare `$ref`
     * beside it, is the control and pins what the short spelling always did.
     *
     * @param array<string, array<string, mixed>> $components
     * @param array<string, mixed> $ibis
     * A non-object value or item of a container of classes is the framework boundary of
     * README.support-matrix.md ("a non-object ITEM of a list or map of DTOs"), for both spellings alike.
     *
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('mapBehindASingleRefAllOfProvider')]
    public function testAMapBehindASingleRefAllOfIsTheMapItsReferenceNames(
        array $components,
        array $ibis,
        array $payloads,
        array $diverging = [],
    ): void {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['openapi'] = '3.0.3';
        $spec['components']['schemas'] = [
            'Probe' => ['type' => 'object', 'properties' => ['ibis' => $ibis, 'emu' => ['$ref' => '#/components/schemas/Mauve']]],
        ] + $components;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'map behind a single-ref allOf ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * An `allOf` part that is itself an `allOf` is flattened into the class the outer one builds, as many
     * levels down as it is written: `{allOf: [{type: object, allOf: [{properties: {kiwi}, required:
     * [kiwi]}]}]}` is the object of a required integer `kiwi`. The inner part was not merged, so the class
     * had no properties: symfony, yii3 and the runtime accepted `{"kiwi": "x"}`, symfony and yii3 an
     * object without `kiwi`, and yii3 died on `toOpenApiValidationPayload()` of the empty class.
     *
     * @param array<string, mixed> $q
     */
    #[DataProvider('nestedAllOfPartProvider')]
    public function testAnAllOfPartThatIsAnAllOfIsFlattenedIntoTheClass(array $q): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => ['q' => $q]];
        $spec['components']['schemas']['Kiwi'] = ['type' => 'object', 'properties' => ['kiwi' => ['type' => 'integer']], 'required' => ['kiwi']];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'nested allOf part ' . md5((string)json_encode($q)),
                payloads: [
                    '{"q":{"kiwi":1}}' => true,
                    '{"q":{"kiwi":1,"extra":true}}' => true,
                    '{"q":{"kiwi":"x"}}' => false,
                    '{"q":{}}' => false,
                    '{"q":5}' => false,
                ],
            ),
        );
    }

    /**
     * A class composed of nothing it could hold — `{properties: {}}`, an `allOf` of such parts, one
     * beside a `$ref` to one — answers every payload in every mode. Yii3 wrote no
     * `toOpenApiValidationPayload()` for a class of no properties and nothing to interpret, which its
     * own `getData()` calls: any object for it was a 500.
     */
    public function testAClassComposedOfNothingAnswersInEveryMode(): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'lark' => ['allOf' => [['allOf' => [['properties' => []]]], ['properties' => []]]],
            'wren' => ['allOf' => [['$ref' => '#/components/schemas/Hollow'], ['properties' => []]]],
            'kite' => ['$ref' => '#/components/schemas/Hollow'],
        ]];
        $spec['components']['schemas']['Hollow'] = ['properties' => []];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'class composed of nothing',
                payloads: [
                    '{"lark":{}}' => true,
                    '{"lark":{"any":1}}' => true,
                    '{"wren":{}}' => true,
                    '{"kite":{"any":"x"}}' => true,
                    '{}' => true,
                ],
            ),
        );
    }

    /**
     * A property, list item or map value typed as a union COMPONENT of classes with no `discriminator`
     * (`Shade: {anyOf: [$ref Zebra, $ref Ant]}`) is held in symfony mode as the decoded object, checked
     * against the members by the callback. It was the union's interface — `?Shade $shade`, `array<Shade>`
     * — which the serializer cannot build, so every object was refused, valid ones included, and only
     * `{}` or an empty list got through; a list of lists of it, typed `mixed` below, checked nothing.
     * Every mode answers the table the same way.
     */
    public function testAnUndiscriminatedUnionComponentIsUsableWhereverItSits(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Zebra' => ['type' => 'object', 'properties' => ['stripe' => ['type' => 'integer']], 'required' => ['stripe']],
                'Ant' => ['type' => 'object', 'properties' => ['leg' => ['type' => 'integer']], 'required' => ['leg']],
                'Shade' => ['anyOf' => [$ref('Zebra'), $ref('Ant')]],
                'Hue' => ['oneOf' => [$ref('Zebra'), $ref('Ant')]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'shade' => $ref('Shade'),
                    'hue' => $ref('Hue'),
                    'herd' => ['type' => 'array', 'items' => $ref('Shade')],
                    'flock' => ['type' => 'array', 'items' => $ref('Hue')],
                    'hues' => ['type' => 'object', 'additionalProperties' => $ref('Shade')],
                    'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ref('Shade')]],
                ]],
            ]],
        ];
        $key = 'undiscriminated union component held as the decoded object';

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: [
                    '{"shade":{"leg":1}}' => true,
                    '{"shade":{"stripe":1}}' => true,
                    '{"shade":{"stripe":1,"leg":2}}' => true,
                    '{"shade":{}}' => false,
                    '{"shade":{"stripe":"x"}}' => false,
                    '{"shade":5}' => false,
                    '{"hue":{"leg":1}}' => true,
                    '{"hue":{"stripe":1,"leg":2}}' => false,
                    '{"herd":[{"leg":1}]}' => true,
                    '{"herd":[{"leg":1},{"stripe":2}]}' => true,
                    '{"herd":[{}]}' => false,
                    '{"herd":[{"stripe":"x"}]}' => false,
                    '{"flock":[{"leg":1}]}' => true,
                    '{"flock":[{"stripe":1,"leg":2}]}' => false,
                    '{"hues":{"ka":{"leg":1},"kb":{"stripe":2}}}' => true,
                    '{"hues":{"ka":{}}}' => false,
                    '{"rows":[[{"leg":1}],[{"stripe":2}]]}' => true,
                    '{"rows":[[{}]]}' => false,
                    // Neighbours: nothing, and empty containers.
                    '{}' => true,
                    '{"herd":[]}' => true,
                    '{"hues":{}}' => true,
                ],
            ),
        );

        // A union of INLINE members beside the object's own keywords, `nullable` beside the reference:
        // the null it admits matched both untyped members, refused as matching more than one. Symfony
        // only — the others are warned about this shape at generation time (UnhydratableUnionParityTest).
        $contact = [
            'type' => 'object',
            'required' => ['kind', 'value'],
            'additionalProperties' => false,
            'properties' => ['kind' => ['type' => 'string', 'enum' => ['mail', 'phone']], 'value' => ['type' => 'string']],
            // `type: object` makes each arm a member class; without it the arms only narrow Shade's own
            // properties and Shade is one class (`testAnObjectBesideAnAnyOfOfPropertyFragmentsIsOneClass`).
            'oneOf' => [
                ['type' => 'object', 'properties' => ['kind' => ['enum' => ['mail']], 'value' => ['format' => 'email']]],
                ['type' => 'object', 'properties' => ['kind' => ['enum' => ['phone']], 'value' => ['pattern' => '^[0-9]{7,15}$']]],
            ],
        ];
        $inlineSpec = $spec;
        $inlineSpec['components']['schemas']['Shade'] = $contact;
        $inlineSpec['components']['schemas']['Probe']['properties'] = [
            'shade' => $ref('Shade') + ['nullable' => true],
            'herd' => ['type' => 'array', 'items' => $ref('Shade')],
            'hues' => ['type' => 'object', 'additionalProperties' => $ref('Shade')],
        ];
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $inlineSpec,
                key: $key . ' with inline members',
                payloads: [
                    '{"shade":{"kind":"mail","value":"a@b.co"}}' => true,
                    '{"shade":{"kind":"phone","value":"1234567"}}' => true,
                    '{"shade":{"kind":"mail","value":"zz"}}' => false,
                    '{"shade":{"kind":"mail","value":"a@b.co","x":1}}' => false,
                    '{"shade":null}' => true,
                    '{"herd":[{"kind":"phone","value":"1234567"}]}' => true,
                    '{"herd":[{"kind":"phone"}]}' => false,
                    '{"hues":{"ka":{"kind":"mail","value":"a@b.co"}}}' => true,
                    '{"hues":{"ka":{"kind":"fax","value":"1"}}}' => false,
                ],
                skippedModes: [GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData, GenerationMode::Yii3],
            ),
        );

        // The decoded objects, as the payload carried them.
        $dto = $this->payloadOutcome(
            mode: GenerationMode::Symfony,
            fqcn: $this->generate($spec, $this->namespaceFor(GenerationMode::Symfony, $key), GenerationMode::Symfony->value),
            json: '{"shade":{"leg":1},"herd":[{"stripe":2},{"leg":3}]}',
            symfonyContext: self::SYMFONY_REQUEST_PAYLOAD_CONTEXT,
        )->dto;
        $this->assertIsObject($dto);
        $this->assertSame(expected: ['leg' => 1], actual: $dto->getShade());
        $this->assertSame(expected: [['stripe' => 2], ['leg' => 3]], actual: $dto->getHerd());

        // The interface stays in the type: a DTO built by hand — a response — still holds a member, and
        // the callback judges it as the payload it reports.
        $namespace = $this->namespaceFor(GenerationMode::Symfony, $key);
        $probeClass = $namespace . '\Probe';
        $zebraClass = $namespace . '\Zebra';
        $antClass = $namespace . '\Ant';
        $built = new $probeClass();
        $built->setShade(new $zebraClass(stripe: 1));
        $built->setHue(new $antClass(leg: 2));
        $built->setHerd([new $antClass(leg: 3), ['stripe' => 4]]);
        $this->assertCount(
            expectedCount: 0,
            haystack: Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($built),
        );
        $built->setHerd([['stripe' => 'x']]);
        $this->assertNotCount(
            expectedCount: 0,
            haystack: Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($built),
        );
    }

    /**
     * A list item or map value of a union COMPONENT of classes with no `discriminator` (`shades: {items:
     * $ref Shade}`, `Shade: {anyOf: [$ref Olive, $ref Teal]}`) is built in laravel mode as the member it
     * matches — the first under `anyOf` — as a property of that type has been since 2.15.153. The item
     * still went to the generator's own "union with no discriminator" `RuntimeException`, a 500 for
     * every valid non-empty list. laravel-data holds such items as the decoded arrays
     * (README.support-matrix, "hydration of a union COMPONENT").
     */
    public function testAListOrMapOfAUnionComponentIsBuiltAsItsMatchingMemberInLaravel(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Olive' => ['type' => 'object', 'properties' => ['leaf' => ['type' => 'string']], 'required' => ['leaf']],
                'Teal' => ['type' => 'object', 'properties' => ['fin' => ['type' => 'integer']], 'required' => ['fin']],
                'Shade' => ['anyOf' => [$ref('Olive'), $ref('Teal')]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'shades' => ['type' => 'array', 'items' => $ref('Shade')],
                    'hues' => ['type' => 'object', 'additionalProperties' => $ref('Shade')],
                    'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ref('Shade')]],
                    'tint' => $ref('Shade'),
                ]],
            ]],
        ];
        $key = 'list or map of a union component';

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: [
                    '{"shades":[{"fin":2}]}' => true,
                    '{"shades":[{"leaf":"x"},{"fin":2}]}' => true,
                    '{"shades":[{}]}' => false,
                    '{"shades":[{"fin":"x"}]}' => false,
                    '{"hues":{"ka":{"fin":2},"kb":{"leaf":"x"}}}' => true,
                    '{"hues":{"ka":{}}}' => false,
                    '{"rows":[[{"fin":2}],[{"leaf":"x"}]]}' => true,
                    '{"rows":[[{}]]}' => false,
                    // Neighbours: the property, and an empty list.
                    '{"tint":{"fin":2}}' => true,
                    '{"shades":[]}' => true,
                ],
                skippedModes: [GenerationMode::Runtime, GenerationMode::LaravelData, GenerationMode::Yii3],
            ),
        );

        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Laravel, $key), GenerationMode::Laravel->value);
        $shortName = static fn(mixed $member): ?string => is_object($member) ? substr(strrchr($member::class, '\\') ?: $member::class, 1) : null;
        $dto = $this->payloadOutcome(
            mode: GenerationMode::Laravel,
            fqcn: $fqcn,
            json: '{"shades":[{"fin":2},{"leaf":"x"},{"leaf":"y","fin":3}],"hues":{"ka":{"fin":2},"kb":{"leaf":"x"}},"rows":[[{"fin":2}]],"tint":{"fin":2}}',
        )->dto;
        $this->assertIsObject($dto);
        $this->assertSame(expected: ['Teal', 'Olive', 'Olive'], actual: array_map($shortName, $dto->getShades()));
        $this->assertSame(expected: ['ka' => 'Teal', 'kb' => 'Olive'], actual: array_map($shortName, $dto->getHues()));
        $this->assertSame(expected: [['Teal']], actual: array_map(static fn(array $row): array => array_map($shortName, $row), $dto->getRows()));
        $this->assertSame(expected: 'Teal', actual: $shortName($dto->getTint()));
        $this->assertSame(
            expected: '{"shades":[{"fin":2},{"leaf":"x"}],"hues":{"ka":{"fin":2}}}',
            actual: $this->writtenBack(GenerationMode::Laravel, $spec, $key, '{"shades":[{"fin":2},{"leaf":"x"}],"hues":{"ka":{"fin":2}}}'),
        );
    }

    /**
     * A list ITEM that is an object behind a composition — `items: {allOf: [{type: object, …}]}`,
     * `items: {anyOf: [{type: object, …}, {type: null}]}` — is an object with its own class, as the
     * same schema as a property or a map value always was. It got none: the item was declared `mixed`
     * and kept as the decoded array, so an empty object item `{}` was written back as `[]`, in every
     * mode that writes one, and a list where the object belonged was held as one.
     *
     * The item is then a DTO like any other, with the limits README.support-matrix gives a list of DTOs:
     * a non-object item in symfony ("a non-object ITEM of a list or map of DTOs"), a `null`
     * item in laravel-data ("a `null` ITEM of a nullable list of DTOs").
     */
    public function testAComposedObjectItemHasItsOwnClass(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $object = ['type' => 'object', 'properties' => ['red' => ['type' => 'string']]];
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'leaves' => ['type' => 'array', 'items' => ['anyOf' => [$object, ['type' => 'null']]]],
            'stems' => ['type' => 'array', 'items' => ['allOf' => [$object]]],
            'twigs' => ['type' => 'array', 'items' => ['oneOf' => [$object]]],
            // The controls: the same object as a property, as a map value and as a plain item.
            'petal' => ['allOf' => [$object]],
            'roots' => ['type' => 'object', 'additionalProperties' => ['allOf' => [$object]]],
            'bark' => ['type' => 'array', 'items' => $object],
        ]];
        $key = 'composed object item';

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: $key,
                payloads: [
                    '{"stems":[{}]}' => true,
                    '{"stems":[{"red":"a"}]}' => true,
                    '{"stems":[{"red":1}]}' => false,
                    '{"stems":[5]}' => false,
                    '{"leaves":[{},null]}' => true,
                    '{"leaves":[{"red":1}]}' => false,
                    '{"twigs":[{"red":"a"}]}' => true,
                    '{"twigs":[{"red":1}]}' => false,
                    '{"petal":{}}' => true,
                    '{"roots":{"ka":{}}}' => true,
                    '{"bark":[{}]}' => true,
                    '{"bark":[5]}' => false,
                ],
                diverging: [
                    'symfony' => ['{"stems":[5]}' => null, '{"bark":[5]}' => null],
                    'laravel-data' => ['{"leaves":[{},null]}' => false],
                ],
            ),
        );

        $written = ['{"stems":[{}]}', '{"stems":[{"red":"a"}]}', '{"leaves":[{}]}', '{"twigs":[{}]}', '{"petal":{}}', '{"roots":{"ka":{}}}', '{"bark":[{}]}'];
        foreach ($written as $json) {
            $this->assertSame(expected: $json, actual: $this->runtimeRoundTrip($spec, $key, $json));
            foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
                $this->assertSame(
                    expected: $json,
                    actual: $this->writtenBack($mode, $spec, $key, $json),
                    message: $mode->value,
                );
            }
        }

        // Symfony and yii3 write nothing back: the item they hold is the class, not an array.
        foreach ([GenerationMode::Symfony, GenerationMode::Yii3] as $mode) {
            $this->generate($spec, $this->namespaceFor($mode, $key), $mode->value);
            foreach (['Stems', 'Leaves', 'Twigs'] as $name) {
                $this->assertTrue(
                    condition: class_exists($this->namespaceFor($mode, $key) . '\Probe' . $name . 'Item'),
                    message: $mode->value . ' ' . $name,
                );
            }
        }
    }

    /**
     * A JSON list is not an object, also where the object is spelled by an `allOf`: a list item or a
     * map value `{allOf: [{type: object}]}`, the same inside an `anyOf` beside `null`. The runtime read
     * only `type` and the `anyOf` / `oneOf` branches to know that a value had to be an object, never an
     * `allOf`, and took `[1, 2]` for one.
     *
     * Symfony and yii3 build the object before anything sees the raw body, and take a JSON list for an
     * object everywhere: README.support-matrix, "a JSON array for a `type: object` property". Those
     * payloads are not asserted there, nor a scalar item of a list of DTOs ("a non-object ITEM of a
     * list or map of DTOs"); laravel-data refuses a `null` one ("a `null` ITEM of a nullable list of
     * DTOs").
     *
     * @param array<string, mixed> $fox
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging mode => payloads it answers otherwise
     */
    #[DataProvider('objectOnlyByAllOfProvider')]
    public function testAnObjectSpelledByAnAllOfIsNotAList(array $fox, array $payloads, array $diverging = []): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => ['fox' => $fox]];
        $builtFirst = [];
        foreach (array_keys($payloads) as $json) {
            if (preg_match('/\[\[|"a":\[|"fox":\[1|\[5\]/', $json) === 1) {
                $builtFirst[$json] = null;
            }
        }
        $diverging += ['symfony' => [], 'yii3' => [], 'laravel-data' => []];
        $diverging['symfony'] += $builtFirst;
        $diverging['yii3'] += $builtFirst;
        if (array_key_exists('{"fox":[null]}', $payloads)) {
            $diverging['laravel-data'] += ['{"fox":[null]}' => false];
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'object by allOf ' . md5((string)json_encode($fox)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A union COMPONENT whose member is an alias (`Alias: {$ref: Hen}`) checks the member as the class
     * the alias names. The alias gets no class of its own, and symfony's branch marker named it, so
     * every object was refused as matching no branch while the DTO held a `Hen`. The same alias in an
     * inline union already resolved, and is the neighbour pinned here.
     */
    public function testAnAliasMemberOfAUnionComponentIsTheClassItNames(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'fox' => ['$ref' => '#/components/schemas/Mix'],
                            'owl' => ['oneOf' => [
                                ['$ref' => '#/components/schemas/Alias'],
                                ['type' => 'array', 'items' => ['type' => 'integer']],
                            ]],
                        ],
                    ],
                    'Hen' => ['type' => 'object', 'properties' => ['tern' => ['type' => 'string']]],
                    'Alias' => ['$ref' => '#/components/schemas/Hen'],
                    'Mix' => ['oneOf' => [
                        ['$ref' => '#/components/schemas/Alias'],
                        ['type' => 'array', 'items' => ['type' => 'integer']],
                    ]],
                ],
            ],
        ];
        $payloads = [];
        foreach (['fox', 'owl'] as $field) {
            $payloads += [
                sprintf('{"%s":{"tern":"x"}}', $field) => true,
                sprintf('{"%s":[1]}', $field) => true,
                sprintf('{"%s":{"tern":1}}', $field) => false,
                sprintf('{"%s":["a"]}', $field) => false,
            ];
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'alias member of a union component', payloads: $payloads),
        );
    }

    /**
     * A component that writes no keyword (`Anything: {}`, `Desc: {description: …}`) admits any JSON
     * value, as the inline `{}` does, and is `mixed` like it. It used to be an empty final class: symfony
     * refused an object in a union with it and wrote `3` back as `[]`, yii3 died calling a method the
     * class did not have, and a list matched no branch but the array one, so a `oneOf` let it through.
     */
    public function testAKeywordlessComponentAdmitsAnyValue(): void
    {
        $components = [
            'Anything' => [],
            'Desc' => ['description' => 'anything'],
        ];
        $direct = self::probeSpec(['$ref' => '#/components/schemas/Anything']);
        $direct['components']['schemas']['Probe']['required'] = [];
        $direct['components']['schemas']['Probe']['properties']['owl'] = ['$ref' => '#/components/schemas/Desc'];
        $direct['components']['schemas'] += $components;
        $directPayloads = [
            '{"f":3}' => true,
            '{"f":"x"}' => true,
            '{"f":{"vole":false}}' => true,
            '{"f":[1]}' => true,
            '{"owl":"x"}' => true,
            '{"owl":{"a":1}}' => true,
            '{"owl":2.5}' => true,
        ];
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $direct, key: 'keywordless component', payloads: $directPayloads),
        );
        foreach (GenerationMode::cases() as $mode) {
            $fqcn = $this->generate($direct, $this->namespaceFor($mode, 'keywordless component'), $mode->value);
            $listed = scandir(dirname((string)(new ReflectionClass($fqcn))->getFileName()));
            $this->assertIsArray($listed);
            $this->assertNotContains('Anything.php', $listed, $mode->value);
            $this->assertNotContains('Desc.php', $listed, $mode->value);
            // yii3 spells `mixed` as the union of the JSON types, for its hydrator.
            $this->assertContains(
                needle: (string)(new ReflectionProperty($fqcn, 'f'))->getType(),
                haystack: ['mixed', 'array|string|int|float|bool|null'],
                message: $mode->value,
            );
        }
        // Both keys present: laravel-data writes an absent optional key back as null.
        foreach (['{"f":3,"owl":"x"}', '{"f":{"vole":false},"owl":{"a":1}}', '{"f":[1],"owl":2.5}'] as $json) {
            $this->assertSame(
                expected: array_fill(0, 3, json_decode($json, true)),
                actual: $this->writtenBackByTheWritingModes($direct, 'keywordless component', $json),
                message: $json,
            );
        }

        // Symfony holds the decoded value itself, not an empty object.
        $symfonyDto = $this->payloadOutcome(
            mode: GenerationMode::Symfony,
            fqcn: $this->generate($direct, $this->namespaceFor(GenerationMode::Symfony, 'keywordless component'), 'symfony'),
            json: '{"f":3,"owl":{"a":1}}',
            symfonyContext: self::SYMFONY_REQUEST_PAYLOAD_CONTEXT,
        )->dto;
        $this->assertIsObject($symfonyDto);
        $this->assertSame(3, (new ReflectionProperty($symfonyDto, 'f'))->getValue($symfonyDto));
        $this->assertSame(['a' => 1], (new ReflectionProperty($symfonyDto, 'owl'))->getValue($symfonyDto));

        // In a union beside an array: a list matches both branches, so `oneOf` refuses it.
        $union = self::probeSpec(['oneOf' => [['$ref' => '#/components/schemas/Anything'], ['type' => 'array']]]);
        $union['components']['schemas'] += $components;
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $union,
                key: 'keywordless component in a union',
                payloads: [
                    '{"f":{"vole":false}}' => true,
                    '{"f":3}' => true,
                    '{"f":"x"}' => true,
                    '{"f":[1]}' => false,
                    '{"f":[]}' => false,
                ],
            ),
        );
    }

    /**
     * A union COMPONENT reached through a property `$ref`, with a member `{$ref: Hen, properties: {…}}`:
     * both the reference and its siblings judge an object. yii3 holds the object as the decoded array,
     * and beside a `null` member the branch went to a `Hen` class the property never holds — every
     * object passed. The union without `null` (`a`), without `bool` (`c`, the class is built) and the
     * same union inline (`bee`) already refused, and are the neighbours pinned here.
     */
    public function testARefWithSiblingsMemberOfAUnionComponentIsChecked(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $henWithSibling = $ref('Hen') + ['properties' => ['yak' => ['type' => 'number']]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'a' => $ref('Mixa'),
                            'b' => $ref('Mixb'),
                            'c' => $ref('Mixc'),
                            'd' => $ref('Mixd'),
                            'bee' => ['oneOf' => [['type' => 'string'], ['type' => 'boolean'], $henWithSibling, ['type' => 'null']]],
                        ],
                    ],
                    'Hen' => [
                        'type' => 'object',
                        'properties' => [
                            'tern' => ['type' => 'string', 'maxLength' => 2],
                            'lark' => ['type' => 'integer', 'enum' => [-36]],
                            'wren' => ['type' => 'number'],
                        ],
                    ],
                    'Mixa' => ['oneOf' => [['type' => 'string'], ['type' => 'boolean'], $henWithSibling]],
                    'Mixb' => ['oneOf' => [['type' => 'boolean'], $henWithSibling, ['type' => 'null']]],
                    'Mixc' => ['oneOf' => [['type' => 'string'], $henWithSibling, ['type' => 'null']]],
                    'Mixd' => ['oneOf' => [['type' => 'string'], ['type' => 'boolean'], $henWithSibling, ['type' => 'null']]],
                ],
            ],
        ];
        $payloads = [];
        foreach (['a', 'b', 'c', 'd', 'bee'] as $field) {
            $payloads += [
                sprintf('{"%s":{"tern":"ab","lark":-36}}', $field) => true,
                sprintf('{"%s":{"tern":"abc"}}', $field) => false,
                sprintf('{"%s":{"lark":36}}', $field) => false,
                sprintf('{"%s":{"wren":null}}', $field) => false,
                sprintf('{"%s":{"yak":"x"}}', $field) => false,
            ];
        }
        foreach (['b', 'd', 'bee'] as $field) {
            $payloads += [sprintf('{"%s":null}', $field) => true, sprintf('{"%s":true}', $field) => true];
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'ref with siblings member of a union component', payloads: $payloads),
        );
    }

    /**
     * The same member in a union of objects only (`Duo`), which yii3 types by an interface and holds as
     * the decoded array: `{$ref: Teal, required: [zebu]}` was checked as a class never built, so an
     * object that matched neither member, or both, passed. The inline list of the same union (`herd`)
     * already refused, and is the neighbour pinned here.
     */
    public function testARefWithSiblingsMemberOfAUnionOfObjectsIsChecked(): void
    {
        $duo = ['oneOf' => [
            ['type' => 'object', 'properties' => ['marten' => ['type' => 'integer']]],
            ['$ref' => '#/components/schemas/Teal', 'required' => ['zebu']],
        ]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'fox' => ['$ref' => '#/components/schemas/Duo'],
                            'herd' => ['type' => 'array', 'items' => $duo],
                        ],
                    ],
                    'Teal' => ['type' => 'object', 'properties' => ['zebu' => ['type' => 'integer']]],
                    'Duo' => $duo,
                ],
            ],
        ];
        $payloads = [
            '{"fox":{"marten":1}}' => true,
            '{"fox":{"marten":"x"}}' => false,
            '{"fox":{"marten":1,"zebu":2}}' => false,
            '{"herd":[{"marten":1}]}' => true,
            '{"herd":[{"marten":"x"}]}' => false,
            '{"herd":[{"marten":1,"zebu":2}]}' => false,
        ];

        $this->assertSame(
            expected: [],
            // laravel and laravel-data cannot hydrate an undiscriminated union of classes at all
            // (UnhydratableUnionParityTest).
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'ref with siblings member of a union of objects',
                payloads: $payloads,
                skippedModes: [GenerationMode::Laravel, GenerationMode::LaravelData],
            ),
        );
    }

    /**
     * A union component that carries object keywords beside its `oneOf` (`Shade: {type: object,
     * required: [kind], properties: {…}, oneOf: [{…}, {…}]}`). yii3 checked the decoded array against
     * the members alone, so `value` passed as a string; and `nullable` beside the reference became a
     * `null` member which the members of object keywords alone matched as well — null was refused as
     * matching more than one branch.
     */
    public function testAUnionComponentKeepsItsObjectKeywords(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'shade' => ['$ref' => '#/components/schemas/Shade', 'nullable' => true],
                            'plain' => ['$ref' => '#/components/schemas/Shade'],
                            'herd' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Shade']],
                        ],
                    ],
                    'Shade' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string'], 'value' => ['type' => 'integer']],
                        'oneOf' => [
                            ['properties' => ['kind' => ['enum' => ['phone']]], 'required' => ['value']],
                            ['properties' => ['kind' => ['enum' => ['mail']]]],
                        ],
                    ],
                ],
            ],
        ];
        $payloads = [
            '{"shade":null}' => true,
            '{"plain":null}' => false,
        ];
        foreach (['shade', 'plain'] as $field) {
            $payloads += [
                sprintf('{"%s":{"kind":"mail"}}', $field) => true,
                sprintf('{"%s":{"kind":"phone","value":1}}', $field) => true,
                sprintf('{"%s":{"kind":"phone"}}', $field) => false,
                sprintf('{"%s":{"value":1}}', $field) => false,
                sprintf('{"%s":{"value":"x","kind":"mail"}}', $field) => false,
            ];
        }
        $payloads += [
            '{"herd":[{"kind":"mail","value":1}]}' => true,
            '{"herd":[{"value":"x","kind":"mail"}]}' => false,
        ];

        $this->assertSame(
            expected: [],
            // Only symfony and yii3 hydrate an undiscriminated union of classes; the other modes refuse
            // it by design (UnhydratableUnionParityTest).
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union component with object keywords',
                payloads: $payloads,
                skippedModes: [GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData],
            ),
        );
    }

    /**
     * A union branch that is a `$ref` with sibling keywords is a class of its own (it extends the
     * target). Beside a member that admits an object — a map, a free-form object, an untyped branch —
     * the branch cannot be marked "is that class": a payload the class refuses stays the raw array the
     * map took, and only the spelling can still refuse it. The spelling was the siblings alone: the
     * target's `required`, types and lengths were gone, and an enum sibling had moved into an enum
     * class, so `{"bison":{"tern":5}}` and `{"bison":{"raven":3}}` were accepted as the array member.
     *
     * The member beside it was counted as admitting an object by its top-level `type` only: a scalar
     * spelled `allOf: [{type: string}]` or `oneOf: [string, integer]` counted as one, the union was
     * never marked, and the lossy spelling decided — `{"bison":{"tern":"c0"}}` passed `maxLength: 1`.
     *
     * @param array<string, mixed> $bison
     * @param array<string, mixed> $sienna
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging mode => payloads it answers otherwise
     */
    #[DataProvider('refWithSiblingsBesideAnObjectMemberProvider')]
    public function testARefWithSiblingsBranchBesideAnObjectMemberKeepsItsTarget(array $bison, array $sienna, array $payloads, array $diverging = []): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas'] = [
            'Probe' => ['type' => 'object', 'properties' => ['bison' => $bison]],
            'Sienna' => $sienna,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'ref with siblings beside an object member ' . md5((string)json_encode([$bison, $sienna])),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A property spelled only `allOf: [{type: object}]` is typed `array` and holds any JSON object. The
     * runtime read the top-level `type` and the `anyOf` / `oneOf` branches to know a value may be an
     * object, never a top-level `allOf`, and refused every object: 'param "bark" expects array, got
     * object'. A list and a scalar stay refused, and so does an object under an `allOf` that also
     * names a non-object type.
     *
     * @param array<string, mixed> $bark
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging mode => payloads it answers otherwise
     */
    #[DataProvider('objectByAllOfAloneProvider')]
    public function testAnObjectSpelledByAnAllOfAloneHoldsAnyObject(array $bark, array $payloads, array $diverging = []): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas'] = ['Probe' => ['type' => 'object', 'properties' => ['bark' => $bark]]];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'object by allOf alone ' . md5((string)json_encode($bark)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A union of `$ref` classes is one value; JSON Schema applies every keyword beside the `oneOf` /
     * `anyOf` to that same value. Three shapes of that were lost:
     *
     * - `type: object` beside an inline discriminated union stopped the union from being hoisted into
     *   an interface with a discriminator map. Symfony then built a member by guessing and refused the
     *   valid payload ("discriminator kind must match concrete class"); yii3 counted both members as a
     *   match ("more than one allowed oneOf branch") — its interpreter read the discriminator only when
     *   exactly one branch matched.
     * - own `properties` / `required` beside the union were not checked: symfony and yii3 dropped them
     *   from the constraint of a `$ref` to a discriminated component, laravel and laravel-data from an
     *   inline union, and the runtime refused every payload of an undiscriminated union component.
     * - a union component with a `{type: 'null'}` member got a second null branch in yii3, so `null`
     *   matched two `oneOf` branches and was refused.
     *
     * @param array<string, mixed> $schemas the components; `Probe` is the class under test
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging mode => payloads it answers otherwise
     */
    #[DataProvider('unionSiblingsProvider')]
    public function testKeywordsBesideAUnionOfClassesApplyToTheValue(array $schemas, array $payloads, array $diverging = []): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas'] = $schemas;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union siblings ' . md5((string)json_encode($schemas)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * What becomes of a key only the union's own `properties` name, once the payload passed. The value
     * is typed as the member the tag names, which has no slot for it: a slot would take a wrapper
     * class around the member, which the generator does not write. So the key is checked and then
     * dropped by laravel and laravel-data — README.support-matrix, "a property beside a union of
     * classes". The runtime keeps it: a component's members are generated as subclasses of it and
     * inherit the property, and an inline union's member keeps the keys it was sent beside its own.
     */
    public function testAKeyOnlyBesideAUnionOfClassesIsCheckedThenDropped(): void
    {
        $member = static fn(string $own): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string'], $own => ['type' => 'boolean']],
        ];
        $union = [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']];
        $discriminator = ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']];
        $own = ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]];
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas'] = [
            'Probe' => ['type' => 'object', 'properties' => [
                'plain' => ['$ref' => '#/components/schemas/Pet'],
                'inline' => [...$own, 'oneOf' => $union, 'discriminator' => $discriminator],
            ]],
            'Pet' => [...$own, 'oneOf' => $union, 'discriminator' => $discriminator],
            'Cat' => $member('purr'),
            'Dog' => $member('bark'),
        ];

        $kept = ['inline' => ['kind' => 'dog', 'bark' => true, 'value' => 5]];
        $dropped = ['inline' => ['kind' => 'dog', 'bark' => true]];
        $this->assertEquals(
            expected: [$kept, $dropped, $dropped],
            actual: $this->writtenBackByTheWritingModes($spec, 'key beside a union', '{"inline":{"kind":"dog","bark":true,"value":5}}'),
        );
        $this->assertEquals(
            expected: [['plain' => ['kind' => 'cat', 'value' => 5]], ['plain' => ['kind' => 'cat']], ['plain' => ['kind' => 'cat']]],
            actual: $this->writtenBackByTheWritingModes($spec, 'key beside a union', '{"plain":{"kind":"cat","value":5}}'),
        );
    }

    /**
     * Laravel asks the raw body whether a `type: object` arrived as a JSON list, at every path in
     * `OPENAPI_OBJECT_PATHS`. The paths stopped one container below the property: an object two or more
     * containers down (`items.items`, `additionalProperties.items`, `additionalProperties.additionalProperties`,
     * `items.additionalProperties`, an item with properties) got none, so `[[[1]]]` was taken as the
     * object and written back keyed by index.
     *
     * @param array<string, bool> $payloads
     */
    #[DataProvider('deepObjectShapeProvider')]
    public function testAnObjectSeveralContainersDownRefusesAJsonList(array $payloads): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'ivies' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'object']]],
            'reed' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'object']]],
            'pond' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']]],
            'lily' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']]],
            'vine' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'required' => ['hue'],
                'properties' => ['hue' => ['type' => 'string'], 'tint' => ['type' => 'object']],
            ]]],
            'moss' => ['type' => 'array', 'items' => ['type' => 'object']],
            'oak' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']],
        ]];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'object several containers down',
                payloads: $payloads,
                // Symfony and yii3 decode the body to PHP arrays before they validate it; their wire
                // shape is not this question. Laravel and laravel-data take an EMPTY `[]` for the empty
                // object a PHP client sends (`json_encode([])`).
                diverging: [
                    'symfony' => array_fill_keys(keys: array_keys($payloads), value: null),
                    'yii3' => array_fill_keys(keys: array_keys($payloads), value: null),
                    'laravel' => array_intersect_key(['{"ivies":[[[]]]}' => true], $payloads),
                    'laravel-data' => array_intersect_key(['{"ivies":[[[]]]}' => true], $payloads),
                ],
            ),
        );
    }

    /**
     * Laravel spells the properties of an object no class sits under as dotted rules below a wildcard
     * path — an item that is an `allOf` of a `$ref` plus 3.0 `nullable`, an `anyOf` of a `$ref` and
     * `null`, a `$ref` two containers deep. Each such property got its schema's rules without the
     * `nullable` its schema allows, so `[{"colour": null}]` failed `string` in laravel and laravel-data.
     *
     * @param array<string, mixed> $nullWrapped the `items` of `nullWrapped`
     * @param array<string, mixed> $colour the nullable property of `Cat`
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging mode => payloads it answers otherwise
     */
    #[DataProvider('nullablePropertyOfAnInlinedItemProvider')]
    public function testANullablePropertyOfAnInlinedItemTakesNull(
        string $openApiVersion,
        array $nullWrapped,
        array $colour,
        array $payloads,
        array $diverging = [],
    ): void {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'nullWrapped' => ['type' => 'array', 'items' => $nullWrapped],
                    'grid' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ref('Cat')]],
                    'plain' => ['type' => 'array', 'items' => $ref('Cat')],
                    'single' => ['allOf' => [$ref('Cat')]],
                    'pack' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ref('Dog')]],
                ]],
                'Cat' => ['type' => 'object', 'properties' => ['colour' => $colour]],
                'Dog' => ['type' => 'object', 'required' => ['hue'], 'properties' => ['hue' => ['type' => 'string']]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'nullable property of an inlined item ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A JSON object keyed 0..n-1 decodes to the PHP list a JSON array does, and passes Laravel's `list`
     * rule. The raw body was asked only about the EMPTY object, so `{"0":1,"1":2}` was taken as the list
     * and written back as `[1,2]` — at the property and at a nested wildcard path.
     *
     * @param array<string, bool> $payloads
     */
    #[DataProvider('denseKeyedObjectForAListProvider')]
    public function testADenseKeyedObjectIsNotAList(array $payloads): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'leaf' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'cell' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'integer']]],
            'mix' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'object']]],
        ]];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'dense keyed object for a list',
                payloads: $payloads,
                // Symfony and yii3 decode the body to PHP arrays before they validate it; their wire
                // shape is not this question.
                diverging: ['symfony' => array_fill_keys(keys: array_keys($payloads), value: null), 'yii3' => array_fill_keys(keys: array_keys($payloads), value: null)],
            ),
        );
    }

    /**
     * laravel's `toArray()` wrote an empty `type: object` two containers below the property as `[]`:
     * the mapper knew the schema of the first container only and guessed the rest with
     * `array_is_list()`, which an empty array satisfies. laravel-data is a documented divergence.
     */
    public function testAnEmptyObjectTwoContainersDownIsWrittenBackAsAnObject(): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'pond' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']]],
            'lily' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']]],
            'reed' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']]]],
        ]];

        foreach ([
            // Cause: the inner level was guessed.
            '{"pond":{"a":{"b":{}}}}',
            '{"lily":[{"a":{}}]}',
            '{"reed":{"k":[{"a":{}}]}}',
            // Neighbours, written right already.
            '{"pond":{"a":{}}}',
            '{"pond":{}}',
            '{"lily":[{}]}',
            '{"lily":[{"a":{"b":1}}]}',
        ] as $json) {
            $this->assertSame(expected: $json, actual: $this->writtenBack(GenerationMode::Laravel, $spec, 'empty object two containers down', $json));
        }
    }

    /**
     * Inside a free-form value laravel rebuilt every nested JSON object from the decoded PHP array, so a
     * nested `{}` came back as `[]` and `{"0":"x"}` as `["x"]`; an untyped property was written as the
     * PHP value it held. The raw body is what says which arrays were objects. laravel-data is a
     * documented divergence.
     */
    public function testAFreeFormValueIsWrittenBackAsSent(): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'reeds' => ['type' => 'array', 'items' => ['type' => 'object']],
            'fern' => ['type' => 'object'],
            'bush' => ['type' => 'object', 'additionalProperties' => true],
            'tree' => [],
            'bag' => ['type' => 'array'],
            'twig' => ['type' => 'object', 'properties' => ['knot' => ['type' => 'object']]],
            'leaf' => ['type' => 'array', 'items' => ['type' => 'integer']],
        ]];

        foreach ([
            // Cause: nested objects of a free-form value rebuilt from the decoded array.
            '{"reeds":[{"a":{}}]}',
            '{"fern":{"a":{}}}',
            '{"bush":{"a":{"b":{}}}}',
            '{"fern":{"a":[{}]}}',
            '{"fern":{"a":{"0":"x"}}}',
            '{"tree":{}}',
            '{"tree":{"0":"x"}}',
            '{"tree":[{},{"a":{}}]}',
            '{"bag":[{}]}',
            '{"twig":{"knot":{"a":{}}}}',
            // Neighbours, written right already.
            '{"fern":{}}',
            '{"reeds":[{}]}',
            '{"fern":{"a":[1,{"b":2}]}}',
            '{"tree":[1,"x"]}',
            '{"tree":"x"}',
            '{"leaf":[1,2]}',
        ] as $json) {
            $written = $this->writtenBack(GenerationMode::Laravel, $spec, 'free form written back', $json);
            $this->assertSame(expected: $json, actual: $written);
            // The round trip keeps it.
            $this->assertSame(expected: $json, actual: $this->writtenBack(GenerationMode::Laravel, $spec, 'free form written back', $written));
        }
    }

    /**
     * The free-form values of a class that holds itself, at every level the body reaches: written out,
     * the paths stop where the schema refers back to itself.
     */
    public function testAFreeFormValueOfASelfReferringClassIsWrittenBackAsSent(): void
    {
        $spec = self::probeSpec(['type' => 'object']);
        $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => [
            'meta' => ['type' => 'object'],
            'next' => ['$ref' => '#/components/schemas/Probe'],
            'kids' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Probe']],
        ]];

        foreach ([
            '{"meta":{"a":{}}}',
            '{"next":{"meta":{"a":{}}}}',
            '{"next":{"next":{"meta":{"a":{"0":"x"}}}}}',
            '{"kids":[{"kids":[{"meta":{"a":{}}}]}]}',
            '{"next":{"meta":{}}}',
        ] as $json) {
            $this->assertSame(expected: $json, actual: $this->writtenBack(GenerationMode::Laravel, $spec, 'free form in a self-referring class', $json));
        }
    }

    /**
     * A union component's branch `{allOf: [$ref Amber], nullable: true}` is Amber, or null: the 3.0
     * `nullable` beside the one-member `allOf` is what kept it from being unwrapped, and the branch was
     * then a member of no class — `Olive`'s members were Scarlet alone, so an object only Amber's
     * sibling matched was refused as `Unsupported type: Olive`, and one both members match passed a
     * `oneOf`. The same branch without `nullable` (`Olivine`) already was Amber, and is the neighbour
     * pinned here; `null` is accepted through the branch's `nullable`, as the generator reads 3.0.
     *
     * In a 3.1 document the branch dropped out of the union again in 3.0 development: the normalizer
     * kept it wrapped (`nullable` is no 3.1 keyword) and no generator reader unwrapped it any more. It
     * is the member Amber there too, its `nullable` read as the generator reads `nullable` everywhere.
     */
    #[DataProvider('openApiVersions')]
    public function testANullableAllOfWrappedRefMemberOfAUnionComponentIsThatMember(string $openApiVersion): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => $openApiVersion,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'crane' => $ref('Olive'),
                            'heron' => ['allOf' => [$ref('Olive')]],
                            'egret' => ['type' => 'array', 'items' => $ref('Olive')],
                            'stork' => $ref('Olivine'),
                        ],
                    ],
                    'Amber' => [
                        'type' => 'object',
                        'properties' => ['macaw' => ['type' => 'string'], 'lemur' => ['type' => 'integer']],
                        'required' => ['macaw', 'lemur'],
                    ],
                    'Scarlet' => [
                        'type' => 'object',
                        'properties' => ['macaw' => ['type' => 'string']],
                        'required' => ['macaw'],
                    ],
                    'Olive' => ['oneOf' => [['allOf' => [$ref('Amber')], 'nullable' => true], $ref('Scarlet')]],
                    'Olivine' => ['oneOf' => [['allOf' => [$ref('Amber')]], $ref('Scarlet')]],
                ],
            ],
        ];
        $payloads = [];
        foreach (['crane' => '%s', 'heron' => '%s', 'egret' => '[%s]', 'stork' => '%s'] as $field => $wrap) {
            $payloads += [
                sprintf('{"%s":%s}', $field, sprintf($wrap, '{"macaw":"ab"}')) => true,
                sprintf('{"%s":%s}', $field, sprintf($wrap, '{"macaw":"ab","lemur":3}')) => false,
                sprintf('{"%s":%s}', $field, sprintf($wrap, '{"lemur":3}')) => false,
                sprintf('{"%s":%s}', $field, sprintf($wrap, '{"macaw":1}')) => false,
            ];
        }
        $payloads += ['{"crane":null}' => true, '{"heron":null}' => true, '{"egret":[null]}' => true];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'nullable allOf wrapped ref member ' . $openApiVersion, payloads: $payloads),
        );
        // The member built is Scarlet, written back without Amber's `lemur`. Only `crane` is compared:
        // laravel-data writes the absent optional keys back as null.
        $this->assertSame(
            expected: array_fill(0, 3, ['macaw' => 'ab']),
            actual: array_map(
                callback: static fn(mixed $written): mixed => is_array($written) ? $written['crane'] ?? 'absent' : $written,
                array: $this->writtenBackByTheWritingModes($spec, 'nullable allOf wrapped ref member ' . $openApiVersion, '{"crane":{"macaw":"ab"}}'),
            ),
        );
    }

    /**
     * A property `$ref Teal` where `Teal` is a union whose member is a `$ref` to a component that admits
     * null — `Maroon: {type: array, nullable: true}`, a list, a map, an object, the 3.1 `[array, null]` —
     * admits null itself. Only a literal `{type: null}` branch of the union was read as null, so laravel,
     * laravel-data, symfony and yii3 refused `{"lynx": null}` (laravel-data with a `TypeError`). The
     * same union inline, and the `$ref` to `Maroon` directly, already took it, and are pinned here.
     */
    public function testAUnionComponentWhoseMemberAdmitsNullTakesNull(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $schemas = [
            'Probe' => [
                'type' => 'object',
                'properties' => [
                    'lynx' => $ref('Teal'),
                    'puma' => $ref('TealOne'),
                    'ibex' => $ref('TealMix'),
                    'mink' => $ref('TealList'),
                    'seal' => $ref('TealMap'),
                    'wolf' => $ref('TealObject'),
                    'hare' => $ref('TealDuo'),
                    'mole' => ['anyOf' => [$ref('Maroon')]],
                    'newt' => $ref('Maroon'),
                ],
            ],
            'Maroon' => ['type' => 'array', 'nullable' => true],
            'MaroonList' => ['type' => 'array', 'items' => ['type' => 'integer'], 'nullable' => true],
            'MaroonMap' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'nullable' => true],
            'MaroonObject' => ['type' => 'object', 'properties' => ['emu' => ['type' => 'string']], 'nullable' => true],
            'Teal' => ['anyOf' => [$ref('Maroon')]],
            'TealOne' => ['oneOf' => [$ref('Maroon')]],
            'TealMix' => ['anyOf' => [$ref('Maroon'), ['type' => 'integer']]],
            'TealList' => ['anyOf' => [$ref('MaroonList')]],
            'TealMap' => ['anyOf' => [$ref('MaroonMap')]],
            'TealObject' => ['anyOf' => [$ref('MaroonObject')]],
            'TealDuo' => ['anyOf' => [$ref('Maroon'), ['type' => 'object', 'properties' => ['plover' => ['type' => 'string']]]]],
        ];
        $spec = ['openapi' => '3.0.3', 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => $schemas]];
        $payloads = [];
        foreach (['lynx', 'puma', 'ibex', 'mink', 'seal', 'wolf', 'hare', 'mole', 'newt'] as $field) {
            $payloads[sprintf('{"%s":null}', $field)] = true;
            $payloads[sprintf('{"%s":"x"}', $field)] = false;
        }
        $payloads += [
            '{"lynx":[1]}' => true,
            '{"ibex":3}' => true,
            '{"mink":[1]}' => true,
            '{"mink":["a"]}' => false,
            '{"seal":{"a":1}}' => true,
            '{"seal":{"a":"b"}}' => false,
            '{"wolf":{"emu":"s"}}' => true,
            '{"wolf":{"emu":1}}' => false,
            '{"hare":{"plover":"s"}}' => true,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'union component member admits null', payloads: $payloads),
        );
        foreach (['lynx', 'wolf'] as $field) {
            foreach (GenerationMode::cases() as $mode) {
                if ($mode === GenerationMode::Runtime || $mode === GenerationMode::Symfony || $mode === GenerationMode::Yii3) {
                    continue;
                }
                $json = sprintf('{"%s":null}', $field);
                $this->assertSame(
                    expected: [$field => null],
                    actual: array_intersect_key(
                        (array)json_decode($this->writtenBack($mode, $spec, 'union component member admits null', $json), true),
                        [$field => true],
                    ),
                    message: $mode->value . ' ' . $json,
                );
            }
        }

        // The 3.1 spelling of the member.
        $spec31 = self::probeSpec($ref('Teal'));
        $spec31['components']['schemas']['Probe']['required'] = [];
        $spec31['components']['schemas'] += [
            'Teal' => ['anyOf' => [$ref('Maroon')]],
            'Maroon' => ['type' => ['array', 'null']],
        ];
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec31,
                key: 'union component member admits null 3.1',
                payloads: ['{"f":null}' => true, '{"f":[1]}' => true, '{"f":"x"}' => false],
            ),
        );
    }

    /**
     * A property `$ref Shape` where `Shape` is a union whose INLINE branch admits null — the 3.0
     * `{type: object, nullable: true}` or the 3.1 `type: [object, 'null']` — admits null itself: null
     * matches that branch alone, so both `oneOf` and `anyOf` hold. Only a literal `{type: null}` branch
     * or a `$ref` branch was read, so laravel-data crashed with a `TypeError` (a constructor typed
     * `Shape|Optional|array`), a required property was refused by runtime and yii3 and crashed laravel,
     * and under 3.1 laravel and laravel-data refused with `validation.array`. The same union written
     * inline on the property, a `$ref` branch to a nullable component and `nullable: true` on the union
     * component itself already took null, and are pinned here.
     */
    public function testAUnionComponentWithAnInlineNullableBranchTakesNull(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $red = ['type' => 'object', 'nullable' => true, 'properties' => ['red' => ['type' => 'string']], 'required' => ['red']];
        $blue = ['type' => 'object', 'properties' => ['blue' => ['type' => 'string']], 'required' => ['blue']];
        $schemas = [
            'Probe' => [
                'type' => 'object',
                'required' => ['heron'],
                'properties' => [
                    'crane' => $ref('Shape'),
                    'heron' => $ref('Shape'),
                    'egret' => $ref('ShapeAny'),
                    'stork' => ['oneOf' => [$red, $blue]],
                    'ibis' => $ref('ShapeViaRef'),
                    'swan' => $ref('ShapeNullable'),
                ],
            ],
            'Shape' => ['oneOf' => [$red, $blue]],
            'ShapeAny' => ['anyOf' => [$red, $blue]],
            'Circle' => $red,
            'ShapeViaRef' => ['oneOf' => [$ref('Circle'), $blue]],
            'ShapeNullable' => ['oneOf' => [$red, $blue], 'nullable' => true],
        ];
        $spec = ['openapi' => '3.0.3', 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => $schemas]];
        $payloads = ['{"heron":{"blue":"b"}}' => true];
        foreach (['crane', 'heron', 'egret', 'stork', 'ibis', 'swan'] as $field) {
            $others = $field === 'heron' ? '' : ',"heron":{"blue":"b"}';
            $payloads[sprintf('{"%s":null%s}', $field, $others)] = true;
            $payloads[sprintf('{"%s":{"red":"r"}%s}', $field, $others)] = true;
            $payloads[sprintf('{"%s":{"blue":"b"}%s}', $field, $others)] = true;
            $payloads[sprintf('{"%s":"x"%s}', $field, $others)] = false;
        }
        // Symfony builds the inline union's member whose class name sorts first: the framework boundary
        // of README.support-matrix.md, unasserted here.
        $symfonySortsTheMembers = ['symfony' => ['{"stork":{"blue":"b"},"heron":{"blue":"b"}}' => null]];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union component inline nullable branch',
                payloads: $payloads,
                diverging: $symfonySortsTheMembers,
            ),
        );

        // The 3.1 spelling of the branch, on an optional and on a required property.
        $red31 = ['type' => ['object', 'null'], 'properties' => ['red' => ['type' => 'string']], 'required' => ['red']];
        $spec31 = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'required' => ['heron'],
                    'properties' => ['crane' => $ref('Shape'), 'heron' => $ref('Shape'), 'stork' => ['oneOf' => [$red31, $blue]]],
                ],
                'Shape' => ['oneOf' => [$red31, $blue]],
            ]],
        ];
        $payloads31 = ['{"heron":{"blue":"b"}}' => true];
        foreach (['crane', 'heron', 'stork'] as $field) {
            $others = $field === 'heron' ? '' : ',"heron":{"blue":"b"}';
            $payloads31[sprintf('{"%s":null%s}', $field, $others)] = true;
            $payloads31[sprintf('{"%s":{"red":"r"}%s}', $field, $others)] = true;
            $payloads31[sprintf('{"%s":{"blue":"b"}%s}', $field, $others)] = true;
            $payloads31[sprintf('{"%s":"x"%s}', $field, $others)] = false;
        }
        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec31,
                key: 'union component inline nullable branch 3.1',
                payloads: $payloads31,
                diverging: $symfonySortsTheMembers,
            ),
        );
    }

    /**
     * A property spelled `allOf: [{$ref: Mauve}]` — beside annotations or `nullable` too — where Mauve
     * is an undiscriminated union of an object member built from `allOf` fragments and an `array`
     * member is the bare `$ref: Mauve`. yii3 holds the value as the decoded array, and only the bare
     * reference was spelled out as the component's union: behind the wrapper the object member was cut
     * down to `{type: object}`, so `{"tern": "x"}` passed an integer `tern`, `{"toucan": 31}` passed
     * a member's `required`, and `{"toucan": 1, "llama": "x"}` matched "more than one oneOf branch".
     * The bare reference and the inline union, pinned here, already worked.
     */
    #[DataProvider('openApiVersions')]
    public function testASingleRefAllOfAroundAUnionComponentIsTheReference(string $version): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $wrapped = static fn(string $name): array => ['allOf' => [$ref($name)]];
        $mauvea = [
            'oneOf' => [
                [
                    'type' => 'object',
                    'allOf' => [
                        ['type' => 'object', 'properties' => ['tern' => ['type' => 'number']], 'required' => ['tern']],
                        ['type' => 'object', 'properties' => ['toucan' => ['type' => 'integer']], 'required' => ['toucan']],
                    ],
                ],
                ['type' => 'array', 'items' => ['type' => 'string']],
                [
                    'type' => 'object',
                    'properties' => ['toucan' => ['type' => 'integer'], 'llama' => ['type' => 'string']],
                    'required' => ['toucan', 'llama'],
                ],
            ],
        ];
        $mauve = [
            'anyOf' => [
                [
                    'type' => 'object',
                    'allOf' => [['type' => 'object', 'properties' => ['tern' => ['type' => 'integer']], 'required' => ['tern']]],
                ],
                ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];
        $anyOfFields = ['jackal' => $wrapped('Mauve'), 'vole' => $ref('Mauve')];
        $oneOfFields = [
            'ibex' => $wrapped('Mauvea'),
            'lynx' => $wrapped('Mauvea') + ['description' => 'A wrapped union.'],
            'puma' => $ref('Mauvea'),
            'mink' => $mauvea,
        ];
        if ($version === '3.0.3') {
            $oneOfFields['otter'] = $wrapped('Mauvea') + ['nullable' => true];
        }
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => ['type' => 'object', 'properties' => $anyOfFields + $oneOfFields],
                    'Mauve' => $mauve,
                    'Mauvea' => $mauvea,
                ],
            ],
        ];
        $payloads = [];
        foreach (array_keys($anyOfFields) as $field) {
            foreach (['{"tern":1}' => true, '{"tern":"x"}' => false, '["a"]' => true, '[1]' => false, '"x"' => false] as $value => $expected) {
                $payloads[sprintf('{"%s":%s}', $field, $value)] = $expected;
            }
        }
        foreach (array_keys($oneOfFields) as $field) {
            $values = [
                '{"tern":1.5,"toucan":2}' => true,
                '{"toucan":31}' => false,
                '{"llama":"q"}' => false,
                '{"toucan":1,"llama":"x"}' => true,
                '{"tern":1,"toucan":1,"llama":"x"}' => false,
                '["a"]' => true,
                '"x"' => false,
            ];
            foreach ($values as $value => $expected) {
                $payloads[sprintf('{"%s":%s}', $field, $value)] = $expected;
            }
        }
        if ($version === '3.0.3') {
            $payloads['{"otter":null}'] = true;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'single ref allOf around union ' . $version, payloads: $payloads),
        );
    }

    /**
     * A union member that is a `$ref` WITH annotations beside it — `{$ref: Olive, title: Fern}`,
     * `{$ref: Olive, description: …}` — to a component that admits null (`nullable: true`, 3.1
     * `type: [object, "null"]`) admits null as the bare `{$ref: Olive}` does: the 3.0 siblings of a
     * `$ref` are ignored, and in 3.1 a title or a description asserts nothing. Only the bare member
     * passed its null on, so symfony refused `{"tern": null}` (a `not: {type: null}` guard, or a type
     * without null), yii3 refused it, laravel crashed on a required property and laravel-data on every
     * one — on the property and through a union component (`Teal: {anyOf: [{$ref: Olive, title: …}]}`).
     * The bare member, pinned here, already worked. A member with an ASSERTING sibling (3.1 `{$ref:
     * Olive, type: object}`) still refuses the null.
     *
     * @param array<string, mixed> $olive
     */
    #[DataProvider('annotatedNullableRefMemberVersions')]
    public function testAnAnnotatedRefMemberAdmittingNullTakesNull(string $version, array $olive): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $number = ['type' => 'number'];
        $properties = [
            'tern' => ['anyOf' => [$ref('Olive') + ['title' => 'Fern'], $number]],
            'wren' => ['oneOf' => [$ref('Olive') + ['description' => 'An olive.'], $number]],
            'kite' => ['anyOf' => [$ref('Olive') + ['title' => 'Fern'], $number, ['type' => 'object']]],
            'lark' => $ref('Teal'),
            'loon' => $ref('TealOne'),
            'bare' => ['anyOf' => [$ref('Olive'), $number]],
            'rook' => ['anyOf' => [$ref('Olive') + ['title' => 'Fern'], $number]],
            'crow' => ['oneOf' => [$ref('Olive') + ['description' => 'An olive.'], $number]],
        ];
        if ($version === '3.1.0') {
            $properties['gull'] = ['anyOf' => [$ref('Olive') + ['type' => 'object'], $number]];
        }
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => ['type' => 'object', 'required' => ['rook', 'crow'], 'properties' => $properties],
                    'Olive' => $olive + ['properties' => ['ibis' => ['type' => 'integer']]],
                    'Teal' => ['anyOf' => [$ref('Olive') + ['title' => 'Object'], $number]],
                    'TealOne' => ['oneOf' => [$ref('Olive') + ['description' => 'An olive.'], $number]],
                ],
            ],
        ];
        $base = '"rook":1,"crow":1';
        $payloads = ['{' . $base . '}' => true];
        foreach (['rook', 'crow'] as $field) {
            $payloads[sprintf('{"%s":%s}', $field, $field === 'rook' ? '"crow":1' : '"rook":1')] = false;
        }
        foreach (array_keys($properties) as $field) {
            $prefix = in_array($field, ['rook', 'crow'], true)
                ? '{' . ($field === 'rook' ? '"crow":1' : '"rook":1') . ','
                : '{' . $base . ',';
            $payloads[sprintf('%s"%s":null}', $prefix, $field)] = $field !== 'gull';
            $payloads[sprintf('%s"%s":{"ibis":1}}', $prefix, $field)] = true;
            $payloads[sprintf('%s"%s":2.5}', $prefix, $field)] = true;
            $payloads[sprintf('%s"%s":"x"}', $prefix, $field)] = false;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'annotated ref member admits null ' . $version, payloads: $payloads),
        );
        // Written back, the annotated member is the bare one: an absent key and a null alike. Laravel
        // wrote an absent annotated `tern` as `{}`, the bare `bare` as the documented null.
        foreach (['{' . $base . '}', '{' . $base . ',"tern":null,"bare":null}'] as $json) {
            foreach ($this->writtenBackByTheWritingModes($spec, 'annotated ref member admits null ' . $version, $json) as $position => $written) {
                $this->assertIsArray($written, $json);
                $this->assertSame(
                    expected: array_key_exists('bare', $written) ? $written['bare'] : 'absent',
                    actual: array_key_exists('tern', $written) ? $written['tern'] : 'absent',
                    message: $position . ' ' . $json,
                );
            }
        }
    }

    /**
     * Wherever a union member is read as "the reference" — a discriminated union on a property, in a
     * list or as a component, a nullable item `anyOf: [$ref, null]`, a scalar alias beside null, a
     * union component of classes, a union of classes with `properties` beside it — a `$ref` member
     * with only annotations beside it (`title`, `description`) is that reference too. Read as anything
     * else, a discriminated union matched twice (yii3 refused every pet, symfony took any tag), a list
     * of them dispatched on nothing in every mode, laravel and laravel-data could not build a union
     * component, and symfony dropped the checks beside a union of classes. The bare members already
     * worked; `$nullableMember` also gives a member that admits null.
     */
    #[DataProvider('nullableMemberSwitch')]
    public function testAnAnnotatedRefMemberIsTheReferenceItNames(bool $nullableMember): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'pet' => ['oneOf' => [$ref('Cat') + ['title' => 'A cat'], $ref('Dog') + ['description' => 'A dog']], 'discriminator' => ['propertyName' => 'kind']],
                    'hue' => ['anyOf' => [$ref('Tone') + ['title' => 'Tone'], ['type' => 'boolean']]],
                    'pets' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Cat') + ['title' => 'A cat'], $ref('Dog') + ['description' => 'A dog']], 'discriminator' => ['propertyName' => 'kind']]],
                    'zoo' => $ref('Pet'),
                    'herd' => $ref('Herd'),
                    'cats' => ['type' => 'array', 'items' => ['anyOf' => [$ref('Cat') + ['title' => 'A cat'], ['type' => 'null']]]],
                    'tint' => ['anyOf' => [$ref('Shade') + ['description' => 'A shade'], ['type' => 'null']]],
                    'owner' => ['anyOf' => [$ref('Cat') + ['title' => 'A cat'], $ref('Dog') + ['description' => 'A dog']], 'properties' => ['paw' => ['type' => 'integer', 'minimum' => 0]]],
                ]],
                'Shade' => ['type' => 'string', 'minLength' => 2],
                'Hen' => ['type' => 'object', 'required' => ['egg'], 'properties' => ['egg' => ['type' => 'integer']]] + ($nullableMember ? ['nullable' => true] : []),
                'Ram' => ['type' => 'object', 'required' => ['horn'], 'properties' => ['horn' => ['type' => 'integer']]],
                'Herd' => ['anyOf' => [$ref('Hen') + ['title' => 'A hen'], $ref('Ram') + ['description' => 'A ram']]],
                'Pet' => ['oneOf' => [$ref('Cat') + ['title' => 'A cat'], $ref('Dog') + ['description' => 'A dog']], 'discriminator' => ['propertyName' => 'kind']],
                'Cat' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'paw' => ['type' => 'integer']]] + ($nullableMember ? ['nullable' => true] : []),
                'Dog' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'Tone' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]],
            ]],
        ];
        $this->assertSame(expected: [], actual: $this->payloadTableMisses(spec: $spec, key: 'annotated ref member is the reference ' . (int)$nullableMember, payloads: [
            '{}' => true,
            '{"pet":{"kind":"Cat","paw":1}}' => true,
            '{"pet":{"kind":"Dog","bark":1}}' => true,
            '{"pet":{"kind":"Cat","paw":"x"}}' => false,
            '{"pet":{"kind":"Dog","bark":"x"}}' => false,
            '{"pet":{"kind":"Owl"}}' => false,
            '{"pet":null}' => $nullableMember,
            '{"pet":5}' => false,
            '{"hue":"a"}' => true,
            '{"hue":1}' => true,
            '{"hue":true}' => true,
            '{"hue":1.5}' => false,
            '{"hue":null}' => false,
            '{"pets":[{"kind":"Cat","paw":1},{"kind":"Dog","bark":1}]}' => true,
            '{"pets":[{"kind":"Dog","bark":"x"}]}' => false,
            '{"pets":[{"kind":"Owl"}]}' => false,
            '{"zoo":{"kind":"Cat","paw":1}}' => true,
            '{"zoo":{"kind":"Dog","bark":1}}' => true,
            '{"zoo":{"kind":"Dog","bark":"x"}}' => false,
            '{"zoo":{"kind":"Owl"}}' => false,
            '{"zoo":null}' => $nullableMember,
            '{"cats":[null,{"kind":"Cat","paw":1}]}' => true,
            '{"cats":[{"kind":"Cat","paw":"x"}]}' => false,
            '{"cats":[5]}' => false,
            '{"tint":null}' => true,
            '{"tint":"ab"}' => true,
            '{"tint":"a"}' => false,
            '{"tint":5}' => false,
            '{"herd":{"egg":1}}' => true,
            '{"herd":{"horn":2}}' => true,
            '{"herd":{"egg":"x"}}' => false,
            '{"herd":5}' => false,
            '{"herd":null}' => $nullableMember,
            '{"owner":{"kind":"Cat","paw":1}}' => true,
            '{"owner":{"kind":"Cat","paw":-1}}' => false,
        ], diverging: [
            // The annotated item reference is the nullable list of DTOs the bare one is, and laravel-data
            // refuses its `null` item as the bare spelling always was — a framework boundary
            // (README.support-matrix, "a `null` ITEM of a nullable list of DTOs").
            'laravel-data' => ['{"cats":[null,{"kind":"Cat","paw":1}]}' => false],
        ]), message: (string)$nullableMember);
    }

    /**
     * A list whose items are `allOf: [$ref Pet]`, `Pet` a union of classes, is a list of `Pet`, as
     * `items: $ref Pet` is. Symfony held it as a bare `?array` checked for a list only, so an item that
     * was no `Pet` at all — `7`, `null`, a `Cat` without its `paw` — passed. `items: $ref Pet` and a
     * property `allOf: [$ref Pet]` already checked the item, and are pinned here.
     *
     * @param array<string, mixed> $pet
     * @param array<string, bool> $memberPayloads an item => accepted
     */
    #[DataProvider('listOfAnAllOfWrappedUnionCases')]
    public function testAListOfAnAllOfWrappedUnionComponentChecksItsItems(array $pet, array $memberPayloads): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = self::probeSpec(['type' => 'array', 'items' => ['allOf' => [$ref('Pet')]]]);
        $spec['components']['schemas']['Probe']['required'] = [];
        $spec['components']['schemas']['Probe']['properties'] += [
            'vole' => ['type' => 'array', 'items' => $ref('Pet')],
            'mole' => ['allOf' => [$ref('Pet')]],
        ];
        $spec['components']['schemas'] += [
            'Cat' => [
                'type' => 'object',
                'properties' => ['kind' => ['type' => 'string'], 'paw' => ['type' => 'integer']],
                'required' => ['kind', 'paw'],
            ],
            'Dog' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind']],
            'Pet' => $pet,
        ];
        $payloads = [];
        foreach (['f', 'vole'] as $field) {
            $payloads[sprintf('{"%s":[7]}', $field)] = false;
            $payloads[sprintf('{"%s":[null]}', $field)] = false;
            foreach ($memberPayloads as $item => $accepted) {
                $payloads[sprintf('{"%s":[%s]}', $field, $item)] = $accepted;
            }
        }
        $payloads['{"mole":7}'] = false;
        foreach ($memberPayloads as $item => $accepted) {
            $payloads[sprintf('{"mole":%s}', $item)] = $accepted;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'list of an allOf wrapped union ' . count($pet), payloads: $payloads),
        );
    }

    /**
     * A union component whose member is itself a DISCRIMINATED union — `Pet: {anyOf: [{anyOf: [Cobalt,
     * Mauve], discriminator: kind}, integer]}` — builds the member the tag names. Symfony flattened the
     * inner union into `Cobalt|Mauve|int` without its discriminator map, so the serializer tried Cobalt
     * first and refused a `Mauve` for Cobalt's `kind` enum. The same union inline (`heron`) and the
     * discriminated union alone behind a `$ref` (`egret`) already worked, and are pinned here.
     */
    public function testADiscriminatedUnionMemberOfAUnionComponentKeepsItsDiscriminator(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $inner = ['anyOf' => [$ref('Cobalt'), $ref('Mauve')], 'discriminator' => ['propertyName' => 'kind']];
        $spec = self::probeSpec($ref('Pet'));
        $spec['components']['schemas']['Probe']['required'] = [];
        $spec['components']['schemas']['Probe']['properties'] += [
            'heron' => ['anyOf' => [$inner, ['type' => 'integer']]],
            'egret' => $ref('Duo'),
        ];
        $spec['components']['schemas'] += [
            'Cobalt' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Cobalt']]]],
            'Mauve' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'koala' => ['type' => 'integer']]],
            'Pet' => ['anyOf' => [$inner, ['type' => 'integer']]],
            'Duo' => $inner,
        ];
        $payloads = [];
        foreach (['f', 'heron', 'egret'] as $field) {
            $payloads += [
                sprintf('{"%s":{"kind":"Mauve"}}', $field) => true,
                sprintf('{"%s":{"kind":"Mauve","koala":2}}', $field) => true,
                sprintf('{"%s":{"kind":"Cobalt"}}', $field) => true,
                sprintf('{"%s":{"kind":"Mauve","koala":"x"}}', $field) => false,
            ];
        }
        $payloads += ['{"f":3}' => true, '{"f":"x"}' => false, '{"heron":3}' => true];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'discriminated union member of a union component', payloads: $payloads),
        );
    }

    /**
     * `allOf: [{anyOf: [{type: array}, <object>]}]` is that `anyOf`: the `allOf` around one union and
     * nothing else asserts nothing more. Symfony and yii3 judged it otherwise than the bare `anyOf` —
     * symfony dropped the enum of an object member's property and typed a `$ref` member's property
     * `?array`, so the member class was never built; yii3 checked the object member for `type: object`
     * only — and an object no member describes passed. The bare `anyOf` (`bare`) is the neighbour.
     */
    public function testAnAllOfAroundOneUnionOfAnArrayAndAnObjectIsThatUnion(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $bisonOnly = ['type' => 'object', 'properties' => ['bison' => ['type' => 'integer', 'enum' => [30]]], 'required' => ['bison']];
        $bisonRef = ['type' => 'object', 'properties' => ['bison' => $ref('Crimson')], 'required' => ['bison']];
        $indigoInline = [
            'type' => 'object',
            'properties' => ['bison' => ['type' => 'integer'], 'robin' => ['type' => 'string']],
            'required' => ['bison', 'robin'],
        ];
        $wrapped = static fn(array $member): array => ['allOf' => [['anyOf' => [['type' => 'array'], $member]]]];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'enumed' => $wrapped($bisonOnly),
                            'refenum' => $wrapped($bisonRef),
                            'inline' => $wrapped($indigoInline),
                            'reffed' => $wrapped($ref('Indigo')),
                            'bare' => ['anyOf' => [['type' => 'array'], $ref('Indigo')]],
                        ],
                    ],
                    'Crimson' => ['type' => 'integer', 'enum' => [30]],
                    'Indigo' => $indigoInline,
                ],
            ],
        ];
        $payloads = [];
        foreach (['enumed', 'refenum'] as $field) {
            $payloads += [
                sprintf('{"%s":{"bison":30}}', $field) => true,
                sprintf('{"%s":[1]}', $field) => true,
                sprintf('{"%s":{"bison":25}}', $field) => false,
                sprintf('{"%s":{"bison":"zzq"}}', $field) => false,
                sprintf('{"%s":{"okapi":7}}', $field) => false,
                sprintf('{"%s":"x"}', $field) => false,
            ];
        }
        foreach (['inline', 'reffed', 'bare'] as $field) {
            $payloads += [
                sprintf('{"%s":{"bison":1,"robin":"x"}}', $field) => true,
                sprintf('{"%s":[1]}', $field) => true,
                sprintf('{"%s":{"okapi":7}}', $field) => false,
                sprintf('{"%s":{"bison":"x","robin":""}}', $field) => false,
                sprintf('{"%s":"x"}', $field) => false,
            ];
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'allOf around one union of array and object', payloads: $payloads),
        );
    }

    /**
     * A list component whose items are an alias of an alias of a date — `Ivory: {items: $ref Jade}`,
     * `Jade: $ref Sienna`, `Sienna: {type: string, format: date}` — checks the date. Symfony followed
     * one hop of the alias, typed the items `DateTimeImmutable` without the strict `Y-m-d` reading, and
     * took `"now"`. The list of `$ref Sienna` (`crane`) already refused it, and is pinned here.
     */
    public function testAListComponentOfAnAliasChainOfADateChecksTheDate(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = self::probeSpec($ref('Ivory'));
        $spec['components']['schemas']['Probe']['required'] = [];
        $spec['components']['schemas']['Probe']['properties']['crane'] = $ref('Ivy');
        $spec['components']['schemas'] += [
            'Sienna' => ['type' => 'string', 'format' => 'date'],
            'Jade' => $ref('Sienna'),
            'Ivory' => ['type' => 'array', 'items' => $ref('Jade')],
            'Ivy' => ['type' => 'array', 'items' => $ref('Sienna')],
        ];
        $payloads = [];
        foreach (['f', 'crane'] as $field) {
            $payloads += [
                sprintf('{"%s":["2024-01-02"]}', $field) => true,
                sprintf('{"%s":["now"]}', $field) => false,
                sprintf('{"%s":["2024-01-02T10:00:00Z"]}', $field) => false,
                sprintf('{"%s":[3]}', $field) => false,
            ];
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'list component of an alias chain of a date', payloads: $payloads),
        );
        $this->assertSame(
            expected: array_fill(0, 3, ['f' => ['2024-01-02']]),
            actual: $this->writtenBackByTheWritingModes($spec, 'list component of an alias chain of a date', '{"f":["2024-01-02"]}'),
        );
    }

    /**
     * A `format: date` beside an inline object member (`DateTimeImmutable|ProbeCrane`) is read with the
     * one date pattern in symfony too. It used to be read by PHP's free parser there, the strict context
     * left out because it reaches the class's own properties: `"now"`, `"@0"` and a date-time passed.
     * A class holding a date-time (`ProbeHeron.stamp`) resets the pattern on its own property, so its
     * date-time is still read as one (a loose date-time stays the symfony row of the support matrix).
     */
    public function testADateBesideAnObjectMemberIsParsedStrictly(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'crane' => ['anyOf' => [
                                ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind']],
                                ['type' => 'string', 'format' => 'date'],
                            ]],
                            'heron' => ['anyOf' => [
                                [
                                    'type' => 'object',
                                    'properties' => ['stamp' => ['type' => 'string', 'format' => 'date-time']],
                                    'required' => ['stamp'],
                                ],
                                ['type' => 'string', 'format' => 'date'],
                            ]],
                        ],
                    ],
                ],
            ],
        ];
        $payloads = [];
        foreach (['crane', 'heron'] as $field) {
            $payloads += [
                sprintf('{"%s":"2024-01-02"}', $field) => true,
                sprintf('{"%s":"now"}', $field) => false,
                sprintf('{"%s":"@0"}', $field) => false,
                sprintf('{"%s":"2024-01-02T10:00:00Z"}', $field) => false,
                sprintf('{"%s":5}', $field) => false,
            ];
        }
        $payloads += [
            '{"crane":{"kind":"x"}}' => true,
            '{"crane":{}}' => false,
            '{"heron":{"stamp":"2024-01-02T10:00:00Z"}}' => true,
            '{"heron":{"stamp":"2024-01-02"}}' => false,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'date beside an object member',
                payloads: $payloads,
                // Symfony reads a date-time with PHP's free parser (the loose date-time row).
                diverging: ['symfony' => ['{"heron":{"stamp":"2024-01-02"}}' => true]],
            ),
        );
    }

    /**
     * A class held beside `array` (`array|Pet`, `array|Indigo`) is judged when the serializer leaves the
     * value raw. Symfony falls back to the array member whenever it cannot build the class — no tag, an
     * unknown or null tag, `[]` — and the branch "is that class" let such a raw object through, so
     * `{"tern": []}` and `{"tern": {"kind": null}}` passed `anyOf: [{type: array, minItems: 1}, $ref
     * Pet]`. The class's schema now judges it, as runtime judges a raw object. A class that takes `{}`
     * (`Loose`) still takes `[]` in symfony, which cannot tell the two apart (the EMPTY JSON container
     * row of the support matrix).
     */
    public function testAClassBesideAListIsJudgedWhenTheSerializerLeavesTheValueRaw(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $list = ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string']];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'tern' => ['anyOf' => [$list, $ref('Pet')]],
                            'wren' => ['anyOf' => [$list, $ref('Indigo')]],
                            'lark' => ['anyOf' => [$list, $ref('Loose')]],
                        ],
                    ],
                    'Cat' => [
                        'type' => 'object',
                        'properties' => ['kind' => ['type' => 'string'], 'paw' => ['type' => 'integer']],
                        'required' => ['kind', 'paw'],
                    ],
                    'Dog' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind']],
                    'Pet' => [
                        'oneOf' => [$ref('Cat'), $ref('Dog')],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog'],
                        ],
                    ],
                    'Indigo' => [
                        'type' => 'object',
                        'properties' => ['bison' => ['type' => 'integer', 'minimum' => 5]],
                        'required' => ['bison'],
                    ],
                    'Loose' => ['type' => 'object', 'properties' => ['robin' => ['type' => 'integer']]],
                ],
            ],
        ];
        $payloads = [];
        foreach (['tern', 'wren', 'lark'] as $field) {
            $payloads += [
                sprintf('{"%s":["a"]}', $field) => true,
                sprintf('{"%s":[3]}', $field) => false,
                sprintf('{"%s":5}', $field) => false,
            ];
        }
        $payloads += [
            '{"tern":[]}' => false,
            '{"tern":{}}' => false,
            '{"tern":{"kind":null}}' => false,
            '{"tern":{"kind":"zzz"}}' => false,
            '{"tern":{"kind":"cat"}}' => false,
            '{"tern":{"kind":"dog"}}' => true,
            '{"tern":{"kind":"cat","paw":1}}' => true,
            '{"wren":[]}' => false,
            '{"wren":{}}' => false,
            '{"wren":{"bison":1}}' => false,
            '{"wren":{"bison":"q"}}' => false,
            '{"wren":{"bison":7}}' => true,
            '{"lark":{}}' => true,
            '{"lark":{"robin":2}}' => true,
            '{"lark":{"robin":"q"}}' => false,
            '{"lark":[]}' => false,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'class beside a list left raw',
                payloads: $payloads,
                // `[]` and `{}` are one decoded value in symfony and yii3 (the EMPTY JSON container row):
                // symfony takes both as the empty `Loose`, yii3 judges both as the short list.
                diverging: ['symfony' => ['{"lark":[]}' => true], 'yii3' => ['{"lark":{}}' => false]],
            ),
        );
    }

    /**
     * A list branch of null items beside a scalar (`anyOf: [{type: array, items: {type: 'null'}},
     * {type: integer}]`) checks its items in symfony too. `null` has no `Assert\Type` spelling, so the
     * branch was "a list" and `[7]` matched it. The same branch with integer items, and a plain list of
     * null items, are the neighbours pinned here.
     */
    public function testAListBranchOfNullItemsChecksItsItems(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'tern' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'null']], ['type' => 'integer']]],
                            'wren' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'boolean']]],
                            'lark' => ['type' => 'array', 'items' => ['type' => 'null']],
                        ],
                    ],
                ],
            ],
        ];
        $payloads = [
            '{"tern":[null]}' => true,
            '{"tern":[]}' => true,
            '{"tern":7}' => true,
            '{"tern":[7]}' => false,
            '{"tern":["xyz"]}' => false,
            '{"tern":[null,1]}' => false,
            '{"tern":"x"}' => false,
            '{"wren":[1]}' => true,
            '{"wren":true}' => true,
            '{"wren":["x"]}' => false,
            '{"lark":[null]}' => true,
            '{"lark":[7]}' => false,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'list branch of null items', payloads: $payloads),
        );
    }

    /**
     * An item of a list of DTOs that is no object — `"x"`, a `null` the items do not admit, a list — is
     * refused. yii3's `#[Collection]` dropped such an item before any rule ran, so `[{…}, "x"]` arrived
     * as the valid `[{…}]`; the raw `Each` now asks every item whether it is an object, as the
     * interpreter asks the value of a map of them. Pinned beside it: the map, items that admit null, a
     * requirement-free item class (an empty object is one), and the valid lists. Symfony's answer for
     * the requirement-free class depends on the serializer release (see the support matrix).
     */
    public function testANonObjectItemOfAListOfDtosIsRefused(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'emu' => ['type' => 'array', 'items' => $ref('Hare')],
                            'owl' => ['type' => 'object', 'additionalProperties' => $ref('Hare')],
                            'yak' => ['type' => 'array', 'items' => ['anyOf' => [$ref('Hare'), ['type' => 'null']]]],
                            'elk' => ['type' => 'array', 'items' => $ref('Pika')],
                        ],
                    ],
                    'Hare' => ['type' => 'object', 'properties' => ['ka' => ['type' => 'string']], 'required' => ['ka']],
                    'Pika' => ['type' => 'object', 'properties' => ['ka' => ['type' => 'string']]],
                ],
            ],
        ];
        $payloads = [
            '{"emu":["x"]}' => false,
            '{"emu":[null]}' => false,
            '{"emu":[{"ka":"a"},"x"]}' => false,
            '{"emu":[{"ka":"a"},7]}' => false,
            '{"emu":[["a"]]}' => false,
            '{"emu":[{"ka":"a"}]}' => true,
            '{"emu":[]}' => true,
            '{"emu":[{"ka":1}]}' => false,
            '{"emu":{"a":{"ka":"a"}}}' => false,
            '{"owl":{"a":"x"}}' => false,
            '{"owl":{"a":{"ka":"a"}}}' => true,
            '{"yak":["x"]}' => false,
            '{"yak":[{"ka":"a"},null]}' => true,
            '{"elk":["x"]}' => false,
            '{"elk":[null]}' => false,
            '{"elk":[[1]]}' => false,
            '{"elk":[{}]}' => true,
            '{"elk":[{"ka":"a"}]}' => true,
        ];
        $diverging = [
            // A requirement-free item class: the serializer builds a scalar or null into an empty object
            // on older releases (7.4.10), and refuses it on newer ones.
            'symfony' => ['{"elk":["x"]}' => null, '{"elk":[null]}' => null, '{"elk":[[1]]}' => null],
            // A `null` item of a nullable list of DTOs: see the support matrix's row for it.
            'laravel-data' => ['{"yak":[{"ka":"a"},null]}' => null],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'non-object item of a list of dtos', payloads: $payloads, diverging: $diverging),
        );
    }

    /**
     * One `Data` class beside a free-form object member (`oneOf: [{type: object, required: [yak]}, $ref
     * Heron]`, typed `array|Heron`) is built only from the object Heron accepts. laravel-data's cast pipe
     * built Heron from every object first, so `{"yak": 1, "egret": "x"}`, which only the free-form member
     * takes, died on Heron's `int $egret` (a 500), and `{"yak": 1, "llama": 3}` came back as Heron's
     * `{"llama": "3"}`. The same with the branches wrapped in `allOf`, and as an `anyOf`; an object
     * Heron takes is still Heron.
     */
    public function testAClassBesideAFreeFormObjectIsBuiltOnlyFromWhatItAccepts(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $free = ['type' => 'object', 'required' => ['yak']];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'lynx' => ['oneOf' => [$free, $ref('Heron')]],
                            'puma' => ['anyOf' => [$free, $ref('Heron')]],
                            'ibex' => ['oneOf' => [['allOf' => [$free]], ['allOf' => [$ref('Heron')]]]],
                        ],
                    ],
                    'Heron' => ['type' => 'object', 'properties' => ['llama' => ['type' => 'string'], 'egret' => ['type' => 'integer']]],
                ],
            ],
        ];
        $payloads = [];
        $diverging = ['symfony' => []];
        foreach (['lynx', 'puma', 'ibex'] as $field) {
            $payloads += [
                sprintf('{"%s":{"yak":1,"egret":"x"}}', $field) => true,
                sprintf('{"%s":{"yak":1,"llama":3}}', $field) => true,
                sprintf('{"%s":{"llama":"a","egret":1}}', $field) => true,
                sprintf('{"%s":{"egret":"x"}}', $field) => false,
            ];
        }
        // An `allOf`-wrapped `$ref` branch: the serializer builds Heron from the object before any
        // constraint runs, and refuses what Heron's types do not take.
        $diverging['symfony']['{"ibex":{"yak":1,"egret":"x"}}'] = null;
        $diverging['symfony']['{"ibex":{"yak":1,"llama":3}}'] = null;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'class beside a free-form object', payloads: $payloads, diverging: $diverging),
        );
        foreach (['lynx', 'puma', 'ibex'] as $field) {
            $this->assertSame(
                expected: array_fill(0, 3, [$field => ['yak' => 1, 'llama' => 3]]),
                actual: $this->writtenBackByTheWritingModes(
                    spec: $spec,
                    key: 'class beside a free-form object',
                    json: sprintf('{"%s":{"yak":1,"llama":3}}', $field),
                ),
                message: $field,
            );
        }
    }

    /**
     * A single-reference `allOf` whose reference carries an annotation — `allOf: [{$ref: Count,
     * description: d}]` — is that reference, wherever it stands: a union branch, a map value, a
     * nullable property around a list alias, a list alias in a union branch, a union inside a union.
     * Only the bare `allOf: [{$ref: Count}]` was unwrapped, so the property was typed with the alias
     * class Count or Ints, which is never written: runtime refused every value as an unsupported
     * type, yii3 refused a number as no object or string, and symfony, laravel and laravel-data named
     * a class that does not exist. Pinned beside it: the bare spellings, a branch that adds a check
     * beside the annotated reference, and the property-level positions that already worked — a scalar
     * alias, an enum, an object, a map of objects, a map component.
     */
    #[DataProvider('referenceAnnotationSwitch')]
    public function testAnAnnotatedSingleRefAllOfIsTheAliasItNames(bool $annotated): void
    {
        $ref = static fn(string $name): array => $annotated
            ? ['$ref' => '#/components/schemas/' . $name, 'description' => 'd']
            : ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Count' => ['type' => 'integer', 'minimum' => 10],
                    'Ints' => ['type' => 'array', 'items' => ['type' => 'integer', 'maximum' => 5]],
                    'Colour' => ['type' => 'string', 'enum' => ['red', 'blue']],
                    'Pet' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]],
                    'Tallies' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'noted' => ['oneOf' => [['allOf' => [$ref('Count')]], ['type' => 'string']]],
                            'mapNoted' => ['type' => 'object', 'additionalProperties' => ['allOf' => [$ref('Count')]]],
                            'pNoted' => ['allOf' => [$ref('Ints')], 'nullable' => true],
                            'uNoted' => ['oneOf' => [['allOf' => [$ref('Ints')]], ['type' => 'string']]],
                            'nested' => ['anyOf' => [['oneOf' => [['allOf' => [$ref('Count')]], ['type' => 'boolean']]], ['type' => 'string']]],
                            'split' => ['oneOf' => [['allOf' => [$ref('Count'), ['maximum' => 30]]], ['type' => 'string']]],
                            'scalar' => ['allOf' => [$ref('Count')]],
                            'colour' => ['allOf' => [$ref('Colour')]],
                            'pet' => ['allOf' => [$ref('Pet')]],
                            'pets' => ['type' => 'object', 'additionalProperties' => ['allOf' => [$ref('Pet')]]],
                            'tallies' => ['allOf' => [$ref('Tallies')]],
                        ],
                    ],
                ],
            ],
        ];
        $payloads = [
            '{"noted":20}' => true,
            '{"noted":"x"}' => true,
            '{"noted":5}' => false,
            '{"mapNoted":{"a":20}}' => true,
            '{"mapNoted":{"a":5}}' => false,
            '{"pNoted":[1]}' => true,
            '{"pNoted":null}' => true,
            '{"pNoted":[9]}' => false,
            '{"uNoted":[1]}' => true,
            '{"uNoted":"x"}' => true,
            '{"uNoted":[9]}' => false,
            '{"nested":20}' => true,
            '{"nested":true}' => true,
            '{"nested":"x"}' => true,
            '{"nested":5}' => false,
            '{"split":20}' => true,
            '{"split":40}' => false,
            '{"split":5}' => false,
            '{"scalar":20}' => true,
            '{"scalar":5}' => false,
            '{"colour":"red"}' => true,
            '{"colour":"green"}' => false,
            '{"pet":{"name":"x"}}' => true,
            '{"pet":{}}' => false,
            '{"pets":{"a":{"name":"x"}}}' => true,
            '{"pets":{"a":{}}}' => false,
            '{"tallies":{"a":1}}' => true,
            '{"tallies":{"a":"x"}}' => false,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'annotated single ref allOf ' . ($annotated ? 'noted' : 'bare'),
                payloads: $payloads,
            ),
        );
    }

    /**
     * An `allOf` of a reference to a scalar alias and a keyword-only fragment — `allOf: [{$ref: Num},
     * {multipleOf: 0.5}]` — folds to that scalar, as the inline `allOf: [{type: number}, {multipleOf:
     * 0.5}]` and the bare `allOf: [{$ref: Num}]` always did. A reference was accepted only as the sole
     * fragment, so beside a discriminated union of classes symfony typed the property `mixed` and took
     * `{"walrus": 2.5}`, and yii3 typed it as any value. Pinned: the type every mode gives it is the
     * one it gives the inline spelling, and the payloads agree — for an annotated reference too, and
     * for a union component spelled that way.
     */
    public function testAReferenceToAScalarBesideAKeywordFragmentFoldsToTheScalar(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $shape = static fn(array $second): array => ['anyOf' => [$ref('Shape'), ['allOf' => [$second, ['multipleOf' => 0.5]]]]];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Num' => ['type' => 'number'],
                    'Wrap' => $shape($ref('Num')),
                    'Shape' => [
                        'oneOf' => [$ref('Square'), $ref('Circle')],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['square' => '#/components/schemas/Square', 'circle' => '#/components/schemas/Circle'],
                        ],
                    ],
                    'Square' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => ['square']],
                            'walrus' => ['type' => 'string'],
                        ],
                    ],
                    'Circle' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']]],
                    ],
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'panda' => $shape($ref('Num')),
                            'koala' => $shape(['type' => 'number']),
                            'lynx' => $shape(['$ref' => '#/components/schemas/Num', 'description' => 'd']),
                            'otter' => $ref('Wrap'),
                        ],
                    ],
                ],
            ],
        ];
        $payloads = [];
        foreach (['panda', 'koala', 'lynx', 'otter'] as $field) {
            $payloads += [
                sprintf('{"%s":2.5}', $field) => true,
                sprintf('{"%s":0.7}', $field) => false,
                sprintf('{"%s":{"kind":"square","walrus":"w"}}', $field) => true,
                sprintf('{"%s":{"kind":"circle"}}', $field) => true,
                sprintf('{"%s":{"walrus":2.5}}', $field) => false,
                sprintf('{"%s":"x"}', $field) => false,
            ];
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'ref beside keyword fragment', payloads: $payloads),
        );
        foreach ([GenerationMode::Symfony, GenerationMode::Yii3] as $mode) {
            $fqcn = $this->generate($spec, $this->namespaceFor($mode, 'ref beside keyword fragment types'), $mode->value);
            foreach (['panda', 'lynx'] as $field) {
                $this->assertSame(
                    expected: (string)(new ReflectionProperty($fqcn, 'koala'))->getType(),
                    actual: (string)(new ReflectionProperty($fqcn, $field))->getType(),
                    message: $mode->value . ' ' . $field,
                );
            }
        }
    }

    /**
     * A union branch naming a union component of classes — `anyOf: [{$ref: Shape}, {not: {type:
     * object}}]`, `Shape: {oneOf: [$ref Square, $ref Circle]}`, with a discriminator or without — under
     * a property no PHP type can spell (`mixed`). Nothing builds the interface there, so the value stays
     * the decoded array, and symfony judged it as "is a Shape": `anyOf` took every object unchecked
     * (`{"walrus": 2.5}` matches no member, `kind` is required), `oneOf` refused every object, the
     * valid ones included. The members are written out for the raw object now, as the other modes do.
     * Pinned beside it: a property typed with the interface, where symfony builds the member and the
     * branch is still "is a Shape".
     */
    #[DataProvider('discriminatorSwitch')]
    public function testAUnionComponentBranchUnderAMixedPropertyJudgesTheRawObject(bool $discriminated): void
    {
        $shape = [
            'oneOf' => [['$ref' => '#/components/schemas/Square'], ['$ref' => '#/components/schemas/Circle']],
        ];
        if ($discriminated) {
            $shape['discriminator'] = [
                'propertyName' => 'kind',
                'mapping' => ['square' => '#/components/schemas/Square', 'circle' => '#/components/schemas/Circle'],
            ];
        }
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Shape' => $shape,
                    'Square' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string', 'enum' => ['square']], 'walrus' => ['type' => 'string']],
                    ],
                    'Circle' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']]],
                    ],
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'anyPanda' => ['anyOf' => [['$ref' => '#/components/schemas/Shape'], ['not' => ['type' => 'object']]]],
                            'onePanda' => ['oneOf' => [['$ref' => '#/components/schemas/Shape'], ['not' => ['type' => 'object']]]],
                            'typed' => ['oneOf' => [['$ref' => '#/components/schemas/Shape'], ['type' => 'string']]],
                        ],
                    ],
                ],
            ],
        ];
        $payloads = [];
        foreach (['anyPanda', 'onePanda', 'typed'] as $property) {
            $payloads += [
                sprintf('{"%s":{"walrus":2.5}}', $property) => false,
                sprintf('{"%s":{"kind":"square"}}', $property) => true,
                sprintf('{"%s":{"kind":"circle"}}', $property) => true,
                sprintf('{"%s":{"kind":"square","walrus":"x"}}', $property) => true,
                sprintf('{"%s":{"kind":"square","walrus":2.5}}', $property) => false,
                sprintf('{"%s":{"kind":"oval"}}', $property) => false,
            ];
        }
        $payloads += [
            '{"anyPanda":3}' => true,
            '{"onePanda":3}' => true,
            '{"typed":"x"}' => true,
            '{"typed":3}' => false,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union component branch raw object ' . ($discriminated ? 'tagged' : 'untagged'),
                payloads: $payloads,
            ),
        );
    }

    /**
     * A union component written out for a raw value (`x-php-raw-object`) keeps the `allOf` of its
     * object members: `stoat: {anyOf: [{not: {type: object}}, $ref Mauve]}` with `Mauve: {oneOf:
     * [{type: object, allOf: [{required: [tern]}]}, {required: [newt]}]}`. Symfony reduced such a
     * member to "the class checks it" — `type: object` alone — though under a `mixed` property no class
     * is ever built, so the member matched every object and `{"stoat": {}}` passed. The same member
     * without the wrapper (`bare`) and the scalar `allOf` branch beside it (`heron`) are the controls.
     * yii3 lost the same `allOf` one property down a class it holds as the decoded array (`kiwi:
     * Umber|array|null`, `Umber.pika`); a class symfony falls back from (`wolf`) and one built by
     * `allOf` (`lynx`) are pinned beside it.
     */
    public function testAnAllOfMemberOfAUnionComponentHeldRawIsJudged(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'stoat' => ['anyOf' => [['not' => ['type' => 'object']], $ref('Mauve')]],
                            'bare' => ['anyOf' => [['not' => ['type' => 'object']], $ref('Plum')]],
                            'heron' => [
                                'anyOf' => [
                                    ['allOf' => [$ref('Teal'), ['type' => 'integer', 'multipleOf' => 5]]],
                                    $ref('Ochre'),
                                ],
                            ],
                            'kiwi' => ['oneOf' => [['type' => 'array', 'items' => ['type' => 'integer']], $ref('Umber')]],
                            'lynx' => ['oneOf' => [['type' => 'array', 'items' => ['type' => 'integer']], $ref('Sepia')]],
                            'wolf' => ['anyOf' => [['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string']], $ref('Kit')]],
                            'mink' => ['anyOf' => [['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string']], $ref('Pet')]],
                        ],
                    ],
                    'Umber' => [
                        'type' => 'object',
                        'properties' => [
                            'pika' => [
                                'oneOf' => [
                                    [
                                        'type' => 'object',
                                        'allOf' => [['type' => 'object', 'properties' => ['tern' => ['type' => 'number']], 'required' => ['tern']]],
                                    ],
                                    ['type' => 'object', 'properties' => ['newt' => ['type' => 'string']], 'required' => ['newt']],
                                ],
                            ],
                        ],
                    ],
                    'Pet' => [
                        'oneOf' => [$ref('Cub'), $ref('Dog')],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['cub' => '#/components/schemas/Cub', 'dog' => '#/components/schemas/Dog'],
                        ],
                    ],
                    'Cub' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string'],
                            'paw' => [
                                'oneOf' => [
                                    [
                                        'type' => 'object',
                                        'allOf' => [['type' => 'object', 'properties' => ['tern' => ['type' => 'number']], 'required' => ['tern']]],
                                    ],
                                    ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                    'Dog' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind']],
                    'Sepia' => [
                        'allOf' => [
                            $ref('Bone'),
                            ['type' => 'object', 'properties' => ['vole' => ['type' => 'string']], 'required' => ['vole']],
                        ],
                    ],
                    'Mauve' => [
                        'oneOf' => [
                            [
                                'type' => 'object',
                                'allOf' => [['type' => 'object', 'properties' => ['tern' => ['type' => 'number']], 'required' => ['tern']]],
                            ],
                            ['type' => 'object', 'properties' => ['newt' => ['type' => 'string']], 'required' => ['newt']],
                        ],
                    ],
                    'Plum' => [
                        'oneOf' => [
                            ['type' => 'object', 'properties' => ['tern' => ['type' => 'number']], 'required' => ['tern']],
                            ['type' => 'object', 'properties' => ['newt' => ['type' => 'string']], 'required' => ['newt']],
                        ],
                    ],
                    'Kit' => [
                        'type' => 'object',
                        'required' => ['paw'],
                        'properties' => [
                            'paw' => [
                                'oneOf' => [
                                    [
                                        'type' => 'object',
                                        'allOf' => [['type' => 'object', 'properties' => ['tern' => ['type' => 'number']], 'required' => ['tern']]],
                                    ],
                                    ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                    'Bone' => ['type' => 'object', 'properties' => ['tern' => ['type' => 'number']], 'required' => ['tern']],
                    'Teal' => ['type' => 'integer', 'enum' => [45, 60]],
                    'Ochre' => [
                        'oneOf' => [
                            [
                                'type' => 'object',
                                'allOf' => [
                                    ['type' => 'object', 'properties' => ['tern' => ['type' => 'number']], 'required' => ['tern']],
                                    [
                                        'type' => 'object',
                                        'properties' => ['ibis' => ['type' => 'boolean'], 'macaw' => ['type' => 'boolean']],
                                        'required' => ['ibis', 'macaw'],
                                    ],
                                ],
                            ],
                            [
                                'type' => 'object',
                                'properties' => ['newt' => ['type' => 'string'], 'bison' => ['type' => 'boolean']],
                                'required' => ['newt'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $payloads = [];
        foreach (['stoat', 'bare'] as $property) {
            $payloads += [
                sprintf('{"%s":{}}', $property) => false,
                sprintf('{"%s":{"tern":"x"}}', $property) => false,
                sprintf('{"%s":{"tern":1}}', $property) => true,
                sprintf('{"%s":{"newt":"a"}}', $property) => true,
                sprintf('{"%s":5}', $property) => true,
                sprintf('{"%s":"x"}', $property) => true,
            ];
        }
        $payloads += [
            '{"heron":{}}' => false,
            '{"heron":{"macaw":false}}' => false,
            '{"heron":{"bison":"zzq"}}' => false,
            '{"heron":{"tern":1}}' => false,
            '{"heron":{"tern":1,"ibis":true,"macaw":false}}' => true,
            '{"heron":{"newt":"a"}}' => true,
            '{"heron":{"newt":"a","bison":"zzq"}}' => false,
            '{"heron":45}' => true,
            '{"heron":50}' => false,
            '{"heron":"x"}' => false,
            '{"kiwi":[1]}' => true,
            '{"kiwi":{}}' => true,
            '{"kiwi":{"pika":{}}}' => false,
            '{"kiwi":{"pika":{"tern":"x"}}}' => false,
            '{"kiwi":{"pika":{"tern":1}}}' => true,
            '{"kiwi":{"pika":{"newt":"a"}}}' => true,
            '{"lynx":[1]}' => true,
            '{"lynx":{"vole":"x"}}' => false,
            '{"lynx":{"tern":1}}' => false,
            '{"lynx":{"tern":1,"vole":"x"}}' => true,
            '{"lynx":{"tern":"x","vole":"x"}}' => false,
            '{"wolf":["a"]}' => true,
            '{"wolf":{"paw":"x"}}' => true,
            '{"wolf":{"paw":{"tern":1}}}' => true,
            '{"wolf":{"paw":{}}}' => false,
            '{"wolf":{"paw":{"tern":"x"}}}' => false,
            '{"wolf":{"paw":1}}' => false,
            '{"mink":{"paw":{}}}' => false,
            '{"mink":{"paw":{"tern":"x"}}}' => false,
            '{"mink":{"kind":"cub","paw":{"tern":1}}}' => true,
            '{"mink":{"kind":"dog"}}' => true,
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union component raw allOf member',
                payloads: $payloads,
                // Symfony builds `Umber` and, for `pika`, tries the first class of the inline union: the
                // framework boundary of README.support-matrix ("an inline union of classes").
                diverging: [GenerationMode::Symfony->value => ['{"kiwi":{"pika":{"newt":"a"}}}' => null]],
            ),
        );
    }

    /**
     * A property inside an inline `allOf` branch that references a component admitting null —
     * `urchin: {$ref: Amber}` with `Amber: {type: object, nullable: true}` (3.1: `[object, null]`),
     * its items, an array alias reached through a chain, a union with such a branch, the 3.1
     * nullable scalar alias union and the null alias — admits null just like the same property
     * outside the `allOf`. Only a schema's own `properties` had their references normalized, so
     * the branch kept the bare reference: runtime refused the null at deserialization, laravel and
     * laravel-data with `validation.array`, symfony and yii3 in their object type rule. Covered for a
     * top-level `allOf` component (with a nested `allOf`) and for an inline `allOf` property; the list
     * outside any `allOf` is the control.
     */
    #[DataProvider('openApiVersions')]
    public function testAPropertyOfAnAllOfBranchTakesTheNullItsReferenceAdmits(string $version): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $is31 = $version === '3.1.0';
        $branchProperties = [
            'urchin' => $ref('Amber'),
            'heron' => ['type' => 'array', 'items' => $ref('Amber')],
            'sable' => $ref('Pewter'),
            'tapir' => ['anyOf' => [$ref('Amber'), ['type' => 'integer']]],
        ];
        if ($is31) {
            $branchProperties += [
                'ocelot' => ['anyOf' => [$ref('Pebble'), ['type' => 'null']]],
                'pika' => $ref('Hollow'),
            ];
        }
        $schemas = [
            'Probe' => [
                'type' => 'object',
                'properties' => [
                    'zebu' => $ref('Zebu'),
                    'heron' => ['type' => 'array', 'items' => $ref('Amber')],
                    'mole' => [
                        'allOf' => [
                            ['type' => 'object', 'properties' => ['otter' => ['type' => 'integer']]],
                            ['type' => 'object', 'properties' => $branchProperties],
                        ],
                    ],
                ],
            ],
            'Amber' => $is31
                ? ['type' => ['object', 'null'], 'properties' => ['hyena' => ['type' => 'string']]]
                : ['type' => 'object', 'nullable' => true, 'properties' => ['hyena' => ['type' => 'string']]],
            'Pewter' => $ref('PewterBase'),
            'PewterBase' => $is31
                ? ['type' => ['array', 'null'], 'items' => ['type' => 'integer']]
                : ['type' => 'array', 'nullable' => true, 'items' => ['type' => 'integer']],
            'Zebu' => [
                'allOf' => [
                    ['type' => 'object', 'properties' => $branchProperties],
                    ['allOf' => [['type' => 'object', 'properties' => ['wren' => $ref('Amber')]]]],
                ],
            ],
        ];
        if ($is31) {
            $schemas += [
                'Pebble' => ['type' => 'string'],
                'Hollow' => ['type' => 'null'],
            ];
        }
        $spec = ['openapi' => $version, 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => $schemas]];
        $payloads = [];
        foreach (['zebu', 'mole'] as $container) {
            $member = static fn(string $body): string => sprintf('{"%s":{%s}}', $container, $body);
            $payloads += [
                $member('"urchin":null') => true,
                $member('"urchin":{"hyena":"x"}') => true,
                $member('"urchin":{"hyena":1}') => false,
                $member('"urchin":"x"') => false,
                $member('"heron":[null]') => true,
                $member('"heron":[{"hyena":"x"}]') => true,
                $member('"heron":["x"]') => false,
                $member('"sable":null') => true,
                $member('"sable":[1]') => true,
                $member('"sable":["a"]') => false,
                $member('"tapir":null') => true,
                $member('"tapir":3') => true,
                $member('"tapir":"x"') => false,
            ];
            if ($is31) {
                $payloads += [
                    $member('"ocelot":null') => true,
                    $member('"ocelot":"s"') => true,
                    $member('"ocelot":3') => false,
                    $member('"pika":null') => true,
                    $member('"pika":1') => false,
                ];
            }
        }
        $payloads += [
            '{"heron":[null]}' => true,
            '{"heron":["x"]}' => false,
            '{"zebu":{"wren":null}}' => true,
            '{"zebu":{"wren":"x"}}' => false,
            '{"mole":{"otter":1,"urchin":null}}' => true,
            '{"mole":{"otter":"x","urchin":null}}' => false,
        ];

        // Both as outside an `allOf` (README.support-matrix): laravel-data's `#[DataCollectionOf]` has no
        // null item, and symfony's serializer builds a scalar item into an empty object on 7.4.10.
        $diverging = [];
        foreach (['{"heron":%s}', '{"zebu":{"heron":%s}}', '{"mole":{"heron":%s}}'] as $shape) {
            $diverging[GenerationMode::LaravelData->value][sprintf($shape, '[null]')] = false;
            $diverging[GenerationMode::Symfony->value][sprintf($shape, '["x"]')] = null;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'allof branch ref null ' . $version,
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A `$ref` with an `enum` beside it, on a property of an inline object branch of a union Symfony
     * holds as the decoded array (the `array` member is what keeps it decoded). In OpenAPI 3.1 the
     * sibling asserts. The extraction left the members to the backed enum the property became, which
     * the decoded array never holds: `{"pet": {"colour": "zzq"}}` passed every mode but Symfony refused
     * it. The same branch held as the built class (`plain`, no array member), the `enum` written
     * inline (`inline`), on the component (`hued`) and beside a `$ref` through `allOf` (`wrapped`)
     * are the neighbours pinned here.
     */
    public function testARefWithAnEnumBesideItInAHeldDecodedUnionBranchKeepsTheMembers(): void
    {
        $branch = static fn(array $colour): array => ['oneOf' => [
            ['type' => 'object', 'properties' => ['colour' => $colour]],
            ['type' => 'object', 'properties' => ['shape' => ['type' => 'string']], 'required' => ['shape']],
            ['type' => 'array'],
        ]];
        $hue = ['$ref' => '#/components/schemas/Hue'];
        $members = ['enum' => ['cyan', 'red']];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'pet' => $branch($hue + $members),
                    'plain' => ['oneOf' => [
                        ['type' => 'object', 'properties' => ['colour' => $hue + $members]],
                        ['type' => 'object', 'properties' => ['shape' => ['type' => 'string']], 'required' => ['shape']],
                    ]],
                    'inline' => $branch(['type' => 'string'] + $members),
                    'hued' => $branch(['$ref' => '#/components/schemas/Tint']),
                    'wrapped' => $branch(['allOf' => [$hue]] + $members),
                ]],
                'Hue' => ['type' => 'string'],
                'Tint' => ['type' => 'string'] + $members,
            ]],
        ];
        $payloads = [];
        foreach (['pet', 'plain', 'inline', 'hued', 'wrapped'] as $property) {
            $payloads['{"' . $property . '":{"colour":"cyan"}}'] = true;
            $payloads['{"' . $property . '":{"colour":"zzq"}}'] = false;
            $payloads['{"' . $property . '":{"colour":"zzq","shape":"x"}}'] = true;
        }
        $payloads['{"pet":[]}'] = true;
        $payloads['{"pet":{"colour":5}}'] = false;

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'ref enum sibling held decoded',
                payloads: $payloads,
                // Built, not held: the serializer builds the first member class and reports its enum
                // (README.support-matrix, the row on an object only a later union member accepts).
                diverging: ['symfony' => ['{"plain":{"colour":"zzq","shape":"x"}}' => false]],
            ),
        );
    }

    /**
     * A union COMPONENT of objects whose members are written inline or as an `allOf` — an `allOf` of two
     * objects, of an object and a requirement, the one-member wrapper, a `$ref` with siblings beside it,
     * a plain inline object — is built (laravel, laravel-data) or held decoded (symfony) as a component
     * of `$ref` members is. Its members were not counted as objects: symfony typed the property as the
     * bare interface and refused every object as `must be one of "Pet" ("array" given)`, laravel called
     * the interface's missing `fromValidated()` (allOf members) or threw "a union with no discriminator"
     * (inline members), and laravel-data died on a TypeError. A list of such a component (`herd`), the
     * `$ref` members (`ctl`) and a branch that only requires a key (`bare`, a value) are the neighbours
     * pinned here.
     */
    public function testAUnionComponentOfInlineOrAllOfObjectMembersIsUsable(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $object = static fn(array $properties, array $required = []): array => ['type' => 'object', 'properties' => $properties]
            + ($required === [] ? [] : ['required' => $required]);
        $integer = ['type' => 'integer'];
        $string = ['type' => 'string'];
        $boolean = ['type' => 'boolean'];
        $catOwl = ['allOf' => [$object(['cat' => $integer]), $object(['owl' => $string], ['owl'])]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'pet' => $ref('Pet'),
                    'sib' => $ref('Sib'),
                    'one' => $ref('Uno'),
                    'req' => $ref('Req'),
                    'inl' => $ref('Inl'),
                    'mix' => $ref('Mix'),
                    'wrap' => $ref('Wrap'),
                    'ctl' => $ref('Ctl'),
                    'bare' => $ref('Bare'),
                    'herd' => ['type' => 'array', 'items' => $ref('Pet')],
                ]],
                'Cat' => $object(['purr' => $boolean]),
                'Yak' => $object(['yak' => $integer], ['yak']),
                'Owl' => $object(['owl' => $string], ['owl']),
                'Pet' => ['anyOf' => [
                    ['allOf' => [$object(['fin' => $integer]), $object(['purr' => $boolean])]],
                    ['allOf' => [$object(['wing' => $integer]), $object(['bark' => $string], ['bark'])]],
                ]],
                'Sib' => ['anyOf' => [
                    $ref('Cat') + ['properties' => []],
                    ['allOf' => [$object(['wing' => $integer]), $object(['bark' => $string], ['bark'])]],
                ]],
                'Uno' => ['oneOf' => [
                    $ref('Cat') + ['properties' => []],
                    ['allOf' => [$object(['wing' => $integer]), $object(['bark' => $string], ['bark'])]],
                ]],
                'Req' => ['anyOf' => [['allOf' => [$object(['yak' => $integer]), ['required' => ['yak']]]], $catOwl]],
                'Inl' => ['anyOf' => [$object(['owl' => $boolean]), $object(['cat' => $integer, 'owl' => $boolean])]],
                'Mix' => ['anyOf' => [$ref('Yak'), $object(['owl' => $string], ['owl'])]],
                'Wrap' => ['anyOf' => [['allOf' => [$object(['yak' => $integer], ['yak'])]], $catOwl]],
                'Ctl' => ['anyOf' => [$ref('Yak'), $ref('Owl')]],
                'Bare' => ['anyOf' => [['required' => ['yak']], $catOwl]],
            ]],
        ];
        $payloads = [
            '{"pet":{"purr":true}}' => true,
            '{"pet":{"bark":"x"}}' => true,
            '{"pet":{"purr":1}}' => false,
            '{"pet":{"fin":"x"}}' => false,
            '{"pet":5}' => false,
            '{"sib":{"purr":true}}' => true,
            '{"sib":{"bark":"x"}}' => true,
            '{"sib":{"purr":1}}' => false,
            '{"one":{"purr":true}}' => true,
            '{"one":{"purr":1,"bark":"x"}}' => true,
            '{"one":{"purr":true,"bark":"x"}}' => false,
            '{"one":{"purr":1}}' => false,
            '{"req":{"yak":1}}' => true,
            '{"req":{"owl":"x"}}' => true,
            '{"req":{"yak":"x"}}' => false,
            '{"req":{"cat":1}}' => false,
            '{"inl":{"owl":true}}' => true,
            '{"inl":{"cat":1,"owl":true}}' => true,
            '{"inl":{"owl":1}}' => false,
            '{"mix":{"yak":1}}' => true,
            '{"mix":{"owl":"x"}}' => true,
            '{"mix":{"owl":1}}' => false,
            '{"wrap":{"yak":1}}' => true,
            '{"wrap":{"owl":"x"}}' => true,
            '{"wrap":{"yak":"x"}}' => false,
            '{"wrap":{"cat":1}}' => false,
            '{"ctl":{"yak":1}}' => true,
            '{"ctl":{"owl":"x"}}' => true,
            '{"ctl":{"owl":1}}' => false,
            '{"bare":{"yak":1}}' => true,
            '{"bare":{"owl":"x"}}' => true,
            '{"bare":{"owl":1}}' => false,
            '{"bare":{}}' => false,
            '{"herd":[{"purr":true},{"bark":"x"}]}' => true,
            '{"herd":[{"purr":1}]}' => false,
        ];
        $key = 'union component of inline or allOf object members';

        $this->assertSame(expected: [], actual: $this->payloadTableMisses(spec: $spec, key: $key, payloads: $payloads));
        // Symfony holds the object decoded, beside the interface a DTO built by hand holds — not `mixed`,
        // which an `allOf` member made the union before.
        $namespace = $this->namespaceFor(GenerationMode::Symfony, $key);
        $fqcn = $this->generate(spec: $spec, namespace: $namespace, mode: GenerationMode::Symfony->value);
        foreach (['pet' => 'Pet', 'sib' => 'Sib', 'one' => 'Uno', 'req' => 'Req', 'inl' => 'Inl'] as $property => $interface) {
            $this->assertSame(
                expected: sprintf('%s\%s|array|null', $namespace, $interface),
                actual: (string)(new ReflectionProperty($fqcn, $property))->getType(),
                message: $property,
            );
        }
        // The member the payload matches is the one built: the first under `anyOf`. `bare` — a branch that
        // only requires a key — is a value, which laravel-data writes back as `null` when absent: left out.
        $writeSpec = $spec;
        $writeSpec['components']['schemas']['Probe']['properties'] = array_diff_key(
            $spec['components']['schemas']['Probe']['properties'],
            ['bare' => true],
        );
        foreach (['{"req":{"owl":"x"}}' => ['req' => ['owl' => 'x']], '{"mix":{"owl":"x"}}' => ['mix' => ['owl' => 'x']], '{"inl":{"owl":true}}' => ['inl' => ['owl' => true]]] as $json => $written) {
            $this->assertSame(
                expected: array_fill(start_index: 0, count: 3, value: $written),
                actual: $this->writtenBackByTheWritingModes(spec: $writeSpec, key: $key . ' written back', json: $json),
                message: $json,
            );
        }
    }

    /**
     * A union COMPONENT that inline would be a value — a scalar branch, a map branch, a branch that
     * names no type — is that value wherever it is referenced, with an asserting keyword beside the
     * union (`minimum`, `maxLength`, `maxProperties`, …), with the union wrapped in an `allOf` (and
     * members that only constrain), or with a branch that only requires a key. Kept a class, it was an
     * empty class or an interface whose only members were the object branches: every scalar was refused
     * as no object, a map was refused, crashed or written back `{}`, and the keyword beside the union
     * was checked by nothing. The union of two real objects with a key count stays an interface (`two`),
     * and the union without a sibling (`nomax`) and the list arm (`wd`) are pinned as neighbours.
     *
     * @param array<string, mixed> $teal
     * @param array<string, bool> $payloads
     */
    #[DataProvider('valueUnionComponents')]
    public function testAValueUnionComponentIsTheValueWhereverItIsReferenced(string $key, array $teal, array $payloads): void
    {
        $members = [
            'Olive' => ['type' => 'object', 'properties' => ['k' => ['type' => 'string']], 'required' => ['k']],
            'Amber' => ['type' => 'object', 'properties' => ['m' => ['type' => 'integer']], 'required' => ['m']],
        ];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => ['type' => 'object', 'properties' => ['lynx' => ['$ref' => '#/components/schemas/Teal']]],
                    'Teal' => $teal,
                    ...$members,
                ],
            ],
        ];
        $wired = [];
        foreach ($payloads as $value => $expected) {
            $wired[sprintf('{"lynx":%s}', $value)] = $expected;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'value union component ' . $key, payloads: $wired),
        );
        if (($payloads['{"a":"x"}'] ?? false) === true) {
            $this->assertSame(
                expected: array_fill(start_index: 0, count: 3, value: ['lynx' => ['a' => 'x']]),
                actual: $this->writtenBackByTheWritingModes(spec: $spec, key: 'value union component ' . $key, json: '{"lynx":{"a":"x"}}'),
            );
        }
    }

    /**
     * A class branch judged against the raw object a neighbouring member kept as an array — a map, an
     * inline object of a nested `anyOf` — keeps the rules its property TYPES own: an `enum` (moved into
     * a backed enum), a nested class, a list of classes. Read off the constraints alone, the raw object
     * "matched" the class while breaking them: a wrong accept where no other branch matched, a false
     * "matches more than one" where the map matched too. `format` was checked already, and is pinned.
     * And a key the class declares none for is seen by the map beside it: judged on the built object's
     * declared keys alone, `{"lemur": "x"}` matched the integer map too and was refused twice.
     *
     * @param array<string, mixed> $amber
     * @param array<string, mixed> $macaw
     * @param array<string, bool|null> $payloads the value of `macaw`
     * @param list<GenerationMode> $skippedModes
     */
    #[DataProvider('rawObjectAgainstTypedPropertiesCases')]
    public function testARawObjectIsJudgedByTheRulesItsClassPropertyTypesOwn(array $amber, array $macaw, array $payloads, array $skippedModes = []): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['macaw' => $macaw]],
                'Amber' => ['type' => 'object', 'properties' => $amber],
                'Teal' => ['type' => 'object', 'properties' => ['crane' => ['type' => 'integer', 'minimum' => 5]], 'required' => ['crane']],
            ]],
        ];
        $wired = [];
        foreach ($payloads as $value => $expected) {
            $wired[sprintf('{"macaw":%s}', $value)] = $expected;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'raw object typed properties ' . md5((string)json_encode($spec)),
                payloads: $wired,
                skippedModes: $skippedModes,
            ),
        );
    }

    /**
     * A class that is one branch of a union is checked by the emitted interpreter against a spelled-out
     * schema. A list item or map value there that is itself a class (`items: $ref Teal`) was a bare
     * recurse marker with no `type: object`, the recursive fold too: a scalar item matched, the union
     * counted the branch, and laravel / laravel-data crashed building the member (a `TypeError`,
     * `CannotCreateData`). The same class held directly (`plain`) already refused it.
     */
    public function testAClassItemOfAUnionBranchIsAnObject(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'macaw' => ['oneOf' => [$ref('Amber'), ['type' => 'string']]],
                    'deep' => ['oneOf' => [$ref('Coral'), ['type' => 'string']]],
                    'twig' => ['oneOf' => [$ref('Node'), ['type' => 'string']]],
                    'gull' => ['oneOf' => [$ref('Amber'), ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]]],
                    'wren' => ['oneOf' => [$ref('Olive'), ['type' => 'string']]],
                    // Controls: the classes held directly.
                    'plain' => $ref('Amber'),
                    'olive' => $ref('Olive'),
                ]],
                'Amber' => ['type' => 'object', 'properties' => [
                    'pack' => ['type' => 'array', 'items' => $ref('Teal')],
                    'bag' => ['type' => 'object', 'additionalProperties' => $ref('Teal')],
                    'one' => $ref('Teal'),
                ]],
                'Coral' => ['type' => 'object', 'properties' => ['inner' => $ref('Amber')]],
                'Node' => ['type' => 'object', 'properties' => ['kids' => ['type' => 'array', 'items' => $ref('Node')]], 'required' => ['kids']],
                // Items that admit null: a null item still passes.
                'Olive' => ['type' => 'object', 'properties' => [
                    'pack' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Teal'), ['type' => 'null']]]],
                ]],
                'Teal' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']], 'required' => ['hue']],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'class item of a union branch',
                payloads: [
                    '{"macaw":{"pack":["x"]}}' => false,
                    '{"macaw":{"pack":[1]}}' => false,
                    '{"macaw":{"bag":{"k":"x"}}}' => false,
                    '{"macaw":{"pack":[{"hue":"red"}],"bag":{"k":{"hue":"red"}}}}' => true,
                    '{"macaw":"x"}' => true,
                    '{"macaw":{"one":"x"}}' => false,
                    '{"deep":{"inner":{"pack":["x"]}}}' => false,
                    '{"deep":{"inner":{"pack":[{"hue":"red"}]}}}' => true,
                    '{"twig":{"kids":[1]}}' => false,
                    '{"twig":{"kids":[{"kids":[]}]}}' => true,
                    '{"gull":{"pack":["x"]}}' => false,
                    '{"gull":{"pack":[{"hue":"red"}]}}' => true,
                    '{"wren":{"pack":["x"]}}' => false,
                    '{"wren":{"pack":[null,{"hue":"red"}]}}' => true,
                    '{"plain":{"pack":["x"]}}' => false,
                    '{"plain":{"pack":[{"hue":"red"}]}}' => true,
                    '{"olive":{"pack":["x"]}}' => false,
                    '{"olive":{"pack":[null,{"hue":"red"}]}}' => true,
                ],
                // laravel-data holds a reference-or-null item for the interpreter since 3.0, in 3.1 too.
            ),
        );
    }

    /**
     * `not` laid beside a generated class — a `$ref`, an `allOf: [$ref]` with and without `required`, an
     * inline object — is asked of the class's property values. The DTO-owned property rules were left
     * out of the `not` subschema as they are out of the class's own: the emptied subschema matched every
     * object, and every value was refused.
     *
     * @param array<string, mixed> $macaw
     * @param array<string, bool> $payloads the value of `macaw`
     */
    #[DataProvider('notBesideAClassCases')]
    public function testANotBesideAClassIsAskedOfItsPropertyValues(array $macaw, array $payloads): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['macaw' => $macaw]],
                'Amber' => ['type' => 'object', 'properties' => ['bison' => ['type' => 'string'], 'crane' => ['type' => 'integer']]],
            ]],
        ];
        $wired = [];
        foreach ($payloads as $value => $expected) {
            $wired[sprintf('{"macaw":%s}', $value)] = $expected;
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'not beside a class ' . md5((string)json_encode($spec)),
                payloads: $wired,
            ),
        );
    }

    /**
     * `allOf: [$ref Indigo]` is the same reference as `$ref: Indigo`. Indigo wraps a discriminated `oneOf`
     * in an `anyOf`, and the wrapped spelling lifted its members into the PHP type (`Jade|Ivory`) without
     * the discriminator: symfony tried Ivory first, its `kind` enum a collected error under
     * `#[MapRequestPayload]`, and refused a valid Jade. Held as the decoded array now, as the bare `$ref`
     * already was, and the member its tag names judges it.
     */
    public function testAnAllOfWrappedReferenceToANestedDiscriminatedUnionKeepsItsDiscriminator(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $discriminated = [
            'oneOf' => [$ref('Jade'), $ref('Ivory')],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['square' => '#/components/schemas/Jade', 'oval' => '#/components/schemas/Ivory']],
        ];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Jade' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
                'Ivory' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['oval']]]],
                'Indigo' => ['anyOf' => [$discriminated]],
                'Indigob' => ['anyOf' => [$discriminated, ['type' => 'integer']]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'ibis' => ['allOf' => [$ref('Indigo')]],
                    'ibex' => ['allOf' => [$ref('Indigob')]],
                    // Controls that already held it: the bare reference, the union written inline, and the
                    // discriminated `oneOf` on the property itself.
                    'bare' => $ref('Indigo'),
                    'inl' => ['allOf' => [['anyOf' => [$discriminated]]]],
                    'own' => $discriminated,
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'allOf-wrapped reference to a nested discriminated union',
                payloads: [
                    '{"ibis":{"kind":"square"}}' => true,
                    '{"ibis":{"kind":"oval"}}' => true,
                    '{"ibis":{"kind":"round"}}' => false,
                    '{"ibis":5}' => false,
                    '{"ibex":{"kind":"square"}}' => true,
                    '{"ibex":{"kind":"oval"}}' => true,
                    '{"ibex":5}' => true,
                    '{"ibex":{"kind":"round"}}' => false,
                    '{"bare":{"kind":"square"}}' => true,
                    '{"bare":{"kind":"round"}}' => false,
                    '{"inl":{"kind":"square"}}' => true,
                    '{"inl":{"kind":"round"}}' => false,
                    '{"own":{"kind":"square"}}' => true,
                    '{"own":{"kind":"oval"}}' => true,
                    '{"own":{"kind":"round"}}' => false,
                ],
            ),
        );
    }

    /**
     * A list item naming an alias of an empty object (`Amber: {$ref: Azure}`, `Azure: {type: object}`)
     * is an object. Inside a union component held as the decoded array, symfony read the component RAW,
     * the item still named Amber — no class, no schema of its own — and the item was written out as
     * nothing: `{"plover": [true]}` passed. The alias is followed to Azure now, as everywhere else.
     */
    public function testAListItemNamingAnAliasOfAnEmptyObjectIsAnObject(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $list = static fn(string $item): array => ['oneOf' => [['type' => 'array', 'items' => $ref($item)]]];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Azure' => ['type' => 'object'],
                'Amber' => $ref('Azure'),
                'Indigo' => $list('Amber'),
                'Indigoz' => $list('Azure'),
                'Probe' => ['type' => 'object', 'properties' => [
                    'plover' => $ref('Indigo'),
                    // Controls that already refused: the item naming Azure itself, the union inline, and
                    // the list without a union.
                    'direct' => $ref('Indigoz'),
                    'inl' => $list('Amber'),
                    'flat' => ['type' => 'array', 'items' => $ref('Amber')],
                ]],
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'list item naming an alias of an empty object',
                payloads: [
                    '{"plover":[{}]}' => true,
                    '{"plover":[{"a":1}]}' => true,
                    '{"plover":[true]}' => false,
                    '{"plover":[1]}' => false,
                    '{"direct":[{}]}' => true,
                    '{"direct":[true]}' => false,
                    '{"inl":[{}]}' => true,
                    '{"inl":[1]}' => false,
                    '{"flat":[{}]}' => true,
                    '{"flat":[1]}' => false,
                ],
            ),
        );
    }

    /**
     * A member of a discriminated union that is a class of another document, placed by `--ref` where that
     * document's own run writes it, may not name the union: that run knows nothing of it, and the two runs
     * wrote two classes into one file — laravel `implements Pet`, laravel-data `extends Pet`, symfony
     * `implements Pet` against a plain DTO. With the plain one in place, `{"pet":{"kind":"dog",…}}` was a
     * `TypeError` in laravel and laravel-data and a 500 in symfony: the holder typed `?Pet` could not take
     * the `Dog`. Both runs now write the same Dog; the holder is typed by the members and dispatched by
     * the tag (runtime, laravel, laravel-data) or held as the decoded array the tag's member judges
     * (symfony) — a list of them too. yii3 left the member of another document unchecked: `then: []`.
     * The same union as a branch of another (`mascot: $ref PetOrTag`, `PetOrTag: {oneOf: [$ref Pet,
     * {type: integer}]}`) kept the base in the type: runtime refused a Dog ("must extend or implement
     * Pet"), laravel and laravel-data threw a `TypeError` and symfony a 500 (metamorphic seed 130293).
     */
    public function testAUnionMemberAnotherDocumentWritesIsHeldByItsMembers(): void
    {
        $ref = static fn(string $target): array => ['$ref' => $target];
        $document = static fn(array $schemas): array => ['openapi' => '3.0.3', 'info' => ['title' => 'T', 'version' => '1'], 'paths' => [], 'components' => ['schemas' => $schemas]];
        $ext = $document([
            'Dog' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
        ]);
        $main = $document([
            'Probe' => ['type' => 'object', 'properties' => [
                'pet' => $ref('#/components/schemas/Pet'),
                'pets' => ['type' => 'array', 'items' => $ref('#/components/schemas/Pet')],
                // The union as a branch of another union, a component of its own.
                'mascot' => $ref('#/components/schemas/PetOrTag'),
            ]],
            'PetOrTag' => ['oneOf' => [$ref('#/components/schemas/Pet'), ['type' => 'integer']]],
            'Pet' => [
                'oneOf' => [$ref('#/components/schemas/Cat'), $ref('ext.json#/components/schemas/Dog')],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => 'ext.json#/components/schemas/Dog']],
            ],
            'Cat' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'purr' => ['type' => 'boolean']]],
        ]);
        $payloads = [
            '{"pet":{"kind":"dog","bark":2}}' => true,
            '{"pet":{"kind":"cat","purr":true}}' => true,
            '{"pets":[{"kind":"dog","bark":2},{"kind":"cat","purr":false}]}' => true,
            '{"pet":{"kind":"dog","bark":"x"}}' => false,
            '{"pets":[{"kind":"dog","bark":"x"}]}' => false,
            '{"pet":{"kind":"cow"}}' => false,
            '{"mascot":{"kind":"dog","bark":2}}' => true,
            '{"mascot":{"kind":"cat","purr":true}}' => true,
            '{"mascot":7}' => true,
            '{"mascot":{"kind":"dog","bark":"x"}}' => false,
            '{"mascot":{"kind":"cow"}}' => false,
        ];

        $workingDirectory = (string)getcwd();
        $misses = [];
        try {
            foreach (GenerationMode::cases() as $mode) {
                $namespace = $this->namespaceFor($mode, 'union member another document writes');
                $root = $this->outputDirectory . '/' . $namespace;
                mkdir($root . '/documents', 0o755, true);
                file_put_contents($root . '/documents/ext.json', json_encode($ext, JSON_THROW_ON_ERROR));
                file_put_contents($root . '/documents/main.json', json_encode($main, JSON_THROW_ON_ERROR));
                chdir($root);
                $this->runGenerateCommand([
                    '--file' => 'documents/main.json',
                    '--directory' => 'Main',
                    '--namespace' => $namespace . '\Main',
                    '--mode' => $mode->value,
                    '--ref' => ['documents/ext.json=Ext=' . $namespace . '\Ext'],
                ]);
                $writtenForTheUnion = (string)file_get_contents($root . '/Ext/Dog.php');
                $this->runGenerateCommand([
                    '--file' => 'documents/ext.json',
                    '--directory' => 'Ext',
                    '--namespace' => $namespace . '\Ext',
                    '--mode' => $mode->value,
                ]);
                $written = (string)file_get_contents($root . '/Ext/Dog.php');
                if ($writtenForTheUnion !== $written) {
                    $misses[] = $mode->value . ': the two runs write two Dogs';
                }
                $this->registerGeneratedAutoloader(namespace: $namespace . '\Main', target: $root . '/Main');
                $this->registerGeneratedAutoloader(namespace: $namespace . '\Ext', target: $root . '/Ext');
                if ($mode === GenerationMode::LaravelData) {
                    LaravelDataContainer::boot();
                }
                foreach ($payloads as $json => $expected) {
                    $outcome = $this->payloadOutcome($mode, $namespace . '\Main\Probe', (string)$json);
                    $wanted = $expected ? PayloadVerdict::Accepted : PayloadVerdict::Refused;
                    if ($outcome->verdict !== $wanted) {
                        $misses[] = sprintf('%s: %s %s (%s: %s)', $mode->value, $json, $outcome->verdict->value, $outcome->stage, $outcome->detail);
                    }
                }
            }
        } finally {
            chdir($workingDirectory);
        }

        $this->assertSame(expected: [], actual: $misses);
    }

    /**
     * The keywords an `allOf` branch states about the KEYS of the object — `additionalProperties`
     * `false` or a schema, `minProperties` / `maxProperties` — judge a class spelled as that `allOf`
     * the way they judge the plain spelling: a one-member wrapper (a component or inline), a second
     * branch beside it, a closed branch beside a `$ref` parent. Runtime emitted no object constraints
     * for such a class and both Laravel modes no closure, so `{"crane": "a", "stray": "x"}` was
     * accepted with the stray key dropped, where the plain spelling refused it.
     *
     * A branch's closure counts the names its sibling branches declare (the inherited properties are
     * not extra ones beside a parent — `testInheritedPropertiesAreNotExtraOnesBesideAParent`), but not
     * the ones the class declares beside its `allOf`: those reach no branch. Symfony and yii3 drop an
     * undeclared key before any constraint runs, and judge the branch's closure on the class they
     * merge it into (README.support-matrix, the closed-object rows), so their answer to a key a
     * closure refuses is not asserted.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool|null> $payloads
     * @param list<string> $closureOnlyRefusals payloads only the closure refuses, beside the ones with a `stray` key
     */
    #[DataProvider('allOfBranchObjectKeywordCases')]
    public function testObjectKeywordsInsideAnAllOfBranchJudgeTheClass(array $schemas, array $payloads, array $closureOnlyRefusals = []): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
        $undeclaredKeyUnseen = [];
        foreach ($payloads as $json => $expected) {
            if ($expected === false && (str_contains((string)$json, '"stray"') || in_array($json, $closureOnlyRefusals, true))) {
                $undeclaredKeyUnseen[(string)$json] = null;
            }
        }

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'allOf branch object keywords ' . md5((string)json_encode($schemas)),
                payloads: $payloads,
                diverging: ['symfony' => $undeclaredKeyUnseen, 'yii3' => $undeclaredKeyUnseen],
            ),
        );
    }

    /**
     * A union member that is a class of another document (`--ref`, its own namespace) is the class it
     * names in every mode. Symfony's interpreter resolved the short marker against the holder's own
     * namespace, so `oneOf: [{type: string, nullable: true}, {$ref: other.json#/…/Jadea}]` refused every
     * valid Jadea as "does not match any oneOf branch"; and a discriminated union with such a member, its
     * mapping left implicit, was typed `?array` with nothing checking it — `{"kind": "zzq"}` passed,
     * as did a member missing what it requires. The same shapes within one document are pinned beside.
     *
     * @param array<string, mixed> $main
     * @param array<string, mixed> $ext
     * @param array<string, bool|null> $payloads
     */
    #[DataProvider('unionMemberOfAnotherDocumentCases')]
    public function testAUnionMemberOfAnotherDocumentIsItsOwnClass(array $main, array $ext, array $payloads): void
    {
        $this->assertSame(
            expected: [],
            actual: $this->externalDocumentPayloadMisses(
                main: $main,
                ext: $ext,
                key: 'union member of another document ' . md5((string)json_encode([$main, $ext])),
                payloads: $payloads,
            ),
        );
    }

    /**
     * A discriminated union nested in an undiscriminated one more than one level down — `anyOf:
     * [{anyOf: [{type: string}, <discriminated oneOf>]}, {type: null}]` — is held as the decoded array
     * in symfony as the one-level spelling is. Typed `string|Amber|Indigo|null`, the serializer built
     * Amber for a valid `{"kind": "circle"}` and refused it for Amber's `kind` enum.
     */
    public function testADiscriminatedUnionTwoUnionsDownKeepsItsDiscriminator(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $discriminated = [
            'oneOf' => [$ref('Amber'), $ref('Indigo')],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['square' => '#/components/schemas/Amber', 'circle' => '#/components/schemas/Indigo']],
        ];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'bison' => ['anyOf' => [['anyOf' => [['type' => 'string'], $discriminated]], ['type' => 'null']]],
                    'heron' => ['anyOf' => [['anyOf' => [['type' => 'string'], $discriminated, ['type' => 'integer', 'exclusiveMaximum' => -12]]], ['type' => 'null']]],
                    // Pinned: the one-level spelling.
                    'egret' => ['anyOf' => [['type' => 'string'], $discriminated, ['type' => 'null']]],
                ]],
                'Amber' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['square']]], 'required' => ['kind']],
                'Indigo' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']]], 'required' => ['kind']],
            ]],
        ];
        $payloads = [];
        foreach (['bison', 'heron', 'egret'] as $name) {
            $payloads += [
                '{"' . $name . '":{"kind":"circle"}}' => true,
                '{"' . $name . '":{"kind":"square"}}' => true,
                '{"' . $name . '":"x"}' => true,
                '{"' . $name . '":null}' => true,
                '{"' . $name . '":{"kind":"oval"}}' => false,
                '{"' . $name . '":true}' => false,
            ];
        }
        $payloads += ['{"heron":-20}' => true, '{"heron":5}' => false];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(spec: $spec, key: 'discriminated union two unions down', payloads: $payloads),
        );
    }

    /**
     * A list item or map value that is a string enum or null — a `$ref` made nullable by 3.0's `nullable`,
     * by an `allOf` wrapper, by `anyOf` / `oneOf` beside `{type: null}`, or the inline enum with
     * `nullable` — accepts its null in symfony: typed `?Nonnull`, `BackedEnumNormalizer` refused it
     * ("neither an integer nor a string"). It is held as the string it arrives as, the callback checking
     * the enum, as the inline enum that lists `null` itself always was.
     *
     * @param array<string, mixed> $member
     * @param array<string, mixed> $schemas
     * @param array<string, bool> $payloads the string enum's when empty
     */
    #[DataProvider('nullableEnumContainerMemberCases')]
    public function testANullableEnumListItemOrMapValueAcceptsNull(string $version, array $member, array $schemas = [], array $payloads = []): void
    {
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'otter' => ['type' => 'object', 'additionalProperties' => $member],
                    'lynx' => ['type' => 'array', 'items' => $member],
                ]],
                'Nonnull' => ['type' => 'string', 'enum' => ['violet', 'cyan']],
                ...$schemas,
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'nullable enum container member ' . md5((string)json_encode($spec)),
                payloads: $payloads !== [] ? $payloads : [
                    '{"otter":{"ka":null}}' => true,
                    '{"otter":{"ka":"cyan","kb":null}}' => true,
                    '{"otter":{"ka":"blue"}}' => false,
                    '{"otter":{"ka":3}}' => false,
                    '{"lynx":[null]}' => true,
                    '{"lynx":["violet",null]}' => true,
                    '{"lynx":["blue"]}' => false,
                    '{"lynx":[true]}' => false,
                ],
            ),
        );
    }

    /**
     * An `allOf` of scalar fragments is that scalar wherever it sits — with an `enum` or `const`
     * fragment (`allOf: [{type: integer}, {enum: [6, 9, 0]}]`), around a `$ref` to a scalar with value
     * keywords beside it (`allOf: [{$ref: Mauve, multipleOf: 2}]`), around a scalar component that is
     * itself a one-member `allOf`, and as 3.0 list items `{allOf: [{$ref: X}], nullable: true}`. Read as
     * no scalar, a union of such branches became an empty class that refused every value, the wrapped
     * reference named a class that was never written, and the list items lost their class.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool|null> $payloads
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('scalarAllOfFoldCases')]
    public function testAScalarAllOfFoldsWhereverItSits(string $version, array $schemas, array $payloads, array $diverging = []): void
    {
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'scalar allOf fold ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A 3.1 tuple whose tail `items` the class spells differently from the use site (fuzz seed 96148):
     * `items: {anyOf: [$ref Saffron, {type: null}]}` beside `prefixItems: [{type: string}, …]` on a key of
     * an inline object. The runtime validator dropped the `prefixItems` the class holds alike and kept
     * the use-site `items` alone — which then judged EVERY element, and refused the leading string as
     * no number. On the property itself, and with the tail a bare reference, it already worked.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool|null> $payloads
     */
    #[DataProvider('tupleTailCases')]
    public function testATupleHoldsItsTailItemsPastThePrefixOnly(array $schemas, array $payloads): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'tuple tail ' . md5((string)json_encode($spec)),
                payloads: $payloads,
            ),
        );
    }

    /**
     * The typed shapes behind `testAScalarAllOfFoldsWhereverItSits()`: a date beside a component that is a
     * one-member `allOf` of a string is the date its plain spelling is, and 3.0 nullable list items
     * wrapped in an `allOf` are their class or null.
     */
    public function testAScalarAllOfFoldKeepsItsPhpType(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'panda' => ['allOf' => [['format' => 'date'], $ref('Ambera')]],
                    'newt' => ['type' => 'array', 'items' => ['allOf' => [$ref('Nonnull')], 'nullable' => true]],
                ]],
                'Ambera' => ['allOf' => [['type' => 'string']]],
                'Nonnull' => ['type' => 'object', 'properties' => ['wombat' => ['type' => 'string']]],
            ]],
        ];
        foreach ([GenerationMode::Runtime, GenerationMode::Symfony, GenerationMode::Yii3] as $mode) {
            $fqcn = $this->generate($spec, $this->namespaceFor($mode, 'scalar allOf fold php type'), $mode->value);
            $panda = (new ReflectionProperty($fqcn, 'panda'))->getType();
            $this->assertStringStartsWith(prefix: 'DateTimeImmutable', string: ltrim((string)$panda, '?'), message: $mode->value);
        }
        $request = Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"newt":[{"wombat":"x"},null]}',
        );
        $dto = (new DtoDeserializer())->deserialize(
            request: $request,
            dtoClass: $this->generate($spec, $this->namespaceFor(GenerationMode::Runtime, 'scalar allOf fold php type'), 'runtime'),
        );
        $newt = (new ReflectionProperty($dto, 'newt'))->getValue($dto);
        $this->assertIsArray($newt);
        $this->assertInstanceOf(expected: substr($dto::class, 0, -strlen('Probe')) . 'Nonnull', actual: $newt[0]);
        $this->assertNull($newt[1]);
    }

    /**
     * An `allOf` naming an ENUM component of another document — `[{type: string}, {$ref:
     * other.json#/…/Amber}]` — is that enum, as its local spelling is. Taken as a parent class, the
     * property's class extended the final enum and PHP refused to load it.
     *
     * @param array<string, mixed> $kind
     */
    #[DataProvider('externalEnumInAllOfCases')]
    public function testAnExternalEnumInAnAllOfIsTheEnum(array $kind): void
    {
        $this->siblingDocuments = ['other.json' => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'O', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Amber' => ['type' => 'string', 'enum' => ['circle', 'square']]]],
        ]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['kind' => $kind]]]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'external enum in allOf ' . md5((string)json_encode($kind)),
                payloads: ['{"kind":"circle"}' => true, '{"kind":"square"}' => true, '{"kind":"tri"}' => false, '{"kind":5}' => false],
            ),
        );
    }

    /**
     * An undiscriminated union COMPONENT of objects in ANOTHER document — `{$ref: other.json#/…/Amber}`,
     * `Amber: {oneOf: [<object>, <object>]}` — builds the member a payload matches, as the local spelling
     * does. Runtime spelled out only a local pointer's members, so the property named the interface alone
     * and `DtoDeserializer` refused every object: "Unsupported type: …\Amber" (metamorphic moveToOtherFile).
     *
     * @param array<string, mixed> $plover
     */
    #[DataProvider('externalUnionComponentCases')]
    public function testAnExternalUnionComponentOfObjectsBuildsItsMember(array $plover, array $payloads): void
    {
        $this->siblingDocuments = ['other.json' => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'O', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Amber' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['ferret' => ['type' => 'integer', 'enum' => [9]]], 'required' => ['ferret']],
                ['type' => 'object', 'properties' => ['gibbon' => ['type' => 'string']], 'required' => ['gibbon']],
            ]]]],
        ]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['plover' => $plover]]]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'external union component ' . md5((string)json_encode($plover)),
                payloads: $payloads,
            ),
        );
    }

    /**
     * An enum component of ANOTHER document as a map value or a list item — `additionalProperties:
     * {$ref: other.json#/…/Crimson}` — keeps its members, as the local spelling does. Only local
     * pointers were read for the members, so yii3 accepted `{"ka": 5}` and `{"ka": null}` where the
     * enum is `[-6]`.
     *
     * @param array<string, mixed> $ocelot
     * @param array<string, bool> $payloads
     */
    #[DataProvider('externalEnumAsContainerValueCases')]
    public function testAnExternalEnumAsAMapValueOrListItemIsChecked(array $ocelot, array $payloads): void
    {
        $crimson = ['Crimson' => ['type' => 'integer', 'enum' => [-6]]];
        $external = str_contains((string)json_encode($ocelot), 'other.json');
        if ($external) {
            $this->siblingDocuments = ['other.json' => [
                'openapi' => '3.0.3',
                'info' => ['title' => 'O', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => $crimson],
            ]];
        }
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['ocelot' => $ocelot]]] + ($external ? [] : $crimson)],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'external enum container value ' . md5((string)json_encode($ocelot)),
                payloads: $payloads,
            ),
        );
    }

    /**
     * `{$ref: other.json#/…/Fox, properties: {egret: …}}` — a reference into ANOTHER document with keys
     * beside it — is both the class and the keys, as the local spelling is. Only a local pointer was
     * merged into the `allOf`, so symfony and yii3 typed the bare `Fox` and accepted an `egret` item
     * outside its enum.
     *
     * @param array<string, mixed> $marten
     */
    #[DataProvider('externalReferenceWithSiblingsCases')]
    public function testAnExternalReferenceKeepsTheKeysBesideIt(array $marten): void
    {
        $fox = ['Fox' => ['type' => 'object', 'properties' => ['tail' => ['type' => 'string']], 'required' => ['tail']]];
        $external = str_contains((string)json_encode($marten), 'other.json');
        if ($external) {
            $this->siblingDocuments = ['other.json' => [
                'openapi' => '3.1.0',
                'info' => ['title' => 'O', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => $fox],
            ]];
        }
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['marten' => $marten]]] + ($external ? [] : $fox)],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'external reference with siblings ' . md5((string)json_encode($marten)),
                payloads: [
                    '{"marten":{"egret":["violet"],"tail":"x"}}' => true,
                    '{"marten":{"egret":[2.5],"tail":"x"}}' => false,
                    '{"marten":{"egret":["violet"]}}' => false,
                ],
            ),
        );
    }

    /**
     * A `$ref` to a MAP component whose values name a class component that admits null — `Den:
     * {type: object, additionalProperties: {$ref: Fern}}`, Fern `type: [object, null]` or 3.0 `nullable:
     * true` — admits a null value, as the same map written inline does. The property was typed
     * `array<string, ?Fern>` while its constraints said only `type: object`, so runtime refused
     * `{"ka": null}`.
     *
     * @param array<string, mixed> $yak
     * @param array<string, mixed> $fern
     */
    #[DataProvider('mapComponentOfNullableClassValuesCases')]
    public function testAMapComponentOfNullableClassValuesAdmitsANullValue(string $openapi, array $yak, array $fern): void
    {
        $spec = [
            'openapi' => $openapi,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['yak' => $yak]],
                'Den' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Fern']],
                'Fern' => $fern,
            ]],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'map component nullable class values ' . md5((string)json_encode([$openapi, $yak, $fern])),
                payloads: [
                    '{"yak":{"ka":null}}' => true,
                    '{"yak":{"ka":{"ear":3}}}' => true,
                    '{"yak":{"ka":{"ear":"x"}}}' => false,
                    '{"yak":{"ka":5}}' => false,
                ],
                // README.support-matrix: laravel-data's `#[DataCollectionOf]` has no null value; the
                // Symfony serializer builds a scalar map value into a requirement-free class.
                diverging: [
                    GenerationMode::LaravelData->value => ['{"yak":{"ka":null}}' => false],
                    GenerationMode::Symfony->value => ['{"yak":{"ka":5}}' => null],
                ],
            ),
        );
    }

    /**
     * A discriminated union of ANOTHER document — `gecko: {$ref: other.json#/…/Shape}`, bare or beside
     * a null branch — is dispatched on its discriminator, as the local union is. Only local pointers
     * were recognised as a union, so yii3 accepted `{"kind": "zzz"}` and even a list.
     *
     * @param array<string, mixed> $gecko
     * @param array<string, bool|null> $payloads
     */
    #[DataProvider('externalDiscriminatedUnionCases')]
    public function testAnExternalDiscriminatedUnionIsDispatched(array $gecko, array $payloads): void
    {
        $member = static fn(string $tag): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string', 'enum' => [$tag]]],
        ];
        $shapes = [
            'Shape' => [
                'anyOf' => [['$ref' => '#/components/schemas/Olive'], ['$ref' => '#/components/schemas/Coral']],
                'discriminator' => [
                    'propertyName' => 'kind',
                    'mapping' => ['oval' => '#/components/schemas/Olive', 'square' => '#/components/schemas/Coral'],
                ],
            ],
            'Olive' => $member('oval'),
            'Coral' => $member('square'),
        ];
        $external = str_contains((string)json_encode($gecko), 'other.json');
        if ($external) {
            $this->siblingDocuments = ['other.json' => [
                'openapi' => '3.1.0',
                'info' => ['title' => 'O', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => $shapes],
            ]];
        }
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['gecko' => $gecko]]] + ($external ? [] : $shapes)],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'external discriminated union ' . md5((string)json_encode($gecko)),
                payloads: $payloads,
            ),
        );
    }

    /**
     * A union branch that names its target through an ANNOTATED reference inside a one-member `allOf` —
     * `{allOf: [{$ref: Seven, description: …}]}` — is that target, as the bare `{allOf: [{$ref: Seven}]}`
     * is. The reference finder took only a fragment whose ONLY key was `$ref`; the annotated one went to
     * the keyword extraction, which drops a `$ref`, and the branch asserted nothing: every mode's `anyOf`
     * accepted every value, and laravel built the property from values no member takes (a TypeError).
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('annotatedReferenceInAUnionBranchCases')]
    public function testAnAnnotatedReferenceInAUnionBranchIsTheReference(
        string $version,
        array $schemas,
        array $payloads,
        array $diverging = [],
    ): void {
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'annotated ref in union branch ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A COMPONENT whose body narrows another one — a `$ref` to a scalar with an `enum` beside it, or a
     * map wrapped in a one-member `allOf` — is the value it narrows to, as the same schema written on
     * the property is. Classified as written, neither was a scalar alias nor a map: each became an
     * empty class, so symfony and yii3 refused the one valid number as "must be an object" and took any
     * map unchecked.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool> $payloads
     */
    #[DataProvider('narrowingComponentBodyCases')]
    public function testAComponentBodyThatNarrowsAnotherSchemaIsThatSchema(array $schemas, array $payloads): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'narrowing component body ' . md5((string)json_encode($spec)),
                payloads: $payloads,
            ),
        );
    }

    /**
     * A union COMPONENT as one branch of a property beside a scalar or a list (`anyOf: [{$ref: Coral},
     * {type: boolean}]`) is held by yii3 as the decoded array — nothing builds the interface — and its
     * members are checked against it, a member `{$ref: Teal, properties: …, required: …}` included.
     * Such a member was left to a class never built: `{}` passed both members' `required` and a wrong
     * type passed the referenced class's property (fuzz seeds 44013, 44027).
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool> $payloads
     */
    #[DataProvider('unionComponentBesideAScalarCases')]
    public function testAUnionComponentBesideAScalarChecksItsMembers(array $schemas, array $payloads): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'union component beside a scalar ' . md5((string)json_encode($spec)),
                payloads: $payloads,
            ),
        );
    }

    /**
     * A scalar written as an `allOf` of plain fragments — `{allOf: [{type: integer}, {maximum: 15}]}` —
     * is the flat `{type: integer, maximum: 15}` it spells, wherever it stands: behind a nullable
     * reference (`{allOf: [$ref Ivory], nullable: true}`, the `nullable` relaxes the scalar the alias
     * spells), and as a member of a wider `allOf` (every fragment still constrains the value). The split
     * spelling lost both: `null` was refused by the branch `type`, and a nested `allOf` member was
     * dropped from the table as if a nested DTO checked it. A `nullable` written beside the fragments
     * themselves stays the node's own: each fragment's `type` still refuses `null` (README.validation,
     * "`allOf` keeps each branch independently"; `testSchemaAssertionsAcrossModes`, "allOf preserves
     * nullable scope").
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool> $payloads
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('splitScalarAllOfCases')]
    public function testASplitScalarAllOfIsTheFlatScalar(array $schemas, array $payloads, array $diverging = [], string $version = '3.0.3'): void
    {
        $spec = [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'split scalar allOf ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * A reference wrapped in a one-member `allOf` is that reference, whatever asserts beside it:
     * `{allOf: [{$ref: Coral, maxItems: 1}]}` is `{$ref: Coral, maxItems: 1}`, and a component `Olive:
     * {allOf: [{$ref: Scarlet}]}` is the alias `Olive: {$ref: Scarlet}`. A container bound beside the
     * wrapped reference kept it wrapped, and the wrapper was typed by the class of a list or map component
     * that is no class: never generated (runtime "Unsupported type", laravel "Class not found"), refusing
     * every list in symfony, losing the bound in yii3 and a map's values everywhere. A component alias
     * spelled with the wrapper became an empty class taking any map, and pinned no object in symfony.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool|null> $payloads
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('allOfWrappedReferenceCases')]
    public function testAReferenceWrappedInAOneMemberAllOfIsThatReference(array $schemas, array $payloads, array $diverging = []): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'allOf wrapped reference ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * `{allOf: [{allOf: [{$ref: X}], nullable: true}]}` — the 3.0 idiom `{allOf: [{$ref: X}], nullable:
     * true}` wrapped once more — is that idiom, and so `{$ref: X, nullable: true}`. Every reader unwrapped
     * one layer only: a list alias X was typed by its class, which is never written (runtime refused every
     * payload, symfony could not denormalize the map, laravel died on "Class not found", yii3 refused the
     * null), and an object or scalar item or map value lost its null. A union of lists whose items are
     * `{allOf: [{$ref: Shape}]}`, Shape a union component, beside `{type: null}` is the list of Shape:
     * symfony held it as a bare list and let any item through. The one-layer and bare spellings, which
     * already worked, are pinned beside each.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool|null> $payloads
     * @param array<string, array<string, bool|null>> $diverging
     */
    #[DataProvider('nestedAllOfWrapperCases')]
    public function testANestedAllOfWrapperIsTheOneLayerSpelling(string $openapi, array $schemas, array $payloads, array $diverging = []): void
    {
        $spec = [
            'openapi' => $openapi,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'nested allOf wrapper ' . md5((string)json_encode($spec)),
                payloads: $payloads,
                diverging: $diverging,
            ),
        );
    }

    /**
     * Symfony-only shapes of a date-time default, a date map or list wrapped in `allOf`, and an enum
     * inside an object branch held as the decoded array: a nullable date-time union with a default
     * emitted `new DateTimeImmutable(…)` as a property initialiser (a load fatal), the wrapped date
     * values lost their format and type check, and the branch's property enum read as a bare integer.
     *
     * @param array<string, mixed> $schemas
     * @param array<string, bool|null> $payloads
     */
    #[DataProvider('symfonyTemporalAndBranchEnumCases')]
    public function testSymfonyTemporalDefaultsWrappedDatesAndBranchEnums(array $schemas, array $payloads): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];

        $this->assertSame(
            expected: [],
            actual: $this->payloadTableMisses(
                spec: $spec,
                key: 'symfony temporal and branch enum ' . md5((string)json_encode($spec)),
                payloads: $payloads,
            ),
        );
    }

    /**
     * The values of a map component wrapped with a bound are written back, not dropped as the
     * properties of an empty class.
     */
    public function testABoundMapComponentWrappedInAnAllOfKeepsItsValues(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Probe' => ['type' => 'object', 'properties' => ['heron' => ['allOf' => [['$ref' => '#/components/schemas/Moss', 'minProperties' => 1]]]]],
                    'Moss' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                ],
            ],
        ];
        $json = '{"heron":{"a":1,"b":2}}';

        $this->assertSame(expected: $json, actual: $this->runtimeRoundTrip($spec, 'bound map wrapped in allOf', $json));
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            $this->assertSame(expected: $json, actual: $this->writtenBack($mode, $spec, 'bound map wrapped in allOf', $json));
        }
    }

    /**
     * A union of objects in a property's `allOf`, beside an object member: one class whose object is one
     * of the branches. Runtime kept the union inside the `allOf` — the keys only its branches name were
     * not declared, dropped on hydration — and checked its `$ref` branch as "is that class" on the object
     * it had hydrated as another: the valid `{"a": 1, "x": 1}` refused, "must be Two".
     *
     * @param array<string, mixed> $property
     */
    #[DataProvider('unionBesideAnObjectInAnAllOf')]
    public function testAUnionBesideAnObjectInAnAllOfJudgesThatObject(array $property): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'One' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                'Two' => ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'integer']]],
                'Probe' => ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $property]],
            ]],
        ];
        $key = 'union beside object ' . md5((string)json_encode($property));
        foreach (GenerationMode::cases() as $mode) {
            foreach (
                [
                    ['{"f":{"a":1,"x":1}}', '{"f":{"a":1}}'],
                    ['{"f":{"a":1,"b":1,"y":1}}', '{"f":{"a":1,"x":1,"y":1}}'],
                ] as [$valid, $invalid]
            ) {
                $this->assertSame(
                    expected: ['valid' => true, 'invalid' => false],
                    actual: $this->verdict($mode, $spec, $key, $valid, $invalid),
                    message: $mode->value . ': ' . $valid . ' / ' . $invalid,
                );
            }
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function unionBesideAnObjectInAnAllOf(): iterable
    {
        $union = ['oneOf' => [['$ref' => '#/components/schemas/Two'], ['required' => ['y'], 'properties' => ['y' => true]]]];
        $open = ['allOf' => [['$ref' => '#/components/schemas/One'], ['properties' => ['b' => true]], $union]];
        yield 'inside the allOf' => [$open];
        yield 'inside the allOf, closed' => [[...$open, 'unevaluatedProperties' => false]];
        yield 'beside the allOf' => [['allOf' => [['$ref' => '#/components/schemas/One'], ['properties' => ['b' => true]]], ...$union]];
    }

    /**
     * Shapes `SpellingEquivalenceTest` found answering by how they were written, each judged as the schema
     * says in every mode that can see the body (`modes`):
     *
     *   a closed union component — runtime checked the keys of the BUILT member, so the `z` it dropped
     *   passed `additionalProperties: false` and the `a` it kept was refused (symfony and yii3 cannot
     *   see an undeclared key at all, the closed DTO-shaped row);
     *   two references in an `allOf` branch one object deeper — both dropped, the branch read `{}`;
     *   a union inside an `allOf` member — "is One" asked of the class the `allOf` builds;
     *   a component `enum` no PHP enum can hold — written as an empty class;
     *   a nullable property restated as `true` in an `allOf` — merged as a plain integer, null failed to build.
     *
     * @param array<string, mixed> $property
     * @param list<string> $modes
     */
    #[DataProvider('shapesWhoseSpellingDecided')]
    public function testAShapeIsJudgedAsItsSchemaSaysHoweverSpelled(array $property, string $valid, string $invalid, array $modes): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'One' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                'Two' => ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'integer']]],
                'Closed' => [
                    'anyOf' => [['$ref' => '#/components/schemas/One'], ['required' => ['y'], 'properties' => ['y' => true]]],
                    'additionalProperties' => false,
                ],
                'Mixed' => ['enum' => [6, 'foo', [], true, ['foo' => 12]]],
                'Probe' => ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $property]],
            ]],
        ];
        $key = 'spelling decided ' . md5((string)json_encode($property));
        foreach (GenerationMode::cases() as $mode) {
            if (!in_array($mode->value, $modes, true)) {
                continue;
            }
            $this->assertSame(
                expected: ['valid' => true, 'invalid' => false],
                actual: $this->verdict($mode, $spec, $key, $valid, $invalid),
                message: $mode->value . ': ' . $valid . ' / ' . $invalid,
            );
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string, 3: list<string>}>
     */
    public static function shapesWhoseSpellingDecided(): iterable
    {
        $everyMode = array_map(static fn(GenerationMode $mode): string => $mode->value, GenerationMode::cases());
        yield 'a closed union component' => [
            ['$ref' => '#/components/schemas/Closed'],
            '{"f":{}}',
            '{"f":{"z":1}}',
            ['runtime', 'laravel', 'laravel-data'],
        ];
        yield 'two references in an allOf branch, one object deeper' => [
            ['type' => 'object', 'required' => ['g'], 'properties' => ['g' => ['oneOf' => [
                ['type' => 'object'],
                ['allOf' => [['$ref' => '#/components/schemas/Two'], ['$ref' => '#/components/schemas/One']]],
            ]]]],
            '{"f":{"g":{}}}',
            '{"f":{"g":{"x":1}}}',
            $everyMode,
        ];
        yield 'a union inside an allOf member' => [
            ['allOf' => [
                ['oneOf' => [['$ref' => '#/components/schemas/One'], ['type' => 'object', 'properties' => ['b' => ['type' => 'integer']]], ['$ref' => '#/components/schemas/Two']]],
                ['anyOf' => [['$ref' => '#/components/schemas/One'], ['required' => ['y'], 'properties' => ['y' => true]]]],
            ]],
            '{"f":{"b":"s"}}',
            '{"f":{"b":1,"x":1}}',
            $everyMode,
        ];
        yield 'a nullable property restated as any value in an allOf' => [
            ['allOf' => [
                ['type' => 'object', 'required' => ['z'], 'properties' => ['z' => ['type' => ['integer', 'null']]]],
                ['type' => 'object', 'properties' => ['z' => true]],
            ]],
            '{"f":{"z":null}}',
            '{"f":{"z":"s"}}',
            $everyMode,
        ];
        yield 'a component enum no PHP enum can hold' => [
            ['$ref' => '#/components/schemas/Mixed'],
            '{"f":6}',
            '{"f":{"foo":false}}',
            $everyMode,
        ];
    }
}
