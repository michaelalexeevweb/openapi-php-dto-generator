<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A `oneOf` of values beside an `anyOf` of classes — `Pen: {oneOf: [{type: array}], anyOf: [$ref Hen]}` (night
 * soak, seed 20261224070). The interface is written from the `oneOf`, which names no class, so `Pen` is a class;
 * the members were read from both keywords, and `Hen implements Pen` was a fatal error when `Hen` loaded in
 * runtime, laravel and laravel-data (5.3.15 too). Both now read the one keyword.
 */
final class UnionInterfaceKeywordParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'the member class alone' => ['{"hen":{"t":"brown"}}', PayloadVerdict::Accepted],
        'the member class without its required key' => ['{"hen":{}}', PayloadVerdict::Refused],
        'nothing' => ['{}', PayloadVerdict::Accepted],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-union-interface-keyword';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheMemberLoadsAndIsJudged(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'union-interface-keyword');
        // Every generated file is loaded here: `Hen implements Pen` with `Pen` a class stopped the process.
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $this->assertFalse(interface_exists($namespace . '\Pen', false), 'Pen is a class');
        $this->assertNotContains($namespace . '\Pen', class_implements($namespace . '\Hen') ?: []);

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Coop', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name;
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, $verdicts);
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
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/coop' => ['post' => [
                    'operationId' => 'putCoop',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Coop')]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Hen' => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string']]],
                'Pen' => ['oneOf' => [['type' => 'array']], 'anyOf' => [$ref('Hen')]],
                'Coop' => ['type' => 'object', 'properties' => ['hen' => $ref('Hen'), 'pen' => $ref('Pen')]],
            ]],
        ];
    }
}
