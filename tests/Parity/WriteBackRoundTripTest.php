<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Illuminate\Http\Request as LaravelRequest;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Recipe\ReadmeRecipe;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Throwable;

/**
 * The bytes every mode writes a DTO back as, field shape by field shape: every shape absent, sent as null
 * and filled, through the JSON a response writes (and, in laravel and laravel-data, through `toArray()`).
 * Pinned so a change to how a DTO is written proves itself byte for byte against what it wrote before.
 *
 * `UPDATE_ROUND_TRIP=1` rewrites the expected file from the current output — read its diff.
 *
 * The shapes of `EXACT` are held to more than the snapshot: what was sent is what comes back, byte for
 * byte, in every mode.
 */
final class WriteBackRoundTripTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string EXPECTED = __DIR__ . '/fixtures/write-back-round-trip.json';

    /** property => [schema, a filled value as JSON] */
    private const array SHAPES = [
        'plain' => [['type' => 'string'], '"a"'],
        'nullablePlain' => [['type' => 'string', 'nullable' => true], '"b"'],
        'count' => [['type' => 'integer'], '3'],
        'ratio' => [['type' => 'number'], '1.5'],
        'flag' => [['type' => 'boolean'], 'false'],
        'shade' => [['type' => 'string', 'enum' => ['red', 'green']], '"red"'],
        'nullableShade' => [['type' => 'string', 'enum' => ['red', 'green'], 'nullable' => true], '"green"'],
        'level' => [['type' => 'integer', 'enum' => [1, 2]], '2'],
        'day' => [['type' => 'string', 'format' => 'date'], '"2024-02-03"'],
        'moment' => [['type' => 'string', 'format' => 'date-time'], '"2024-02-03T04:05:06+00:00"'],
        'preciseMoment' => [['type' => 'string', 'format' => 'date-time', 'nullable' => true], '"2024-02-03T04:05:06.123456+02:00"'],
        'exactMoment' => [['type' => 'string', 'format' => 'date-time'], '"2024-02-03T04:05:06.654321-05:00"'],
        'days' => [['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']], '["2024-01-01","2024-01-02"]'],
        'dayMap' => [['type' => 'object', 'additionalProperties' => ['type' => 'string', 'format' => 'date']], '{"x":"2024-01-01"}'],
        'child' => [['$ref' => '#/components/schemas/Leaf'], '{"name":"l","tint":"red"}'],
        'nullableChild' => [['allOf' => [['$ref' => '#/components/schemas/Leaf']], 'nullable' => true], '{"name":"m"}'],
        'emptyChild' => [['$ref' => '#/components/schemas/Hollow'], '{}'],
        'children' => [['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Leaf']], '[{"name":"n"},{"name":"o","tint":"green"}]'],
        'nullableChildren' => [['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/Leaf']], 'nullable' => true]], '[null,{"name":"p"}]'],
        'childMap' => [['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Leaf']], '{"k":{"name":"q"}}'],
        'labels' => [['type' => 'array', 'items' => ['type' => 'string']], '["u","v"]'],
        'labelMap' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], '{"a":"w"}'],
        'freeForm' => [['type' => 'object'], '{"deep":{"deeper":{}},"list":[]}'],
        'anything' => [[], '{"z":[1,{}]}'],
        'shadeList' => [['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['red', 'green']]], '["green"]'],
        'mapList' => [['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]], '[{"a":1},{}]'],
        'objectItems' => [['type' => 'array', 'items' => ['anyOf' => [['type' => 'object'], ['type' => 'integer']]]], '[{},3]'],
        'scalarUnion' => [['oneOf' => [['type' => 'string'], ['type' => 'integer']]], '7'],
        'childOrText' => [['oneOf' => [['$ref' => '#/components/schemas/Leaf'], ['type' => 'string']]], '{"name":"r"}'],
        'shadeOrCount' => [['anyOf' => [['type' => 'string', 'enum' => ['red', 'green']], ['type' => 'integer']]], '"red"'],
        'objectOrText' => [['anyOf' => [['type' => 'object'], ['type' => 'string']]], '{"a":1}'],
        'listOrMap' => [['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]]], '{"702":1}'],
        'bag' => [['$ref' => '#/components/schemas/Bag'], '{"inner":{"0":4}}'],
        'dayOrShade' => [['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'string', 'enum' => ['red', 'green']]]], '"2024-05-06"'],
        'secret' => [['type' => 'string', 'writeOnly' => true], '"s"'],
        'stamp' => [['type' => 'string', 'readOnly' => true], '"t"'],
        'defaulted' => [['type' => 'string', 'default' => 'dflt'], '"given"'],
    ];

    /** The shapes whose filled value is an object that may be empty. */
    private const array EMPTY_OBJECT_SHAPES = ['dayMap', 'emptyChild', 'childMap', 'labelMap', 'freeForm', 'anything', 'objectOrText', 'listOrMap'];

    /**
     * Shape => the values it must come back as sent, its nullable twin included: a date-time with
     * microseconds, nullable or not; a date beside an enum; an empty object where the union also admits a
     * string, or where no type is given at all; an object beside a list member, empty or keyed `0..n-1`,
     * which the `array` it is held as cannot tell from a list.
     */
    private const array EXACT = [
        'preciseMoment' => ['"2024-02-03T04:05:06.123456+02:00"', '"2024-02-03T04:05:06+02:00"'],
        'exactMoment' => ['"2024-02-03T04:05:06.654321-05:00"'],
        'dayOrShade' => ['"2024-05-06"', '"red"'],
        'objectOrText' => ['{}', '{"a":1}', '"x"'],
        'anything' => ['{}', '[]', '{"z":[1,{}]}', '"x"', '7'],
        'listOrMap' => ['{}', '[]', '{"702":1}', '[1,2]', '{"0":1}', '{"1":1}'],
        'bag' => ['{"inner":{}}', '{"inner":[]}', '{"inner":{"0":4}}', '{"inner":[4]}'],
    ];

    /**
     * What a mode writes instead of a value of `EXACT`, where the framework leaves the DTO no way to tell:
     * Symfony's serializer and yii3's request parser hand it the body DECODED, and decoded, `{}` is the
     * `[]` a list is. A value with no type has no schema to say which of the two it was (README.symfony,
     * "An empty map serializes as `{}`"; README.yii3, "Divergences from the other modes"). Pinned, so a
     * change either way shows here.
     */
    private const array DIVERGES = [
        'symfony' => [...self::UNTYPED_DECODED, ...self::LIST_OR_MAP_DECODED, ...self::NESTED_LIST_OR_MAP_DECODED],
        'laravel-data' => self::NESTED_LIST_OR_MAP_DECODED,
        'yii3' => [...self::UNTYPED_DECODED, ...self::LIST_OR_MAP_DECODED, ...self::NESTED_LIST_OR_MAP_DECODED],
    ];

    /**
     * The same one class down. laravel-data builds a nested class from the decoded array, with no request
     * to read the raw body off (README.laravel-data, "Divergences").
     */
    private const array NESTED_LIST_OR_MAP_DECODED = [
        '{"plain":"a","bag":{"inner":{}},"bagOrNull":{"inner":{}}}' => '{"plain":"a","bag":{"inner":[]},"bagOrNull":{"inner":[]}}',
        '{"plain":"a","bag":{"inner":{"0":4}},"bagOrNull":{"inner":{"0":4}}}' => '{"plain":"a","bag":{"inner":[4]},"bagOrNull":{"inner":[4]}}',
    ];

    /**
     * A list-or-map union is held as one `array`, and decoded, `{}` and `{"0":1}` are the lists `[]` and
     * `[1]`: runtime and both Laravel modes ask the raw body which was sent; the decoded body Symfony and
     * yii3 hand over no longer says (README.symfony, README.yii3).
     */
    private const array LIST_OR_MAP_DECODED = [
        '{"plain":"a","listOrMap":{},"listOrMapOrNull":{}}' => '{"plain":"a","listOrMap":[],"listOrMapOrNull":[]}',
        '{"plain":"a","listOrMap":{"0":1},"listOrMapOrNull":{"0":1}}' => '{"plain":"a","listOrMap":[1],"listOrMapOrNull":[1]}',
    ];

    /**
     * The shapes whose schema asks for an object and nothing else, nullable twin included: `[]` sent for
     * one is refused by runtime only, which judges the JSON as sent.
     */
    private const array OBJECT_ONLY = ['freeForm', 'labelMap', 'emptyChild', 'childMap', 'dayMap'];

    /**
     * The modes where `[]` for an object is the `{}` a PHP client sends as `json_encode([])`: accepted and
     * written back as `{}` — symfony and yii3 are handed the body decoded, laravel and laravel-data let
     * the empty list through on purpose (README.symfony, README.yii3, README.laravel, README.laravel-data).
     */
    private const array EMPTY_LIST_IS_EMPTY_OBJECT = ['laravel', 'laravel-data', 'symfony', 'yii3'];

    private const array UNTYPED_DECODED = [
        '{"plain":"a","anything":{},"anythingOrNull":{}}' => '{"plain":"a","anything":[],"anythingOrNull":[]}',
        '{"plain":"a","anything":{"z":[1,{}]},"anythingOrNull":{"z":[1,{}]}}' => '{"plain":"a","anything":{"z":[1,[]]},"anythingOrNull":{"z":[1,[]]}}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-write-back-round-trip';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testEveryFieldShapeIsWrittenBackAsBefore(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor($generationMode, 'to-array-round-trip'), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $observed = [];
        foreach (self::payloads() as $name => $json) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json);
            $entry = ['verdict' => $outcome->verdict->name];
            if ($outcome->verdict === PayloadVerdict::Crashed) {
                $entry['detail'] = $outcome->detail;
            }
            if ($outcome->verdict === PayloadVerdict::Accepted) {
                $entry['json'] = $this->responseJson(mode: $generationMode, fqcn: $fqcn, json: $json, outcome: $outcome);
                if (in_array($generationMode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)) {
                    $entry['toArray'] = $this->toArrayBytes(mode: $generationMode, fqcn: $fqcn, json: $json, dto: $outcome->dto);
                }
            }
            $observed[$name] = $entry;
        }

        $expected = is_file(self::EXPECTED) ? json_decode((string)file_get_contents(self::EXPECTED), true) : [];
        $this->assertIsArray($expected);
        if (getenv('UPDATE_ROUND_TRIP') === '1') {
            $expected[$mode] = $observed;
            ksort($expected);
            file_put_contents(self::EXPECTED, json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        }

        $this->assertSame($expected[$mode] ?? null, $observed);
    }

    /**
     * Each value of `EXACT`, sent alone beside the required key, comes back byte for byte — as the
     * response's JSON and, in laravel and laravel-data, as `toArray()` encoded — or as `DIVERGES` declares.
     */
    #[DataProvider('modes')]
    public function testExactShapesComeBackAsSent(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(spec: self::spec(array_keys(self::EXACT)), namespace: $this->namespaceFor($generationMode, 'write-back-exact'), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $diverged = [];
        foreach (self::EXACT as $property => $values) {
            foreach ($values as $value) {
                $json = sprintf('{"plain":"a","%1$s":%2$s,"%1$sOrNull":%2$s}', $property, $value);
                $outcome = $this->payloadOutcome($generationMode, $fqcn, $json);
                if ($outcome->verdict !== PayloadVerdict::Accepted) {
                    $diverged[] = sprintf('%s: %s %s', $json, $outcome->verdict->name, $outcome->detail);

                    continue;
                }
                $written = self::DIVERGES[$mode][$json] ?? $json;
                $response = $this->responseJson(mode: $generationMode, fqcn: $fqcn, json: $json, outcome: $outcome);
                if ($response !== $written) {
                    $diverged[] = sprintf('%s: response %s', $json, $response);
                }
                if (in_array($generationMode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)) {
                    $array = $this->toArrayJson(mode: $generationMode, fqcn: $fqcn, json: $json, dto: $outcome->dto);
                    if ($array !== $written) {
                        $diverged[] = sprintf('%s: toArray() %s', $json, $array);
                    }
                }
            }
        }

        $this->assertSame([], $diverged);
    }

    /**
     * `[]` for a property whose schema asks for an object is taken for `{}` and written back as `{}` in
     * every mode `EMPTY_LIST_IS_EMPTY_OBJECT` declares, and refused by runtime, which judges the JSON as
     * sent.
     */
    #[DataProvider('modes')]
    public function testAnEmptyListForAnObjectIsRefusedByRuntimeOnly(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(spec: self::spec(self::OBJECT_ONLY), namespace: $this->namespaceFor($generationMode, 'write-back-empty-list'), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $unexpected = [];
        foreach (self::OBJECT_ONLY as $property) {
            foreach ([$property, $property . 'OrNull'] as $name) {
                $json = sprintf('{"plain":"a","%s":[]}', $name);
                $outcome = $this->payloadOutcome($generationMode, $fqcn, $json);
                $declared = in_array($mode, self::EMPTY_LIST_IS_EMPTY_OBJECT, true);
                $verdict = $outcome->verdict->name;
                if ($declared) {
                    $written = $outcome->verdict === PayloadVerdict::Accepted
                        ? $this->responseJson(mode: $generationMode, fqcn: $fqcn, json: $json, outcome: $outcome)
                        : null;
                    if ($written !== sprintf('{"plain":"a","%s":{}}', $name)) {
                        $unexpected[] = sprintf('%s: %s %s', $json, $verdict, $written ?? $outcome->detail);
                    }
                } elseif ($outcome->verdict !== PayloadVerdict::Refused) {
                    $unexpected[] = sprintf('%s: %s', $json, $verdict);
                }
            }
        }

        $this->assertSame([], $unexpected);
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
     * The JSON a response writes the accepted DTO as: laravel and laravel-data encode it already;
     * runtime through `DtoNormalizer`, Symfony through the serializer with README.symfony's normalizer for
     * absent fields, yii3 through the class's own `jsonSerialize()`.
     *
     * @param class-string $fqcn
     */
    private function responseJson(GenerationMode $mode, string $fqcn, string $json, PayloadOutcome $outcome): string
    {
        try {
            return match ($mode) {
                GenerationMode::Laravel, GenerationMode::LaravelData => (string)$outcome->encoded,
                GenerationMode::Runtime => json_encode($this->runtimeArray($fqcn, $json), JSON_THROW_ON_ERROR),
                GenerationMode::Symfony => $this->symfonySerializer($fqcn)->serialize($outcome->dto, 'json'),
                GenerationMode::Yii3 => json_encode((new Yii3Container())->hydrate($fqcn, (array)json_decode($json, true)), JSON_THROW_ON_ERROR),
            };
        } catch (Throwable $crash) {
            return 'crashed: ' . $crash::class . ': ' . $crash->getMessage();
        }
    }

    /**
     * The runtime DTO of the body, normalized as a response normalizes it.
     *
     * @param class-string $fqcn
     * @return array<array-key, mixed>
     */
    private function runtimeArray(string $fqcn, string $json): array
    {
        $request = Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $json,
        );

        return (new DtoNormalizer())->toArray((new DtoDeserializer())->deserialize($request, $fqcn));
    }

    /**
     * The stock serializer with the README's normalizer for absent fields in front, as an application
     * registers it (README.symfony, "Absent optional fields in the response").
     *
     * @param class-string $fqcn
     */
    private function symfonySerializer(string $fqcn): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $omitUnsetFields = ReadmeRecipe::load(
            readme: 'README.symfony.md',
            heading: '## Absent optional fields in the response',
            className: 'OmitUnsetFieldsNormalizer',
        );

        return new Serializer(
            normalizers: [
                new $omitUnsetFields(substr($fqcn, 0, (int)strrpos($fqcn, '\\') + 1)),
                new BackedEnumNormalizer(),
                new DateTimeNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
    }

    /**
     * `toArray()` encoded as JSON.
     *
     * @param class-string $fqcn
     */
    private function toArrayJson(GenerationMode $mode, string $fqcn, string $json, ?object $dto): string
    {
        try {
            $array = $mode === GenerationMode::Laravel
                ? $dto?->toArray()
                : LaravelDataContainer::withRequest(
                    json: $json,
                    work: static fn(LaravelRequest $request): mixed => $fqcn::from($request)->toArray(),
                );

            return json_encode($array, JSON_THROW_ON_ERROR);
        } catch (Throwable $crash) {
            return 'crashed: ' . $crash::class . ': ' . $crash->getMessage();
        }
    }

    /**
     * `toArray()` as a PHP value, encoded with every `\stdClass` marked, so `{}` and `[]` stay apart.
     *
     * @param class-string $fqcn
     */
    private function toArrayBytes(GenerationMode $mode, string $fqcn, string $json, ?object $dto): string
    {
        try {
            $array = $mode === GenerationMode::Laravel
                ? $dto?->toArray()
                : LaravelDataContainer::withRequest(
                    json: $json,
                    work: static fn(LaravelRequest $request): mixed => $fqcn::from($request)->toArray(),
                );
        } catch (Throwable $crash) {
            return 'crashed: ' . $crash::class . ': ' . $crash->getMessage();
        }

        return var_export($array, true);
    }

    /**
     * Only the required shape; every shape and its nullable twin filled; every twin sent as null; every
     * container empty (a JSON list or object with nothing in it), twins included.
     *
     * @return array<string, string>
     */
    private static function payloads(): array
    {
        $required = '"plain":"a"';
        $filled = [];
        $nulls = [$required];
        $empties = [$required];
        foreach (self::SHAPES as $property => [$schema, $value]) {
            foreach ([$property, $property . 'OrNull'] as $name) {
                $filled[] = sprintf('"%s":%s', $name, $value);
                if (str_starts_with($value, '[') || in_array($property, self::EMPTY_OBJECT_SHAPES, true)) {
                    $empties[] = sprintf('"%s":%s', $name, $value[0] === '[' ? '[]' : '{}');
                }
            }
            $nulls[] = sprintf('"%sOrNull":null', $property);
        }

        return [
            'absent' => '{' . $required . '}',
            'filled' => '{' . implode(',', $filled) . '}',
            'null' => '{' . implode(',', $nulls) . '}',
            'empty containers' => '{' . implode(',', $empties) . '}',
            'empty list for objects' => '{' . $required . ',"freeForm":[],"labelMap":[],"emptyChild":[],"childMap":[],"freeFormOrNull":[],"childMapOrNull":[]}',
        ];
    }

    /**
     * The probe object: every shape of `SHAPES` (or only those named) and its nullable twin.
     *
     * @param list<string>|null $only
     * @return array<string, mixed>
     */
    private static function spec(?array $only = null): array
    {
        $properties = [];
        foreach (self::SHAPES as $property => [$schema]) {
            if ($only !== null && $property !== 'plain' && !in_array($property, $only, true)) {
                continue;
            }
            $properties[$property] = $schema === [] ? new stdClass() : $schema;
            // The twin every shape has that also admits null: a `$ref` through `allOf`, as 3.0 spells it.
            $properties[$property . 'OrNull'] = match (true) {
                $schema === [] => ['nullable' => true],
                array_key_exists('$ref', $schema) => ['allOf' => [$schema], 'nullable' => true],
                default => ['nullable' => true] + $schema,
            };
        }

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/probe' => [
                    'post' => [
                        'operationId' => 'putProbe',
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Probe' => ['type' => 'object', 'required' => ['plain'], 'properties' => $properties],
                    'Leaf' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => ['name' => ['type' => 'string'], 'tint' => ['type' => 'string', 'enum' => ['red', 'green']]],
                    ],
                    'Hollow' => ['type' => 'object', 'properties' => ['note' => ['type' => 'string']]],
                    'Bag' => [
                        'type' => 'object',
                        'properties' => ['inner' => self::SHAPES['listOrMap'][0]],
                    ],
                ],
            ],
        ];
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
