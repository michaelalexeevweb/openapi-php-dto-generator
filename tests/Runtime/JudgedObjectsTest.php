<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use Closure;
use Fiber;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoJudgedObjects;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use WeakReference;

/**
 * The opt-in {@see DtoJudgedObjects}: a DTO the deserializer built from a JSON body its wire schema accepted is
 * not judged a second time by a normalizer sharing the registry — that very object only, of a class judged
 * alike as a request and as a response. Everything else is judged as before, and nothing changes without it.
 */
final class JudgedObjectsTest extends TestCase
{
    private string $root;

    private string $namespace;

    /** @var Closure(string): void */
    private Closure $autoload;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-judged-' . bin2hex(random_bytes(6));
        $this->namespace = 'Judged' . bin2hex(random_bytes(6));
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [
                    'Toy' => ['type' => 'object', 'required' => ['color'], 'properties' => ['color' => ['type' => 'string', 'minLength' => 2]]],
                    'Pet' => ['type' => 'object', 'required' => ['name', 'toy'], 'properties' => [
                        'name' => ['type' => 'string', 'minLength' => 2],
                        'toy' => ['$ref' => '#/components/schemas/Toy'],
                        'tags' => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'string']],
                    ]],
                    // A request sends `secret`, a response leaves it out: the two are judged by different rules.
                    'Login' => ['type' => 'object', 'required' => ['user', 'secret'], 'properties' => [
                        'user' => ['type' => 'string'],
                        'secret' => ['type' => 'string', 'writeOnly' => true],
                    ]],
                    // Accepted bodies a built DTO writes differently, so the written body is refused — see
                    // testABodyTheBuildChangesIsJudgedAsWritten().
                    'Few' => ['type' => 'object', 'minProperties' => 2, 'properties' => ['a' => ['type' => 'integer']]],
                    'Dependent' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'dependentRequired' => ['a' => ['zz']]],
                    'Stamp' => ['type' => 'object', 'properties' => ['at' => ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$']]],
                    'Brief' => ['type' => 'object', 'properties' => ['at' => ['type' => 'string', 'format' => 'date-time', 'maxLength' => 20]]],
                    'Crate' => ['type' => 'object', 'properties' => ['list' => [
                        'type' => 'array',
                        'items' => ['type' => 'object', 'minProperties' => 1, 'properties' => ['a' => ['type' => 'integer']]],
                    ]]],
                    'Alpha' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'minLength' => 5]]],
                    'Beta' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']]],
                    'Holder' => ['type' => 'object', 'properties' => ['u' => ['oneOf' => [
                        ['$ref' => '#/components/schemas/Alpha'],
                        ['$ref' => '#/components/schemas/Beta'],
                    ]]]],
                ]],
            ],
            outputDirectory: $this->root,
            namespace: $this->namespace,
        );
        $this->autoload = function (string $class): void {
            $file = $this->root . '/' . substr($class, strlen($this->namespace) + 1) . '.php';
            if (str_starts_with($class, $this->namespace . '\\') && is_file($file)) {
                require_once $file;
            }
        };
        spl_autoload_register($this->autoload);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoload);
        foreach (glob($this->root . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root);
    }

    public function testAnAcceptedBodyIsNotJudgedAgainAndWritesTheSame(): void
    {
        $judged = new DtoJudgedObjects();
        $counting = new CountingValidator(inner: new DtoValidator());
        $pet = (new DtoDeserializer(judgedObjects: $judged))->deserialize(request: $this->json('{"name":"Rex","toy":{"color":"red"},"tags":["a"]}'), dtoClass: $this->namespace . '\Pet');
        $this->assertInstanceOf(GeneratedDtoInterface::class, $pet);

        $trusting = new DtoNormalizer(constraintValidator: $counting, judgedObjects: $judged);
        $this->assertTrue($judged->holds($pet));
        $this->assertSame([], $trusting->validate($pet));
        $written = $trusting->validateAndNormalizeToArray($pet);
        $this->assertSame(0, $counting->calls, 'the judge is not asked');

        $this->assertSame((new DtoNormalizer())->validateAndNormalizeToArray($pet), $written, 'the same payload as the judged path');
        $this->assertSame(['name' => 'Rex', 'toy' => ['color' => 'red'], 'tags' => ['a']], $written);
    }

    public function testEverythingElseIsJudgedInFull(): void
    {
        $judged = new DtoJudgedObjects();
        $deserializer = new DtoDeserializer(judgedObjects: $judged);
        $pet = $deserializer->deserialize(request: $this->json('{"name":"Rex","toy":{"color":"red"}}'), dtoClass: $this->namespace . '\Pet');
        $this->assertInstanceOf(GeneratedDtoInterface::class, $pet);
        $toyOfPet = $pet->getToy();
        $this->assertInstanceOf(GeneratedDtoInterface::class, $toyOfPet);

        $cases = [
            // Off: a normalizer without the registry judges what the deserializer noted.
            'normalizer without the registry' => [null, $pet],
            'a nested DTO on its own' => [$judged, $toyOfPet],
            'a copy' => [$judged, clone $pet],
            'a DTO built by hand' => [$judged, $deserializer->deserializeValue(data: ['name' => 'Rex', 'toy' => ['color' => 'red']], type: $this->namespace . '\Pet')],
        ];
        foreach ($cases as $case => [$registry, $dto]) {
            $counting = new CountingValidator(inner: new DtoValidator());
            $this->assertInstanceOf(GeneratedDtoInterface::class, $dto);
            $this->assertSame([], (new DtoNormalizer(constraintValidator: $counting, judgedObjects: $registry))->validate($dto), $case);
            $this->assertGreaterThan(0, $counting->calls, $case . ': judged');
        }
    }

    public function testADeserializerWithoutTheRegistryNotesNothing(): void
    {
        $judged = new DtoJudgedObjects();
        $pet = (new DtoDeserializer())->deserialize(request: $this->json('{"name":"Rex","toy":{"color":"red"}}'), dtoClass: $this->namespace . '\Pet');

        $this->assertFalse($judged->holds($pet));
    }

    public function testABodyNotJudgedWholeAsJsonIsNotNoted(): void
    {
        $judged = new DtoJudgedObjects();
        $deserializer = new DtoDeserializer(judgedObjects: $judged);

        // A property the query fills where the body leaves it out: judged with every source, not as the body.
        $filled = $deserializer->deserialize(
            request: Request::create(uri: '/?name=Rex', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"toy":{"color":"red"}}'),
            dtoClass: $this->namespace . '\Pet',
        );
        $this->assertFalse($judged->holds($filled), 'a body the query completed');

        $form = $deserializer->deserialize(
            request: Request::create(uri: '/', method: 'POST', parameters: ['user' => 'ann', 'secret' => 'x'], server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']),
            dtoClass: $this->namespace . '\Login',
        );
        $this->assertFalse($judged->holds($form), 'a form body');
    }

    public function testAClassWithReadOrWriteOnlyIsStillJudgedAsTheResponse(): void
    {
        $judged = new DtoJudgedObjects();
        $login = (new DtoDeserializer(judgedObjects: $judged))->deserialize(request: $this->json('{"user":"ann","secret":"x"}'), dtoClass: $this->namespace . '\Login');
        $this->assertFalse($judged->holds($login));

        $counting = new CountingValidator(inner: new DtoValidator());
        (new DtoNormalizer(constraintValidator: $counting, judgedObjects: $judged))->validate($login);
        $this->assertGreaterThan(0, $counting->calls);
    }

    public function testAForgottenObjectIsJudgedAgain(): void
    {
        $judged = new DtoJudgedObjects();
        $pet = (new DtoDeserializer(judgedObjects: $judged))->deserialize(request: $this->json('{"name":"Rex","toy":{"color":"red"},"tags":["a","b"]}'), dtoClass: $this->namespace . '\Pet');
        // Changed in place after the body was accepted: three tags where two are allowed.
        $this->assertTrue(method_exists($pet, 'addItemToTags'));
        $pet->addItemToTags('c');
        $judged->forget($pet);

        $this->assertFalse($judged->holds($pet));
        $this->assertNotSame([], (new DtoNormalizer(judgedObjects: $judged))->validate($pet));
    }

    public function testTheRegistryHoldsNoObjectAlive(): void
    {
        $judged = new DtoJudgedObjects();
        $deserializer = new DtoDeserializer(judgedObjects: $judged);
        $pet = $deserializer->deserialize(request: $this->json('{"name":"Rex","toy":{"color":"red"}}'), dtoClass: $this->namespace . '\Pet');
        $this->assertTrue($judged->holds($pet));
        $reference = WeakReference::create($pet);

        $pet = null;

        $this->assertNull($reference->get(), 'freed with the last reference the application held');
    }

    /**
     * Two calls on one deserializer, the first suspended while its body is judged — as two coroutines of one
     * worker: the note goes to the object each call built, and a refused body notes nothing.
     */
    public function testCallsThatInterleaveNoteOnlyTheirOwnAcceptedObject(): void
    {
        $judged = new DtoJudgedObjects();
        $suspending = new CountingValidator(inner: new DtoValidator(), suspendWhen: static fn(mixed $value): bool => $value instanceof stdClass && ($value->name ?? null) === 'x');
        $deserializer = new DtoDeserializer(constraintValidator: $suspending, judgedObjects: $judged);
        $pet = $this->namespace . '\Pet';

        $refused = new Fiber(fn(): object => $deserializer->deserialize(request: $this->json('{"name":"x","toy":{"color":"red"}}'), dtoClass: $pet));
        $refused->start();
        $this->assertTrue($refused->isSuspended());

        $accepted = $deserializer->deserialize(request: $this->json('{"name":"Rex","toy":{"color":"red"}}'), dtoClass: $pet);
        $this->assertTrue($judged->holds($accepted));

        try {
            $refused->resume();
            $this->fail('the short name is refused');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('name', $exception->getMessage());
        }
        $this->assertTrue($judged->holds($accepted));
    }

    /**
     * A body the wire schema accepted, but whose DTO writes a body that schema refuses — a key dropped that
     * `minProperties`, `dependentRequired`, a nested `minProperties` or a `oneOf` counted, a date-time written
     * back as `+00:00` where a `pattern` or `maxLength` read the `Z`: noted, it was written unjudged. The
     * opt-in verdict is the opt-out one.
     */
    #[DataProvider('bodiesTheBuildChanges')]
    public function testABodyTheBuildChangesIsJudgedAsWritten(string $class, string $body): void
    {
        $judged = new DtoJudgedObjects();
        $dto = (new DtoDeserializer(judgedObjects: $judged))->deserialize(request: $this->json($body), dtoClass: $this->namespace . '\\' . $class);
        $this->assertInstanceOf(GeneratedDtoInterface::class, $dto);

        $judgedOnce = (new DtoNormalizer(judgedObjects: $judged))->validate($dto);
        $judgedAgain = (new DtoNormalizer())->validate($dto);
        $this->assertNotSame([], $judgedAgain, 'the written body is refused');
        $this->assertSame($judgedAgain, $judgedOnce);
        $this->assertFalse($judged->holds($dto));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function bodiesTheBuildChanges(): array
    {
        return [
            'minProperties counted a dropped key' => ['Few', '{"a":1,"zz":2}'],
            'dependentRequired named a dropped key' => ['Dependent', '{"a":1,"zz":2}'],
            'date-time pattern read the Z' => ['Stamp', '{"at":"2024-01-01T00:00:00Z"}'],
            'date-time maxLength read the Z' => ['Brief', '{"at":"2024-01-01T00:00:00Z"}'],
            'item minProperties counted a dropped key' => ['Crate', '{"list":[{"zz":1}]}'],
            'oneOf told the branches apart by a dropped key' => ['Holder', '{"u":{"a":"12345","b":1}}'],
        ];
    }

    public function testABodyWithAKeyTheBuildDropsIsNotNoted(): void
    {
        $judged = new DtoJudgedObjects();
        $deserializer = new DtoDeserializer(judgedObjects: $judged);

        $dropped = $deserializer->deserialize(request: $this->json('{"name":"Rex","toy":{"color":"red","size":3}}'), dtoClass: $this->namespace . '\Pet');
        $this->assertFalse($judged->holds($dropped), 'a nested key no property declares');
        $kept = $deserializer->deserialize(request: $this->json('{"name":"Rex","toy":{"color":"red"}}'), dtoClass: $this->namespace . '\Pet');
        $this->assertTrue($judged->holds($kept));
    }

    private function json(string $body): Request
    {
        return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }
}

/**
 * A validator that counts the judgements asked of it — and of every reading made from it — and can suspend the
 * running fiber on a value.
 */
final class CountingValidator implements DtoValidatorInterface
{
    public int $calls = 0;

    private ?self $origin = null;

    /**
     * @param (Closure(mixed): bool)|null $suspendWhen
     */
    public function __construct(
        private readonly DtoValidatorInterface $inner,
        private readonly ?Closure $suspendWhen = null,
    ) {
    }

    public function validate(string $subject, mixed $value, array $constraints): array
    {
        $this->asked($value);

        return $this->inner->validate($subject, $value, $constraints);
    }

    public function validateReportingEngine(string $subject, mixed $value, array $constraints): array
    {
        $this->asked($value);

        return $this->inner->validateReportingEngine($subject, $value, $constraints);
    }

    public function validateReportingViolations(string $subject, mixed $value, array $constraints): array
    {
        $this->asked($value);

        return $this->inner->validateReportingViolations($subject, $value, $constraints);
    }

    public function readingEmptyArraysAsJsonArrays(): self
    {
        return $this->reading($this->inner->readingEmptyArraysAsJsonArrays());
    }

    public function judgingTheWire(): self
    {
        return $this->reading($this->inner->judgingTheWire());
    }

    public function readingScalarsFromStrings(): self
    {
        return $this->reading($this->inner->readingScalarsFromStrings());
    }

    public function judgingAResponse(): self
    {
        return $this->reading($this->inner->judgingAResponse());
    }

    private function reading(DtoValidatorInterface $inner): self
    {
        $reading = new self(inner: $inner, suspendWhen: $this->suspendWhen);
        $reading->origin = $this->origin ?? $this;

        return $reading;
    }

    private function asked(mixed $value): void
    {
        $counter = $this->origin ?? $this;
        ++$counter->calls;
        if ($this->suspendWhen !== null && ($this->suspendWhen)($value) && Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }
    }
}
