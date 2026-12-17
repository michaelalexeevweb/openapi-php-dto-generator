<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use BackedEnum;
use FilesystemIterator;
use Illuminate\Routing\Route;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use JsonSerializable;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Stringable;

/**
 * The generated `rules()` driven through the REAL `illuminate/validation` validator.
 *
 * Asserting the emitted source only proves we wrote what we meant to write; it does not prove Laravel
 * agrees. Every case below feeds one valid and one invalid payload to a real `Validator` built from
 * the generated rules, and demands that the verdicts differ — a rule that accepts everything would
 * otherwise pass unnoticed.
 *
 * No Laravel application is booted: a `Factory` over an `ArrayLoader` translator is all the validator
 * needs.
 */
final class LaravelRulesEnforcementTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-laravel-rules';

        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outputDirectory . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                foreach (glob($entry . '/*.php') ?: [] as $nested) {
                    @unlink($nested);
                }
                @rmdir($entry);
                continue;
            }
            @unlink($entry);
        }
        @rmdir($this->outputDirectory);
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('contactContainerProvider')]
    public function testReferencedContactUnionKeepsBranchValidation(string $key, array $propertySchema): void
    {
        $schemas = [
            'Contact' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/EmailContact'],
                    ['$ref' => '#/components/schemas/PhoneContact'],
                ],
                'discriminator' => [
                    'propertyName' => 'type',
                    'mapping' => [
                        'email' => '#/components/schemas/EmailContact',
                        'phone' => '#/components/schemas/PhoneContact',
                    ],
                ],
            ],
        ];
        foreach (['email', 'phone'] as $type) {
            $schemas[ucfirst($type) . 'Contact'] = [
                'type' => 'object',
                'required' => ['type', 'value'],
                'additionalProperties' => false,
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => [$type]],
                    'value' => $type === 'email'
                        ? ['type' => 'string', 'format' => 'email']
                        : ['type' => 'string', 'pattern' => '^\+?[0-9]{7,15}$'],
                ],
            ];
        }
        $schemas['Contacts'] = ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Contact']];
        $fqcn = $this->generateProbe(
            key: 'referenced-contact-union-' . $key,
            propertySchema: $propertySchema,
            extraSchemas: $schemas,
        );
        $rules = call_user_func([$fqcn, 'rules']);
        $email = ['type' => 'email', 'value' => 'a@example.com'];
        $valid = ['f' => match ($key) {
            'object' => $email,
            'map' => ['primary' => $email],
            default => [$email, ['type' => 'phone', 'value' => '+421905531575']],
        }];
        $validator = $this->validatorFactory()->make($valid, $rules);
        call_user_func([$fqcn, 'withValidator'], $validator);
        self::assertTrue($validator->passes(), json_encode($validator->errors()->all()));
        $dto = call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        self::assertSame($valid, json_decode(json_encode($dto->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));

        foreach (
            [
                ['type' => 'email', 'value' => 'invalid'],
                ['type' => 'phone', 'value' => 'invalid'],
                ['type' => 'email'],
                ['type' => 'website', 'value' => 'a@example.com'],
                ['type' => 'email', 'value' => 'a@example.com', 'extra' => true],
            ] as $contact
        ) {
            $validator = $this->validatorFactory()->make(['f' => match ($key) {
                'object' => $contact,
                'map' => ['primary' => $contact],
                default => [$contact],
            }], $rules);
            call_user_func([$fqcn, 'withValidator'], $validator);
            self::assertTrue($validator->fails(), json_encode($contact));
        }
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function contactContainerProvider(): array
    {
        $ref = ['$ref' => '#/components/schemas/Contact'];

        return [
            'list' => ['list', ['type' => 'array', 'items' => $ref]],
            'alias' => ['alias', ['$ref' => '#/components/schemas/Contacts']],
            'object' => ['object', $ref],
            'map' => ['map', ['type' => 'object', 'additionalProperties' => $ref]],
        ];
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('arrayAliasProvider')]
    public function testReferencedArrayAliasKeepsContainerAndItemValidation(string $key, array $propertySchema): void
    {
        $fqcn = $this->generateProbe(key: 'array-alias-' . $key, propertySchema: $propertySchema, extraSchemas: [
            'Emails' => [
                'type' => 'array',
                'nullable' => true,
                'minItems' => 1,
                'maxItems' => 2,
                'uniqueItems' => true,
                'items' => ['type' => 'string', 'format' => 'email'],
            ],
        ]);
        $rules = call_user_func([$fqcn, 'rules']);
        foreach ([null, ['a@example.com'], ['a@example.com', 'b@example.com']] as $value) {
            $payload = ['f' => $key === 'nested' && $value !== null ? [$value] : $value];
            $validator = $this->validatorFactory()->make($payload, $rules);
            if (method_exists($fqcn, 'withValidator')) {
                call_user_func([$fqcn, 'withValidator'], $validator);
            }
            self::assertTrue($validator->passes(), json_encode($validator->errors()->all()));
            $dto = call_user_func([$fqcn, 'fromValidated'], $validator->validated());
            self::assertSame($payload, $dto->toArray());
        }
        foreach (['wrong', 1, ['primary' => 'a@example.com'], [], ['invalid'], ['a@example.com', 'a@example.com'], ['a@example.com', 'b@example.com', 'c@example.com']] as $value) {
            $validator = $this->validatorFactory()->make(['f' => $key === 'nested' ? [$value] : $value], $rules);
            if (method_exists($fqcn, 'withValidator')) {
                call_user_func([$fqcn, 'withValidator'], $validator);
            }
            self::assertTrue($validator->fails(), json_encode($value));
        }
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function arrayAliasProvider(): array
    {
        $ref = ['$ref' => '#/components/schemas/Emails'];

        return [
            'ref' => ['ref', $ref],
            'allOf' => ['allOf', ['allOf' => [$ref]]],
            'nested' => ['nested', ['type' => 'array', 'nullable' => true, 'items' => $ref]],
        ];
    }

    private function validatorFactory(): Factory
    {
        return new Factory(new Translator(new ArrayLoader(), 'en'));
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @param array<string, array<string, mixed>> $extraSchemas
     * @return class-string
     */
    private function generateProbe(string $key, array $propertySchema, array $extraSchemas = []): string
    {
        $namespace = 'LvRule' . substr(md5($key), 0, 10);
        $target = $this->outputDirectory . '/' . $namespace;
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => $propertySchema],
                    ],
                ] + $extraSchemas,
            ],
        ];

        (new GenerateDtoCommand())->generateFromArray($spec, $target, $namespace, 'laravel');

        spl_autoload_register(static function (string $class) use ($target, $namespace): void {
            if (!str_starts_with($class, $namespace . '\\')) {
                return;
            }
            $file = $target . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        /** @var class-string $fqcn */
        $fqcn = $namespace . '\Probe';

        return $fqcn;
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @param array<string, mixed> $valid
     * @param array<string, mixed> $invalid
     * @param array<string, array<string, mixed>> $extraSchemas
     */
    #[DataProvider('keywordProvider')]
    public function testGeneratedRulesAcceptTheValidPayloadAndRejectTheInvalidOne(
        string $key,
        array $propertySchema,
        array $valid,
        array $invalid,
        array $extraSchemas,
    ): void {
        $fqcn = $this->generateProbe($key, $propertySchema, $extraSchemas);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $factory = $this->validatorFactory();

        $this->assertTrue(
            condition: $factory->make($valid, $rules)->passes(),
            message: sprintf(
                "%s: the valid payload must pass\n rules: %s\n errors: %s",
                $key,
                // A rule OBJECT is Stringable only on newer Laravel (Rules\Enum is not on 11.1): its class names it.
                json_encode(array_map(
                    callback: static fn(array $set): array => array_map(
                        callback: static fn(mixed $rule): string => $rule instanceof Stringable || !is_object($rule) ? (string)$rule : $rule::class,
                        array: $set,
                    ),
                    array: $rules,
                )),
                json_encode($factory->make($valid, $rules)->errors()->all()),
            ),
        );

        $this->assertTrue(
            condition: $factory->make($invalid, $rules)->fails(),
            message: sprintf('%s: the invalid payload must fail (rules that accept everything are useless)', $key),
        );
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, array<string, mixed>>}>
     */
    public static function keywordProvider(): array
    {
        $tag = ['Tag' => [
            'type' => 'object',
            'required' => ['name'],
            'properties' => ['name' => ['type' => 'string', 'minLength' => 2]],
        ]];
        $shade = ['Shade' => ['type' => 'string', 'enum' => ['red', 'blue']]];
        $nullableShade = ['oneOf' => [['$ref' => '#/components/schemas/Shade'], ['type' => 'null']]];

        $cases = [
            // schema, valid payload, invalid payload, extra schemas
            'type string' => [['type' => 'string'], ['f' => 'a'], ['f' => 5], []],
            'type integer' => [['type' => 'integer'], ['f' => 5], ['f' => 'nope'], []],
            'type number' => [['type' => 'number'], ['f' => 1.5], ['f' => 'nope'], []],
            'type boolean' => [['type' => 'boolean'], ['f' => true], ['f' => 'nope'], []],
            'minLength' => [['type' => 'string', 'minLength' => 3], ['f' => 'abc'], ['f' => 'ab'], []],
            'maxLength' => [['type' => 'string', 'maxLength' => 2], ['f' => 'ab'], ['f' => 'abc'], []],
            'minimum' => [['type' => 'integer', 'minimum' => 3], ['f' => 3], ['f' => 2], []],
            'maximum' => [['type' => 'integer', 'maximum' => 3], ['f' => 3], ['f' => 4], []],
            'multipleOf' => [['type' => 'integer', 'multipleOf' => 3], ['f' => 6], ['f' => 7], []],
            // A `|` inside the pattern is why the rule list must never be a pipe string.
            'pattern with a pipe' => [
                ['type' => 'string', 'pattern' => '^(a|b)$'],
                ['f' => 'b'],
                ['f' => 'c'],
                [],
            ],
            'enum' => [['type' => 'string', 'enum' => ['a', 'b']], ['f' => 'a'], ['f' => 'z'], []],
            // A value containing a comma is why `in:a,b` is not used.
            'enum with a comma' => [
                ['type' => 'string', 'enum' => ['a,b', 'c']],
                ['f' => 'a,b'],
                ['f' => 'a'],
                [],
            ],
            'format email' => [['type' => 'string', 'format' => 'email'], ['f' => 'a@b.co'], ['f' => 'nope'], []],
            'format uuid' => [
                ['type' => 'string', 'format' => 'uuid'],
                ['f' => '7f8d4c22-3d1f-4b6e-9c5a-2b1d3e4f5a6b'],
                ['f' => 'nope'],
                [],
            ],
            'format ipv4' => [['type' => 'string', 'format' => 'ipv4'], ['f' => '1.2.3.4'], ['f' => '999.1.1.1'], []],
            'format date' => [['type' => 'string', 'format' => 'date'], ['f' => '2026-03-10'], ['f' => '2026-13-45'], []],
            'format date-time' => [
                ['type' => 'string', 'format' => 'date-time'],
                ['f' => '2026-03-10T12:00:00+00:00'],
                ['f' => 'yesterday'],
                [],
            ],
            'format date-time with microseconds' => [
                ['type' => 'string', 'format' => 'date-time'],
                ['f' => '2026-03-10T12:00:00.123456+03:00'],
                ['f' => 'nope'],
                [],
            ],
            'array of scalars' => [
                ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
                ['f' => [1, 2]],
                ['f' => [1, -1]],
                [],
            ],
            'minItems' => [
                ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 2],
                ['f' => ['a', 'b']],
                ['f' => ['a']],
                [],
            ],
            // `array` alone accepts an associative array; `list` is what says "JSON array".
            'array rejects an object' => [
                ['type' => 'array', 'items' => ['type' => 'string']],
                ['f' => ['a']],
                ['f' => ['k' => 'a']],
                [],
            ],
            'nested dto property' => [
                ['$ref' => '#/components/schemas/Tag'],
                ['f' => ['name' => 'php']],
                ['f' => ['name' => 'p']],
                $tag,
            ],
            'list of dtos' => [
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']],
                ['f' => [['name' => 'php'], ['name' => 'api']]],
                ['f' => [['name' => 'php'], ['name' => 'x']]],
                $tag,
            ],
            'map values' => [
                ['type' => 'object', 'additionalProperties' => ['type' => 'integer', 'minimum' => 5]],
                ['f' => ['a' => 9]],
                ['f' => ['a' => 1]],
                [],
            ],
            'required field missing' => [['type' => 'string'], ['f' => 'a'], [], []],
            // A nullable `$ref` enum carries no inline `enum` for the interpreter: `Rule::enum` is the
            // only check of the member, and without it `"x"` reached the hydrator as a ValueError.
            'nullable enum ref member' => [$nullableShade, ['f' => 'red'], ['f' => 'x'], $shade],
            'nullable enum ref null' => [$nullableShade, ['f' => null], ['f' => 'x'], $shade],
        ];

        // The case name is also the namespace seed, so it is threaded through as the first argument.
        $provided = [];
        foreach ($cases as $key => [$schema, $valid, $invalid, $extra]) {
            $provided[$key] = [$key, $schema, $valid, $invalid, $extra];
        }

        return $provided;
    }

    /**
     * A response built in code keeps every optional field it was given: the constructor counts an
     * argument that differs from its default as provided, and `withProvided()` names one that does not.
     * A property the schema lets be null is written either way, null included, as in Symfony mode — a
     * builder passing `photo: null` lost the key before 2.15.83.
     */
    public function testAHandBuiltDtoSerializesTheFieldsItWasGiven(): void
    {
        $fqcn = $this->generateProbeClass(namespace: 'LvRuleHandBuilt', schema: [
            'type' => 'object',
            'required' => ['id'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'url' => ['type' => ['string', 'null']],
                'note' => ['type' => ['string', 'null']],
                'tag' => ['type' => 'string'],
                'rank' => ['type' => 'integer', 'default' => 1],
            ],
        ]);

        $dto = new $fqcn(id: 1, url: 'https://example.test', tag: 'x');
        $this->assertSame(['id' => 1, 'url' => 'https://example.test', 'note' => null, 'tag' => 'x', 'rank' => 1], $dto->toArray());
        $this->assertSame(['id' => 1, 'url' => null, 'note' => null, 'rank' => 1], (new $fqcn(id: 1, url: null))->toArray());
        $this->assertSame(
            expected: ['id' => 1, 'url' => null, 'note' => null, 'rank' => 1],
            actual: (new $fqcn(id: 1, rank: 1))->toArray(),
            message: 'an argument equal to its default is written: the value is known either way',
        );
        // A request keeps its exact presence: the default was not sent, and neither were the nullables
        // (before 3.0 they were written as null either way).
        $this->assertSame(['id' => 1], call_user_func([$fqcn, 'fromValidated'], ['id' => 1])->toArray());
        $this->assertSame(['id' => 1, 'note' => null], call_user_func([$fqcn, 'fromValidated'], ['id' => 1, 'note' => null])->toArray());
    }

    /**
     * An error about the object itself carries a key a client can use and no leading space: the
     * undeclared or the dependent property it names, else `payload`.
     */
    public function testObjectLevelErrorsHaveAKeyAndAWholeSentence(): void
    {
        $fqcn = $this->generateProbeClass(namespace: 'LvRuleObjectErrors', schema: [
            'type' => 'object',
            'additionalProperties' => false,
            'minProperties' => 1,
            'dependentRequired' => ['code' => ['region']],
            'properties' => ['code' => ['type' => 'string'], 'region' => ['type' => 'string']],
        ]);
        $factory = $this->validatorFactory();
        $errors = static function (string $json) use ($factory, $fqcn): array {
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$fqcn, 'rules']);
            $validator = $factory->make(json_decode($json, true), $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, $json);

            return $validator->errors()->toArray();
        };

        $this->assertSame(['bad' => ['payload has additional property "bad" which is not allowed.']], $errors('{"bad":1}'));
        $this->assertSame(['payload' => ['payload must have at least 1 property.']], $errors('{}'));
        $this->assertSame(['region' => ['field "region" is required when code is present.']], $errors('{"code":"a"}'));
    }

    /**
     * A blank string is checked by a validator of its own, which knows the field only by the name it is
     * handed. It gets the name the outer validator would print — snake-cased into words, or the custom
     * attribute a caller set — so `""` and `"tomorrow"` read the same.
     */
    public function testABlankStringErrorNamesTheFieldLikeAnyOtherError(): void
    {
        $fqcn = $this->generateProbeClass(namespace: 'LvRuleBlankAttribute', schema: [
            'type' => 'object',
            'required' => ['startDate', 'endDate'],
            'properties' => ['startDate' => ['type' => 'string', 'format' => 'date'], 'endDate' => ['type' => 'string', 'format' => 'date']],
        ]);
        $loader = new ArrayLoader();
        $loader->addMessages('en', 'validation', ['date_format' => 'The :attribute field must match the format :format.']);
        $factory = new Factory(new Translator($loader, 'en'));
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $errors = static fn(array $data): array => $factory->make($data, $rules, [], ['endDate' => 'last day'])->errors()->toArray();

        $expected = [
            'startDate' => ['field "startDate" must match format date.'],
            'endDate' => ['field "endDate" must match format date.'],
        ];
        $this->assertSame($expected, $errors(['startDate' => 'tomorrow', 'endDate' => 'tomorrow']));
        $this->assertSame($expected, $errors(['startDate' => '', 'endDate' => ' ']));
    }

    /**
     * @param array<string, mixed> $schema
     * @return class-string
     */
    private function generateProbeClass(string $namespace, array $schema): string
    {
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);
        (new GenerateDtoCommand())->generateFromArray(
            openApi: ['openapi' => '3.1.0', 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => ['Probe' => $schema]]],
            outputDirectory: $target,
            namespace: $namespace,
            mode: 'laravel',
        );
        require_once $target . '/Probe.php';

        /** @var class-string $fqcn */
        $fqcn = $namespace . '\Probe';

        return $fqcn;
    }

    /**
     * A path, header or cookie parameter is not in Laravel's validation data — only the query and the
     * body are. The generated FormRequest brings them in, or its `present` rule refused every request;
     * and the string the wire carries hydrates into the declared `int`.
     */
    public function testAFormRequestValidatesPathHeaderAndCookieParameters(): void
    {
        $namespace = 'LvRuleParams';
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);
        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/widgets/{id}' => ['get' => [
                'operationId' => 'getWidget',
                'parameters' => [
                    ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]],
                    ['name' => 'X-Batch', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'integer']],
                    ['name' => 'flavour', 'in' => 'cookie', 'required' => true, 'schema' => ['type' => 'string', 'minLength' => 2]],
                ],
                'responses' => ['200' => ['description' => 'OK']],
            ]]],
        ], outputDirectory: $target, namespace: $namespace, mode: 'laravel');
        if (!class_exists(\Illuminate\Foundation\Http\FormRequest::class)) {
            require_once __DIR__ . '/Stub/form-request.php';
        }
        $files = glob($target . '/*QueryParams*.php') ?: [];
        foreach ($files as $file) {
            require_once $file;
        }
        $dtoClass = $namespace . '\\' . basename((string)current(array_filter($files, static fn(string $f): bool => !str_contains($f, 'FormRequest'))), '.php');
        $formRequestClass = $dtoClass . 'FormRequest';

        $request = function (string $uri, array $headers, array $cookies) use ($formRequestClass): object {
            $request = $formRequestClass::create(uri: $uri, method: 'GET', cookies: $cookies, server: $headers);
            $route = new Route(methods: ['GET'], uri: 'api/widgets/{id}', action: []);
            $route->bind($request);
            $request->setRouteResolver(static fn(): Route => $route);

            return $request;
        };
        $factory = $this->validatorFactory();
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$dtoClass, 'rules']);

        $valid = $request('/api/widgets/7', ['HTTP_X_BATCH' => '3'], ['flavour' => 'mint']);
        $validator = $factory->make($valid->validationData(), $rules);
        $this->assertTrue($validator->passes(), json_encode($validator->errors()->all()));
        $dto = call_user_func([$dtoClass, 'fromValidated'], $validator->validated());
        $this->assertSame(7, $dto->getId());
        $this->assertSame(3, $dto->getXBatch());

        $invalid = $request('/api/widgets/0', ['HTTP_X_BATCH' => 'x'], ['flavour' => 'm']);
        $failed = array_keys($factory->make($invalid->validationData(), $rules)->errors()->toArray());
        sort($failed);
        $this->assertSame(['X-Batch', 'flavour', 'id'], $failed);
    }

    /**
     * A non-empty JSON array sent for an object body is refused: it decodes to the PHP array an object
     * keyed 0..n-1 does, so with every property optional it passed. `[]` is the empty object, as nested.
     */
    public function testAnArrayBodyIsRefusedWhereTheBodyIsAnObject(): void
    {
        $namespace = 'LvRuleArrayBody';
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);
        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/notes' => ['post' => [
                'operationId' => 'addNote',
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Note']]]],
                'responses' => ['204' => ['description' => 'OK']],
            ]]],
            'components' => ['schemas' => ['Note' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]]]],
        ], outputDirectory: $target, namespace: $namespace, mode: 'laravel');
        require_once $target . '/Note.php';
        $dtoClass = $namespace . '\Note';
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$dtoClass, 'rules']);
        $errors = function (string $json) use ($dtoClass, $rules): array {
            /** @var array<string, mixed> $data */
            $data = json_decode($json, true);
            $validator = $this->validatorFactory()->make($data, $rules);
            call_user_func([$dtoClass, 'withValidator'], $validator, $json);

            return $validator->errors()->toArray();
        };

        $this->assertSame(['payload' => ['payload must be of type object.']], $errors('["a"]'));
        // At the ROOT `[]` is the empty object: `postJson()` with no data sends it. Nested it is refused.
        $this->assertSame([], $errors('[]'));
        $this->assertSame([], $errors(' [ ] '));
        $this->assertSame([], $errors('{}'));
        $this->assertSame([], $errors('{"text":"a"}'));
    }

    /**
     * Query parameters are read as the document serializes them: `?ids=1,2` for an `explode: false`
     * list, `?names=a|b` for a `pipeDelimited` one, a lone `?tags=3` as a list of one, `?active=true` for a
     * boolean. Laravel's `list` and `boolean` rules refused every one of those spellings.
     */
    public function testAFormRequestReadsQueryParametersByTheirStyle(): void
    {
        $namespace = 'LvRuleQueryStyle';
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);
        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/widgets' => ['get' => [
                'operationId' => 'listWidgets',
                'parameters' => [
                    ['name' => 'ids', 'in' => 'query', 'style' => 'form', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                    ['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                    ['name' => 'names', 'in' => 'query', 'style' => 'pipeDelimited', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    ['name' => 'active', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                ],
                'responses' => ['200' => ['description' => 'OK']],
            ]]],
        ], outputDirectory: $target, namespace: $namespace, mode: 'laravel');
        if (!class_exists(\Illuminate\Foundation\Http\FormRequest::class)) {
            require_once __DIR__ . '/Stub/form-request.php';
        }
        $files = glob($target . '/*QueryParams*.php') ?: [];
        foreach ($files as $file) {
            require_once $file;
        }
        $dtoClass = $namespace . '\\' . basename((string)current(array_filter($files, static fn(string $f): bool => !str_contains($f, 'FormRequest'))), '.php');
        $formRequestClass = $dtoClass . 'FormRequest';
        $factory = $this->validatorFactory();
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$dtoClass, 'rules']);
        $validate = static fn(string $uri): \Illuminate\Validation\Validator => $factory->make(
            data: $formRequestClass::create(uri: $uri, method: 'GET')->validationData(),
            rules: $rules,
        );

        $valid = $validate('/api/widgets?ids=1,2&tags=3&names=a|b&active=true');
        $this->assertTrue($valid->passes(), json_encode($valid->errors()->all()));
        $dto = call_user_func([$dtoClass, 'fromValidated'], $valid->validated());
        $this->assertSame([1, 2], $dto->getIds());
        $this->assertSame([3], $dto->getTags());
        $this->assertSame(['a', 'b'], $dto->getNames());
        $this->assertTrue($dto->getActive());
        $this->assertFalse(call_user_func([$dtoClass, 'fromValidated'], $validate('/api/widgets?active=false')->validated())->getActive());

        // `yes` reads as true, as runtime reads it (5.3.3); `maybe` is no boolean.
        $this->assertTrue(call_user_func([$dtoClass, 'fromValidated'], $validate('/api/widgets?active=yes')->validated())->getActive());
        $failed = array_keys($validate('/api/widgets?ids=1,x&active=maybe')->errors()->toArray());
        sort($failed);
        $this->assertSame(['active', 'ids.1'], $failed);
    }

    /**
     * A schema that holds itself is validated at every depth the payload reaches. The rules are written
     * out ahead of the data, and the cycle guard stopped them one level down: a wrong value deeper than
     * that passed validation, and `fromValidated()` then died on it — `Argument #1 ($data) must be of
     * type array, false given`, a 500 where a 422 was due.
     */
    public function testASelfReferringSchemaIsValidatedAtEveryDepth(): void
    {
        $fqcn = $this->generateProbe(
            key: 'self-referring-tree',
            propertySchema: ['$ref' => '#/components/schemas/Node'],
            extraSchemas: ['Node' => [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string'], 'child' => ['$ref' => '#/components/schemas/Node']],
            ]],
        );
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $factory = $this->validatorFactory();
        $deep = static fn(mixed $leaf): array => ['f' => ['name' => 'a', 'child' => ['name' => 'b', 'child' => ['name' => 'c', 'child' => $leaf]]]];

        $this->assertFalse($factory->make($deep(['name' => 'd']), $rules)->fails());
        $this->assertTrue($factory->make($deep(false), $rules)->fails());
        $this->assertTrue($factory->make($deep(['name' => 4]), $rules)->fails());
        $this->assertTrue($factory->make($deep(['name' => 'd', 'child' => ['child' => 5]]), $rules)->fails());
    }

    /**
     * An optional property must accept an absent key and a value, and still reject a value that breaks
     * its own rules. That is `sometimes`, and it is what makes PATCH work.
     *
     * An explicit null is a SEPARATE question, answered by the schema and not by optionality: without
     * `nullable` the key is there carrying a value the schema never allowed, so it is rejected — which
     * is the runtime verdict, pinned across the modes in `ValidationParityTest`.
     */
    public function testOptionalPropertyAcceptsAbsentKeyAndValueButNotNull(): void
    {
        $namespace = 'LvRuleOptional';
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);

        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Patch' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'nickname' => ['type' => 'string', 'minLength' => 2],
                            'note' => ['type' => ['string', 'null'], 'minLength' => 2],
                        ],
                    ],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace, mode: 'laravel');
        require_once $target . '/Patch.php';

        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$namespace . '\Patch', 'rules']);
        $factory = $this->validatorFactory();

        $this->assertTrue($factory->make(['id' => 1], $rules)->passes(), 'absent optional');
        $this->assertTrue($factory->make(['id' => 1, 'nickname' => 'ok'], $rules)->passes(), 'value');
        $this->assertTrue($factory->make(['id' => 1, 'nickname' => 'x'], $rules)->fails(), 'value below minLength');
        $this->assertTrue($factory->make(['id' => 1, 'nickname' => null], $rules)->fails(), 'null, not nullable');

        // Nullable in the schema: the null is legal, and the rest of the rules still apply to a value.
        $this->assertTrue($factory->make(['id' => 1, 'note' => null], $rules)->passes(), 'null, nullable');
        $this->assertTrue($factory->make(['id' => 1, 'note' => 'x'], $rules)->fails(), 'nullable below minLength');
    }

    /**
     * Twenty schemas each naming the two before them: written out per path, the rules and the
     * interpreter schema of the last one grew like Fibonacci — a 15 MB class and an out-of-memory fatal.
     * Each nested class now writes its own part once and the parent asks for it, so the class stays
     * small, and a mistake four levels down is still refused.
     */
    public function testAChainOfSchemasReachingEachOtherTwiceStaysSmallAndValidated(): void
    {
        $chain = ['Link0' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer', 'minimum' => 1]]]];
        $chain['Link1'] = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'left' => ['$ref' => '#/components/schemas/Link0']]];
        for ($index = 2; $index <= 20; $index++) {
            $chain['Link' . $index] = ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer'],
                'left' => ['$ref' => '#/components/schemas/Link' . ($index - 1)],
                'right' => ['$ref' => '#/components/schemas/Link' . ($index - 2)],
            ]];
        }

        $fqcn = $this->generateProbe('chain reaching each other twice', ['$ref' => '#/components/schemas/Link20'], $chain);

        $file = (new ReflectionClass($fqcn))->getFileName();
        $this->assertIsString($file);
        $this->assertLessThan(60_000, filesize(dirname($file) . '/Link20.php'));

        $rules = call_user_func([$fqcn, 'rules']);
        $this->assertTrue($this->validatorFactory()->make(['f' => ['left' => ['left' => ['right' => ['id' => 5]]]]], $rules)->passes());
        $this->assertTrue($this->validatorFactory()->make(['f' => ['left' => ['left' => ['right' => ['id' => 'x']]]]], $rules)->fails());
    }

    /**
     * A `$ref` to a generated DTO has no `type` of its own, and without an `array` rule a string or a
     * null passed `rules()` and then broke `fromValidated()` with a TypeError — a 500 for a bad request.
     */
    public function testANestedDtoReferenceRefusesAScalarAndNull(): void
    {
        $fqcn = $this->generateProbe(
            key: 'nested dto reference refuses a scalar',
            propertySchema: ['$ref' => '#/components/schemas/Hen'],
            extraSchemas: ['Hen' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]],
        );

        foreach (['x', 5, null] as $invalid) {
            $validator = $this->validatorFactory()->make(['f' => $invalid], call_user_func([$fqcn, 'rules']));
            $this->assertTrue($validator->fails(), sprintf('%s must be refused', json_encode($invalid)));
        }
        $validator = $this->validatorFactory()->make(['f' => ['name' => 'Clucky']], call_user_func([$fqcn, 'rules']));
        $this->assertFalse($validator->fails());
        $this->assertNotNull(call_user_func([$fqcn, 'fromValidated'], $validator->validated())->getF());
    }

    /**
     * A REQUIRED nested object sent as `{}` — the validator says yes and the DTO has to be buildable.
     *
     * `validated()` builds its result out of the leaves it could extract, and an empty object has
     * none, so Laravel drops the parent key entirely — even though the property has rules of its own
     * and `present` passed on it. The generated hydrator read `$data['f']` straight, so the payload
     * died AFTER validation had accepted it:
     *
     *     Warning: Undefined array key "f"
     *     TypeError: ProbeF::fromValidated(): Argument #1 ($data) must be of type array, null given
     *
     * A 500 on a request the document allows, which is the worst shape this mode has: the rules and
     * the hydrator disagreeing about the same payload. An empty list and an empty map both survive
     * `validated()` — it is the object with declared `properties` that does not — so this is pinned
     * next to them rather than alone.
     */
    public function testARequiredNestedObjectSentEmptyStillHydrates(): void
    {
        $fqcn = $this->generateProbe(key: 'required nested object sent empty', propertySchema: [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'string']],
        ]);

        $validator = $this->validatorFactory()->make(['f' => []], call_user_func([$fqcn, 'rules']));
        $this->assertFalse($validator->fails(), 'an empty object is a legal value for the property');

        /** @var object{getF: callable} $dto */
        $dto = call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        $this->assertNotNull($dto->getF(), 'the nested DTO is built, empty');
    }

    /**
     * A RESPONSE the server builds itself keeps the readOnly field it just set.
     *
     * `toArray()` gates an optional property on `isXProvided()`, which reads the key set
     * `fromValidated()` recorded. A DTO built through the CONSTRUCTOR has recorded nothing — and
     * since 2.15.36 a readOnly property is shaped like an optional one, because a request never
     * carries it. The two facts met in the wrong place: the field a server sets, and the only
     * direction a readOnly field exists for, was dropped from every response built in code.
     *
     * 2.15.35 emitted it unconditionally (it was a required constructor argument then), so this is a
     * regression the readOnly fix introduced on the way out while fixing the way in.
     *
     * Output asks the VALUE, not the request: a readOnly property that has one is written, and one
     * that was never set is left out — which is what a DTO hydrated from a request should say.
     */
    public function testAServerBuiltResponseKeepsTheReadOnlyFieldItSet(): void
    {
        $fqcn = $this->generateProbe(key: 'readonly in a server built response', propertySchema: [
            'type' => 'integer',
            'readOnly' => true,
        ]);

        $built = new $fqcn(f: 7);
        $this->assertSame(['f' => 7], $built->toArray(), 'the server set it, so the response carries it');

        // The mirror: hydrated from a request, which never carries a readOnly field, it stays out.
        $fromRequest = call_user_func([$fqcn, 'fromValidated'], []);
        $this->assertSame([], $fromRequest->toArray(), 'never set, so nothing to write');
    }

    /**
     * Every CONTAINER shape whose contents are empty objects — the same loss one level down.
     *
     * `validated()` drops a key whose value yields no extractable leaf, and a list of empty objects
     * yields none either. Each of these reached a different arm of the hydrator and died differently:
     * `array_map(): Argument #2 ($array) must be of type array, null given` for the list and the map,
     * and the constructor's own type for the list of lists. All three were accepted by the rules
     * first, which is what makes them 500s rather than 422s.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('emptyContainerProvider')]
    public function testAContainerOfEmptyObjectsHydrates(string $key, array $propertySchema, mixed $value): void
    {
        $fqcn = $this->generateProbe($key, $propertySchema);

        $validator = $this->validatorFactory()->make(['f' => $value], call_user_func([$fqcn, 'rules']));
        $this->assertFalse($validator->fails(), 'the rules accept it');

        $dto = call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        $this->assertNotNull($dto->getF(), 'and so the DTO can be built from it');
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: mixed}>
     */
    public static function emptyContainerProvider(): array
    {
        $emptyObject = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];

        return [
            'list of empty objects' => [
                'list of empty objects',
                ['type' => 'array', 'items' => $emptyObject],
                [[]],
            ],
            'map of empty objects' => [
                'map of empty objects',
                ['type' => 'object', 'additionalProperties' => $emptyObject],
                ['k' => []],
            ],
            'list of lists of empty objects' => [
                'list of lists of empty objects',
                ['type' => 'array', 'items' => ['type' => 'array', 'items' => $emptyObject]],
                [[[]]],
            ],
        ];
    }

    /**
     * The two shapes that always survived `validated()`, kept beside the one that did not — otherwise
     * the fix above looks like it might have been needed for every container.
     */
    public function testARequiredEmptyListAndMapHydrate(): void
    {
        $fqcn = $this->generateProbe('required empty list', ['type' => 'array', 'items' => ['type' => 'string']]);
        $validator = $this->validatorFactory()->make(['f' => []], call_user_func([$fqcn, 'rules']));
        $this->assertFalse($validator->fails());
        $this->assertSame([], call_user_func([$fqcn, 'fromValidated'], $validator->validated())->getF());

        $mapFqcn = $this->generateProbe(key: 'required empty map', propertySchema: [
            'type' => 'object',
            'additionalProperties' => ['type' => 'string'],
        ]);
        $mapValidator = $this->validatorFactory()->make(['f' => []], call_user_func([$mapFqcn, 'rules']));
        $this->assertFalse($mapValidator->fails());
        $this->assertSame([], call_user_func([$mapFqcn, 'fromValidated'], $mapValidator->validated())->getF());
    }

    /**
     * The whole point of the mode: what the validator accepts, the DTO can be built from — the rules and
     * `fromValidated()` have to agree on the same payload.
     */
    public function testValidatedDataHydratesTheDto(): void
    {
        $namespace = 'LvRuleHydrate';
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);

        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Kind' => ['type' => 'string', 'enum' => ['dog', 'cat']],
                    'Pet' => [
                        'type' => 'object',
                        'required' => ['name', 'kind', 'born'],
                        'properties' => [
                            'name' => ['type' => 'string', 'minLength' => 2],
                            'kind' => ['$ref' => '#/components/schemas/Kind'],
                            'born' => ['type' => 'string', 'format' => 'date'],
                        ],
                    ],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace, mode: 'laravel');
        foreach (['Kind', 'Pet'] as $class) {
            require_once $target . '/' . $class . '.php';
        }

        $payload = ['name' => 'Rex', 'kind' => 'dog', 'born' => '2026-03-10'];
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$namespace . '\Pet', 'rules']);

        $validator = $this->validatorFactory()->make($payload, $rules);
        $this->assertTrue($validator->passes(), json_encode($validator->errors()->all()));

        /** @var object $dto */
        $dto = call_user_func([$namespace . '\Pet', 'fromValidated'], $validator->validated());

        $this->assertSame('Rex', $dto->getName());
        $this->assertSame('dog', $dto->getKind()->value);
        // A date stays a date on the way out, as in every other mode.
        $this->assertSame('2026-03-10', $dto->getBorn());
        $this->assertSame($payload, $dto->toArray());
    }

    /**
     * The half no Laravel rule can express, enforced through `withValidator()` — this is what no other
     * spec-first Laravel generator does. Every case is driven by the real validator: the rules and the
     * interpreter run together, exactly as a FormRequest would run them.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, mixed> $valid
     * @param array<string, mixed> $invalid
     */
    #[DataProvider('interpreterProvider')]
    public function testTheInterpreterEnforcesWhatRulesCannot(
        string $key,
        array $propertySchema,
        array $valid,
        array $invalid,
        string $expectedMessageFragment,
    ): void {
        $fqcn = $this->generateProbe('interpreter ' . $key, $propertySchema);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);

        $accepted = $this->validatorFactory()->make($valid, $rules);
        call_user_func([$fqcn, 'withValidator'], $accepted);
        $this->assertTrue($accepted->passes(), sprintf('%s: valid payload — %s', $key, json_encode($accepted->errors()->all())));

        $rejected = $this->validatorFactory()->make($invalid, $rules);
        call_user_func([$fqcn, 'withValidator'], $rejected);
        $this->assertTrue($rejected->fails(), $key . ': invalid payload must fail');
        $this->assertStringContainsString(
            needle: $expectedMessageFragment,
            haystack: implode("\n", $rejected->errors()->all()),
            message: $key . ': the message must say what actually failed',
        );
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: string}>
     */
    public static function interpreterProvider(): array
    {
        $cases = [
            'const' => [['type' => 'string', 'const' => 'only'], ['f' => 'only'], ['f' => 'other'], 'must equal'],
            // `uniqueItems` used to be emitted as Laravel's `distinct` rule, and `distinct` is right
            // about WHETHER and wrong about HOW MANY: it reports once per offending element, so one
            // duplicated pair produced two `validation.distinct` messages where every other mode
            // reports the array's single violation once. It belongs here — with the interpreter, which
            // already owned it for object items, since `distinct` cannot compare those.
            'uniqueItems' => [
                ['type' => 'array', 'items' => ['type' => 'string'], 'uniqueItems' => true],
                ['f' => ['a', 'b']],
                ['f' => ['a', 'a']],
                'must contain unique items',
            ],
            'anyOf' => [
                ['anyOf' => [['type' => 'string', 'minLength' => 3], ['type' => 'integer']]],
                ['f' => 7],
                ['f' => 1.5],
                'does not match any anyOf branch',
            ],
            'oneOf is exclusive' => [
                ['oneOf' => [['type' => 'integer', 'minimum' => 10], ['type' => 'integer', 'maximum' => 100]]],
                ['f' => 5],
                ['f' => 50],
                'more than one',
            ],
            'not' => [
                ['type' => 'string', 'not' => ['const' => 'forbidden']],
                ['f' => 'fine'],
                ['f' => 'forbidden'],
                "must not match the 'not' schema",
            ],
            'if then' => [
                ['type' => 'string', 'if' => ['const' => 'a'], 'then' => ['minLength' => 3]],
                ['f' => 'b'],
                ['f' => 'a'],
                'at least 3 characters',
            ],
            'contains' => [
                ['type' => 'array', 'items' => ['type' => 'string'], 'contains' => ['const' => 'hit']],
                ['f' => ['miss', 'hit']],
                ['f' => ['miss']],
                "matching the 'contains' schema",
            ],
            // The interpreter reads `$validator->getData()`, i.e. the RAW payload — so an undeclared key
            // is still there to be caught. Neither runtime nor symfony mode can do this: both bind the
            // payload into an object first, and the unknown key is gone by then (E3 in
            // `.todo.codegeneration_symfony_vs_runtime`).
            'unevaluatedProperties false sees unknown keys' => [
                [
                    'type' => 'object',
                    'properties' => ['known' => ['type' => 'string']],
                    'unevaluatedProperties' => false,
                ],
                ['f' => ['known' => 'a']],
                ['f' => ['known' => 'a', 'extra' => 'b']],
                'unevaluated property',
            ],
            'propertyNames' => [
                [
                    'type' => 'object',
                    'additionalProperties' => ['type' => 'integer'],
                    'propertyNames' => ['pattern' => '^x-'],
                ],
                ['f' => ['x-a' => 1]],
                ['f' => ['y' => 1]],
                'key',
            ],
            'content base64 json' => [
                [
                    'type' => 'string',
                    'contentEncoding' => 'base64',
                    'contentMediaType' => 'application/json',
                    'contentSchema' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]],
                ],
                ['f' => 'eyJhIjo5fQ=='],
                ['f' => 'eyJiIjo5fQ=='],
                'is required',
            ],
            'uniqueItems over objects' => [
                [
                    'type' => 'array',
                    'uniqueItems' => true,
                    'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                ],
                ['f' => [['a' => 1], ['a' => 2]]],
                ['f' => [['a' => 1], ['a' => 1]]],
                'must contain unique items',
            ],
        ];

        $provided = [];
        foreach ($cases as $key => [$schema, $valid, $invalid, $fragment]) {
            $provided[$key] = [$key, $schema, $valid, $invalid, $fragment];
        }

        return $provided;
    }

    /**
     * Every component is judged by its wire schema (5.0), a plain one too: one judge, the same for a
     * schema Laravel's rules could have expressed and one they could not.
     */
    public function testEvenAPlainSchemaIsJudgedByItsWireSchema(): void
    {
        $fqcn = $this->generateProbe('plain', ['type' => 'string', 'minLength' => 2]);
        $file = (new ReflectionClass($fqcn))->getFileName();
        $this->assertIsString($file);
        $source = (string)file_get_contents($file);

        $this->assertStringContainsString('OPENAPI_WIRE_SCHEMA', $source);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $validator = $this->validatorFactory()->make(['f' => 'a'], $rules);
        call_user_func([$fqcn, 'withValidator'], $validator);
        $this->assertSame(['f' => ['field "f" length must be at least 2 characters.']], $validator->errors()->toArray());
    }

    /**
     * A bound at the bottom of a deeply nested container is enforced, and enforced ONCE, however deep
     * it sits.
     *
     * Two halves share the job — dotted `f.*.*…` rules and the interpreter — and they used to count
     * the depth differently, which broke it at both ends. Measured on a list of lists holding
     * `minimum: 5`, against runtime mode as the reading of the document:
     *
     *     depth 12   runtime rejected   laravel ACCEPTED    the rules stopped and the coverage test
     *                                                       still claimed a rule covered it
     *     depth 8-9  runtime rejected   laravel rejected x2 the two counted from different places,
     *                                                       so those hops were claimed by both
     *
     * Both now count `.*` HOPS from the property, against one constant.
     *
     * @param int $depth how many containers the bound sits under
     */
    #[DataProvider('nestedContainerDepthProvider')]
    public function testABoundAtTheBottomOfNestedContainersIsEnforcedExactlyOnce(int $depth): void
    {
        $schema = ['type' => 'integer', 'minimum' => 5];
        for ($level = 0; $level < $depth; $level++) {
            $schema = ['type' => 'array', 'items' => $schema];
        }

        $fqcn = $this->generateProbe('depth ' . $depth, $schema);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);

        $wrap = static function (mixed $value) use ($depth): mixed {
            for ($level = 0; $level < $depth; $level++) {
                $value = [$value];
            }

            return $value;
        };

        $accepted = $this->validatorFactory()->make(['f' => $wrap(9)], $rules);
        if (method_exists($fqcn, 'withValidator')) {
            call_user_func([$fqcn, 'withValidator'], $accepted);
        }
        $this->assertSame([], $accepted->errors()->all(), sprintf('a valid payload %d deep must pass', $depth));

        $refused = $this->validatorFactory()->make(['f' => $wrap(1)], $rules);
        if (method_exists($fqcn, 'withValidator')) {
            call_user_func([$fqcn, 'withValidator'], $refused);
        }
        $this->assertCount(
            expectedCount: 1,
            haystack: $refused->errors()->all(),
            message: sprintf('one mistake %d deep, one message: %s', $depth, (string)json_encode($refused->errors()->all())),
        );
    }

    /**
     * Around the limit and well past it — the two failures above sat at 8/9 and at 12.
     *
     * @return array<string, array{0: int}>
     */
    public static function nestedContainerDepthProvider(): array
    {
        $provided = [];
        foreach ([1, 2, 3, 7, 8, 9, 10, 11, 12, 16, 20] as $depth) {
            $provided[$depth . ' deep'] = [$depth];
        }

        return $provided;
    }

    /**
     * One mistake, one message.
     *
     * A property that lands in the interpreter often ALSO carries keywords the rules express, and both
     * layers then reported the same violation: `validation.min.string` from Laravel plus
     * `f length must be at least 3 characters` from the interpreter. Measured at two messages per case
     * before the interpreter schema was pruned down to what the rules did not take.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, mixed> $payload
     */
    #[DataProvider('overlapProvider')]
    public function testARuleCoveredViolationIsReportedOnce(string $key, array $propertySchema, array $payload): void
    {
        $fqcn = $this->generateProbe('overlap ' . $key, $propertySchema);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);

        $validator = $this->validatorFactory()->make($payload, $rules);
        if (method_exists($fqcn, 'withValidator')) {
            call_user_func([$fqcn, 'withValidator'], $validator);
        }

        $errors = $validator->errors()->all();
        $this->assertCount(1, $errors, sprintf('%s: expected one message, got %s', $key, json_encode($errors)));
    }

    /**
     * Each schema pairs a rule-expressible keyword with one only the interpreter can enforce, and the
     * payload breaks the rule-expressible half.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function overlapProvider(): array
    {
        $cases = [
            'minLength + not' => [
                ['type' => 'string', 'minLength' => 3, 'not' => ['const' => 'zzz']],
                ['f' => 'ab'],
            ],
            'minimum + oneOf' => [
                ['type' => 'integer', 'minimum' => 10, 'oneOf' => [['multipleOf' => 2], ['multipleOf' => 5]]],
                ['f' => 4],
            ],
            'pattern + if/then' => [
                ['type' => 'string', 'pattern' => '^a', 'if' => ['const' => 'abc'], 'then' => ['maxLength' => 2]],
                ['f' => 'zzz'],
            ],
            // The declared property NAMES still have to reach the interpreter (unevaluatedProperties is
            // defined in terms of them) — only their rules are dropped.
            'nested properties + unevaluatedProperties' => [
                [
                    'type' => 'object',
                    'properties' => ['known' => ['type' => 'string', 'minLength' => 3]],
                    'unevaluatedProperties' => false,
                ],
                ['f' => ['known' => 'ab']],
            ],
            'items + contains' => [
                [
                    'type' => 'array',
                    'items' => ['type' => 'integer', 'minimum' => 5],
                    'contains' => ['const' => 9],
                ],
                ['f' => [1, 9]],
            ],
            // A temporal property gets no `string` rule — the value becomes a DateTimeImmutable — so
            // `type` looked unconsumed and went to the interpreter, next to a `date_format:` rule that
            // already refuses every non-string.
            'date-time + not' => [
                ['type' => 'string', 'format' => 'date-time', 'not' => ['const' => '2020-01-01T00:00:00+00:00']],
                ['f' => 123],
            ],
            // The MAP spelling of the row below it. The prune tested `items` and not
            // `additionalProperties`, so a map's value schema went to the interpreter whole and
            // `f.k` failed both `validation.string` and `f.k must be of type string`.
            'map values + propertyNames' => [
                [
                    'type' => 'object',
                    'additionalProperties' => ['type' => 'string', 'minLength' => 3],
                    'propertyNames' => ['pattern' => '^[a-z]+$'],
                ],
                ['f' => ['k' => 'ab']],
            ],
            // A container two deep: the `f.*.*` rules cover the inner scalar, so its schema must not
            // travel to the interpreter next to them.
            'nested container values + contains' => [
                [
                    'type' => 'array',
                    'items' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 5]],
                    'contains' => ['minItems' => 1],
                ],
                ['f' => [[1]]],
            ],
            // The keyword the rules cannot take sits INSIDE the nested property, and the whole nested
            // subschema used to travel with it — `type: string` included, which `f.tags.*` already has.
            'nested items type + contains' => [
                [
                    'type' => 'object',
                    'properties' => [
                        'tags' => [
                            'type' => 'array',
                            'items' => ['type' => 'string', 'contains' => ['const' => 'hit']],
                        ],
                    ],
                ],
                ['f' => ['tags' => [7]]],
            ],
        ];

        $provided = [];
        foreach ($cases as $key => [$schema, $payload]) {
            $provided[$key] = [$key, $schema, $payload];
        }

        return $provided;
    }

    /**
     * An enum inside an `anyOf` branch moves into the PHP type (`ProbeF|int`) and disappears from the
     * constraint map. Runtime mode still rejects an unknown member (its deserializer casts through the
     * enum) and Symfony mode fails at denormalization — but Laravel validates BEFORE hydration, so the
     * members have to be put back into the schema the interpreter sees. Measured: `"zz"` was accepted.
     */
    public function testAnEnumInsideAUnionBranchIsStillEnforced(): void
    {
        $fqcn = $this->generateProbe(key: 'union enum', propertySchema: [
            'anyOf' => [
                ['type' => 'string', 'enum' => ['a', 'b']],
                ['type' => 'integer'],
            ],
        ]);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);

        foreach ([['f' => 'a'], ['f' => 7]] as $valid) {
            $validator = $this->validatorFactory()->make($valid, $rules);
            call_user_func([$fqcn, 'withValidator'], $validator);
            $this->assertTrue($validator->passes(), json_encode($validator->errors()->all()));
        }

        $rejected = $this->validatorFactory()->make(['f' => 'zz'], $rules);
        call_user_func([$fqcn, 'withValidator'], $rejected);
        $this->assertTrue($rejected->fails(), 'an unknown enum member must be rejected');
        // In the validator's own words (5.0: one source of messages), under the field's key.
        $this->assertNotSame([], $rejected->errors()->get('f'));
    }

    /**
     * A keyword declared inside a REFERENCED schema has to be enforced too.
     *
     * The nested class carries its own `rules()`, but nobody calls it — the parent's rules only expand
     * the rule-expressible keywords into dotted paths. So `dependentRequired` inside `Child`, and even
     * `Child`'s own `required`, went unchecked until the nested schema was folded into the parent's
     * interpreter. Found by poking the demo endpoint with a nested payload, not by a unit test.
     */
    public function testKeywordsInsideAReferencedSchemaAreEnforced(): void
    {
        $namespace = 'LvNestedInterp';
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);

        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Child' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'bag' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => 'string'],
                                'dependentRequired' => ['kind' => ['extra']],
                            ],
                        ],
                    ],
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['child'],
                        'properties' => ['child' => ['$ref' => '#/components/schemas/Child']],
                    ],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace, mode: 'laravel');

        foreach (['Child', 'Holder'] as $class) {
            require_once $target . '/' . $class . '.php';
        }

        $fqcn = $namespace . '\Holder';
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);

        $verdict = function (array $payload) use ($fqcn, $rules): array {
            $validator = $this->validatorFactory()->make($payload, $rules);
            call_user_func([$fqcn, 'withValidator'], $validator);

            return $validator->fails() ? $validator->errors()->all() : [];
        };

        $this->assertSame([], $verdict(['child' => ['id' => 1]]), 'a valid nested payload');

        // The nested class's own `required` — no Laravel rule can say "required only if the parent has a
        // value", so the interpreter owns it.
        $this->assertNotSame([], $verdict(['child' => []]), 'a missing nested required property');

        // A cross-field keyword one level down.
        $this->assertNotSame(
            expected: [],
            actual: $verdict(['child' => ['id' => 1, 'bag' => ['kind' => 'k']]]),
            message: 'dependentRequired inside the referenced schema',
        );
        $this->assertSame(
            expected: [],
            actual: $verdict(['child' => ['id' => 1, 'bag' => ['kind' => 'k', 'extra' => 'v']]]),
            message: 'the same payload with the dependency satisfied',
        );
    }

    /**
     * A property name with a dot is ONE key on the wire — a form field name, say — not a path. The rule
     * key escapes it, and the interpreter reads the payload with Laravel's placeholders undone; before
     * 2.15.79 generation refused such a name outright.
     */
    public function testAPropertyNameWithADotIsOneLiteralKey(): void
    {
        $namespace = 'LvDottedName';
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);

        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Line' => [
                        'type' => 'object',
                        'required' => ['unit.price'],
                        'properties' => ['unit.price' => ['type' => 'integer']],
                    ],
                    'Invoice' => [
                        'type' => 'object',
                        'required' => ['invoice.note', 'line.items'],
                        'dependentRequired' => ['invoice.note' => ['currency']],
                        'properties' => [
                            'invoice.note' => ['type' => 'string', 'maxLength' => 3],
                            'currency' => ['type' => 'string'],
                            'line.items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Line']],
                            'main.line' => ['$ref' => '#/components/schemas/Line'],
                            'labels' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => 'string'],
                                'propertyNames' => ['pattern' => '^[a-z.]+$'],
                            ],
                        ],
                    ],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace, mode: 'laravel');

        foreach (['Line', 'Invoice'] as $class) {
            require_once $target . '/' . $class . '.php';
        }

        $fqcn = $namespace . '\Invoice';
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $errors = function (string $json) use ($fqcn, $rules): array {
            $validator = $this->validatorFactory()->make(json_decode($json, true), $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, $json);

            return $validator->errors()->toArray();
        };

        $valid = '{"invoice.note":"abc","currency":"EUR","line.items":[{"unit.price":1}],'
            . '"main.line":{"unit.price":2},"labels":{"a.b":"x"}}';
        $this->assertSame([], $errors($valid));
        $validator = $this->validatorFactory()->make(json_decode($valid, true), $rules);
        call_user_func([$fqcn, 'withValidator'], $validator, $valid);
        $this->assertEquals(
            expected: json_decode($valid, true),
            actual: json_decode(json_encode(call_user_func([$fqcn, 'fromValidated'], $validator->validated())->toArray()), true),
        );

        $this->assertSame(
            expected: ['invoice.note' => ['field "invoice.note" is required.']],
            actual: $errors('{"invoice":{"note":"abc"},"line.items":[]}'),
            message: 'a nested object is not the dotted key',
        );
        $this->assertSame(['invoice.note' => ['field "invoice.note" length must be at most 3 characters.']], $errors('{"invoice.note":"abcd","currency":"EUR","line.items":[]}'));
        $this->assertSame(
            expected: ['currency' => ['field "currency" is required when invoice.note is present.']],
            actual: $errors('{"invoice.note":"abc","line.items":[]}'),
        );
        $this->assertSame(
            // A member named `unit.price` is quoted below the first level (5.3): not `unit` with a `price`.
            expected: ['line.items.0."unit.price"' => ['field "line.items"[0]."unit.price" is required.']],
            actual: $errors('{"invoice.note":"abc","currency":"EUR","line.items":[{}]}'),
        );
        $this->assertSame(
            expected: ['line.items.0."unit.price"' => ['field "line.items"[0]."unit.price" must be of type integer.']],
            actual: $errors('{"invoice.note":"abc","currency":"EUR","line.items":[{"unit.price":"x"}]}'),
        );
        // `[]` is the empty object here (a PHP client's `json_encode([])`), so what fails is the key it lacks.
        $this->assertArrayHasKey('main.line."unit.price"', $errors('{"invoice.note":"abc","currency":"EUR","line.items":[],"main.line":[]}'));
    }

    /**
     * Laravel's `integer`, `numeric` and `boolean` rules accept `"5"`, `"1.5"` and `0`/`1`. In a JSON body
     * the schema refuses them, so `withValidator()` checks the raw body — with Laravel's own message, once,
     * and only where the wire had JSON types: `42.0` is an integer, a form body stays lenient, and a
     * parameters DTO is never checked against the body its FormRequest hands it.
     */
    public function testAJsonBodyRefusesAScalarLaravelsRulesLetThrough(): void
    {
        $namespace = 'LvStrictScalars';
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);

        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/scores/{id}' => [
                    'put' => [
                        'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                        'requestBody' => ['content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'properties' => [
                                'score' => ['type' => 'integer'],
                                'ratio' => ['type' => 'number'],
                                'flag' => ['type' => 'boolean'],
                                'scores' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            ],
                        ]]]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace, mode: 'laravel');

        foreach (['ScoresPutRequest', 'ScoresPutQueryParams'] as $class) {
            require_once $target . '/' . $class . '.php';
        }

        $errors = function (string $class, array $data, ?string $rawJson): array {
            $fqcn = 'LvStrictScalars\\' . $class;
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$fqcn, 'rules']);
            $validator = $this->validatorFactory()->make($data, $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, $rawJson);

            return $validator->errors()->toArray();
        };
        $json = static fn(string $raw): array => [json_decode($raw, true), $raw];

        $this->assertSame([], $errors('ScoresPutRequest', ...$json('{"score":42.0,"ratio":1,"flag":false,"scores":[1]}')));
        $this->assertSame(['score' => ['field "score" must be of type integer.']], $errors('ScoresPutRequest', ...$json('{"score":"5"}')));
        $this->assertSame(['score' => ['field "score" must be of type integer.']], $errors('ScoresPutRequest', ...$json('{"score":"x"}')), 'one message, not two');
        $this->assertSame(['ratio' => ['field "ratio" must be of type number.']], $errors('ScoresPutRequest', ...$json('{"ratio":"1.5"}')));
        $this->assertSame(['flag' => ['field "flag" must be of type boolean.']], $errors('ScoresPutRequest', ...$json('{"flag":1}')));
        $this->assertSame(['scores.1' => ['field "scores"[1] must be of type integer.']], $errors('ScoresPutRequest', ...$json('{"scores":[1,"2"]}')));

        $this->assertSame([], $errors('ScoresPutRequest', ['score' => '5'], 'score=5'), 'a form body has no JSON types');
        $this->assertSame([], $errors('ScoresPutQueryParams', ['id' => '7'], '{"id":"7"}'), 'the body is not the parameters');
    }

    /**
     * An optional property with a schema default is that default when the key is absent — not null —
     * and is typed without `?` unless the schema itself allows null. Before 2.15.82 `fromValidated()`
     * handed the constructor null, so the getter answered null for a value the document defaults.
     */
    public function testAnAbsentOptionalPropertyTakesItsSchemaDefault(): void
    {
        $fqcn = $this->generateProbeClass(namespace: 'LvDefaults', schema: [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => ['all', 'some'], 'default' => 'all'],
                'limit' => ['type' => 'integer', 'default' => 50],
                'label' => ['type' => ['string', 'null'], 'default' => 'none'],
                'origin' => ['type' => 'string', 'readOnly' => true, 'default' => 'server'],
            ],
        ]);
        require_once $this->outputDirectory . '/LvDefaults/ProbeKind.php';
        $hydrate = function (string $json) use ($fqcn): object {
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$fqcn, 'rules']);
            $validator = $this->validatorFactory()->make(json_decode($json, true), $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, $json);
            $this->assertSame([], $validator->errors()->toArray(), $json);

            return call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        };

        $absent = $hydrate('{}');
        $this->assertSame('all', $absent->getKind()->value);
        $this->assertSame(50, $absent->getLimit());
        $this->assertSame('none', $absent->getLabel());
        $this->assertSame('server', $absent->getOrigin());
        $this->assertFalse($absent->isKindProvided());
        $this->assertSame(
            expected: ['origin' => 'server'],
            actual: $absent->toArray(),
            message: 'a default the client did not send is not echoed, a nullable one included',
        );

        $sent = $hydrate('{"kind":"some","limit":5,"label":null}');
        $this->assertSame('some', $sent->getKind()->value);
        $this->assertSame(5, $sent->getLimit());
        $this->assertNull($sent->getLabel(), 'a null the schema allows is still a null');

        $constructor = (new ReflectionClass($fqcn))->getConstructor();
        $types = [];
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $types[$parameter->getName()] = (string)$parameter->getType();
        }
        $this->assertSame('int', $types['limit']);
        $this->assertStringStartsNotWith('?', $types['kind']);
        $this->assertSame('?string', $types['label']);
    }

    /**
     * Two container cases that reached the constructor wrong after validation passed:
     *  - items `$ref`'d to an enum in ANOTHER file had no member check at all — no `field.*` rule, and
     *    no members for the interpreter — so `["bad"]` died on `Enum::from()`, a 500;
     *  - a list of integers from the query string (`?ids[]=3`) passed `ids.*: integer` and was handed to
     *    a property documented `array<int>` as strings.
     */
    public function testContainerItemsAreCheckedAndCastLikeTheirScalars(): void
    {
        // One level deep, which is what tearDown() cleans: the specs beside the output, not under it.
        $root = $this->outputDirectory;
        file_put_contents(filename: $root . '/lv-items-enums.json', data: (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'E', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Role' => ['type' => 'string', 'enum' => ['Owner', 'Guest']]]],
        ]));
        file_put_contents(filename: $root . '/lv-items-main.json', data: (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'properties' => [
                    'roles' => ['type' => 'array', 'items' => ['$ref' => 'lv-items-enums.json#/components/schemas/Role']],
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'flags' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']],
                ],
            ]]],
        ]));
        (new GenerateDtoCommand())->generateFromFile($root . '/lv-items-enums.json', $root . '/LvItemsEnums', 'LvItems', 'laravel');
        (new GenerateDtoCommand())->generateFromFile($root . '/lv-items-main.json', $root . '/LvItemsMain', 'LvItems', 'laravel');
        require_once $root . '/LvItemsEnums/Role.php';
        require_once $root . '/LvItemsMain/Probe.php';

        /** @var array<string, mixed> $rules */
        $rules = call_user_func(['LvItems\Probe', 'rules']);
        $validate = function (array $data) use ($rules): \Illuminate\Validation\Validator {
            $validator = $this->validatorFactory()->make($data, $rules);
            call_user_func(['LvItems\Probe', 'withValidator'], $validator);

            return $validator;
        };

        $this->assertSame(
            // `roles.*` carries `Rule::enum()`, as a scalar enum property does.
            expected: ['roles.0' => ['field "roles"[0] must be one of: "Owner", "Guest".']],
            actual: $validate(['roles' => ['bad']])->errors()->toArray(),
        );

        $validator = $validate(['roles' => ['Owner'], 'ids' => ['3', 4.0], 'flags' => ['a' => '1', 'b' => 0]]);
        $this->assertSame([], $validator->errors()->toArray());
        $dto = call_user_func(['LvItems\Probe', 'fromValidated'], $validator->validated());
        $this->assertSame([3, 4], $dto->getIds());
        $this->assertSame(['a' => true, 'b' => false], $dto->getFlags());
    }

    /**
     * `oneOf: [$ref Palette, string, integer]`: the `$ref` branch is spelled out for the interpreter —
     * dropped, it took the whole union with it and nothing was checked — and a member of the enum is
     * built as its case, written back as its value.
     */
    public function testAUnionWithAnEnumBranchIsCheckedAndBuiltAsTheCase(): void
    {
        $fqcn = $this->generateProbe(key: 'unionEnumRef', propertySchema: [
            'oneOf' => [
                ['$ref' => '#/components/schemas/Palette'],
                ['type' => 'string', 'pattern' => '^\d+$'],
                ['type' => 'integer'],
            ],
        ], extraSchemas: ['Palette' => ['type' => 'string', 'enum' => ['crimson', 'azure']]]);
        $factory = $this->validatorFactory();
        $build = static function (mixed $value) use ($factory, $fqcn): mixed {
            $json = (string)json_encode(['f' => $value]);
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$fqcn, 'rules']);
            $validator = $factory->make(['f' => $value], $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, $json);
            if ($validator->fails()) {
                return null;
            }

            return call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        };

        $palette = $build('crimson');
        $this->assertIsObject($palette);
        $this->assertSame('crimson', $palette->getF()->value);
        $this->assertSame(['f' => 'crimson'], $palette->toArray());
        $this->assertSame('12', $build('12')?->getF());
        $this->assertSame(5, $build(5)?->getF());
        $this->assertNull($build('bad'));
        $this->assertNull($build('-1'));
        $this->assertNull($build(1.5));
    }

    /**
     * A body that is one of several variants named by a discriminator gets a FormRequest that takes the
     * rules, the schema checks and the DTO from the variant the payload names; a property typed with
     * the base holds that variant and checks its fields. The allOf base was a class of its own, which
     * no variant belonged to: the body lost every field a variant adds.
     *
     * @param array<string, mixed> $schemas
     */
    #[DataProvider('variantSchemasProvider')]
    public function testADiscriminatedBodyIsCheckedAndBuiltAsTheVariantItNames(array $schemas): void
    {
        $namespace = 'LvVariants' . substr(md5((string)json_encode($schemas)), 0, 8);
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);
        $json = static fn(string $schema): array => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]]];
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => ['/shapes' => ['post' => [
                    'operationId' => 'createShape',
                    'requestBody' => ['required' => true] + $json('Shape'),
                    'responses' => ['200' => ['description' => 'OK'] + $json('ShapeEnvelope')],
                ]]],
                'components' => ['schemas' => $schemas + [
                    'ShapeEnvelope' => [
                        'type' => 'object',
                        'required' => ['payload'],
                        'properties' => ['payload' => ['$ref' => '#/components/schemas/Shape']],
                    ],
                ]],
            ],
            outputDirectory: $target,
            namespace: $namespace,
            mode: 'laravel',
        );
        if (!class_exists(\Illuminate\Foundation\Http\FormRequest::class)) {
            require_once __DIR__ . '/Stub/form-request.php';
        }
        spl_autoload_register(static function (string $class) use ($target, $namespace): void {
            $file = $target . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
                require_once $file;
            }
        });
        $this->assertTrue(interface_exists($namespace . '\Shape'));
        $this->assertContains($namespace . '\Shape', class_implements($namespace . '\Circle') ?: []);
        // The map is public, so one variant can be validated on its own.
        $this->assertSame('kind', constant($namespace . '\Shape::DISCRIMINATOR_PROPERTY'));
        $this->assertSame(
            expected: ['circle' => $namespace . '\Circle', 'square' => $namespace . '\Square'],
            actual: constant($namespace . '\Shape::VARIANTS'),
        );

        $factory = $this->validatorFactory();
        $formRequestClass = $namespace . '\ShapeFormRequest';
        $submit = static function (string $body) use ($factory, $formRequestClass): array {
            $request = $formRequestClass::create(uri: '/shapes', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
            $validator = $factory->make($request->validationData(), $request->rules());
            $request->withValidator($validator);

            return [$request, array_keys($validator->errors()->toArray())];
        };

        [$circle, $errors] = $submit('{"kind":"circle","radius":3}');
        $this->assertSame([], $errors);
        $dto = $circle->toDto();
        $this->assertInstanceOf($namespace . '\Circle', $dto);
        $this->assertSame(3, $dto->getRadius());
        $this->assertSame(['radius'], $submit('{"kind":"circle","radius":0}')[1]);
        $this->assertSame(['ids'], $submit('{"kind":"square"}')[1]);
        $this->assertSame(['kind'], $submit('{"kind":"triangle"}')[1]);
        $this->assertSame(['kind'], $submit('{}')[1]);

        $envelope = $namespace . '\ShapeEnvelope';
        $check = static function (array $payload) use ($factory, $envelope): object {
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$envelope, 'rules']);
            $validator = $factory->make(['payload' => $payload], $rules);
            call_user_func([$envelope, 'withValidator'], $validator, json_encode(['payload' => $payload]));

            return $validator;
        };
        $this->assertTrue($check(['kind' => 'square', 'ids' => [1]])->passes());
        $this->assertFalse($check(['kind' => 'square', 'ids' => 'x'])->passes());
        $this->assertFalse($check(['kind' => 'triangle'])->passes());
        $built = call_user_func([$envelope, 'fromValidated'], ['payload' => ['kind' => 'square', 'ids' => [1, 2]]]);
        $this->assertSame(['payload' => ['kind' => 'square', 'ids' => [1, 2]]], $built->toArray());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function variantSchemasProvider(): array
    {
        $variant = static fn(string $own, array $schema): array => [
            'type' => 'object',
            'required' => ['kind', $own],
            'properties' => ['kind' => ['type' => 'string'], $own => $schema],
        ];
        $mapping = ['circle' => '#/components/schemas/Circle', 'square' => '#/components/schemas/Square'];

        return [
            'allOf base' => [[
                'Shape' => [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => ['kind' => ['type' => 'string']],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => $mapping],
                ],
                'Circle' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Shape'],
                    ['type' => 'object', 'required' => ['radius'], 'properties' => ['radius' => ['type' => 'integer', 'minimum' => 1]]],
                ]],
                'Square' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Shape'],
                    ['type' => 'object', 'required' => ['ids'], 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'integer']]]],
                ]],
            ]],
            'oneOf' => [[
                'Shape' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => $mapping],
                ],
                'Circle' => $variant('radius', ['type' => 'integer', 'minimum' => 1]),
                'Square' => $variant('ids', ['type' => 'array', 'items' => ['type' => 'integer']]),
            ]],
        ];
    }

    /**
     * A schema in another file names its neighbours relative to THAT file. A `$ref` union branch and an
     * allOf variant spelled out for the schema checks resolved them against the root document instead,
     * and a file of the same name beside the root one — which does not declare the schema — failed the
     * whole generation: "Referenced schema not found".
     */
    public function testAReferenceInsideAnotherFileResolvesAgainstThatFile(): void
    {
        $root = sys_get_temp_dir() . '/lv-ref-scope-' . bin2hex(random_bytes(4));
        mkdir($root . '/common', 0o755, true);
        $document = static fn(array $schemas): string => (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ]);
        // The decoy: same file name as the real neighbour, one directory up, without its schemas.
        file_put_contents($root . '/colours.json', $document(['Unrelated' => ['type' => 'string']]));
        file_put_contents(filename: $root . '/common/colours.json', data: $document([
            'Palette' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
            'Painter' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]],
        ]));
        file_put_contents(filename: $root . '/common/canvas.json', data: $document([
            'Tint' => ['type' => 'object', 'properties' => ['shade' => ['oneOf' => [
                ['$ref' => 'colours.json#/components/schemas/Palette'],
                ['type' => 'integer'],
            ]]]],
            'Stroke' => [
                'type' => 'object',
                'required' => ['kind'],
                'properties' => ['kind' => ['type' => 'string']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['signed' => '#/components/schemas/SignedStroke']],
            ],
            'SignedStroke' => ['allOf' => [
                ['$ref' => '#/components/schemas/Stroke'],
                ['type' => 'object', 'properties' => ['painter' => ['$ref' => 'colours.json#/components/schemas/Painter']]],
            ]],
        ]));
        file_put_contents(filename: $root . '/main.json', data: $document(['Probe' => ['type' => 'object', 'properties' => [
            'tint' => ['$ref' => 'common/canvas.json#/components/schemas/Tint'],
            'stroke' => ['$ref' => 'common/canvas.json#/components/schemas/Stroke'],
        ]]]));

        try {
            (new GenerateDtoCommand())->generateFromFile($root . '/main.json', $root . '/out', 'LvRefScope', 'laravel');
            $generated = [];
            // A referenced file's classes are placed beside the output, by the file they come from.
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (str_ends_with((string)$file, '.php')) {
                    $generated[] = (string)file_get_contents((string)$file);
                }
            }
            $tint = current(array_filter($generated, static fn(string $code): bool => str_contains($code, 'final class Tint')));
            $this->assertIsString($tint);
            // The enum branch is checked with its own members, read from the right file.
            $this->assertStringContainsString("'crimson'", $tint);
        } finally {
            foreach (new RecursiveIteratorIterator(
                iterator: new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                mode: RecursiveIteratorIterator::CHILD_FIRST,
            ) as $entry) {
                $entry->isDir() ? rmdir((string)$entry) : unlink((string)$entry);
            }
            rmdir($root);
        }
    }

    /**
     * A scalar where a list belongs is ONE mistake and reads as one: `array` beside `list` reported it
     * twice, and `list` alone already asks `is_array()`.
     */
    public function testAScalarForAListIsReportedOnce(): void
    {
        $fqcn = $this->generateProbe('scalarForList', ['type' => 'array', 'items' => ['type' => 'integer']]);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $errors = $this->validatorFactory()->make(['f' => '1'], $rules)->errors()->get('f');

        $this->assertCount(1, $errors);
        $this->assertTrue($this->validatorFactory()->make(['f' => [1, 2]], $rules)->passes());
    }

    /**
     * An int-backed enum read from the wire as a string — every query and path value is one — passes
     * `Rule::enum`, and `from()` under strict types refused it: a 500 for a correct request.
     */
    public function testAnIntBackedEnumIsBuiltFromItsStringForm(): void
    {
        $fqcn = $this->generateProbe('intEnumString', ['type' => 'integer', 'enum' => [0, 1]]);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $validator = $this->validatorFactory()->make(['f' => '1'], $rules);
        $this->assertTrue($validator->passes());

        $dto = call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        $this->assertSame(1, $dto->getF()->value);
        $this->assertFalse($this->validatorFactory()->make(['f' => '2'], $rules)->passes());
    }

    /**
     * `create()` writes what it is passed, as in every mode: an explicit `null` is `"key": null`. Before
     * 3.0 it read a null argument as "not given" and left the key out. A response that leaves a key out
     * is built from an array by `fromValidated()`; a schema default is kept when the argument is left
     * out.
     */
    public function testCreateWritesWhatItIsPassed(): void
    {
        $fqcn = $this->generateProbeClass(namespace: 'LvRuleCreate', schema: [
            'type' => 'object',
            'required' => ['code'],
            'properties' => [
                'code' => ['type' => 'string'],
                'hint' => ['type' => 'string', 'nullable' => true],
                'tone' => ['type' => 'string', 'nullable' => true, 'default' => 'warm'],
            ],
        ]);

        $this->assertSame(['code' => 'x', 'hint' => null, 'tone' => null], call_user_func([$fqcn, 'create'], code: 'x', hint: null, tone: null)->toArray());
        $this->assertSame(['code' => 'x', 'hint' => 'h', 'tone' => 'warm'], call_user_func([$fqcn, 'create'], code: 'x', hint: 'h')->toArray());
        $this->assertSame(['code' => 'x', 'hint' => null, 'tone' => null], (new $fqcn(code: 'x', tone: null))->toArray());
        $this->assertSame(['code' => 'x'], call_user_func([$fqcn, 'fromValidated'], ['code' => 'x'])->toArray());
        $this->assertSame(['code' => 'x', 'hint' => null], call_user_func([$fqcn, 'fromValidated'], ['code' => 'x', 'hint' => null])->toArray());
    }

    /**
     * A container whose items are a union of classes, or that is itself a union of a list and a map,
     * has a bare `array` type: its DTO items were written as `{}` from private state, and the map's
     * keys were dropped by `array_values()`.
     */
    public function testAnUntypedContainerWritesItsItemsAndKeys(): void
    {
        $leaf = ['type' => 'object', 'required' => ['label'], 'properties' => ['label' => ['type' => 'string']]];
        $list = $this->generateProbe(key: 'unionItems', propertySchema: [
            'type' => 'array',
            'items' => ['oneOf' => [['$ref' => '#/components/schemas/Leaf'], ['type' => 'integer']]],
        ], extraSchemas: ['Leaf' => $leaf]);
        $leafClass = substr($list, 0, (int)strrpos($list, '\\')) . '\Leaf';
        $this->assertSame(
            expected: ['f' => [['label' => 'a'], 7]],
            actual: json_decode((string)json_encode((new $list(f: [new $leafClass(label: 'a'), 7]))->toArray()), true),
        );

        $shape = $this->generateProbe(key: 'listOrMap', propertySchema: ['anyOf' => [
            ['type' => 'array', 'items' => ['type' => 'string']],
            ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ]]);
        $this->assertSame('{"f":{"702":"alpha","beta":"gamma"}}', json_encode((new $shape(f: [702 => 'alpha', 'beta' => 'gamma']))->toArray()));
        $this->assertSame('{"f":["alpha"]}', json_encode((new $shape(f: ['alpha']))->toArray()));
    }

    /**
     * A nested rule names an enum of a shared file, which lives in that file's namespace. Written by its
     * short name it resolved into the class's own namespace — "class not found", a 500 on the first
     * `rules()` call — so it is written in full and the file imports it.
     */
    public function testANestedEnumRuleOfAnotherNamespaceResolves(): void
    {
        $root = sys_get_temp_dir() . '/lv-enum-ns-' . bin2hex(random_bytes(4));
        mkdir($root . '/common', 0o755, true);
        $document = static fn(array $schemas): string => (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ]);
        file_put_contents(filename: $root . '/common/shared.json', data: $document([
            'Colour' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
            'Swatch' => ['type' => 'object', 'required' => ['colour'], 'properties' => ['colour' => ['$ref' => '#/components/schemas/Colour']]],
        ]));
        file_put_contents(filename: $root . '/main.json', data: $document(['Palette' => [
            'type' => 'object',
            'required' => ['swatches'],
            'properties' => ['swatches' => ['type' => 'array', 'items' => ['$ref' => 'common/shared.json#/components/schemas/Swatch']]],
        ]]));

        try {
            (new GenerateDtoCommand())->generateFromFile($root . '/main.json', $root . '/out', 'LvEnumNs', 'laravel');
            $classes = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                $code = str_ends_with((string)$file, '.php') ? (string)file_get_contents((string)$file) : '';
                if (preg_match('/^namespace (\S+);/m', $code, $namespace) === 1
                    && preg_match('/^(?:final class|enum|interface) (\w+)/m', $code, $name) === 1) {
                    $classes[$namespace[1] . '\\' . $name[1]] = (string)$file;
                }
            }
            spl_autoload_register(static function (string $class) use ($classes): void {
                if (array_key_exists($class, $classes)) {
                    require_once $classes[$class];
                }
            });
            $palette = (string)current(array_filter(array_keys($classes), static fn(string $class): bool => str_ends_with($class, '\Palette')));
            $colour = (string)current(array_filter(array_keys($classes), static fn(string $class): bool => str_ends_with($class, '\Colour')));
            $this->assertNotSame(substr($palette, 0, (int)strrpos($palette, '\\')), substr($colour, 0, (int)strrpos($colour, '\\')));

            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$palette, 'rules']);
            $this->assertTrue($this->validatorFactory()->make(['swatches' => [['colour' => 'azure']]], $rules)->passes());
            $this->assertFalse($this->validatorFactory()->make(['swatches' => [['colour' => 'olive']]], $rules)->passes());
        } finally {
            foreach (new RecursiveIteratorIterator(
                iterator: new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                mode: RecursiveIteratorIterator::CHILD_FIRST,
            ) as $entry) {
                $entry->isDir() ? rmdir((string)$entry) : unlink((string)$entry);
            }
            rmdir($root);
        }
    }

    /**
     * The values of a map whose value schema is a union — no class to type them with — were written by
     * `openApiJsonObjects()`, which only walked arrays: a DTO value reached `json_encode()` as `{}`.
     */
    public function testAMapOfUnionValuesWritesItsDtoValues(): void
    {
        $leaf = ['type' => 'object', 'required' => ['label'], 'properties' => ['label' => ['type' => 'string']]];
        $fqcn = $this->generateProbe(key: 'mapOfUnion', propertySchema: [
            'type' => 'object',
            'additionalProperties' => ['oneOf' => [['$ref' => '#/components/schemas/Leaf'], ['type' => 'integer']]],
        ], extraSchemas: ['Leaf' => $leaf]);
        $leafClass = substr($fqcn, 0, (int)strrpos($fqcn, '\\')) . '\Leaf';

        $this->assertSame(
            expected: '{"f":{"alpha":{"label":"a"},"beta":7}}',
            actual: json_encode((new $fqcn(f: ['alpha' => new $leafClass(label: 'a'), 'beta' => 7]))->toArray()),
        );
    }

    /**
     * A property with a schema default is known either way — absent IS the default — so `toArray()`
     * writes it always, as runtime and Symfony mode do. Gated on presence, an explicit `false` equal to
     * the default `false` left the response.
     */
    public function testAPropertyWithADefaultIsAlwaysWritten(): void
    {
        $fqcn = $this->generateProbeClass(namespace: 'LvRuleDefaultWritten', schema: [
            'type' => 'object',
            'required' => ['code'],
            'properties' => ['code' => ['type' => 'string'], 'urgent' => ['type' => 'boolean', 'default' => false]],
        ]);

        $this->assertSame(['code' => 'x', 'urgent' => false], (new $fqcn(code: 'x', urgent: false))->toArray());
        $this->assertSame(['code' => 'x', 'urgent' => false], (new $fqcn(code: 'x'))->toArray());
        $this->assertSame(['code' => 'x', 'urgent' => true], (new $fqcn(code: 'x', urgent: true))->toArray());
    }

    /**
     * `required` and a `default` contradict each other; runtime and Symfony mode let the default win,
     * and so does this one now — `present` refused a payload without the key here and nowhere else. The
     * generator names the schema.
     */
    public function testARequiredPropertyWithADefaultTakesTheDefaultWhenAbsent(): void
    {
        $target = $this->outputDirectory . '/LvRuleRequiredDefault';
        mkdir($target, 0o755, true);
        $command = new GenerateDtoCommand();
        $command->generateFromArray(
            openApi: ['openapi' => '3.1.0', 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'required' => ['page', 'size'],
                'properties' => ['page' => ['type' => 'integer'], 'size' => ['type' => 'integer', 'default' => 50]],
            ]]]],
            outputDirectory: $target,
            namespace: 'LvRuleRequiredDefault',
            mode: 'laravel',
        );
        require_once $target . '/Probe.php';

        /** @var array<string, mixed> $rules */
        $rules = call_user_func(['LvRuleRequiredDefault\Probe', 'rules']);
        $validator = $this->validatorFactory()->make(['page' => 2], $rules);
        $this->assertTrue($validator->passes());
        $this->assertSame(50, call_user_func(['LvRuleRequiredDefault\Probe', 'fromValidated'], $validator->validated())->getSize());
        $this->assertFalse($this->validatorFactory()->make(['size' => 5], $rules)->passes(), 'a required key without a default is still required');
        $this->assertCount(expectedCount: 1, haystack: array_filter(
            array: $command->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, '"size" in `required` and gives it a `default`'),
        ));
    }

    /**
     * An interpreter error sits under the field it is about, as a rule's error does: a key missing
     * inside a variant is `f.score`, not `f`, so a client can mark the field. A claim a Laravel rule
     * also makes is reported as that rule, so it reads like the rest of the error bag.
     */
    public function testAnInterpreterErrorIsKeyedByTheFieldItNames(): void
    {
        $fqcn = $this->generateProbe(key: 'leaf error key', propertySchema: ['$ref' => '#/components/schemas/Palette'], extraSchemas: [
            'Palette' => [
                'type' => 'object',
                'required' => ['kind'],
                'properties' => ['kind' => ['type' => 'string']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                    'warm' => '#/components/schemas/WarmPalette',
                    'cold' => '#/components/schemas/ColdPalette',
                ]],
            ],
            'WarmPalette' => ['allOf' => [
                ['$ref' => '#/components/schemas/Palette'],
                ['type' => 'object', 'required' => ['score'], 'properties' => ['score' => ['type' => 'integer']]],
            ]],
            'ColdPalette' => ['allOf' => [
                ['$ref' => '#/components/schemas/Palette'],
                ['type' => 'object', 'required' => ['depth'], 'properties' => ['depth' => ['type' => 'integer']]],
            ]],
        ]);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $errors = function (array $data) use ($fqcn, $rules): array {
            $validator = $this->validatorFactory()->make($data, $rules);
            call_user_func([$fqcn, 'withValidator'], $validator);

            return $validator->errors()->toArray();
        };

        $this->assertSame(['f.score' => ['field "f".score is required.']], $errors(['f' => ['kind' => 'warm']]));
        $this->assertSame(['f.score' => ['field "f".score must be of type integer.']], $errors(['f' => ['kind' => 'warm', 'score' => 'x']]));
        // One mistake, one message.
        $this->assertSame(['f.kind' => ['field "f".kind must be one of: "warm", "cold".']], $errors(['f' => ['kind' => 'red']]));
        $this->assertSame([], $errors(['f' => ['kind' => 'cold', 'depth' => 2]]));
    }

    /**
     * A list of an int-backed enum read from the query string — `?levels[]=2`, the item a string —
     * passes and is built as the case, as a scalar enum property is. The interpreter compared the
     * members strictly and refused it. In a JSON body the string is still refused, by the raw check.
     */
    public function testAListOfAnIntEnumAcceptsItsStringForm(): void
    {
        $fqcn = $this->generateProbe(key: 'int enum list', propertySchema: [
            'type' => 'array',
            'items' => ['$ref' => '#/components/schemas/Level'],
        ], extraSchemas: ['Level' => ['type' => 'integer', 'enum' => [1, 2, 3]]]);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);

        $validator = $this->validatorFactory()->make(['f' => ['2', 3]], $rules);
        call_user_func([$fqcn, 'withValidator'], $validator);
        $this->assertSame([], $validator->errors()->toArray());
        $dto = call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        $this->assertSame([2, 3], array_map(static fn(BackedEnum $level): int|string => $level->value, $dto->getF()));

        $rejected = $this->validatorFactory()->make(['f' => ['9']], $rules);
        call_user_func([$fqcn, 'withValidator'], $rejected);
        $this->assertSame(['f.0'], array_keys($rejected->errors()->toArray()));

        // A JSON body has types of its own: there `"2"` is a string, refused as for a plain integer — once,
        // by its type; the `enum` beside it says nothing more about a value of the wrong type (5.3.7).
        $stringInBody = $this->validatorFactory()->make(['f' => ['2']], $rules);
        call_user_func([$fqcn, 'withValidator'], $stringInBody, '{"f":["2"]}');
        $this->assertSame(['f.0' => ['field "f"[0] must be of type integer.']], $stringInBody->errors()->toArray());
    }

    /**
     * `oneOf` of `$ref`s with a discriminator, written on the property itself: checked against the
     * variant the discriminator names — not against every branch, which told a circle it lacked a
     * square's `side` — and built as that variant, where the array reached a constructor typed
     * `Circle|Square` and threw.
     */
    public function testAnInlineDiscriminatedPropertyIsCheckedAndBuiltAsItsVariant(): void
    {
        $fqcn = $this->generateProbe(key: 'inline discriminator', propertySchema: [
            'oneOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                'circle' => '#/components/schemas/Circle',
                'square' => '#/components/schemas/Square',
            ]],
        ], extraSchemas: [
            'Circle' => [
                'type' => 'object',
                'required' => ['kind', 'radius'],
                'properties' => ['kind' => ['type' => 'string'], 'radius' => ['type' => 'integer', 'minimum' => 1]],
            ],
            'Square' => [
                'type' => 'object',
                'required' => ['kind', 'side'],
                'properties' => ['kind' => ['type' => 'string'], 'side' => ['type' => 'integer']],
            ],
        ]);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $validate = function (array $data) use ($fqcn, $rules): \Illuminate\Validation\Validator {
            $validator = $this->validatorFactory()->make($data, $rules);
            call_user_func([$fqcn, 'withValidator'], $validator);

            return $validator;
        };

        $this->assertSame(['f.radius' => ['field "f".radius is required.']], $validate(['f' => ['kind' => 'circle']])->errors()->toArray());
        $this->assertSame(['f.kind' => ['field "f".kind must be one of: "circle", "square".']], $validate(['f' => ['kind' => 'oval']])->errors()->toArray());
        $this->assertTrue($validate(['f' => 'x'])->fails());

        $validator = $validate(['f' => ['kind' => 'square', 'side' => 2]]);
        $this->assertTrue($validator->passes());
        $dto = call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        $this->assertStringEndsWith('\Square', get_class($dto->getF()));
        $this->assertSame(['f' => ['kind' => 'square', 'side' => 2]], $dto->toArray());
    }

    /**
     * `json_encode()` — and so `response()->json()` — writes a DTO as its `toArray()`: before, a DTO
     * handed to it whole came out `{}`, its properties being private. An object with nothing to write
     * is `{}`, never `[]`.
     */
    public function testADtoEncodesAsItsArray(): void
    {
        $fqcn = $this->generateProbe(key: 'json serializable', propertySchema: ['type' => 'object', 'properties' => [
            'code' => ['type' => 'string'],
        ]]);
        $dto = call_user_func([$fqcn, 'fromValidated'], ['f' => ['code' => 'x']]);

        $this->assertInstanceOf(JsonSerializable::class, $dto);
        $this->assertSame('{"f":{"code":"x"}}', json_encode($dto));
        $this->assertSame('{"f":{}}', json_encode(call_user_func([$fqcn, 'fromValidated'], ['f' => []])));
    }

    /**
     * Whether a nested class has wire-shape paths to check was cached per class, also when the answer
     * had stopped at a cycle: rendered first, `Alpha` asked about `Beta` with itself already on the way,
     * cached "nothing below", and `Widget` — which the cycle does not pass through — read that and
     * dropped the check of `beta.alpha.n`.
     */
    public function testACycleSeenFirstFromInsideDoesNotHideTheNestedChecksFromAnotherParent(): void
    {
        $namespace = 'LvRuleCycleCache';
        $target = $this->outputDirectory . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Alpha' => ['type' => 'object', 'properties' => ['n' => ['type' => 'integer'], 'beta' => ['$ref' => '#/components/schemas/Beta']]],
                    'Beta' => ['type' => 'object', 'properties' => ['alpha' => ['$ref' => '#/components/schemas/Alpha']]],
                    'Widget' => ['type' => 'object', 'properties' => ['beta' => ['$ref' => '#/components/schemas/Beta']]],
                ]],
            ],
            outputDirectory: $target,
            namespace: $namespace,
            mode: 'laravel',
        );
        spl_autoload_register(static function (string $class) use ($target, $namespace): void {
            $file = $target . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
                require_once $file;
            }
        });
        $fqcn = $namespace . '\Widget';
        $fails = function (string $json) use ($fqcn): bool {
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$fqcn, 'rules']);
            $validator = $this->validatorFactory()->make((array)json_decode($json, true), $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, $json);

            return $validator->fails();
        };

        $this->assertTrue($fails('{"beta":{"alpha":{"n":"5"}}}'));
        $this->assertFalse($fails('{"beta":{"alpha":{"n":5}}}'));
    }

    /**
     * A `$ref` to a class carrying `anyOf`/`oneOf` keeps its `array` rule, whether that class is a union
     * interface with a scalar branch or a concrete class whose `anyOf` only lists required keys: the
     * property can only be hydrated from an object, and a scalar let through reached `fromValidated()`
     * as a TypeError — a 500 where the request deserved a 422.
     */
    public function testAReferenceToAClassWithAnyOfStillRefusesAScalar(): void
    {
        $fqcn = $this->generateProbe(
            key: 'reference to a class with anyOf refuses a scalar',
            propertySchema: ['$ref' => '#/components/schemas/Choice'],
            extraSchemas: [
                'Leaf' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
                'Choice' => ['oneOf' => [['$ref' => '#/components/schemas/Leaf'], ['type' => 'string']]],
            ],
        );
        $shapeFqcn = $this->generateProbe(
            key: 'reference to a concrete class with anyOf refuses a scalar',
            propertySchema: ['$ref' => '#/components/schemas/Shape'],
            extraSchemas: ['Shape' => [
                'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
                'anyOf' => [['required' => ['a']], ['required' => ['b']]],
            ]],
        );

        // The union names a string branch of its own, so a string is a valid `Choice` since 2.15.145: the
        // reference is written out where it is used, and the union's own check (not a rule) judges it.
        foreach (['5', 'null'] as $invalid) {
            $this->assertNotSame([], $this->rawBodyErrors(fqcn: $fqcn, json: '{"f":' . $invalid . '}'), $invalid . ' must be refused');
        }
        $this->assertSame([], $this->rawBodyErrors(fqcn: $fqcn, json: '{"f":"hello"}'));
        $this->assertSame('hello', call_user_func([$fqcn, 'fromValidated'], ['f' => 'hello'])->getF());

        foreach (['hello', 5, null] as $invalid) {
            $validator = $this->validatorFactory()->make(['f' => $invalid], call_user_func([$shapeFqcn, 'rules']));
            $this->assertTrue($validator->fails(), sprintf('%s: %s must be refused', $shapeFqcn, json_encode($invalid)));
        }
        $validator = $this->validatorFactory()->make(['f' => ['a' => 'x']], call_user_func([$shapeFqcn, 'rules']));
        $this->assertFalse($validator->fails());
        $this->assertNotNull(call_user_func([$shapeFqcn, 'fromValidated'], $validator->validated())->getF());
    }

    /**
     * A `$ref` to a union of objects: the union's own check refuses a scalar with one sentence, and an
     * `array` rule beside it said the same thing a second time. A union with a scalar branch needs the
     * rule — there the union accepts the scalar and the DTO cannot hold it — and says it once too.
     */
    public function testAReferenceToAUnionReportsAScalarOnce(): void
    {
        $leaves = [
            'Em' => ['type' => 'object', 'required' => ['type', 'e'], 'properties' => ['type' => ['type' => 'string'], 'e' => ['type' => 'string']]],
            'Ph' => ['type' => 'object', 'required' => ['type', 'p'], 'properties' => ['type' => ['type' => 'string'], 'p' => ['type' => 'string']]],
        ];
        $objectsOnly = $this->generateProbe(
            key: 'reference to a union of objects reports a scalar once',
            propertySchema: ['$ref' => '#/components/schemas/Contact'],
            extraSchemas: [...$leaves, 'Contact' => [
                'oneOf' => [['$ref' => '#/components/schemas/Em'], ['$ref' => '#/components/schemas/Ph']],
                'discriminator' => ['propertyName' => 'type', 'mapping' => ['em' => '#/components/schemas/Em', 'ph' => '#/components/schemas/Ph']],
            ]],
        );
        $withScalar = $this->generateProbe(
            key: 'reference to a union with a scalar branch reports a scalar once',
            propertySchema: ['$ref' => '#/components/schemas/Contact'],
            extraSchemas: [...$leaves, 'Contact' => ['oneOf' => [['$ref' => '#/components/schemas/Em'], ['type' => 'string']]]],
        );

        // `"x"` matches the string branch of the second union, so only the first refuses it.
        foreach ([$objectsOnly => ['"x"', '5', 'null'], $withScalar => ['5', 'null']] as $fqcn => $invalidValues) {
            foreach ($invalidValues as $invalid) {
                $errors = $this->rawBodyErrors(fqcn: $fqcn, json: '{"f":' . $invalid . '}');
                $this->assertCount(1, $errors['f'] ?? [], sprintf('%s %s: %s', $fqcn, $invalid, json_encode($errors)));
            }
        }
        $this->assertSame([], $this->rawBodyErrors(fqcn: $withScalar, json: '{"f":"x"}'));
        $valid = '{"f":{"type":"em","e":"a"}}';
        $this->assertSame([], $this->rawBodyErrors(fqcn: $objectsOnly, json: $valid));
        $this->assertNotNull(call_user_func([$objectsOnly, 'fromValidated'], json_decode($valid, true))->getF());
    }

    /**
     * A union whose null branch is spelled the 3.1 way, `{type: 'null'}`, admits null like one written
     * with `nullable: true`: the rules let it through and the DTO holds it.
     */
    public function testAReferenceToAUnionWithANullBranchAdmitsNull(): void
    {
        $leaves = [
            'Em' => ['type' => 'object', 'required' => ['type', 'e'], 'properties' => ['type' => ['type' => 'string'], 'e' => ['type' => 'string']]],
            'Ph' => ['type' => 'object', 'required' => ['type', 'p'], 'properties' => ['type' => ['type' => 'string'], 'p' => ['type' => 'string']]],
        ];
        $discriminator = ['propertyName' => 'type', 'mapping' => ['em' => '#/components/schemas/Em', 'ph' => '#/components/schemas/Ph']];
        $spellings = [
            'null branch' => ['oneOf' => [['$ref' => '#/components/schemas/Em'], ['$ref' => '#/components/schemas/Ph'], ['type' => 'null']], 'discriminator' => $discriminator],
            'nullable keyword' => ['oneOf' => [['$ref' => '#/components/schemas/Em'], ['$ref' => '#/components/schemas/Ph']], 'nullable' => true, 'discriminator' => $discriminator],
        ];

        foreach ($spellings as $spelling => $union) {
            $fqcn = $this->generateProbe(
                key: 'reference to a union admits null: ' . $spelling,
                propertySchema: ['$ref' => '#/components/schemas/Contact'],
                extraSchemas: [...$leaves, 'Contact' => $union],
            );

            $this->assertSame([], $this->rawBodyErrors(fqcn: $fqcn, json: '{"f":null}'), $spelling);
            $this->assertNull(call_user_func([$fqcn, 'fromValidated'], ['f' => null])->getF(), $spelling);
            $this->assertNotSame([], $this->rawBodyErrors(fqcn: $fqcn, json: '{"f":"x"}'), $spelling);
        }
    }

    /**
     * The errors `rules()` and `withValidator()` report together for a raw JSON body.
     *
     * @return array<string, array<int, string>>
     */
    private function rawBodyErrors(string $fqcn, string $json): array
    {
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $validator = $this->validatorFactory()->make((array)json_decode($json, true), $rules);
        call_user_func([$fqcn, 'withValidator'], $validator, $json);

        return $validator->errors()->toArray();
    }
}
