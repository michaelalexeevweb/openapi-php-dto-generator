<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use ErrorException;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A property named as a static the generated class keeps for its walk (`openApiScalarsFromStrings`), its PHP
 * property renamed (5.4.0). laravel-data's write-back read what each map property holds by the WIRE name, which
 * named that static: "Undefined property" and "Accessing static property … as non static" on every write. Any
 * PHP warning or notice fails the test.
 */
final class StaticNamedPropertyWriteParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string BODY = '{"openApiScalarsFromStrings":{},"openApiJsonShapesKnown":{"a":1}}';

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-static-named-property';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheMapsAreWrittenWithoutAWarning(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'static-named-property');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Tally', self::BODY);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $outcome->detail);
        $this->assertSame(self::BODY, $outcome->encoded);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        yield 'laravel' => ['laravel'];
        yield 'laravel-data' => ['laravel-data'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/tally' => ['post' => [
                    'operationId' => 'putTally',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Tally']]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Tally' => [
                    'type' => 'object',
                    'properties' => ['openApiScalarsFromStrings' => $map, 'openApiJsonShapesKnown' => $map],
                ],
            ]],
        ];
    }
}
