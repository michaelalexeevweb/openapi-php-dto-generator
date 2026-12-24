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
 * A JSON object below a class made by composition is written back as the object the body sent (5.4.0):
 *
 *   - a property composed by `allOf` of a class and an inline object (`allOf: [Pebble, {properties: {w: {}}}]`):
 *     the class the generator writes for it is in no wire schema, the walk knew the members of `Pebble` alone,
 *     and `{"w":{}}` went out `[]` — as a list item, one object deeper, beside a class with open members of its
 *     own, inside a union branch;
 *   - a component composed of two classes (`allOf: [Basket, Pebble]`) listed none of the open members it holds
 *     from them, and the class holding it did not name the property: `{"v":{}}` went out `[]`;
 *   - a union of a class and a free object (`anyOf: [Pebble, {type: object}]`): the class branch left a member
 *     it does not declare as decoded, the other branch put it back, the two disagreed and the value stayed as
 *     decoded — `{"b":{}}` went out `[]`.
 *
 * Runtime, which decodes the body itself, is the oracle: each payload goes back exactly as sent, and a body
 * the schema refuses is refused in every mode.
 */
final class OpenObjectComposedParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, string> */
    private const array PAYLOADS = [
        'class and inline member' => '{"a2":{"s":"x","w":{}}}',
        'class and inline member, an object in it' => '{"a2":{"s":"x","w":{"q":{}}}}',
        'class and inline member, a list' => '{"a2":{"s":"x","w":[]}}',
        'class with open members and inline member' => '{"a1":{"v":{},"w":{}}}',
        'composed component, its open member' => '{"a4":{"v":{},"s":"x"}}',
        'class and inline member, as list items' => '{"a6":[{"s":"x","w":{}},{"w":[]}]}',
        'class and inline object, an object deeper' => '{"a8":{"s":"x","w":{"deep":{}}}}',
        'class and inline list of free items' => '{"b3":{"s":"x","w":[{}]}}',
        'class and inline member in a union branch' => '{"b4":{"s":"x","w":{}}}',
        'class or free object, the class refused' => '{"u2":{"a":"x","b":{}}}',
        'class or free object, the class refused, an open member of it' => '{"u1":{"a":"x","free":{},"b":{}}}',
        'class or free object, as list items' => '{"u5":[{"b":{}},{"a":1}]}',
    ];

    /** @var array<string, string> */
    private const array REFUSED = [
        'class and inline member, a member of the wrong type' => '{"a2":{"s":1,"w":{}}}',
        'class or free object, a list' => '{"u2":[1]}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-open-object-composed';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnObjectBelowACompositionIsWrittenBackAsTheBodySentIt(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'open-object-composed');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $written = [];
        foreach (self::PAYLOADS as $name => $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Sampler', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $written[$name] = $outcome->verdict === PayloadVerdict::Accepted
                ? $this->writtenBack($outcome)
                : $outcome->verdict->name . ': ' . $outcome->detail;
        }
        $this->assertSame(self::PAYLOADS, $written);

        $verdicts = [];
        foreach (self::REFUSED as $name => $json) {
            $verdicts[$name] = $this->payloadOutcome($generationMode, $namespace . '\Sampler', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict;
        }
        $this->assertSame(array_map(static fn(): PayloadVerdict => PayloadVerdict::Refused, self::REFUSED), $verdicts);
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
        $free = new stdClass();
        $withFree = ['type' => 'object', 'properties' => ['w' => $free]];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Basket' => ['type' => 'object', 'properties' => ['v' => $free]],
                'Pebble' => ['type' => 'object', 'properties' => ['s' => ['type' => 'string']]],
                'Mosaic' => ['allOf' => [$ref('Basket'), $ref('Pebble')]],
                'Tile' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer'], 'free' => $free]],
                'Grain' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]],
                'Sampler' => ['type' => 'object', 'properties' => [
                    'a1' => ['allOf' => [$ref('Basket'), $withFree]],
                    'a2' => ['allOf' => [$ref('Pebble'), $withFree]],
                    'a4' => $ref('Mosaic'),
                    'a6' => ['type' => 'array', 'items' => ['allOf' => [$ref('Pebble'), $withFree]]],
                    'a8' => ['allOf' => [$ref('Pebble'), ['type' => 'object', 'properties' => ['w' => ['type' => 'object', 'properties' => ['deep' => $free]]]]]],
                    'b3' => ['allOf' => [$ref('Pebble'), ['type' => 'object', 'properties' => ['w' => ['type' => 'array', 'items' => $free]]]]],
                    'b4' => ['oneOf' => [
                        ['allOf' => [$ref('Pebble'), ['type' => 'object', 'required' => ['w'], 'properties' => ['w' => $free]]]],
                        ['type' => 'integer'],
                    ]],
                    'u1' => ['anyOf' => [$ref('Tile'), ['type' => 'object']]],
                    'u2' => ['anyOf' => [$ref('Grain'), ['type' => 'object']]],
                    'u5' => ['type' => 'array', 'items' => ['anyOf' => [$ref('Grain'), ['type' => 'object']]]],
                ]],
            ]],
        ];
    }
}
