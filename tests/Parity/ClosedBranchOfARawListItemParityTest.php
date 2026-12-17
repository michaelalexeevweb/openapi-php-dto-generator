<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A `oneOf` branch closed by `unevaluatedProperties: false` beside the reference it is built of, among the items
 * of a list Symfony mode builds nothing for. The interpreter drops an `unevaluatedProperties` beside a branch read
 * as a class, which evaluates no names; it looked for one anywhere below, and found the class three properties
 * down in the spelled-out reference. The branch lost its closing keyword and matched beside its neighbour:
 * `{"b": 1}` was refused as matching two branches (5.3.8). Only the branches applied to the object itself count.
 */
final class ClosedBranchOfARawListItemParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a key only the hoop takes' => ['{"f":[{"b":1}]}', PayloadVerdict::Accepted],
        'an empty item both take' => ['{"f":[{}]}', PayloadVerdict::Refused],
        'a key neither takes' => ['{"f":[{"a":-1}]}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-closed-branch-of-a-raw-list-item';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAClosedBranchKeepsItsUnevaluatedProperties(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'closed-branch-of-a-raw-list-item');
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
                    'properties' => ['f' => ['type' => 'array', 'items' => ['oneOf' => [
                        ['allOf' => [['$ref' => $ref . 'Probe']], 'unevaluatedProperties' => false],
                        ['$ref' => $ref . 'Hoop'],
                    ]]]],
                ],
            ]],
        ];
    }
}
