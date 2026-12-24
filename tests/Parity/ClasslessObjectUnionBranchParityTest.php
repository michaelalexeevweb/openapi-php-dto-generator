<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A union component with no discriminator, one of whose branches admits a JSON object no class is built for:
 * `{const: {k: 1}}` beside a free-form object with bounds (`Shade`), a map of patterns beside a string (`Prism`),
 * a union of values nested in the union (`Lattice`), a branch of assertions alone beside a class (`Hull`) — as a
 * property, a list item and a map value.
 *
 * The validator admits such an object, and the laravel modes typed the property as the union interface: laravel
 * threw "a union with no discriminator" (or "only a branch that names no class takes"), laravel-data died on the
 * constructor's TypeError, and where one branch named a class the object was built into it — a TypeError on a
 * property it does not have. Runtime mode holds such a value as sent (`TypeSoundness`); the laravel modes now do
 * too (`UnionModel::laravelWithClasslessObjectUnionsHeld()`), and every mode answers as runtime does (5.4.0).
 */
final class ClasslessObjectUnionBranchParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'the constant object' => ['{"shade":{"k":1}}', PayloadVerdict::Accepted],
        'an object of two keys' => ['{"shade":{"a":1,"b":[2]}}', PayloadVerdict::Accepted],
        'an object of one other key' => ['{"shade":{"a":1}}', PayloadVerdict::Refused],
        'a number for the shade' => ['{"shade":5}', PayloadVerdict::Refused],
        'a map of patterns' => ['{"prism":{"x1":[9,5,7],"b":"a"}}', PayloadVerdict::Accepted],
        'a map of patterns with a short list' => ['{"prism":{"x1":[1]}}', PayloadVerdict::Refused],
        'a rim of the nested union' => ['{"lattice":{"rim":"s"}}', PayloadVerdict::Accepted],
        'a rim of the class branch' => ['{"lattice":{"rim":{"w":1}}}', PayloadVerdict::Accepted],
        'a rim of neither' => ['{"lattice":{"rim":5}}', PayloadVerdict::Refused],
        'a hull of the class' => ['{"hull":{"leaf":"g"}}', PayloadVerdict::Accepted],
        'a hull of the assertions alone' => ['{"hull":{"tint":3}}', PayloadVerdict::Accepted],
        'a hull of neither' => ['{"hull":{"hue":1}}', PayloadVerdict::Refused],
        'shades in a list' => ['{"shades":[{"k":1},{"a":1,"b":2}]}', PayloadVerdict::Accepted],
        'a wrong shade in a list' => ['{"shades":[{"a":1}]}', PayloadVerdict::Refused],
        'hulls in a map' => ['{"hulls":{"h":{"tint":1},"i":{"leaf":"g"}}}', PayloadVerdict::Accepted],
        'a wrong hull in a map' => ['{"hulls":{"h":{"hue":1}}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-classless-object-union-branch';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheObjectIsHeldAsSent(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'classless-object-union-branch');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Holder', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
            // The laravel modes hold the object as sent, and write it back so.
            if ($outcome->verdict === PayloadVerdict::Accepted && in_array($generationMode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)) {
                $this->assertSame($json, $outcome->encoded, $name);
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
            'paths' => ['/api/test/holder' => ['post' => [
                'operationId' => 'putHolder',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Holder')]]],
                'responses' => ['204' => ['description' => 'stored']],
            ]]],
            'components' => ['schemas' => [
                'Holder' => [
                    'type' => 'object',
                    'properties' => [
                        'shade' => $ref('Shade'),
                        'prism' => $ref('Prism'),
                        'lattice' => $ref('Lattice'),
                        'hull' => $ref('Hull'),
                        'shades' => ['type' => 'array', 'items' => $ref('Shade')],
                        'hulls' => ['type' => 'object', 'additionalProperties' => $ref('Hull')],
                    ],
                ],
                'Shade' => [
                    'type' => 'object',
                    'anyOf' => [['const' => ['k' => 1]], ['type' => 'object', 'minProperties' => 2, 'maxProperties' => 2]],
                ],
                'Prism' => [
                    'type' => 'object',
                    'oneOf' => [
                        [
                            'type' => ['object', 'null'],
                            'patternProperties' => ['^x' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 2]],
                            'minProperties' => 1,
                        ],
                        ['type' => ['string', 'null'], 'minLength' => 1, 'format' => 'uuid'],
                    ],
                ],
                'Lattice' => [
                    'anyOf' => [
                        [
                            'type' => 'object',
                            'required' => ['rim'],
                            'properties' => ['rim' => ['type' => 'object', 'properties' => ['w' => ['type' => 'integer']]]],
                        ],
                        ['anyOf' => [
                            ['type' => 'object', 'required' => ['rim'], 'properties' => ['rim' => ['type' => 'string']]],
                            ['allOf' => [['enum' => [['k' => 1]]], ['type' => 'integer']], 'unevaluatedProperties' => false],
                        ]],
                    ],
                ],
                'Hull' => ['anyOf' => [$ref('Olive'), ['required' => ['tint']]]],
                'Olive' => ['type' => 'object', 'required' => ['leaf'], 'properties' => ['leaf' => ['type' => 'string']]],
            ]],
        ];
    }
}
