<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminated union that leaves `mapping` out — each member named by its schema — as a branch beside a
 * scalar, at every place a value sits. Its members overlap apart from the tag. symfony and yii3 judge such a
 * union held as the decoded array, and only a written map told them which branch the tag names: yii3 refused
 * every object as matching more than one `oneOf` branch (5.4.0). The implicit map routes the tag now, and a tag
 * no member answers to is reported as such, not as two matches. Beside a scalar written inline, symfony built
 * the first class in name order that took the object; its classes are an interface the tag builds by now (5.4.0).
 */
final class ImplicitDiscriminatorBesideScalarParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a member beside a string' => ['{"pet":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'the other member' => ['{"pet":{"kind":"Kitten","meow":2}}', PayloadVerdict::Accepted],
        'the string' => ['{"pet":"stray"}', PayloadVerdict::Accepted],
        'a member with a wrong field' => ['{"pet":{"kind":"Hound","bark":"loud"}}', PayloadVerdict::Refused],
        'a tag no member answers to' => ['{"pet":{"kind":"Parrot"}}', PayloadVerdict::Refused],
        'a list item member' => ['{"pets":[{"kind":"Hound","bark":1},3]}', PayloadVerdict::Accepted],
        'a list item with a wrong field' => ['{"pets":[{"kind":"Hound","bark":"loud"}]}', PayloadVerdict::Refused],
        'a map value member' => ['{"byName":{"a":{"kind":"Kitten","meow":1}}}', PayloadVerdict::Accepted],
        'a map value with a wrong field' => ['{"byName":{"a":{"kind":"Kitten","meow":"soft"}}}', PayloadVerdict::Refused],
        'a nullable member' => ['{"maybe":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'a nullable null' => ['{"maybe":null}', PayloadVerdict::Accepted],
        'a nullable member with a wrong field' => ['{"maybe":{"kind":"Kitten","meow":"soft"}}', PayloadVerdict::Refused],
        'an inline union member' => ['{"inline":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'an inline union member sorted last' => ['{"inline":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'an inline union member with a wrong field' => ['{"inline":{"kind":"Kitten","meow":"soft"}}', PayloadVerdict::Refused],
        'an inline union string' => ['{"inline":"stray"}', PayloadVerdict::Accepted],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-implicit-discriminator';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheTagPicksTheMemberWithoutAWrittenMapping(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'implicit-discriminator');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Kennel', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));

        // The class the tag names, not the one the serializer built first.
        if ($generationMode === GenerationMode::Symfony) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Kennel', '{"inline":{"kind":"Kitten","meow":1}}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertIsObject($outcome->dto);
            $this->assertInstanceOf($namespace . '\Kitten', $outcome->dto->getInline());
        }

        // The tag is what is wrong, whichever branches it fits.
        if ($generationMode === GenerationMode::Yii3) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Kennel', '{"pet":{"kind":"Parrot"}}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertStringContainsString('discriminator kind must be one of: Kitten, Hound', $outcome->detail);
            $this->assertStringNotContainsString('more than one', $outcome->detail);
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
        $pet = ['$ref' => '#/components/schemas/Pet'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/kennel' => ['post' => [
                'operationId' => 'putKennel',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Kennel']]]],
                'responses' => ['204' => ['description' => 'stored']],
            ]]],
            'components' => ['schemas' => [
                'Kitten' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'meow' => ['type' => 'integer']]],
                'Hound' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'Pet' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Kitten'], ['$ref' => '#/components/schemas/Hound']],
                    'discriminator' => ['propertyName' => 'kind'],
                ],
                'Kennel' => [
                    'type' => 'object',
                    'properties' => [
                        'pet' => ['oneOf' => [$pet, ['type' => 'string']]],
                        'pets' => ['type' => 'array', 'items' => ['oneOf' => [$pet, ['type' => 'integer']]]],
                        'byName' => ['type' => 'object', 'additionalProperties' => ['oneOf' => [$pet, ['type' => 'string']]]],
                        'maybe' => ['oneOf' => [$pet, ['type' => 'string'], ['type' => 'null']]],
                        'inline' => [
                            'oneOf' => [['$ref' => '#/components/schemas/Kitten'], ['$ref' => '#/components/schemas/Hound'], ['type' => 'string']],
                            'discriminator' => ['propertyName' => 'kind'],
                        ],
                    ],
                ],
            ]],
        ];
    }
}
