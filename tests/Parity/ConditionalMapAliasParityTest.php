<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A recursive alias whose object member keeps its map under `if` / `then` — `Twig: {anyOf: [{type: object, if:
 * {maxProperties: 9}, then: {additionalProperties: $ref Twig}}, {type: integer}]}` (5.4.0). The member became a
 * class with no properties: runtime and the Laravel modes judged the body and wrote `{"twig": {}}` back, every
 * key dropped; symfony and yii3 judged the empty class and took `{"k": "x"}`. A conditional that names no
 * property leaves the object the map it is.
 */
final class ConditionalMapAliasParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'two levels' => ['{"twig":{"k":{"k":1}}}', PayloadVerdict::Accepted],
        'one level' => ['{"twig":{"k":1}}', PayloadVerdict::Accepted],
        'an integer' => ['{"twig":5}', PayloadVerdict::Accepted],
        'a string below' => ['{"twig":{"k":"x"}}', PayloadVerdict::Refused],
        'a string two levels down' => ['{"twig":{"k":{"k":"x"}}}', PayloadVerdict::Refused],
        'past the condition, a string' => ['{"twig":{"a":1,"b":2,"c":3,"d":4,"e":5,"f":6,"g":7,"h":8,"i":9,"j":"x"}}', PayloadVerdict::Accepted],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-conditional-map-alias';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheMapUnderThenIsJudgedAndKept(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'conditional-map-alias');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        $lost = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Branch', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
            if ($outcome->verdict !== PayloadVerdict::Accepted) {
                continue;
            }
            // What the mode writes back, or what the built DTO holds: the keys sent, all of them (a JSON
            // object below may be held as `stdClass`, so the two are compared as JSON).
            $held = match (true) {
                $outcome->encoded !== null => $outcome->encoded,
                is_object($outcome->dto) && method_exists($outcome->dto, 'getTwig') => json_encode(['twig' => $outcome->dto->getTwig()], JSON_THROW_ON_ERROR),
                default => null,
            };
            if ($held !== null && $held !== json_encode(json_decode($json), JSON_THROW_ON_ERROR)) {
                $lost[$name] = $held;
            }
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
        $this->assertSame([], $lost, 'keys lost');

        // yii3 hands no DTO back to the parity run: the hydrator builds it here.
        if ($generationMode === GenerationMode::Yii3) {
            $built = (new Yii3Container())->hydrateValidatedInput(class: $namespace . '\Branch', payload: ['twig' => ['k' => ['k' => 1]]]);
            $this->assertSame(['k' => ['k' => 1]], $built->getTwig());
        }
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
        $twig = ['$ref' => '#/components/schemas/Twig'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/branch' => ['post' => [
                    'operationId' => 'putBranch',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Branch']]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Twig' => ['anyOf' => [
                    ['type' => 'object', 'if' => ['maxProperties' => 9], 'then' => ['additionalProperties' => $twig]],
                    ['type' => 'integer'],
                ]],
                'Branch' => ['type' => 'object', 'properties' => ['twig' => $twig]],
            ]],
        ];
    }
}
