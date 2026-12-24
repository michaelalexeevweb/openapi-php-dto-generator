<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A body nested deeper than `json_decode()` reads (512 levels) is no body the DTO can be built from. laravel-data
 * built an empty object from it — the request's JSON came back as no data, and a class with nothing required
 * accepted that — and Laravel's `withValidator()` did the same with the raw body in hand.
 */
final class BodyPastJsonDepthParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-body-past-json-depth';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testEveryModeRefusesABodyPastTheDecodingDepth(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor($generationMode, 'body-past-json-depth'), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $shallow = $this->payloadOutcome($generationMode, $fqcn, '{"label":"red","extra":[[1]]}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertSame(PayloadVerdict::Accepted, $shallow->verdict, $shallow->detail);
        $deep = $this->payloadOutcome($generationMode, $fqcn, self::deepBody(), self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertSame(PayloadVerdict::Refused, $deep->verdict, $deep->detail);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /**
     * The FormRequest recipe hands `withValidator()` the raw body; Laravel's own decoding of it gave up, so the
     * validator holds no data at all.
     */
    public function testLaravelRefusesARawBodyPastTheDecodingDepth(): void
    {
        $fqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor(GenerationMode::Laravel, 'body-past-json-depth-raw'), mode: GenerationMode::Laravel->value);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);

        $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make([], $rules);
        call_user_func([$fqcn, 'withValidator'], $validator, self::deepBody());
        $this->assertTrue($validator->fails());
        $this->assertSame(['payload' => ['payload exceeds maximum validation depth.']], $validator->errors()->toArray());

        // A body that is no JSON at all — a form — still leaves the validator's data as it is.
        $form = (new Factory(new Translator(new ArrayLoader(), 'en')))->make(['label' => 'red'], $rules);
        call_user_func([$fqcn, 'withValidator'], $form, 'label=red');
        $this->assertFalse($form->fails(), $form->errors()->toJson());
    }

    /**
     * `validateAndCreate($array)` while such a request is bound validates data of its own: the request's depth
     * says nothing about it. It was refused "payload exceeds maximum validation depth".
     */
    public function testLaravelDataJudgesItsOwnDataBesideABodyPastTheDecodingDepth(): void
    {
        $fqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor(GenerationMode::LaravelData, 'body-past-json-depth-own'), mode: GenerationMode::LaravelData->value);
        LaravelDataContainer::boot();

        $outcome = static fn(array $data): string => (string)LaravelDataContainer::withRequest(self::deepBody(), static function () use ($fqcn, $data): string {
            try {
                return 'built ' . json_encode(call_user_func([$fqcn, 'validateAndCreate'], $data));
            } catch (ValidationException $exception) {
                return 'refused ' . json_encode($exception->errors());
            }
        });
        $this->assertSame('built {"label":"red"}', $outcome(['label' => 'red']));
        $this->assertStringStartsWith('refused {"label"', $outcome(['label' => 5]));
    }

    /**
     * `from($request)` with a key the body does not hold — merged in by middleware, a form field — validates
     * the request still: refused for its depth. Read as an empty body, the merged key passed for data of the
     * validator's own, and the object was built from it, the body ignored.
     */
    public function testLaravelDataRefusesTheRequestPastTheDecodingDepthWithAKeyMergedIn(): void
    {
        $fqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor(GenerationMode::LaravelData, 'body-past-json-depth-merged'), mode: GenerationMode::LaravelData->value);
        LaravelDataContainer::boot();
        $container = Container::getInstance();
        $outcome = static function (Request $request, callable $work) use ($container): string {
            $container->instance('request', $request);
            try {
                return 'built ' . json_encode($work($request));
            } catch (ValidationException $exception) {
                return 'refused ' . json_encode($exception->errors());
            } finally {
                $container->forgetInstance('request');
            }
        };
        $from = static fn(Request $request): mixed => call_user_func([$fqcn, 'from'], $request);
        $depthRefusal = 'refused {"payload":["payload exceeds maximum validation depth."]}';

        $merged = Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: self::deepBody());
        $merged->merge(['label' => 'red']);
        $this->assertSame($depthRefusal, $outcome($merged, $from));
        $form = Request::create(uri: '/', method: 'POST', parameters: ['label' => 'red'], server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: self::deepBody());
        $this->assertSame($depthRefusal, $outcome($form, $from));
        $shallow = Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"label":"red"}');
        $this->assertSame('built {"label":"red"}', $outcome($shallow, $from));

        // Data of its own, beside a query parameter of the same name, is no request input.
        $queried = Request::create(uri: '/?label=blue', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: self::deepBody());
        $own = static fn(): mixed => call_user_func([$fqcn, 'validateAndCreate'], ['label' => 'red']);
        $this->assertSame('built {"label":"red"}', $outcome($queried, $own));
    }

    private static function deepBody(): string
    {
        return '{"label":"red","extra":' . str_repeat('[', 600) . str_repeat(']', 600) . '}';
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'label' => ['type' => 'string'],
                    'extra' => ['type' => 'array'],
                ]],
            ]],
        ];
    }
}
