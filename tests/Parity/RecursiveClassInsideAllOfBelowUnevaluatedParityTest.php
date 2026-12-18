<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A class that reaches itself, named by an applicator with `unevaluatedProperties` beside it: `plant: {allOf:
 * [{$ref: Fern}], unevaluatedProperties: false}`, `Fern: {properties: {next: {$ref: Fern}}}`.
 *
 * The property is held as the built `Fern`, which checks itself, so the interpreter keeps of the `allOf` only
 * what it evaluates. A class that reaches itself stands there as the marker of its fold, which names no key:
 * symfony and yii3 refused every key of a valid `plant` as unevaluated (5.3.12). The names come from the fold
 * now, as they do from a class written out — in a class that holds itself, from outside it, through a second
 * class, beside a sibling branch, beside an `if` / `then` naming the class again, and under `anyOf` and `oneOf`. The same schema spelled
 * `{$ref: Fern, unevaluatedProperties: false}` is a class of its own and judged alike.
 */
final class RecursiveClassInsideAllOfBelowUnevaluatedParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'allOf: four levels' => ['{"garden":{"plant":{"len":3,"next":{"len":4,"next":{"next":{"len":5}}}}}}', PayloadVerdict::Accepted],
        'allOf: an undeclared key' => ['{"garden":{"plant":{"len":3,"spore":1}}}', PayloadVerdict::Refused],
        'allOf: a bound broken at level one' => ['{"garden":{"plant":{"len":2}}}', PayloadVerdict::Refused],
        'allOf: a bound broken at level four' => ['{"garden":{"plant":{"next":{"next":{"next":{"len":2}}}}}}', PayloadVerdict::Refused],
        'allOf: the class itself is open' => ['{"garden":{"plant":{"next":{"spore":1,"len":3}}}}', PayloadVerdict::Accepted],
        'reference: four levels' => ['{"garden":{"plantRef":{"len":3,"next":{"len":4,"next":{"next":{"len":5}}}}}}', PayloadVerdict::Accepted],
        'reference: an undeclared key' => ['{"garden":{"plantRef":{"len":3,"spore":1}}}', PayloadVerdict::Refused],
        'reference: a bound broken at level four' => ['{"garden":{"plantRef":{"next":{"next":{"next":{"len":2}}}}}}', PayloadVerdict::Refused],
        'allOf of itself: five levels' => ['{"vine":{"len":3,"next":{"len":4,"next":{"next":{"next":{"len":5}}}}}}', PayloadVerdict::Accepted],
        'allOf of itself: an undeclared key at level four' => ['{"vine":{"next":{"next":{"next":{"len":3,"spore":1}}}}}', PayloadVerdict::Refused],
        'allOf of itself: a bound broken at level four' => ['{"vine":{"next":{"next":{"next":{"len":2}}}}}', PayloadVerdict::Refused],
        'allOf of itself: the component itself is open' => ['{"vine":{"spore":1,"next":{"len":3}}}', PayloadVerdict::Accepted],
        'reference to itself: five levels' => ['{"fig":{"len":3,"next":{"len":4,"next":{"next":{"next":{"len":5}}}}}}', PayloadVerdict::Accepted],
        'reference to itself: an undeclared key at level four' => ['{"fig":{"next":{"next":{"next":{"len":3,"spore":1}}}}}', PayloadVerdict::Refused],
        'reference to itself: a bound broken at level four' => ['{"fig":{"next":{"next":{"next":{"len":2}}}}}', PayloadVerdict::Refused],
        'two classes: three rounds' => ['{"moss":{"depth":3,"patch":{"tone":"grey","bed":{"depth":4,"patch":{"bed":{"patch":{"tone":"rust"}}}}}}}', PayloadVerdict::Accepted],
        'two classes: an undeclared key in the second round' => ['{"moss":{"patch":{"bed":{"patch":{"tone":"grey","depth":3}}}}}', PayloadVerdict::Refused],
        'two classes: a text too long in the third round' => ['{"moss":{"patch":{"bed":{"patch":{"bed":{"patch":{"tone":"crimson"}}}}}}}', PayloadVerdict::Refused],
        'beside a branch: both evaluated' => ['{"garden":{"shrub":{"len":3,"hue":"teal","next":{"next":{"len":4}}}}}', PayloadVerdict::Accepted],
        'beside a branch: an undeclared key' => ['{"garden":{"shrub":{"len":3,"hue":"teal","spore":1}}}', PayloadVerdict::Refused],
        'beside a branch: a bound broken at level three' => ['{"garden":{"shrub":{"hue":"teal","next":{"next":{"len":2}}}}}', PayloadVerdict::Refused],
        'beside a branch: a text too long' => ['{"garden":{"shrub":{"hue":"crimson"}}}', PayloadVerdict::Refused],
        'anyOf: four levels' => ['{"garden":{"herb":{"len":3,"next":{"len":4,"next":{"next":{"len":5}}}}}}', PayloadVerdict::Accepted],
        'anyOf: an undeclared key' => ['{"garden":{"herb":{"len":3,"spore":1}}}', PayloadVerdict::Refused],
        'anyOf: a bound broken at level four' => ['{"garden":{"herb":{"next":{"next":{"next":{"len":2}}}}}}', PayloadVerdict::Refused],
        'oneOf: four levels' => ['{"garden":{"weed":{"len":3,"next":{"len":4,"next":{"next":{"len":5}}}}}}', PayloadVerdict::Accepted],
        'oneOf: the other branch' => ['{"garden":{"weed":"none"}}', PayloadVerdict::Accepted],
        'oneOf: an undeclared key' => ['{"garden":{"weed":{"len":3,"spore":1}}}', PayloadVerdict::Refused],
        'oneOf: a bound broken at level four' => ['{"garden":{"weed":{"next":{"next":{"next":{"len":2}}}}}}', PayloadVerdict::Refused],
        'if then: four levels' => ['{"garden":{"bulb":{"len":3,"next":{"len":4,"next":{"next":{"len":5}}}}}}', PayloadVerdict::Accepted],
        'if then: an undeclared key' => ['{"garden":{"bulb":{"len":3,"spore":1}}}', PayloadVerdict::Refused],
        'if then: a bound broken at level four' => ['{"garden":{"bulb":{"len":3,"next":{"next":{"next":{"len":2}}}}}}', PayloadVerdict::Refused],
        'if then: the other branch' => ['{"garden":{"bulb":{}}}', PayloadVerdict::Accepted],
        'if then: the other branch refuses a key' => ['{"garden":{"bulb":{"next":{"len":3}}}}', PayloadVerdict::Refused],
        'list item: four levels' => ['{"garden":{"row":[{"len":3,"next":{"next":{"next":{"len":5}}}}]}}', PayloadVerdict::Accepted],
        'list item: an undeclared key' => ['{"garden":{"row":[{"len":3},{"spore":1}]}}', PayloadVerdict::Refused],
        'list item: a bound broken at level four' => ['{"garden":{"row":[{"next":{"next":{"next":{"len":2}}}}]}}', PayloadVerdict::Refused],
        'map value: four levels' => ['{"garden":{"beds":{"a":{"len":3,"next":{"next":{"next":{"len":5}}}}}}}', PayloadVerdict::Accepted],
        'map value: an undeclared key' => ['{"garden":{"beds":{"a":{"spore":1}}}}', PayloadVerdict::Refused],
        'map value: a bound broken at level four' => ['{"garden":{"beds":{"a":{"next":{"next":{"next":{"len":2}}}}}}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-recursive-class-inside-allof-below-unevaluated';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheKeysOfTheClassCountAsEvaluated(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'recursive-class-inside-allof-below-unevaluated');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
            if (!in_array($generationMode, [GenerationMode::Symfony, GenerationMode::Yii3], true)) {
                continue;
            }
            // The recipe judges the body as sent, before the DTO is built, and must agree — and it alone refuses
            // an undeclared key: the serializer and the hydrator keep the keys a class declares and no other
            // (README.support-matrix).
            $problems = [$fqcn, 'validateOpenApiBody']($json);
            $this->assertIsArray($problems);
            if (($problems === []) !== ($verdict === PayloadVerdict::Accepted)) {
                $verdicts[$name] = ($problems === [] ? 'Accepted' : 'Refused') . ' by the recipe: ' . json_encode($problems);
            } elseif (str_contains($name, 'an undeclared key')) {
                $verdicts[$name] = PayloadVerdict::Refused->name . ': ' . json_encode($problems);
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
        $ref = '#/components/schemas/';
        $len = ['type' => 'integer', 'minimum' => 3];
        $closedAllOf = static fn(string $name): array => ['allOf' => [['$ref' => $ref . $name]], 'unevaluatedProperties' => false];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/probe' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => $ref . 'Probe']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                'Fern' => ['type' => 'object', 'properties' => ['len' => $len, 'next' => ['$ref' => $ref . 'Fern']]],
                // The class closing itself, in both spellings.
                'Vine' => ['type' => 'object', 'properties' => ['len' => $len, 'next' => $closedAllOf('Vine')]],
                'Fig' => ['type' => 'object', 'properties' => ['len' => $len, 'next' => ['$ref' => $ref . 'Fig', 'unevaluatedProperties' => false]]],
                // A round through two classes.
                'Moss' => ['type' => 'object', 'properties' => ['depth' => $len, 'patch' => $closedAllOf('Lichen')]],
                'Lichen' => ['type' => 'object', 'properties' => ['tone' => ['type' => 'string', 'maxLength' => 4], 'bed' => $closedAllOf('Moss')]],
                'Garden' => [
                    'type' => 'object',
                    'properties' => [
                        'plant' => $closedAllOf('Fern'),
                        'plantRef' => ['$ref' => $ref . 'Fern', 'unevaluatedProperties' => false],
                        'shrub' => [
                            'allOf' => [['$ref' => $ref . 'Fern'], ['type' => 'object', 'properties' => ['hue' => ['type' => 'string', 'maxLength' => 4]]]],
                            'unevaluatedProperties' => false,
                        ],
                        'herb' => ['anyOf' => [['$ref' => $ref . 'Fern']], 'unevaluatedProperties' => false],
                        'weed' => ['oneOf' => [['$ref' => $ref . 'Fern'], ['type' => 'string']], 'unevaluatedProperties' => false],
                        // The class once more under `then`, which re-enters its fold over the built object.
                        'bulb' => [
                            'allOf' => [['$ref' => $ref . 'Fern']],
                            'if' => ['required' => ['len']],
                            'then' => ['$ref' => $ref . 'Fern'],
                            'else' => ['maxProperties' => 0],
                            'unevaluatedProperties' => false,
                        ],
                        'row' => ['type' => 'array', 'items' => $closedAllOf('Fern')],
                        'beds' => ['type' => 'object', 'additionalProperties' => $closedAllOf('Fern')],
                    ],
                ],
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'garden' => ['$ref' => $ref . 'Garden'],
                        'vine' => ['$ref' => $ref . 'Vine'],
                        'fig' => ['$ref' => $ref . 'Fig'],
                        'moss' => ['$ref' => $ref . 'Moss'],
                    ],
                ],
            ]],
        ];
    }
}
