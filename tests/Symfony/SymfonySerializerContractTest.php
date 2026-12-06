<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Symfony;

use DateTimeImmutable;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Recipe\ReadmeRecipe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;
use Throwable;

/**
 * What Symfony — not this generator — decides about a request payload.
 *
 * The README documents both halves of this and users act on it, so the claims are pinned here
 * rather than left to rot: which serializer pieces the generated DTOs depend on (two of them fail
 * SILENTLY when absent), and which HTTP status each kind of bad payload produces through
 * `#[MapRequestPayload]`. A Symfony upgrade that changes any of it should fail this test, not
 * quietly make the documentation wrong.
 */
final class SymfonySerializerContractTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-symfony-contract';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }

    private const ORDER_JSON = '{"first_name":"Jo","qty":2,"at":"2026-03-10T12:00:00+00:00","status":"new","lines":[{"sku":"AAA"}]}';

    /**
     * @return array<string, mixed>
     */
    private static function orderSpec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Order' => [
                        'type' => 'object',
                        'required' => ['first_name', 'qty', 'at', 'status', 'lines'],
                        'properties' => [
                            'first_name' => ['type' => 'string'],
                            'qty' => ['type' => 'integer'],
                            'at' => ['type' => 'string', 'format' => 'date-time'],
                            'status' => ['type' => 'string', 'enum' => ['new', 'done']],
                            'lines' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Line']],
                        ],
                    ],
                    'Line' => [
                        'type' => 'object',
                        'required' => ['sku'],
                        'properties' => ['sku' => ['type' => 'string', 'minLength' => 3]],
                    ],
                ],
            ],
        ];
    }

    public function testWithoutPhpDocExtractorNestedValidationSilentlyDisappears(): void
    {
        $fqcn = $this->generate(self::orderSpec(), 'ContractPhpDoc');
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $tooShort = str_replace('"sku":"AAA"', '"sku":"A"', self::ORDER_JSON);

        $complete = $this->serializer();
        $dto = $complete->deserialize($tooShort, $fqcn, 'json');
        $this->assertInstanceOf('ContractPhpDoc\Line', $dto->getLines()[0]);
        $this->assertCount(1, $validator->validate($dto), 'the nested minLength must be reported');

        // Same payload, same DTO, only PhpDocExtractor removed: the items never become DTOs, so
        // #[Assert\Valid] cascades into nothing and the violation vanishes without a trace.
        $withoutDocblocks = $this->serializer(phpDoc: false);
        $degraded = $withoutDocblocks->deserialize($tooShort, $fqcn, 'json');
        $this->assertIsArray($degraded->getLines()[0]);
        $this->assertCount(0, $validator->validate($degraded));
    }

    public function testWithoutDateTimeNormalizerADateBecomesNow(): void
    {
        $fqcn = $this->generate(self::orderSpec(), 'ContractDate');

        $dto = $this->serializer(dateTime: false)->deserialize(self::ORDER_JSON, $fqcn, 'json');

        $this->assertNotSame(
            expected: '2026-03-10T12:00:00+00:00',
            actual: $dto->getAt(),
            message: 'without DateTimeNormalizer the date is silently replaced by the current time',
        );
    }

    public function testWithoutTheNameConverterAnAliasedPropertyCannotBeBuilt(): void
    {
        $fqcn = $this->generate(self::orderSpec(), 'ContractAlias');
        $bare = new Serializer(
            normalizers: [new BackedEnumNormalizer(), new DateTimeNormalizer(), new ObjectNormalizer(), new ArrayDenormalizer()],
            encoders: [new JsonEncoder()],
        );

        $this->expectExceptionMessage('$firstName');
        $bare->deserialize(self::ORDER_JSON, $fqcn, 'json');
    }

    /**
     * @param array<string, mixed> $serializationContext
     */
    #[DataProvider('payloadProblemProvider')]
    public function testMapRequestPayloadStatusCodes(string $json, array $serializationContext, ?int $expectedStatus): void
    {
        $status = $this->resolvePayload('ContractStatus', $json, $serializationContext);

        $this->assertSame($expectedStatus, $status);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: ?int}>
     */
    public static function payloadProblemProvider(): array
    {
        $ok = self::ORDER_JSON;

        return [
            // Denormalization failures are collected by the resolver and reported as violations,
            // which is why they are 422 and not 400 — the generated constraints never see them.
            'wrong scalar type' => [str_replace('"qty":2', '"qty":"x"', $ok), [], 422],
            'unknown enum member' => [str_replace('"status":"new"', '"status":"nope"', $ok), [], 422],
            'missing required field' => [str_replace('"qty":2,', '', $ok), [], 422],
            'unparsable body' => ['{oops', [], 400],
            'unknown key is dropped' => [substr($ok, 0, -1) . ',"nope":1}', [], null],
            'valid payload' => [$ok, [], null],
        ];
    }

    /**
     * `null` for an object the schema does not let be null: the serializer turned it into an empty
     * object and the request went through. Through the real resolver it is a 422 now, required or
     * optional, and a missing required object is still reported as missing.
     */
    public function testNullForAnObjectIsA422ThroughTheResolver(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Order' => [
                        'type' => 'object',
                        'required' => ['ship'],
                        'properties' => [
                            'ship' => ['$ref' => '#/components/schemas/Address'],
                            'bill' => ['$ref' => '#/components/schemas/Address'],
                        ],
                    ],
                    'Address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
                ],
            ],
        ];
        $status = fn(string $json): ?int => $this->resolvePayload(
            namespace: 'ContractNullObject',
            json: $json,
            serializationContext: [],
            spec: $spec,
        );

        $this->assertNull($status('{"ship":{"city":"a"}}'));
        $this->assertNull($status('{"ship":{},"bill":{"city":"b"}}'));
        $this->assertSame(422, $status('{"ship":null}'));
        $this->assertSame(422, $status('{"ship":{"city":"a"},"bill":null}'));
        $this->assertSame(422, $status('{"bill":{"city":"b"}}'));
    }

    /**
     * What the resolver reports for a required field absent, `null` and of the wrong type. A required
     * object whose class requires a property is a TYPED constructor parameter, so its absence is named
     * by the class (3.0.0 printed `of type unknown`) and `null` is still refused — the class cannot be
     * built without its argument. An all-optional class and a nullable field keep the untyped
     * parameter: typed, `null` would build an empty object, and a missing key would become `null`.
     *
     * @param list<string>|null $expected null: the argument resolved
     */
    #[DataProvider('requiredFieldProvider')]
    public function testRequiredFieldRefusalsThroughTheResolver(string $field, mixed $value, ?array $expected): void
    {
        $violations = $this->resolverViolations(
            namespace: 'ContractRequiredField',
            json: self::easelPayload(field: $field, value: $value),
            spec: self::easelSpec(),
        );

        // Symfony words an unknown enum member differently from release to release (`of type int|string`
        // on 7.4, `was of an unexpected type` on 8.2): an expected `path: *` pins the path alone.
        $compared = $violations;
        foreach ($expected ?? [] as $index => $line) {
            if (str_ends_with($line, ': *') && is_string($violations[$index] ?? null)) {
                $compared[$index] = strstr($violations[$index], ': ', true) . ': *';
            }
        }

        $this->assertSame($expected, $compared);
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: list<string>|null}>
     */
    public static function requiredFieldProvider(): array
    {
        $unknown = 'This value should be of type unknown.';
        $int = 'This value should be of type int.';
        $enum = 'This value should be of type int|string.';

        return [
            'valid' => ['', null, null],
            // a class with a required property: typed
            'object absent' => ['frame', self::ABSENT, ['frame: This value should be of type ContractRequiredField\Frame.']],
            'object null' => ['frame', null, ['frame.width: ' . $int]],
            'object string' => ['frame', 'zz', ['frame.width: ' . $int]],
            'object list' => ['frame', [1, 2], ['frame.width: ' . $int]],
            // required only through a nullable property: typed as well
            'object with nullable required absent' => ['sketch', self::ABSENT, ['sketch: This value should be of type ContractRequiredField\Sketch.']],
            'object with nullable required null' => ['sketch', null, ['sketch.note: ' . $unknown]],
            // all-optional class: untyped, `null` refused at the enclosing object
            'all-optional object absent' => ['margin', self::ABSENT, ['margin: ' . $unknown]],
            'all-optional object null' => ['margin', null, [': ' . $unknown]],
            // nullable required object: untyped, so absent is refused and null accepted
            'nullable object absent' => ['backdrop', self::ABSENT, ['backdrop: ' . $unknown]],
            'nullable object null' => ['backdrop', null, null],
            'nullable object string' => ['backdrop', 'zz', ['backdrop: This value should be of type ContractRequiredField\Frame|null.']],
            'enum absent' => ['tone', self::ABSENT, ['tone: This value should be of type ContractRequiredField\OrderTone.']],
            'enum null' => ['tone', null, ['tone: ' . $enum]],
            'enum unknown member' => ['tone', 'zz', ['tone: *']],
            'nullable enum absent' => ['maybeTone', self::ABSENT, ['maybeTone: ' . $unknown]],
            'nullable enum null' => ['maybeTone', null, null],
            'nullable enum unknown member' => ['maybeTone', 'zz', ['maybeTone: *']],
        ];
    }

    /**
     * The `PayloadErrorListener` README.symfony shows tells a required field left out from one sent
     * wrong — by the serializer's hint, so a missing object, now named by its class, still reads as
     * required.
     */
    public function testTheReadmeListenerTellsAMissingFieldFromAWrongOne(): void
    {
        $listener = ReadmeRecipe::load(
            readme: 'README.symfony.md',
            heading: "### Turning the serializer's refusals into your own response",
            className: 'PayloadErrorListener',
        );
        $errors = function (string $field, mixed $value) use ($listener): mixed {
            $refusal = $this->resolverRefusal(
                namespace: 'ContractListener',
                json: self::easelPayload(field: $field, value: $value),
                serializationContext: [],
                spec: self::easelSpec(),
            );
            $this->assertInstanceOf(Throwable::class, $refusal);
            $kernel = new class implements HttpKernelInterface {
                public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
                {
                    return new Response();
                }
            };
            $event = new ExceptionEvent(
                kernel: $kernel,
                request: Request::create('/'),
                requestType: HttpKernelInterface::MAIN_REQUEST,
                e: $refusal,
            );
            (new $listener())($event);

            return json_decode((string)$event->getResponse()?->getContent(), true);
        };

        $this->assertSame(['errors' => ['frame' => 'This field is required.']], $errors('frame', self::ABSENT));
        $this->assertSame(['errors' => ['margin' => 'This field is required.']], $errors('margin', self::ABSENT));
        $this->assertSame(['errors' => ['maybeTone' => 'This field is required.']], $errors('maybeTone', self::ABSENT));
        $this->assertSame(['errors' => ['' => 'This value is not valid.']], $errors('margin', null));
    }

    private const string ABSENT = 'absent from the payload';

    /**
     * A valid `easelSpec()` body with one field replaced, or left out for `ABSENT`.
     */
    private static function easelPayload(string $field, mixed $value): string
    {
        $payload = [
            'frame' => ['width' => 1],
            'sketch' => ['note' => null],
            'margin' => ['width' => 2],
            'backdrop' => null,
            'tone' => 'teal',
            'maybeTone' => null,
        ];
        $sent = [];
        foreach ($payload as $name => $default) {
            if ($name !== $field) {
                $sent[$name] = $default;
            } elseif ($value !== self::ABSENT) {
                $sent[$name] = $value;
            }
        }

        return (string)json_encode($sent);
    }

    /**
     * @return array<string, mixed>
     */
    private static function easelSpec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Order' => [
                        'type' => 'object',
                        'required' => ['frame', 'sketch', 'margin', 'backdrop', 'tone', 'maybeTone'],
                        'properties' => [
                            'frame' => ['$ref' => '#/components/schemas/Frame'],
                            'sketch' => ['$ref' => '#/components/schemas/Sketch'],
                            'margin' => ['$ref' => '#/components/schemas/Margin'],
                            'backdrop' => ['oneOf' => [['$ref' => '#/components/schemas/Frame'], ['type' => 'null']]],
                            'tone' => ['type' => 'string', 'enum' => ['teal', 'plum']],
                            'maybeTone' => ['type' => ['string', 'null'], 'enum' => ['teal', 'plum', null]],
                        ],
                    ],
                    'Frame' => [
                        'type' => 'object',
                        'required' => ['width'],
                        'properties' => ['width' => ['type' => 'integer']],
                    ],
                    'Sketch' => [
                        'type' => 'object',
                        'required' => ['note'],
                        'properties' => ['note' => ['type' => ['string', 'null']]],
                    ],
                    'Margin' => ['type' => 'object', 'properties' => ['width' => ['type' => 'integer']]],
                ],
            ],
        ];
    }

    public function testStrictExtraAttributesEscapesAsAServerError(): void
    {
        // Documented sharp edge: ExtraAttributesException is neither PartialDenormalizationException
        // nor Serializer's InvalidArgumentException, the only two RequestPayloadValueResolver
        // catches, so asking for strict rejection yields a 500 unless the application maps it.
        $this->expectException(ExtraAttributesException::class);

        $this->resolvePayload(
            namespace: 'ContractStrict',
            json: substr(self::ORDER_JSON, 0, -1) . ',"nope":1}',
            serializationContext: [AbstractObjectNormalizer::ALLOW_EXTRA_ATTRIBUTES => false],
        );
    }

    /**
     * Symfony's own answer for PATCH is `OBJECT_TO_POPULATE`: deserialize into the existing object
     * so absent keys keep their current value. It does not work here, and it fails SILENTLY — a
     * `final readonly` class cannot have its properties written a second time, so the patch is
     * dropped without an exception. Pinned because it is the first thing a user will try.
     */
    public function testObjectToPopulateSilentlyDoesNothingOnAReadonlyDto(): void
    {
        $fqcn = $this->generate(self::orderSpec(), 'ContractPopulate');
        $statusEnum = $fqcn . 'Status';
        $existing = new $fqcn(
            firstName: 'old',
            qty: 1,
            at: new DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            status: $statusEnum::from('new'),
            lines: [],
        );

        $patched = $this->serializer()->deserialize(
            data: '{"first_name":"new"}',
            type: $fqcn,
            format: 'json',
            context: [AbstractNormalizer::OBJECT_TO_POPULATE => $existing],
        );

        $this->assertSame($existing, $patched, 'the same instance comes back');
        $this->assertSame('old', $patched->getFirstName(), 'and the payload was silently ignored');
    }

    /**
     * Presence tracking through the path a controller actually takes. The flags are set by the
     * setter, and the resolver reaches the setter through the same serializer — but that is a claim
     * about two moving parts, so it is checked here rather than assumed.
     */
    public function testPresenceFlagsSurviveTheControllerArgumentResolver(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Order' => [
                        'type' => 'object',
                        'required' => ['first_name'],
                        'properties' => [
                            'first_name' => ['type' => 'string'],
                            'note' => ['type' => ['string', 'null']],
                            'gift_wrap' => ['type' => ['boolean', 'null']],
                        ],
                    ],
                ],
            ],
        ];

        $fqcn = $this->generate($spec, 'ContractPresence');
        $resolver = new RequestPayloadValueResolver(
            serializer: $this->serializer(),
            validator: Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
        );

        $attribute = new MapRequestPayload();
        $attribute->metadata = new ArgumentMetadata('order', $fqcn, false, false, null, false, [$attribute]);
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
        $event = new ControllerArgumentsEvent(
            kernel: $kernel,
            controller: static fn(): null => null,
            arguments: [$attribute],
            request: Request::create(
                uri: '/',
                method: 'PATCH',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: '{"first_name":"Jo","note":null}',
            ),
            requestType: HttpKernelInterface::MAIN_REQUEST,
        );

        $resolver->onKernelControllerArguments($event);
        $dto = $event->getArguments()[0];

        $this->assertNull($dto->getNote());
        $this->assertNull($dto->getGiftWrap());
        $this->assertTrue($dto->isNoteProvided(), 'sent as null');
        $this->assertFalse($dto->isGiftWrapProvided(), 'never sent');
    }

    /**
     * Runs the payload through the real value resolver and returns the HTTP status it produced, or
     * null when the argument resolved cleanly.
     *
     * @param array<string, mixed> $serializationContext
     * @param array<string, mixed>|null $spec the document; null for `orderSpec()`
     */
    private function resolvePayload(string $namespace, string $json, array $serializationContext, ?array $spec = null): ?int
    {
        return $this->resolverRefusal(
            namespace: $namespace,
            json: $json,
            serializationContext: $serializationContext,
            spec: $spec,
        )?->getStatusCode();
    }

    /**
     * The violations the resolver reported, as `path: message`, or null when the argument resolved.
     *
     * @param array<string, mixed> $spec
     * @return list<string>|null
     */
    private function resolverViolations(string $namespace, string $json, array $spec): ?array
    {
        $refusal = $this->resolverRefusal(
            namespace: $namespace,
            json: $json,
            serializationContext: [],
            spec: $spec,
        );
        if ($refusal === null) {
            return null;
        }
        $this->assertSame(422, $refusal->getStatusCode());
        $failure = $refusal instanceof Throwable ? $refusal->getPrevious() : null;
        $this->assertInstanceOf(ValidationFailedException::class, $failure);
        $violations = [];
        foreach ($failure->getViolations() as $violation) {
            $violations[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
        }

        return $violations;
    }

    /**
     * @param array<string, mixed> $serializationContext
     * @param array<string, mixed>|null $spec the document; null for `orderSpec()`
     */
    private function resolverRefusal(string $namespace, string $json, array $serializationContext, ?array $spec): ?HttpExceptionInterface
    {
        $fqcn = $this->generate($spec ?? self::orderSpec(), $namespace);
        $resolver = new RequestPayloadValueResolver(
            serializer: $this->serializer(),
            validator: Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
        );

        $attribute = new MapRequestPayload(serializationContext: $serializationContext);
        $attribute->metadata = new ArgumentMetadata('order', $fqcn, false, false, null, false, [$attribute]);

        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };

        $event = new ControllerArgumentsEvent(
            kernel: $kernel,
            controller: static fn(): null => null,
            arguments: [$attribute],
            request: Request::create(
                uri: '/',
                method: 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: $json,
            ),
            requestType: HttpKernelInterface::MAIN_REQUEST,
        );

        try {
            $resolver->onKernelControllerArguments($event);
        } catch (HttpExceptionInterface $e) {
            return $e;
        }

        return null;
    }

    private function serializer(bool $phpDoc = true, bool $dateTime = true): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $extractors = $phpDoc ? [new PhpDocExtractor(), new ReflectionExtractor()] : [new ReflectionExtractor()];

        $normalizers = [new BackedEnumNormalizer()];
        if ($dateTime) {
            $normalizers[] = new DateTimeNormalizer();
        }
        $normalizers[] = new ObjectNormalizer(
            classMetadataFactory: $classMetadataFactory,
            nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
            propertyAccessor: null,
            propertyTypeExtractor: new PropertyInfoExtractor([], $extractors),
        );
        $normalizers[] = new ArrayDenormalizer();

        return new Serializer($normalizers, [new JsonEncoder()]);
    }

    /**
     * @param array<string, mixed> $spec
     * @return class-string
     */
    private function generate(array $spec, string $namespace, string $className = 'Order'): string
    {
        $target = $this->outputDirectory . '/' . $namespace;
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }

        (new GenerateDtoCommand())->generateFromArray($spec, $target, $namespace, 'symfony');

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
        $fqcn = $namespace . '\\' . $className;

        return $fqcn;
    }
}
