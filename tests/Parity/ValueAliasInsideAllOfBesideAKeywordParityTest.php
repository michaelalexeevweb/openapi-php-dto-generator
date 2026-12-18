<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;

/**
 * A component that is a value and no class — a list, a tuple, a map, a scalar, an enum, a list that holds
 * itself — named by a one-member `allOf` with a keyword beside it that asserts: `plot: {allOf: [{$ref: Plot}],
 * unevaluatedItems: false}`, `Plot: {type: array, items: {type: integer, minimum: 1}}`.
 *
 * The property was typed by the component's name, a class nothing writes (5.3.12): symfony refused every list
 * as no `Plot`, laravel died on `Class "Plot" not found`, laravel-data on the constructor, and yii3 let a
 * broken bound through. It is the value the bare `$ref` names, in every mode, and the keyword beside the
 * `allOf` is checked together with the component's own.
 */
final class ValueAliasInsideAllOfBesideAKeywordParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'list, unevaluatedItems: valid' => ['{"plotItems":[1,2,3]}', PayloadVerdict::Accepted],
        'list, unevaluatedItems: a bound broken' => ['{"plotItems":[1,0]}', PayloadVerdict::Refused],
        'list, unevaluatedItems: no list' => ['{"plotItems":"one"}', PayloadVerdict::Refused],
        'list, unevaluatedProperties: valid' => ['{"plotKeys":[1,2,3]}', PayloadVerdict::Accepted],
        'list, unevaluatedProperties: a bound broken' => ['{"plotKeys":[0]}', PayloadVerdict::Refused],
        'list, contains: valid' => ['{"plotContains":[1,5]}', PayloadVerdict::Accepted],
        'list, contains: nothing contained' => ['{"plotContains":[1,2]}', PayloadVerdict::Refused],
        'list, contains: a bound broken' => ['{"plotContains":[0,5]}', PayloadVerdict::Refused],
        'list, not: valid' => ['{"plotNot":[1,2]}', PayloadVerdict::Accepted],
        'list, not: the refused list' => ['{"plotNot":[7]}', PayloadVerdict::Refused],
        'list, not: a bound broken' => ['{"plotNot":[0]}', PayloadVerdict::Refused],
        'list, if then: valid' => ['{"plotIf":[1,2,3]}', PayloadVerdict::Accepted],
        'list, if then: too long' => ['{"plotIf":[1,2,3,4]}', PayloadVerdict::Refused],
        'list, if then: a bound broken' => ['{"plotIf":[0]}', PayloadVerdict::Refused],
        'tuple, unevaluatedItems: valid' => ['{"pairItems":[4,"teal"]}', PayloadVerdict::Accepted],
        'tuple, unevaluatedItems: an extra item' => ['{"pairItems":[4,"teal",5]}', PayloadVerdict::Refused],
        'tuple, unevaluatedItems: a bound broken' => ['{"pairItems":[0,"teal"]}', PayloadVerdict::Refused],
        'tuple, unevaluated schema: valid' => ['{"pairRest":[4,"teal",9,9]}', PayloadVerdict::Accepted],
        'tuple, unevaluated schema: an extra item of the wrong kind' => ['{"pairRest":[4,"teal","rust"]}', PayloadVerdict::Refused],
        'tuple, unevaluated schema: a bound broken' => ['{"pairRest":[0,"teal",9]}', PayloadVerdict::Refused],
        'map, unevaluatedProperties: valid' => ['{"atlasKeys":{"north":1,"south":2}}', PayloadVerdict::Accepted],
        'map, unevaluatedProperties: a bound broken' => ['{"atlasKeys":{"north":0}}', PayloadVerdict::Refused],
        'map, unevaluatedProperties: no map' => ['{"atlasKeys":4}', PayloadVerdict::Refused],
        'map, unevaluatedItems: valid' => ['{"atlasItems":{"north":1}}', PayloadVerdict::Accepted],
        'map, unevaluatedItems: a bound broken' => ['{"atlasItems":{"north":0}}', PayloadVerdict::Refused],
        'map, not: valid' => ['{"atlasNot":{"north":1}}', PayloadVerdict::Accepted],
        'map, not: the refused key' => ['{"atlasNot":{"void":1}}', PayloadVerdict::Refused],
        'map, not: a bound broken' => ['{"atlasNot":{"north":0}}', PayloadVerdict::Refused],
        'pattern map, unevaluatedProperties: valid' => ['{"ledgerKeys":{"a1":1,"a2":2}}', PayloadVerdict::Accepted],
        'pattern map, unevaluatedProperties: an undeclared key' => ['{"ledgerKeys":{"a1":1,"b1":2}}', PayloadVerdict::Refused],
        'pattern map, unevaluatedProperties: a bound broken' => ['{"ledgerKeys":{"a1":0}}', PayloadVerdict::Refused],
        'scalar, unevaluatedItems: valid' => ['{"tintItems":"teal"}', PayloadVerdict::Accepted],
        'scalar, unevaluatedItems: a bound broken' => ['{"tintItems":"t"}', PayloadVerdict::Refused],
        'scalar, not: valid' => ['{"tintNot":"teal"}', PayloadVerdict::Accepted],
        'scalar, not: the refused text' => ['{"tintNot":"rust"}', PayloadVerdict::Refused],
        'scalar, not: a bound broken' => ['{"tintNot":"t"}', PayloadVerdict::Refused],
        'enum, unevaluatedProperties: valid' => ['{"hueKeys":"red"}', PayloadVerdict::Accepted],
        'enum, unevaluatedProperties: no case' => ['{"hueKeys":"teal"}', PayloadVerdict::Refused],
        'recursive list, unevaluatedItems: three levels' => ['{"gridItems":[1,[2,[3,[4]]]]}', PayloadVerdict::Accepted],
        'recursive list, unevaluatedItems: a bound broken at the top' => ['{"gridItems":[0]}', PayloadVerdict::Refused],
        'recursive list, unevaluatedItems: a bound broken three levels down' => ['{"gridItems":[1,[2,[3,[0]]]]}', PayloadVerdict::Refused],
        'recursive list, unevaluatedItems: a text three levels down' => ['{"gridItems":[1,[2,[3,["rust"]]]]}', PayloadVerdict::Refused],
        'recursive list, contains: valid' => ['{"gridContains":[5,[1]]}', PayloadVerdict::Accepted],
        'recursive list, contains: nothing contained' => ['{"gridContains":[1,[5]]}', PayloadVerdict::Refused],
        'recursive list, contains: a bound broken two levels down' => ['{"gridContains":[5,[1,[0]]]}', PayloadVerdict::Refused],
        'list item: valid' => ['{"row":[[4,"teal"],[5,"rust"]]}', PayloadVerdict::Accepted],
        'list item: an extra item' => ['{"row":[[4,"teal"],[5,"rust",6]]}', PayloadVerdict::Refused],
        'list item: a bound broken' => ['{"row":[[0,"teal"]]}', PayloadVerdict::Refused],
        'map value: valid' => ['{"shelf":{"a":[4,"teal"]}}', PayloadVerdict::Accepted],
        'map value: an extra item' => ['{"shelf":{"a":[4,"teal",6]}}', PayloadVerdict::Refused],
        'map value: a bound broken' => ['{"shelf":{"a":[0,"teal"]}}', PayloadVerdict::Refused],
        'list, anyOf: valid' => ['{"plotAny":[1]}', PayloadVerdict::Accepted],
        'list, anyOf: no branch' => ['{"plotAny":[1,2]}', PayloadVerdict::Refused],
        'list, anyOf: a bound broken' => ['{"plotAny":[0]}', PayloadVerdict::Refused],
        'list, const: valid' => ['{"plotConst":[1,2]}', PayloadVerdict::Accepted],
        'list, const: another list' => ['{"plotConst":[1,3]}', PayloadVerdict::Refused],
        'union member: valid' => ['{"mix":[4,"teal"]}', PayloadVerdict::Accepted],
        'union member: the other member' => ['{"mix":"teal"}', PayloadVerdict::Accepted],
        'union member: an extra item' => ['{"mix":[4,"teal",6]}', PayloadVerdict::Refused],
        'union member: a bound broken' => ['{"mix":[0,"teal"]}', PayloadVerdict::Refused],
        'allOf member: valid' => ['{"both":[4,"teal"]}', PayloadVerdict::Accepted],
        'allOf member: an extra item' => ['{"both":[4,"teal",6]}', PayloadVerdict::Refused],
        'allOf member: a bound broken' => ['{"both":[0,"teal"]}', PayloadVerdict::Refused],
        'allOf member: too short' => ['{"both":[4]}', PayloadVerdict::Refused],
        'or null: valid' => ['{"maybe":[4,"teal"]}', PayloadVerdict::Accepted],
        'or null: null' => ['{"maybe":null}', PayloadVerdict::Accepted],
        'or null: an extra item' => ['{"maybe":[4,"teal",6]}', PayloadVerdict::Refused],
        'or null: a bound broken' => ['{"maybe":[0,"teal"]}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-value-alias-inside-allof-beside-a-keyword';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheValueIsTypedAsTheBareReferenceAndTheKeywordIsChecked(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'value-alias-inside-allof-beside-a-keyword');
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
            // The recipe judges the body as sent, before the DTO is built, and must agree.
            $problems = [$fqcn, 'validateOpenApiBody']($json);
            $this->assertIsArray($problems);
            if (($problems === []) !== ($verdict === PayloadVerdict::Accepted)) {
                $verdicts[$name] = ($problems === [] ? 'Accepted' : 'Refused') . ' by the recipe: ' . json_encode($problems);
            } elseif (str_starts_with($name, 'pattern map') && $verdict === PayloadVerdict::Refused) {
                // A component of `patternProperties` alone is a class, and the serializer and the hydrator
                // keep the keys a class declares and no other (README.support-matrix): the recipe refuses.
                $verdicts[$name] = PayloadVerdict::Refused->name . ': ' . json_encode($problems);
            }
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
    }

    /**
     * No class is named for a list, a tuple or a scalar: every type the body declares exists.
     */
    #[DataProvider('modes')]
    public function testEveryDeclaredTypeExists(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'value-alias-inside-allof-beside-a-keyword-types');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);

        $missing = [];
        $held = [];
        foreach ((new ReflectionClass($fqcn))->getProperties() as $property) {
            $type = $property->getType();
            $named = match (true) {
                $type instanceof ReflectionNamedType => [$type],
                $type instanceof ReflectionUnionType => $type->getTypes(),
                default => [],
            };
            foreach ($named as $part) {
                if (!$part instanceof ReflectionNamedType) {
                    continue;
                }
                $held[$property->getName()][] = $part->getName();
                if (!$part->isBuiltin() && !class_exists($part->getName()) && !enum_exists($part->getName()) && !interface_exists($part->getName())) {
                    $missing[] = $property->getName() . ': ' . $part->getName();
                }
            }
        }
        $this->assertSame([], $missing);
        foreach (['plotItems', 'plotKeys', 'plotContains', 'plotNot', 'plotIf', 'pairItems', 'pairRest', 'atlasKeys', 'atlasItems', 'atlasNot', 'gridItems', 'gridContains', 'row', 'shelf'] as $name) {
            $this->assertContains('array', $held[$name] ?? [], $name);
        }
        foreach (['tintItems', 'tintNot'] as $name) {
            $this->assertContains('string', $held[$name] ?? [], $name);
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
        $ref = '#/components/schemas/';
        $count = ['type' => 'integer', 'minimum' => 1];
        $beside = static fn(string $name, array $keywords): array => ['allOf' => [['$ref' => $ref . $name]]] + $keywords;
        $closedPair = $beside('Pair', ['unevaluatedItems' => false]);

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/probe' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => $ref . 'Probe']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                'Plot' => ['type' => 'array', 'items' => $count],
                'Pair' => ['type' => 'array', 'prefixItems' => [$count, ['type' => 'string']]],
                'Atlas' => ['type' => 'object', 'additionalProperties' => $count],
                'Ledger' => ['type' => 'object', 'patternProperties' => ['^a' => $count]],
                'Tint' => ['type' => 'string', 'minLength' => 2],
                'Hue' => ['type' => 'string', 'enum' => ['red', 'blue']],
                // A list that holds itself.
                'Grid' => ['type' => 'array', 'items' => ['anyOf' => [$count, ['$ref' => $ref . 'Grid']]]],
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'plotItems' => $beside('Plot', ['unevaluatedItems' => false]),
                        'plotKeys' => $beside('Plot', ['unevaluatedProperties' => false]),
                        'plotContains' => $beside('Plot', ['contains' => ['const' => 5]]),
                        'plotNot' => $beside('Plot', ['not' => ['const' => [7]]]),
                        'plotIf' => $beside('Plot', ['if' => ['minItems' => 2], 'then' => ['maxItems' => 3]]),
                        'pairItems' => $closedPair,
                        'pairRest' => $beside('Pair', ['unevaluatedItems' => ['type' => 'integer']]),
                        'atlasKeys' => $beside('Atlas', ['unevaluatedProperties' => false]),
                        'atlasItems' => $beside('Atlas', ['unevaluatedItems' => false]),
                        'atlasNot' => $beside('Atlas', ['not' => ['required' => ['void']]]),
                        'ledgerKeys' => $beside('Ledger', ['unevaluatedProperties' => false]),
                        'tintItems' => $beside('Tint', ['unevaluatedItems' => false]),
                        'tintNot' => $beside('Tint', ['not' => ['const' => 'rust']]),
                        'hueKeys' => $beside('Hue', ['unevaluatedProperties' => false]),
                        'gridItems' => $beside('Grid', ['unevaluatedItems' => false]),
                        'gridContains' => $beside('Grid', ['contains' => ['const' => 5]]),
                        'row' => ['type' => 'array', 'items' => $closedPair],
                        'shelf' => ['type' => 'object', 'additionalProperties' => $closedPair],
                        'plotAny' => $beside('Plot', ['anyOf' => [['maxItems' => 1], ['minItems' => 3]]]),
                        'plotConst' => $beside('Plot', ['const' => [1, 2]]),
                        'mix' => ['anyOf' => [$closedPair, ['type' => 'string']]],
                        'both' => ['allOf' => [$closedPair, ['minItems' => 2]]],
                        'maybe' => ['anyOf' => [$closedPair, ['type' => 'null']]],
                    ],
                ],
            ]],
        ];
    }
}
