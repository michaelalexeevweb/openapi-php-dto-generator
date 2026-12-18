<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A union naming a class below a value no class is built of, under a keyword no rule of 5.3.12 followed:
 * `{type: object, unevaluatedProperties: {oneOf: [$ref Pebble, {type: string}]}}` and `{type: array,
 * unevaluatedItems: {oneOf: [$ref Hoop, {type: integer}]}}`, `Hoop` a class that reaches itself — as a property
 * and as a list item.
 *
 * Symfony types such a property `array<string, mixed>` or `array<mixed>` and builds nothing below it, so the
 * branch "is a Pebble" meets the decoded array. Up to 5.3.12 only a type spelled `array` counted as holding the
 * decoded value, and none of the walks that attach the class's schema followed `unevaluatedProperties` /
 * `unevaluatedItems`: the branch stayed bare, and `{"f": {"k": {"size": 1}}}` was refused as matching no `oneOf`
 * branch — or, in an `anyOf` and under a `not`, was accepted whatever it held. What a position holds is read off the whole PHP type now (`HeldType`), one walk follows every keyword
 * that holds a schema (`SymfonyRawBranches`), and the branch carries its class written out (5.3.12).
 */
final class ClassBranchBelowUnevaluatedParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a pebble under a key' => ['Tray', '{"f":{"k":{"size":1}}}', PayloadVerdict::Accepted],
        'a string under a key' => ['Tray', '{"f":{"k":"s"}}', PayloadVerdict::Accepted],
        'a pebble of the wrong size under a key' => ['Tray', '{"f":{"k":{"size":"s"}}}', PayloadVerdict::Refused],
        'a pebble without its size under a key' => ['Tray', '{"f":{"k":{}}}', PayloadVerdict::Refused],
        'a number under a key' => ['Tray', '{"f":{"k":1}}', PayloadVerdict::Refused],
        'an item with a pebble under a key' => ['TrayList', '{"f":[{"k":{"size":1}}]}', PayloadVerdict::Accepted],
        'an item with a pebble of the wrong size' => ['TrayList', '{"f":[{"k":{"size":"s"}}]}', PayloadVerdict::Refused],
        'a hoop in a list' => ['Rack', '{"f":[{"a":1,"z":null}]}', PayloadVerdict::Accepted],
        'a hoop holding a hoop in a list' => ['Rack', '{"f":[{"z":{"a":2}}, 3]}', PayloadVerdict::Accepted],
        'a hoop below zero in a list' => ['Rack', '{"f":[{"a":-1}]}', PayloadVerdict::Refused],
        'a string in a list' => ['Rack', '{"f":["s"]}', PayloadVerdict::Refused],
        'a hoop in a list of lists' => ['RackList', '{"f":[[{"a":1}]]}', PayloadVerdict::Accepted],
        'a hoop below zero in a list of lists' => ['RackList', '{"f":[[{"z":{"a":-1}}]]}', PayloadVerdict::Refused],
        // An `anyOf` took any decoded object for the bare class, and a `not` around the union never met one: the
        // same branch, accepting what it must refuse.
        'a hoop for any of a hoop and a string' => ['Crate', '{"f":[{"a":1}, "s"]}', PayloadVerdict::Accepted],
        'a hoop below zero for any of a hoop and a string' => ['Crate', '{"f":[{"a":-1}]}', PayloadVerdict::Refused],
        'a number where a pebble is refused' => ['Lid', '{"f":{"k":1}}', PayloadVerdict::Accepted],
        'no pebble where a pebble is refused' => ['Lid', '{"f":{"k":{"size":"s"}}}', PayloadVerdict::Accepted],
        'a pebble where a pebble is refused' => ['Lid', '{"f":{"k":{"size":1}}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-class-branch-below-unevaluated';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheBranchJudgesTheDecodedValue(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'class-branch-below-unevaluated');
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
        $map = [
            'type' => 'object',
            'unevaluatedProperties' => ['oneOf' => [['$ref' => '#/components/schemas/Pebble'], ['type' => 'string']]],
        ];

        $list = [
            'type' => 'array',
            'unevaluatedItems' => ['oneOf' => [['$ref' => '#/components/schemas/Hoop'], ['type' => 'integer']]],
        ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Pebble' => ['type' => 'object', 'required' => ['size'], 'properties' => ['size' => ['type' => 'integer']]],
                'Hoop' => [
                    'type' => 'object',
                    'properties' => [
                        'a' => ['type' => 'integer', 'minimum' => 0],
                        'z' => ['anyOf' => [['$ref' => '#/components/schemas/Hoop'], ['type' => 'null']]],
                    ],
                ],
                'Tray' => ['type' => 'object', 'properties' => ['f' => $map]],
                'TrayList' => ['type' => 'object', 'properties' => ['f' => ['type' => 'array', 'items' => $map]]],
                'Rack' => ['type' => 'object', 'properties' => ['f' => $list]],
                'RackList' => ['type' => 'object', 'properties' => ['f' => ['type' => 'array', 'items' => $list]]],
                'Crate' => ['type' => 'object', 'properties' => ['f' => [
                    'type' => 'array',
                    'unevaluatedItems' => ['anyOf' => [['$ref' => '#/components/schemas/Hoop'], ['type' => 'string']]],
                ]]],
                'Lid' => ['type' => 'object', 'properties' => ['f' => [
                    'type' => 'object',
                    'unevaluatedProperties' => ['not' => ['oneOf' => [['$ref' => '#/components/schemas/Pebble'], ['type' => 'string']]]],
                ]]],
            ]],
        ];
    }
}
