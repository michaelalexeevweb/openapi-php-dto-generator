<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A chain of inline objects 40 deep, a `oneOf` beside an integer at every other level, under two properties of
 * one class. Each framework-mode class restated the whole tail below it: symfony and yii3 wrote 24 MB, laravel
 * and laravel-data 22 MB with files of 1.3 MB, and a soak document's classes no longer loaded together in 128 MB
 * (5.4.0). Each subschema several classes share is now held by one of them and pointed at from the others: the
 * output grows with the schema, and every mode still judges a body as runtime does.
 */
final class DeepInlineNestingParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const int DEPTH = 40;

    /** What the classes of the chain may weigh together, traits aside, and one of them alone. */
    private const int MAX_TOTAL_BYTES = 3 * 1024 * 1024;

    private const int MAX_FILE_BYTES = 64 * 1024;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-deep-inline-nesting';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testOutputStaysSmallAndJudgesAsRuntimeDoes(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'deep-inline-nesting');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);

        $total = 0;
        foreach (glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [] as $file) {
            $bytes = (int)filesize($file);
            $total += $bytes;
            $this->assertLessThan(self::MAX_FILE_BYTES, $bytes, basename($file) . ' is too large');
        }
        $this->assertLessThan(self::MAX_TOTAL_BYTES, $total, sprintf('%s wrote %d bytes', $mode, $total));

        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $runtimeFqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor(GenerationMode::Runtime, 'deep-inline-nesting'), mode: 'runtime');
        foreach (self::payloads() as $case => [$json, $expected]) {
            $runtime = $this->payloadOutcome(GenerationMode::Runtime, $runtimeFqcn, $json);
            $this->assertSame($expected, $runtime->verdict, 'runtime, ' . $case . ': ' . $runtime->detail);
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame($expected, $outcome->verdict, $mode . ', ' . $case . ': ' . $outcome->detail);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            if ($mode !== GenerationMode::Runtime) {
                yield $mode->value => [$mode->value];
            }
        }
    }

    /**
     * Each level an object whose `p` is an object whose `p` is a `oneOf` of the level below and an integer.
     *
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $node = ['type' => 'object', 'properties' => ['p' => ['type' => 'string', 'maxLength' => 3]]];
        for ($level = 0; $level < self::DEPTH; $level++) {
            $node = ['type' => 'object', 'properties' => ['p' => ['type' => 'object', 'properties' => ['p' => ['oneOf' => [$node, ['type' => 'integer']]]]]]];
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Deep inline nesting', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['p' => $node, 'r' => $node]]]],
        ];
    }

    /**
     * Bodies down the whole chain, and ones cut short by the integer branch: each valid, wrong at the leaf, and
     * wrong half way.
     *
     * @return array<string, array{string, PayloadVerdict}>
     */
    private static function payloads(): array
    {
        return [
            'whole chain' => [self::body(leaf: '"abc"'), PayloadVerdict::Accepted],
            'integer half way' => [self::body(leaf: '"abc"', cutAt: 20, cutWith: '7'), PayloadVerdict::Accepted],
            'leaf too long' => [self::body(leaf: '"abcd"'), PayloadVerdict::Refused],
            'string half way' => [self::body(leaf: '"abc"', cutAt: 20, cutWith: '"x"'), PayloadVerdict::Refused],
            'leaf too long, other property' => ['{"p":' . self::value(self::DEPTH, '"abc"') . ',"r":' . self::value(self::DEPTH, '"abcd"') . '}', PayloadVerdict::Refused],
        ];
    }

    private static function body(string $leaf, int $cutAt = -1, string $cutWith = ''): string
    {
        $value = self::value(depth: self::DEPTH, leaf: $leaf, cutAt: $cutAt, cutWith: $cutWith);

        return '{"p":' . $value . ',"r":' . $value . '}';
    }

    /** The value of a level `$depth` above the leaf; at `$cutAt`, the union holds `$cutWith` instead. */
    private static function value(int $depth, string $leaf, int $cutAt = -1, string $cutWith = ''): string
    {
        if ($depth === 0) {
            return '{"p":' . $leaf . '}';
        }
        $below = $depth === $cutAt ? $cutWith : self::value(depth: $depth - 1, leaf: $leaf, cutAt: $cutAt, cutWith: $cutWith);

        return '{"p":{"p":' . $below . '}}';
    }
}
