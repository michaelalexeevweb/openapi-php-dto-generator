<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * How generation time grows with the document (5.4.0). A component of N objects nested inline, `{type: object,
 * properties: {p: …}}` N deep, took laravel and laravel-data N^4: 83 seconds at depth 100, and depth 300 was
 * refused as a too-long class name only after two and a half hours, since every class folded and re-walked
 * the whole tail below it. One object of N properties took every mode N^2 to name its properties.
 *
 * Measured as a RATIO of two sizes in the same process, so a slow CI runner slows both alike; each time is
 * the best of a few runs, so a stall of the machine does not count. The absolute bounds are generous
 * backstops only.
 */
final class GenerationScalingTest extends TestCase
{
    /** How much longer twice the size may take: near-linear growth is about 2-3x, N^4 was 16x and more. */
    private const float DOUBLED_SIZE_RATIO = 5.0;

    /** How much longer refusing depth 300 may take than generating depth 100. */
    private const float REFUSAL_RATIO = 3.0;

    /** And four times the properties of one object: near-linear is about 5x, N^2 was 11x and more. */
    private const float QUADRUPLED_SIZE_RATIO = 8.0;

    /** A leaf whose `format` no Laravel rule takes for its type: the interpreter keeps it. */
    private const array UNCOVERED_LEAF = ['type' => 'boolean', 'format' => 'date-time'];

    /** How many more bytes twice the depth may write: linear is 2x, the tail restated once per class adds some. */
    private const float DOUBLED_OUTPUT_RATIO = 3.0;

    /** The bound of the output of a doubled chain of classes naming each other by `$ref` union branches. */
    private const float REFERENCED_CHAIN_RATIO = 2.5;

    /** Seconds below which a time says nothing about growth: start-up and noise. */
    private const float NOISE_FLOOR = 0.5;

    private string $root = '';

    private int $run = 0;

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-scaling-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0o755, true);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    /**
     * Twice the depth takes about twice to three times as long. Depth 300 names a class longer than a file name
     * may be: known as soon as every class is registered, it is refused then — not after the classes rendered,
     * which took laravel hours.
     */
    #[DataProvider('modes')]
    public function testInlineNestingGrowsNearLinearlyAndAnOverlongClassNameIsRefusedEarly(GenerationMode $mode): void
    {
        $half = $this->bestTime(document: self::nested(depth: 50), mode: $mode, runs: 2);
        $full = $this->bestTime(document: self::nested(depth: 100), mode: $mode, runs: 1);
        if ($full > self::DOUBLED_SIZE_RATIO * $half + self::NOISE_FLOOR) {
            $full = min($full, $this->bestTime(document: self::nested(depth: 100), mode: $mode, runs: 1));
        }

        $this->assertLessThan(60.0, $full, sprintf('%s: depth 100 took %.2fs', $mode->value, $full));
        $this->assertLessThanOrEqual(
            self::DOUBLED_SIZE_RATIO * $half + self::NOISE_FLOOR,
            $full,
            sprintf('%s: depth 50 took %.2fs, depth 100 %.2fs', $mode->value, $half, $full),
        );

        $started = hrtime(true);
        try {
            $this->generate(document: self::nested(depth: 300), mode: $mode);
            $this->fail($mode->value . ': depth 300 generated');
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString('is too long for a file name', $refusal->getMessage());
        }
        $refused = (hrtime(true) - $started) / 1e9;
        // Registering and analysing the classes is most of it: under twice depth 100 now, seven times before.
        $this->assertLessThanOrEqual(
            self::REFUSAL_RATIO * $full + self::NOISE_FLOOR,
            $refused,
            sprintf('%s: depth 100 generated in %.2fs, depth 300 refused after %.2fs', $mode->value, $full, $refused),
        );
    }

    /**
     * Four times the properties: about 5x the time now, 11x and more when every property re-read the names of
     * all the others.
     */
    #[DataProvider('modes')]
    public function testPropertiesAreNamedInTimeNearLinearInTheirCount(GenerationMode $mode): void
    {
        $quarter = $this->bestTime(document: self::wide(properties: 500), mode: $mode, runs: 2);
        $full = $this->bestTime(document: self::wide(properties: 2000), mode: $mode, runs: 1);
        if ($full > self::QUADRUPLED_SIZE_RATIO * $quarter + self::NOISE_FLOOR) {
            $full = min($full, $this->bestTime(document: self::wide(properties: 2000), mode: $mode, runs: 1));
        }

        $this->assertLessThan(60.0, $full, sprintf('%s: 2000 properties took %.2fs', $mode->value, $full));
        $this->assertLessThanOrEqual(
            self::QUADRUPLED_SIZE_RATIO * $quarter + self::NOISE_FLOOR,
            $full,
            sprintf('%s: 500 properties took %.2fs, 2000 %.2fs', $mode->value, $quarter, $full),
        );
    }

    /**
     * Twice the depth of a chain whose leaf keeps a check no rule covers, with `required` along the way: laravel
     * wrote the whole tail out again under every class above it, 7x the bytes for twice the depth and classes
     * too big to load (5.4.0). Each class now points at the fold below it. What is left above 2x is the wire
     * schema and the symfony and yii3 constraints, which restate the tail once per class.
     */
    #[DataProvider('modes')]
    public function testOutputGrowsNearLinearlyWithInlineNesting(GenerationMode $mode): void
    {
        $half = $this->outputBytes(document: self::nested(depth: 20, leaf: self::UNCOVERED_LEAF, requiredEvery: 3), mode: $mode);
        $full = $this->outputBytes(document: self::nested(depth: 40, leaf: self::UNCOVERED_LEAF, requiredEvery: 3), mode: $mode);

        $this->assertLessThanOrEqual(
            self::DOUBLED_OUTPUT_RATIO * $half,
            $full,
            sprintf('%s: depth 20 wrote %d bytes, depth 40 %d', $mode->value, $half, $full),
        );
    }

    /**
     * Twice the depth of a chain whose every level is the object branch of a `oneOf` beside a string: each class spelled
     * the union's whole tail out again, in every framework mode — 5x the bytes for twice the depth (5.4.0). The
     * branch now points at its class: symfony's "is that class", the fold of laravel, laravel-data and yii3.
     */
    #[DataProvider('modes')]
    public function testOutputGrowsNearLinearlyWithAUnionAtEveryLevel(GenerationMode $mode): void
    {
        $half = $this->outputBytes(document: self::unionChain(depth: 20), mode: $mode);
        $full = $this->outputBytes(document: self::unionChain(depth: 40), mode: $mode);

        $this->assertLessThanOrEqual(
            self::DOUBLED_OUTPUT_RATIO * $half,
            $full,
            sprintf('%s: depth 20 wrote %d bytes, depth 40 %d', $mode->value, $half, $full),
        );
    }

    /**
     * A chain of classes each naming the next by a `$ref` union branch: yii3 spelled the tail out in every
     * class, 668 KB at 20 classes and 3224 KB at 40 (5.4.0). Each class now holds its own fold once.
     */
    #[DataProvider('modes')]
    public function testOutputGrowsNearLinearlyWithAChainOfReferencedUnionBranches(GenerationMode $mode): void
    {
        $sizes = [];
        foreach ([20, 40, 80] as $length) {
            $sizes[$length] = $this->outputBytes(document: self::referencedUnionChain(length: $length), mode: $mode);
        }

        foreach ([[20, 40], [40, 80]] as [$shorter, $longer]) {
            $this->assertLessThanOrEqual(
                self::REFERENCED_CHAIN_RATIO * $sizes[$shorter],
                $sizes[$longer],
                sprintf('%s: %d classes wrote %d bytes, %d classes %d', $mode->value, $shorter, $sizes[$shorter], $longer, $sizes[$longer]),
            );
        }
    }

    /**
     * @return iterable<string, array{GenerationMode}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function unionChain(int $depth): array
    {
        $schema = ['type' => 'integer', 'minimum' => 3];
        for ($level = 0; $level < $depth; $level++) {
            $schema = ['type' => 'object', 'properties' => ['p' => ['oneOf' => [$schema, ['type' => 'string']]]]];
        }

        return self::document(['Chain' => $schema]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function referencedUnionChain(int $length): array
    {
        $schemas = [];
        for ($index = 0; $index < $length; $index++) {
            $next = $index + 1 < $length ? ['$ref' => '#/components/schemas/Link' . ($index + 1)] : ['type' => 'integer', 'minimum' => 3];
            $schemas['Link' . $index] = ['type' => 'object', 'properties' => ['p' => ['oneOf' => [$next, ['type' => 'string']]]]];
        }

        return self::document($schemas);
    }

    /**
     * @param array<string, mixed> $leaf
     * @return array<string, mixed>
     */
    private static function nested(int $depth, array $leaf = ['type' => 'integer'], int $requiredEvery = 0): array
    {
        $schema = $leaf;
        for ($level = 0; $level < $depth; $level++) {
            $schema = ['type' => 'object', 'properties' => ['p' => $schema]];
            if ($requiredEvery > 0 && $level % $requiredEvery === 0) {
                $schema['required'] = ['p'];
            }
        }

        return self::document(['Deep' => $schema]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function wide(int $properties): array
    {
        $declared = [];
        for ($index = 0; $index < $properties; $index++) {
            $declared['p' . $index] = ['type' => 'string', 'maxLength' => $index + 1];
        }

        return self::document(['Wide' => ['type' => 'object', 'properties' => $declared]]);
    }

    /**
     * @param array<string, mixed> $schemas
     * @return array<string, mixed>
     */
    private static function document(array $schemas): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Scaling', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
    }

    /**
     * @param array<string, mixed> $document
     */
    private function bestTime(array $document, GenerationMode $mode, int $runs): float
    {
        $best = INF;
        for ($attempt = 0; $attempt < $runs; $attempt++) {
            $started = hrtime(true);
            $this->generate(document: $document, mode: $mode);
            $best = min($best, (hrtime(true) - $started) / 1e9);
        }

        return $best;
    }

    /**
     * @param array<string, mixed> $document
     */
    private function outputBytes(array $document, GenerationMode $mode): int
    {
        $namespace = 'Scaling' . ++$this->run;
        $target = $this->root . '/' . $namespace;
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray($document, $target, $namespace, $mode->value);
            $bytes = 0;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS)) as $file) {
                $bytes += $file instanceof SplFileInfo ? (int)$file->getSize() : 0;
            }

            return $bytes;
        } finally {
            ob_end_clean();
            SoakHarness::deleteRecursively($target);
        }
    }

    /**
     * @param array<string, mixed> $document
     */
    private function generate(array $document, GenerationMode $mode): void
    {
        $namespace = 'Scaling' . ++$this->run;
        $target = $this->root . '/' . $namespace;
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray($document, $target, $namespace, $mode->value);
        } finally {
            ob_end_clean();
            SoakHarness::deleteRecursively($target);
        }
    }
}
