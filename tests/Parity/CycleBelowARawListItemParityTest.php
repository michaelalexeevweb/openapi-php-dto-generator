<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A list item that is a union of classes, beside a property naming the class around the list again:
 * `items: {oneOf: [{oneOf: [$ref Hoop, …]}, {oneOf: [$ref Probe, …]}], properties: {z: $ref Probe}}`, where
 * `Hoop` is itself a cycle.
 *
 * Symfony builds nothing below such a list: the items are the decoded arrays. A cycle there re-enters the class
 * through its fold, and the fold read the item union as "is that class", which no array is — the item of the
 * list under `z` matched no branch, and a valid body was refused (5.3.8). A class branch of a fold now points
 * at that class's own fold for the decoded array.
 */
final class CycleBelowARawListItemParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a probe item under z' => ['{"f":[{"a":{},"z":{"f":[{"a":{"f":[]},"y":"s"}]}}]}', PayloadVerdict::Accepted],
        'a hoop item under z' => ['{"f":[{"z":{"f":[{"a":-1}]}}]}', PayloadVerdict::Accepted],
        'an item two branches take under z' => ['{"f":[{"z":{"f":[{"a":5}]}}]}', PayloadVerdict::Refused],
        'a number for the list under z' => ['{"f":[{"z":{"f":5}}]}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-cycle-below-a-raw-list-item';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheCycleJudgesTheRawItemsItMeets(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'cycle-below-a-raw-list-item');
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
                'Hoop' => [
                    'type' => 'object',
                    'properties' => ['a' => ['type' => 'integer', 'minimum' => 0], 'z' => ['anyOf' => [['$ref' => $ref . 'Coil'], ['type' => 'null']]]],
                ],
                'Coil' => [
                    'type' => 'object',
                    'required' => ['x'],
                    'properties' => ['x' => ['type' => 'string'], 'y' => ['type' => 'array', 'items' => ['$ref' => $ref . 'Loop']]],
                ],
                'Loop' => ['oneOf' => [
                    ['type' => 'object', 'required' => ['b'], 'properties' => ['b' => ['$ref' => $ref . 'Hoop']]],
                    ['type' => 'object', 'properties' => ['a' => ['enum' => [1, 'one']]], 'additionalProperties' => false],
                ]],
                'Probe' => [
                    'type' => 'object',
                    'properties' => ['f' => ['type' => 'array', 'items' => [
                        'oneOf' => [
                            ['oneOf' => [['$ref' => $ref . 'Hoop'], ['oneOf' => [['$ref' => $ref . 'Probe'], ['$ref' => $ref . 'Probe']]]]],
                            ['oneOf' => [
                                ['$ref' => $ref . 'Probe'],
                                ['allOf' => [['properties' => ['z' => ['type' => 'integer']], 'required' => ['z']], ['$ref' => $ref . 'Probe'], ['$ref' => $ref . 'Probe']]],
                            ]],
                        ],
                        'properties' => ['z' => ['$ref' => $ref . 'Probe']],
                    ]]],
                ],
            ]],
        ];
    }
}
