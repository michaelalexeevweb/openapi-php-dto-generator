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

/**
 * An empty JSON container is written back as the schema says it is — `{}` where it says object, `[]` where it
 * says list — wherever the class holds it as the array it decoded to, not as an object it built.
 *
 * Laravel and laravel-data guessed those positions from the PHP type, and guessed wrong (5.4.0):
 *
 *   - a class three containers deep (`array<array<array<Leaf>>>`): laravel wrote its empty map `[]`, the
 *     writer sniffing a bare `$ref` where the class arrived inlined;
 *   - the value of a union of a class and an object of no class (`oneOf: [$ref Leaf, {type: object,
 *     additionalProperties: {type: object}}]`), as a property, a list item and a map value: `{"m":{}}` went out
 *     `{"m":[]}`, and the class branch's `{"tufts":{}}` held in a list `[]`;
 *   - a `prefixItems` position: `[{},[]]` went out `[[],[]]`, and two deep laravel wrote `[{},[],{}]` as
 *     `[{},{},{}]` by `items`;
 *   - a `patternProperties` value two and three deep: `{"x1":{}}` went out `[]`.
 *
 * Both modes now write such a value by the class's wire schema. Runtime, which decodes the body itself, is the
 * oracle: each payload goes back exactly as sent.
 */
final class EmptyContainerBySchemaWriteBackParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, string> */
    private const array PAYLOADS = [
        // Cause: a class three containers deep, its map guessed.
        'class three deep' => '{"deep":[[[{"g":1,"tufts":{}}]]]}',
        // Cause: the value of a union branch of no class, and the class branch held decoded.
        'union property, classless branch' => '{"patch":{"m":{}}}',
        'union list item, both branches' => '{"patches":[{"g":1,"tufts":{}},{"m":{}}]}',
        'union map value, both branches' => '{"patchMap":{"k":{"g":1,"tufts":{}},"j":{"m":{}}}}',
        // Cause: `prefixItems` positions ignored.
        'prefixItems at the root' => '{"pair":[{},[]]}',
        'prefixItems beside items at the root' => '{"trio":[{},[],{}]}',
        'prefixItems and patternProperties two deep' => '{"rows":[[{"pair":[{},[]],"trio":[{},[],{}],"marks":{"x1":{},"y":[]}}]]}',
        'prefixItems and patternProperties three deep' => '{"rows3":[[[{"pair":[{},[]],"trio":[{},[],{}],"marks":{"x1":{},"y":[]}}]]]}',
        'patternProperties at the root' => '{"marks":{"x1":{},"y":[]}}',
        // Neighbours, written right already.
        'union property, class branch' => '{"patch":{"g":1,"tufts":{}}}',
        'union property, classless branch with keys' => '{"patch":{"m":{"k":1}}}',
        'empty list three deep' => '{"deep":[[[]]]}',
        'prefixItems with members' => '{"pair":[{"a":1},[1]]}',
        'empty union map' => '{"patchMap":{}}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-empty-container-by-schema';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnEmptyContainerIsWrittenBackAsTheSchemaSays(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'empty-container-by-schema');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $written = [];
        foreach (self::PAYLOADS as $name => $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Grove', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $written[$name] = $outcome->verdict === PayloadVerdict::Accepted
                ? $this->writtenBack($outcome)
                : $outcome->verdict->name . ': ' . $outcome->detail;
        }

        $this->assertSame(self::PAYLOADS, $written);
    }

    /**
     * A discriminated union handed a value that is no object (`{"pet":"x","n":1}`): laravel-data refused it on
     * its own, `pet expects object`, and never named `n`, which runtime and laravel report beside it. Its
     * `prepareForPipeline()` refuses such a value now with every other error of the payload, as it already did
     * for a discriminator it cannot read.
     */
    #[DataProvider('modes')]
    public function testANonObjectForADiscriminatedUnionIsReportedBesideEveryOtherError(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'empty-container-by-schema-morph');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $outcome = $this->payloadOutcome($generationMode, $namespace . '\Kennel', '{"pet":"x","n":1}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);

        $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $outcome->detail);
        $this->assertStringContainsString('"pet"', $outcome->detail);
        $this->assertStringContainsString('"n"', $outcome->detail);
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

    /**
     * The body an accepted DTO is written back as: runtime's normalizer, the JSON laravel and laravel-data encode.
     */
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
        $pair = ['type' => 'array', 'prefixItems' => [['type' => 'object'], ['type' => 'array']]];
        $trio = [...$pair, 'items' => ['type' => 'object']];
        $marks = ['type' => 'object', 'patternProperties' => ['^x' => ['type' => 'object']], 'additionalProperties' => ['type' => 'array']];
        $listOf = static fn(array $items): array => ['type' => 'array', 'items' => $items];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Leaf' => [
                    'type' => 'object',
                    'required' => ['g'],
                    'properties' => [
                        'g' => ['type' => 'integer'],
                        'tufts' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                    ],
                ],
                'Patch' => ['oneOf' => [
                    $ref('Leaf'),
                    ['type' => 'object', 'required' => ['m'], 'additionalProperties' => ['type' => 'object']],
                ]],
                'Bark' => ['type' => 'object', 'properties' => ['pair' => $pair, 'trio' => $trio, 'marks' => $marks]],
                'Grove' => ['type' => 'object', 'properties' => [
                    'deep' => $listOf($listOf($listOf($ref('Leaf')))),
                    'patch' => $ref('Patch'),
                    'patches' => $listOf($ref('Patch')),
                    'patchMap' => ['type' => 'object', 'additionalProperties' => $ref('Patch')],
                    'pair' => $pair,
                    'trio' => $trio,
                    'marks' => $marks,
                    'rows' => $listOf($listOf($ref('Bark'))),
                    'rows3' => $listOf($listOf($listOf($ref('Bark')))),
                ]],
                'Cat' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'paw' => ['type' => 'integer']]],
                'Dog' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'Pet' => [
                    'oneOf' => [$ref('Cat'), $ref('Dog')],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']],
                ],
                'Kennel' => ['type' => 'object', 'properties' => ['pet' => $ref('Pet'), 'n' => ['type' => 'integer', 'minimum' => 5]]],
            ]],
        ];
    }
}
