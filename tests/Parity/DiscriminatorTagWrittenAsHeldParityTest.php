<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * A class two discriminated unions name, and the same class held by a plain property (5.4.0).
 *
 * - symfony wrote such a class with the tag of the FIRST `#[DiscriminatorMap]` it takes part in, whatever its
 *   tag property held: `{"kind": "cat"}` read through one mapping came back `"Kitten"` from the implicit one,
 *   and a plain `$ref Kitten` sent `"anything"` came back `"Kitten"`. The tag property now writes what it holds.
 * - symfony: a discriminated union COMPONENT beside a value (`PetOrText: oneOf: [$ref Kitten, $ref Hound,
 *   {type: string}]`) was typed `Kitten|Hound|string`, and a Kitten body was built as a Hound and refused.
 * - symfony refused a member that declares no tag property (`Mole: {properties: {dig: …}}`) as tagless: the
 *   union's check read the tag off the built member. The member keeps the tag it received for the check.
 * - symfony: a mapping naming one class by two tags (`dog`, `puppy`) kept the classes' type (a warning, valid
 *   bodies refused) or stopped the run ("duplicate target"); the tag a class holds is written back, so the
 *   map holds both.
 */
final class DiscriminatorTagWrittenAsHeldParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'implicit tag' => ['{"pick":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'implicit tag, wrong field' => ['{"pick":{"kind":"Kitten","meow":"soft"}}', PayloadVerdict::Refused],
        'implicit tag, the value' => ['{"pick":"stray"}', PayloadVerdict::Accepted],
        'mapped tag' => ['{"mapped":{"kind":"cat","meow":1}}', PayloadVerdict::Accepted],
        'mapped tag, second of two' => ['{"mapped":{"kind":"puppy","bark":2}}', PayloadVerdict::Accepted],
        'mapped tag, first of two' => ['{"mapped":{"kind":"dog","bark":2}}', PayloadVerdict::Accepted],
        'mapped tag, wrong field' => ['{"mapped":{"kind":"puppy","bark":"loud"}}', PayloadVerdict::Refused],
        'mapped tag, the class name' => ['{"mapped":{"kind":"Kitten","meow":1}}', PayloadVerdict::Refused],
        // A map naming one class of two: laravel built it as before, by the members' own match.
        'partial map, the mapped tag' => ['{"partial":{"kind":"cat","meow":1}}', PayloadVerdict::Accepted],
        'partial map, the value' => ['{"partial":true}', PayloadVerdict::Accepted],
        'classes only, second of two' => ['{"pure":{"kind":"puppy","bark":2}}', PayloadVerdict::Accepted],
        'classes only, unknown tag' => ['{"pure":{"kind":"wolf","bark":2}}', PayloadVerdict::Refused],
        'plain member, any tag' => ['{"plain":{"kind":"anything","meow":1}}', PayloadVerdict::Accepted],
        'component, the class sorted last' => ['{"comp":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'component, wrong field' => ['{"comp":{"kind":"Kitten","meow":"soft"}}', PayloadVerdict::Refused],
        'component, the value' => ['{"comp":"text"}', PayloadVerdict::Accepted],
        'component, unknown tag' => ['{"comp":{"kind":"Wolf"}}', PayloadVerdict::Refused],
        'component, not a member' => ['{"comp":5}', PayloadVerdict::Refused],
        'component or null, the class' => ['{"maybe":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'component or null, null' => ['{"maybe":null}', PayloadVerdict::Accepted],
        'component items' => ['{"list":[{"kind":"Kitten","meow":1},"t",{"kind":"Hound","bark":2}]}', PayloadVerdict::Accepted],
        'component items, wrong field' => ['{"list":[{"kind":"Kitten","meow":"soft"}]}', PayloadVerdict::Refused],
        'component values' => ['{"dict":{"x":{"kind":"Kitten","meow":1},"y":"t"}}', PayloadVerdict::Accepted],
        'component values, wrong field' => ['{"dict":{"x":{"kind":"Hound","bark":"loud"}}}', PayloadVerdict::Refused],
        // symfony refused a member that declares no tag property as tagless: the built object held no `kind`.
        'member without a tag property' => ['{"den":{"kind":"vole","dig":1}}', PayloadVerdict::Accepted],
        'member without a tag property, wrong field' => ['{"den":{"kind":"mole","dig":"deep"}}', PayloadVerdict::Refused],
    ];

    /**
     * Sent => written back by the Symfony serializer: the tag as it came, through whichever union. Where none came
     * the class's map gives it, as for a member built in code with its tag left unset — written without one, it
     * could not be read back as the member. `maybe` is the nullable property's null, which a nullable property
     * always writes.
     */
    private const array ROUND_TRIPS = [
        '{"pick":{"kind":"Kitten","meow":1}}' => '{"pick":{"kind":"Kitten","meow":1},"maybe":null}',
        '{"mapped":{"kind":"cat","meow":1}}' => '{"mapped":{"kind":"cat","meow":1},"maybe":null}',
        '{"mapped":{"kind":"puppy","bark":2}}' => '{"mapped":{"kind":"puppy","bark":2},"maybe":null}',
        '{"mapped":{"kind":"dog","bark":2}}' => '{"mapped":{"kind":"dog","bark":2},"maybe":null}',
        '{"pure":{"kind":"puppy","bark":2}}' => '{"pure":{"kind":"puppy","bark":2},"maybe":null}',
        '{"plain":{"kind":"anything","meow":1}}' => '{"plain":{"kind":"anything","meow":1},"maybe":null}',
        '{"comp":{"kind":"Kitten","meow":1}}' => '{"comp":{"kind":"Kitten","meow":1},"maybe":null}',
        '{"quiet":{"bark":1}}' => '{"quiet":{"kind":"Hound","bark":1},"maybe":null}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-tag-written-as-held';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testEveryModeJudgesTheTaggedMembers(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'tag-written-as-held');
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

    public function testSymfonyWritesTheTagTheClassHolds(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::Symfony, 'tag-written-as-held');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: 'symfony');

        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $serializer = new Serializer(
            normalizers: [
                new BackedEnumNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
        $written = [];
        foreach (array_keys(self::ROUND_TRIPS) as $json) {
            $outcome = $this->payloadOutcome(GenerationMode::Symfony, $namespace . '\Kennel', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $json . ': ' . $outcome->detail);
            $this->assertIsObject($outcome->dto);
            $written[$json] = $serializer->serialize($outcome->dto, 'json', [
                AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
                AbstractObjectNormalizer::SKIP_UNINITIALIZED_VALUES => true,
            ]);
        }

        $this->assertSame(self::ROUND_TRIPS, $written);

        // Built as the class the tag names, through the component split as through the property's.
        $kennel = $this->payloadOutcome(GenerationMode::Symfony, $namespace . '\Kennel', '{"comp":{"kind":"Kitten","meow":1}}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->dto;
        $this->assertIsObject($kennel);
        $this->assertInstanceOf($namespace . '\Kitten', $kennel->getComp());
        $this->assertSame(1, $kennel->getComp()->getMeow());
    }

    /**
     * laravel built a discriminated union beside a value (`Kitten|Hound|int`) as the first class whose schema
     * took the object, whatever its tag said: `{"kind": "dog", "bark": 2}` became a Kitten — Kitten does not
     * close its object — and `bark` was lost on the way out. The tag now picks the class.
     */
    public function testLaravelBuildsTheMemberTheTagNames(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::Laravel, 'tag-written-as-held');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: 'laravel');

        $written = [];
        foreach (['{"mapped":{"kind":"dog","bark":2}}', '{"pick":{"kind":"Hound","bark":2}}', '{"comp":{"kind":"Hound","bark":2}}'] as $json) {
            $outcome = $this->payloadOutcome(GenerationMode::Laravel, $namespace . '\Kennel', $json);
            $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $json . ': ' . $outcome->detail);
            $written[$json] = $outcome->encoded;
        }

        $this->assertSame(array_combine(array_keys($written), array_keys($written)), $written);
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $twoTags = ['propertyName' => 'kind', 'mapping' => [
            'cat' => '#/components/schemas/Kitten',
            'dog' => '#/components/schemas/Hound',
            'puppy' => '#/components/schemas/Hound',
        ]];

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
                'Hound' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'Mole' => ['type' => 'object', 'properties' => ['dig' => ['type' => 'integer']]],
                'PetOrText' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'string']], 'discriminator' => ['propertyName' => 'kind']],
                'Kennel' => [
                    'type' => 'object',
                    'properties' => [
                        'pick' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'string']], 'discriminator' => ['propertyName' => 'kind']],
                        'mapped' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'integer']], 'discriminator' => $twoTags],
                        'partial' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'boolean']], 'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Kitten']]],
                        'pure' => ['oneOf' => [$ref('Kitten'), $ref('Hound')], 'discriminator' => $twoTags],
                        'plain' => $ref('Kitten'),
                        'quiet' => $ref('Hound'),
                        'comp' => $ref('PetOrText'),
                        'maybe' => ['oneOf' => [$ref('PetOrText'), ['type' => 'null']]],
                        'list' => ['type' => 'array', 'items' => $ref('PetOrText')],
                        'dict' => ['type' => 'object', 'additionalProperties' => $ref('PetOrText')],
                        'den' => ['oneOf' => [$ref('Kitten'), $ref('Mole')], 'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                            'cat' => '#/components/schemas/Kitten',
                            'mole' => '#/components/schemas/Mole',
                            'vole' => '#/components/schemas/Mole',
                        ]]],
                    ],
                ],
            ]],
        ];
    }
}
