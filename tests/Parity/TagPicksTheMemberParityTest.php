<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminated union of classes beside a value member, measured in every mode (5.4.0).
 *
 * - yii3 named a member by the `$ref` it was written as only after spelling it out: a member composed by
 *   `allOf` (`big_hound: {allOf: [$ref Hound, {…}]}`) had none left, its tag was no tag, and its valid body was
 *   refused as "discriminator kind must be one of: Kitten"; under `oneOf` the other members' bodies matched
 *   twice. A mapping to an alias or an `allOf` wrapper the same: "matches more than one allowed oneOf branch".
 * - symfony typed the union `Hound|Kitten|string`, and the serializer built the first class in name order that
 *   took the object, whatever its tag said: `{"kind": "Kitten", "meow": 1}` was a Hound (refused, or `meow`
 *   lost). Beside a list member the tag was not applied at all. The classes are an interface with
 *   `#[DiscriminatorMap]` of their own now, which the tag builds by.
 */
final class TagPicksTheMemberParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'beside a string, the class sorted last' => ['{"pet":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'beside a string, the class sorted first' => ['{"pet":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'beside a string, a wrong field' => ['{"pet":{"kind":"Kitten","meow":"soft"}}', PayloadVerdict::Refused],
        'beside a string, the string' => ['{"pet":"stray"}', PayloadVerdict::Accepted],
        'beside a string, a tag no member answers to' => ['{"pet":{"kind":"Parrot"}}', PayloadVerdict::Refused],
        'an allOf member under anyOf' => ['{"mixed":{"kind":"big_hound","bark":1,"size":2}}', PayloadVerdict::Accepted],
        'an allOf member under anyOf, a wrong field' => ['{"mixed":{"kind":"big_hound","bark":1,"size":"x"}}', PayloadVerdict::Refused],
        'an allOf member under anyOf, its class name as the tag' => ['{"mixed":{"kind":"BigHound","bark":1,"size":2}}', PayloadVerdict::Refused],
        'an allOf member under anyOf, the plain class' => ['{"mixed":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'an allOf member under anyOf, null' => ['{"mixed":null}', PayloadVerdict::Accepted],
        'an allOf member under oneOf' => ['{"single":{"kind":"Bigdog","bark":1,"size":2}}', PayloadVerdict::Accepted],
        'an allOf member under oneOf, the plain class' => ['{"single":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'a mapping to a wrapper' => ['{"mapped":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'a mapping to an alias' => ['{"mapped":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'a mapping to an alias, a wrong field' => ['{"mapped":{"kind":"Hound","bark":"x"}}', PayloadVerdict::Refused],
        'beside a list, a class' => ['{"listed":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'beside a list, a wrong field' => ['{"listed":{"kind":"Hound","bark":"x"}}', PayloadVerdict::Refused],
        'beside a list, the list' => ['{"listed":["a","b"]}', PayloadVerdict::Accepted],
        'beside a list, a wrong item' => ['{"listed":[1]}', PayloadVerdict::Refused],
        // A mapping naming one schema by two tags: symfony kept the classes' type and refused a valid body.
        'two tags, the second' => ['{"twice":{"kind":"puppy","bark":1}}', PayloadVerdict::Accepted],
        'two tags, the first' => ['{"twice":{"kind":"dog","bark":1}}', PayloadVerdict::Accepted],
        'two tags, a wrong field' => ['{"twice":{"kind":"puppy","bark":"x"}}', PayloadVerdict::Refused],
        'two tags, the class name' => ['{"twice":{"kind":"Hound","bark":1}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-tag-picks-the-member';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheTagPicksTheMember(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'tag-picks-the-member');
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

        // Built as the class the tag names, its own field kept.
        if ($generationMode === GenerationMode::Symfony) {
            $kennel = $this->payloadOutcome($generationMode, $namespace . '\Kennel', '{"pet":{"kind":"Kitten","meow":1}}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->dto;
            $this->assertIsObject($kennel);
            $pet = $kennel->getPet();
            $this->assertInstanceOf($namespace . '\Kitten', $pet);
            $this->assertSame(1, $pet->getMeow());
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
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $tag = ['propertyName' => 'kind'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/kennel' => ['post' => [
                    'operationId' => 'putKennel',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Kennel')]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Kitten' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'meow' => ['type' => 'integer']]],
                'Hound' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'big_hound' => ['allOf' => [$ref('Hound'), ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]]]],
                'Bigdog' => ['allOf' => [$ref('Hound'), ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]]]],
                'HoundAlias' => $ref('Hound'),
                'KittenWrap' => ['allOf' => [$ref('Kitten')]],
                'Kennel' => [
                    'type' => 'object',
                    'properties' => [
                        'pet' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'string']], 'discriminator' => $tag],
                        'mixed' => ['anyOf' => [$ref('Kitten'), $ref('big_hound'), ['type' => 'string'], ['type' => 'null']], 'discriminator' => $tag],
                        'single' => ['oneOf' => [$ref('Kitten'), $ref('Bigdog'), ['type' => 'string']], 'discriminator' => $tag],
                        'mapped' => [
                            'oneOf' => [$ref('KittenWrap'), $ref('HoundAlias'), ['type' => 'string']],
                            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['Kitten' => '#/components/schemas/KittenWrap', 'Hound' => '#/components/schemas/HoundAlias']],
                        ],
                        'listed' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'array', 'items' => ['type' => 'string']]], 'discriminator' => $tag],
                        'twice' => [
                            'oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'integer']],
                            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Kitten', 'dog' => '#/components/schemas/Hound', 'puppy' => '#/components/schemas/Hound']],
                        ],
                    ],
                ],
            ]],
        ];
    }
}
