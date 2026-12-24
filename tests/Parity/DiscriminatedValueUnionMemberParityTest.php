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
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * A discriminated union beside a value (`PetOrText: oneOf: [$ref Kitten, $ref Hound, {type: string}]`) whose member
 * reaches the union again (`Kitten.friend: $ref PetOrText`), named from every kind of position (5.4.0).
 *
 * - symfony judged the union, where it reaches itself, as "is a PetOrText" — an interface nothing implements, since
 *   the classes are split off into `PetOrTextMembers`: `anyOf: [$ref PetOrText, {type: boolean}]` refused a Hound and
 *   a string. And `oneOf: [$ref PetOrText, {type: null}]` laid `nullable` over the union's fold, which names no
 *   `type`: null was refused as "must be of type object".
 * - laravel built a Hound as the Kitten that does not close its object where the union is wrapped (`allOf`, a
 *   boolean beside it, two such unions), `bark` lost; laravel-data did so in every position but a list item.
 * - symfony wrote a member built in code with its tag left unset without any tag (`{"meow": 3}`), which could
 *   not be read back as the member.
 */
final class DiscriminatedValueUnionMemberParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'component, the second class' => ['{"comp":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'component, a friend inside' => ['{"comp":{"kind":"Kitten","meow":1,"friend":{"kind":"Hound","bark":2}}}', PayloadVerdict::Accepted],
        'or null, null' => ['{"nul":null}', PayloadVerdict::Accepted],
        'or null, the second class' => ['{"nul":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'or null, the value' => ['{"nul":"s"}', PayloadVerdict::Accepted],
        'or null by anyOf, null' => ['{"nul2":null}', PayloadVerdict::Accepted],
        'type list, the second class' => ['{"nul3":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'wrapped, the second class' => ['{"wrapped":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'beside a boolean, the second class' => ['{"mix":{"kind":"Hound","bark":1}}', PayloadVerdict::Accepted],
        'beside a boolean, the value' => ['{"mix":"s"}', PayloadVerdict::Accepted],
        'beside a boolean, the boolean' => ['{"mix":true}', PayloadVerdict::Accepted],
        'two unions, the second one' => ['{"both":{"kind":"h","bark":1}}', PayloadVerdict::Accepted],
        'items' => ['{"list":[{"kind":"Hound","bark":1},"s"]}', PayloadVerdict::Accepted],
        'or null, no member' => ['{"nul":5}', PayloadVerdict::Refused],
        'or null, a bad field' => ['{"nul":{"kind":"Kitten","meow":-1}}', PayloadVerdict::Refused],
        'beside a boolean, a bad field' => ['{"mix":{"kind":"Kitten","meow":-1}}', PayloadVerdict::Refused],
        'beside a boolean, a bad friend' => ['{"mix":{"kind":"Kitten","friend":{"kind":"Kitten","meow":-1}}}', PayloadVerdict::Refused],
        'wrapped, a bad field' => ['{"wrapped":{"kind":"Hound","bark":"x"}}', PayloadVerdict::Refused],
        'two unions, an unknown tag' => ['{"both":{"kind":"wolf"}}', PayloadVerdict::Refused],
    ];

    /**
     * Sent => written back by the Symfony serializer, the members built as their tags name them. A nullable property
     * writes its null.
     */
    private const array SYMFONY_ROUND_TRIPS = [
        '{"comp":{"kind":"Hound","bark":1}}' => '{"comp":{"kind":"Hound","bark":1},"nul":null,"nul2":null,"nul3":null,"both":null}',
        '{"comp":{"kind":"Kitten","meow":1,"friend":{"kind":"Hound","bark":2}}}' => '{"comp":{"kind":"Kitten","meow":1,"friend":{"kind":"Hound","bark":2}},"nul":null,"nul2":null,"nul3":null,"both":null}',
        '{"nul":{"kind":"Hound","bark":1}}' => '{"nul":{"kind":"Hound","bark":1},"nul2":null,"nul3":null,"both":null}',
        '{"nul3":{"kind":"Hound","bark":1}}' => '{"nul":null,"nul2":null,"nul3":{"kind":"Hound","bark":1},"both":null}',
        '{"mix":{"kind":"Hound","bark":1}}' => '{"nul":null,"nul2":null,"nul3":null,"mix":{"kind":"Hound","bark":1},"both":null}',
        '{"mix":"s"}' => '{"nul":null,"nul2":null,"nul3":null,"mix":"s","both":null}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-value-union-member';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testEveryModeJudgesAndBuildsTheTaggedMember(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'value-union-member');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        $writtenBack = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Probe', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
            // The Laravel modes write the DTO back as their response would: the member built keeps its fields.
            if ($outcome->verdict === PayloadVerdict::Accepted && in_array($generationMode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)) {
                $writtenBack[$json] = $outcome->encoded;
            }
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
        $this->assertSame(array_combine(array_keys($writtenBack), array_keys($writtenBack)), $writtenBack);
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

    public function testSymfonyWritesTheMemberItBuilt(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::Symfony, 'value-union-member');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: 'symfony');

        $written = [];
        foreach (array_keys(self::SYMFONY_ROUND_TRIPS) as $json) {
            $outcome = $this->payloadOutcome(GenerationMode::Symfony, $namespace . '\Probe', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $json . ': ' . $outcome->detail);
            $this->assertIsObject($outcome->dto);
            $written[$json] = self::serializer()->serialize($outcome->dto, 'json', [
                AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
                AbstractObjectNormalizer::SKIP_UNINITIALIZED_VALUES => true,
            ]);
        }

        $this->assertSame(self::SYMFONY_ROUND_TRIPS, $written);
    }

    /**
     * A member built in code with its tag left unset is written with the tag the map gives its class, and reads back
     * as that class; one that holds a tag writes it as held.
     */
    public function testSymfonyWritesTheMapsTagForAMemberBuiltInCode(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::Symfony, 'value-union-member-built');
        $this->generate(spec: self::builtSpec(), namespace: $namespace, mode: 'symfony');
        $serializer = self::serializer();

        $kittenClass = $namespace . '\Kitten';
        $probeClass = $namespace . '\Probe';
        $kitten = new $kittenClass();
        $kitten->setMeow(3);
        $probe = new $probeClass();
        $probe->setA($kitten);
        $probe->setList([$kitten]);
        $written = $serializer->serialize($probe, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);

        $this->assertSame('{"a":{"kind":"cat","meow":3},"list":[{"kind":"cat","meow":3}]}', $written);
        $readBack = $serializer->deserialize($written, $probeClass, 'json');
        $this->assertInstanceOf($kittenClass, $readBack->getA());
        $this->assertSame(3, $readBack->getA()->getMeow());

        // A tag held is written as held.
        $houndClass = $namespace . '\Hound';
        $hound = new $houndClass();
        $hound->setKind('dog');
        $hound->setBark(2);
        $probe->setA($hound);
        $probe->setList([]);
        $this->assertSame('{"a":{"kind":"dog","bark":2},"list":[]}', $serializer->serialize($probe, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]));
    }

    private static function serializer(): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer(
            normalizers: [
                new BackedEnumNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                    classDiscriminatorResolver: new ClassDiscriminatorFromClassMetadata($classMetadataFactory),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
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
            'paths' => [
                '/api/test/probe' => ['post' => [
                    'operationId' => 'putProbe',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Probe')]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Kitten' => ['type' => 'object', 'required' => ['kind'], 'properties' => [
                    'kind' => ['type' => 'string'],
                    'meow' => ['type' => 'integer', 'minimum' => 0],
                    'friend' => $ref('PetOrText'),
                ]],
                'Hound' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'PetOrText' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'string']], 'discriminator' => ['propertyName' => 'kind']],
                'PetOrNum' => [
                    'anyOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'integer'], ['type' => 'null']],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['k' => '#/components/schemas/Kitten', 'h' => '#/components/schemas/Hound']],
                ],
                'Wrapped' => ['allOf' => [$ref('PetOrText')]],
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'comp' => $ref('PetOrText'),
                        'nul' => ['oneOf' => [$ref('PetOrText'), ['type' => 'null']]],
                        'nul2' => ['anyOf' => [$ref('PetOrText'), ['type' => 'null']]],
                        'nul3' => ['type' => ['object', 'string', 'null'], 'oneOf' => [$ref('PetOrText'), ['type' => 'null']]],
                        'wrapped' => $ref('Wrapped'),
                        'mix' => ['anyOf' => [$ref('PetOrText'), ['type' => 'boolean']]],
                        'both' => ['oneOf' => [$ref('PetOrText'), $ref('PetOrNum')]],
                        'list' => ['type' => 'array', 'items' => $ref('PetOrText')],
                    ],
                ],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function builtSpec(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Kitten' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'meow' => ['type' => 'integer']]],
                'Hound' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'Pet' => [
                    'oneOf' => [$ref('Kitten'), $ref('Hound')],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Kitten', 'dog' => '#/components/schemas/Hound']],
                ],
                'Probe' => ['type' => 'object', 'properties' => ['a' => $ref('Pet'), 'list' => ['type' => 'array', 'items' => $ref('Pet')]]],
            ]],
        ];
    }
}
