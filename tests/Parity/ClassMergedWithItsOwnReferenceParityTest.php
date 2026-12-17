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
 * A property whose `allOf` names its own class in a `oneOf` — `f: {allOf: [{anyOf: [$ref Probe, $ref
 * Pebble]}, {oneOf: [$ref Probe], properties: {}}]}` — is a class of its own in Symfony mode, merged from
 * the parts. That class judges its own payload view, an array, and the branch "is a Probe" never matched
 * an array: every payload was refused as matching no `oneOf` branch, valid ones included (5.3.8). The
 * branch now judges the fields against `Probe` written out.
 */
final class ClassMergedWithItsOwnReferenceParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'an empty object' => ['{"f":{}}', PayloadVerdict::Accepted],
        'a key nothing declares' => ['{"f":{"hue":2}}', PayloadVerdict::Accepted],
        'a stone the pebble declares' => ['{"f":{"z":{"y":[{"x":1}]}}}', PayloadVerdict::Accepted],
        'sand in the stone' => ['{"f":{"z":{"y":[{"x":{"a":"q"}}]}}}', PayloadVerdict::Accepted],
        'nested in itself' => ['{"f":{"f":{"z":{"y":[{"x":1}]}}}}', PayloadVerdict::Accepted],
        'a number where the nested one asks for an object' => ['{"f":{"f":5}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-class-merged-with-its-own-reference';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAClassMergedWithItsOwnReferenceJudgesItsFields(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'class-merged-with-its-own-reference');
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

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Pebble' => ['type' => 'object', 'minProperties' => 1, 'properties' => ['z' => ['$ref' => $ref . 'Stone']]],
                'Stone' => [
                    'type' => 'object',
                    'properties' => ['y' => ['type' => 'array', 'maxItems' => 2, 'items' => ['$ref' => $ref . 'Rock']]],
                ],
                'Rock' => ['type' => 'object', 'properties' => ['x' => ['anyOf' => [['$ref' => $ref . 'Sand'], ['type' => 'integer']]]]],
                'Sand' => [
                    'type' => 'object',
                    'required' => ['a'],
                    'properties' => ['a' => ['oneOf' => [['$ref' => $ref . 'Pebble'], ['type' => 'string', 'maxLength' => 1]]]],
                ],
                'Probe' => [
                    'type' => 'object',
                    'properties' => ['f' => ['allOf' => [
                        ['anyOf' => [['$ref' => $ref . 'Probe'], ['$ref' => $ref . 'Pebble']]],
                        ['oneOf' => [['$ref' => $ref . 'Probe']], 'properties' => new stdClass()],
                    ]]],
                ],
            ]],
        ];
    }
}
