<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminator whose tag names an enum component (`kind: {$ref: TraitKind}`) listing the mapping's
 * values in an order of its own. In 5.3.5 a subtype's wire schema held the tag to the mapping's keys a
 * second time beside the `$ref`, and every enum built from the mapping listed the values in mapping order,
 * so the refusal named them otherwise than the schema did (5.3.6). The check itself is unchanged: a value
 * the mapping does not name is still refused.
 */
final class DiscriminatorTagEnumParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'the subtype it is' => ['{"kind":"size","value":3}', PayloadVerdict::Accepted],
        'a value no mapping names' => ['{"kind":"stripe","value":3}', PayloadVerdict::Refused],
        'no tag' => ['{"value":3}', PayloadVerdict::Refused],
        'a value of the wrong type' => ['{"kind":"size","value":"big"}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-discriminator-tag-enum';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheTagIsHeldToTheMappingInTheSchemasOrder(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'discriminator-tag-enum');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Crashed ? ': ' . $outcome->detail : '');
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, $verdicts);

        // Mapping order is size, colour, shape; the enum's is colour, shape, size. No generated list of the
        // three follows the mapping.
        foreach (glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression("/'size',\\s*'colour',\\s*'shape'/", (string)file_get_contents($file), basename($file));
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
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $subtype = static fn(string $valueType): array => ['allOf' => [
            ['$ref' => '#/components/schemas/Trait'],
            ['type' => 'object', 'required' => ['value'], 'properties' => ['value' => ['type' => $valueType]]],
        ]];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'TraitKind' => ['type' => 'string', 'enum' => ['colour', 'shape', 'size']],
                'Trait' => [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => ['kind' => ['$ref' => '#/components/schemas/TraitKind']],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                        'size' => '#/components/schemas/Probe',
                        'colour' => '#/components/schemas/Colour',
                        'shape' => '#/components/schemas/Shape',
                    ]],
                ],
                'Probe' => $subtype('integer'),
                'Colour' => $subtype('string'),
                'Shape' => $subtype('string'),
                'Shelf' => [
                    'type' => 'object',
                    'properties' => ['traits' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Trait']]],
                ],
            ]],
        ];
    }
}
