<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A value alias that holds itself in several branches — a union of maps and lists of itself, no class written
 * for it. Every mode inlined it again down each branch to a fixed depth: two branches wrote a 4.6 MB laravel
 * class, three exhausted memory in every mode, and a value past the unrolled levels was judged by nothing
 * (5.4.0). The alias is inlined once per path now and pointed at past that, so the class grows with the
 * branches, not with their power, and a value at any depth is judged.
 */
final class RecursiveValueAliasParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** What the holder class may weigh for a handful of branches — the old unrolling passed it many times over. */
    private const int HOLDER_BYTES_CEILING = 40_000;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-recursive-value-alias';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnAliasHoldingItselfInSeveralBranchesIsWrittenOnceAndJudgedAtAnyDepth(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'recursive-value-alias');
        $this->generate(spec: self::spec(mapBranches: 2), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $holderBytes = filesize($this->outputDirectory . '/' . $namespace . '/Nest.php');
        $this->assertIsInt($holderBytes);
        $this->assertLessThan(self::HOLDER_BYTES_CEILING, $holderBytes);

        $payloads = [
            'an empty map' => ['{"tree":{}}', PayloadVerdict::Accepted],
            'maps and lists mixed' => ['{"tree":{"a":{},"b":[],"c":[{}],"d":{"e":{"f":1}}}}', PayloadVerdict::Accepted],
            'an integer deep in maps' => [self::nested(leaf: '1', depth: 14, asList: false), PayloadVerdict::Accepted],
            'a string deep in maps' => [self::nested(leaf: '"x"', depth: 14, asList: false), PayloadVerdict::Refused],
            'an integer deep in lists' => [self::nested(leaf: '1', depth: 14, asList: true), PayloadVerdict::Accepted],
            'a string deep in lists' => [self::nested(leaf: '"x"', depth: 14, asList: true), PayloadVerdict::Refused],
            'a boolean one level down' => ['{"tree":{"a":true}}', PayloadVerdict::Refused],
            'a string at the top' => ['{"tree":"x"}', PayloadVerdict::Refused],
        ];
        $verdicts = [];
        $expected = [];
        foreach ($payloads as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Nest', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
    }

    /**
     * Five map branches: the holder grows by the branches it lists, as the document does.
     */
    #[DataProvider('modes')]
    public function testMoreBranchesAddToTheClassLinearly(string $mode): void
    {
        $sizes = [];
        foreach ([2, 5] as $mapBranches) {
            $namespace = $this->namespaceFor(GenerationMode::from($mode), 'recursive-value-alias-' . $mapBranches);
            $this->generate(spec: self::spec(mapBranches: $mapBranches), namespace: $namespace, mode: $mode);
            $bytes = filesize($this->outputDirectory . '/' . $namespace . '/Nest.php');
            $this->assertIsInt($bytes);
            $sizes[$mapBranches] = $bytes;
        }
        $this->assertLessThan(self::HOLDER_BYTES_CEILING, $sizes[5], print_r($sizes, true));
        $this->assertLessThan(3 * $sizes[2], $sizes[5], print_r($sizes, true));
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

    private static function nested(string $leaf, int $depth, bool $asList): string
    {
        $json = $leaf;
        for ($level = 0; $level < $depth; $level++) {
            $json = $asList ? '[' . $json . ']' : '{"k":' . $json . '}';
        }

        return '{"tree":' . $json . '}';
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(int $mapBranches): array
    {
        $self = ['$ref' => '#/components/schemas/Branchy'];
        $branches = [];
        for ($index = 0; $index < $mapBranches; $index++) {
            $branches[] = ['type' => 'object', 'additionalProperties' => $self, 'maxProperties' => 50 + $index];
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/nest' => ['post' => [
                'operationId' => 'putNest',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Nest']]]],
                'responses' => ['204' => ['description' => 'stored']],
            ]]],
            'components' => ['schemas' => [
                'Branchy' => ['anyOf' => [...$branches, ['type' => 'array', 'items' => $self], ['type' => 'integer']]],
                'Nest' => [
                    'type' => 'object',
                    'properties' => ['tree' => $self],
                ],
            ]],
        ];
    }
}
