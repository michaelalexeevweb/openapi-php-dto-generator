<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A union of classes inside a recursion, handed a JSON array one level down. Laravel's folds of a class
 * named no `type` — the rules assert `array` for the property, and Laravel's `array` takes a list — so a
 * list passed every class of the union, `required` and `properties` saying nothing of an array, and
 * `fromValidated()` built the first of them out of it: `Gem::__construct(): Argument #1 ($cut) must be of
 * type string, null given` for a payload runtime accepts (5.3.8).
 */
final class ListForARecursiveUnionOfClassesParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a list where the nested union asks for an object' => ['{"f":{"z":{"f":[{"cut":[]}]}}}', PayloadVerdict::Accepted],
        'the class the union names first' => ['{"f":{"cut":"oval"}}', PayloadVerdict::Accepted],
        'nested twice' => ['{"f":{"z":{"f":{"z":{"f":{"cut":"oval"}}}}}}', PayloadVerdict::Accepted],
        'a list at the top' => ['{"f":[{"cut":"oval"}]}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-list-for-a-recursive-union';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAListInsideARecursiveUnionOfClassesBuildsNoClass(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'list-for-a-recursive-union');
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
     * The modes that build a union of classes by the member the value matches. symfony builds the class
     * whose name sorts first whatever the payload, and yii3 reads a JSON array for an object as a map keyed
     * `0..n-1` (README.support-matrix: "an object only a member whose class name does not sort first…", "a
     * JSON array for a `type: object` property").
     *
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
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
                'Gem' => [
                    'type' => 'object',
                    'required' => ['cut'],
                    'properties' => ['cut' => ['type' => 'string'], 'carat' => ['type' => ['integer', 'null']]],
                    'additionalProperties' => false,
                ],
                'Pebble' => ['type' => 'object', 'properties' => ['cut' => ['type' => 'integer']]],
                'Probe' => [
                    'type' => 'object',
                    'properties' => ['f' => ['anyOf' => [
                        ['anyOf' => [
                            ['$ref' => $ref . 'Gem'],
                            ['type' => 'object', 'properties' => ['z' => ['$ref' => $ref . 'Probe']]],
                        ]],
                        ['$ref' => $ref . 'Pebble'],
                    ]]],
                ],
            ]],
        ];
    }
}
