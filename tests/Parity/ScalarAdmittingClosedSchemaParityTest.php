<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A union component that admits values beside objects, with a keyword about keys beside it: `{anyOf: [{type:
 * boolean}, {not: {type: integer}}], unevaluatedProperties: false}`, `{oneOf: [{type: integer}, {minLength:
 * 2}], unevaluatedProperties: false}`.
 *
 * The OpenAPI convention (no `type`, keys described → an object) made each a class, while the wire schema and
 * runtime held it as the union of values it is: laravel and laravel-data validated `{"f":"abc"}` and died
 * building the class (`fromValidated(): Argument #1 ($data) must be of type array, string given`), symfony
 * checked nothing of the schema. Such a union is a value now (5.4.0), in every mode; the key keyword still
 * judges an object.
 *
 * What stays an object by the convention, asked only what every mode agrees on: an `allOf` of an untyped
 * branch and `properties` (`TypeSoundnessFindingsTest` pins that reading), `properties` with no `type`, and
 * `{not: {type: object}, unevaluatedProperties: false}`, which then admits nothing — consistently. A scalar
 * for a class is a framework row of symfony (README.support-matrix), and an undeclared key is judged by
 * symfony and yii3's `validateOpenApiBody()`, which this runner does not call.
 */
final class ScalarAdmittingClosedSchemaParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'any: a string' => ['AnyHolder', '{"f":"abc"}', PayloadVerdict::Accepted],
        'any: true' => ['AnyHolder', '{"f":true}', PayloadVerdict::Accepted],
        'any: an empty object' => ['AnyHolder', '{"f":{}}', PayloadVerdict::Accepted],
        'any: a list' => ['AnyHolder', '{"f":[1]}', PayloadVerdict::Accepted],
        'any: a number' => ['AnyHolder', '{"f":5}', PayloadVerdict::Refused],
        'any: an object with a key' => ['AnyHolder', '{"f":{"x":1}}', PayloadVerdict::Refused],
        'one: a string' => ['OneHolder', '{"f":"ab"}', PayloadVerdict::Accepted],
        'one: a short string' => ['OneHolder', '{"f":"a"}', PayloadVerdict::Refused],
        'one: a number' => ['OneHolder', '{"f":5}', PayloadVerdict::Refused],
        'one: an empty object' => ['OneHolder', '{"f":{}}', PayloadVerdict::Accepted],
        'one: an object with a key' => ['OneHolder', '{"f":{"x":1}}', PayloadVerdict::Refused],
        'all: an object' => ['AllHolder', '{"f":{"a":"x"}}', PayloadVerdict::Accepted],
        'all: an object of the wrong type' => ['AllHolder', '{"f":{"a":1}}', PayloadVerdict::Refused],
        'loose: an object' => ['LooseHolder', '{"f":{"a":1}}', PayloadVerdict::Accepted],
        'loose: an object of the wrong type' => ['LooseHolder', '{"f":{"a":"x"}}', PayloadVerdict::Refused],
        'not: a string' => ['NotHolder', '{"f":"s"}', PayloadVerdict::Refused],
        'not: a number' => ['NotHolder', '{"f":2}', PayloadVerdict::Refused],
        'not: an object' => ['NotHolder', '{"f":{}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-scalar-admitting-closed-schema';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAScalarTheSchemaAdmitsIsHeld(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'scalar-admitting-closed-schema');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$class, $json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\\' . $class, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
            $written = $this->writtenBack($outcome);
            if ($written !== null) {
                $this->assertSame(json_decode($json, true), $written, $name . ': written back');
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
     * The body an accepted DTO is written back as, where the mode writes one: runtime's normalizer, the
     * JSON laravel and laravel-data encode.
     *
     * @return array<mixed>|null
     */
    private function writtenBack(PayloadOutcome $outcome): ?array
    {
        if ($outcome->verdict !== PayloadVerdict::Accepted) {
            return null;
        }
        if ($outcome->encoded !== null) {
            $written = json_decode($outcome->encoded, true);
        } elseif ($outcome->dto instanceof GeneratedDtoInterface) {
            $written = json_decode((string)json_encode((new DtoNormalizer())->toArray($outcome->dto)), true);
        } else {
            return null;
        }
        $this->assertIsArray($written);

        return $written;
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $schemas = [
            'AnyFlag' => ['anyOf' => [['type' => 'boolean'], ['not' => ['type' => 'integer']]], 'unevaluatedProperties' => false],
            'OneFlag' => ['oneOf' => [['type' => 'integer'], ['minLength' => 2]], 'unevaluatedProperties' => false],
            'AllFlag' => [
                'allOf' => [['not' => ['type' => 'integer']], ['properties' => ['a' => ['type' => 'string']]]],
                'unevaluatedProperties' => false,
            ],
            'LooseFlag' => ['properties' => ['a' => ['type' => 'integer']]],
            'NotFlag' => ['not' => ['type' => 'object'], 'unevaluatedProperties' => false],
        ];
        foreach (['Any', 'One', 'All', 'Loose', 'Not'] as $prefix) {
            $schemas[$prefix . 'Holder'] = [
                'type' => 'object',
                'required' => ['f'],
                'properties' => ['f' => ['$ref' => '#/components/schemas/' . $prefix . 'Flag']],
            ];
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
    }
}
