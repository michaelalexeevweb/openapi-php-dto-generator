<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Schema\NullStance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * One random schema, written twice: in OpenAPI 3.0 (`nullable: true`, a boolean `exclusiveMinimum` /
 * `exclusiveMaximum` beside its `minimum` / `maximum`, `example`, a nullable `$ref` as `{$ref, nullable}`)
 * and in OpenAPI 3.1 (`null` in a `type` list and in an `enum`, numeric `exclusiveMinimum` /
 * `exclusiveMaximum`, `examples`, a nullable `$ref` as `anyOf: [{$ref}, {type: null}]`), each in a runtime
 * document of its own version. Both say the same thing, so every payload must get the same verdict from
 * both, in each of the four spellings of {@see SoakHarness::SPELLINGS} — and an accepted body must build
 * and survive a round trip ({@see SoakHarness::accepts()}) in both.
 *
 * The grammar stays inside what 3.0 can say: one `type` per schema (nullable or not), `enum`, string and
 * numeric keywords, `items` with counts and `uniqueItems`, `properties` / `required` /
 * `additionalProperties` with counts, the three compositions and `not`. `nullable` stands only beside a
 * `type` or a `$ref` — strictly, a `nullable` with no `type` says nothing.
 *
 *     SOAK_SCHEMAS=100000 SOAK_SEED=7 vendor/bin/phpunit tests/Fuzz/VersionSpellingSoakTest.php
 *
 * `SOAK_BATCH` schemas share one pair of generated documents (default 100); `SOAK_REPORT` names a file
 * every finding is appended to.
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class VersionSpellingSoakTest extends TestCase
{
    private const int DEFAULT_SCHEMAS = 150;
    private const int DEFAULT_BATCH = 75;
    private const int MAX_DEPTH = 3;

    /** Components a `$ref` of the grammar names, the same in both versions. */
    private const array HELPERS = [
        'Fox' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer', 'minimum' => 0]]],
        'Hue' => ['type' => 'string', 'enum' => ['red', 'teal']],
        'Count' => ['type' => 'integer', 'maximum' => 5],
    ];

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-version-soak';
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testBothVersionsAnswerAlike(int $seed, int $count): void
    {
        mt_srand($seed);
        $models = [];
        $payloads = [];
        for ($index = 0; $index < $count; $index++) {
            $models[$index] = self::model(depth: 0);
            $payloads[$index] = KeywordSoakTest::payloads(self::withHelpersInlined(self::render(model: $models[$index], version: '3.1')));
        }
        mt_srand();

        $harness = new SoakHarness($this->outputDirectory);
        $findings = [];
        $namespaces = [];
        foreach (['3.0' => '3.0.3', '3.1' => '3.1.0'] as $version => $openApiVersion) {
            $componentsBySchema = [];
            $schemas = [];
            foreach ($models as $index => $model) {
                $schemas[$index] = self::render(model: $model, version: $version);
                $componentsBySchema[$index] = SoakHarness::probes(schema: $schemas[$index], index: $index);
            }
            $namespaces[$version] = $harness->generateBisecting(
                componentsBySchema: $componentsBySchema,
                shared: self::HELPERS,
                indexes: array_keys($models),
                prefix: 'Ver' . str_replace('.', '', $version) . substr(md5((string)$seed), 0, 10),
                openApiVersion: $openApiVersion,
                findings: $findings,
                schemas: $schemas,
            );
        }

        $excused = [];
        foreach ($findings as $position => $finding) {
            $known = OpenSoakFindings::explain(spelling: 'generation', message: $finding, schema: null);
            if ($known !== null) {
                $excused[$known] = ($excused[$known] ?? 0) + 1;
                $findings[$position] = null;
            }
        }
        $findings = array_values(array_filter($findings, static fn(?string $finding): bool => $finding !== null));

        $verdicts = 0;
        foreach ($models as $index => $model) {
            $older = $namespaces['3.0'][$index] ?? null;
            $newer = $namespaces['3.1'][$index] ?? null;
            if ($older === null || $newer === null) {
                continue;
            }
            foreach ($payloads[$index] as $json) {
                foreach (SoakHarness::SPELLINGS as $spelling => $body) {
                    $verdicts++;
                    $answers = [];
                    foreach (['3.0' => $older, '3.1' => $newer] as $version => $namespace) {
                        $answers[$version] = $harness->accepts(class: $namespace . '\\' . SoakHarness::probeName($spelling, $index), json: sprintf($body, $json));
                    }
                    if ($answers['3.0'] === $answers['3.1'] && !is_string($answers['3.0'])) {
                        continue;
                    }
                    $olderSchema = self::render(model: $model, version: '3.0');
                    $newerSchema = self::render(model: $model, version: '3.1');
                    $known = is_bool($answers['3.0']) && is_bool($answers['3.1'])
                        ? OpenSoakFindings::explainVersionDifference(spelling: $spelling, json: $json, olderAccepts: $answers['3.0'], older: $olderSchema, newer: $newerSchema)
                        : OpenSoakFindings::explain(spelling: $spelling, message: is_string($answers['3.0']) ? $answers['3.0'] : (string)$answers['3.1'], schema: $newerSchema);
                    if ($known !== null) {
                        $excused[$known] = ($excused[$known] ?? 0) + 1;
                        continue;
                    }
                    $findings[] = sprintf(
                        '%s %s: 3.0 %s, 3.1 %s — 3.0 %s — 3.1 %s',
                        $spelling,
                        $json,
                        self::describe($answers['3.0']),
                        self::describe($answers['3.1']),
                        json_encode($olderSchema, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
                        json_encode($newerSchema, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
                    );
                }
            }
        }

        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '') {
            $lines = array_map(static fn(string $finding): string => str_replace("\n", ' ', $finding), $findings);
            foreach ($excused as $known => $times) {
                $lines[] = sprintf('known (%dx): %s', $times, $known);
            }
            file_put_contents($report, $lines === [] ? '' : implode("\n", $lines) . "\n", FILE_APPEND);
        }
        $this->assertSame(
            expected: [],
            actual: array_slice($findings, 0, 15),
            message: sprintf('%d findings over %d verdicts pairs of %d schemas (first 15 shown)', count($findings), $verdicts, $count),
        );
    }

    /**
     * @return iterable<string, array{0: int, 1: int}>
     */
    public static function batches(): iterable
    {
        $total = (int)(getenv('SOAK_SCHEMAS') ?: self::DEFAULT_SCHEMAS);
        $size = max(1, (int)(getenv('SOAK_BATCH') ?: self::DEFAULT_BATCH));
        $seed = (int)(getenv('SOAK_SEED') ?: 1);
        for ($first = 0; $first < $total; $first += $size) {
            yield sprintf('seed %d, schemas %d-%d', $seed, $first, min($total, $first + $size) - 1) => [$seed * 1_000_033 + $first, min($size, $total - $first)];
        }
    }

    /**
     * A schema as a version-neutral model: what it says, not how a version spells it.
     *
     * @return array<string, mixed>
     */
    private static function model(int $depth): array
    {
        $kind = mt_rand(0, $depth >= self::MAX_DEPTH ? 3 : 9);

        return match ($kind) {
            0 => self::stringModel(),
            1, 2 => self::numberModel(),
            3 => self::refModel(),
            4 => ['kind' => 'boolean', 'nullable' => self::chance(4)],
            5 => self::arrayModel(depth: $depth),
            6, 7 => self::objectModel(depth: $depth),
            8 => ['kind' => ['allOf', 'anyOf', 'oneOf'][mt_rand(0, 2)], 'members' => [self::model(depth: $depth + 1), self::model(depth: $depth + 1)]],
            default => ['kind' => 'not', 'type' => ['string', 'integer', 'object'][mt_rand(0, 2)], 'nullable' => self::chance(4), 'member' => self::model(depth: $depth + 1)],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringModel(): array
    {
        $model = ['kind' => 'string', 'nullable' => self::chance(3)];
        if (self::chance(4)) {
            $model['enum'] = array_slice(['red', 'teal', 'ab'], 0, mt_rand(1, 3));
        }
        if (self::chance(3)) {
            $model['minLength'] = mt_rand(0, 2);
        }
        if (self::chance(3)) {
            $model['maxLength'] = mt_rand(2, 4);
        }
        if (self::chance(5)) {
            $model['pattern'] = '^[a-c]*$';
        }
        if (self::chance(4)) {
            $model['format'] = ['date', 'email', 'uuid', 'date-time'][mt_rand(0, 3)];
        }
        if (self::chance(3)) {
            $model['example'] = 'ab';
        }

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private static function numberModel(): array
    {
        $type = mt_rand(0, 1) === 0 ? 'integer' : 'number';
        $model = ['kind' => $type, 'nullable' => self::chance(3)];
        if (self::chance(2)) {
            $model['lower'] = ['value' => mt_rand(-1, 3), 'exclusive' => self::chance(2), 'saysFalse' => self::chance(3)];
        }
        if (self::chance(2)) {
            $model['upper'] = ['value' => mt_rand(4, 9), 'exclusive' => self::chance(2), 'saysFalse' => self::chance(3)];
        }
        if (self::chance(4)) {
            $model['multipleOf'] = $type === 'number' && self::chance(2) ? 0.5 : 2;
        }
        if (self::chance(5)) {
            $model['enum'] = [1, 2, 4];
        }
        if (self::chance(3)) {
            $model['example'] = 4;
        }

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private static function refModel(): array
    {
        return ['kind' => 'ref', 'name' => array_keys(self::HELPERS)[mt_rand(0, count(self::HELPERS) - 1)], 'nullable' => self::chance(2)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function arrayModel(int $depth): array
    {
        $model = ['kind' => 'array', 'nullable' => self::chance(4), 'items' => self::model(depth: $depth + 1)];
        if (self::chance(3)) {
            $model['minItems'] = mt_rand(0, 2);
        }
        if (self::chance(3)) {
            $model['maxItems'] = mt_rand(2, 3);
        }
        if (self::chance(4)) {
            $model['uniqueItems'] = true;
        }

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private static function objectModel(int $depth): array
    {
        $properties = [];
        foreach (['a', 'b', 'c'] as $key) {
            if (self::chance(2)) {
                $properties[$key] = self::model(depth: $depth + 1);
            }
        }
        if ($properties === []) {
            $properties['a'] = self::model(depth: $depth + 1);
        }
        $model = ['kind' => 'object', 'nullable' => self::chance(4), 'properties' => $properties];
        $required = array_values(array_filter(array_keys($properties), static fn(): bool => self::chance(2)));
        if ($required !== []) {
            $model['required'] = $required;
        }
        if (self::chance(4)) {
            $model['additionalProperties'] = self::chance(2) ? false : self::model(depth: $depth + 1);
        }
        if (self::chance(5)) {
            $model['minProperties'] = 1;
        }
        if (self::chance(5)) {
            $model['maxProperties'] = 2;
        }

        return $model;
    }

    /**
     * Whether the modelled schema takes null through a 3.0 `nullable`: on itself, through a union member, or
     * through every member of an `allOf` (`WireSchema::admitsNullAsNullable()`).
     *
     * @param array<string, mixed> $model
     */
    private static function takesNullThroughNullable(array $model): bool
    {
        if ((bool)($model['nullable'] ?? false)) {
            return true;
        }
        $members = is_array($model['members'] ?? null) ? $model['members'] : [];

        return match ($model['kind']) {
            'anyOf', 'oneOf' => array_filter($members, self::takesNullThroughNullable(...)) !== [],
            'allOf' => $members !== [] && array_filter($members, static fn(array $member): bool => !self::takesNullThroughNullable($member)) === [],
            default => false,
        };
    }

    /**
     * Whether a branch takes null through `nullable` and in fact — its `not`, its `type` still judge null,
     * as the generator reads it ({@see NullStance}).
     *
     * @param array<string, mixed> $model
     */
    private static function takesNullAsNullable(array $model): bool
    {
        return self::takesNullThroughNullable($model) && NullStance::of(
            schema: self::render(model: $model, version: '3.0'),
            target: static fn(string $ref): ?array => self::HELPERS[substr($ref, strlen(SoakHarness::REF_PREFIX))] ?? null,
            honoursNullable: static fn(array $node): bool => ($node['nullable'] ?? null) === true,
        ) === true;
    }

    /**
     * The model as the given OpenAPI version spells it.
     *
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    public static function render(array $model, string $version): array
    {
        $older = $version === '3.0';
        $kind = $model['kind'];
        $nullable = (bool)($model['nullable'] ?? false);
        if ($kind === 'ref') {
            $reference = ['$ref' => SoakHarness::REF_PREFIX . $model['name']];
            if (!$nullable) {
                return $reference;
            }

            return $older ? $reference + ['nullable' => true] : ['anyOf' => [$reference, ['type' => 'null']]];
        }
        if (in_array($kind, ['allOf', 'anyOf', 'oneOf'], true)) {
            $members = array_map(static fn(array $member): array => self::render(model: $member, version: $version), $model['members']);
            // In 3.0 null is ONE match of a `oneOf`, however many of its branches take it through `nullable`
            // (README.validation); 3.1 says the same thing as "null, or one of these".
            if ($kind === 'oneOf' && !$older && count(array_filter($model['members'], self::takesNullAsNullable(...))) >= 2) {
                return ['anyOf' => [['type' => 'null'], ['oneOf' => $members]]];
            }

            return [$kind => $members];
        }
        $type = $kind === 'not' ? $model['type'] : $kind;
        $schema = ['type' => $nullable && !$older ? [$type, 'null'] : $type];
        if ($nullable && $older) {
            $schema['nullable'] = true;
        }
        if ($kind === 'not') {
            return $schema + ['not' => self::render(model: $model['member'], version: $version)];
        }
        foreach (['minLength', 'maxLength', 'pattern', 'format', 'multipleOf', 'minItems', 'maxItems', 'uniqueItems', 'required', 'minProperties', 'maxProperties'] as $keyword) {
            if (array_key_exists($keyword, $model)) {
                $schema[$keyword] = $model[$keyword];
            }
        }
        if (array_key_exists('enum', $model)) {
            // 3.0 `nullable` admits null beside an `enum` (README.validation.md); 3.1 lists it.
            $schema['enum'] = $nullable && !$older ? [...$model['enum'], null] : $model['enum'];
        }
        foreach (['lower' => ['minimum', 'exclusiveMinimum'], 'upper' => ['maximum', 'exclusiveMaximum']] as $side => [$inclusive, $exclusive]) {
            $bound = $model[$side] ?? null;
            if (!is_array($bound)) {
                continue;
            }
            if (!$older) {
                $schema[$bound['exclusive'] ? $exclusive : $inclusive] = $bound['value'];
                continue;
            }
            $schema[$inclusive] = $bound['value'];
            if ($bound['exclusive'] || $bound['saysFalse']) {
                $schema[$exclusive] = $bound['exclusive'];
            }
        }
        if (array_key_exists('example', $model)) {
            $schema[$older ? 'example' : 'examples'] = $older ? $model['example'] : [$model['example']];
        }
        if ($kind === 'array') {
            $schema['items'] = self::render(model: $model['items'], version: $version);
        }
        if ($kind === 'object') {
            $schema['properties'] = array_map(static fn(array $property): array => self::render(model: $property, version: $version), $model['properties']);
            $additional = $model['additionalProperties'] ?? null;
            if ($additional !== null) {
                $schema['additionalProperties'] = is_array($additional) ? self::render(model: $additional, version: $version) : $additional;
            }
        }

        return $schema;
    }

    private static function withHelpersInlined(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $reference = $node['$ref'] ?? null;
        if (is_string($reference)) {
            return self::HELPERS[substr($reference, strlen(SoakHarness::REF_PREFIX))];
        }
        $inlined = [];
        foreach ($node as $key => $value) {
            $inlined[$key] = in_array($key, ['enum', 'const', 'examples'], true) ? $value : self::withHelpersInlined($value);
        }

        return $inlined;
    }

    private static function chance(int $oneIn): bool
    {
        return mt_rand(1, $oneIn) === 1;
    }

    private static function describe(bool|string $answer): string
    {
        return is_string($answer) ? 'crashed (' . $answer . ')' : ($answer ? 'accepted' : 'refused');
    }
}
