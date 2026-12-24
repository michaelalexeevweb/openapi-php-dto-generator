<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A class whose own `if` / `then` / `else`, `not` or `dependentRequired` names a key it declares no property for
 * (5.4.0). symfony and yii3 build the declared properties only, and their check read the built object: `then:
 * {required: [tone]}` on a class without `tone` refused every body, `tone` sent or not, an `if` on an undeclared
 * key never held, and `not: {required: [secret]}` passed a body that sent `secret`. Both now keep such a key, for
 * the check alone — it is not written back.
 */
final class ConditionReadsUndeclaredKeyParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'if holds, then met' => ['{"gate":{"mode":1,"tone":"red"}}', PayloadVerdict::Accepted],
        'if holds, then broken' => ['{"gate":{"mode":1,"tone":"blue"}}', PayloadVerdict::Refused],
        'if fails, else met' => ['{"gate":{"mode":2,"tone":"blue"}}', PayloadVerdict::Accepted],
        'if fails, else broken' => ['{"gate":{"mode":2,"tone":"red"}}', PayloadVerdict::Refused],
        'required by both, missing' => ['{"gate":{"mode":1}}', PayloadVerdict::Refused],
        'not, the forbidden key absent' => ['{"guard":{"size":1}}', PayloadVerdict::Accepted],
        'not, the forbidden key sent' => ['{"guard":{"size":1,"secret":"x"}}', PayloadVerdict::Refused],
        'dependentRequired, both sent' => ['{"pair":{"left":1,"right":2}}', PayloadVerdict::Accepted],
        'dependentRequired, the dependent missing' => ['{"pair":{"left":1}}', PayloadVerdict::Refused],
        'dependentRequired, nothing sent' => ['{"pair":{}}', PayloadVerdict::Accepted],
        // A condition counting every key is left unseen: shown the trigger alone, `minProperties: 3` refused this.
        'counting condition, enough keys' => ['{"tally":{"mark":1,"a":1,"b":1}}', PayloadVerdict::Accepted],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-condition-reads-undeclared';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheConditionSeesTheKeyTheBodySent(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'condition-reads-undeclared');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Holder', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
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
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/holder' => ['post' => [
                    'operationId' => 'putHolder',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Holder']]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Holder' => [
                    'type' => 'object',
                    'properties' => [
                        'gate' => [
                            'type' => 'object',
                            'if' => ['properties' => ['mode' => ['const' => 1]], 'required' => ['mode']],
                            'then' => ['type' => 'object', 'properties' => ['tone' => ['enum' => ['red', 'crimson']]], 'required' => ['tone']],
                            'else' => ['type' => 'object', 'properties' => ['tone' => ['enum' => ['blue', 'azure']]], 'required' => ['tone']],
                        ],
                        'guard' => [
                            'type' => 'object',
                            'properties' => ['size' => ['type' => 'integer']],
                            'not' => ['required' => ['secret']],
                        ],
                        'pair' => [
                            'type' => 'object',
                            'dependentRequired' => ['left' => ['right']],
                        ],
                        'tally' => [
                            'type' => 'object',
                            'dependentSchemas' => ['mark' => ['minProperties' => 3]],
                        ],
                    ],
                ],
            ]],
        ];
    }
}
