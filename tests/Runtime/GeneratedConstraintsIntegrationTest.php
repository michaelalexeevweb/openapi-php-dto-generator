<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use BackedEnum;
use DateTimeImmutable;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\DtoDeserializerInterface;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Service\DtoClassMetadata;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use OpenapiPhpDtoGenerator\Tests\OutputDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use UnitEnum;

/**
 * Generated-constraint regression coverage.
 *
 * This is the "through the generator" integration layer: it
 * generates a DTO from an OpenAPI spec, loads it, and asserts that the validation
 * constraints actually survive into the generated getConstraints() AND are enforced
 * by DtoNormalizer::validate(). Before the allowlist was widened, keys such as
 * const/not/allOf/properties/required/additionalProperties/min|maxProperties/
 * dependentRequired/dependentSchemas/prefixItems were silently stripped by
 * GenerateDtoCommand::extractValidationConstraints, so these features only ever
 * worked when DtoValidator was called directly — never through a real DTO.
 */
final class GeneratedConstraintsIntegrationTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = OutputDirectory::of(__DIR__ . '/output-gap1');
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->outputDirectory)) {
            return;
        }

        $entries = scandir($this->outputDirectory);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            unlink($this->outputDirectory . DIRECTORY_SEPARATOR . $entry);
        }
        rmdir($this->outputDirectory);
    }

    /**
     * A schema NAMED like a class the emitted runtime file imports — `Stringable`, `RuntimeException`,
     * `Closure`, `UnsetValue`, `JsonException`. The document is entitled to those names, and every
     * generated runtime class carries imports with exactly them, which PHP resolves in two
     * incompatible ways:
     *
     *     the file DECLARING it     Fatal error: Cannot redeclare X\Stringable
     *                               (previously declared as local import) — the file never loads
     *     any SIBLING file          the `use` wins over the same-namespace class, so `Holder::$it`
     *                               was typed the GLOBAL Stringable and the payload a TypeError
     *
     * Driven end to end rather than asserted on the source, because both failures are invisible to a
     * source assertion: the first is a parse error, the second a type that reads perfectly fine.
     *
     * {@see \OpenapiPhpDtoGenerator\Command\Emit\PhpEmission} — the same bargain
     * laravel-data has always had, which runtime joined.
     */
    #[DataProvider('runtimeCollidingSchemaNameProvider')]
    public function testASchemaNamedLikeAnImportedClassStillLoadsAndHydrates(string $schemaName): void
    {
        $namespace = 'RuntimeCollide' . $schemaName;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['it'],
                        // An optional property is what pulls in the UnsetValue sentinel.
                        'properties' => [
                            'it' => ['$ref' => '#/components/schemas/' . $schemaName],
                            'note' => ['type' => 'string'],
                        ],
                    ],
                    $schemaName => [
                        'type' => 'object',
                        'required' => ['n'],
                        'properties' => ['n' => ['type' => 'integer']],
                    ],
                ]],
            ],
            outputDirectory: $this->outputDirectory,
            namespace: $namespace,
        );

        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $holder */
        $holder = $namespace . '\Holder';
        /** @var class-string<GeneratedDtoInterface> $member */
        $member = $namespace . '\\' . $schemaName;

        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"it":{"n":7}}'), $holder);

        self::assertInstanceOf(
            expected: $member,
            actual: $dto->getIt(),
            message: 'the property must be the DOCUMENT\'s class, not the library one the import would have won',
        );
        self::assertSame(7, $dto->getIt()->getN(), 'and it must carry the payload, not a default');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function runtimeCollidingSchemaNameProvider(): array
    {
        $provided = [];
        // NOT `UnsetValue`: the deserializer recognises the sentinel by short name on purpose, so
        // that name stays reserved and is warned about instead. {@see GenerateDtoCommand}
        foreach (['Stringable', 'RuntimeException', 'Closure', 'JsonException'] as $name) {
            $provided[$name . ' — a name the emitted runtime file imports'] = [$name];
        }

        return $provided;
    }

    /**
     * Generates ProbeModel from the probe fixture into a unique namespace (so each
     * test method gets its own class and PHP never sees a redeclaration) and returns
     * the fully-qualified class name after requiring every generated file.
     *
     * @return class-string<GeneratedDtoInterface>
     */
    private function generateProbeModel(string $namespace): string
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/gap1-probe.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, $namespace);

        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $fqcn */
        $fqcn = '\\' . $namespace . '\ProbeModel';
        return $fqcn;
    }

    /**
     * Generates OptionalFieldModel and returns its FQCN after requiring it.
     *
     * @return class-string<GeneratedDtoInterface>
     */
    private function generateOptionalFieldModel(string $namespace): string
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/optional-field-validation.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, $namespace);

        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $fqcn */
        $fqcn = '\\' . $namespace . '\OptionalFieldModel';
        return $fqcn;
    }

    /**
     * @return class-string<GeneratedDtoInterface>
     */
    private function generateIntFormatModel(string $namespace): string
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/int-format.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, $namespace);

        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $fqcn */
        $fqcn = '\\' . $namespace . '\IntFormatModel';
        return $fqcn;
    }

    /**
     * @return class-string<GeneratedDtoInterface>
     */
    private function generateEventModel(string $namespace): string
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/array-datetime.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, $namespace);

        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $fqcn */
        $fqcn = '\\' . $namespace . '\EventModel';
        return $fqcn;
    }

    /**
     * An undeclared key in a NESTED closed object is named by its path, as every other nested error
     * is: the bare `Unknown property "x"` read the same for a stray key at the root, in `closed` or in
     * the second item of a list. The root keeps the bare name — it has no path above it.
     */
    #[DataProvider('unknownPropertyPaths')]
    public function testAnUnknownPropertyIsNamedByItsPath(string $json, string $expected): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Holder' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'closed' => ['$ref' => '#/components/schemas/Shut'],
                        'shuts' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Shut']],
                        'inline' => [
                            'type' => 'object',
                            'properties' => ['shape' => ['type' => 'string']],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'Shut' => [
                    'type' => 'object',
                    'properties' => ['colour' => ['type' => 'string'], 'deeper' => ['$ref' => '#/components/schemas/Shut']],
                    'additionalProperties' => false,
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'UnknownPropertyPath' . md5($json), 'Holder');

        try {
            (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
            $this->fail($json . ' must be refused');
        } catch (RuntimeException $e) {
            $this->assertSame(expected: $expected, actual: $e->getMessage());
        }
    }

    public static function unknownPropertyPaths(): iterable
    {
        yield 'root' => ['{"stray":1}', 'Body has additional property "stray" which is not allowed.'];
        yield 'nested ref' => ['{"closed":{"x":"y"}}', 'param "closed" has additional property "x" which is not allowed.'];
        yield 'two levels' => ['{"closed":{"deeper":{"x":"y"}}}', 'param "closed".deeper has additional property "x" which is not allowed.'];
        yield 'list item' => ['{"shuts":[{"colour":"a"},{"x":"y"}]}', 'param "shuts".1 has additional property "x" which is not allowed.'];
        yield 'inline' => ['{"inline":{"x":"y"}}', 'param "inline" has additional property "x" which is not allowed.'];
    }

    /**
     * The magnitude in the out-of-range message is the number sent. `%.0F` writes a whole number with
     * no decimal point, and trimming zeros off it as if it had one reported 1e20 as `got 1`.
     */
    #[DataProvider('outOfRangeWholeNumbers')]
    public function testAnOutOfRangeIntegerIsReportedAsSent(string $sent, string $reported): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Counter' => ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'OutOfRangeMessage' . md5($sent), 'Counter');

        try {
            (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"n":' . $sent . '}'), $fqcn);
            $this->fail($sent . ' is outside int64 and must be refused');
        } catch (RuntimeException $e) {
            $this->assertSame(
                expected: 'param "n" must be within integer range (-9223372036854775808 to 9223372036854775807), got ' . $reported . '.',
                actual: $e->getMessage(),
            );
        }
    }

    public static function outOfRangeWholeNumbers(): iterable
    {
        yield '1e20' => ['1e20', '100000000000000000000'];
        yield '1.5e19' => ['1.5e19', '15000000000000000000'];
        yield 'negative' => ['-1e20', '-100000000000000000000'];
        yield 'no trailing zero' => ['12345678901234567891', '12345678901234567168'];
    }

    /**
     * `minProperties` and its neighbours on a class-typed property are the class's, judged against
     * the body it was built from. The property's copy was asked of the hydrated object, which holds
     * the declared keys alone: `{"a":1,"z":2}` failed `minProperties: 2`, which the body met.
     */
    #[DataProvider('objectWideKeywordsOnAClassProperty')]
    public function testObjectWideKeywordsOnAClassPropertyCountTheBody(array $keywords, string $json, bool $accepted): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Holder' => [
                    'type' => 'object',
                    'required' => ['inner'],
                    'properties' => ['inner' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]] + $keywords],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'ObjectWideOnProperty' . md5($json . serialize($keywords)), 'Holder');

        try {
            (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
            $this->assertTrue($accepted, $json . ' must be refused');
        } catch (RuntimeException $e) {
            $this->assertFalse($accepted, $json . ' must be accepted: ' . $e->getMessage());
        }
    }

    public static function objectWideKeywordsOnAClassProperty(): iterable
    {
        yield 'minProperties met with an undeclared key' => [['minProperties' => 2], '{"inner":{"a":1,"z":2}}', true];
        yield 'minProperties short' => [['minProperties' => 2], '{"inner":{"a":1}}', false];
        yield 'maxProperties past with an undeclared key' => [['maxProperties' => 1], '{"inner":{"a":1,"z":2}}', false];
        yield 'maxProperties met' => [['maxProperties' => 1], '{"inner":{"a":1}}', true];
        yield 'propertyNames on an undeclared key' => [['propertyNames' => ['maxLength' => 1]], '{"inner":{"a":1,"zz":2}}', false];
        yield 'patternProperties on an undeclared key' => [['patternProperties' => ['^x' => ['type' => 'integer']]], '{"inner":{"a":1,"x1":"s"}}', false];
        yield 'patternProperties met' => [['patternProperties' => ['^x' => ['type' => 'integer']]], '{"inner":{"a":1,"x1":2}}', true];
    }

    private function jsonPostRequest(string $body): Request
    {
        return Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
    }

    /**
     * A boolean subschema means something in EVERY position a subschema may stand in.
     *
     * `DtoValidator` has read all fifteen of them since 2.15.27 — `expandBooleanSubschemas()` rewrites
     * `true` into the empty schema and `false` into `not` of it. The generator was the half that never
     * delivered: four positions dropped the boolean on the way into `getConstraints()`, so the
     * validator's ability was unreachable and the document said nothing.
     *
     * One of the four did worse than drop it. `prefixItems` scrubbed a non-array member to `[]` — and
     * `[]` IS the empty schema, the one that accepts everything. A document closing a tuple position
     * emitted a class that took anything there, which is the exact opposite of what was written.
     *
     * Every case carries its own control, because "refuses everything" is as wrong as "refuses
     * nothing": `true` in the same position must leave the value alone.
     *
     * @param array<string, mixed>|bool $propertySchema
     */
    #[DataProvider('booleanSubschemaPositionProvider')]
    public function testABooleanSubschemaIsEnforcedWhereverItMayStand(
        string $key,
        array|bool $propertySchema,
        string $json,
        bool $expectedAccepted,
    ): void {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => ['P' => ['type' => 'object', 'properties' => ['f' => $propertySchema]]],
            ],
        ];

        $fqcn = $this->generateFromInlineSpec($spec, 'BoolPos' . str_replace(' ', '', ucwords($key)), 'P');
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);

        try {
            $accepted = (new DtoNormalizer())->validate(
                dto: (new DtoDeserializer())->deserialize($request, $fqcn),
            ) === [];
        } catch (Throwable) {
            $accepted = false;
        }

        $this->assertSame($expectedAccepted, $accepted, $key . ' on ' . $json);
    }

    /**
     * The four positions the generator dropped, each with the `true` control that must NOT refuse.
     *
     * The other eleven positions already arrived and are covered by the parity matrix and by the
     * `allOf` tests below; these are the ones that were measured accepting a payload their document
     * forbids.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>|bool, 2: string, 3: bool}>
     */
    public static function booleanSubschemaPositionProvider(): array
    {
        $dependent = static fn(bool|array $branch): array => [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'string']],
            'dependentSchemas' => ['a' => $branch],
        ];

        return [
            // The property's WHOLE schema is a boolean — the property used to vanish from the class,
            // which is why the key went unchecked rather than refused.
            'property schema false' => ['property schema false', false, '{"f":"x"}', false],
            'property schema true' => ['property schema true', true, '{"f":"x"}', true],

            // `not: true` forbids every value; `not: false` forbids none.
            'not true' => ['not true', ['not' => true], '{"f":"x"}', false],
            'not false' => ['not false', ['not' => false], '{"f":"x"}', true],

            // The inverted one. `[false]` closes position 0; `[true]` leaves it open.
            'prefixItems false' => [
                'prefixItems false',
                ['type' => 'array', 'prefixItems' => [false]],
                '{"f":["a"]}',
                false,
            ],
            'prefixItems true' => [
                'prefixItems true',
                ['type' => 'array', 'prefixItems' => [true]],
                '{"f":["a"]}',
                true,
            ],

            // A dependent schema of `false` makes the triggering key itself fatal.
            'dependentSchemas false' => ['dependentSchemas false', $dependent(false), '{"f":{"a":"x"}}', false],
            'dependentSchemas true' => ['dependentSchemas true', $dependent(true), '{"f":{"a":"x"}}', true],

            // And the key that does NOT trigger it stays valid, so the keyword is not a blanket refusal.
            'dependentSchemas false untriggered' => [
                'dependentSchemas false untriggered',
                $dependent(false),
                '{"f":{}}',
                true,
            ],
        ];
    }

    /**
     * An object-level keyword that fails at the ROOT names the thing it is talking about.
     *
     * These messages are composed as `"{subject}.{name} is …"`, and the root of a request has no
     * property name of its own — it was passed as an empty string, so the subject position came out as
     * the separator alone: `.b is required.`, ` must have at least 2 properties.`. Every object-level
     * keyword shared it (`dependentRequired`, `dependentSchemas`, `minProperties`, `not`, a top-level
     * conditional), in both spellings, on the way in and on the way out.
     */
    public function testAnObjectKeywordFailingAtTheRootNamesTheBody(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'P' => [
                        'type' => 'object',
                        'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
                        'dependentRequired' => ['a' => ['b']],
                    ],
                ],
            ],
        ];

        $fqcn = $this->generateFromInlineSpec($spec, 'RootSubject', 'P');
        $request = Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"a":"x"}',
        );

        $thrown = null;
        try {
            (new DtoDeserializer())->deserialize($request, $fqcn);
        } catch (Throwable $caught) {
            $thrown = $caught;
        }

        $this->assertNotNull($thrown, 'the payload is refused');
        $this->assertStringContainsString('param "b" is required when a is present', $thrown->getMessage());
        $this->assertStringNotContainsString(' .b is required', $thrown->getMessage());
    }

    /**
     * Property names outside ASCII, which PHP itself has no trouble with.
     *
     * `$имя` and `$名前` are legal PHP identifiers — the language accepts every byte from `\x80` up —
     * but the name normalizer split on `[^A-Za-z0-9]+`, which left NOTHING of such a name. One of them
     * came out as the `value` fallback, carrying no trace of what it was; TWO were a hard generation
     * failure, and the message blamed the document for a collision the generator had invented:
     *
     *     Property name collision in P: "имя" and "名前" normalize to "$value".
     *
     * The presence flags were derived by a second copy of the same split, so even one such property
     * emitted `$valueProvided` — and two made the class impossible to load at all
     * ("Cannot redeclare P::$valueProvided"). Both places keep the bytes now.
     *
     * The WIRE name never depended on any of this: `openApiName` carries it, so the payload and the
     * response are byte-identical either way. What changes is that the PHP property is now readable
     * and, more to the point, distinct from its neighbour.
     */
    public function testNonAsciiPropertyNamesGenerateAndRoundTrip(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'P' => [
                        'type' => 'object',
                        'properties' => [
                            'имя' => ['type' => 'string'],
                            '名前' => ['type' => 'string'],
                            'plain' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $fqcn = $this->generateFromInlineSpec($spec, 'NonAscii', 'P');
        $json = (string)json_encode(['имя' => 'Аня', '名前' => '太郎', 'plain' => 'x'], JSON_UNESCAPED_UNICODE);
        $request = Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $json,
        );

        $dto = (new DtoDeserializer())->deserialize($request, $fqcn);

        // The wire names survive untouched, which is the half a client can see.
        $this->assertSame(
            expected: ['имя' => 'Аня', '名前' => '太郎', 'plain' => 'x'],
            actual: (new DtoNormalizer())->validateAndNormalizeToArray($dto),
        );

        // And the two names stayed apart, which is what used to fail.
        $properties = array_map(
            callback: static fn(ReflectionProperty $property): string => $property->getName(),
            array: (new ReflectionClass($dto))->getProperties(),
        );
        $this->assertContains('имя', $properties);
        $this->assertContains('名前', $properties);
    }

    /**
     * A BOOLEAN member of `allOf` is a legal subschema, and it used to take the whole run down.
     *
     * `true` is the empty schema and `false` is the one nothing satisfies — JSON Schema 2020-12 §4.3.2
     * — so both are legal wherever a subschema is. Every reader inside the generator assumed an array,
     * and the first one to touch it was `array_key_exists('$ref', false)`: an uncaught `TypeError`,
     * exit 255, a stack trace and NOT ONE FILE WRITTEN, in all five modes. A document nobody could
     * have called malformed produced nothing at all and no sentence saying why.
     *
     * Generation is asserted per mode rather than once, because the crash was mode-independent and a
     * fix that only reached the runtime renderer would look identical from here otherwise.
     */
    public function testABooleanMemberOfAllOfDoesNotStopGeneration(): void
    {
        foreach (['runtime', 'symfony', 'laravel', 'laravel-data', 'yii3'] as $mode) {
            $namespace = 'BoolAllOf' . str_replace('-', '', ucfirst($mode));
            (new GenerateDtoCommand())->generateFromArray(
                openApi: self::booleanAllOfSpec(),
                outputDirectory: $this->outputDirectory,
                namespace: $namespace,
                mode: $mode,
            );

            $this->assertNotSame(
                expected: [],
                actual: glob($this->outputDirectory . '/*.php') ?: [],
                message: $mode . ' mode wrote no files for a boolean member of allOf',
            );
        }
    }

    /**
     * And the document still MEANS something: `allOf: [false]` refuses every value.
     *
     * Not crashing is half an answer — dropping the member would have been the other half of the same
     * bug, and quieter. `false` cannot be satisfied, so no sibling branch can rescue an `allOf` that
     * holds one: `allOf: [false, {type: string}]` admits nothing at all, not "any string". The member
     * is kept in the constraints in exactly the spelling `DtoValidator` already reads, so nothing is
     * translated on the way.
     *
     * `true` is the control in both directions: it constrains nothing, so it must neither refuse a
     * value on its own nor cancel the sibling branch next to it.
     */
    public function testAFalseMemberOfAllOfRefusesEveryValueAndTrueRefusesNone(): void
    {
        $fqcn = $this->generateFromInlineSpec(self::booleanAllOfSpec(), 'BoolAllOfRt', 'P');
        $deserializer = new DtoDeserializer();
        $normalizer = new DtoNormalizer();

        $verdict = static function (string $json) use ($deserializer, $normalizer, $fqcn): bool {
            $request = Request::create(
                uri: '/',
                method: 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: $json,
            );
            try {
                return $normalizer->validate($deserializer->deserialize($request, $fqcn)) === [];
            } catch (Throwable) {
                return false;
            }
        };

        $this->assertFalse($verdict('{"onlyFalse":"x"}'), 'allOf: [false] admits nothing');
        $this->assertFalse($verdict('{"falseAndSchema":"x"}'), 'a false member cannot be out-voted');
        $this->assertFalse($verdict('{"nested":{"deep":"x"}}'), 'and it holds one level down');

        $this->assertTrue($verdict('{"onlyTrue":"x"}'), 'allOf: [true] constrains nothing');
        $this->assertTrue($verdict('{"trueAndSchema":"abc"}'), 'a true member leaves its sibling alone');
        $this->assertFalse($verdict('{"trueAndSchema":"ab"}'), 'and the sibling is still enforced');
    }

    /**
     * `false` alone, `false` next to a real branch, `true` alone, `true` next to a real branch, and one
     * nested a level down — the shapes that answer "was the member read, dropped, or fatal".
     *
     * @return array<string, mixed>
     */
    private static function booleanAllOfSpec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'P' => [
                        'type' => 'object',
                        'properties' => [
                            'onlyFalse' => ['allOf' => [false]],
                            'onlyTrue' => ['allOf' => [true]],
                            'falseAndSchema' => ['allOf' => [false, ['type' => 'string']]],
                            'trueAndSchema' => ['allOf' => [true, ['type' => 'string', 'minLength' => 3]]],
                            'nested' => [
                                'type' => 'object',
                                'properties' => ['deep' => ['allOf' => [false]]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * `additionalProperties: false` closes the object, and runtime mode is the one mode that can
     * still see the offending key.
     *
     * Every other mode hydrates the payload into a typed property first, and a key the schema never
     * declared has nowhere to land — it is gone before generated code runs. Runtime holds the raw
     * body, so it can compare what arrived against what was declared. Pinned across modes by
     * `ValidationParityTest::testAClosedObjectRefusesAnUndeclaredKeyWhereverTheRawBodyIsReachable`.
     */
    public function testAClosedObjectRefusesAnUndeclaredKey(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Closed' => [
                        'type' => 'object',
                        'required' => ['known'],
                        'properties' => ['known' => ['type' => 'string']],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'ClosedObjNs', 'Closed');

        $accepted = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"known":"a"}'),
            dtoClass: $fqcn,
        );
        self::assertSame('a', $accepted->getKnown());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Body has (additional|unevaluated) property "extra" which is not allowed\./');
        (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"known":"a","extra":"b"}'),
            dtoClass: $fqcn,
        );
    }

    /**
     * The mirror, so the check above cannot be read as "an extra key is always refused": a schema
     * that does NOT close itself keeps the historical behaviour of ignoring what it did not declare.
     */
    public function testAnOpenObjectStillIgnoresAnUndeclaredKey(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Open' => [
                        'type' => 'object',
                        'required' => ['known'],
                        'properties' => ['known' => ['type' => 'string']],
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'OpenObjNs', 'Open');

        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"known":"a","extra":"b"}'),
            dtoClass: $fqcn,
        );
        self::assertSame('a', $dto->getKnown());
    }

    /**
     * `unevaluatedProperties: false` closes an object the same way, and the runtime treats the two
     * keywords alike — a document may write either.
     */
    public function testUnevaluatedPropertiesFalseAlsoClosesTheObject(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Sealed' => [
                        'type' => 'object',
                        'required' => ['known'],
                        'properties' => ['known' => ['type' => 'string']],
                        'unevaluatedProperties' => false,
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'SealedObjNs', 'Sealed');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Body has (additional|unevaluated) property "extra" which is not allowed\./');
        (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"known":"a","extra":"b"}'),
            dtoClass: $fqcn,
        );
    }

    /**
     * A class closed beside an `allOf` whose parent closes nothing: the parent has no
     * `getObjectConstraints()`, and calling it through `parent::` was a fatal on every request.
     */
    public function testAClosedAllOfChildOfAnOpenParentRefusesAnUndeclaredKey(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Base' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
                    'Item' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Base'],
                            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                        ],
                        'unevaluatedProperties' => false,
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'ClosedChildNs', 'Item');

        $accepted = (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"id":1,"name":"a"}'), $fqcn);
        self::assertSame('a', $accepted->getName());

        // `unevaluatedProperties` beside an `allOf` is decided from what the branches evaluated on THIS
        // body, by the validator, so the refusal names the keyword the document wrote.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Body has unevaluated property "extra" which is not allowed.');
        (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"id":1,"name":"a","extra":2}'), $fqcn);
    }

    /**
     * The edge that a naive implementation gets wrong: a property whose WIRE name differs from its
     * PHP name. Comparing against PHP names would refuse `first_name` — a key the schema declares.
     */
    public function testAClosedObjectAcceptsAnAliasedWireName(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Aliased' => [
                        'type' => 'object',
                        'required' => ['first_name'],
                        'properties' => ['first_name' => ['type' => 'string']],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'AliasedClosedNs', 'Aliased');

        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"first_name":"Ada"}'),
            dtoClass: $fqcn,
        );
        self::assertSame('Ada', $dto->getFirstName());
    }

    /**
     * Source precedence for a plain-body DTO, pinned because `deserializeInternal()` inlines the
     * resolver's decision tree for exactly this shape.
     *
     * The inline copy must make the SAME five checks in the SAME order — router attribute, body,
     * query, uploaded file, form — or a request resolves differently depending on which path ran.
     * An earlier attempt at this optimisation replaced the tree with preconditions instead of
     * copying it, missed uploaded files, and changed behaviour silently. These assertions are what
     * would have caught it.
     */
    public function testPlainBodyDtoKeepsTheDeclaredSourcePrecedence(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Plain' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'string']],
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'PlainSourceNs', 'Plain');
        $deserializer = new DtoDeserializer();

        // Body alone.
        self::assertSame(
            expected: 'from-body',
            actual: $deserializer->deserialize($this->jsonPostRequest('{"id":"from-body"}'), $fqcn)->getId(),
        );

        // A router-verified path attribute OUTRANKS the body — a request body must never be able to
        // override a value the router established.
        $withAttribute = $this->jsonPostRequest('{"id":"from-body"}');
        $withAttribute->attributes->set('id', 'from-path');
        self::assertSame('from-path', $deserializer->deserialize($withAttribute, $fqcn)->getId());

        // Query is consulted only when the body has no such key.
        $queryOnly = Request::create('/?id=from-query', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame('from-query', $deserializer->deserialize($queryOnly, $fqcn)->getId());

        // …and the body still wins over the query when both carry it.
        $both = Request::create(
            uri: '/?id=from-query',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"id":"from-body"}',
        );
        self::assertSame('from-body', $deserializer->deserialize($both, $fqcn)->getId());
    }

    /**
     * The generated `hydrateFast()` and the general loop must answer identically — same object, same
     * error text, same error ORDER.
     *
     * Two routes through the same semantics is the risk this optimisation carries: the fast one runs
     * when the body is provably the only source, the general one otherwise, and nothing but this test
     * says they agree. Both were caught misbehaving during development — an inherited `hydrateFast()`
     * built the PARENT class, and a plan read off the property list passed a slug where a status was
     * expected — so the guarantee is not theoretical.
     *
     * One test rather than a data provider: the DTO is generated once and `require`d, and a provider
     * would redeclare it per case.
     */
    public function testTheFastHydratorAndTheGeneralLoopAgree(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Both' => [
                        'type' => 'object',
                        // Required and optional INTERLEAVED: the constructor orders required first,
                        // so a plan built in schema order would pass arguments in the wrong slots.
                        'required' => ['b', 'd'],
                        'properties' => [
                            'a' => ['type' => 'string', 'minLength' => 2],
                            'b' => ['type' => 'integer', 'minimum' => 1],
                            'c' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
                            'd' => ['type' => 'string', 'enum' => ['x', 'y']],
                            'e' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                        ],
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'BothRoutesNs', 'Both');
        $deserializer = new DtoDeserializer();

        // `toArray()` alone is not enough: it omits an absent optional either way, so a route that
        // forgot to raise the presence flags would still match, so they are compared too.
        $outcome = static function (Request $request) use ($deserializer, $fqcn): string {
            try {
                $dto = $deserializer->deserialize($request, $fqcn);
                $presence = [];
                foreach (['A', 'B', 'C', 'D', 'E'] as $name) {
                    $method = 'is' . $name . 'Provided';
                    if (method_exists($dto, $method)) {
                        $presence[$name] = $dto->{$method}();
                    }
                }

                return 'ok:' . json_encode($dto->toArray()) . '|presence:' . json_encode($presence);
            } catch (Throwable $e) {
                return 'err:' . $e->getMessage();
            }
        };

        $valid = ['a' => 'ab', 'b' => 2, 'c' => ['x'], 'd' => 'x', 'e' => ['k' => 1]];
        $payloads = [
            'everything present' => $valid,
            'only the required half' => ['b' => 2, 'd' => 'x'],
            'optional absent' => ['b' => 2, 'd' => 'y', 'a' => 'ab'],
            'optional explicit null' => ['b' => 2, 'd' => 'x', 'a' => null],
            'required missing' => ['a' => 'ab'],
            'wrong scalar type' => array_replace($valid, ['b' => 'nope']),
            'enum out of range' => array_replace($valid, ['d' => 'zz']),
            'bound broken' => array_replace($valid, ['b' => 0]),
            'list too short' => array_replace($valid, ['c' => []]),
            'map item wrong type' => array_replace($valid, ['e' => ['k' => 'x']]),
            'two problems at once' => array_replace($valid, ['b' => 'nope', 'd' => 'zz']),
            'unknown extra key' => array_replace($valid, ['zzz' => 1]),
            'empty payload' => [],
        ];

        foreach ($payloads as $label => $payload) {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            $fast = $outcome($this->jsonPostRequest($json));
            // A stray query key disqualifies the fast route, so this one takes the general loop.
            $general = $outcome(Request::create(
                uri: '/?__forces_the_general_route=1',
                method: 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: $json,
            ));

            self::assertSame($general, $fast, sprintf('the two hydration routes disagree on "%s"', $label));
        }
    }

    /**
     * A form-encoded or multipart request must keep the general loop.
     *
     * `getBodyData()` decodes `application/json` and nothing else, so for these requests the values
     * live in `$request->request` (and `$request->files`), which the generated `hydrateFast()` never
     * sees — it is handed the JSON body alone. Removing that guard is invisible to every other test:
     * mutation-tested, the whole suite stayed green while a form POST started reporting its required
     * field as missing.
     */
    public function testAFormEncodedRequestDoesNotTakeTheFastHydrator(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Form' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => ['name' => ['type' => 'string']],
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'FormRouteNs', 'Form');

        // The value is in the form bag, not in a JSON body.
        $dto = (new DtoDeserializer())->deserialize(
            request: Request::create('/', 'POST', ['name' => 'from-form']),
            dtoClass: $fqcn,
        );

        self::assertSame('from-form', $dto->getName());
    }

    /**
     * A body nobody could read says so, instead of blaming the client for missing fields.
     *
     * Only `application/json` is decoded as a JSON body; form and multipart values arrive through
     * their own sources. A client that sends JSON under `text/plain` — or forgets the header, the
     * common version — used to get "Required parameter … not found" for every field, which points at
     * the wrong thing entirely.
     */
    public function testAnUnreadableBodyIsNamedInTheError(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Hinted' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => ['name' => ['type' => 'string']],
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'HintedNs', 'Hinted');
        $deserializer = new DtoDeserializer();

        try {
            $deserializer->deserialize(
                request: Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{"name":"v"}'),
                dtoClass: $fqcn,
            );
            self::fail('a body that was never decoded must not deserialize');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('param "name" is required.', $e->getMessage());
            self::assertStringContainsString('The request body was not read', $e->getMessage());
            self::assertStringContainsString('text/plain', $e->getMessage());
        }

        // The hint is only ever ADDED to a failure. A request that carries nothing at all keeps the
        // plain message — there is no unread body to blame.
        try {
            $deserializer->deserialize(Request::create('/', 'POST'), $fqcn);
            self::fail('a missing required field must still be refused');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('param "name" is required.', $e->getMessage());
            self::assertStringNotContainsString('The request body was not read', $e->getMessage());
        }

        // A JSON body that WAS read gets no hint, however it fails. Both halves of that matter and
        // both survived mutation until these cases existed: dropping the `application/json` check,
        // and dropping the "body was decoded" check, each put the hint on a request whose body had
        // been read perfectly well.
        foreach (['{}', '{"name":"v","extra":1}'] as $readableBody) {
            try {
                $deserializer->deserialize(
                    request: Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $readableBody),
                    dtoClass: $fqcn,
                );
                if ($readableBody === '{}') {
                    self::fail('a missing required field must be refused');
                }
            } catch (RuntimeException $e) {
                self::assertStringNotContainsString(
                    needle: 'The request body was not read',
                    haystack: $e->getMessage(),
                    message: 'the body WAS read: ' . $readableBody,
                );
            }
        }

        // …and a JSON body still works, hint or no hint.
        self::assertSame(
            expected: 'v',
            actual: $deserializer->deserialize($this->jsonPostRequest('{"name":"v"}'), $fqcn)->getName(),
        );
    }

    /**
     * @return class-string<GeneratedDtoInterface>
     */
    private function generateFromInlineSpec(array $spec, string $namespace, string $rootClass): string
    {
        (new GenerateDtoCommand())->generateFromArray($spec, $this->outputDirectory, $namespace);

        // An autoloader, as an application has: a class that extends another (an item `allOf` with a
        // `$ref`) must find its parent whatever order the files are listed in.
        $directory = $this->outputDirectory;
        $isLoaded = static fn(string $class): bool => class_exists($class, false) || interface_exists($class, false) || enum_exists($class, false);
        spl_autoload_register(static function (string $class) use ($namespace, $directory, $isLoaded): void {
            $file = $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (str_starts_with($class, $namespace . '\\') && !$isLoaded($class) && is_file($file)) {
                require $file;
            }
        });
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            if (!$isLoaded($namespace . '\\' . basename($file, '.php'))) {
                require $file;
            }
        }

        /** @var class-string<GeneratedDtoInterface> $fqcn */
        $fqcn = '\\' . $namespace . '\\' . $rootClass;
        return $fqcn;
    }

    public function testDependentRequiredOnNestedDtoValueIsEnforced(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['bag'],
                        'properties' => [
                            'bag' => [
                                'type' => 'object',
                                'properties' => [
                                    'kind' => ['type' => 'string'],
                                    'code' => ['type' => 'string'],
                                ],
                                'dependentRequired' => ['kind' => ['code']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $fqcn = $this->generateFromInlineSpec($spec, 'GapDependentRequired', 'Holder');
        $deserializer = new DtoDeserializer();
        $normalizer = new DtoNormalizer();

        // The value of `bag` is a generated DTO, not an array — the cross-field rule still applies.
        $satisfied = $deserializer->deserialize($this->jsonPostRequest('{"bag":{"kind":"a","code":"c"}}'), $fqcn);
        $this->assertSame([], $normalizer->validate($satisfied));

        // The deserializer validates on the way in, so the violation surfaces there.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/code is required when kind is present/');
        $deserializer->deserialize($this->jsonPostRequest('{"bag":{"kind":"a"}}'), $fqcn);
    }

    /**
     * `unevaluatedProperties` and `additionalProperties` are defined against the keys `properties`
     * declares. When the value is a generated DTO the validator drops `properties` (the DTO checks
     * its own fields, and re-checking would double every message) — and it used to drop the NAMES
     * with the rules, so every declared key counted as unevaluated: the valid payload
     * `{"bag":{"known":"a"}}` was rejected with `has unevaluated property "known"`.
     *
     * What the keyword can still catch through a DTO value is bounded by the DTO itself: an
     * undeclared key never reaches it (see
     * `testUnknownPayloadKeysAreDroppedBeforeValidationInBothModes` in the parity suite). A rule
     * that reads the declared keys — here `minProperties` alongside it — must keep working.
     */
    public function testDeclaredPropertiesAreNotReportedAsUnevaluatedOnADtoValue(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['bag'],
                        'properties' => [
                            'bag' => [
                                'type' => 'object',
                                'properties' => [
                                    'known' => ['type' => 'string'],
                                    'other' => ['type' => 'string'],
                                ],
                                'unevaluatedProperties' => false,
                                'minProperties' => 2,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $fqcn = $this->generateFromInlineSpec($spec, 'GapUnevaluatedOnDto', 'Holder');
        $deserializer = new DtoDeserializer();

        $dto = $deserializer->deserialize($this->jsonPostRequest('{"bag":{"known":"a","other":"b"}}'), $fqcn);
        $this->assertSame([], (new DtoNormalizer())->validate($dto));

        // The keywords that CAN see a DTO value still fire: one declared key is one property.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/must have at least 2 propert/');
        $deserializer->deserialize($this->jsonPostRequest('{"bag":{"known":"a"}}'), $fqcn);
    }

    public function testDependentSchemasOnNestedDtoValueIsEnforced(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['bag'],
                        'properties' => [
                            'bag' => [
                                'type' => 'object',
                                'properties' => [
                                    'kind' => ['type' => 'string'],
                                    'code' => ['type' => 'string'],
                                ],
                                'dependentSchemas' => ['kind' => ['properties' => ['code' => ['minLength' => 4]]]],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $fqcn = $this->generateFromInlineSpec($spec, 'GapDependentSchemas', 'Holder');
        $deserializer = new DtoDeserializer();
        $normalizer = new DtoNormalizer();

        $satisfied = $deserializer->deserialize($this->jsonPostRequest('{"bag":{"kind":"a","code":"abcd"}}'), $fqcn);
        $this->assertSame([], $normalizer->validate($satisfied));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/at least 4 characters/');
        $deserializer->deserialize($this->jsonPostRequest('{"bag":{"kind":"a","code":"ab"}}'), $fqcn);
    }

    public function testScalarAllOfBecomesTypedPropertyWithMergedConstraints(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Merged' => [
                        'type' => 'object',
                        'required' => ['code'],
                        'properties' => [
                            'code' => ['allOf' => [['type' => 'string'], ['minLength' => 3]]],
                        ],
                    ],
                ],
            ],
        ];

        $fqcn = $this->generateFromInlineSpec($spec, 'GapScalarAllOf', 'Merged');

        // Previously the property was synthesized into a nested object class instead of a string.
        $this->assertSame('string', (string)(new ReflectionMethod($fqcn, 'getCode'))->getReturnType());

        $deserializer = new DtoDeserializer();
        $normalizer = new DtoNormalizer();

        $valid = $deserializer->deserialize($this->jsonPostRequest('{"code":"abc"}'), $fqcn);
        $this->assertSame([], $normalizer->validate($valid));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/at least 3 characters/');
        $deserializer->deserialize($this->jsonPostRequest('{"code":"ab"}'), $fqcn);
    }

    public function testAdditionalPropertiesMapSerializesAsObjectAndRoundTrips(): void
    {
        // A `type: object` + `additionalProperties` map ({id: name}) must serialize as a JSON
        // object even when its keys are dense integers (0, 1, 2, …) — a raw array would become a
        // JSON list and lose the keys. Deserialization casts each value to the items type.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Map', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['fieldTypes'],
                        'properties' => [
                            'fieldTypes' => [
                                'type' => 'object',
                                'additionalProperties' => ['$ref' => '#/components/schemas/FieldTypesEnumView'],
                            ],
                        ],
                    ],
                    'FieldTypesEnumView' => ['type' => 'string', 'enum' => ['text', 'number', 'date']],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenMap');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenMap\Holder';
        $enum = '\GenMap\FieldTypesEnumView';
        $normalizer = new DtoNormalizer();

        // Dense integer keys must still produce a JSON object on every output path.
        $dense = new $cls([0 => $enum::TEXT, 1 => $enum::NUMBER, 2 => $enum::DATE]);
        $expected = '{"fieldTypes":{"0":"text","1":"number","2":"date"}}';
        $this->assertSame($expected, $dense->toJson());
        $this->assertSame($expected, (string)json_encode($normalizer->toArray($dense)));
        $this->assertSame($expected, (string)json_encode($normalizer->validateAndNormalizeToArray($dense)));

        // Deserialize a JSON object body → keys preserved, values cast to the enum.
        $deserialized = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"fieldTypes":{"0":"text","5":"date"}}'),
            dtoClass: $cls,
        );
        $map = $deserialized->getFieldTypes();
        $this->assertSame([0, 5], array_keys($map));
        $this->assertSame($enum::TEXT, $map[0]);
        $this->assertSame($enum::DATE, $map[5]);

        // A map exposes a keyed adder ($key, $item) that preserves keys in the object output.
        $built = new $cls([0 => $enum::TEXT]);
        $built->addItemToFieldTypes('5', $enum::DATE);
        $built->addItemToFieldTypes('label', $enum::NUMBER);
        $this->assertSame(
            expected: '{"fieldTypes":{"0":"text","5":"date","label":"number"}}',
            actual: $built->toJson(),
        );
    }

    public function testAListWithHolesIsReindexedOnEveryOutputPathIncludingToJson(): void
    {
        // A `type: array` is a JSON list, and a PHP array with non-contiguous keys does not encode as
        // one — json_encode falls back to an object and the payload silently stops matching the schema.
        // `toArray()` reindexes; `jsonSerialize()` used to carry its own copy of the build loop that
        // did not, so `toJson()` and `__toString()` — the paths that actually reach the wire — emitted
        // the object form. It delegates now, so there is one answer instead of two.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Holes', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['tags'],
                        'properties' => [
                            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenHoles');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenHoles\Holder';
        $dto = new $cls([1 => 'a', 3 => 'b']);

        $this->assertSame(['tags' => ['a', 'b']], $dto->toArray());
        $this->assertSame(['tags' => ['a', 'b']], $dto->jsonSerialize());
        $this->assertSame('{"tags":["a","b"]}', $dto->toJson());
        $this->assertSame('{"tags":["a","b"]}', (string)$dto);
    }

    public function testASecondDeserializerValidatesWithItsOwnValidatorOnTheFastPath(): void
    {
        // The fast path caches per class. It used to cache the CASTING CLOSURE, which is bound to the
        // deserializer that built it — so the second `DtoDeserializer`, constructed with a different
        // validator, silently validated through the FIRST one's. A host swapping in a stricter
        // validator got the lenient answer for every class the lenient instance had already seen.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Validators', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string', 'minLength' => 1],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenTwoValidators');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        $permissive = new class implements DtoValidatorInterface {
            public function validate(string $subject, mixed $value, array $constraints): array
            {
                return [];
            }

            public function validateReportingEngine(string $subject, mixed $value, array $constraints): array
            {
                return ['errors' => $this->validate(subject: $subject, value: $value, constraints: $constraints), 'engineGaveUp' => false];
            }

            public function readingEmptyArraysAsJsonArrays(): DtoValidatorInterface
            {
                return $this;
            }

            public function validateReportingViolations(string $subject, mixed $value, array $constraints): array
            {
                return [...$this->validateReportingEngine(subject: $subject, value: $value, constraints: $constraints), 'violations' => []];
            }

            public function judgingTheWire(): DtoValidatorInterface
            {
                return $this;
            }

            public function readingScalarsFromStrings(): DtoValidatorInterface
            {
                return $this;
            }

            public function judgingAResponse(): DtoValidatorInterface
            {
                return $this;
            }
        };
        $strict = new class implements DtoValidatorInterface {
            public function validate(string $subject, mixed $value, array $constraints): array
            {
                return ['refused by the strict validator: ' . $subject];
            }

            public function validateReportingEngine(string $subject, mixed $value, array $constraints): array
            {
                return ['errors' => $this->validate(subject: $subject, value: $value, constraints: $constraints), 'engineGaveUp' => false];
            }

            public function readingEmptyArraysAsJsonArrays(): DtoValidatorInterface
            {
                return $this;
            }

            public function validateReportingViolations(string $subject, mixed $value, array $constraints): array
            {
                return [...$this->validateReportingEngine(subject: $subject, value: $value, constraints: $constraints), 'violations' => []];
            }

            public function judgingTheWire(): DtoValidatorInterface
            {
                return $this;
            }

            public function readingScalarsFromStrings(): DtoValidatorInterface
            {
                return $this;
            }

            public function judgingAResponse(): DtoValidatorInterface
            {
                return $this;
            }
        };

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenTwoValidators\Holder';

        // First instance warms the per-class cache.
        (new DtoDeserializer($permissive))->deserialize($this->jsonPostRequest('{"name":"a"}'), $cls);

        $refused = false;
        try {
            (new DtoDeserializer($strict))->deserialize($this->jsonPostRequest('{"name":"a"}'), $cls);
        } catch (Throwable $e) {
            $refused = true;
            $this->assertStringContainsStringIgnoringCase('refused by the strict validator', $e->getMessage());
        }

        $this->assertTrue($refused, 'the second deserializer used the first one\'s validator');
    }

    public function testACustomValidatorIsAskedForTheJsonShapeReadingAndTheEngineVerdict(): void
    {
        // 3.0: one validator interface. A custom validator used to be asked only `validate()` unless it
        // also implemented the separate JSON-shape interface, so a body the deserializer decoded itself
        // was judged with `{}` and `[]` folded together, and a regex give-up never stopped a list walk.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Validators', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string', 'minLength' => 1],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenOneValidatorInterface');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        $recording = new class implements DtoValidatorInterface {
            /** @var list<string> */
            public array $calls = [];

            public function validate(string $subject, mixed $value, array $constraints): array
            {
                $this->calls[] = 'validate';

                return [];
            }

            public function validateReportingEngine(string $subject, mixed $value, array $constraints): array
            {
                $this->calls[] = 'validateReportingEngine';

                return ['errors' => [], 'engineGaveUp' => false];
            }

            public function readingEmptyArraysAsJsonArrays(): DtoValidatorInterface
            {
                $this->calls[] = 'readingEmptyArraysAsJsonArrays';

                return $this;
            }

            public function validateReportingViolations(string $subject, mixed $value, array $constraints): array
            {
                $this->calls[] = 'validateReportingViolations';

                return ['errors' => [], 'engineGaveUp' => false, 'violations' => []];
            }

            public function judgingTheWire(): DtoValidatorInterface
            {
                $this->calls[] = 'judgingTheWire';

                return $this;
            }

            public function readingScalarsFromStrings(): DtoValidatorInterface
            {
                $this->calls[] = 'readingScalarsFromStrings';

                return $this;
            }

            public function judgingAResponse(): DtoValidatorInterface
            {
                $this->calls[] = 'judgingAResponse';

                return $this;
            }
        };

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenOneValidatorInterface\Holder';
        (new DtoDeserializer($recording))->deserialize($this->jsonPostRequest('{"name":"a"}'), $cls);

        // A body judged by its wire schema is asked of the decoded-body reading, failures reported as data.
        $this->assertContains('judgingTheWire', $recording->calls);
        $this->assertContains('validateReportingViolations', $recording->calls);
    }

    public function testTemporalFieldGetterReturnsTheObjectAndToArrayTheWireString(): void
    {
        // 3.0: a scalar temporal field's getter returns the DateTimeImmutable — the same type a
        // wrapped spelling of that schema always had — and `toArray()` writes the string the
        // OpenAPI format declares. Covers a required (non-null) and a nullable field.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Temporal', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Event' => [
                        'type' => 'object',
                        'required' => ['startDate'],
                        'properties' => [
                            'startDate' => ['type' => 'string', 'format' => 'date'],
                            'createdAt' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenTemporal');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenTemporal\Event';

        /** @var object{getStartDate: callable, getCreatedAt: callable, toArray: callable} $dto */
        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"startDate":"2026-01-15","createdAt":"2026-02-20T08:30:00+00:00"}'),
            dtoClass: $cls,
        );

        $startDateObject = $dto->getStartDate();
        $this->assertInstanceOf(DateTimeImmutable::class, $startDateObject);
        $this->assertSame('2026-01-15', $startDateObject->format('Y-m-d'));
        $this->assertInstanceOf(DateTimeImmutable::class, $dto->getCreatedAt());

        // The wire form is formatted per the OpenAPI format.
        $this->assertSame('2026-01-15', $dto->toArray()['startDate']);
        $this->assertSame('2026-02-20T08:30:00+00:00', $dto->toArray()['createdAt']);

        // Reflect the declared return types; the pre-3.0 `AsDateTime` twin is gone.
        $this->assertSame(
            expected: 'DateTimeImmutable',
            actual: (string)(new ReflectionMethod($cls, 'getStartDate'))->getReturnType(),
        );
        $this->assertSame(
            expected: '?DateTimeImmutable',
            actual: (string)(new ReflectionMethod($cls, 'getCreatedAt'))->getReturnType(),
        );
        $this->assertFalse(method_exists($cls, 'getStartDateAsDateTime'));
    }

    public function testArrayOfDateTimeItemsAreParsedThroughGeneratedDto(): void
    {
        // Regression: array<DateTimeImmutable> items used to fail deserialization —
        // (1) resolveFileImports dropped the first char of imported short names, and
        // (2) castArrayItemValue routed datetime items through the nested-DTO branch.
        $cls = $this->generateEventModel('GapArrDt');

        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"dates":["2026-01-15T12:00:00+00:00","2026-02-20T08:30:00+00:00"]}'),
            dtoClass: $cls,
        );

        $dates = $dto->getDates();
        $this->assertCount(2, $dates);
        $this->assertInstanceOf(DateTimeImmutable::class, $dates[0]);
        $this->assertSame('2026-01-15T12:00:00+00:00', $dates[0]->format('c'));

        // The wire form formats every item per the ITEMS format, exactly like the scalar one.
        $this->assertSame(
            expected: ['2026-01-15T12:00:00+00:00', '2026-02-20T08:30:00+00:00'],
            actual: $dto->toArray()['dates'],
        );
    }

    /**
     * `items: {format: date}` types the item as DateTimeImmutable, and for a long time that was the
     * end of it: the getter handed the objects back and the normalizer printed them RFC 3339, so a
     * schema that said `date` produced `2026-01-15T00:00:00+00:00`. The item now gets the same
     * treatment the scalar has: the getter keeps the objects, `toArray()` formats.
     */
    public function testArrayAndMapOfDateItemsSerializeAsDateStrings(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Report' => [
                        'type' => 'object',
                        'required' => ['dates', 'byDay'],
                        'properties' => [
                            'dates' => [
                                'type' => 'array',
                                'items' => ['type' => 'string', 'format' => 'date'],
                            ],
                            'byDay' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => 'string', 'format' => 'date'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'DateItemsNs', 'Report');

        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"dates":["2026-01-15","2026-02-20"],"byDay":{"mon":"2026-01-19"}}'),
            dtoClass: $fqcn,
        );

        $objects = $dto->getDates();
        $this->assertInstanceOf(DateTimeImmutable::class, $objects[0]);
        $this->assertSame('2026-01-15', $objects[0]->format('Y-m-d'));
        $this->assertSame('2026-01-19', $dto->getByDay()['mon']->format('Y-m-d'));

        // Serialization formats the items, so the wire matches the schema.
        $this->assertSame(['2026-01-15', '2026-02-20'], $dto->toArray()['dates']);
        $normalized = (new DtoNormalizer())->toArray($dto);
        $this->assertSame(['2026-01-15', '2026-02-20'], $normalized['dates']);
        $this->assertSame([], (new DtoNormalizer())->validate($dto));

        // A map still encodes as a JSON object, not a list.
        $this->assertSame(
            expected: '{"dates":["2026-01-15","2026-02-20"],"byDay":{"mon":"2026-01-19"}}',
            actual: $dto->toJson(),
        );
    }

    /**
     * The two ways the array can be empty of a value — the array itself absent/null, and a null
     * item inside it — both survive the mapping getter.
     */
    public function testNullableTemporalArrayAndNullableItemsSurviveFormatting(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Optional' => [
                        'type' => 'object',
                        'properties' => [
                            'dates' => [
                                'type' => 'array',
                                'items' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'OptionalDateItemsNs', 'Optional');

        $withItems = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"dates":["2026-01-15",null]}'),
            dtoClass: $fqcn,
        );
        $this->assertSame('2026-01-15', $withItems->getDates()[0]->format('Y-m-d'));
        $this->assertNull($withItems->getDates()[1]);
        $this->assertSame(['2026-01-15', null], $withItems->toArray()['dates']);

        // Field absent: the getter must not map over a null.
        $absent = (new DtoDeserializer())->deserialize($this->jsonPostRequest('{}'), $fqcn);
        $this->assertNull($absent->getDates());
        $this->assertArrayNotHasKey('dates', $absent->toArray());
    }

    /**
     * `date-time` items keep the RFC 3339 spelling the scalar field is written with — including the
     * sub-second form when the value carries one.
     */
    public function testArrayOfDateTimeItemsSerializeAsRfc3339Strings(): void
    {
        $cls = $this->generateEventModel('GapArrDtFmt');

        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"dates":["2026-01-15T12:00:00+00:00","2026-02-20T08:30:00.123456+00:00"]}'),
            dtoClass: $cls,
        );

        $this->assertSame(
            expected: ['2026-01-15T12:00:00+00:00', '2026-02-20T08:30:00.123456+00:00'],
            actual: $dto->toArray()['dates'],
        );
        $this->assertSame(
            expected: ['2026-01-15T12:00:00+00:00', '2026-02-20T08:30:00.123456+00:00'],
            actual: (new DtoNormalizer())->toArray($dto)['dates'],
        );
    }

    public function testArrayOfDateTimeRejectsNonStringItem(): void
    {
        $cls = $this->generateEventModel('GapArrDtBad');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "dates".0 must be of type string');
        (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"dates":[123]}'), $cls);
    }

    public function testResolveFileImportsKeepsFirstCharOfImportedNames(): void
    {
        // Direct lock for the resolveFileImports off-by-one: imported names without a
        // namespace separator (e.g. the global `use DateTimeImmutable;`) must keep their
        // first character. The bug produced 'ateTimeImmutable' => 'DateTimeImmutable'.
        $this->generateEventModel('GapImports');

        $metadata = new DtoClassMetadata();
        $method = new ReflectionMethod($metadata, 'resolveFileImports');
        /** @var array<string, string> $imports */
        $imports = $method->invoke($metadata, new ReflectionClass('\GapImports\EventModel'));

        $this->assertArrayHasKey('DateTimeImmutable', $imports);
        $this->assertSame('DateTimeImmutable', $imports['DateTimeImmutable']);
        $this->assertArrayNotHasKey('ateTimeImmutable', $imports);
    }

    /**
     * @return class-string<GeneratedDtoInterface>
     */
    private function generateBoxModel(string $namespace): string
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/array-enum-dto.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, $namespace);

        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $fqcn */
        $fqcn = '\\' . $namespace . '\Box';
        return $fqcn;
    }

    public function testArrayOfEnumsAndNestedDtosDeserialize(): void
    {
        $cls = $this->generateBoxModel('GapBox');

        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"colors":["red","blue"],"tags":[{"name":"a"},{"name":"b"}]}'),
            dtoClass: $cls,
        );

        $colors = $dto->getColors();
        $this->assertCount(2, $colors);
        $this->assertSame('red', $colors[0]->value);

        $tags = $dto->getTags();
        $this->assertCount(2, $tags);
        $this->assertSame('a', $tags[0]->getName());
    }

    public function testArrayOfEnumsRejectsInvalidMember(): void
    {
        $cls = $this->generateBoxModel('GapBoxBad');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "colors".0 must be one of');
        (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"colors":["magenta"],"tags":[]}'),
            dtoClass: $cls,
        );
    }

    public function testIntBackedEnumAcceptsQueryStringValue(): void
    {
        // Regression: int-backed enum case (value 1) never strict-equalled the incoming "1"
        // from a query parameter (Symfony delivers query/path/form as strings).
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/int-enum-query.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapIntEnum');
        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        $cls = '\GapIntEnum\Filter';
        // status arrives from the query bag as the string "2"; body is empty.
        $request = Request::create('/?status=2', 'GET');
        $dto = (new DtoDeserializer())->deserialize($request, $cls);
        $this->assertSame(2, $dto->getStatus()->value);
    }

    public function testIntOverflowStringFromQueryIsRejected(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/int-enum-query.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapIntOverflow');
        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        $cls = '\GapIntOverflow\Filter';
        // count = 23 nines: (int) cast would saturate to PHP_INT_MAX — must be rejected instead.
        $this->expectException(RuntimeException::class);
        (new DtoDeserializer())->deserialize(Request::create('/?status=1&count=99999999999999999999999', 'GET'), $cls);
    }

    public function testIfWithRefConditionDoesNotForceThen(): void
    {
        // The rule this test protects is the BEHAVIOUR, and it survived a change of mechanism.
        //
        // Originally `if: {$ref}` extracted to an empty schema, which matches EVERYTHING, so `then`
        // (`discountCode` required) applied to every value — a false rejection. The fix then was to drop
        // the unvalidatable `if` altogether, and this test asserted the absence of the key.
        //
        // Since 2.15.16 the reference is INLINED instead, so `if` is a real condition and `then` fires
        // only where it matches. The key is present now, which is why the assertions below are about
        // what the payload gets rather than about which keys the constants hold: a value that does not
        // match `Premium` must NOT be required to carry `discountCode`, and one that does must.
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/if-ref.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapIfRef');
        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        $cls = '\GapIfRef\Account';

        // `Premium` requires `tier`; without it the condition does not hold and `then` must stay out.
        $notPremium = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"profile":{"plan":"free"}}'),
            dtoClass: $cls,
        );
        $this->assertSame([], (new DtoNormalizer())->validate($notPremium));

        // With `tier` present the condition holds, so the conditional requirement applies.
        $premiumWithout = false;
        try {
            (new DtoDeserializer())->deserialize(
                request: $this->jsonPostRequest('{"profile":{"tier":"gold"}}'),
                dtoClass: $cls,
            );
        } catch (RuntimeException) {
            $premiumWithout = true;
        }

        $this->assertTrue($premiumWithout, 'a matching `if` must make `then` apply');

        $premiumWith = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"profile":{"tier":"gold","discountCode":"X"}}'),
            dtoClass: $cls,
        );
        $this->assertSame([], (new DtoNormalizer())->validate($premiumWith));
    }

    public function testGeneratedNormalizationMapCarriesArrayItemType(): void
    {
        // The map must carry the array item type so DtoNormalizer needn't reflect getter docblocks.
        $cls = $this->generateBoxModel('GapMapItemType');
        $map = $cls::getNormalizationMap();

        $this->assertSame('array<Color>', $map['colors']['metadata']['arrayItemType']);
        $this->assertSame('array<Tag>', $map['tags']['metadata']['arrayItemType']);
    }

    public function testNestedDtoWriteOnlyFieldIsNotSerialized(): void
    {
        // write-only fields of a NESTED DTO must not leak into the parent's serialized output.
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nested-writeonly.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapNestedWo');
        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        $cls = '\GapNestedWo\Wrap';
        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"child":{"name":"Bob","secret":"sekret"}}'),
            dtoClass: $cls,
        );

        $array = (new DtoNormalizer())->toArray($dto);
        $this->assertSame('Bob', $array['child']['name']);
        $this->assertArrayNotHasKey('secret', $array['child']);
    }

    public function testCyclicDtoGraphSerializesWithoutInfiniteRecursion(): void
    {
        // Cycles are now explicit serialization errors (instead of silent null truncation).
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/cyclic-node.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapCycle');
        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        $cls = '\GapCycle\Node';
        $a = new $cls('A');
        $b = new $cls('B');
        $a->addItemToChildren($b);
        $b->addItemToChildren($a); // A -> B -> A cycle

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Circular reference detected');

        (new DtoNormalizer())->toArray($a);
    }

    public function testCyclicDtoGraphIsReportedByValidateAndRejectedByValidateAndNormalize(): void
    {
        // Validation must reject circular graphs, and validateAndNormalize* must fail too.
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/cyclic-node.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapCycleValidate');
        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        $cls = '\GapCycleValidate\Node';
        $a = new $cls('A');
        $b = new $cls('B');
        $a->addItemToChildren($b);
        $b->addItemToChildren($a);

        $normalizer = new DtoNormalizer();
        $errors = $normalizer->validate($a);
        $this->assertNotSame([], $errors);
        $this->assertStringContainsString('Circular reference', implode(' | ', $errors));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Circular reference');
        $normalizer->validateAndNormalizeToArray($a);
    }

    public function testSelfReferentialRootSerializesWithoutInfiniteRecursion(): void
    {
        // Root self-reference is now an explicit serialization error.
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/cyclic-node.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapSelfRef');
        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        $cls = '\GapSelfRef\Node';
        $node = new $cls('root');
        $node->addItemToChildren($node);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Circular reference detected');

        (new DtoNormalizer())->toArray($node);
    }

    public function testOneOfWithRefVariantDoesNotEmitUnvalidatableConstraint(): void
    {
        // Regression: a oneOf with a $ref variant extracted an empty branch that the
        // validator treated as always-matching → false "matches more than one oneOf
        // branch". The `$ref` branch is "is that class" now, never an empty branch: the
        // union is kept, and a value of the other branch matches exactly one.
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/oneof-ref.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapOneOfRef');
        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GapOneOfRef\Holder';
        $constraints = $cls::getConstraints();
        $this->assertSame(
            expected: ['oneOf' => [['x-php-instanceof' => 'GapOneOfRef\Detailed'], ['type' => 'string', 'minLength' => 3]]],
            actual: $constraints['value'] ?? [],
        );

        // A value matching the inline string branch must validate cleanly (no false positive).
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"value":"hello"}'), $cls);
        $this->assertSame([], (new DtoNormalizer())->validate($dto));
        $detailed = (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"value":{"note":"n"}}'), $cls);
        $this->assertSame([], (new DtoNormalizer())->validate($detailed));
    }

    public function testInt32FormatRangeIsEnforcedThroughGeneratedDto(): void
    {
        $cls = $this->generateIntFormatModel('GapInt32');
        $deserializer = new DtoDeserializer();

        // In-range value deserializes fine.
        $dto = $deserializer->deserialize($this->jsonPostRequest('{"small":100}'), $cls);
        $this->assertSame([], (new DtoNormalizer())->validate($dto));

        // Over-range int32 is rejected during deserialization constraint checks.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('within int32 range');
        $deserializer->deserialize($this->jsonPostRequest('{"small":5000000000}'), $cls);
    }

    public function testOmittedOptionalNonNullableFieldDoesNotProduceFalseValidationError(): void
    {
        $cls = $this->generateOptionalFieldModel('GapOptOmitted');

        // Request provides only the required field; optional non-nullable string/int omitted.
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"id":5}'), $cls);

        $errors = (new DtoNormalizer())->validate($dto);

        // Before the fix: ['field "note" must be of type string', 'field "count" must be of type integer'].
        $this->assertSame([], $errors);
    }

    public function testProvidedOptionalFieldIsStillValidated(): void
    {
        $cls = $this->generateOptionalFieldModel('GapOptProvided');
        $normalizer = new DtoNormalizer();

        // A valid optional value passes (minLength: 3 satisfied).
        $this->assertSame([], $normalizer->validate(new $cls(5, note: 'hello')));

        // Skipping unprovided fields must NOT disable validation of provided ones:
        // a provided value violating a schema constraint must still be reported.
        $invalid = $normalizer->validate(new $cls(5, note: 'hi'));
        $this->assertContains('field "note" length must be at least 3 characters.', $invalid);
    }

    public function testEnumWithBoolOrNullMembersFallsBackToInlineConstraints(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Flags' => [
                        'type' => 'object',
                        'required' => ['boolOnly', 'mixed', 'nullableText'],
                        'properties' => [
                            'boolOnly' => ['type' => 'boolean', 'enum' => [true, false]],
                            'mixed' => ['type' => ['string', 'integer', 'boolean'], 'enum' => [1, 'a', true]],
                            'nullableText' => ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]],
                        ],
                    ],
                ],
            ],
        ];

        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapEnumInline');
        $this->assertFileDoesNotExist($this->outputDirectory . '/FlagsBoolOnly.php');
        $this->assertFileDoesNotExist($this->outputDirectory . '/FlagsMixed.php');
        // A nullable enum is an enum class and null: the null member belongs to the nullability.
        $this->assertFileExists($this->outputDirectory . '/FlagsNullableText.php');

        $files = glob($this->outputDirectory . '/*.php');
        foreach ($files === false ? [] : $files as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GapEnumInline\Flags';
        $constraints = $cls::getConstraints();
        $this->assertSame([true, false], $constraints['boolOnly']['enum'] ?? null);
        $this->assertSame([1, 'a', true], $constraints['mixed']['enum'] ?? null);
        $this->assertSame(['a', 'b', null], $constraints['nullableText']['enum'] ?? null);

        $normalizer = new DtoNormalizer();
        $valid = new $cls(boolOnly: true, mixed: 'a', nullableText: null);
        $this->assertSame([], $normalizer->validate($valid));

        $invalid = new $cls(boolOnly: false, mixed: 'zzz', nullableText: null);
        $errors = $normalizer->validate($invalid);
        $this->assertContains('field "mixed" must be one of: 1, "a", true.', $errors);
    }

    public function testAllNewlyAllowedConstraintKeysSurviveIntoGetConstraints(): void
    {
        $model = $this->generateProbeModel('GapPresence');
        $constraints = $model::getConstraints();

        // const — scalar equality constraint.
        $this->assertArrayHasKey('const', $constraints['constField']);
        $this->assertSame('locked', $constraints['constField']['const']);

        // not — recursively extracted subschema (a $ref-only `not` would be dropped).
        $this->assertArrayHasKey('not', $constraints['notField']);
        $this->assertSame(['const' => 'forbidden'], $constraints['notField']['not']);

        // object-level keys on a non-materialized map type.
        $this->assertArrayHasKey('minProperties', $constraints['mapField']);
        $this->assertArrayHasKey('maxProperties', $constraints['mapField']);
        $this->assertArrayHasKey('additionalProperties', $constraints['mapField']);

        $this->assertArrayHasKey('properties', $constraints['strictMap']);
        $this->assertArrayHasKey('additionalProperties', $constraints['strictMap']);
        $this->assertFalse($constraints['strictMap']['additionalProperties']);

        $this->assertArrayHasKey('dependentRequired', $constraints['depReqMap']);
        $this->assertArrayHasKey('dependentSchemas', $constraints['depSchemaMap']);

        // prefixItems — positional tuple validation.
        $this->assertArrayHasKey('prefixItems', $constraints['tupleField']);

        // allOf — inline branches kept, fully-unresolvable ($ref-only) ones dropped.
        $this->assertArrayHasKey('allOf', $constraints['intersection']);
        $this->assertSame(
            expected: [['minLength' => 2], ['maxLength' => 5]],
            actual: $constraints['intersection']['allOf'],
        );
    }

    public function testConstConstraintIsEnforcedThroughGeneratedDto(): void
    {
        $cls = $this->generateProbeModel('GapConst');
        $normalizer = new DtoNormalizer();

        $valid = $normalizer->validate(new $cls('locked', ['a' => 1]));
        $this->assertNotContains('field "constField" must equal "locked".', $valid);

        $invalid = $normalizer->validate(new $cls('WRONG', ['a' => 1]));
        $this->assertContains('field "constField" must equal "locked".', $invalid);
    }

    public function testNotConstraintIsEnforcedThroughGeneratedDto(): void
    {
        $cls = $this->generateProbeModel('GapNot');
        $normalizer = new DtoNormalizer();

        $valid = $normalizer->validate(new $cls('locked', ['a' => 1], notField: 'allowed'));
        $this->assertNotContains("field \"notField\" must not match the 'not' schema.", $valid);

        $invalid = $normalizer->validate(new $cls('locked', ['a' => 1], notField: 'forbidden'));
        $this->assertContains("field \"notField\" must not match the 'not' schema.", $invalid);
    }

    public function testMapObjectConstraintsAreEnforcedThroughGeneratedDto(): void
    {
        $cls = $this->generateProbeModel('GapMap');
        $normalizer = new DtoNormalizer();

        // minProperties: 1 — an empty map must fail.
        $tooFew = $normalizer->validate(new $cls('locked', []));
        $this->assertContains('field "mapField" must have at least 1 property.', $tooFew);

        // additionalProperties: { type: integer } — a string value must fail.
        $wrongItemType = $normalizer->validate(new $cls('locked', ['a' => 'not-an-int']));
        $this->assertContains('field "mapField".a must be of type integer.', $wrongItemType);

        $ok = $normalizer->validate(new $cls('locked', ['a' => 1, 'b' => 2]));
        $this->assertNotContains('field "mapField" must have at least 1 property.', $ok);
    }

    public function testPrefixItemsConstraintIsEnforcedThroughGeneratedDto(): void
    {
        $cls = $this->generateProbeModel('GapPrefix');
        $normalizer = new DtoNormalizer();

        // prefixItems: [string, integer] — index 0 must be a string.
        $invalid = $normalizer->validate(new $cls('locked', ['a' => 1], tupleField: [123, 7]));
        $this->assertContains('field "tupleField".0 must be of type string.', $invalid);

        $valid = $normalizer->validate(new $cls('locked', ['a' => 1], tupleField: ['ok', 7]));
        $this->assertNotContains('field "tupleField".0 must be of type string.', $valid);
    }

    public function testUnevaluatedItemsIsEnforcedThroughGeneratedDto(): void
    {
        // An array field with prefixItems + unevaluatedItems: false stays a raw list at
        // runtime (not materialized), so the constraint reaches DtoValidator via the
        // generated getConstraints() and is enforced by DtoNormalizer::validate().
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'UnevalItems', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'TupleHolder' => [
                        'type' => 'object',
                        'required' => ['pair'],
                        'properties' => [
                            'pair' => [
                                'type' => 'array',
                                'prefixItems' => [['type' => 'string'], ['type' => 'integer']],
                                'unevaluatedItems' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenUnevalItems');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenUnevalItems\TupleHolder';
        $constraints = $cls::getConstraints();
        $this->assertArrayHasKey('pair', $constraints);
        $this->assertFalse($constraints['pair']['unevaluatedItems']);

        $normalizer = new DtoNormalizer();

        // Exact 2-tuple: nothing left unevaluated.
        $this->assertSame([], $normalizer->validate(new $cls(['x', 1])));

        // A third item is not covered by prefixItems → rejected.
        $errors = $normalizer->validate(new $cls(['x', 1, 'extra']));
        $matched = array_filter(
            array: $errors,
            callback: static fn(string $e): bool => str_contains($e, 'unevaluated item at index 2'),
        );
        $this->assertNotEmpty($matched, 'expected an unevaluated-item error, got: ' . implode(' | ', $errors));
    }

    public function testUnevaluatedPropertiesIsForwardedAndEnforcedThroughGeneratedConstraints(): void
    {
        // A composed object with named properties is materialized into a dedicated nested DTO
        // (so unknown keys are impossible by construction). What we verify here is the other
        // half: the generator forwards allOf + unevaluatedProperties into getConstraints(),
        // and DtoValidator enforces them for the non-materialized (raw map / inline) path.
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'UnevalProps', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'ConfigHolder' => [
                        'type' => 'object',
                        'required' => ['config'],
                        'properties' => [
                            'config' => [
                                'type' => 'object',
                                'allOf' => [
                                    ['properties' => ['a' => ['type' => 'string']]],
                                    ['properties' => ['b' => ['type' => 'integer']]],
                                ],
                                'unevaluatedProperties' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenUnevalProps');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenUnevalProps\ConfigHolder';
        $constraints = $cls::getConstraints();
        $this->assertArrayHasKey('config', $constraints);
        $this->assertFalse($constraints['config']['unevaluatedProperties']);
        $this->assertArrayHasKey('allOf', $constraints['config']);

        // Feed a raw map through DtoValidator using the generated constraints: keys covered
        // by the allOf branches pass, an extra key is rejected as unevaluated.
        $validator = new DtoValidator();
        $this->assertSame([], $validator->validate('config', ['a' => 'x', 'b' => 1], $constraints['config']));
        $this->assertContains(
            needle: 'config has unevaluated property "extra" which is not allowed.',
            haystack: $validator->validate('config', ['a' => 'x', 'b' => 1, 'extra' => 9], $constraints['config']),
        );
    }

    public function testJsonSchemaDefsAreFoldedIntoComponentsAndResolved(): void
    {
        // JSON Schema `$defs` (sibling to `components`) + a `#/$defs/X` pointer: the generator
        // folds $defs into components.schemas and rewrites the ref, so the referenced schema is
        // materialized and the property is typed to it.
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Defs', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'DefsHolder' => [
                        'type' => 'object',
                        'required' => ['addr'],
                        'properties' => [
                            'addr' => ['$ref' => '#/$defs/DefsAddress'],
                        ],
                    ],
                ],
            ],
            '$defs' => [
                'DefsAddress' => [
                    'type' => 'object',
                    'required' => ['city'],
                    'properties' => ['city' => ['type' => 'string']],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenDefs');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        // The $defs entry became a real DTO class.
        $this->assertTrue(class_exists('\GenDefs\DefsAddress'));

        // The holder's property is typed to the folded schema (ref resolved, not left dangling).
        $holderReflection = new ReflectionClass('\GenDefs\DefsHolder');
        $ctor = $holderReflection->getConstructor();
        $this->assertNotNull($ctor);
        $addrType = (string)$ctor->getParameters()[0]->getType();
        $this->assertStringContainsString('DefsAddress', $addrType);

        // End-to-end: a nested JSON body deserializes into the referenced DTO.
        /** @var class-string<GeneratedDtoInterface> $holder */
        $holder = '\GenDefs\DefsHolder';
        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"addr":{"city":"Berlin"}}'),
            dtoClass: $holder,
        );
        $this->assertSame('Berlin', $dto->getAddr()->getCity());
    }

    public function testContentJsonParameterIsExtractedAndDeserialized(): void
    {
        // A query parameter serialized via `content: {application/json: {schema}}` (instead of
        // a plain `schema`) is no longer silently dropped: the schema is extracted, the param
        // is generated, and its JSON-string value is decoded before validation/casting.
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'ContentParam', 'version' => '1.0.0'],
            'paths' => [
                '/search' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'filter',
                                'in' => 'query',
                                'required' => true,
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            'type' => 'object',
                                            'required' => ['status'],
                                            'properties' => [
                                                'status' => ['type' => 'string'],
                                                'limit' => ['type' => 'integer'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenContentParam');

        // Require every generated file — the inline content schema is materialized into a
        // separate nested DTO alongside the *QueryParams class.
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }
        $queryParamFiles = glob($this->outputDirectory . '/*QueryParams.php');
        $this->assertNotEmpty($queryParamFiles);

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenContentParam\\' . basename((string)($queryParamFiles === false ? '' : $queryParamFiles[0]), '.php');

        // The generator carries the JSON content-type via the 'json' style sentinel.
        $this->assertSame(['filter' => ['style' => 'json', 'explode' => false]], $cls::getParameterStyles());

        // The JSON string arrives in the query and is decoded into the nested object.
        $request = new Request(query: ['filter' => '{"status":"active","limit":5}']);
        $dto = (new DtoDeserializer())->deserialize($request, $cls);
        $this->assertSame('active', $dto->getFilter()->getStatus());
        $this->assertSame(5, $dto->getFilter()->getLimit());

        // Malformed JSON is a clear validation error, not a silent failure.
        $bad = new Request(query: ['filter' => '{not json']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Parameter "filter" must be valid JSON');
        (new DtoDeserializer())->deserialize($bad, $cls);
    }

    public function testHeaderAndCookieParamsAreDeserializedThroughGeneratedDto(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/source-params.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapSrc');

        $queryParamFiles = glob($this->outputDirectory . '/*QueryParams.php');
        $this->assertNotEmpty($queryParamFiles);
        foreach ($queryParamFiles === false ? [] : $queryParamFiles as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GapSrc\\' . basename((string)$queryParamFiles[0], '.php');

        // The generator emitted the per-source binding map.
        $this->assertSame(
            expected: ['id' => 'path', 'page' => 'query', 'token' => 'header', 'sid' => 'cookie'],
            actual: array_map(
                callback: static fn(array $row): mixed => $row['metadata']['in'],
                array: $cls::getNormalizationMap(),
            ),
        );

        // Each value arrives only from its declared source.
        $request = new Request(
            query: ['page' => '5'],
            request: [],
            attributes: ['id' => 'abc'],
            cookies: ['sid' => 'cookie-1'],
            files: [],
            server: ['HTTP_TOKEN' => 'tok-1'],
        );

        $dto = (new DtoDeserializer())->deserialize($request, $cls);

        $this->assertSame('abc', $dto->getId());
        $this->assertSame(5, $dto->getPage());
        $this->assertSame('tok-1', $dto->getToken());
        $this->assertSame('cookie-1', $dto->getSid());
        $this->assertTrue($dto->isIdProvided());
        $this->assertTrue($dto->isPageProvided());
        $this->assertTrue($dto->isTokenProvided());
        $this->assertTrue($dto->isSidProvided());

        // Parameter-bound fields are request transport, never serialized into the
        // payload — neither via the DTO's own toArray() nor through the normalizer.
        $this->assertSame([], $dto->toArray());
        $this->assertSame([], (new DtoNormalizer())->toArray($dto));
    }

    public function testRequiredHeaderParamMissingThrowsThroughGeneratedDto(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/source-params.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GapSrcMissing');

        $queryParamFiles = glob($this->outputDirectory . '/*QueryParams.php');
        foreach ($queryParamFiles === false ? [] : $queryParamFiles as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GapSrcMissing\\' . basename((string)($queryParamFiles[0] ?? ''), '.php');

        // token is a required header; omitting the header must fail even though a
        // same-named body field is present (strict source binding).
        $request = new Request(
            query: ['page' => '5'],
            request: [],
            attributes: ['id' => 'abc'],
            cookies: [],
            files: [],
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"token":"from-body"}',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "token" is required.');

        (new DtoDeserializer())->deserialize($request, $cls);
    }

    public function testDelimitedArrayParamsSplitByStyleThroughGeneratedDto(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/parameter-style.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenStyle');

        $queryParamFiles = glob($this->outputDirectory . '/*QueryParams.php');
        foreach ($queryParamFiles === false ? [] : $queryParamFiles as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenStyle\\' . basename((string)($queryParamFiles[0] ?? ''), '.php');

        // form/explode=false → comma, spaceDelimited → space, pipeDelimited → pipe,
        // form/explode=true → arrives as a repeated-key array (no re-splitting).
        $request = new Request(
            query: [
                'tags' => 'a,b,c',
                'codes' => 'x y z',
                'ids' => '1|2|3',
                'exploded' => ['p', 'q'],
            ],
        );

        /** @var object{getTags: callable, getCodes: callable, getIds: callable, getExploded: callable} $dto */
        $dto = (new DtoDeserializer())->deserialize($request, $cls);

        $this->assertSame(['a', 'b', 'c'], $dto->getTags());
        $this->assertSame(['x', 'y', 'z'], $dto->getCodes());
        $this->assertSame(['1', '2', '3'], $dto->getIds());
        $this->assertSame(['p', 'q'], $dto->getExploded());
    }

    /**
     * Every parameter style the corpus declares, driven through ONE real request.
     *
     * The golden snapshots pin what the generator WRITES for `style` / `explode` / `deepObject` /
     * `allowEmptyValue` / `allowReserved` / `content`. This pins that what it writes then WORKS: the
     * emitted metadata is read back by the deserializer off a single URL carrying all of it at once,
     * which is the shape a real client produces and the shape neither half was tested against.
     *
     * Both halves were missing until 2.15.27. The corpus declared none of these keywords, so the
     * emission was unsnapshotted, and the parse tests built their `Request` objects from hand-made
     * arrays. Between the two gaps a conformant `?exploded=1&exploded=2` was refused by every release
     * up to 2.15.26.
     */
    public function testEveryParameterStyleInTheCorpusSurvivesARealRequest(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../../OpenApiExamples/example-3.0.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'CorpusStyles');

        // An autoloader rather than a require loop: the corpus contains inheritance (`Cat extends
        // Pet`) and glob order is alphabetical, so eager loading hits a child before its parent.
        $directory = $this->outputDirectory;
        spl_autoload_register(static function (string $class) use ($directory): void {
            if (!str_starts_with($class, 'CorpusStyles\\')) {
                return;
            }

            $file = $directory . '/' . substr($class, strrpos($class, '\\') + 1) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\CorpusStyles\ApiTestSerializationGetQueryParams';

        $request = Request::create(
            uri: '/api/test/serialization'
            . '?exploded=1&exploded=2'          // form + explode: true — the repeated key
            . '&joined=a,b'                     // form + explode: false — comma
            . '&spaced=3%204'                   // spaceDelimited
            . '&piped=x%7Cy'                    // pipeDelimited
            . '&nested[k]=v'                    // deepObject
            . '&flag='                          // allowEmptyValue: true
            . '&strict=s'                       // allowEmptyValue: false, so a value is required
            . '&raw=a+b'                        // allowReserved — the plus stays a plus
            . '&filter=%7B%22since%22%3A%222026-03-10%22%7D',  // content: application/json
            method: 'GET',
        );
        $request->headers->set('X-Codes', 'p,q');
        $request->cookies->set('session', 'sess-1');

        /** @var object{
         *     getExploded: callable, getJoined: callable, getSpaced: callable, getPiped: callable,
         *     getNested: callable, getFlag: callable, getStrict: callable, getRaw: callable,
         *     getXCodes: callable, getSession: callable, getFilter: callable
         * } $dto */
        $dto = (new DtoDeserializer())->deserialize($request, $cls);

        $this->assertSame([1, 2], $dto->getExploded(), 'form + explode: true collects the repeats');
        $this->assertSame(['a', 'b'], $dto->getJoined(), 'form + explode: false splits on the comma');
        $this->assertSame([3, 4], $dto->getSpaced(), 'spaceDelimited splits on the space');
        $this->assertSame(['x', 'y'], $dto->getPiped(), 'pipeDelimited splits on the pipe');
        $this->assertSame(['k' => 'v'], $dto->getNested(), 'deepObject arrives as a map');
        $this->assertFalse($dto->getFlag(), 'an empty value is permitted and casts');
        $this->assertSame('s', $dto->getStrict());
        $this->assertSame('a+b', $dto->getRaw(), 'allowReserved keeps the literal plus');
        $this->assertSame(['p', 'q'], $dto->getXCodes(), 'a header array is comma-separated (simple)');
        $this->assertSame('sess-1', $dto->getSession());

        $filter = $dto->getFilter();
        $this->assertIsObject($filter, 'a content: application/json parameter becomes its own DTO');
        /** @var object{getSince: callable} $filter */
        $this->assertSame('2026-03-10', $filter->getSince()?->format('Y-m-d'), 'and its JSON was decoded before casting');
    }

    /**
     * An integer one past the 64-bit range is REFUSED, not silently wrapped into its own negative.
     *
     * `json_decode()` hands over anything that does not fit an int as a float, and the guard that
     * decides whether such a float is still an integer compared it against `(float)PHP_INT_MAX` —
     * which is not PHP_INT_MAX. 2^63-1 has no double, so the cast rounds UP to 2^63, and `<=`
     * therefore admitted exactly the first illegal value. `(int)` then wrapped it:
     *
     *     sent 9223372036854775808  ->  stored -9223372036854775808, and validate() said [].
     *
     * The sign flipped, silently, and the range check downstream could not see it because by then it
     * was looking at a wrapped `int` sitting comfortably inside int64. Measured end-to-end rather than
     * on the guard alone: the corruption only exists in the chain decode -> cast -> validate.
     *
     * Refusing the boundary loses nothing. Both legal extremes FIT an int and arrive as `integer`,
     * never as float — so a float equal to ±2^63 can only have come from a number outside the range.
     *
     * @param int|string $sent raw JSON number, as a string when PHP cannot hold it
     */
    #[DataProvider('integerBoundaryProvider')]
    public function testAnIntegerPastTheSixtyFourBitRangeIsRefused(
        int|string $sent,
        bool $accepted,
        ?string $storedAs,
    ): void {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Counter' => [
                    'type' => 'object',
                    'required' => ['n'],
                    'properties' => ['n' => ['type' => 'integer', 'format' => 'int64']],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'IntBoundary' . md5((string)$sent), 'Counter');

        $request = $this->jsonPostRequest('{"n":' . $sent . '}');

        if (!$accepted) {
            try {
                (new DtoDeserializer())->deserialize($request, $fqcn);
                $this->fail(sprintf('%s is outside int64 and must not be accepted', $sent));
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('must be within integer range', $e->getMessage());
                // The old failure mode, stated so a regression cannot pass quietly.
                $this->assertStringNotContainsString('-9223372036854775808', (string)$sent);
            }

            return;
        }

        /** @var object{getN: callable} $dto */
        $dto = (new DtoDeserializer())->deserialize($request, $fqcn);
        $this->assertSame($storedAs, (string)$dto->getN());
        $this->assertSame([], (new DtoNormalizer())->validate($dto));
    }

    /**
     * @return array<string, array{int|string, bool, ?string}>
     */
    public static function integerBoundaryProvider(): array
    {
        return [
            'legal maximum' => ['9223372036854775807', true, '9223372036854775807'],
            'legal minimum' => ['-9223372036854775808', true, '-9223372036854775808'],
            'one past the maximum' => ['9223372036854775808', false, null],
            'one past the minimum' => ['-9223372036854775809', false, null],
            'two to the sixty-fourth' => ['18446744073709551616', false, null],
            // A float that lands ON the boundary carries no information separating a legal value from
            // an illegal one, so it goes with the illegal ones rather than being cast blind.
            'integral float rounding onto the boundary' => ['9223372036854775806.0', false, null],
            'ordinary integer' => ['42', true, '42'],
            // JSON Schema 2020-12 §6.1.1: a number with a zero fractional part IS an integer.
            'integer-valued float' => ['42.0', true, '42'],
            'negative integer-valued float' => ['-42.0', true, '-42'],
        ];
    }

    /**
     * A real fractional part keeps the type message: there, the TYPE is the problem.
     *
     * The overflow message had to be added because "expects int, got float" answers someone who did
     * send an integer — it simply did not fit. That reasoning does not extend to `42.5`, and the two
     * messages are pinned together so neither swallows the other.
     */
    public function testAFractionalNumberStillReportsAsAWrongType(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Counter' => [
                    'type' => 'object',
                    'required' => ['n'],
                    'properties' => ['n' => ['type' => 'integer']],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'IntFractional', 'Counter');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "n" must be of type integer');
        (new DtoDeserializer())->deserialize($this->jsonPostRequest('{"n":42.5}'), $fqcn);
    }

    /**
     * Each of three parameters named `id` is read from its OWN source, by the name the document gave.
     *
     * The emission side proves three properties exist; only a request proves they are wired to
     * different places. All three look up the field `id` — that is what the document says — and the
     * path, the query string and the header each answer with their own value and their own type.
     */
    public function testParametersSharingANameAreEachReadFromTheirOwnSource(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/d/{id}' => ['get' => [
                'parameters' => [
                    ['in' => 'path', 'name' => 'id', 'required' => true, 'schema' => ['type' => 'integer']],
                    ['in' => 'query', 'name' => 'id', 'schema' => ['type' => 'string']],
                    ['in' => 'header', 'name' => 'id', 'schema' => ['type' => 'boolean']],
                ],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'SameNameRuntimeNs', 'DgetQueryParams');

        $request = Request::create('/d/7?id=from-query', 'GET');
        $request->attributes->set('id', '7');
        $request->headers->set('id', 'true');

        /** @var object{getId: callable, getIdQuery: callable, getIdHeader: callable} $dto */
        $dto = (new DtoDeserializer())->deserialize($request, $fqcn);

        $this->assertSame(7, $dto->getId(), 'the router-verified path value, cast to its own type');
        $this->assertSame('from-query', $dto->getIdQuery());
        $this->assertTrue($dto->getIdHeader());
    }

    /**
     * A `oneOf` of a `format: date` and a `format: date-time` string is one `?DateTimeImmutable`, and a
     * date-only value is its own branch. The deserializer read only a top-level `format`, found none here,
     * parsed as a strict date-time and refused `"2026-12-01"` before the `oneOf` was consulted.
     *
     * The parity suite covers the body in every mode; this pins what only runtime can show — the query
     * string, `null`, the time a date-only value lands on, and the message naming both shapes.
     */
    public function testADateOrDateTimeUnionHydratesBothShapesInBodyAndQuery(): void
    {
        $union = ['oneOf' => [['type' => 'string', 'format' => 'date-time'], ['type' => 'string', 'format' => 'date']]];
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/w' => ['get' => [
                'parameters' => [['in' => 'query', 'name' => 'since', 'schema' => $union]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => ['f' => ['nullable' => true] + $union]],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'DateOrDateTimeUnionNs', 'Probe');
        $deserializer = new DtoDeserializer();

        $parse = fn(string $json): mixed => $deserializer->deserialize($this->jsonPostRequest($json), $fqcn)->getF();

        $date = $parse('{"f":"2026-12-01"}');
        $this->assertInstanceOf(DateTimeImmutable::class, $date);
        $this->assertSame('2026-12-01T00:00:00', $date->format('Y-m-d\TH:i:s'), 'a date is midnight, as `format: date` is');
        $this->assertSame('2026-12-01T10:00:00+00:00', $parse('{"f":"2026-12-01T10:00:00Z"}')->format(DATE_ATOM));
        // Midnight is where a hydrated date could have matched both branches; it must stay one value.
        $this->assertSame('2026-12-01T00:00:00+00:00', $parse('{"f":"2026-12-01T00:00:00+00:00"}')->format(DATE_ATOM));
        $this->assertNull($parse('{"f":null}'));

        foreach (['"2026-02-30"', '"not a date"', '"2026-12-01junk"'] as $invalid) {
            try {
                $parse('{"f":' . $invalid . '}');
                $this->fail("Expected {$invalid} to be refused.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString(
                    needle: 'param "f" must match format date',
                    haystack: $e->getMessage(),
                );
            }
        }

        /** @var class-string<GeneratedDtoInterface> $queryFqcn */
        $queryFqcn = '\DateOrDateTimeUnionNs\WgetQueryParams';
        $query = static fn(string $since): mixed => $deserializer
            ->deserialize(Request::create(uri: '/w?since=' . rawurlencode($since), method: 'GET'), $queryFqcn)
            ->getSince();
        $this->assertSame('2026-12-01', $query('2026-12-01')->format('Y-m-d'));
        $this->assertSame('2026-12-01T10:00:00+00:00', $query('2026-12-01T10:00:00Z')->format(DATE_ATOM));
    }

    /**
     * A `readOnly` property does not make its class impossible to deserialize.
     *
     * OpenAPI: "If the property is marked as readOnly being true and is in the required list, the
     * required will take effect on the RESPONSE only." So a request that omits it is valid — but the
     * constructor emitted it as a required, non-nullable parameter, and `DtoDeserializer` refuses to
     * pass a client-sent `readOnly` value on principle. With no value to pass and no default to fall
     * back on, it reported `Parameter "serverId" is readOnly and non-nullable with no default value`
     * for EVERY request, including one that sent the field. `id: {type: integer, readOnly: true}`
     * inside `required` is an ordinary shape, and it made the class undeserializable outright.
     *
     * The property carries the `UnsetValue` sentinel now, which is how "required of a response, not
     * of a request" is expressed in a constructor.
     */
    public function testAReadOnlyRequiredPropertyNoLongerBlocksDeserialization(): void
    {
        $fqcn = $this->generateReadOnlyFields('ReadOnlyDeserialize');
        $deserializer = new DtoDeserializer();

        /** @var object{getServerId: callable, getTitle: callable, isServerIdProvided: callable} $absent */
        $absent = $deserializer->deserialize($this->jsonPostRequest('{"title":"T"}'), $fqcn);
        $this->assertSame('T', $absent->getTitle());
        $this->assertNull($absent->getServerId(), 'absent from the request, so absent from the DTO');
        $this->assertFalse($absent->isServerIdProvided());

        // A readOnly value the client sent is still ignored — that half was always right, and it is
        // the reason the field cannot simply be treated as an ordinary optional one.
        /** @var object{getServerId: callable} $sent */
        $sent = $deserializer->deserialize($this->jsonPostRequest('{"title":"T","serverId":7}'), $fqcn);
        $this->assertNull($sent->getServerId(), 'a readOnly value from the client is not accepted');

        // `required` did not become a lie: it still holds, and it still holds on the response.
        $this->assertTrue($fqcn::getNormalizationMap()['serverId']['metadata']['required']);
    }

    /**
     * The RESPONSE contract survives: the key is still written, and an unset one is still reported.
     *
     * Making the property optional in the constructor could have quietly demoted it on the way out
     * too — the key vanishing from the body, or the omission going unnoticed. Neither happens: the
     * schema still calls it required, so `toArray()` writes it unconditionally, and `validate()`
     * refuses a DTO that never received one.
     */
    public function testAReadOnlyRequiredPropertyIsStillRequiredOfTheResponse(): void
    {
        $fqcn = $this->generateReadOnlyFields('ReadOnlyResponse');
        $normalizer = new DtoNormalizer();

        /** @var GeneratedDtoInterface $filled */
        $filled = new $fqcn(title: 'T', serverId: 7);
        $this->assertSame('{"serverId":7,"title":"T"}', $normalizer->toJson($filled));
        $this->assertSame([], $normalizer->validate($filled));

        /** @var GeneratedDtoInterface $unset */
        $unset = new $fqcn(title: 'T');
        $this->assertStringContainsString(
            needle: '"serverId":null',
            haystack: $normalizer->toJson($unset),
            message: 'the key stays in the body — the schema still requires it of a response',
        );
        $this->assertNotEmpty(
            actual: $normalizer->validate($unset),
            message: 'and a response that never set it is refused',
        );

        // writeOnly is unaffected and still dropped on the way out.
        $this->assertStringNotContainsString('secret', $normalizer->toJson(new $fqcn(title: 'T', secret: 's')));
    }

    /**
     * The same of a required `readOnly` LIST or MAP: such a property lives in a field of its own, which was
     * declared `array` while the constructor put null in it for a left-out argument — `Cannot assign null to
     * property … of type array` on every request (the readOnly value is never taken from one) and on `new`
     * without it, and `array_values(null)` when written (5.4, found by `tests/Fuzz/ResponseSoakTest`).
     */
    public function testARequiredReadOnlyListOrMapIsLeftOutOfARequestAndStillRequiredOfAResponse(): void
    {
        $fqcn = $this->generateFromInlineSpec(
            [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'ReadOnlyLists' => [
                        'type' => 'object',
                        'required' => ['tags', 'sizes', 'title'],
                        'properties' => [
                            'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'readOnly' => true],
                            'sizes' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'readOnly' => true],
                            'title' => ['type' => 'string'],
                        ],
                    ],
                ]],
            ],
            'ReadOnlyListsNs',
            'ReadOnlyLists',
        );
        $deserializer = new DtoDeserializer();
        $normalizer = new DtoNormalizer();

        /** @var GeneratedDtoInterface&object{getTags: callable, getTitle: callable} $read */
        $read = $deserializer->deserialize($this->jsonPostRequest('{"title":"T","tags":["a"]}'), $fqcn);
        $this->assertSame('T', $read->getTitle());
        $this->assertNull($read->getTags(), 'a readOnly value from the client is not accepted');
        $this->assertSame('{"tags":null,"sizes":null,"title":"T"}', $normalizer->toJson($read));
        $this->assertNotEmpty($normalizer->validate($read), 'a response that never set them is refused');

        /** @var GeneratedDtoInterface $filled */
        $filled = new $fqcn(title: 'T', tags: ['a'], sizes: ['s' => 1]);
        $this->assertSame('{"tags":["a"],"sizes":{"s":1},"title":"T"}', $normalizer->toJson($filled));
        $this->assertSame([], $normalizer->validate($filled));
    }

    /**
     * A discriminated union whose tag maps to a class, beside an inline object branch that accepts the same
     * body: the deserializer builds the mapped class, so `validate()` asks the body of that class as well.
     * Before 5.4 the built `Feline` with `purrs: null` passed `validate()` by the inline branch, and the
     * `{"kind":"f","purrs":null}` it was written as was refused as a request.
     */
    public function testADiscriminatedUnionAsksTheMappedMemberBesideABranchThatAcceptsTheSameBody(): void
    {
        $fqcn = $this->generateFromInlineSpec(
            [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Feline' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string'], 'purrs' => ['type' => 'boolean']],
                    ],
                    'Enclosure' => [
                        'type' => 'object',
                        'properties' => [
                            'animal' => [
                                'anyOf' => [
                                    ['$ref' => '#/components/schemas/Feline'],
                                    ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string']]],
                                ],
                                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['f' => '#/components/schemas/Feline']],
                            ],
                        ],
                    ],
                ]],
            ],
            'DiscriminatedSiblingNs',
            'Enclosure',
        );
        $felineClass = 'DiscriminatedSiblingNs\Feline';
        $normalizer = new DtoNormalizer();

        /** @var GeneratedDtoInterface $built */
        $built = new $fqcn(animal: new $felineClass(kind: 'f', purrs: null));
        $this->assertSame('{"animal":{"kind":"f","purrs":null}}', $normalizer->toJson($built));
        $this->assertSame(['field "animal".purrs must be of type boolean.'], $normalizer->validate($built));
        $this->assertNotNull($this->deserializationFailure($fqcn, '{"animal":{"kind":"f","purrs":null}}'));

        /** @var GeneratedDtoInterface $valid */
        $valid = new $fqcn(animal: new $felineClass(kind: 'f', purrs: true));
        $this->assertSame([], $normalizer->validate($valid));
        $this->assertNull($this->deserializationFailure($fqcn, '{"animal":{"kind":"f","purrs":true}}'));
        $this->assertNull($this->deserializationFailure($fqcn, '{"animal":{"kind":"other","purrs":null}}'), 'an unmapped tag keeps the anyOf reading');
    }

    /**
     * The same, the mapped class a member of a union branch (`oneOf: [$ref Pet, $ref Gear]`, `Pet` a union
     * of `Feline`): the deserializer builds `Feline` among every member, nested ones too, so `validate()`
     * asks it as well. Before 5.4 the body passed `validate()` as a `Gear` and was refused as a request.
     */
    public function testADiscriminatedUnionAsksTheMappedMemberOfANestedUnion(): void
    {
        $fqcn = $this->generateFromInlineSpec(
            [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Feline' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string'], 'purrs' => ['type' => 'boolean']],
                    ],
                    'Pet' => ['oneOf' => [['$ref' => '#/components/schemas/Feline'], ['type' => 'string']], 'discriminator' => ['propertyName' => 'kind']],
                    'Gear' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]],
                    'Enclosure' => [
                        'type' => 'object',
                        'properties' => [
                            'animal' => [
                                'oneOf' => [['$ref' => '#/components/schemas/Pet'], ['$ref' => '#/components/schemas/Gear']],
                                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['f' => 'Feline']],
                            ],
                        ],
                    ],
                ]],
            ],
            'DiscriminatedNestedNs',
            'Enclosure',
        );
        $felineClass = 'DiscriminatedNestedNs\Feline';
        $normalizer = new DtoNormalizer();

        /** @var GeneratedDtoInterface $built */
        $built = new $fqcn(animal: new $felineClass(kind: 'f', purrs: null));
        $this->assertSame('{"animal":{"kind":"f","purrs":null}}', $normalizer->toJson($built));
        $this->assertSame(['field "animal".purrs must be of type boolean.'], $normalizer->validate($built));
        $this->assertNotNull($this->deserializationFailure($fqcn, '{"animal":{"kind":"f","purrs":null}}'));
    }

    private function deserializationFailure(string $fqcn, string $json): ?string
    {
        try {
            (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
        } catch (ValidationFailedException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    /**
     * The parameter ORDER this shape produces, pinned because it is the part that breaks callers.
     *
     * A sentinel-carrying parameter has a default, and the emitted constructor puts every defaulted
     * parameter after every required one — PHP has no other option, an optional parameter before a
     * required one is deprecated. So a `readOnly` property declared BEFORE a required one moves
     * behind it, and code that constructs positionally binds different arguments than it used to.
     * With matching types nothing throws.
     *
     * Named arguments are unaffected, which is the migration: `new Dto(title: …, serverId: …)`.
     */
    public function testTheConstructorPutsReadOnlyParametersAfterTheRequiredOnes(): void
    {
        $fqcn = $this->generateReadOnlyFields('ReadOnlyOrder');

        $constructor = (new ReflectionClass($fqcn))->getConstructor();
        $this->assertNotNull($constructor);

        $names = array_map(
            callback: static fn(ReflectionParameter $p): string => $p->getName(),
            array: $constructor->getParameters(),
        );
        $this->assertSame(['title', 'serverId', 'writtenAt', 'secret'], $names);

        $title = $constructor->getParameters()[0];
        $this->assertFalse($title->isOptional(), 'the only request-required property stays required');
        $this->assertTrue(
            condition: $constructor->getParameters()[1]->isOptional(),
            message: 'the readOnly one is optional, which is what moved it',
        );
    }

    /**
     * Generates the corpus `ReadOnlyFields` schema and returns its class.
     *
     * @return class-string<GeneratedDtoInterface>
     */
    private function generateReadOnlyFields(string $namespace): string
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'ReadOnlyFields' => [
                    'type' => 'object',
                    'required' => ['serverId', 'title'],
                    'properties' => [
                        'serverId' => ['type' => 'integer', 'readOnly' => true],
                        'title' => ['type' => 'string'],
                        'writtenAt' => ['type' => 'string', 'format' => 'date-time', 'readOnly' => true],
                        'secret' => ['type' => 'string', 'writeOnly' => true],
                    ],
                ],
            ]],
        ];

        return $this->generateFromInlineSpec($spec, $namespace, 'ReadOnlyFields');
    }

    /**
     * A urlencoded form BODY loses repeated keys exactly the way a query string does, and is
     * recovered the same way.
     *
     * `$_POST` is built by the same parser as `$_GET`, so `tags=a&tags=b` in an
     * `application/x-www-form-urlencoded` body arrived as the string `"b"` — and the Encoding Object
     * gives a form-encoded array the same default as a query one, `style: form, explode: true`, so
     * that IS the documented spelling. 2.15.27 fixed the query half; this is the other half of the
     * same loss.
     *
     * Every request here is built with the `$_POST` PHP would really produce (`parse_str()` over the
     * raw body) plus that raw body, because handing the constructor a ready-made array is what hid
     * the query half for so long.
     *
     * @param array<string, mixed> $expected
     */
    #[DataProvider('formBodyRepeatProvider')]
    public function testRepeatedKeysInAUrlencodedFormBodyReachTheDto(string $rawBody, array $expected): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/form' => ['post' => [
                'requestBody' => ['required' => true, 'content' => ['application/x-www-form-urlencoded' => ['schema' => [
                    'type' => 'object',
                    'required' => ['tags'],
                    'properties' => [
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'name' => ['type' => 'string'],
                    ],
                ]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'FormRepeat' . md5($rawBody), 'FormPostRequest');

        parse_str($rawBody, $post);
        $request = new Request(
            query: [],
            request: $post,
            attributes: [],
            cookies: [],
            files: [],
            server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REQUEST_METHOD' => 'POST'],
            content: $rawBody,
        );

        $dto = (new DtoDeserializer())->deserialize($request, $fqcn);

        /** @var object{getTags: callable, getName: callable} $dto */
        $this->assertSame($expected['tags'], $dto->getTags());
        if (array_key_exists('name', $expected)) {
            $this->assertSame($expected['name'], $dto->getName());
        }
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function formBodyRepeatProvider(): array
    {
        return [
            'repeated keys' => ['tags=a&tags=b', ['tags' => ['a', 'b']]],
            'single occurrence' => ['tags=a', ['tags' => ['a']]],
            'valueless key' => ['tags=', ['tags' => []]],
            'php bracket spelling still works' => ['tags[]=a&tags[]=b', ['tags' => ['a', 'b']]],
            'a scalar beside it keeps last-wins' => ['tags=a&name=x&name=y', ['tags' => ['a'], 'name' => 'y']],
            'plus is a space, %2B is a plus' => ['tags=a+b&tags=c%2Bd', ['tags' => ['a b', 'c+d']]],
            'an empty pair is not a key' => ['tags=a&&tags=b', ['tags' => ['a', 'b']]],
        ];
    }

    /**
     * A MULTIPART body is left exactly as it was — including its failure.
     *
     * Its parts are not `&`-separated pairs, so nothing here can recover them, and Symfony has
     * already separated what it could into `$request->request`. The tempting shortcut — treat "no
     * repeats found" as "wrap the single value" — would turn a repeated multipart field into a
     * one-element array holding the LAST part, silently, where the reader used to get a loud
     * `expects array, got string`. Quiet truncation is worse than the error, so the recovery
     * declines to touch this body at all, and the error is pinned to prove it.
     */
    public function testAMultipartBodyIsNotRecoveredFromAndKeepsItsError(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/multi' => ['post' => [
                'requestBody' => ['required' => true, 'content' => ['multipart/form-data' => ['schema' => [
                    'type' => 'object',
                    'required' => ['parts'],
                    'properties' => ['parts' => ['type' => 'array', 'items' => ['type' => 'string']]],
                ]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'MultipartNoRecovery', 'MultiPostRequest');

        $server = ['CONTENT_TYPE' => 'multipart/form-data; boundary=----probe', 'REQUEST_METHOD' => 'POST'];
        $body = "------probe\r\nContent-Disposition: form-data; name=\"parts\"\r\n\r\np\r\n------probe--\r\n";
        $deserializer = new DtoDeserializer();

        $parsed = new Request(
            query: [],
            request: ['parts' => ['p', 'q']],
            attributes: [],
            cookies: [],
            files: [],
            server: $server,
            content: $body,
        );
        /** @var object{getParts: callable} $dto */
        $dto = $deserializer->deserialize($parsed, $fqcn);
        $this->assertSame(['p', 'q'], $dto->getParts(), 'what Symfony separated is used as-is');

        $collapsed = new Request(
            query: [],
            request: ['parts' => 'q'],
            attributes: [],
            cookies: [],
            files: [],
            server: $server,
            content: $body,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "parts" must be of type array');
        $deserializer->deserialize($collapsed, $fqcn);
    }

    /**
     * `matrix` and `label`, the two styles that live in the path segment rather than the query.
     *
     * The router hands the segment over as a request attribute, prefix and all, and the deserializer
     * strips the prefix before splitting: `;matrixIds=1,2` and `.x,y`. With `explode: false` the
     * elements are comma-separated after ONE prefix, which is what the corpus declares. A segment
     * that arrives already stripped is accepted too — some routers do that — so both spellings are
     * pinned.
     */
    public function testMatrixAndLabelPathStylesAreDecodedFromTheirSegment(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../../OpenApiExamples/example-3.0.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'CorpusPathStyles');

        $directory = $this->outputDirectory;
        spl_autoload_register(static function (string $class) use ($directory): void {
            if (!str_starts_with($class, 'CorpusPathStyles\\')) {
                return;
            }

            $file = $directory . '/' . substr($class, strrpos($class, '\\') + 1) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\CorpusPathStyles\ApiTestSerializationByMatrixIdsLabelIdsGetQueryParams';
        $deserializer = new DtoDeserializer();

        $prefixed = Request::create('/api/test/serialization/x/y', 'GET');
        $prefixed->attributes->set('matrixIds', ';matrixIds=1,2');
        $prefixed->attributes->set('labelIds', '.x,y');

        /** @var object{getMatrixIds: callable, getLabelIds: callable} $fromPrefixed */
        $fromPrefixed = $deserializer->deserialize($prefixed, $cls);
        $this->assertSame([1, 2], $fromPrefixed->getMatrixIds(), 'the ;name= prefix is stripped');
        $this->assertSame(['x', 'y'], $fromPrefixed->getLabelIds(), 'the leading dot is stripped');

        $bare = Request::create('/api/test/serialization/x/y', 'GET');
        $bare->attributes->set('matrixIds', '1,2');
        $bare->attributes->set('labelIds', 'x,y');

        /** @var object{getMatrixIds: callable, getLabelIds: callable} $fromBare */
        $fromBare = $deserializer->deserialize($bare, $cls);
        $this->assertSame([1, 2], $fromBare->getMatrixIds(), 'an already-stripped segment still works');
        $this->assertSame(['x', 'y'], $fromBare->getLabelIds());
    }

    /**
     * The repeated-key spelling — OpenAPI's DEFAULT for a query array — reaches the DTO as an array.
     *
     * `style: form, explode: true` puts each element under its own copy of the key: `?ids=1&ids=2`.
     * PHP keeps only the last (`$_GET` is built the way `parse_str()` builds it), so the value
     * arrived as the string `"2"` and the cast reported `expects array, got string` — the documented
     * wire form, refused. The repeats are read back off the raw QUERY_STRING now.
     *
     * Built from a URI STRING on purpose. The sibling test above hands `['p', 'q']` to the Request
     * constructor, which is a query array PHP would never have produced from the documented URL, and
     * that is exactly why it could not see this: it tested the cast, not the parse.
     */
    public function testRepeatedQueryKeysReachAnArrayParamThroughGeneratedDto(): void
    {
        $cls = $this->generateParameterStyleQueryParams('GenRepeatedKeys');

        $dto = (new DtoDeserializer())->deserialize(
            request: Request::create('/search?exploded=p&exploded=q&exploded=p', 'GET'),
            dtoClass: $cls,
        );

        /** @var object{getExploded: callable} $dto */
        $this->assertSame(['p', 'q', 'p'], $dto->getExploded(), 'order kept, duplicate kept');
    }

    /**
     * One occurrence is a one-element array, and `?exploded=` is the empty one.
     *
     * Both follow from the style rather than from a special case: the key carries one element, so the
     * array has one. The empty value maps to the empty array for the same reason the delimited branch
     * maps `''` there — a present-but-empty list is a list, not a one-element list of nothing.
     */
    public function testASingleRepeatableQueryKeyIsAOneElementArray(): void
    {
        $cls = $this->generateParameterStyleQueryParams('GenSingleKey');
        $deserializer = new DtoDeserializer();

        /** @var object{getExploded: callable} $one */
        $one = $deserializer->deserialize(Request::create('/search?exploded=p', 'GET'), $cls);
        $this->assertSame(['p'], $one->getExploded());

        /** @var object{getExploded: callable} $empty */
        $empty = $deserializer->deserialize(Request::create('/search?exploded=', 'GET'), $cls);
        $this->assertSame([], $empty->getExploded());
    }

    /**
     * The raw query scan skips what `parse_str()` has already handled, and survives a query it cannot
     * read.
     *
     * Three shapes in one request, because they only occur together in the wild:
     *
     * - `ids=1&ids=2` — collected, that is the point;
     * - `other[]=x` — a bracketed key, skipped: `parse_str()` built that array already and collecting
     *   it again would double it;
     * - `&&` — an empty pair, which a hand-written or proxied URL produces and which must not become
     *   a key.
     *
     * And separately: a `Request` built from a query ARRAY has no QUERY_STRING to scan at all (tests
     * and internal dispatch do that), so the scan finds nothing and the single value it was given
     * becomes the one-element array the style asks for.
     */
    public function testTheRawQueryScanSkipsBracketedKeysAndEmptyPairs(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/mixed' => ['get' => [
                'parameters' => [
                    [
                        'name' => 'ids',
                        'in' => 'query',
                        'style' => 'form',
                        'explode' => true,
                        'schema' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ],
                    [
                        'name' => 'other',
                        'in' => 'query',
                        'style' => 'form',
                        'explode' => true,
                        'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
                'responses' => ['200' => ['description' => 'OK']],
            ]]],
            'components' => ['schemas' => []],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenRawScan');

        $queryParamFiles = glob($this->outputDirectory . '/*QueryParams.php');
        foreach ($queryParamFiles === false ? [] : $queryParamFiles as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenRawScan\\' . basename((string)($queryParamFiles[0] ?? ''), '.php');
        $deserializer = new DtoDeserializer();

        /** @var object{getIds: callable, getOther: callable} $fromString */
        $fromString = $deserializer->deserialize(
            request: Request::create('/mixed?ids=1&&ids=2&other[]=x&other[]=y', 'GET'),
            dtoClass: $cls,
        );
        $this->assertSame([1, 2], $fromString->getIds(), 'the empty pair is not a key');
        $this->assertSame(['x', 'y'], $fromString->getOther(), 'the bracket spelling is not doubled');

        /** @var object{getIds: callable} $fromArray */
        $fromArray = $deserializer->deserialize(
            request: new Request(query: ['ids' => '7']),
            dtoClass: $cls,
        );
        $this->assertSame([7], $fromArray->getIds(), 'no QUERY_STRING to scan, so the value stands alone');
    }

    /**
     * What the repeat recovery must NOT touch, pinned from the other side.
     *
     * Reading repeats off the raw query string is right for one shape only — an array parameter with
     * no delimiter to split on. Everything else keeps the behaviour it had:
     *
     * - PHP's own `ids[]=` spelling is already an array by the time it arrives, and collecting it
     *   again would double it;
     * - a delimited style carries every element in ONE value: `form`+`explode: false` (comma),
     *   `spaceDelimited`, `pipeDelimited` are split, not collected.
     *
     * The scalar case — `?page=1&page=2` staying 2 — needs a scalar parameter, which this fixture
     * does not declare; it is pinned by the test below.
     */
    public function testTheRepeatRecoveryLeavesBracketsAndDelimitedStylesAlone(): void
    {
        $cls = $this->generateParameterStyleQueryParams('GenRepeatUntouched');

        /** @var object{getTags: callable, getCodes: callable, getIds: callable, getExploded: callable} $dto */
        $dto = (new DtoDeserializer())->deserialize(
            request: Request::create('/search?tags=a,b&codes=x%20y&ids=1%7C2&exploded[]=p&exploded[]=q', 'GET'),
            dtoClass: $cls,
        );

        $this->assertSame(['a', 'b'], $dto->getTags(), 'form + explode=false stays comma-split');
        $this->assertSame(['x', 'y'], $dto->getCodes(), 'spaceDelimited stays space-split');
        $this->assertSame(['1', '2'], $dto->getIds(), 'pipeDelimited stays pipe-split');
        $this->assertSame(['p', 'q'], $dto->getExploded(), 'the bracket spelling is not doubled');
    }

    /**
     * A repeated key on a SCALAR parameter still means "the last one", as `parse_str()` has it.
     *
     * `?page=1&page=2` is not a list — the document declared one integer, and nothing in it says
     * which repeat was meant. Collecting them would hand an array to an `int` cast and turn a
     * request PHP has always accepted into a type error, so the repeat recovery is gated on the
     * parameter being array-typed. Pinned because the gate is the whole reason that change is safe.
     */
    public function testRepeatedQueryKeysOnAScalarParamKeepTheLastValue(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/page' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'page',
                                'in' => 'query',
                                'schema' => ['type' => 'integer'],
                            ],
                            [
                                'name' => 'ids',
                                'in' => 'query',
                                'style' => 'form',
                                'explode' => true,
                                'schema' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenScalarRepeat');

        $queryParamFiles = glob($this->outputDirectory . '/*QueryParams.php');
        foreach ($queryParamFiles === false ? [] : $queryParamFiles as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenScalarRepeat\\' . basename((string)($queryParamFiles[0] ?? ''), '.php');

        /** @var object{getPage: callable, getIds: callable} $dto */
        $dto = (new DtoDeserializer())->deserialize(
            request: Request::create('/page?page=1&page=2&ids=7&ids=8', 'GET'),
            dtoClass: $cls,
        );

        $this->assertSame(2, $dto->getPage(), 'the scalar keeps the last occurrence');
        $this->assertSame([7, 8], $dto->getIds(), 'the array beside it still collects both');
    }

    /**
     * Generates the parameter-style fixture and returns its `*QueryParams` class.
     *
     * @return class-string<GeneratedDtoInterface>
     */
    private function generateParameterStyleQueryParams(string $namespace): string
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/parameter-style.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, $namespace);

        $queryParamFiles = glob($this->outputDirectory . '/*QueryParams.php');
        foreach ($queryParamFiles === false ? [] : $queryParamFiles as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\\' . $namespace . '\\' . basename((string)($queryParamFiles[0] ?? ''), '.php');

        return $cls;
    }

    public function testNullableArrayItemsAreAcceptedThroughGeneratedDto(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nullable-array-items.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenNullItems');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenNullItems\TagBag';

        // items: {type: string, nullable: true} — a null element must be accepted, not rejected.
        /** @var object{getTags: callable} $dto */
        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"tags":["a",null,"b"]}'),
            dtoClass: $cls,
        );

        $this->assertSame(['a', null, 'b'], $dto->getTags());
    }

    public function testDefaultValuedParamPresenceFlagReflectsActualProvision(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/default-param-presence.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenDefaultParam');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }
        $queryParamFiles = glob($this->outputDirectory . '/*QueryParams.php');

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenDefaultParam\\' . basename((string)(($queryParamFiles ?: [])[0] ?? ''), '.php');

        // Direct construction without scope → flag false (it was never "in the query").
        /** @var object{isScopeProvided: callable} $direct */
        $direct = new $cls();
        $this->assertFalse($direct->isScopeProvided());

        // Deserialize with scope actually present → flag flipped true via reflection.
        /** @var object{isScopeProvided: callable} $provided */
        $provided = (new DtoDeserializer())->deserialize(
            request: Request::create('/things?scope=active', 'GET'),
            dtoClass: $cls,
        );
        $this->assertTrue($provided->isScopeProvided());
    }

    public function testOptionalBodyFieldWithDefaultCanBeOmittedViaUnsetSentinel(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Body default omission', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'SampleRequest' => [
                        'type' => 'object',
                        'required' => ['itemIds'],
                        'properties' => [
                            'stage' => ['$ref' => '#/components/schemas/SampleEnumView'],
                            'itemIds' => [
                                'type' => 'array',
                                'items' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'SampleEnumView' => [
                        'type' => 'string',
                        'enum' => ['alpha', 'beta'],
                        'default' => 'alpha',
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenBodyDefault');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenBodyDefault\SampleRequest';
        $enum = '\GenBodyDefault\SampleEnumView';

        // Plain construction → declared default applies and is serialized (intent preserved).
        /** @var object{toArray: callable, getStage: callable, isStageProvided: callable} $withDefault */
        $withDefault = new $cls([1, 2]);
        $this->assertTrue($withDefault->isStageProvided());
        $this->assertSame($enum::ALPHA, $withDefault->getStage());
        $this->assertArrayHasKey('stage', $withDefault->toArray());

        // Explicit UnsetValue::UNSET → omitted from the payload (new capability).
        /** @var object{toArray: callable, getStage: callable, isStageProvided: callable} $omitted */
        $omitted = new $cls([1, 2], \OpenapiPhpDtoGenerator\Contract\UnsetValue::UNSET);
        $this->assertFalse($omitted->isStageProvided());
        // Left out, it still reads as the default: the schema admits no null (2.15.169).
        $this->assertSame($enum::ALPHA, $omitted->getStage());
        $this->assertArrayNotHasKey('stage', $omitted->toArray());

        // Deserialization of a payload without the field → default applied, presence stays false.
        $deserialized = (new DtoDeserializer())->deserialize(
            request: Request::create(
                uri: '/',
                method: 'POST',
                parameters: [],
                cookies: [],
                files: [],
                server: ['CONTENT_TYPE' => 'application/json'],
                content: (string)json_encode(['itemIds' => [1]]),
            ),
            dtoClass: $cls,
        );
        $this->assertSame($enum::ALPHA, $deserialized->getStage());
        $this->assertFalse($deserialized->isStageProvided());

        // Deserialization of a payload WITH the field → value taken from payload, presence true.
        $provided = (new DtoDeserializer())->deserialize(
            request: Request::create(
                uri: '/',
                method: 'POST',
                parameters: [],
                cookies: [],
                files: [],
                server: ['CONTENT_TYPE' => 'application/json'],
                content: (string)json_encode(['itemIds' => [1], 'stage' => 'beta']),
            ),
            dtoClass: $cls,
        );
        $this->assertSame($enum::BETA, $provided->getStage());
        $this->assertTrue($provided->isStageProvided());
    }

    public function testDeserializeCollectionParsesTopLevelJsonArrayBody(): void
    {
        // A bulk endpoint whose requestBody schema is `type: array` sends a top-level JSON array
        // (`[{...}, {...}]`). deserializeCollection() turns it into a list of item DTOs.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Bulk', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Item' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenBulk');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $itemClass */
        $itemClass = '\GenBulk\Item';
        $deserializer = new DtoDeserializer();

        // Happy path: top-level array of objects → list of DTOs.
        /** @var array<int, object{getId: callable}> $items */
        $items = $deserializer->deserializeCollection(
            request: $this->jsonPostRequest('[{"id":1},{"id":2},{"id":3}]'),
            itemType: $itemClass,
        );
        $this->assertCount(3, $items);
        $this->assertSame([1, 2, 3], array_map(static fn(object $i): int => $i->getId(), $items));

        // Empty array → empty list.
        $this->assertSame([], $deserializer->deserializeCollection($this->jsonPostRequest('[]'), $itemClass));
    }

    /**
     * A collection body that cannot be a JSON array says which of the two things went wrong.
     *
     * `deserializeCollection()` reads the WHOLE body as one document, so it has its own two entry
     * checks rather than reusing the per-property ones: the media type must be JSON, and the text
     * must parse. Both were unexecuted by this suite — the happy path above was the only caller —
     * which left the two sentences a reader sees when a bulk endpoint is called wrongly unpinned.
     */
    public function testDeserializeCollectionRejectsANonJsonOrUnparsableBody(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Item' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'integer']],
                ],
            ]],
        ];
        $itemClass = $this->generateFromInlineSpec($spec, 'GenBulkErrors', 'Item');
        $deserializer = new DtoDeserializer();

        $textRequest = Request::create(
            uri: '/bulk',
            method: 'POST',
            parameters: [],
            cookies: [],
            files: [],
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: '[{"id":1}]',
        );

        try {
            $deserializer->deserializeCollection($textRequest, $itemClass);
            $this->fail('a text/plain body should not be read as a collection');
        } catch (RuntimeException $e) {
            $this->assertSame('Collection body must be application/json.', $e->getMessage());
        }

        try {
            $deserializer->deserializeCollection($this->jsonPostRequest('[{'), $itemClass);
            $this->fail('an unparsable body should not be read as a collection');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Json is not valid:', $e->getMessage());
        }
    }

    /**
     * An uploaded file is not shadowed by a query string of the same name.
     *
     * The waterfall read query before files, so `POST /upload?avatar=ignored` with `avatar` also in the
     * multipart body handed a `string` to a property typed `UploadedFile` and died with
     * `expects UploadedFile, got string` — for a request the document describes exactly. Files come
     * first now, and only for files: a query value still beats a form field, because for a scalar the
     * document cannot say which was meant, while a query string is never an upload.
     *
     * The swap had to be made TWICE — the resolver and the inlined fast path both walk the waterfall —
     * and the measurement did not move until the second one was done.
     */
    public function testAnUploadedFileWinsOverAQueryStringOfTheSameName(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/upload' => ['post' => [
                'operationId' => 'up',
                'requestBody' => ['required' => true, 'content' => ['multipart/form-data' => ['schema' => [
                    'type' => 'object',
                    'required' => ['avatar'],
                    'properties' => ['avatar' => ['type' => 'string', 'format' => 'binary']],
                ]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'UploadWinsNs', 'UploadPostRequest');

        $file = tempnam(sys_get_temp_dir(), 'up');
        $this->assertIsString($file);
        file_put_contents($file, 'PNGDATA');

        foreach (['/upload', '/upload?avatar=ignored'] as $uri) {
            $request = Request::create(
                uri: $uri,
                method: 'POST',
                files: ['avatar' => new UploadedFile($file, 'a.png', 'image/png', null, true)],
                server: ['CONTENT_TYPE' => 'multipart/form-data'],
            );

            $dto = (new DtoDeserializer())->deserialize($request, $fqcn);
            $this->assertInstanceOf(UploadedFile::class, $dto->getAvatar(), $uri);
        }
    }

    /**
     * A JSON body is read whatever structured-suffix media type carries it.
     *
     * The gate was `str_contains($contentType, 'application/json')`, so `application/merge-patch+json`
     * — what a PATCH endpoint sends under RFC 7396 — read as "not JSON": the body was never decoded and
     * every required property came back missing. `application/hal+json` and any `application/vnd.*+json`
     * behaved the same. Measured before the fix on all four.
     */
    public function testAJsonBodyIsReadUnderAnyStructuredSuffixMediaType(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => ['name' => ['type' => 'string']],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'JsonSuffixNs', 'Probe');

        foreach ([
            'application/json',
            'application/merge-patch+json',
            'application/hal+json',
            'application/vnd.acme.v1+json',
            'application/json; charset=utf-8',
        ] as $mediaType) {
            $request = Request::create(
                uri: '/',
                method: 'POST',
                server: ['CONTENT_TYPE' => $mediaType],
                content: '{"name":"Alice"}',
            );

            $dto = (new DtoDeserializer())->deserialize($request, $fqcn);
            $this->assertSame('Alice', $dto->getName(), $mediaType);
        }
    }

    /**
     * `toJson()` leaves slashes alone, so a URL survives the round trip readably — by EVERY route out.
     *
     * `json_encode()` escapes them by default — valid JSON, read back identically — but it made these
     * the places in the package that wrote `https:\/\/`, while `DtoValidator` and the generated
     * examples all pass `JSON_UNESCAPED_SLASHES`. The decoded value was never in question; the
     * emitted STRING was, and consistency decided it.
     *
     * Both routes are pinned here because they drifted apart once already: this test covered the
     * normalizer only, so the DTO's own `toJson()`/`__toString()` kept escaping and the same DTO
     * encoded to two different strings depending on which one the caller reached for.
     */
    public function testToJsonLeavesSlashesUnescaped(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'required' => ['url'],
                    'properties' => ['url' => ['type' => 'string']],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'JsonSlashNs', 'Probe');

        $dto = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"url":"https://example.com/a/b"}'),
            dtoClass: $fqcn,
        );
        $normalizer = new DtoNormalizer();

        $this->assertSame('{"url":"https://example.com/a/b"}', $normalizer->toJson($dto));
        $this->assertSame(
            expected: '{"url":"https://example.com/a/b"}',
            actual: $normalizer->validateAndNormalizeToJson($dto),
            message: 'the validating twin encodes the same way',
        );
        $this->assertSame(
            expected: '{"url":"https://example.com/a/b"}',
            actual: $dto->toJson(),
            message: 'and so does the DTO asked directly',
        );
        $this->assertSame(
            expected: '{"url":"https://example.com/a/b"}',
            actual: (string)$dto,
            message: 'and its string cast',
        );
    }

    /**
     * An empty DTO encodes as `{}` by EVERY route out, because `type: object` says so.
     *
     * `toArray()` returns the honest PHP view — the empty array — and `json_encode()` writes that as
     * `[]`, an array where the schema promised an object. The emitted `jsonSerialize()` casts that
     * case; `DtoNormalizer` did not, so a DTO whose every property was optional and absent went out
     * as `{}` from `$dto->toJson()` and as `[]` from the normalizer — and the normalizer is the
     * documented path for a response body. Both are pinned here so neither can drift alone.
     *
     * `toArray()` itself is NOT part of this: it stays an array, and an empty one is `[]`.
     */
    public function testAnEmptyDtoEncodesAsAnObjectByEveryRoute(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Patch' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string']],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'EmptyObjectNs', 'Patch');

        /** @var GeneratedDtoInterface $dto */
        $dto = new $fqcn();
        $normalizer = new DtoNormalizer();

        $this->assertSame('{}', $dto->toJson(), 'the DTO asked directly');
        $this->assertSame('{}', (string)$dto, 'its string cast');
        $this->assertSame('{}', json_encode($dto), 'json_encode via jsonSerialize()');
        $this->assertSame('{}', $normalizer->toJson($dto), 'the normalizer');
        $this->assertSame(
            expected: '{}',
            actual: $normalizer->validateAndNormalizeToJson($dto),
            message: 'and the validating twin',
        );

        $this->assertSame([], $dto->toArray(), 'the ARRAY view stays an array');
        $this->assertSame([], $normalizer->toArray($dto), 'through the normalizer too');
    }

    /**
     * One prefix per message from a collection, however deep the violation sits.
     *
     * A review suspected a double prefix: `deserializeCollection()` prepends `Element %d:` to whatever
     * the item's own deserialization reported, and a nested collection could already carry one of its
     * own. Measured — it cannot: the inner path is a DOTTED path, not another prefix, so the sentence
     * reads `Element 0: param "0.rows.1.code" …` once. Pinned so a future change to either half is
     * visible instead of producing `Element 0: Element 1: …`.
     */
    public function testACollectionErrorCarriesOnePrefixHoweverDeepTheViolation(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Inner' => [
                    'type' => 'object',
                    'required' => ['code'],
                    'properties' => ['code' => ['type' => 'string', 'minLength' => 3]],
                ],
                'Item' => [
                    'type' => 'object',
                    'required' => ['inner'],
                    'properties' => [
                        'inner' => ['$ref' => '#/components/schemas/Inner'],
                        'rows' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Inner']],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'CollectionPrefixNs', 'Item');
        $deserializer = new DtoDeserializer();

        foreach ([
            'in the item itself' => '[{"inner":{"code":"abc"}},{"inner":{"code":"x"}}]',
            'in a nested list' => '[{"inner":{"code":"abc"},"rows":[{"code":"abc"},{"code":"x"}]}]',
        ] as $case => $json) {
            $message = null;
            try {
                $deserializer->deserializeCollection($this->jsonPostRequest($json), $fqcn);
            } catch (RuntimeException $exception) {
                $message = $exception->getMessage();
            }

            $this->assertNotNull($message, $case . ': the violation must be reported');
            $this->assertSame(
                expected: 1,
                actual: preg_match_all('/Element \d+:/', $message),
                message: $case . ': one prefix, got ' . $message,
            );
        }
    }

    public function testDeserializeCollectionOfScalars(): void
    {
        // requestBody: {type: array, items: {type: <scalar>}} → top-level array of scalars.
        $deserializer = new DtoDeserializer();

        $this->assertSame(
            expected: [1, 2, 3],
            actual: $deserializer->deserializeCollection($this->jsonPostRequest('[1,2,3]'), 'int'),
        );
        $this->assertSame(
            expected: [1.5, 2.5],
            actual: $deserializer->deserializeCollection($this->jsonPostRequest('[1.5,2.5]'), 'float'),
        );
        $this->assertSame(
            expected: ['test1', 'test2'],
            actual: $deserializer->deserializeCollection($this->jsonPostRequest('["test1","test2"]'), 'string'),
        );
        $this->assertSame(
            expected: [true, false, true],
            actual: $deserializer->deserializeCollection($this->jsonPostRequest('[true,false,true]'), 'bool'),
        );

        // A wrong-typed element is reported with its index.
        try {
            $deserializer->deserializeCollection($this->jsonPostRequest('[1,"x",3]'), 'int');
            $this->fail('Expected a type error for the non-int element.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Element 1', $e->getMessage());
            $this->assertStringContainsString('expects int', $e->getMessage());
        }
    }

    public function testDeserializeCollectionOfEnums(): void
    {
        // requestBody: {type: array, items: {$ref: SomeEnum}} → top-level array of enum values.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Bulk enum', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'StageEnum' => [
                        'type' => 'string',
                        'enum' => ['early', 'late'],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenBulkEnum');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string $enumClass */
        $enumClass = '\GenBulkEnum\StageEnum';
        $deserializer = new DtoDeserializer();

        /** @var array<int, UnitEnum> $enums */
        $enums = $deserializer->deserializeCollection(
            request: $this->jsonPostRequest('["early","late","early"]'),
            itemType: $enumClass,
        );
        $this->assertCount(3, $enums);
        $this->assertSame(
            expected: [$enumClass::EARLY, $enumClass::LATE, $enumClass::EARLY],
            actual: $enums,
        );

        // An unknown enum value is reported with its index.
        try {
            $deserializer->deserializeCollection($this->jsonPostRequest('["early","WRONG"]'), $enumClass);
            $this->fail('Expected an enum error for the unknown value.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Element 1', $e->getMessage());
            $this->assertStringContainsString('must be one of: "early", "late".', $e->getMessage());
        }
    }

    public function testDeserializeCollectionOfDiscriminatedMixedObjects(): void
    {
        // A heterogeneous collection — requestBody: {type: array, items: {$ref: Pet}} where Pet
        // carries a discriminator. Each element resolves to its concrete subtype by the
        // discriminator property; you pass the BASE class, not a list of candidate classes.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Bulk mixed', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Pet' => [
                        'type' => 'object',
                        'required' => ['petType'],
                        'properties' => ['petType' => ['type' => 'string']],
                        'discriminator' => [
                            'propertyName' => 'petType',
                            'mapping' => [
                                'dog' => '#/components/schemas/Dog',
                                'cat' => '#/components/schemas/Cat',
                            ],
                        ],
                    ],
                    'Dog' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Pet'],
                            ['type' => 'object', 'required' => ['bark'], 'properties' => ['bark' => ['type' => 'string']]],
                        ],
                    ],
                    'Cat' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Pet'],
                            ['type' => 'object', 'required' => ['meow'], 'properties' => ['meow' => ['type' => 'string']]],
                        ],
                    ],
                ],
            ],
        ];
        $namespace = 'GenBulkMixed';
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, $namespace);

        // Autoload by class name so parent classes load before their subtypes (require-order safe).
        spl_autoload_register(function (string $class) use ($namespace): void {
            if (!str_starts_with($class, $namespace . '\\')) {
                return;
            }
            $file = $this->outputDirectory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });

        /** @var class-string<GeneratedDtoInterface> $baseClass */
        $baseClass = '\\' . $namespace . '\Pet';

        $pets = (new DtoDeserializer())->deserializeCollection(
            request: $this->jsonPostRequest('[{"petType":"dog","bark":"woof"},{"petType":"cat","meow":"mew"}]'),
            itemType: $baseClass,
        );

        $this->assertCount(2, $pets);
        $this->assertInstanceOf('\\' . $namespace . '\Dog', $pets[0]);
        $this->assertInstanceOf('\\' . $namespace . '\Cat', $pets[1]);
    }

    public function testDeserializeCollectionValidatesEachElement(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Bulk', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Item' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenBulkBad');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $itemClass */
        $itemClass = '\GenBulkBad\Item';
        $deserializer = new DtoDeserializer();

        // An element missing a required field is reported with its index.
        try {
            $deserializer->deserializeCollection($this->jsonPostRequest('[{"id":1},{}]'), $itemClass);
            $this->fail('Expected a validation error for the invalid element.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Element 1', $e->getMessage());
        }

        // An object root (not an array) is rejected by the collection path.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('JSON body must be an array');
        $deserializer->deserializeCollection($this->jsonPostRequest('{"id":1}'), $itemClass);
    }

    public function testDeserializeValueCastsScalarsAndDateTimes(): void
    {
        // deserializeValue() is the per-element cast on its own: no Request, no JSON body,
        // just one already-decoded value.
        $deserializer = new DtoDeserializer();

        $this->assertSame(1, $deserializer->deserializeValue(1, 'int'));
        // JSON Schema 2020-12 §6.1.1: a number with a zero fractional part IS an integer.
        $this->assertSame(42, $deserializer->deserializeValue(42.0, 'int'));
        $this->assertSame(1.5, $deserializer->deserializeValue(1.5, 'float'));
        $this->assertSame('test', $deserializer->deserializeValue('test', 'string'));
        $this->assertTrue($deserializer->deserializeValue(true, 'bool'));
        $this->assertSame('anything', $deserializer->deserializeValue('anything', 'mixed'));

        // `array` in this position means a MAP (a list of maps is array<array<string, V>>), so it
        // takes the stdClass a JSON object decodes to — and refuses a JSON array, exactly like
        // `type: object` does anywhere else.
        $this->assertSame(['a' => 1], $deserializer->deserializeValue(json_decode('{"a":1}', false), 'array'));
        try {
            $deserializer->deserializeValue(json_decode('[1,2]', false), 'array');
            $this->fail('Expected a JSON array to be refused where an object is expected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('expects object, got array', $e->getMessage());
        }

        $date = $deserializer->deserializeValue('2026-03-10T12:00:00+00:00', DateTimeImmutable::class);
        $this->assertInstanceOf(DateTimeImmutable::class, $date);
        $this->assertSame('2026-03-10T12:00:00+00:00', $date->format('c'));

        // The mirror case: a wrong-typed value is rejected, so the cast is not a no-op.
        try {
            $deserializer->deserializeValue('x', 'int');
            $this->fail('Expected a type error for the non-int value.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('param "value"', $e->getMessage());
            $this->assertStringContainsString('expects int', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('expects a valid date-time');
        $deserializer->deserializeValue('10.03.2026', DateTimeImmutable::class);
    }

    public function testDeserializeValueHonoursNullableAndTemporalFormat(): void
    {
        // A DTO property infers both facts from its own items schema. A bare $type has no owning
        // property to infer from, so they are parameters — without them a `format: date` element
        // and a nullable element are undeserializable, which is what these two used to be.
        $deserializer = new DtoDeserializer();

        $date = $deserializer->deserializeValue('2026-03-10', DateTimeImmutable::class, 'value', false, 'Y-m-d');
        $this->assertInstanceOf(DateTimeImmutable::class, $date);
        $this->assertSame('2026-03-10', $date->format('Y-m-d'));

        $this->assertNull($deserializer->deserializeValue(null, 'int', 'value', true));
        $this->assertNull($deserializer->deserializeValue(null, DateTimeImmutable::class, 'value', true));

        // Both are opt-in: the defaults keep rejecting, so nothing loosened for existing callers.
        try {
            $deserializer->deserializeValue('2026-03-10', DateTimeImmutable::class);
            $this->fail('Expected a date-only string to be refused without a temporal format.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('expects a valid date-time', $e->getMessage());
        }

        try {
            $deserializer->deserializeValue(null, 'int');
            $this->fail('Expected null to be refused without $nullable.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('expects int, got null', $e->getMessage());
        }

        // 'Y-m-d' narrows the cast, it does not disable it: a malformed date still fails, and the
        // message names the narrowed format rather than the date-time one.
        try {
            $deserializer->deserializeValue('2026-13-99', DateTimeImmutable::class, 'value', false, 'Y-m-d');
            $this->fail('Expected an invalid date to be refused under Y-m-d.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('expects a date in Y-m-d format', $e->getMessage());
        }
    }

    public function testDeserializeCollectionHonoursNullableAndTemporalFormat(): void
    {
        // The same two holes existed on the collection path since it was written — deserializeValue()
        // inherited them rather than introduced them, so both entry points carry the fix.
        $deserializer = new DtoDeserializer();

        $dates = $deserializer->deserializeCollection(
            request: $this->jsonPostRequest('["2026-03-10","2026-03-11"]'),
            itemType: DateTimeImmutable::class,
            itemsNullable: false,
            itemTemporalFormat: 'Y-m-d',
        );
        $this->assertCount(2, $dates);
        $this->assertSame(
            expected: ['2026-03-10', '2026-03-11'],
            actual: array_map(static fn(DateTimeImmutable $d): string => $d->format('Y-m-d'), $dates),
        );

        $this->assertSame(
            expected: [1, null, 3],
            actual: $deserializer->deserializeCollection($this->jsonPostRequest('[1,null,3]'), 'int', true),
        );

        // Defaults unchanged: a null element without itemsNullable still fails, still by index.
        try {
            $deserializer->deserializeCollection($this->jsonPostRequest('[1,null,3]'), 'int');
            $this->fail('Expected a null element to be refused without $itemsNullable.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Element 1', $e->getMessage());
        }

        $this->assertSame(
            expected: [1, 2, 3],
            actual: $deserializer->deserializeCollection($this->jsonPostRequest('[1,2,3]'), 'int'),
        );
    }

    public function testDeserializeValueKeepsObjectAndArrayApartUnderAssocInput(): void
    {
        // The docblock promises a value from json_decode($json, false), but a plain assoc array is
        // accepted too (a DTO from an assoc payload is asserted elsewhere in this file). What that
        // tolerance costs is the point of this test, and it is NOT a weakened `type: object`: the
        // check reads array_is_list() plus whether the value arrived as a JSON object, so under
        // assoc input it errs toward REFUSING. Nothing shaped like an array is silently accepted.
        //
        // The price is paid in the other direction, on one exotic-but-legal document: an object
        // whose keys are sequential integers decodes assoc to a list and is refused, while the same
        // document decoded to stdClass is accepted. Pinned here so the asymmetry is a visible
        // choice — six months from now someone passes `true` to json_decode and this says what
        // changes.
        $deserializer = new DtoDeserializer();

        // Objects pass either way.
        $this->assertSame(['a' => 1], $deserializer->deserializeValue(json_decode('{"a":1}', false), 'array'));
        $this->assertSame(['a' => 1], $deserializer->deserializeValue(['a' => 1], 'array'));

        // Arrays are refused either way — the object-vs-array line holds under assoc input.
        foreach ([json_decode('[1,2]', false), [1, 2]] as $arrayShaped) {
            try {
                $deserializer->deserializeValue($arrayShaped, 'array');
                $this->fail('Expected an array-shaped value to be refused where an object is expected.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('expects object, got array', $e->getMessage());
            }
        }

        // The asymmetry: {"0":1,"1":2} is an OBJECT, and only the stdClass decoding survives as one.
        $this->assertSame([1, 2], $deserializer->deserializeValue(json_decode('{"0":1,"1":2}', false), 'array'));
        try {
            $deserializer->deserializeValue(json_decode('{"0":1,"1":2}', true), 'array');
            $this->fail('Expected an integer-keyed object decoded assoc to be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('expects object, got array', $e->getMessage());
        }

        // An empty object is left alone in both decodings — a pre-decoded body reports `{}` as [].
        $this->assertSame([], $deserializer->deserializeValue(json_decode('{}', false), 'array'));
        $this->assertSame([], $deserializer->deserializeValue([], 'array'));
    }

    public function testContractAndServiceDeclareTheSameSignatures(): void
    {
        // 2.13.0 put the two items-schema arguments on the CONTRACT rather than on the service
        // alone. That is a breaking change for implementors — and the reason to pay it is that a
        // contract without them cannot state the null honestly: an implementation may not widen a
        // return type the interface narrows, so the flag-aware return only works if the flag is
        // part of the declaration. This test is the guard: interface and service must not drift.
        $this->assertInstanceOf(DtoDeserializerInterface::class, new DtoDeserializer());

        $signature = static function (string $class, string $method): array {
            return array_map(
                callback: static fn(ReflectionParameter $p): string => $p->getName(),
                array: (new ReflectionMethod($class, $method))->getParameters(),
            );
        };

        foreach (
            [
                'deserializeValue' => ['data', 'type', 'path', 'nullable', 'temporalFormat'],
                'deserializeCollection' => ['request', 'itemType', 'itemsNullable', 'itemTemporalFormat'],
            ] as $method => $expected
        ) {
            $this->assertSame($expected, $signature(DtoDeserializerInterface::class, $method));
            $this->assertSame($expected, $signature(DtoDeserializer::class, $method));
        }

        // Everything past the pre-2.13.0 arity stays optional, so no existing CALL site has to change
        // — only implementors of the interface do.
        foreach (['deserializeValue' => 3, 'deserializeCollection' => 2] as $method => $requiredBefore) {
            foreach ((new ReflectionMethod(DtoDeserializerInterface::class, $method))->getParameters() as $parameter) {
                if ($parameter->getPosition() < $requiredBefore) {
                    continue;
                }
                $this->assertTrue(
                    condition: $parameter->isOptional(),
                    message: sprintf('DtoDeserializerInterface::%s($%s) must stay optional.', $method, $parameter->getName()),
                );
            }
        }
    }

    public function testDeserializeValueCastsEnumMembers(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Value enum', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'StageEnum' => [
                        'type' => 'string',
                        'enum' => ['early', 'late'],
                    ],
                ],
            ],
        ];
        $this->generateFromInlineSpec($openApi, 'GenValueEnum', 'StageEnum');

        /** @var class-string $enumClass */
        $enumClass = '\GenValueEnum\StageEnum';
        $deserializer = new DtoDeserializer();

        $this->assertSame($enumClass::EARLY, $deserializer->deserializeValue('early', $enumClass));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be one of: "early", "late".');
        $deserializer->deserializeValue('WRONG', $enumClass);
    }

    public function testDeserializeValueBuildsADtoFromStdClassAndFromArray(): void
    {
        // json_decode($json, false) hands over a stdClass for an object — the shape the
        // docblock promises — while an assoc-decoded payload arrives as a plain array.
        // Both must land on the same DTO.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Value dto', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Item' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'tag' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
        $itemClass = $this->generateFromInlineSpec($openApi, 'GenValueDto', 'Item');
        $deserializer = new DtoDeserializer();

        $fromStdClass = $deserializer->deserializeValue(
            data: json_decode('{"id":1,"tag":"a"}', false),
            type: $itemClass,
        );
        $fromArray = $deserializer->deserializeValue(['id' => 1, 'tag' => 'a'], $itemClass);

        $this->assertInstanceOf($itemClass, $fromStdClass);
        $this->assertInstanceOf($itemClass, $fromArray);
        $this->assertSame($fromStdClass->toArray(), $fromArray->toArray());
        $this->assertSame(['id' => 1, 'tag' => 'a'], $fromStdClass->toArray());

        // A missing required property still fails — the element is validated, not just built.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "value".id is required');
        $deserializer->deserializeValue(json_decode('{"tag":"a"}', false), $itemClass);
    }

    public function testDeserializeValueResolvesTheDiscriminator(): void
    {
        // Same guarantee deserializeCollection() gives per element: you pass the BASE class
        // and the discriminator property picks the concrete subtype.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Value discriminator', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Pet' => [
                        'type' => 'object',
                        'required' => ['petType'],
                        'properties' => ['petType' => ['type' => 'string']],
                        'discriminator' => [
                            'propertyName' => 'petType',
                            'mapping' => [
                                'dog' => '#/components/schemas/Dog',
                                'cat' => '#/components/schemas/Cat',
                            ],
                        ],
                    ],
                    'Dog' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Pet'],
                            ['type' => 'object', 'required' => ['bark'], 'properties' => ['bark' => ['type' => 'string']]],
                        ],
                    ],
                    'Cat' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Pet'],
                            ['type' => 'object', 'required' => ['meow'], 'properties' => ['meow' => ['type' => 'string']]],
                        ],
                    ],
                ],
            ],
        ];
        $namespace = 'GenValueDiscriminated';
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, $namespace);

        // Autoload by class name so parent classes load before their subtypes (require-order safe).
        spl_autoload_register(function (string $class) use ($namespace): void {
            if (!str_starts_with($class, $namespace . '\\')) {
                return;
            }
            $file = $this->outputDirectory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });

        /** @var class-string<GeneratedDtoInterface> $baseClass */
        $baseClass = '\\' . $namespace . '\Pet';
        $deserializer = new DtoDeserializer();

        $this->assertInstanceOf(
            expected: '\\' . $namespace . '\Dog',
            actual: $deserializer->deserializeValue(json_decode('{"petType":"dog","bark":"woof"}', false), $baseClass),
        );
        $this->assertInstanceOf(
            expected: '\\' . $namespace . '\Cat',
            actual: $deserializer->deserializeValue(json_decode('{"petType":"cat","meow":"mew"}', false), $baseClass),
        );
    }

    public function testDeserializeValueNamesThePathInEveryError(): void
    {
        // $path is what a batch endpoint uses to say WHICH element went wrong; the default
        // keeps the message readable when there is no position to name.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Value path', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Item' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];
        $itemClass = $this->generateFromInlineSpec($openApi, 'GenValuePath', 'Item');
        $deserializer = new DtoDeserializer();

        try {
            $deserializer->deserializeValue(json_decode('{"id":"x"}', false), $itemClass, '3');
            $this->fail('Expected a type error for the non-int id.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('param "3".id', $e->getMessage());
        }

        try {
            $deserializer->deserializeValue(json_decode('{"id":"x"}', false), $itemClass);
            $this->fail('Expected a type error for the non-int id.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('param "value".id', $e->getMessage());
        }

        // A scalar names the value itself, not a property of it.
        try {
            $deserializer->deserializeValue('x', 'int', 'items.7');
            $this->fail('Expected a type error for the non-int element.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('param "items.7"', $e->getMessage());
        }
    }

    public function testDeserializeValueLetsABatchEndpointReportPerElementErrors(): void
    {
        // The reason the method exists. deserializeCollection() aggregates every element
        // error into one exception, so one bad element fails the whole body; a batch
        // endpoint loops instead and keeps the good elements.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Value batch', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Item' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];
        $itemClass = $this->generateFromInlineSpec($openApi, 'GenValueBatch', 'Item');
        $deserializer = new DtoDeserializer();

        /** @var array<int, mixed> $elements */
        $elements = json_decode('[{"id":1},{},{"id":3},{"id":"x"}]', false);

        $accepted = [];
        $rejected = [];
        foreach ($elements as $index => $element) {
            try {
                $accepted[$index] = $deserializer->deserializeValue($element, $itemClass, (string)$index);
            } catch (RuntimeException $e) {
                $rejected[$index] = $e->getMessage();
            }
        }

        $this->assertSame([0, 2], array_keys($accepted));
        $this->assertSame([1, 3], array_keys($rejected));
        $this->assertSame([1, 3], array_map(static fn(object $i): int => $i->getId(), array_values($accepted)));
        $this->assertStringContainsString('param "1".id is required', $rejected[1]);
        $this->assertStringContainsString('param "3".id', $rejected[3]);

        // The same body through deserializeCollection() fails as a whole — that is the
        // difference the method is there to remove.
        try {
            $deserializer->deserializeCollection(
                request: $this->jsonPostRequest('[{"id":1},{},{"id":3},{"id":"x"}]'),
                itemType: $itemClass,
            );
            $this->fail('Expected the collection path to fail on the invalid elements.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Element 1', $e->getMessage());
            $this->assertStringContainsString('Element 3', $e->getMessage());
        }
    }

    public function testDeserializeValueMatchesDeserializeCollectionElementForElement(): void
    {
        // Both entry points go through the same per-element cast, so a valid body must
        // produce the same DTOs either way.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Value parity', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Item' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'tag' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
        $itemClass = $this->generateFromInlineSpec($openApi, 'GenValueParity', 'Item');
        $deserializer = new DtoDeserializer();
        $body = '[{"id":1,"tag":"a"},{"id":2}]';

        $viaCollection = $deserializer->deserializeCollection($this->jsonPostRequest($body), $itemClass);

        /** @var array<int, mixed> $elements */
        $elements = json_decode($body, false);
        $viaValue = [];
        foreach ($elements as $index => $element) {
            $viaValue[] = $deserializer->deserializeValue($element, $itemClass, (string)$index);
        }

        $this->assertSame(
            expected: array_map(static fn(GeneratedDtoInterface $i): array => $i->toArray(), $viaCollection),
            actual: array_map(static fn(GeneratedDtoInterface $i): array => $i->toArray(), $viaValue),
        );
    }

    public function testDateTimeSubSecondPrecisionRoundTrips(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/datetime-precision.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenMoment');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenMoment\Moment';

        // Microseconds are preserved on output (not silently dropped by 'c').
        /** @var object{toArray: callable} $withMicros */
        $withMicros = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"at":"2026-01-01T12:00:00.123456+00:00"}'),
            dtoClass: $cls,
        );
        $this->assertSame('2026-01-01T12:00:00.123456+00:00', $withMicros->toArray()['at']);

        // Whole-second values keep the plain RFC 3339 ('c') form — no spurious fraction.
        /** @var object{toArray: callable} $wholeSecond */
        $wholeSecond = (new DtoDeserializer())->deserialize(
            request: $this->jsonPostRequest('{"at":"2026-01-01T12:00:00+00:00"}'),
            dtoClass: $cls,
        );
        $this->assertSame('2026-01-01T12:00:00+00:00', $wholeSecond->toArray()['at']);
    }

    public function testValidateAndNormalizeOmitsUnprovidedOptionalField(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/normalize-unprovided.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'GenNormUnprov');

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenNormUnprov\GenericResponse';

        // message is optional and not provided → must be omitted (not emitted as null),
        // matching the DTO's own inRequest-gated toArray().
        $dto = new $cls(true);
        $normalizer = new DtoNormalizer();

        $this->assertSame(['success' => true], $normalizer->validateAndNormalizeToArray($dto));
        $this->assertSame('{"success":true}', $normalizer->validateAndNormalizeToJson($dto));
    }

    public function testBinaryUploadFieldDropsStringTypeConstraintThroughGeneratedDto(): void
    {
        $spec = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/upload' => ['post' => [
                'operationId' => 'upload',
                'requestBody' => ['required' => true, 'content' => ['multipart/form-data' => ['schema' => [
                    'type' => 'object',
                    'required' => ['avatar'],
                    'properties' => ['avatar' => ['type' => 'string', 'format' => 'binary']],
                ]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $this->outputDirectory, 'GenBinary');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\GenBinary\UploadPostRequest';

        // A binary field is materialized as UploadedFile — the string type/format must NOT be
        // forwarded as a constraint, else the validator rejects the uploaded file at deserialization.
        $avatarConstraints = $cls::getConstraints()['avatar'] ?? [];
        $this->assertArrayNotHasKey('type', $avatarConstraints);
        $this->assertArrayNotHasKey('format', $avatarConstraints);

        // And the upload actually deserializes: the file passes through, no "must be of type string".
        $tmp = tempnam(sys_get_temp_dir(), 'dto_bin_');
        $this->assertNotFalse($tmp);
        try {
            $file = new UploadedFile($tmp, 'avatar.png', 'image/png', null, true);
            $request = new Request([], [], [], [], ['avatar' => $file]);
            $dto = (new DtoDeserializer())->deserialize($request, $cls);
            $this->assertInstanceOf(UploadedFile::class, $dto->getAvatar());
        } finally {
            @unlink($tmp);
        }
    }

    public function testChildClassSerializationMergesParentFields(): void
    {
        // A child (allOf/extends) must serialize parent fields too: toArray()/jsonSerialize()/
        // getNormalizationMap() merge parent:: (parent props are private, only the parent's own
        // methods read them). Otherwise update endpoints drop all base fields from the response.
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Box' => [
                    'type' => 'object',
                    'required' => ['id', 'name'],
                    'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
                ],
                'BoxWithLabels' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/Box'],
                        [
                            'type' => 'object',
                            'required' => ['labels'],
                            'properties' => ['labels' => ['type' => 'array', 'items' => ['type' => 'string']]],
                        ],
                    ],
                ],
            ]],
        ];

        (new GenerateDtoCommand())->generateFromArray($spec, $this->outputDirectory, 'MergeNs');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        /** @var class-string<GeneratedDtoInterface> $cls */
        $cls = '\MergeNs\BoxWithLabels';

        $this->assertSame(['id', 'name', 'labels'], array_keys($cls::getNormalizationMap()));

        $dto = new $cls(id: 7, name: 'alpha', labels: ['a', 'b']);

        $this->assertSame(['id' => 7, 'name' => 'alpha', 'labels' => ['a', 'b']], $dto->toArray());
        $this->assertSame(['id' => 7, 'name' => 'alpha', 'labels' => ['a', 'b']], $dto->jsonSerialize());
        $this->assertSame(
            expected: ['id' => 7, 'name' => 'alpha', 'labels' => ['a', 'b']],
            actual: (new DtoNormalizer())->toArray($dto),
        );
    }

    /**
     * A discriminator variant written as `allOf: [$ref base, $ref mixin]` must extend the
     * base at runtime, so a property typed as the base accepts the variant and the
     * deserializer's is_a() check passes. Before the fix the variant was a standalone class
     * (is_a === false) and deserialization into a base-typed property threw a TypeError.
     */
    public function testDiscriminatorAllOfMixinVariantExtendsBaseAndDeserializes(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/discriminator-allof-multiref.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'DiscMixinNs');
        // Load the base before the variants that extend it (glob is alphabetical, so a
        // variant would otherwise be required before its parent class exists).
        require $this->outputDirectory . '/ShapeView.php';
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            if (basename($file) === 'ShapeView.php') {
                continue;
            }
            require $file;
        }

        $base = '\DiscMixinNs\ShapeView';
        $variant = '\DiscMixinNs\CircleView';

        // Core regression: the runtime inheritance link exists.
        $this->assertTrue(is_a($variant, $base, true));

        // A request whose base-typed `shape` carries a variant payload resolves to the
        // concrete variant instance (the discriminator maps `circle` → CircleView).
        $body = (string)json_encode(['shape' => ['shapeType' => 'circle', 'label' => 'Berlin']]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        /** @var class-string<GeneratedDtoInterface> $container */
        $container = '\DiscMixinNs\ShapeContainer';
        $dto = (new DtoDeserializer())->deserialize($request, $container);

        $shape = $dto->getShape();
        $this->assertInstanceOf(ltrim($variant, '\\'), $shape);
        $this->assertInstanceOf(ltrim($base, '\\'), $shape);
        $this->assertSame('Berlin', $shape->getLabel());
        // toArray merges the inherited discriminator property with the variant's own field.
        $array = $shape->toArray();
        $this->assertSame(['shapeType', 'label'], array_keys($array));
        $this->assertSame('Berlin', $array['label']);
        $this->assertInstanceOf(BackedEnum::class, $array['shapeType']);
        $this->assertSame('circle', $array['shapeType']->value);
    }

    /**
     * A three-level allOf inheritance chain where the intermediate parent is itself an allOf
     * composition. The leaf must inherit the full ancestor constructor (root + mid properties)
     * and chain parent::__construct upward. Before getParentProperties resolved allOf
     * recursively, the intermediate's properties read as empty, so the leaf dropped the
     * grandparent's arguments and omitted the parent constructor call (fatal at instantiation).
     */
    public function testDiscriminatorAllOfDeepChainInheritsWholeAncestry(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/discriminator-allof-deep-chain.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'DeepChainNs');
        // Load ancestors before descendants (glob is alphabetical).
        require $this->outputDirectory . '/RootBase.php';
        require $this->outputDirectory . '/MidLevel.php';
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            if (in_array(basename($file), ['RootBase.php', 'MidLevel.php'], true)) {
                continue;
            }
            require $file;
        }

        $root = 'DeepChainNs\RootBase';
        $mid = 'DeepChainNs\MidLevel';
        $leaf = 'DeepChainNs\LeafLevel';

        // Transitive inheritance link across all three levels.
        $this->assertTrue(is_a($mid, $root, true));
        $this->assertTrue(is_a($leaf, $mid, true));
        $this->assertTrue(is_a($leaf, $root, true));

        // The leaf constructor must accept every ancestor property, not just its own.
        $params = (new ReflectionMethod($leaf, '__construct'))->getParameters();
        $names = array_map(static fn($p): string => $p->getName(), $params);
        $this->assertSame(['kind', 'midField', 'leafField'], $names);

        // Instantiating the leaf runs the full parent::__construct chain and normalizes every level.
        $enumClass = (new ReflectionMethod($mid, '__construct'))->getParameters()[0]->getType();
        $this->assertNotNull($enumClass);
        $enumFqcn = (string)$enumClass;
        $leafInstance = new $leaf($enumFqcn::from('leaf'), 'mid-value', 42);
        $this->assertInstanceOf($root, $leafInstance);
        $this->assertSame(
            expected: ['midField' => 'mid-value', 'leafField' => 42],
            actual: array_intersect_key($leafInstance->toArray(), ['midField' => 1, 'leafField' => 1]),
        );
        $this->assertArrayHasKey('kind', $leafInstance->toArray());
    }

    /**
     * Loads every generated class/interface in $this->outputDirectory under a temporary
     * autoloader so require-order (interface extends chains) does not matter.
     */
    private function autoloadGenerated(string $namespace): callable
    {
        $dir = $this->outputDirectory;
        $loader = static function (string $class) use ($dir, $namespace): void {
            if (!str_starts_with($class, $namespace . '\\')) {
                return;
            }
            $short = substr($class, strrpos($class, '\\') + 1);
            $file = $dir . '/' . $short . '.php';
            if (is_file($file)) {
                require $file;
            }
        };
        spl_autoload_register($loader);

        return $loader;
    }

    /**
     * Gap A — a union branch that is a $ref to another union. LeafB is a member of InnerUnion,
     * and InnerUnion is a branch of OuterUnion, so LeafB must also satisfy OuterUnion. This
     * requires the InnerUnion interface to extend the OuterUnion interface.
     */
    public function testNestedUnionViaRefLinksInnerMembersToOuterUnion(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nested-union.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'NestedUnionRefNs');
        $loader = $this->autoloadGenerated('NestedUnionRefNs');

        try {
            $this->assertTrue(is_a('NestedUnionRefNs\LeafA', 'NestedUnionRefNs\OuterUnion', true));
            $this->assertTrue(is_a('NestedUnionRefNs\LeafB', 'NestedUnionRefNs\InnerUnion', true));
            // The nested link: an InnerUnion member must also be an OuterUnion member.
            $this->assertTrue(is_a('NestedUnionRefNs\LeafB', 'NestedUnionRefNs\OuterUnion', true));
            $this->assertTrue(is_a('NestedUnionRefNs\LeafC', 'NestedUnionRefNs\OuterUnion', true));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /**
     * Gap B — an anyOf with an inline oneOf branch. The inline union's members (LeafB, LeafC)
     * should be recognised as members of the outer MixedUnion.
     */
    public function testAnyOfWithInlineOneOfBranchLinksMembers(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nested-union.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'NestedUnionInlineNs');
        $loader = $this->autoloadGenerated('NestedUnionInlineNs');

        try {
            $this->assertTrue(is_a('NestedUnionInlineNs\LeafA', 'NestedUnionInlineNs\MixedUnion', true));
            $this->assertTrue(is_a('NestedUnionInlineNs\LeafB', 'NestedUnionInlineNs\MixedUnion', true));
            $this->assertTrue(is_a('NestedUnionInlineNs\LeafC', 'NestedUnionInlineNs\MixedUnion', true));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /**
     * Gap C — a property whose schema wraps a oneOf inside allOf. The field must be typed as the
     * union (a member of it accepts LeafA/LeafB), not materialised as an empty object DTO.
     */
    public function testOneOfInsideAllOfPropertyIsTypedAsUnionNotEmptyObject(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nested-union.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'NestedUnionAllOfNs');
        $loader = $this->autoloadGenerated('NestedUnionAllOfNs');

        try {
            // The property must be typed as the union (LeafA|LeafB), not collapsed into a
            // standalone empty object DTO.
            $this->assertFileDoesNotExist($this->outputDirectory . '/UnionHolderField.php');

            $fieldParam = (new ReflectionMethod('NestedUnionAllOfNs\UnionHolder', '__construct'))
                ->getParameters()[0];
            $type = (string)$fieldParam->getType();
            $this->assertStringContainsString('LeafA', $type);
            $this->assertStringContainsString('LeafB', $type);
            $this->assertStringNotContainsString('UnionHolderField', $type);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /**
     * A self-referential schema (a tree node whose properties point back at its own type, directly
     * and through an array) must generate a single class that types those properties as itself —
     * and the generator must terminate rather than recurse forever.
     */
    public function testSelfReferentialSchemaGeneratesRecursiveType(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/self-referential.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'SelfRefNs');
        $loader = $this->autoloadGenerated('SelfRefNs');

        try {
            $node = 'SelfRefNs\TreeNode';
            $params = [];
            foreach ((new ReflectionMethod($node, '__construct'))->getParameters() as $param) {
                $params[$param->getName()] = (string)$param->getType();
            }

            // The self-referencing property is typed as the node itself; the array of children
            // is typed as array with a TreeNode item docblock.
            $this->assertStringContainsString('TreeNode', $params['parent']);
            $this->assertArrayHasKey('children', $params);

            // The recursive structure actually instantiates: a parent holding a child of its own type.
            $child = new $node('leaf');
            $root = new $node('root', $child, [$child]);
            $this->assertInstanceOf($node, $root->getParent());
            $this->assertSame('root', $root->getValue());
            $this->assertSame($child, $root->getChildren()[0]);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /**
     * A discriminator declared on a `oneOf` base (the composition pattern, as opposed to the allOf
     * inheritance pattern). The base must carry the discriminator mapping and its members must be
     * subtypes of it, so a property typed as the base deserializes to the concrete variant selected
     * by the discriminator value.
     */
    public function testOneOfBasedDiscriminatorResolvesSubtype(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/oneof-discriminator.yaml');
        (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory, 'OneOfDiscNs');
        // Load the base before its members (glob is alphabetical).
        require $this->outputDirectory . '/PetBase.php';
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            if (basename($file) === 'PetBase.php') {
                continue;
            }
            require $file;
        }

        $base = 'OneOfDiscNs\PetBase';
        $dog = 'OneOfDiscNs\DogPet';

        // Members are subtypes of the base, and the base exposes the discriminator mapping.
        $this->assertTrue(is_a($dog, $base, true));
        $this->assertTrue(method_exists($base, 'getDiscriminatorMapping'));
        $this->assertSame(
            expected: ['dog' => 'OneOfDiscNs\DogPet', 'cat' => 'OneOfDiscNs\CatPet'],
            actual: $base::getDiscriminatorMapping(),
        );

        // A base-typed property deserializes to the concrete variant chosen by the discriminator.
        $body = (string)json_encode(['pet' => ['petType' => 'dog', 'bark' => 'woof']]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        /** @var class-string<GeneratedDtoInterface> $owner */
        $owner = 'OneOfDiscNs\PetOwner';
        $dto = (new DtoDeserializer())->deserialize($request, $owner);

        $pet = $dto->getPet();
        $this->assertInstanceOf($dog, $pet);
        $this->assertSame('woof', $pet->getBark());
    }

    /**
     * The discriminator base can also be an `anyOf` (not only `oneOf`). Same abstract-base
     * treatment: members extend it and resolve through the discriminator mapping.
     */
    public function testAnyOfBasedDiscriminatorResolvesSubtype(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'ShapeUnion' => [
                    'anyOf' => [
                        ['$ref' => '#/components/schemas/CircleVariant'],
                        ['$ref' => '#/components/schemas/SquareVariant'],
                    ],
                    'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => [
                            'circle' => '#/components/schemas/CircleVariant',
                            'square' => '#/components/schemas/SquareVariant',
                        ],
                    ],
                ],
                'CircleVariant' => [
                    'type' => 'object',
                    'required' => ['kind', 'radius'],
                    'properties' => ['kind' => ['type' => 'string'], 'radius' => ['type' => 'integer']],
                ],
                'SquareVariant' => [
                    'type' => 'object',
                    'required' => ['kind', 'side'],
                    'properties' => ['kind' => ['type' => 'string'], 'side' => ['type' => 'integer']],
                ],
                'ShapeHolder' => [
                    'type' => 'object',
                    'required' => ['shape'],
                    'properties' => ['shape' => ['$ref' => '#/components/schemas/ShapeUnion']],
                ],
            ]],
        ];

        (new GenerateDtoCommand())->generateFromArray($spec, $this->outputDirectory, 'AnyOfDiscNs');
        require $this->outputDirectory . '/ShapeUnion.php';
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            if (basename($file) === 'ShapeUnion.php') {
                continue;
            }
            require $file;
        }

        $base = 'AnyOfDiscNs\ShapeUnion';
        $circle = 'AnyOfDiscNs\CircleVariant';
        $this->assertTrue((new ReflectionClass($base))->isAbstract());
        $this->assertTrue(is_a($circle, $base, true));

        $body = (string)json_encode(['shape' => ['kind' => 'circle', 'radius' => 3]]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        /** @var class-string<GeneratedDtoInterface> $holder */
        $holder = 'AnyOfDiscNs\ShapeHolder';
        $dto = (new DtoDeserializer())->deserialize($request, $holder);

        $shape = $dto->getShape();
        $this->assertInstanceOf($circle, $shape);
        $this->assertSame(3, $shape->getRadius());
    }

    /**
     * A member listed by two different oneOf discriminator bases cannot extend both (PHP single
     * inheritance). The generator must degrade gracefully — emit the member with no parent rather
     * than crash or pick an arbitrary base — since the linkage is ambiguous.
     */
    public function testDiscriminatorMemberInTwoUnionsDegradesGracefully(): void
    {
        $union = static fn(string $prop): array => [
            'oneOf' => [['$ref' => '#/components/schemas/SharedVariant']],
            'discriminator' => [
                'propertyName' => $prop,
                'mapping' => ['s' => '#/components/schemas/SharedVariant'],
            ],
        ];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'FirstBase' => $union('k'),
                'SecondBase' => $union('k'),
                'SharedVariant' => [
                    'type' => 'object',
                    'required' => ['k'],
                    'properties' => ['k' => ['type' => 'string']],
                ],
            ]],
        ];

        // Generation must not throw despite the ambiguous membership.
        (new GenerateDtoCommand())->generateFromArray($spec, $this->outputDirectory, 'TwoUnionNs');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        // The ambiguous member extends neither base (graceful: no wrong parent picked).
        $this->assertFalse((new ReflectionClass('TwoUnionNs\SharedVariant'))->getParentClass());
    }

    /**
     * Each nesting level is deserialized by its own pass, so an error from four levels down used to name
     * only the innermost key: `Required parameter "n" not found in request.` on a payload whose root
     * declares no `n` at all. Every message family has to carry the whole path.
     */
    public function testAnErrorFourLevelsDownNamesTheWholePath(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'A' => [
                    'type' => 'object',
                    'required' => ['b'],
                    'properties' => ['b' => ['$ref' => '#/components/schemas/B']],
                ],
                'B' => [
                    'type' => 'object',
                    'required' => ['cs'],
                    'properties' => ['cs' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/C'],
                    ]],
                ],
                'C' => [
                    'type' => 'object',
                    'required' => ['d'],
                    'properties' => ['d' => ['$ref' => '#/components/schemas/D']],
                ],
                'D' => [
                    'type' => 'object',
                    'required' => ['n'],
                    'properties' => ['n' => ['type' => 'integer', 'minimum' => 10]],
                ],
            ]],
        ];

        (new GenerateDtoCommand())->generateFromArray($spec, $this->outputDirectory, 'DeepPathNs');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require $file;
        }

        $cases = [
            // missing key, wrong type, failed constraint, non-object where a DTO is expected
            '{"b":{"cs":[{"d":{}}]}}' => 'param "b".cs.0.d.n is required.',
            '{"b":{"cs":[{"d":{"n":"x"}}]}}' => 'param "b".cs.0.d.n must be of type integer.',
            '{"b":{"cs":[{"d":{"n":3}}]}}' => 'param "b".cs.0.d.n must be greater than or equal to 10.',
            '{"b":{"cs":[{"d":"nope"}]}}' => 'param "b".cs.0.d must be of type object.',
        ];

        foreach ($cases as $json => $expected) {
            $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);

            try {
                /** @var class-string $fqcn */
                $fqcn = 'DeepPathNs\A';
                (new DtoDeserializer())->deserialize($request, $fqcn);
                $this->fail(sprintf('%s was accepted', $json));
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage(), $json);
            }
        }
    }

    /**
     * Two containers deep has FOUR spellings, and hydration has to reach all of them.
     *
     * The one the corpus held was the list of lists. A `$ref`ed object under a list of maps, a map of
     * lists or a map of maps arrived as the `stdClass` `json_decode()` produced just the same, and the
     * declaration said `mixed` for each. Checking already reached them (2.15.5); the value did not.
     */
    public function testAnObjectTwoContainersDeepIsHydratedInAllFourSpellings(): void
    {
        $tagRef = ['$ref' => '#/components/schemas/Tag'];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Tag' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => ['name' => ['type' => 'string', 'minLength' => 2]],
                ],
                'Four' => [
                    'type' => 'object',
                    'required' => ['listOfLists', 'listOfMaps', 'mapOfLists', 'mapOfMaps'],
                    'properties' => [
                        'listOfLists' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $tagRef]],
                        'listOfMaps' => [
                            'type' => 'array',
                            'items' => ['type' => 'object', 'additionalProperties' => $tagRef],
                        ],
                        'mapOfLists' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => 'array', 'items' => $tagRef],
                        ],
                        'mapOfMaps' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => 'object', 'additionalProperties' => $tagRef],
                        ],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'FourSpellingsNs', 'Four');

        $source = (string)file_get_contents($this->outputDirectory . '/Four.php');
        $this->assertStringContainsString('@param array<array<Tag>> $listOfLists', $source);
        $this->assertStringContainsString('@param array<array<string, Tag>> $listOfMaps', $source);
        $this->assertStringContainsString('@param array<string, array<Tag>> $mapOfLists', $source);
        $this->assertStringContainsString('@param array<string, array<string, Tag>> $mapOfMaps', $source);

        $tag = '{"name":"ok"}';
        $json = '{"listOfLists":[[' . $tag . ']],"listOfMaps":[{"k":' . $tag . '}],'
            . '"mapOfLists":{"k":[' . $tag . ']},"mapOfMaps":{"k":{"j":' . $tag . '}}}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);

        $tagClass = 'FourSpellingsNs\Tag';
        $this->assertInstanceOf($tagClass, $dto->getListOfLists()[0][0]);
        $this->assertInstanceOf($tagClass, $dto->getListOfMaps()[0]['k']);
        $this->assertInstanceOf($tagClass, $dto->getMapOfLists()['k'][0]);
        $this->assertInstanceOf($tagClass, $dto->getMapOfMaps()['k']['j']);

        // Round-trips whole: a nested list must not come back a map, nor a map a list.
        $this->assertSame($json, (string)json_encode((new DtoNormalizer())->toArray($dto)));
        $this->assertSame([], (new DtoNormalizer())->validate($dto));

        // And the component's own rules still reach every spelling, one message each.
        foreach (
            [
                'listOfLists' => '{"listOfLists":[[{"name":"x"}]],"listOfMaps":[],"mapOfLists":{},"mapOfMaps":{}}',
                'listOfMaps' => '{"listOfLists":[],"listOfMaps":[{"k":{"name":"x"}}],"mapOfLists":{},"mapOfMaps":{}}',
                'mapOfLists' => '{"listOfLists":[],"listOfMaps":[],"mapOfLists":{"k":[{"name":"x"}]},"mapOfMaps":{}}',
                'mapOfMaps' => '{"listOfLists":[],"listOfMaps":[],"mapOfLists":{},"mapOfMaps":{"k":{"j":{"name":"x"}}}}',
            ] as $spelling => $bad
        ) {
            try {
                (new DtoDeserializer())->deserialize($this->jsonPostRequest($bad), $fqcn);
                $this->fail(sprintf('%s was accepted', $spelling));
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString(
                    needle: 'length must be at least 2 characters',
                    haystack: $exception->getMessage(),
                    message: $spelling,
                );
                $this->assertSame(1, substr_count($exception->getMessage(), "\n") + 1, $spelling);
            }
        }
    }

    /**
     * The two spellings of "this value may be null" must answer alike.
     *
     * `items: {nullable: true}` was honoured, `additionalProperties: {nullable: true}` was not — the
     * deserializer looked only at `items` when deciding whether a container may hold nulls, so a map
     * value the document explicitly allows died in the cast with `expects string, got null`. Nothing
     * in the corpus held a nullable container value, so golden had never seen either form.
     */
    public function testANullableContainerValueIsHonouredInBothSpellings(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Holes' => [
                    'type' => 'object',
                    'required' => ['listOfNullable', 'mapOfNullable'],
                    'properties' => [
                        'listOfNullable' => [
                            'type' => 'array',
                            'items' => ['type' => 'string', 'nullable' => true],
                        ],
                        'mapOfNullable' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => 'string', 'nullable' => true],
                        ],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'NullableValuesNs', 'Holes');

        $source = (string)file_get_contents($this->outputDirectory . '/Holes.php');
        $this->assertStringContainsString('@param array<?string> $listOfNullable', $source);
        $this->assertStringContainsString('@param array<string, ?string> $mapOfNullable', $source);

        $json = '{"listOfNullable":["a",null],"mapOfNullable":{"k":null,"j":"b"}}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
        $this->assertSame(
            expected: $json,
            actual: (string)json_encode((new DtoNormalizer())->toArray($dto)),
            message: 'a null the document allows must survive the cast in BOTH spellings',
        );
        $this->assertSame([], (new DtoNormalizer())->validate($dto));

        // Permission is not a licence: a wrong non-null type is still refused, in both spellings.
        foreach (
            [
                '{"listOfNullable":[7],"mapOfNullable":{}}',
                '{"listOfNullable":[],"mapOfNullable":{"k":7}}',
            ] as $bad
        ) {
            try {
                (new DtoDeserializer())->deserialize($this->jsonPostRequest($bad), $fqcn);
                self::fail('a non-null value of the wrong type must still be refused: ' . $bad);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('must be of type string|null', $e->getMessage());
            }
        }
    }

    /**
     * The 3.1 spelling of the same permission, `type: [string, "null"]`.
     *
     * The document says the same thing; the declaration used to say two different wrong things. The
     * list lost its item type entirely — a bare `array`, whose items `DtoNormalizer::validate()` does
     * not look at — and the map kept `array<string, string>`, forbidding the null the schema allows.
     *
     * Both ORDERS of the type array are here, because a permission written two ways is two chances to
     * diverge: the property level reads either and normalizes to `nullable: true` (the tail of
     * `extractValidationConstraints()`), and the container level reads either through
     * `soleTypeBesidesNull()`. Measured 2.15.10: both already agreed everywhere; nothing had pinned it.
     */
    public function testTheThreeOneSpellingOfANullableContainerValueSaysTheSameThing(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Holes31' => [
                    'type' => 'object',
                    'required' => ['listOfNullable', 'mapOfNullable', 'listNullFirst', 'mapNullFirst'],
                    'properties' => [
                        'listOfNullable' => ['type' => 'array', 'items' => ['type' => ['string', 'null']]],
                        'mapOfNullable' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => ['string', 'null']],
                        ],
                        // `null` FIRST. A JSON array has an order and a document may write either, so
                        // the two orders are two spellings of one permission — and this generator has
                        // been bitten four times by spellings of one permission diverging.
                        'listNullFirst' => ['type' => 'array', 'items' => ['type' => ['null', 'string']]],
                        'mapNullFirst' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => ['null', 'string']],
                        ],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'NullableValues31Ns', 'Holes31');

        $source = (string)file_get_contents($this->outputDirectory . '/Holes31.php');
        $this->assertStringContainsString('@param array<?string> $listOfNullable', $source);
        $this->assertStringContainsString('@param array<string, ?string> $mapOfNullable', $source);
        $this->assertStringContainsString('@param array<?string> $listNullFirst', $source);
        $this->assertStringContainsString('@param array<string, ?string> $mapNullFirst', $source);

        $json = '{"listOfNullable":["a",null],"mapOfNullable":{"k":null,"j":"b"},'
            . '"listNullFirst":[null,"a"],"mapNullFirst":{"k":null,"j":"b"}}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
        $this->assertSame($json, (string)json_encode((new DtoNormalizer())->toArray($dto)));
        $this->assertSame([], (new DtoNormalizer())->validate($dto));
    }

    /**
     * A component whose top level is a CONTAINER is a type ALIAS, and that reading has to hold
     * wherever the `$ref` appears — not only on a property.
     *
     * Under `items` it did not, and the two shapes failed differently and badly. A `$ref` to a
     * `type: array` component was named as a class that is never written, so a VALID payload died
     * with `unknown type "…\StringList"` — the endpoint could not be called at all. A `$ref` to a
     * map component was named as a class that IS written, empty, so `{"f":[{"a":7}]}` came back as
     * `{"f":[{}]}` with the keys gone and nothing reported.
     */
    public function testAContainerComponentIsAnAliasWhereverItIsReferenced(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'StringList' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 2]],
                'CountMap' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer', 'minimum' => 0]],
                'Holder' => [
                    'type' => 'object',
                    'required' => ['listOfLists', 'listOfMaps', 'mapOfLists'],
                    'properties' => [
                        'listOfLists' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/StringList']],
                        'listOfMaps' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/CountMap']],
                        'mapOfLists' => [
                            'type' => 'object',
                            'additionalProperties' => ['$ref' => '#/components/schemas/StringList'],
                        ],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'ContainerAliasNs', 'Holder');

        $source = (string)file_get_contents($this->outputDirectory . '/Holder.php');
        $this->assertStringContainsString('@param array<array<string>> $listOfLists', $source);
        $this->assertStringContainsString('@param array<array<string, mixed>> $listOfMaps', $source);
        $this->assertStringContainsString('@param array<string, array<string>> $mapOfLists', $source);
        // The class that is never written must not be named anywhere, in a docblock or a type hint.
        $this->assertStringNotContainsString('StringList', $source);

        // A valid payload survives whole — this is the half that used to throw, and the half that
        // used to come back with its keys missing.
        $json = '{"listOfLists":[["ab","cd"]],"listOfMaps":[{"a":7}],"mapOfLists":{"k":["ef"]}}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
        $this->assertSame(
            expected: $json,
            actual: (string)json_encode((new DtoNormalizer())->toArray($dto)),
            message: 'the payload must round-trip: no dangling class, no empty one swallowing the keys',
        );
        $this->assertSame([], (new DtoNormalizer())->validate($dto));
    }

    /**
     * A `$ref` inside a `oneOf`/`anyOf` that sits UNDER a container.
     *
     * On a property an inline union becomes a PHP union type — `Circle|Square` — so the value is a
     * generated DTO and `validateDtoRecursive()` walks into it. Under a container the property type
     * collapses to `array`, the branch type is gone with it, and a `$ref` there materializes nothing.
     * The branch also never reached the `$ref` inlining, so it stayed bare, extracted to `[]`, and —
     * because one empty branch makes a union unenforceable — the WHOLE subschema was dropped:
     * `['type' => 'object']`, and every value under it accepted in silence.
     *
     * Measured on the shape that produced it, a recursive report tree, where it cost a real endpoint
     * its response validation for a year.
     */
    public function testAUnionBranchUnderAContainerCarriesItsConstraints(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Leaf' => [
                    'type' => 'object',
                    'required' => ['value'],
                    'properties' => ['value' => ['type' => 'integer', 'minimum' => 0]],
                ],
                // Refers to itself THROUGH the union branch: inlining has to terminate.
                'Node' => [
                    'type' => 'object',
                    'required' => ['title', 'children'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 1],
                        'children' => [
                            'type' => 'object',
                            'additionalProperties' => ['oneOf' => [
                                ['$ref' => '#/components/schemas/Node'],
                                [
                                    'type' => 'object',
                                    'additionalProperties' => ['$ref' => '#/components/schemas/Leaf'],
                                ],
                            ]],
                        ],
                    ],
                ],
                'Root' => [
                    'type' => 'object',
                    'required' => ['report'],
                    'properties' => ['report' => ['$ref' => '#/components/schemas/Node']],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'UnionUnderContainerNs', 'Root');

        // The per-property constraints only: the wire schema (`getOpenApiSchema()`) names `Node` once, by reference.
        $source = (string)file_get_contents($this->outputDirectory . '/Node.php');
        $source = substr($source, 0, strpos($source, 'function getOpenApiSchema') ?: strlen($source));
        // The branch schemas are there — and the recursive one TERMINATES, which is what keeps a
        // self-referential component from inlining until memory runs out.
        $this->assertStringContainsString("'required' => ['value']", $source);
        $this->assertStringContainsString("'minLength' => 1", $source);
        // Counted, not matched. Until 5.3.12 the recursive branch was unrolled `REF_REPEAT_LIMIT` times and
        // stopped at a class branch nothing judged; it is folded now: `Node` is named once, by its wire
        // schema, and no copy of it is written out.
        $this->assertSame(
            expected: 0,
            actual: substr_count($source, "'required' => ['title', 'children']"),
            message: 'the recursive branch is not unrolled',
        );
        $this->assertSame(
            expected: 1,
            actual: substr_count($source, "['oneOf' => [['x-php-schema-of' => 'UnionUnderContainerNs\\Node'], ['type' => 'object', 'additionalProperties' => "),
            message: 'and names the class it folds to, once',
        );

        // The fold judges every level: unrolled, a branch four levels down was judged by nothing.
        $nodeConstraints = ('UnionUnderContainerNs\Node')::getConstraints()['children'];
        $level = static fn(string $title, array $children): array => ['title' => $title, 'children' => $children];
        $this->assertSame([], (new DtoValidator())->validate('children', ['b' => $level('b', ['c' => $level('c', ['d' => $level('d', [])])])], $nodeConstraints));
        $this->assertNotSame([], (new DtoValidator())->validate('children', ['b' => $level('b', ['c' => $level('c', ['d' => $level('', [])])])], $nodeConstraints));

        $valid = '{"report":{"title":"root","children":{"sub":{"title":"sub","children":{}},"leaves":{"s1":{"value":7}}}}}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
        $this->assertSame([], (new DtoNormalizer())->validate($dto), 'a valid tree must stay valid');

        // Four levels of recursion, still valid: the emitted constraints must not fire on depth alone.
        $deep = '{"report":{"title":"a","children":{"b":{"title":"b","children":'
            . '{"c":{"title":"c","children":{"d":{"title":"d","children":{}}}}}}}}}';
        $deepDto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($deep), $fqcn);
        $this->assertSame([], (new DtoNormalizer())->validate($deepDto));

        // And what used to pass in silence.
        $cases = [
            '{"report":{"title":"root","children":{"leaves":{"s1":{"value":-1}}}}}'
                => 'leaves.s1.value must be greater than or equal to 0',
            '{"report":{"title":"root","children":{"leaves":{"s1":{}}}}}'
                => 'leaves.s1.value is required',
            '{"report":{"title":"root","children":{"sub":{"title":"","children":{}}}}}'
                => 'sub.title length must be at least 1 characters',
        ];

        foreach ($cases as $json => $expected) {
            try {
                (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
                $this->fail(sprintf('%s was accepted', $json));
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage(), $json);
            }
        }
    }

    /**
     * Every `$ref` on a path that materializes nothing — A -> B -> C -> D through a union branch.
     *
     * A `$ref` chain normally needs no inlining past the first hop: B becomes a class and checks
     * itself, so C is reached by the rule one level down. Under a `oneOf` of the class and a scalar
     * below a container there is no class anywhere on the path — the property type collapses to
     * `array` — and each level has to reach the emitted constraints on its own. (A one-member
     * `oneOf: [$ref Middle]` is `Middle` itself since 3.0, a class like the plain chain.) A one-hop inline stopped at B and a two-hop one at C,
     * each leaving a violation one level further down to pass in SILENCE while the same payload
     * through the plain chain was refused.
     *
     * A hop ceiling can only move that border. What removes it is asking the right question: this
     * chain names something NEW at every hop, so there is no cycle to guard against and it is inlined
     * whole. `testInliningStopsAtACycleAndAtTheHopCeiling()` holds the other half.
     */
    public function testARefChainUnderAUnionBranchIsCheckedAllTheWayDown(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Tag' => [
                    'type' => 'object',
                    'required' => ['label'],
                    'properties' => ['label' => ['type' => 'string', 'minLength' => 2]],
                ],
                'Link' => [
                    'type' => 'object',
                    'required' => ['code'],
                    'properties' => [
                        'code' => ['type' => 'string', 'minLength' => 3],
                        'tags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']],
                    ],
                ],
                'Middle' => [
                    'type' => 'object',
                    'required' => ['links'],
                    'properties' => [
                        'links' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Link']],
                    ],
                ],
                // The same chain twice: once where every hop materializes, once where none does.
                'PlainChain' => [
                    'type' => 'object',
                    'required' => ['middles'],
                    'properties' => [
                        'middles' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Middle']],
                    ],
                ],
                'UnionChain' => [
                    'type' => 'object',
                    'required' => ['middles'],
                    'properties' => [
                        'middles' => [
                            'type' => 'array',
                            'items' => ['oneOf' => [['$ref' => '#/components/schemas/Middle'], ['type' => 'boolean']]],
                        ],
                    ],
                ],
            ]],
        ];
        $plain = $this->generateFromInlineSpec($spec, 'RefChainDepthNs', 'PlainChain');
        /** @var class-string<GeneratedDtoInterface> $union */
        $union = '\RefChainDepthNs\UnionChain';

        // Every hop's own rules are in the emitted constraints, not just the first one's.
        $source = (string)file_get_contents($this->outputDirectory . '/UnionChain.php');
        $this->assertStringContainsString("'required' => ['links']", $source);
        $this->assertStringContainsString("'minLength' => 3", $source, "the C level's bound must be emitted");
        $this->assertStringContainsString("'required' => ['label']", $source, 'the D level must be emitted');
        $this->assertStringContainsString("'minLength' => 2", $source, "the D level's bound must be emitted");

        $valid = '{"middles":[{"links":[{"code":"abc","tags":[{"label":"ok"}]}]}]}';
        foreach ([$plain, $union] as $fqcn) {
            $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
            $this->assertSame([], (new DtoNormalizer())->validate($dto), $fqcn);
        }

        // B and C were caught before this release and must stay caught; D is what passed.
        $cases = [
            '{"middles":[{}]}' => 'links',
            '{"middles":[{"links":[{"code":"x"}]}]}' => 'must be at least 3 characters',
            '{"middles":[{"links":[{}]}]}' => 'code',
            '{"middles":[{"links":[{"code":"abc","tags":[{"label":"z"}]}]}]}'
                => 'must be at least 2 characters',
            '{"middles":[{"links":[{"code":"abc","tags":[{}]}]}]}' => 'label',
        ];

        foreach ([$plain, $union] as $fqcn) {
            foreach ($cases as $json => $expected) {
                try {
                    (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
                    $this->fail(sprintf('%s was accepted by %s', $json, $fqcn));
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString($expected, $exception->getMessage(), $fqcn . ' ' . $json);
                }
            }
        }
    }

    /**
     * `items: {allOf: [...]}` — the spelling the inlining used to skip on purpose.
     *
     * A single-`$ref` `allOf` is how this generator spells inheritance, and on a PROPERTY that ref is
     * hydrated into the class it names, which then checks itself; walking it there would be pointless.
     * Measured under `items` the rule does not hold: the property collapses to a bare `array`, nothing
     * is written for the item, and the emitted constraints were `['type' => 'array']` — the referenced
     * component's `required`, its bounds, and every level below them accepted in silence, while the
     * same chain under `oneOf` was refused. `allOf` is walked now, under the same guard as a union
     * branch: only where nothing materializes.
     *
     * Both shapes are here because they fail alike and are reached differently: one branch, which is
     * the inheritance spelling, and several, which is composition.
     */
    public function testAnAllOfUnderItemsCarriesTheConstraintsOfWhatItRefers(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Tag' => [
                    'type' => 'object',
                    'required' => ['label'],
                    'properties' => ['label' => ['type' => 'string', 'minLength' => 2]],
                ],
                'Link' => [
                    'type' => 'object',
                    'required' => ['code'],
                    'properties' => [
                        'code' => ['type' => 'string', 'minLength' => 3],
                        'tags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']],
                    ],
                ],
                'Holder' => [
                    'type' => 'object',
                    'required' => ['one', 'several', 'onProperty'],
                    'properties' => [
                        'one' => ['type' => 'array', 'items' => ['allOf' => [
                            ['$ref' => '#/components/schemas/Link'],
                        ]]],
                        'several' => ['type' => 'array', 'items' => ['allOf' => [
                            ['$ref' => '#/components/schemas/Link'],
                            ['type' => 'object', 'required' => ['code']],
                        ]]],
                        // The inheritance spelling, where a class IS written and checks itself. It must
                        // keep working exactly as it did — this is the half the old rule was right about.
                        'onProperty' => ['allOf' => [['$ref' => '#/components/schemas/Link']]],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'AllOfUnderItemsNs', 'Holder');

        $source = (string)file_get_contents($this->outputDirectory . '/Holder.php');
        $this->assertStringContainsString("'minLength' => 3", $source, "the referenced component's bound");
        $this->assertStringContainsString("'minLength' => 2", $source, 'and the level below it');

        $valid = '{"one":[{"code":"abc","tags":[{"label":"ok"}]}],'
            . '"several":[{"code":"abc"}],"onProperty":{"code":"abc"}}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
        $this->assertSame([], (new DtoNormalizer())->validate($dto), 'a valid payload must stay valid');

        $cases = [
            '{"one":[{"code":"x"}],"several":[{"code":"abc"}],"onProperty":{"code":"abc"}}'
                => 'must be at least 3 characters',
            '{"one":[{}],"several":[{"code":"abc"}],"onProperty":{"code":"abc"}}' => 'code',
            '{"one":[{"code":"abc","tags":[{"label":"z"}]}],"several":[{"code":"abc"}],"onProperty":{"code":"abc"}}'
                => 'must be at least 2 characters',
            '{"one":[{"code":"abc"}],"several":[{"code":"x"}],"onProperty":{"code":"abc"}}'
                => 'must be at least 3 characters',
            // The property spelling was never broken and must not become so.
            '{"one":[{"code":"abc"}],"several":[{"code":"abc"}],"onProperty":{"code":"x"}}'
                => 'must be at least 3 characters',
        ];

        foreach ($cases as $json => $expected) {
            try {
                (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
                $this->fail(sprintf('%s was accepted', $json));
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage(), $json);
            }
        }
    }

    /**
     * The two ways `$ref` inlining runs away, and the guard that fits each.
     *
     * A CYCLE — a component that refers to itself — is folded since 5.3.12: a class is named by its wire
     * schema and never inlined. Until then it was stopped by a per-path COUNT of what had already been
     * inlined, and unrolled twice, the depth a hop budget used to give it. That count was
     * tried as a set in 2.15.5 and exhausted memory, because
     * `extractValidationConstraints()` re-enters itself per union branch and the inlining then ran on
     * every entry with a fresh set, peeling one more level off the recursion each pass. Since 2.15.6
     * it runs once, in the outermost extraction, and the set is safe.
     *
     * An ACYCLIC schema that BRANCHES is the shape the set cannot see: nothing repeats, so nothing
     * fires, and the constraints grow about 2.9x per level — measured at 568 KB and 68 MB on a
     * seven-deep document of three components per level. `REF_INLINE_BUDGET` is the ceiling for that,
     * and this pins where it falls: a chain of distinct components is inlined to the ceiling and no
     * further, silently, which is the price of a bounded file.
     */
    public function testInliningStopsAtACycleAndAtTheHopCeiling(): void
    {
        $schemas = [];
        for ($level = 0; $level <= 7; $level++) {
            $properties = ['code' => ['type' => 'string', 'minLength' => 10 + $level]];
            if ($level < 7) {
                $properties['next'] = ['type' => 'array', 'items' => ['oneOf' => [
                    ['$ref' => '#/components/schemas/L' . ($level + 1)],
                    ['type' => 'boolean'],
                ]]];
            }
            $schemas['L' . $level] = ['type' => 'object', 'required' => ['code'], 'properties' => $properties];
        }
        // Refers to ITSELF, so the set is what stops it, not the ceiling.
        $schemas['Loop'] = [
            'type' => 'object',
            'required' => ['code'],
            'properties' => [
                'code' => ['type' => 'string', 'minLength' => 42],
                'kids' => ['type' => 'array', 'items' => ['oneOf' => [['$ref' => '#/components/schemas/Loop'], ['type' => 'boolean']]]],
            ],
        ];
        $schemas['Root'] = [
            'type' => 'object',
            'required' => ['chain', 'loops'],
            'properties' => [
                'chain' => ['type' => 'array', 'items' => ['oneOf' => [['$ref' => '#/components/schemas/L0'], ['type' => 'boolean']]]],
                'loops' => ['type' => 'array', 'items' => ['oneOf' => [['$ref' => '#/components/schemas/Loop'], ['type' => 'boolean']]]],
            ],
        ];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => $schemas],
        ];
        $this->generateFromInlineSpec($spec, 'InlineCeilingNs', 'Root');

        $source = (string)file_get_contents($this->outputDirectory . '/Root.php');

        // Five hops of a chain that names something new each time.
        for ($level = 0; $level <= 4; $level++) {
            $this->assertStringContainsString(
                needle: sprintf("'minLength' => %d", 10 + $level),
                haystack: $source,
                message: sprintf('level %d is within the ceiling', $level),
            );
        }

        // And nothing past it — the honest statement of the limit, not a claim that there is none.
        foreach ([5, 6, 7] as $level) {
            $this->assertStringNotContainsString(
                needle: sprintf("'minLength' => %d", 10 + $level),
                haystack: $source,
                message: sprintf('level %d is past the ceiling', $level),
            );
        }

        // The self-referential one is not unrolled at all (5.3.12): it is named by its wire schema.
        $this->assertSame(
            expected: 0,
            actual: substr_count($source, "'minLength' => 42"),
            message: 'a cycle costs no hop: the class is folded',
        );
        $this->assertStringContainsString("['x-php-schema-of' => 'InlineCeilingNs\\Loop']", $source);
    }

    /**
     * What the document says about the OBJECT, at the top level of a component.
     *
     * This mode had one schema-level slot and it carried the closed-object flag alone, so
     * `minProperties`, `dependentRequired`, `not` and a top-level conditional were emitted NOWHERE and
     * checked by nothing — measured against Symfony and yii3, which refused the same payloads. The slot
     * now carries them, and both entrances ask: the deserializer of the RAW body, and `validate()` of a
     * DTO built by hand, which never passed through the deserializer at all.
     *
     * `properties` and `required` stay out of that slot by construction — the per-property map and the
     * required flags already own them — which is what keeps one violation to one message.
     */
    public function testObjectWideKeywordsOnTheSchemaItselfAreEnforced(): void
    {
        $shape = [
            'kind' => ['type' => 'string'],
            'code' => ['type' => 'string'],
            'extra' => ['type' => 'string'],
        ];

        $cases = [
            'minProperties' => [
                ['minProperties' => 3],
                '{"kind":"a","code":"b","extra":"c"}',
                '{"kind":"a","code":"b"}',
            ],
            'dependentRequired' => [
                ['dependentRequired' => ['kind' => ['code']]],
                '{"kind":"a","code":"b"}',
                '{"kind":"a"}',
            ],
            'not' => [
                ['not' => ['required' => ['extra']]],
                '{"kind":"a"}',
                '{"kind":"a","extra":"c"}',
            ],
            'conditional' => [
                [
                    'if' => ['required' => ['kind']],
                    'then' => ['properties' => ['code' => ['type' => 'string', 'minLength' => 7]]],
                ],
                '{"kind":"a","code":"loooong"}',
                '{"kind":"a","code":"short"}',
            ],
            // The rest of what the slot claims to carry. Listed here rather than measured once by hand:
            // the constant names ten keywords, and a claim the tests do not hold is a claim that rots.
            'maxProperties' => [
                ['maxProperties' => 2],
                '{"kind":"a","code":"b"}',
                '{"kind":"a","code":"b","extra":"c"}',
            ],
            'dependentSchemas' => [
                ['dependentSchemas' => ['kind' => ['properties' => ['code' => ['type' => 'string', 'minLength' => 7]]]]],
                '{"kind":"a","code":"loooong"}',
                '{"kind":"a","code":"short"}',
            ],
            'propertyNames' => [
                ['propertyNames' => ['maxLength' => 4]],
                '{"kind":"a"}',
                '{"kind":"a","extra":"c"}',
            ],
            'patternProperties' => [
                ['patternProperties' => ['^co' => ['type' => 'string', 'minLength' => 7]]],
                '{"kind":"a","code":"loooong"}',
                '{"kind":"a","code":"short"}',
            ],
        ];

        foreach ($cases as $keyword => [$extra, $valid, $invalid]) {
            $spec = [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Probe' => ['type' => 'object', 'properties' => $shape] + $extra,
                ]],
            ];
            $fqcn = $this->generateFromInlineSpec($spec, 'ObjectWide' . ucfirst($keyword) . 'Ns', 'Probe');

            $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
            $this->assertSame([], (new DtoNormalizer())->validate($dto), $keyword . ': valid must pass');

            // The verdict is captured rather than asserted inside the `try`: an assertion that throws
            // inside a block whose `catch` proves the refusal turns a broken check into a green test.
            $refused = false;
            try {
                (new DtoDeserializer())->deserialize($this->jsonPostRequest($invalid), $fqcn);
            } catch (RuntimeException) {
                $refused = true;
            }

            $this->assertTrue($refused, sprintf('%s stated about the object was not enforced', $keyword));
        }
    }

    /**
     * A `$ref` under the applicators that hold a CONDITION or a MAP of subschemas.
     *
     * `contains`, `prefixItems`, `unevaluatedItems` and `not` were walked first; `if`, `then`, `else`,
     * `propertyNames`, `dependentSchemas` and `patternProperties` lost their references in exactly the
     * same way and for exactly as long — the sweep that found them came after the first four were
     * already fixed, which is why they arrive in the same release rather than the one before it.
     *
     * `if` is the one worth reading twice: an empty condition matches EVERYTHING, so before the
     * inlining `then` either applied to every value (the 2.15.x-era false rejection) or the whole
     * conditional was dropped to avoid that. With the reference resolved the condition is real, so
     * `then` fires where the document says and nowhere else — asserted here from both sides.
     */
    public function testARefUnderAConditionalOrKeyedApplicatorIsChecked(): void
    {
        $marked = [
            'type' => 'object',
            'required' => ['marker'],
            'properties' => ['marker' => ['type' => 'string', 'minLength' => 7]],
        ];
        $ref = ['$ref' => '#/components/schemas/Marked'];
        $shape = ['kind' => ['type' => 'string'], 'marker' => ['type' => 'string']];

        $cases = [
            'then' => [
                ['type' => 'object', 'properties' => $shape, 'if' => ['type' => 'object'], 'then' => $ref],
                '{"f":{"marker":"loooong"}}',
                '{"f":{"marker":"short"}}',
            ],
            'else' => [
                ['type' => 'object', 'properties' => $shape, 'if' => ['type' => 'string'], 'else' => $ref],
                '{"f":{"marker":"loooong"}}',
                '{"f":{"marker":"short"}}',
            ],
            'dependentSchemas' => [
                ['type' => 'object', 'properties' => $shape, 'dependentSchemas' => ['kind' => $ref]],
                '{"f":{"kind":"x","marker":"loooong"}}',
                '{"f":{"kind":"x","marker":"short"}}',
            ],
            'patternProperties' => [
                ['type' => 'object', 'patternProperties' => ['^ma' => $ref]],
                '{"f":{"marker":{"marker":"loooong"}}}',
                '{"f":{"marker":{"marker":"short"}}}',
            ],
        ];

        foreach ($cases as $keyword => [$property, $valid, $invalid]) {
            $spec = [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Marked' => $marked,
                    'Probe' => ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $property]],
                ]],
            ];
            $fqcn = $this->generateFromInlineSpec($spec, 'CondApplicator' . ucfirst($keyword) . 'Ns', 'Probe');

            $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
            $this->assertSame([], (new DtoNormalizer())->validate($dto), $keyword . ': valid must pass');

            $refused = false;
            try {
                (new DtoDeserializer())->deserialize($this->jsonPostRequest($invalid), $fqcn);
            } catch (RuntimeException) {
                $refused = true;
            }

            $this->assertTrue($refused, sprintf('%s accepted what the reference forbids', $keyword));
        }
    }

    /**
     * A conditional branch is NOT owned by the DTO, and its `properties` are checked.
     *
     * A generated DTO validates its own fields against its own constraints, so the enclosing schema
     * strips the `properties` RULES before re-checking the value — otherwise every message arrives
     * twice. The strip was applied to `then`, `else` and a matching `dependentSchemas` entry as well,
     * and those are rules the parent applies ON TOP of the class: the class has never heard of them, so
     * stripping them checked nothing. Measured — `then: {properties: {code: {minLength: 7}}}` accepted
     * `"short"`, while `then: {required: [code]}`, which the strip leaves alone, was enforced all along.
     *
     * `allOf`, `anyOf` and `oneOf` are asserted next to them: they are branches of the same kind and
     * must keep working, which is how a fix here is told apart from a fix that just accepts less.
     */
    public function testAConditionalBranchIsNotOwnedByTheDtoAndItsPropertiesAreChecked(): void
    {
        $shape = ['kind' => ['type' => 'string'], 'code' => ['type' => 'string']];
        $deep = ['properties' => ['code' => ['type' => 'string', 'minLength' => 7]]];

        $branches = [
            'then' => ['if' => ['type' => 'object'], 'then' => $deep],
            'else' => ['if' => ['type' => 'string'], 'else' => $deep],
            'dependentSchemas' => ['dependentSchemas' => ['kind' => $deep]],
            'allOf' => ['allOf' => [$deep]],
            'anyOf' => ['anyOf' => [$deep, ['type' => 'string']]],
            'oneOf' => ['oneOf' => [$deep, ['type' => 'string']]],
        ];

        foreach ($branches as $keyword => $extra) {
            $spec = [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => ['type' => 'object', 'properties' => $shape] + $extra],
                    ],
                ]],
            ];
            $fqcn = $this->generateFromInlineSpec($spec, 'BranchOwner' . ucfirst($keyword) . 'Ns', 'Probe');

            $valid = '{"f":{"kind":"long","code":"loooong"}}';
            $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
            $this->assertSame([], (new DtoNormalizer())->validate($dto), $keyword . ': valid must pass');

            // The verdict is captured, not asserted inside the `try`: `fail()` throws, and an assertion
            // failure caught by the very `catch` that was meant to prove the refusal turns a broken
            // branch into a green test — which is exactly what happened while this was being written.
            $refused = false;
            try {
                (new DtoDeserializer())->deserialize(
                    request: $this->jsonPostRequest('{"f":{"kind":"long","code":"short"}}'),
                    dtoClass: $fqcn,
                );
            } catch (RuntimeException) {
                $refused = true;
            }

            $this->assertTrue($refused, sprintf('%s accepted a value its branch forbids', $keyword));
        }
    }

    /**
     * A `$ref` under an APPLICATOR — the third spelling of one loss.
     *
     * `contains`, `prefixItems` and `unevaluatedItems` each describe a value nothing materializes for:
     * no property to type, no class to write. A `$ref` there was therefore left for the scrubber, and
     * dropping it dropped the whole KEYWORD — a subschema that extracts to `[]` matches everything, so
     * `contains` stopped requiring, `prefixItems` stopped constraining the position and
     * `unevaluatedItems` stopped guarding the tail. Measured against the identical document with the
     * subschema written inline, which refused what the `$ref` spelling accepted.
     *
     * `not` is not here on purpose: an empty subschema matches everything, so a dropped `not` accepts
     * where it should reject, and an inlined one would reject where it should accept. Getting it wrong
     * costs valid requests, so it waits for its own measurement.
     */
    public function testARefUnderAnApplicatorIsCheckedLikeTheInlineSchemaItStandsFor(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Marked' => [
                    'type' => 'object',
                    'required' => ['marker'],
                    'properties' => ['marker' => ['type' => 'string', 'minLength' => 7]],
                ],
                'Probe' => [
                    'type' => 'object',
                    'required' => ['mustContain', 'positions', 'rest', 'mustNotMatch'],
                    'properties' => [
                        // `not` joined them in 2.15.16, and it was held back a release on purpose: an
                        // empty subschema matches everything, so a dropped `not` accepts what it should
                        // reject while a wrongly inlined one would reject what it should accept. The
                        // valid payload below is what says the inlining did not overshoot.
                        'mustNotMatch' => [
                            'type' => 'object',
                            'properties' => ['marker' => ['type' => 'string']],
                            'not' => ['$ref' => '#/components/schemas/Marked'],
                        ],
                        'mustContain' => [
                            'type' => 'array',
                            'items' => ['type' => 'object'],
                            'contains' => ['$ref' => '#/components/schemas/Marked'],
                        ],
                        'positions' => [
                            'type' => 'array',
                            'prefixItems' => [['$ref' => '#/components/schemas/Marked']],
                        ],
                        'rest' => [
                            'type' => 'array',
                            'prefixItems' => [['type' => 'string']],
                            'unevaluatedItems' => ['$ref' => '#/components/schemas/Marked'],
                        ],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'ApplicatorRefNs', 'Probe');

        $source = (string)file_get_contents($this->outputDirectory . '/Probe.php');
        $this->assertSame(
            expected: 4,
            actual: substr_count($source, "'minLength' => 7"),
            message: "the referenced component's bound reaches all four applicators",
        );

        $valid = '{"mustContain":[{"marker":"loooong"}],"positions":[{"marker":"loooong"}],'
            . '"rest":["x",{"marker":"loooong"}],"mustNotMatch":{}}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
        $this->assertSame([], (new DtoNormalizer())->validate($dto), 'a valid payload must stay valid');

        $cases = [
            'contains' => '{"mustContain":[{"marker":"short"}],"positions":[{"marker":"loooong"}],'
                . '"rest":["x",{"marker":"loooong"}],"mustNotMatch":{}}',
            'prefixItems' => '{"mustContain":[{"marker":"loooong"}],"positions":[{"marker":"short"}],'
                . '"rest":["x",{"marker":"loooong"}],"mustNotMatch":{}}',
            'unevaluatedItems' => '{"mustContain":[{"marker":"loooong"}],"positions":[{"marker":"loooong"}],'
                . '"rest":["x",{"marker":"short"}],"mustNotMatch":{}}',
            // The value the reference forbids: `marker` present makes it MATCH `Marked`, and `not` says
            // it must not.
            'not' => '{"mustContain":[{"marker":"loooong"}],"positions":[{"marker":"loooong"}],'
                . '"rest":["x",{"marker":"loooong"}],"mustNotMatch":{"marker":"anything"}}',
        ];

        foreach ($cases as $keyword => $json) {
            try {
                (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
                $this->fail(sprintf('%s accepted a payload the referenced component forbids', $keyword));
            } catch (RuntimeException $exception) {
                $this->assertNotSame('', $exception->getMessage(), $keyword);
            }
        }
    }

    /**
     * A LIST goes out as a JSON array even when the PHP array it holds has gaps in its keys.
     *
     * `type: array` promises an array on the wire, and PHP keys are not part of that promise — but
     * `json_encode()` makes them part of it: hand the constructor the result of an `array_filter()` and
     * `[0 => "a", 2 => "c"]` is written `{"0":"a","2":"c"}`, an object where the document said list.
     * `validate()` has always reported it, and still does — it reads the property, not this view — but a
     * consumer who serializes without validating had no way to notice.
     *
     * A MAP is excluded on purpose: `additionalProperties` makes the keys the data, and reindexing them
     * would destroy the value. That is the whole distinction, so both are asserted here.
     */
    public function testAListIsWrittenAsAJsonArrayEvenWithGapsInItsKeys(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Reindex' => [
                    'type' => 'object',
                    'required' => ['tags', 'byKey'],
                    'properties' => [
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'byKey' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'ReindexListNs', 'Reindex');

        /** @var array<int|string, string> $filtered */
        $filtered = array_filter(['a', '', 'c'], static fn(string $value): bool => $value !== '');
        $this->assertSame([0, 2], array_keys($filtered), 'array_filter keeps the holes — the premise');

        $dto = new $fqcn(tags: $filtered, byKey: ['second' => 'b', 'first' => 'a']);
        $payload = (new DtoNormalizer())->toArray($dto);

        $this->assertSame(
            expected: '{"tags":["a","c"],"byKey":{"second":"b","first":"a"}}',
            actual: (string)json_encode($payload),
            message: 'the list is reindexed, the map keeps its keys and their order',
        );

        // 5.0: a response is judged as it is sent (`DtoNormalizer::validate()` reads the JSON it writes), and
        // it is sent as a list.
        $this->assertSame(expected: [], actual: (new DtoNormalizer())->validate($dto));
    }

    /**
     * A `oneOf`/`anyOf` whose branches disagree about the WIRE SHAPE goes out untouched.
     *
     * The PHP type cannot carry the distinction: every generic branch widens to `array` and the
     * duplicates fold into one, so `anyOf: [{type: array}, {type: object}]` is a bare `array` —
     * the same spelling a plain list has, and `isMap` only recognises `array<string, V>`. The
     * property therefore fell through to "list" and was reindexed, which erased the keys of the
     * map branch. Neither cast is right for both branches, so the union is written RAW and the
     * value decides: string keys encode as a JSON object, sequential ones as a JSON array.
     *
     * A union whose branches ALL say `type: array` is still a list, and still reindexed.
     */
    public function testAUnionOfDisagreeingWireShapesIsWrittenWithoutReindexing(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Shapes' => [
                    'type' => 'object',
                    'required' => ['values', 'listOnly'],
                    'properties' => [
                        'values' => ['anyOf' => [
                            ['type' => 'array', 'items' => ['type' => 'string']],
                            ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                        ]],
                        'listOnly' => ['anyOf' => [
                            ['type' => 'array', 'items' => ['type' => 'string']],
                            ['type' => 'array', 'items' => ['type' => 'integer']],
                        ]],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'UnionWireShapeNs', 'Shapes');

        /** @var array<int|string, string> $filtered */
        $filtered = array_filter(['a', '', 'c'], static fn(string $value): bool => $value !== '');

        $map = new $fqcn(values: ['second' => 'b', 'first' => 'a'], listOnly: $filtered);
        $this->assertSame(
            expected: '{"values":{"second":"b","first":"a"},"listOnly":["a","c"]}',
            actual: (string)json_encode((new DtoNormalizer())->toArray($map)),
            message: 'the map branch keeps its keys, the all-array union is still reindexed',
        );

        $list = new $fqcn(values: ['a', 'c'], listOnly: []);
        $this->assertSame(
            expected: '{"values":["a","c"],"listOnly":[]}',
            actual: (string)json_encode((new DtoNormalizer())->toArray($list)),
            message: 'the list branch of the same property still goes out as a JSON array',
        );
    }

    /**
     * The shape of a union branch is read off the SCHEMA, and a schema nests: a branch can be another
     * union, an `allOf` wrapping one, or a `$ref` to either. Every one of these resolves to the same
     * answer the flat case gives — all branches say `type: array` and the property is reindexed as a
     * list, one branch says otherwise and it goes out raw.
     *
     * Each property below is a bare `?array` in PHP, so the PHP type says "list" for all of them: the
     * schema walk is the only thing that separates them, and a map value proves which way it went —
     * reindexing turns `{"second":"b"}` into `["b"]` and the keys are gone.
     *
     * `Cyclic` is the one that cannot be answered: it is a union that names itself. The walk stops on
     * the repeat, and the property falls to raw — the safe side. Without that stop the generator does
     * not produce a wrong file, it never produces one at all (the recursion exhausts memory), so this
     * schema is here as much for the generation as for the assertion.
     */
    public function testUnionWireShapeIsResolvedThroughNestedUnionsAllOfAndRefs(): void
    {
        $listBranch = ['type' => 'array', 'items' => ['type' => 'string']];
        $mapBranch = ['type' => 'object', 'additionalProperties' => ['type' => 'string']];

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'ArrayAlias' => ['type' => 'array', 'items' => ['type' => 'string']],
                'FreeForm' => ['type' => 'object', 'additionalProperties' => true],
                // A union that names itself: the walk must stop instead of following it forever.
                'Cyclic' => ['anyOf' => [['$ref' => '#/components/schemas/Cyclic'], $listBranch]],
                'Shapes' => [
                    'type' => 'object',
                    'properties' => [
                        // Raw: the nested union admits an object.
                        'nestedMixed' => ['anyOf' => [$listBranch, ['anyOf' => [$listBranch, $mapBranch]]]],
                        // List: every branch, at every level, says `type: array`.
                        'nestedAllArrays' => ['anyOf' => [$listBranch, ['anyOf' => [$listBranch, $listBranch]]]],
                        // Raw: `allOf` wrapping a single union IS that union.
                        'allOfWrapped' => ['allOf' => [['anyOf' => [$listBranch, $mapBranch]]]],
                        // List: the `$ref` resolves to an array alias.
                        'refToArrayAlias' => ['anyOf' => [['$ref' => '#/components/schemas/ArrayAlias'], $listBranch]],
                        // Raw: the `$ref` resolves to a free-form object, which is a map.
                        'refToFreeForm' => ['anyOf' => [['$ref' => '#/components/schemas/FreeForm'], $listBranch]],
                        // List: a `type: null` branch adds null, and says nothing about the shape.
                        'nullBranch' => ['anyOf' => [$listBranch, ['type' => 'null']]],
                        // List: so does the OpenAPI 3.0 `{nullable: true}` spelling of the same branch.
                        'nullableIdiom' => ['anyOf' => [$listBranch, ['nullable' => true]]],
                        // List: an OAS 3.1 type union whose only non-null member is `array`.
                        'typeListWithNull' => ['anyOf' => [
                            ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                            $listBranch,
                        ]],
                        // Raw: the same spelling next to a map branch.
                        'typeListMixed' => ['anyOf' => [
                            ['type' => ['array'], 'items' => ['type' => 'string']],
                            $mapBranch,
                        ]],
                        // Raw: the branch is a union that names itself, so its shape is unknowable.
                        'cyclicRef' => ['anyOf' => [['$ref' => '#/components/schemas/Cyclic'], $listBranch]],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'UnionWireShapeRecursionNs', 'Shapes');

        /** @var array<int|string, string> $holes */
        $holes = array_filter(['a', '', 'c'], static fn(string $value): bool => $value !== '');
        $map = ['second' => 'b', 'first' => 'a'];

        $dto = new $fqcn(
            nestedMixed: $map,
            nestedAllArrays: $holes,
            allOfWrapped: $map,
            refToArrayAlias: $holes,
            refToFreeForm: $map,
            nullBranch: $holes,
            nullableIdiom: $holes,
            typeListWithNull: $holes,
            typeListMixed: $map,
        );

        $this->assertSame(
            expected: '{"nestedMixed":{"second":"b","first":"a"},"nestedAllArrays":["a","c"],'
            . '"allOfWrapped":{"second":"b","first":"a"},"refToArrayAlias":["a","c"],'
            . '"refToFreeForm":{"second":"b","first":"a"},"nullBranch":["a","c"],'
            . '"nullableIdiom":["a","c"],"typeListWithNull":["a","c"],'
            . '"typeListMixed":{"second":"b","first":"a"}}',
            actual: (string)json_encode((new DtoNormalizer())->toArray($dto)),
            message: 'nested unions, allOf wrappers and $refs resolve to the same answer the flat case gives',
        );

        // The self-referential union generated at all, and its property is raw.
        $cyclic = new $fqcn(cyclicRef: $map);
        $this->assertSame(
            expected: '{"cyclicRef":{"second":"b","first":"a"}}',
            actual: (string)json_encode((new DtoNormalizer())->toArray($cyclic)),
        );
    }

    /**
     * Every message this package writes about a field ends in a full stop — including the ones the
     * deserializer builds itself.
     *
     * The convention is stated in `DtoValidator::finalizeMessage()` ("the full stop is unconditional")
     * and was applied to the validator's own output in 2.15.6, but seven messages built inside the
     * deserializer never passed through it: a date, a date-time, an empty date, a nested DTO given a
     * scalar, and two discriminator failures. They reach the client in the SAME list as the finalised
     * ones — `hydrateFast()` rethrows whatever the cast closure collected, joined by newlines — so one
     * response could read `param "count" expects int, got string.` on one line and
     * `… got "nonsense"` on the next.
     *
     * The assertion is deliberately mechanical: EVERY line of the message must end in a full stop.
     * The expected fragment is asserted too, so an empty or unrelated message cannot pass the shape
     * check by accident.
     *
     * @param array<string, mixed> $payload
     * @param string $namespaceSuffix one namespace per case: the classes are require'd into the
     *        running process, and the same name cannot be declared twice
     */
    #[DataProvider('deserializerMessageCases')]
    public function testEveryDeserializerMessageEndsInAFullStop(
        array $payload,
        string $expectedFragment,
        string $namespaceSuffix,
    ): void {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Leaf' => [
                    'type' => 'object',
                    'required' => ['title'],
                    'properties' => ['title' => ['type' => 'string']],
                ],
                'Holder' => [
                    'type' => 'object',
                    'required' => ['count', 'day', 'moment', 'leaf', 'rows'],
                    'properties' => [
                        'count' => ['type' => 'integer'],
                        'day' => ['type' => 'string', 'format' => 'date'],
                        'moment' => ['type' => 'string', 'format' => 'date-time'],
                        'leaf' => ['$ref' => '#/components/schemas/Leaf'],
                        'rows' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Leaf']],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'MessageShapeNs' . $namespaceSuffix, 'Holder');

        try {
            (new DtoDeserializer())->deserialize(
                request: $this->jsonPostRequest((string)json_encode($payload)),
                dtoClass: $fqcn,
            );
            $this->fail('the payload was accepted: ' . (string)json_encode($payload));
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
            $this->assertStringContainsString($expectedFragment, $message);

            foreach (explode("\n", $message) as $line) {
                $this->assertStringEndsWith('.', $line, 'unfinalised message: ' . $line);
            }
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function deserializerMessageCases(): array
    {
        $valid = [
            'count' => 1,
            'day' => '2026-03-10',
            'moment' => '2026-03-10T12:00:00+00:00',
            'leaf' => ['title' => 't'],
            'rows' => [],
        ];

        return [
            // Already finalised before this change — the control.
            'wrong scalar type' => [['count' => 'x'] + $valid, 'param "count" must be of type integer.', 'Scalar'],
            'unparsable date' => [['day' => 'nonsense'] + $valid, 'param "day" must match format date.', 'Date'],
            'empty date' => [['day' => ''] + $valid, 'param "day" must match format date.', 'EmptyDate'],
            'unparsable date-time' => [['moment' => 'nonsense'] + $valid, 'param "moment" must match format date-time.', 'DateTime'],
            'nested DTO given a scalar' => [['leaf' => 'oops'] + $valid, 'param "leaf" must be of type object.', 'Nested'],
            'array item given a scalar' => [['rows' => ['oops']] + $valid, 'param "rows".0 must be of type object.', 'Item'],
            // Two failures at once: the list is where a missing full stop showed.
            'two failures in one list' => [
                ['count' => 'x', 'day' => 'nonsense'] + $valid,
                'param "count" must be of type integer.',
                'TwoFailures',
            ],
        ];
    }

    /**
     * An `allOf` child hydrates the properties it INHERITS exactly like the base does.
     *
     * The child extends the class the composition resolved to, and every generated property is
     * private, which `ReflectionClass::hasProperty()` does not see through inheritance. The
     * deserializer reads the item type of an array off the property's docblock, so on a child that
     * lookup came back empty and the elements were handed to the constructor as `json_decode()`
     * produced them: a string where the DTO declares an enum, a `stdClass` where it declares a DTO,
     * a string where it declares a date. The tracking flags failed the same way — the `…Provided`
     * property was not found, never reset, and `isXProvided()` answered true for a field the
     * payload never carried, which is the more dangerous half: it makes an absent field look sent.
     *
     * An empty array hides all of it, which is why this went out on a stand with green tests.
     */
    public function testAllOfChildHydratesInheritedArrayItemsAndTrackingFlags(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Source' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                'Tag' => [
                    'type' => 'object',
                    'required' => ['label'],
                    'properties' => ['label' => ['type' => 'string']],
                ],
                'Base' => [
                    'type' => 'object',
                    'required' => ['sources', 'tags', 'stamps', 'matrix'],
                    'properties' => [
                        'sources' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Source']],
                        'tags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']],
                        'stamps' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time']],
                        'matrix' => ['type' => 'array', 'items' => [
                            'type' => 'array',
                            'items' => ['$ref' => '#/components/schemas/Tag'],
                        ]],
                        'optionalFlagField' => ['type' => 'integer'],
                    ],
                ],
                'Child' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Base'],
                    [
                        'type' => 'object',
                        'required' => ['extra'],
                        'properties' => ['extra' => ['type' => 'integer']],
                    ],
                ]],
            ]],
        ];
        $baseFqcn = $this->generateFromInlineSpec($spec, 'AllOfInheritanceNs', 'Base');
        $childFqcn = 'AllOfInheritanceNs\Child';
        $tagFqcn = 'AllOfInheritanceNs\Tag';
        $sourceFqcn = 'AllOfInheritanceNs\Source';

        $body = [
            'sources' => ['crimson'],
            'tags' => [['label' => 'a']],
            'stamps' => ['2026-01-01T00:00:00+00:00'],
            'matrix' => [[['label' => 'b']]],
        ];

        $deserializer = new DtoDeserializer();

        // The base is the control: it always worked, and must keep working.
        foreach ([$baseFqcn => $body, $childFqcn => $body + ['extra' => 1]] as $fqcn => $payload) {
            /** @var class-string<GeneratedDtoInterface> $fqcn */
            $dto = $deserializer->deserialize(
                request: $this->jsonPostRequest((string)json_encode($payload)),
                dtoClass: $fqcn,
            );
            $label = (new ReflectionClass($fqcn))->getShortName();

            $this->assertContainsOnlyInstancesOf($sourceFqcn, $dto->getSources(), $label . ': enum items');
            $this->assertContainsOnlyInstancesOf($tagFqcn, $dto->getTags(), $label . ': DTO items');
            $this->assertContainsOnlyInstancesOf(
                className: DateTimeImmutable::class,
                haystack: $dto->getStamps(),
                message: $label . ': date-time items',
            );
            $this->assertContainsOnlyInstancesOf($tagFqcn, $dto->getMatrix()[0], $label . ': nested DTO items');

            // Not sent, so the flag must say so — a false true here is an absent field reported as sent.
            $this->assertFalse($dto->isOptionalFlagFieldProvided(), $label . ': flag for an absent field');

            $sent = $deserializer->deserialize(
                request: $this->jsonPostRequest((string)json_encode($payload + ['optionalFlagField' => 7])),
                dtoClass: $fqcn,
            );
            $this->assertTrue($sent->isOptionalFlagFieldProvided(), $label . ': flag for a sent field');
            $this->assertSame(7, $sent->getOptionalFlagField(), $label . ': the sent value');
        }
    }

    /**
     * A null the document allows below the first container keeps its `?` in the declaration. 2.15.59
     * dropped it two containers deep and wrote the inline map of nullable lists as `mixed` values.
     */
    public function testANestedNullKeepsItsMarkInTheDeclaration(): void
    {
        $nullableStrings = ['type' => ['string', 'null']];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Nested' => [
                    'type' => 'object',
                    'required' => ['rows', 'oldRows', 'amounts', 'cube', 'byKey'],
                    'properties' => [
                        'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $nullableStrings]],
                        'oldRows' => [
                            'type' => 'array',
                            'items' => ['type' => 'array', 'items' => ['type' => 'string', 'nullable' => true]],
                        ],
                        'amounts' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => ['number', 'null']]]],
                        'cube' => [
                            'type' => 'array',
                            'items' => ['type' => 'array', 'items' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']]],
                        ],
                        'byKey' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'NestedNullNs', 'Nested');

        $source = (string)file_get_contents($this->outputDirectory . '/Nested.php');
        $this->assertStringContainsString('@param array<array<?string>> $rows', $source);
        $this->assertStringContainsString('@param array<array<?string>> $oldRows', $source);
        $this->assertStringContainsString('@param array<array<float|int|null>> $amounts', $source);
        $this->assertStringContainsString('@param array<array<?array<string>>> $cube', $source);
        $this->assertStringContainsString('@param array<string, ?array<string>> $byKey', $source);

        $valid = '{"rows":[["a",null]],"oldRows":[[null]],"amounts":[[1.5,null]],"cube":[[null,["a"]]],'
            . '"byKey":{"a":null,"b":["x"]}}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
        $this->assertSame([], (new DtoNormalizer())->validate($dto));
        $this->assertSame($valid, (string)json_encode((new DtoNormalizer())->toArray($dto)));
    }

    /**
     * A container inside a container, and the two things that were true of it: the DECLARATION named a
     * type nothing delivered, and the CONSTRAINTS named nothing at all.
     *
     * Nothing is materialized below the first level of items — no DTO, no enum class — so
     * `array<array<StrEnum>>` was a promise the hydrator never kept (the values stayed strings) and
     * `array<array<Tag>>` one it kept even less (a `stdClass` from `json_decode()`). Both spellings
     * now declare `mixed`, and the enum members ride in the constraints instead, where the value can
     * actually be checked. A nested SCALAR keeps its type, because JSON already delivers it.
     */
    public function testNestedContainerDeclarationsAreHonestAndItsValuesAreChecked(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Kind' => ['type' => 'string', 'enum' => ['a', 'b']],
                'Tag' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'integer', 'minimum' => 5]],
                ],
                'Nested' => [
                    'type' => 'object',
                    'required' => ['matrix', 'byKey', 'kindRows', 'tagRows'],
                    'properties' => [
                        'matrix' => [
                            'type' => 'array',
                            'items' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
                        ],
                        'byKey' => [
                            'type' => 'object',
                            'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'kindRows' => [
                            'type' => 'array',
                            'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Kind']],
                        ],
                        'tagRows' => [
                            'type' => 'array',
                            'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']],
                        ],
                    ],
                ],
            ]],
        ];
        $fqcn = $this->generateFromInlineSpec($spec, 'NestedContainerNs', 'Nested');

        $source = (string)file_get_contents($this->outputDirectory . '/Nested.php');
        // Every declaration two deep says what is really there, which is the JSON value: nothing casts
        // at this depth, so a date and an enum member are both the `string` the payload carried, and
        // an enum's own $ref resolves to its backing type rather than to the class it would have been
        // one level up.
        $this->assertStringContainsString('@param array<array<int>> $matrix', $source);
        $this->assertStringContainsString('@param array<string, array<string>> $byKey', $source);
        $this->assertStringContainsString('@param array<array<string>> $kindRows', $source);
        // An OBJECT two deep IS hydrated as of 2.15.7, so the class is what is true of it. Before
        // that the value was the `stdClass` `json_decode()` produced and `mixed` was the only honest
        // answer; naming `Tag` while holding a `stdClass` is the lie 2.15.4 removed, and the name
        // came back only once the value did.
        $this->assertStringContainsString('@param array<array<Tag>> $tagRows', $source);
        // No class is synthesized down there — one that nothing references would still be written out.
        $this->assertSame(
            expected: ['Kind.php', 'Nested.php', 'Tag.php'],
            actual: array_map('basename', glob($this->outputDirectory . '/*.php') ?: []),
        );

        $valid = '{"matrix":[[1,2],[3]],"byKey":{"a":["x"]},"kindRows":[["a"]],"tagRows":[[{"id":9}]]}';
        $dto = (new DtoDeserializer())->deserialize($this->jsonPostRequest($valid), $fqcn);
        $this->assertSame([[1, 2], [3]], $dto->getMatrix());
        $this->assertSame(['a' => ['x']], $dto->getByKey());
        // The value the declaration names, not the `stdClass` it used to be.
        $this->assertInstanceOf('NestedContainerNs\Tag', $dto->getTagRows()[0][0]);
        // A nested SCALAR is untouched by that: it was already the value it claims to be, and moving
        // its report to the cast would have reworded a message consumers have had for three releases.
        $this->assertSame('a', $dto->getKindRows()[0][0]);
        $this->assertSame([], (new DtoNormalizer())->validate($dto));
        $this->assertSame(
            expected: $valid,
            actual: (string)json_encode((new DtoNormalizer())->toArray($dto)),
            message: 'a nested list must not turn into a map on the way out, nor a nested map into a list',
        );

        // THE case that passed in silence: a member the enum does not have, two containers deep.
        $cases = [
            '{"matrix":[[1]],"byKey":{"a":["x"]},"kindRows":[["zzz"]],"tagRows":[[{"id":9}]]}'
                => 'kindRows".0.0 must be one of: "a", "b"',
            '{"matrix":[[-1]],"byKey":{"a":["x"]},"kindRows":[["a"]],"tagRows":[[{"id":9}]]}'
                => 'matrix".0.0 must be greater than or equal to 0',
            '{"matrix":[[1]],"byKey":{"a":[7]},"kindRows":[["a"]],"tagRows":[[{"id":9}]]}'
                => 'byKey".a.0 must be of type string',
            // And the wire shape of the container itself, which the item cast owns.
            '{"matrix":[1],"byKey":{"a":["x"]},"kindRows":[["a"]],"tagRows":[[{"id":9}]]}'
                => 'param "matrix".0 must be of type array',
            // A `$ref`ed OBJECT two containers deep, reported by the wire schema: the property is quoted,
            // what lies below it follows — `param "a".0.0.id`, as every level is named since 5.0.
            // All three used to pass in silence: the emitted
            // constraint stopped at `items => ['type' => 'array']` because `$ref` is not a constraint
            // keyword, and even once it did not, `DtoValidator` skipped every object keyword for a
            // value that was not a generated DTO. 2.15.5 closed the checking; 2.15.7 made the value
            // the DTO the declaration names.
            '{"matrix":[[1]],"byKey":{"a":["x"]},"kindRows":[["a"]],"tagRows":[[{"id":1}]]}'
                => 'param "tagRows".0.0.id must be greater than or equal to 5',
            '{"matrix":[[1]],"byKey":{"a":["x"]},"kindRows":[["a"]],"tagRows":[[{}]]}'
                => 'param "tagRows".0.0.id is required',
            '{"matrix":[[1]],"byKey":{"a":["x"]},"kindRows":[["a"]],"tagRows":[["zzz"]]}'
                => 'param "tagRows".0.0 must be of type object',
        ];

        foreach ($cases as $json => $expected) {
            try {
                (new DtoDeserializer())->deserialize($this->jsonPostRequest($json), $fqcn);
                $this->fail(sprintf('%s was accepted', $json));
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage(), $json);
            }
        }
    }
}
