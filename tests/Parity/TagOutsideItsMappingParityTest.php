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
use RuntimeException;

/**
 * A class composed of a component and an `anyOf` whose `discriminator.mapping` names classes no branch is —
 * the component it extends among them (5.4.0, response soak):
 *
 *   - runtime wrote the component `extends` the class that extends it — a cycle, no class of it loaded;
 *   - a tag the mapping does not hold was refused by the deserializer and passed by `validate()`, the inline
 *     branch holding the object; laravel and laravel-data passed it too, symfony refused the tags it holds.
 *
 * The tag decides alone, in every mode: one it does not hold is refused, one it holds is judged by the schema.
 */
final class TagOutsideItsMappingParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, PayloadVerdict> */
    private const array PAYLOADS = [
        '{"perch":{"t":"h","m":false}}' => PayloadVerdict::Accepted,
        '{"perch":{"t":"i"}}' => PayloadVerdict::Accepted,
        '{"perch":{"t":"hx","m":false}}' => PayloadVerdict::Refused,
        '{"perch":{"t":"x","z":7}}' => PayloadVerdict::Refused,
        '{"perch":{"t":"h","m":"no"}}' => PayloadVerdict::Refused,
        '{"perch":{"t":"h","z":"no"}}' => PayloadVerdict::Refused,
        '{"perch":{"m":true}}' => PayloadVerdict::Refused,
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-tag-outside-its-mapping';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheTagDecidesAlone(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'tag-outside-its-mapping');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $expected = self::PAYLOADS;
        $verdicts = [];
        foreach (array_keys(self::PAYLOADS) as $json) {
            $verdicts[$json] = $this->payloadOutcome($generationMode, $namespace . '\Marsh', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict;
        }

        $this->assertSame($expected, $verdicts);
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
     * What a controller builds by hand is judged as the deserializer would read what it writes.
     */
    public function testValidateAgreesWithTheDeserializer(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::Runtime, 'tag-outside-its-mapping');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: GenerationMode::Runtime->value);
        $normalizer = new DtoNormalizer();
        $perch = $namespace . '\MarshPerch';
        $marsh = $namespace . '\Marsh';

        foreach (['h' => true, 'i' => true, 'hx' => false, 'x' => false] as $tag => $accepted) {
            $dto = new $marsh(perch: new $perch(t: $tag));
            $this->assertInstanceOf(GeneratedDtoInterface::class, $dto);
            $this->assertSame($accepted, $normalizer->validate($dto) === [], $tag);
            try {
                $this->deserializeRuntime($marsh, $normalizer->toJson($dto));
                $deserialized = true;
            } catch (RuntimeException) {
                $deserialized = false;
            }
            $this->assertSame($accepted, $deserialized, $tag);
        }
    }

    private function deserializeRuntime(string $class, string $json): void
    {
        $this->payloadOutcome(GenerationMode::Runtime, $class, $json)->verdict === PayloadVerdict::Accepted
            ?: throw new RuntimeException('refused');
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $tagged = [
            'allOf' => [
                $ref('Wader/oneOf/0'),
                [
                    'anyOf' => [['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string'], 'z' => ['type' => 'integer']]]],
                    'discriminator' => ['propertyName' => 't', 'mapping' => ['h' => 'Heron', 'i' => 'Ibis']],
                    // A keyword beside the union: the property is a class of its own, which extends Heron.
                    'format' => 'date',
                ],
            ],
        ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Heron' => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string'], 'm' => ['type' => 'boolean']]],
                'Ibis' => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string'], 'b' => ['type' => 'integer']]],
                'Wader' => ['oneOf' => [$ref('Heron'), ['type' => 'string']], 'discriminator' => ['propertyName' => 't']],
                'Marsh' => ['type' => 'object', 'properties' => ['perch' => $tagged]],
            ]],
        ];
    }
}
