<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A JSON body that is no object — `null`, `true`, `123`, `"x"` — for a root class (5.4.0). Runtime refuses it:
 * a DTO is built from an object. laravel and laravel-data judged it against the root schema instead, so
 * `type: [object, 'null']` took `null` and built `{}` from whatever query keys Laravel merged in, while a plain
 * `type: object` refused it. Both refuse every such body now, whatever else the root schema admits; a request
 * without a body (a form, a query alone) is judged on its data as before.
 */
final class NonObjectBodyParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const array CLASSES = ['Plain', 'Nullable'];

    private const array NON_OBJECT_BODIES = ['null', 'true', '123', '"x"'];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-non-object-body';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('bodyModes')]
    public function testANonObjectBodyIsRefused(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'non-object-body');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        foreach (self::CLASSES as $class) {
            $this->assertSame(PayloadVerdict::Accepted, $this->payloadOutcome($generationMode, $namespace . '\\' . $class, '{"size":1}')->verdict, $class);
            foreach (self::NON_OBJECT_BODIES as $body) {
                $outcome = $this->payloadOutcome($generationMode, $namespace . '\\' . $class, $body);
                $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $class . ' ' . $body . ': ' . $outcome->detail);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodyModes(): iterable
    {
        foreach ([GenerationMode::Runtime, GenerationMode::LaravelData] as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /**
     * laravel, as its FormRequest runs: the validator's data is the query Laravel merged in, the raw body is
     * what the client sent. The body is judged, the query is not the body.
     */
    public function testLaravelRefusesANonObjectBodyBesideQueryData(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::Laravel, 'non-object-body');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: 'laravel');

        $verdicts = [];
        foreach (self::CLASSES as $class) {
            $fqcn = $namespace . '\\' . $class;
            foreach ([...self::NON_OBJECT_BODIES, '', '{"size":1}'] as $body) {
                /** @var array<string, mixed> $rules */
                $rules = call_user_func([$fqcn, 'rules']);
                // A JSON object body is the data; without one the data is the query alone.
                $decoded = json_decode($body, true);
                $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make(is_array($decoded) ? $decoded : ['size' => '1'], $rules);
                call_user_func([$fqcn, 'withValidator'], $validator, $body);
                $verdicts[$class . ' ' . $body] = $validator->fails() ? $validator->errors()->first() : 'accepted';
            }
        }

        $refused = 'payload must be of type object.';
        $this->assertSame([
            'Plain null' => $refused,
            'Plain true' => $refused,
            'Plain 123' => $refused,
            'Plain "x"' => $refused,
            'Plain ' => 'accepted',
            'Plain {"size":1}' => 'accepted',
            'Nullable null' => $refused,
            'Nullable true' => $refused,
            'Nullable 123' => $refused,
            'Nullable "x"' => $refused,
            'Nullable ' => 'accepted',
            'Nullable {"size":1}' => 'accepted',
        ], $verdicts);
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $body = static fn(string $name): array => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $name]]]];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/plain' => ['post' => ['operationId' => 'putPlain', 'requestBody' => $body('Plain'), 'responses' => ['204' => ['description' => 'stored']]]],
                '/api/test/nullable' => ['post' => ['operationId' => 'putNullable', 'requestBody' => $body('Nullable'), 'responses' => ['204' => ['description' => 'stored']]]],
            ],
            'components' => ['schemas' => [
                'Plain' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]],
                'Nullable' => ['type' => ['object', 'null'], 'properties' => ['size' => ['type' => 'integer']]],
            ]],
        ];
    }
}
