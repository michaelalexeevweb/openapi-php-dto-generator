<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A JSON object the wire schema leaves open — a free-form value, a `type: [object, array]`, a union of a map and
 * a list — is written back as the object the body sent, at any depth.
 *
 * Decoded, `{}` is the `[]` a list is, and only the raw body tells them apart. Laravel and laravel-data read it
 * at paths written out for the request class, which stopped short (5.4.0):
 *
 *   - a free-form member below a union branch no class stands for: `{"m":{},"x":{"y":{}}}` went out `"y":[]`;
 *   - a free-form value of a map of objects (laravel-data): `{"x":{"y":{}}}` went out `"y":[]`;
 *   - an untyped value, a `type: [object, array]` and a map-or-list union of a class held two or three lists
 *     down, or below the class again (a self-reference): `{}` went out `[]`.
 *
 * Both modes now walk the request body by the class's wire schema and keep each such object an object. Runtime,
 * which decodes the body itself, is the oracle: each payload goes back exactly as sent.
 */
final class HeldFreeFormObjectParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, string> */
    private const array PAYLOADS = [
        'below a classless union branch' => '{"either":{"m":{},"x":{"y":{}}}}',
        'free-form map value' => '{"bags":{"x":{"y":{}}}}',
        'open values two lists down' => '{"rows":[[{"loose":{},"mix":{},"pick":{}}]]}',
        'open values three lists down' => '{"cubes":[[[{"loose":{"a":{}},"mix":{"b":{}},"pick":{}}]]]}',
        'open values below the class again' => '{"nook":{"inner":{"loose":{},"mix":{},"pick":{}}}}',
        'open values in a map of lists' => '{"shelves":{"a":[{"loose":{},"mix":{}}]}}',
        'lists stay lists' => '{"either":{"m":{},"x":{"y":[]}},"rows":[[{"loose":[],"mix":[],"pick":[]}]]}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-held-free-form-object';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnOpenObjectIsWrittenBackAsTheBodySentIt(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'held-free-form-object');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $written = [];
        foreach (self::PAYLOADS as $name => $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Shed', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $written[$name] = $outcome->verdict === PayloadVerdict::Accepted
                ? $this->writtenBack($outcome)
                : $outcome->verdict->name . ': ' . $outcome->detail;
        }

        $this->assertSame(self::PAYLOADS, $written);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    private function writtenBack(PayloadOutcome $outcome): string
    {
        if ($outcome->encoded !== null) {
            return $outcome->encoded;
        }
        $this->assertInstanceOf(GeneratedDtoInterface::class, $outcome->dto);

        return (new DtoNormalizer())->toJson($outcome->dto);
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Tag' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]],
                'Crate' => ['type' => 'object', 'properties' => [
                    'loose' => new stdClass(),
                    'mix' => ['type' => ['object', 'array']],
                    'pick' => ['oneOf' => [
                        ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                        ['type' => 'array', 'items' => ['type' => 'integer']],
                    ]],
                    'inner' => $ref('Crate'),
                ]],
                'Shed' => ['type' => 'object', 'properties' => [
                    'either' => ['oneOf' => [
                        $ref('Tag'),
                        ['type' => 'object', 'required' => ['m'], 'additionalProperties' => ['type' => 'object']],
                    ]],
                    'bags' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']],
                    'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ref('Crate')]],
                    'cubes' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ref('Crate')]]],
                    'nook' => $ref('Crate'),
                    'shelves' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => $ref('Crate')]],
                ]],
            ]],
        ];
    }
}
