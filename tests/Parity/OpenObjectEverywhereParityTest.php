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
 * A JSON object is written back as the object the body sent wherever it stands (5.4.0):
 *
 *   - below a member of a discriminated union, read by its tag (`if` / `then`): `{"free":{}}` went out `[]`;
 *   - in a recursive union of a map, a list and a scalar (`$defs`): every `{}` below the first went out `[]`;
 *   - as an item of a list held as decoded whose union names a class (`oneOf: [class, list]`): `{}` went out `[]`;
 *   - in a `type: [object, array]` value holding a class (laravel-data): its `{}` went out `[]`;
 *   - a map whose keys are `0..n-1` (laravel-data), and a class whose properties are named so: went out a list;
 *   - a class recursion past 63 levels (laravel-data): its `{}` went out `[]`.
 *
 * Runtime, which decodes the body itself, is the oracle: each payload goes back exactly as sent.
 */
final class OpenObjectEverywhereParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, string> */
    private const array PAYLOADS = [
        'tagged member' => '{"critter":{"kind":"purr","free":{},"fo":{"a":{}},"tl":[{}],"sub":{"free":{}}}}',
        'tagged member in a list' => '{"critters":[{"kind":"purr","free":{},"fo":{"a":{}},"tl":[{}],"sub":{"free":{}}}]}',
        'tagged member beside a scalar, an item' => '{"mixed":[{"kind":"woof","bones":[{}]},1]}',
        'recursive union' => '{"tangle":{"a":{},"b":[],"c":[{}],"d":{"e":{"f":{}}}}}',
        'recursive union, an empty object' => '{"tangle":{}}',
        'recursive union, a key 0' => '{"tangle":{"0":{}}}',
        'class or list item held as decoded' => '{"heap":[{"n":1,"free":{}},[{"free":{}}],[],3,{}]}',
        'object or array holding a class' => '{"either":{"twig":{"n":1,"free":{},"m":{}}}}',
        'map keyed 0..n-1' => '{"pouches":{"0":{},"1":{}}}',
        'map of integers keyed 0..n-1' => '{"counts":{"0":1,"1":2}}',
        'free object keyed 0..n-1' => '{"fo":{"0":"a","1":"b"}}',
        'class property named 0' => '{"digits":{"0":{}}}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-open-object-everywhere';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnObjectIsWrittenBackAsTheBodySentIt(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'open-object-everywhere');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $payloads = [...self::PAYLOADS, 'class recursion 70 deep' => self::deepKnot(70)];
        $written = [];
        foreach ($payloads as $name => $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Kennel', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $written[$name] = $outcome->verdict === PayloadVerdict::Accepted
                ? $this->writtenBack($outcome)
                : $outcome->verdict->name . ': ' . $outcome->detail;
        }

        $this->assertSame($payloads, $written);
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

    private static function deepKnot(int $levels): string
    {
        $json = '{"any":{}}';
        for ($level = 1; $level < $levels; $level++) {
            $json = '{"kid":' . $json . ',"any":{}}';
        }

        return '{"knot":' . $json . '}';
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
                'Twig' => ['type' => 'object', 'properties' => [
                    'n' => ['type' => 'integer'],
                    'free' => new stdClass(),
                    'm' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                ]],
                'Nest' => ['type' => 'object', 'properties' => ['free' => new stdClass()]],
                'Purr' => ['type' => 'object', 'required' => ['kind'], 'properties' => [
                    'kind' => ['type' => 'string'],
                    'free' => new stdClass(),
                    'fo' => ['type' => 'object'],
                    'tl' => ['type' => 'array', 'items' => new stdClass()],
                    'sub' => $ref('Nest'),
                ]],
                'Woof' => ['type' => 'object', 'required' => ['kind'], 'properties' => [
                    'kind' => ['type' => 'string'],
                    'bones' => ['type' => 'array', 'items' => ['type' => 'object']],
                ]],
                'Critter' => [
                    'oneOf' => [$ref('Purr'), $ref('Woof')],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['purr' => '#/components/schemas/Purr', 'woof' => '#/components/schemas/Woof']],
                ],
                'Tangle' => ['anyOf' => [
                    ['type' => 'object', 'additionalProperties' => $ref('Tangle')],
                    ['type' => 'array', 'items' => $ref('Tangle')],
                    ['type' => 'integer'],
                ]],
                'Digits' => ['type' => 'object', 'properties' => ['0' => ['type' => 'object']]],
                'Knot' => ['type' => 'object', 'properties' => ['kid' => $ref('Knot'), 'any' => new stdClass()]],
                'Kennel' => ['type' => 'object', 'properties' => [
                    'critter' => $ref('Critter'),
                    'critters' => ['type' => 'array', 'items' => $ref('Critter')],
                    'mixed' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Critter'), ['type' => 'integer']]]],
                    'tangle' => $ref('Tangle'),
                    'heap' => ['type' => 'array', 'items' => ['oneOf' => [
                        $ref('Twig'),
                        ['type' => 'array', 'items' => $ref('Twig')],
                        ['type' => 'integer'],
                    ]]],
                    'either' => ['type' => ['object', 'array'], 'properties' => ['twig' => $ref('Twig')], 'items' => $ref('Twig')],
                    'pouches' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']],
                    'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                    'fo' => ['type' => 'object'],
                    'digits' => $ref('Digits'),
                    'knot' => $ref('Knot'),
                ]],
            ]],
        ];
    }
}
