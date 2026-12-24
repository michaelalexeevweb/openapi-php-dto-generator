<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * yii3 points a reference at the fold its class holds (`x-openapi-fold-of`, 5.4.0) only where that fold judges
 * what the class written out would. Pointed at it everywhere nothing materializes, three things broke below a
 * container, and only once the class was large enough to hold its fold:
 *
 * - `{allOf: [{$ref: Shut}], readOnly: true}` as a list-of-lists item or a map value judged nothing: `[[5]]` passed;
 * - `allOf: [{$ref: Shut}, {properties: {z}}]` with `Shut` closed refused `z`, which the `allOf` declares, and
 *   `not` of it took what it should refuse;
 * - `{allOf: [{$ref: Roomy}], properties: {z}, unevaluatedProperties: false}` refused every key `Roomy` declares;
 * - `allOf: [{$ref: Roomy}, {$ref: Strings}]`, `Strings` a map of strings, refused the integer `Roomy` declares.
 *
 * Each shape in every position — property, list, list of lists, map, map of maps, `not`, a `oneOf` branch of a
 * list item, a `patternProperties` value and a list under one — over a small target, a large one and one that
 * reaches itself; every mode, runtime the reference. One reading differs by design: the symfony and yii3
 * interpreters read an `allOf` member's `additionalProperties` over the keys of the object the `allOf` builds, as
 * the class merge does (5.3.4), where JSON Schema — runtime, both Laravel modes and the recipe that judges the body
 * as sent — reads it over the member's own keys. They read it so in every position: a class that reaches itself
 * read it over its own keys below a container, and under `patternProperties` an `allOf` was left to classes
 * nothing builds there, and judged nothing.
 */
final class HeldFoldBesideItsSiblingsParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string REF = '#/components/schemas/';

    /** The targets: closed, and open for the `unevaluatedProperties` shape. */
    private const array TARGETS = ['Wee' => 'Weeopen', 'Shut' => 'Roomy', 'Loop' => 'Loopopen'];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-held-fold-beside-its-siblings';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testEveryPositionJudgesAsTheClassWrittenOut(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'held-fold-beside-its-siblings');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        if ($generationMode === GenerationMode::Yii3) {
            // The large target holds its fold, so the positions where it stands for the class are pointed at it.
            $this->assertStringContainsString("'x-openapi-fold-of' => '" . $namespace . "\\\\Shut'", (string)file_get_contents($this->outputDirectory . '/' . $namespace . '/Probe.php'));
        }

        $verdicts = [];
        $expected = [];
        $interpreterMerges = in_array($generationMode, [GenerationMode::Symfony, GenerationMode::Yii3], true);
        foreach (self::payloads() as $name => [$json, $verdict, $mergedVerdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = ($interpreterMerges ? $mergedVerdict : $verdict)->name;
            if (!$interpreterMerges) {
                continue;
            }
            // The recipe judges the body as sent, as JSON Schema reads it. It alone sees a key no class declares,
            // which the serializer and the hydrator drop where they build a class (README.support-matrix).
            $problems = [$fqcn, 'validateOpenApiBody']($json);
            $this->assertIsArray($problems);
            $recipeVerdict = $problems === [] ? PayloadVerdict::Accepted : PayloadVerdict::Refused;
            if ($recipeVerdict !== $verdict) {
                $verdicts[$name] = $recipeVerdict->name . ' by the recipe: ' . json_encode($problems);
            } elseif (str_contains($name, 'undeclared')) {
                $verdicts[$name] = $recipeVerdict->name . ': by the recipe ' . json_encode($problems);
                $expected[$name] = $recipeVerdict->name;
            }
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r(array_filter(
            array: $verdicts,
            callback: static fn(string $verdict, string $name): bool => explode(':', $verdict, 2)[0] !== $expected[$name],
            mode: ARRAY_FILTER_USE_BOTH,
        ), true));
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
     * Every shape over every target in every position, by name: `<shape> <target> <position>: <value>`, with the
     * verdict JSON Schema gives and the one of an interpreter that reads an `allOf` as the class it builds.
     *
     * @return array<string, array{string, PayloadVerdict, PayloadVerdict}>
     */
    private static function payloads(): array
    {
        $accepted = PayloadVerdict::Accepted;
        $refused = PayloadVerdict::Refused;
        // Shape => values, each with its verdicts where the shape stands as it is.
        $values = [
            'readonly' => [
                'valid' => ['{"a":"ab"}', $accepted, $accepted],
                'not an object' => ['5', $refused, $refused],
                'too short' => ['{"a":"a"}', $refused, $refused],
            ],
            'kid' => [
                // The closed target refuses `z` by JSON Schema; the class the `allOf` builds declares it.
                'merged' => ['{"a":"ab","z":1}', $refused, $accepted],
                'without z' => ['{"a":"ab"}', $refused, $refused],
                'too short' => ['{"a":"a","z":1}', $refused, $refused],
            ],
            'uclo' => [
                'valid' => ['{"a":"ab","z":1}', $accepted, $accepted],
                'valid without z' => ['{"a":"ab","p0":"x"}', $accepted, $accepted],
                'too short' => ['{"a":"a","z":1}', $refused, $refused],
                'undeclared key' => ['{"a":"ab","q":1}', $refused, $refused],
            ],
            'twin' => [
                // `Strings` judges every key by JSON Schema; the class the `allOf` builds declares `n`.
                'merged' => ['{"a":"ab","n":1}', $refused, $accepted],
                'undeclared string' => ['{"a":"ab","q":"x"}', $accepted, $accepted],
                'undeclared integer' => ['{"a":"ab","q":5}', $refused, $refused],
                'too short' => ['{"a":"a"}', $refused, $refused],
            ],
        ];
        // `readOnly` keeps a property out of a request body, so its shape stands only below one.
        $positions = [
            'property' => ['%s', false],
            'list' => ['[%s]', false],
            'grid' => ['[[%s]]', false],
            'map' => ['{"k":%s}', false],
            'atlas' => ['{"k":{"j":%s}}', false],
            'not' => ['%s', true],
            'branch' => ['[%s]', false],
            'pattern' => ['{"xk":%s}', false],
            'patternList' => ['{"xk":[%s]}', false],
        ];
        $payloads = [];
        foreach (array_keys(self::TARGETS) as $target) {
            foreach ($values as $shape => $cases) {
                foreach ($positions as $position => [$wrapping, $inverted]) {
                    if ($shape === 'readonly' && in_array($position, ['property', 'not'], true)) {
                        continue;
                    }
                    foreach ($cases as $case => [$value, $verdict, $mergedVerdict]) {
                        $field = $shape . $target . ucfirst($position);
                        $payloads[sprintf('%s %s %s: %s', $shape, $target, $position, $case)] = [
                            sprintf('{"%s":%s}', $field, sprintf($wrapping, $value)),
                            $inverted ? self::inverted($verdict) : $verdict,
                            $inverted ? self::inverted($mergedVerdict) : $mergedVerdict,
                        ];
                    }
                }
            }
        }

        return $payloads;
    }

    private static function inverted(PayloadVerdict $verdict): PayloadVerdict
    {
        return $verdict === PayloadVerdict::Accepted ? PayloadVerdict::Refused : PayloadVerdict::Accepted;
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $object = static function (bool $closed, int $padding, ?string $loopsTo): array {
            $properties = ['a' => ['type' => 'string', 'minLength' => 2], 'n' => ['type' => 'integer']];
            for ($index = 0; $index < $padding; $index++) {
                $properties['p' . $index] = ['type' => 'string', 'maxLength' => 9];
            }
            if ($loopsTo !== null) {
                $properties['next'] = ['$ref' => self::REF . $loopsTo];
            }

            return ['type' => 'object', 'required' => ['a'], 'properties' => $properties, ...($closed ? ['additionalProperties' => false] : [])];
        };
        $schemas = [
            // Small: written out where it is named. Large: held in its own file. And one that reaches itself.
            'Wee' => $object(true, 1, null),
            'Weeopen' => $object(false, 1, null),
            'Shut' => $object(true, 12, null),
            'Roomy' => $object(false, 12, null),
            'Loop' => $object(true, 1, 'Loop'),
            'Loopopen' => $object(false, 1, 'Loopopen'),
            'Strings' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ];
        $properties = [];
        foreach (self::TARGETS as $closed => $open) {
            $schemas['Kid' . strtolower($closed)] = ['allOf' => [
                ['$ref' => self::REF . $closed],
                ['type' => 'object', 'required' => ['z'], 'properties' => ['z' => ['type' => 'integer']]],
            ]];
            $schemas['Twin' . strtolower($closed)] = ['allOf' => [['$ref' => self::REF . $open], ['$ref' => self::REF . 'Strings']]];
            $schemas['Uclo' . strtolower($closed)] = [
                'allOf' => [['$ref' => self::REF . $open]],
                'properties' => ['z' => ['type' => 'integer']],
                'unevaluatedProperties' => false,
            ];
            $shapes = [
                'readonly' => ['allOf' => [['$ref' => self::REF . $closed]], 'readOnly' => true],
                'kid' => ['$ref' => self::REF . 'Kid' . strtolower($closed)],
                'uclo' => ['$ref' => self::REF . 'Uclo' . strtolower($closed)],
                'twin' => ['$ref' => self::REF . 'Twin' . strtolower($closed)],
            ];
            foreach ($shapes as $shape => $schema) {
                $positions = [
                    'property' => $schema,
                    'list' => ['type' => 'array', 'items' => $schema],
                    'grid' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $schema]],
                    'map' => ['type' => 'object', 'additionalProperties' => $schema],
                    'atlas' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'additionalProperties' => $schema]],
                    'not' => ['not' => $schema],
                    'branch' => ['type' => 'array', 'items' => ['oneOf' => [$schema, ['type' => 'string']]]],
                    'pattern' => ['type' => 'object', 'patternProperties' => ['^x' => $schema]],
                    'patternList' => ['type' => 'object', 'patternProperties' => ['^x' => ['type' => 'array', 'items' => $schema]]],
                ];
                foreach ($positions as $position => $positioned) {
                    $properties[$shape . $closed . ucfirst($position)] = $positioned;
                }
            }
        }
        $schemas['Probe'] = ['type' => 'object', 'properties' => $properties];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/probe' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => self::REF . 'Probe']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => $schemas],
        ];
    }
}
