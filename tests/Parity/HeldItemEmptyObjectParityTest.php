<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Transformation\TransformationContextFactory;

/**
 * An empty JSON object inside a class item two or three containers deep — `{"grid":[[{"extras":{}}]]}`,
 * `{"cube":[[[{"extras":{}}]]]}` — goes back out as `{}`.
 *
 * laravel-data builds no `Data` two containers deep and laravel none three deep: the item is the array the
 * payload decoded to, and its empty object the `[]` PHP spells it as. The way out read such an item as a bare
 * object and wrote its own `{}` back as `[]` — in laravel-data with the property names mapped or not. It is read
 * by the class's wire schema now (`openApiEmptyObjectsBySchema()`, 5.4.0).
 */
final class HeldItemEmptyObjectParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var list<string> */
    private const array PAYLOADS = [
        '{"grid":[[{"label":"a","extras":{},"inner":{"sizes":{}}},{}]]}',
        '{"shelves":{"s":[{"inner":{},"kids":[{"extras":{}}]}],"t":[]}}',
        '{"cube":[[[{"extras":{},"inner":{"sizes":{}}}],[]]]}',
        '{"cube":[[[{},{"label":"b"}]]]}',
        '{"tree":[[],[[]],[[[]]]]}',
        '{"grid":[[{"kids":[{"inner":{"sizes":{"a":1}},"extras":{}}],"extras":{"e":1}}]],"shelves":{}}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-held-item-empty-object';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnEmptyObjectStaysAnObject(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'held-item-empty-object');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        foreach (self::PAYLOADS as $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Probe', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $json . ': ' . $outcome->detail);
            if ($outcome->encoded !== null) {
                // Decoded to objects, so a `{}` written `[]` differs; the order of the keys does not count.
                $this->assertEquals(json_decode($json), json_decode($outcome->encoded), $outcome->encoded);
            }
        }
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
     * Asked not to map the property names, laravel-data writes each value under its PHP name — the same names
     * here — and the held items' empty objects stay `{}` all the same.
     */
    public function testLaravelDataKeepsTheObjectWithTheNamesUnmapped(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::LaravelData, 'held-item-empty-object');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: GenerationMode::LaravelData->value);
        LaravelDataContainer::boot();

        /** @var class-string<Data> $class */
        $class = $namespace . '\Probe';
        foreach (self::PAYLOADS as $json) {
            $dto = $class::validateAndCreate((array)json_decode($json, true));
            $unmapped = $dto->transform(TransformationContextFactory::create()->withPropertyNameMapping(false));
            $this->assertEquals(json_decode($json), json_decode((string)json_encode($unmapped)), (string)json_encode($unmapped));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $tag = ['$ref' => '#/components/schemas/Tag'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/probe' => ['post' => [
                'operationId' => 'putProbe',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                'responses' => ['204' => ['description' => 'stored']],
            ]]],
            'components' => ['schemas' => [
                'Tag' => [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string'],
                        'extras' => ['type' => 'object', 'additionalProperties' => true],
                        'inner' => ['type' => 'object', 'properties' => ['sizes' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]]],
                        'kids' => ['type' => 'array', 'items' => $tag],
                    ],
                ],
                // A list of itself: no class, its empty lists stay `[]` at every depth.
                'Tree' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tree']],
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'tree' => ['$ref' => '#/components/schemas/Tree'],
                        'grid' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $tag]],
                        'shelves' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => $tag]],
                        'cube' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $tag]]],
                    ],
                ],
            ]],
        ];
    }
}
