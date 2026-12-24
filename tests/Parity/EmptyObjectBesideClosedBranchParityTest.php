<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A list item `oneOf: [{oneOf: [{properties: {inner: $ref Crate}}], additionalProperties: false}, {properties: {}}]`
 * with `{"inner": {}}`, measured in every mode (5.4.0). Only the open branch meets the value, and it names no
 * `inner`: the walk that puts empty objects back wrote `inner` as the `{}` sent, while laravel builds the item as
 * the class that names `inner` — a `TypeError` in `Crate::fromValidated()`, a 500 on a valid body. The same beside an
 * open branch with `patternProperties` (`bins`) and for members held as arrays (`trays`); a member no branch left out
 * names keeps its `{}` (`rows`, and `free` of `trays`). Where two branches left out name it, or one left out and the one
 * the value meets (`pair`, `either`, `tagged`, `wrapped`), the class built takes the `{}` as the array it is built from.
 */
final class EmptyObjectBesideClosedBranchParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict, string|null}> */
    private const array PAYLOADS = [
        'an empty object for the class' => ['{"boxes":[{"inner":{}}]}', PayloadVerdict::Accepted, '"inner":{}'],
        'an empty object beside members no branch names' => ['{"boxes":[{"inner":{},"tint":1,"spare":[]}]}', PayloadVerdict::Accepted, '"inner":{}'],
        'a class with an empty list' => ['{"boxes":[{"inner":{"boxes":[]}}]}', PayloadVerdict::Accepted, '"inner":{"boxes":[]}'],
        'an item that is no object' => ['{"boxes":[5]}', PayloadVerdict::Refused, null],
        'an empty item, both branches' => ['{"boxes":[{}]}', PayloadVerdict::Refused, null],
        'beside a pattern' => ['{"bins":[{"inner":{}}]}', PayloadVerdict::Accepted, null],
        'a map of objects' => ['{"trays":[{"slot":{}}]}', PayloadVerdict::Accepted, '"slot":{}'],
        'a map of lists' => ['{"trays":[{"lots":{}}]}', PayloadVerdict::Accepted, '"lots":{}'],
        'a free-form member of the class' => ['{"trays":[{"free":{}}]}', PayloadVerdict::Accepted, '"free":{}'],
        'an undeclared member of a list item held as an array' => ['{"rows":[{"a":1,"meta":{}}]}', PayloadVerdict::Accepted, '"meta":{}'],
        'the second branch left out is built' => ['{"pair":[{"inner":{},"y":1}]}', PayloadVerdict::Accepted, '"inner":{}'],
        'free-form in the branch met, a class in the other' => ['{"either":{"inner":{},"y":1}}', PayloadVerdict::Accepted, '"inner":{}'],
        'a class in the branch met, free-form in the other' => ['{"either":{"inner":{},"y":"s"}}', PayloadVerdict::Accepted, '"inner":{}'],
        'untagged beside a tagged union that types the member' => ['{"tagged":{"inner":{}}}', PayloadVerdict::Accepted, '"inner":{}'],
        'an unknown tag beside a tagged union' => ['{"tagged":{"kind":"zz","inner":{}}}', PayloadVerdict::Accepted, '"inner":{}'],
        'a tag whose member refuses it' => ['{"tagged":{"kind":"Hound","inner":{}}}', PayloadVerdict::Accepted, '"inner":{}'],
        'a wrong type in a tagged union' => ['{"tagged":{"inner":{},"name":5}}', PayloadVerdict::Refused, null],
        'a closed branch around allOf' => ['{"wrapped":[{"inner":{},"y":1}]}', PayloadVerdict::Accepted, '"inner":{}'],
        'neither branch takes it' => ['{"either":{"inner":{},"y":[]}}', PayloadVerdict::Refused, null],
        'a wrong type in the list branch' => ['{"rows":[{"a":"x"}]}', PayloadVerdict::Refused, null],
        'no list' => ['{"boxes":"x"}', PayloadVerdict::Refused, null],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-empty-object-beside-closed-branch';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheEmptyObjectIsBuiltAsTheClass(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'empty-object-beside-closed-branch');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict, $field]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Crate', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            // Collecting its errors, the serializer keeps those of the first class it tries (README.symfony).
            $symfonyLimit = $generationMode === GenerationMode::Symfony && $name === 'free-form in the branch met, a class in the other';
            $expected[$name] = $symfonyLimit ? PayloadVerdict::Refused->name : $verdict->name;
            if ($field !== null && $outcome->verdict === PayloadVerdict::Accepted && $outcome->encoded !== null && $outcome->encoded !== '') {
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
        $closedBeside = static fn(array $members, array $open): array => [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [],
                'oneOf' => [['oneOf' => [['properties' => $members]], 'additionalProperties' => false], $open],
            ],
        ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/crate' => ['post' => [
                    'operationId' => 'putCrate',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Crate']]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Badge' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]],
                'Kitten' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'inner' => ['$ref' => '#/components/schemas/Badges']]],
                'Hound' => [
                    'type' => 'object',
                    'required' => ['bark'],
                    'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer'], 'inner' => ['$ref' => '#/components/schemas/Badges']],
                ],
                'PetOrWord' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Kitten'], ['$ref' => '#/components/schemas/Hound'], ['type' => 'string']],
                    'discriminator' => ['propertyName' => 'kind'],
                ],
                'Other' => ['type' => 'object', 'properties' => ['inner' => new stdClass(), 'name' => ['type' => 'string']]],
                'Badges' => ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']]],
                'Crate' => [
                    'type' => 'object',
                    'properties' => [
                        'boxes' => $closedBeside(['inner' => ['$ref' => '#/components/schemas/Crate']], ['properties' => []]),
                        'bins' => $closedBeside(
                            members: ['inner' => ['$ref' => '#/components/schemas/Crate']],
                            open: ['properties' => [], 'patternProperties' => ['^z' => ['type' => 'integer']]],
                        ),
                        'trays' => $closedBeside(
                            members: [
                                'slot' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']],
                                'lots' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
                                'free' => new stdClass(),
                            ],
                            open: ['properties' => []],
                        ),
                        'pair' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [], 'oneOf' => [
                            ['oneOf' => [['properties' => ['inner' => new stdClass(), 'y' => ['type' => 'string']]]], 'additionalProperties' => false],
                            [
                                'oneOf' => [['properties' => ['inner' => ['$ref' => '#/components/schemas/Crate'], 'y' => ['type' => 'integer']]]],
                                'additionalProperties' => false,
                            ],
                            ['properties' => []],
                        ]]],
                        'tagged' => ['anyOf' => [['$ref' => '#/components/schemas/PetOrWord'], ['$ref' => '#/components/schemas/Other']]],
                        'wrapped' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [], 'oneOf' => [
                            [
                                'allOf' => [['oneOf' => [['properties' => ['inner' => ['$ref' => '#/components/schemas/Badges'], 'y' => ['type' => 'integer']]]]]],
                                'additionalProperties' => false,
                            ],
                            ['properties' => []],
                        ]]],
                        'either' => ['oneOf' => [
                            ['type' => 'object', 'properties' => ['inner' => ['$ref' => '#/components/schemas/Badges'], 'y' => ['type' => 'string']]],
                            ['type' => 'object', 'properties' => ['inner' => new stdClass(), 'y' => ['type' => 'integer']]],
                        ]],
                        'rows' => ['oneOf' => [
                            ['$ref' => '#/components/schemas/Badge'],
                            ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]]],
                        ]],
                    ],
                ],
            ]],
        ];
    }
}
