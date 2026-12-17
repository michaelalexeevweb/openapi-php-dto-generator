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
 * A list typed `array` in Symfony mode builds nothing for its items, and its item union here names classes that
 * reach themselves: `Probe` through its own list, `Pebble` through three components. Spelled out to the
 * unrolling bound, the cycle was judged by its type alone, which loosened every `oneOf` above it — and a
 * loosened `oneOf` is dropped: `{"f": [{"f": 5}]}` passed, its `f` no list (5.3.8). A cycle there re-enters
 * its class's fold now, as in yii3; a class branch that meets the decoded item judges it against the class
 * written out.
 */
final class ClassBranchOfARawListItemParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'an item the open branch takes' => ['{"f":[{"b":2,"y":{}}]}', PayloadVerdict::Accepted],
        'an empty item' => ['{"f":[{}]}', PayloadVerdict::Accepted],
        'an item nested in itself' => ['{"f":[{"f":[{"hue":2}]}]}', PayloadVerdict::Accepted],
        'an item its class refuses' => ['{"f":[{"f":5}]}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-class-branch-of-a-raw-list-item';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAClassBranchJudgesTheDecodedItem(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'class-branch-of-a-raw-list-item');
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
                    'properties' => ['f' => ['type' => 'array', 'items' => ['anyOf' => [
                        [
                            'oneOf' => [
                                ['$ref' => $ref . 'Pebble'],
                                ['anyOf' => [['$ref' => $ref . 'Probe']], 'then' => ['properties' => ['x' => ['$ref' => $ref . 'Probe']]]],
                            ],
                            'additionalProperties' => false,
                        ],
                        ['allOf' => [
                            ['anyOf' => [['$ref' => $ref . 'Probe'], ['$ref' => $ref . 'Pebble']]],
                            ['oneOf' => [['$ref' => $ref . 'Probe']], 'properties' => new stdClass()],
                        ]],
                    ]]]],
                ],
            ]],
        ];
    }
}
