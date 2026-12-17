<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A request body whose property is that body again, named through an `allOf`: `f: {allOf: [{$ref: Probe}]}`.
 *
 * yii3 names a request body nested in another place by a twin without `#[FromBody]`, as the hydrator applies
 * a class's data attribute wherever it builds one. A reference inside an `allOf` was taken for a class extending
 * the body and kept naming it, wherever the `allOf` stood; here it types `f` the body itself. Building `f` re-read
 * the whole request, which held `f` again, and the hydrator recursed until the process died (5.3.8). Only the
 * `allOf` of a component or of a media type's schema extends the body now.
 */
final class RequestBodyNestedInItselfThroughAllOfParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'an empty body below' => ['{"f":{}}', PayloadVerdict::Accepted],
        'a key nothing declares below' => ['{"f":{"y":null,"z":{}}}', PayloadVerdict::Accepted],
        'nested twice' => ['{"f":{"f":{"z":{}}}}', PayloadVerdict::Accepted],
        'a number where the nested body asks for an object' => ['{"f":{"f":5}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-request-body-nested-in-itself';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testABodyNestedInItselfIsBuiltFromItsOwnValue(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'request-body-nested-in-itself');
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
            'paths' => ['/api/test/probe' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => $ref . 'Probe']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'properties' => ['f' => ['allOf' => [['$ref' => $ref . 'Probe']], 'properties' => ['z' => ['$ref' => $ref . 'Probe']]]],
                ],
            ]],
        ];
    }
}
