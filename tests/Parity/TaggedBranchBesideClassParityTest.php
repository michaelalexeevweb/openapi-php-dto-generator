<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminated union of classes as one branch of a union beside another class, measured in every mode (5.4.0).
 *
 * - `twice`: a class the tagged branch maps is a member of its own too (`anyOf: [$ref PetOrWord, $ref Kitten,
 *   $ref Other]`). The Laravel modes asked the class for its tag, so an untagged `{"meow": 1}` was built as the
 *   `Other` that refuses it — a 500 on a valid body.
 * - `loose`: the tagged branch written inline beside a `$ref` class (`anyOf: [{oneOf: [$ref Wagon, $ref Cycle],
 *   discriminator: …}, $ref Other]`). Nothing built an object of it, so laravel (since 5.4) and laravel-data
 *   handed the array to the constructor: a TypeError on every valid object.
 * - `spare`: the class first in the tagged branch requires nothing, so by its own schema it takes every member: a body
 *   tagged `Hound` was built as the `Pup`, `bark` lost, before the tag was asked first. symfony refuses a tagged member
 *   of a union COMPONENT beside another class: a documented limit (README.symfony).
 */
final class TaggedBranchBesideClassParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict, string|null}> */
    private const array PAYLOADS = [
        'twice, the class untagged' => ['{"twice":{"meow":1}}', PayloadVerdict::Accepted, '"meow":1'],
        'twice, the class under a tag no member answers to' => ['{"twice":{"kind":"zzz","meow":1}}', PayloadVerdict::Accepted, '"meow":1'],
        'twice, the tagged class' => ['{"twice":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted, '"meow":1'],
        'twice, no member takes it' => ['{"twice":{"kind":"Kitten"}}', PayloadVerdict::Refused, null],
        'twice last, the class untagged' => ['{"twiceLast":{"bark":1}}', PayloadVerdict::Accepted, '"bark":1'],
        'twice last, the class under a tag no member answers to' => ['{"twiceLast":{"kind":"q","bark":1}}', PayloadVerdict::Accepted, '"bark":1'],
        'twice last, a wrong field' => ['{"twiceLast":{"bark":"x"}}', PayloadVerdict::Refused, null],
        'spare, the tagged class behind one that takes anything' => ['{"spare":{"kind":"Hound","bark":2}}', PayloadVerdict::Accepted, '"bark":2'],
        'spare, the class that takes anything' => ['{"spare":{"kind":"Pup","yap":1}}', PayloadVerdict::Accepted, '"yap":1'],
        'loose, a tagged class' => ['{"loose":{"family":"Cycle","pedals":4}}', PayloadVerdict::Accepted, '"pedals":4'],
        'loose, the other tagged class' => ['{"loose":{"family":"Wagon","wheels":4}}', PayloadVerdict::Accepted, '"wheels":4'],
        'loose, the class beside' => ['{"loose":{"name":"n"}}', PayloadVerdict::Accepted, '"name":"n"'],
        'loose, the class beside under an unknown tag' => ['{"loose":{"family":"q","name":"n"}}', PayloadVerdict::Accepted, '"name":"n"'],
        'loose, a tagged class missing its field' => ['{"loose":{"family":"Cycle"}}', PayloadVerdict::Refused, null],
        'loose, a wrong field' => ['{"loose":{"family":"Cycle","pedals":"x"}}', PayloadVerdict::Refused, null],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-tagged-branch-beside-class';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAValidObjectIsBuiltAsTheMemberThatTakesIt(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'tagged-branch-beside-class');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict, $field]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Yard', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $symfonyLimit = $generationMode === GenerationMode::Symfony && str_starts_with($name, 'spare');
            $expected[$name] = $symfonyLimit ? PayloadVerdict::Refused->name : $verdict->name;
            if ($field !== null && $outcome->verdict === PayloadVerdict::Accepted && $outcome->encoded !== null) {
                $this->assertStringContainsString($field, $outcome->encoded, $json);
            }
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
                '/api/test/yard' => ['post' => [
                    'operationId' => 'putYard',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Yard')]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Kitten' => ['type' => 'object', 'required' => ['meow'], 'properties' => ['kind' => ['type' => 'string'], 'meow' => ['type' => 'integer']]],
                'Hound' => ['type' => 'object', 'required' => ['bark'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'Other' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string'], 'kind' => ['type' => 'string']]],
                'Wagon' => ['type' => 'object', 'required' => ['wheels'], 'properties' => ['family' => ['type' => 'string'], 'wheels' => ['type' => 'integer']]],
                'Cycle' => ['type' => 'object', 'required' => ['pedals'], 'properties' => ['family' => ['type' => 'string'], 'pedals' => ['type' => 'integer']]],
                'Pup' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'yap' => ['type' => 'integer']]],
                'PupOrWord' => ['oneOf' => [$ref('Pup'), $ref('Hound'), ['type' => 'string']], 'discriminator' => ['propertyName' => 'kind']],
                'PetOrWord' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'string']], 'discriminator' => ['propertyName' => 'kind']],
                'Yard' => [
                    'type' => 'object',
                    'properties' => [
                        'twice' => ['anyOf' => [$ref('PetOrWord'), $ref('Kitten'), $ref('Other')]],
                        'twiceLast' => ['anyOf' => [$ref('Other'), $ref('Hound'), $ref('PetOrWord')]],
                        'spare' => ['anyOf' => [$ref('PupOrWord'), $ref('Other')]],
                        'loose' => ['anyOf' => [
                            ['oneOf' => [$ref('Wagon'), $ref('Cycle')], 'discriminator' => ['propertyName' => 'family']],
                            $ref('Other'),
                        ]],
                    ],
                ],
            ]],
        ];
    }
}
