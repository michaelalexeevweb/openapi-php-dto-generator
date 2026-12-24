<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use Closure;
use Fiber;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * One `DtoDeserializer` serves every request of a process, and in Swoole two of them run as coroutines that
 * switch in the middle of a call. Each public call runs on a copy of its own (`forOneCall()`), with union
 * trials of its own: the state a call keeps while it runs — whether its body was decoded by the service
 * itself, the open union trials and the objects they remember — is that call's alone.
 *
 * Fibers stand in for coroutines: a validator of the application's own suspends the fiber in the middle of a
 * call — while the body is judged, and inside an open union trial — and a second call runs to its end on the
 * same instance meanwhile.
 */
final class PerCallIsolationTest extends TestCase
{
    private string $root;

    private string $namespace;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-per-call-' . bin2hex(random_bytes(6));
        $this->namespace = 'PerCall' . bin2hex(random_bytes(6));
        $object = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];
        $toy = ['$ref' => '#/components/schemas/Toy'];
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [
                    'Box' => $object(['size' => ['type' => 'integer']]),
                    'Toy' => $object(['color' => ['type' => 'string']]),
                    // Two members that both hold `{"name", "toy"}`: the trial asks the judge which one to keep.
                    'Cat' => $object(['name' => ['type' => 'string'], 'toy' => $toy, 'purr' => ['type' => 'boolean']]),
                    'Dog' => $object(['name' => ['type' => 'string'], 'toy' => $toy, 'bark' => ['type' => 'boolean']]),
                    'Holder' => $object(['pet' => ['anyOf' => [
                        ['$ref' => '#/components/schemas/Cat'],
                        ['$ref' => '#/components/schemas/Dog'],
                    ]]]),
                ]],
            ],
            outputDirectory: $this->root,
            namespace: $this->namespace,
        );
        foreach (['Box', 'Toy', 'Cat', 'Dog', 'Holder'] as $class) {
            require $this->root . '/' . $class . '.php';
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root);
    }

    /**
     * A body the service decodes itself is read with every JSON object kept a `stdClass`, so `[]` there is a JSON
     * array; a value handed in decoded may be `{}` decoded associatively. A call that ran on the shared instance
     * while another one was judging its body read the other's flag, and refused the `[]` it is given as `{}`.
     */
    public function testACallStartedWhileAnotherJudgesItsBodyReadsItsOwnValueAsItsOwn(): void
    {
        $box = $this->namespace . '\Box';
        $point = new SuspendPoint(static fn(mixed $value): bool => $value instanceof stdClass && property_exists($value, 'size'));
        $deserializer = new DtoDeserializer(new SuspendingValidator(inner: new DtoValidator(), point: $point));

        $first = new Fiber(static fn(): object => $deserializer->deserialize(
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"size":3}'),
            dtoClass: $box,
        ));
        $first->start();
        $this->assertTrue($first->isSuspended(), 'the first call waits while its body is judged');

        // Handed over decoded associatively: `[]` is the empty object `{}` here.
        $second = $this->outcome(static fn(): object => $deserializer->deserializeValue(data: [], type: $box));
        $this->assertInstanceOf($box, $second);

        $first->resume();
        $built = $first->getReturn();
        $this->assertInstanceOf($box, $built);
        $this->assertSame(['size' => 3], $built->toArray());

        // The first call left nothing behind: a body of its own refuses `[]` for the object.
        $this->assertStringContainsString(
            'array',
            (string)$this->outcome(static fn(): object => $deserializer->deserialize(
                request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '[]'),
                dtoClass: $box,
            )),
        );
    }

    /**
     * A union trial remembers each nested object it built, so a recursive union stays linear. That memory is the
     * call's: a second call handed the same decoded value while the first one's trial was open took the first
     * one's DTOs instead of building its own.
     */
    public function testACallStartedInsideAnotherCallsUnionTrialBuildsItsOwnObjects(): void
    {
        $holder = $this->namespace . '\Holder';
        $cat = $this->namespace . '\Cat';
        $decoded = json_decode('{"pet":{"name":"ab","toy":{"color":"red"}}}', false);
        $this->assertInstanceOf(stdClass::class, $decoded);
        // The judge is asked which of two equal members to keep with the trial still open.
        $point = new SuspendPoint(static fn(mixed $value): bool => $value === $decoded->pet);
        $deserializer = new DtoDeserializer(new SuspendingValidator(inner: new DtoValidator(), point: $point));

        $first = new Fiber(static fn(): object => $deserializer->deserializeValue(data: $decoded, type: $holder));
        $first->start();
        $this->assertTrue($first->isSuspended(), 'the first call waits inside its union trial');

        $second = $this->outcome(static fn(): object => $deserializer->deserializeValue(data: $decoded, type: $holder));
        $this->assertInstanceOf($holder, $second);

        $first->resume();
        $built = $first->getReturn();
        $this->assertInstanceOf($holder, $built);

        $expected = ['pet' => ['name' => 'ab', 'toy' => ['color' => 'red']]];
        $this->assertSame($expected, json_decode((string)json_encode($built), true));
        $this->assertSame($expected, json_decode((string)json_encode($second), true));
        $this->assertInstanceOf($cat, $built->getPet());
        $this->assertInstanceOf($cat, $second->getPet());
        $this->assertNotSame($built->getPet(), $second->getPet(), 'each call builds its own member');
        $this->assertNotSame($built->getPet()->getToy(), $second->getPet()->getToy(), 'each call builds its own nested object');
    }

    /**
     * The value a call returns, or the message it failed with.
     *
     * @param Closure(): object $call
     */
    private function outcome(Closure $call): object|string
    {
        try {
            return $call();
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }
}

/**
 * Where a call suspends: the first value the predicate picks, inside a fiber; once.
 */
final class SuspendPoint
{
    private bool $armed = true;

    /**
     * @param Closure(mixed): bool $picks
     */
    public function __construct(
        private readonly Closure $picks,
    ) {
    }

    public function reached(mixed $value): void
    {
        if ($this->armed && Fiber::getCurrent() !== null && ($this->picks)($value)) {
            $this->armed = false;
            Fiber::suspend();
        }
    }
}

/**
 * The default validator, behind a seam that suspends the running fiber — where an application's own validator
 * may wait on I/O.
 */
final class SuspendingValidator implements DtoValidatorInterface
{
    public function __construct(
        private readonly DtoValidatorInterface $inner,
        private readonly SuspendPoint $point,
    ) {
    }

    public function validate(string $subject, mixed $value, array $constraints): array
    {
        $this->point->reached($value);

        return $this->inner->validate($subject, $value, $constraints);
    }

    public function validateReportingEngine(string $subject, mixed $value, array $constraints): array
    {
        $this->point->reached($value);

        return $this->inner->validateReportingEngine($subject, $value, $constraints);
    }

    public function validateReportingViolations(string $subject, mixed $value, array $constraints): array
    {
        $this->point->reached($value);

        return $this->inner->validateReportingViolations($subject, $value, $constraints);
    }

    public function readingEmptyArraysAsJsonArrays(): self
    {
        return new self(inner: $this->inner->readingEmptyArraysAsJsonArrays(), point: $this->point);
    }

    public function judgingTheWire(): self
    {
        return new self(inner: $this->inner->judgingTheWire(), point: $this->point);
    }

    public function readingScalarsFromStrings(): self
    {
        return new self(inner: $this->inner->readingScalarsFromStrings(), point: $this->point);
    }

    public function judgingAResponse(): self
    {
        return new self(inner: $this->inner->judgingAResponse(), point: $this->point);
    }
}
