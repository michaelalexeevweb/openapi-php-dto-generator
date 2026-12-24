<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminated union of classes beside a value member, with a map beside it, measured in every mode (5.4.0).
 *
 * laravel and laravel-data built every JSON object of such a property as the member its tag named, and an object
 * whose tag named none — the map's `{"a": 1}`, `{"kind": 7}` — died on "Unknown kind" after the validator had
 * accepted it: a 500. laravel did so for the inline form (`anyOf: [{oneOf: [...], discriminator}, {map}]`) too.
 */
final class TagBesideMapParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a map component, the map' => ['{"stall":{"a":1,"b":2}}', PayloadVerdict::Accepted],
        'a map component, an empty map' => ['{"stall":{}}', PayloadVerdict::Accepted],
        'a map component, a class' => ['{"stall":{"kind":"Hound","bark":2}}', PayloadVerdict::Accepted],
        'a map component, the string' => ['{"stall":"stray"}', PayloadVerdict::Accepted],
        'a map component, a wrong field' => ['{"stall":{"kind":"Hound","bark":"x"}}', PayloadVerdict::Refused],
        'a map component, a wrong value' => ['{"stall":{"a":"x"}}', PayloadVerdict::Refused],
        'an inline map, a number tag' => ['{"pen":{"kind":7}}', PayloadVerdict::Accepted],
        'an inline map, the map' => ['{"pen":{"a":1}}', PayloadVerdict::Accepted],
        'an inline map, a class' => ['{"pen":{"kind":"Kitten","meow":1}}', PayloadVerdict::Accepted],
        'an inline map, a tag no member answers to' => ['{"pen":{"kind":"Parrot"}}', PayloadVerdict::Refused],
        'an inline union, the map' => ['{"coop":{"a":1}}', PayloadVerdict::Accepted],
        'an inline union, a wrong value' => ['{"coop":{"a":"x"}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-tag-beside-map';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnObjectNoTagNamesIsTheMap(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'tag-beside-map');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Barn', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
    }

    /**
     * The member a tag names refuses the object, a branch beside the union takes it: the validator accepted it,
     * and laravel built the member anyway — a TypeError, a 500 — where laravel-data built the other member that
     * took it, the field lost. Beside another class (`perch`) the Laravel modes still build the class a tag would
     * name of an object whose tag names none, `name` lost, though only `Other` admits it: a documented limit.
     */
    #[DataProvider('modes')]
    public function testAnObjectTheTaggedMemberRefusesIsTheBranchThatTakesIt(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'tag-member-refuses');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $kept = [
            '{"loft":{"kind":"Kitten","meow":"x"}}' => '"meow":"x"',
            '{"nest":{"kind":"Kitten","meow":"x"}}' => '"meow":"x"',
            '{"perch":{"name":"x","kind":"Parrot"}}' => '"name":"x"',
            '{"perch":{"kind":"Kitten","meow":2}}' => '"meow":2',
        ];
        foreach ($kept as $json => $field) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Barn', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $json . ': ' . $outcome->detail);
            $laravelLimit = str_contains($json, 'Parrot') && in_array($generationMode, [GenerationMode::Laravel, GenerationMode::LaravelData], true);
            if ($outcome->encoded !== null && !$laravelLimit) {
                $this->assertStringContainsString($field, $outcome->encoded, $json);
            }
        }
        $refused = ['{"perch":{"name":5,"kind":"Parrot"}}'];
        // The map's values are judged by the keys the client sent, which symfony's `#[MapRequestPayload]` drops
        // before any constraint runs: a limit the generator warns about.
        if ($generationMode !== GenerationMode::Symfony) {
            $refused[] = '{"nest":{"kind":"Kitten","meow":"x","a":5}}';
        }
        foreach ($refused as $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Barn', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $json . ': ' . $outcome->detail);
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
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/barn' => ['post' => [
                    'operationId' => 'putBarn',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Barn')]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Kitten' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'meow' => ['type' => 'integer']]],
                'Hound' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']]],
                'Tally' => $map,
                'Other' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]],
                'PetOrWord' => ['oneOf' => [$ref('Kitten'), $ref('Hound'), ['type' => 'string']], 'discriminator' => ['propertyName' => 'kind']],
                'Barn' => [
                    'type' => 'object',
                    'properties' => [
                        'stall' => ['anyOf' => [$ref('PetOrWord'), $ref('Tally')]],
                        'pen' => ['anyOf' => [$ref('PetOrWord'), $map]],
                        'coop' => ['anyOf' => [['oneOf' => [$ref('Kitten'), $ref('Hound')], 'discriminator' => ['propertyName' => 'kind']], $map]],
                        'loft' => ['anyOf' => [$ref('PetOrWord'), ['type' => 'object', 'additionalProperties' => true]]],
                        'nest' => ['anyOf' => [['oneOf' => [$ref('Kitten'), $ref('Hound')], 'discriminator' => ['propertyName' => 'kind']], ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]],
                        'perch' => ['anyOf' => [$ref('PetOrWord'), $ref('Other'), $ref('Tally')]],
                    ],
                ],
            ]],
        ];
    }
}
