<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A recursive union whose member reaches the other one composition level deeper, measured (5.4.0).
 *
 * `Tree: anyOf: [Node, Special]`, `Special: allOf: [Node, {…}]`, `Node.kids` a map of `Tree`: `Special` reaches the
 * subtree below one level deeper than `Node` does, so every level of the body asked about each subtree at a new depth
 * of schema nesting. The walk's remembered verdicts were kept by depth, and judged each subtree anew at every one of
 * them: depth × width, a 126 KB body held a worker for 5–13 seconds. A verdict is kept without its depth now.
 *
 * A valid body under a recursive union of two classes that both hold its keys cost the runtime deserializer the same:
 * which of the two to build was asked of each class's wire schema at every level, and each asking walked the subtree
 * below anew — 8 seconds for 126 KB. Laravel's `fromValidated()` asked each member's fold the same way: 4–12 seconds.
 *
 * And the modes refused a different depth: the reference to a class's wire schema cost the runtime walk and the
 * Laravel modes a level of nesting the class validation of symfony and yii3 never counted, and a body 62 levels deep
 * was refused there and accepted here.
 */
final class CompositionDepthParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** How long one body may take to judge: the walk it replaced took 5–13 seconds, the fixed one under half a second. */
    private const float SECONDS_PER_BODY = 2.5;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-composition-depth';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAMemberOneCompositionLevelDeeperIsJudgedInTime(string $mode): void
    {
        $generationMode = $this->generated(mode: $mode, spec: self::spec(special: ['allOf' => [self::ref('Node'), ['type' => 'object', 'properties' => ['tag' => ['type' => 'string']]]]]));
        $fqcn = $this->namespaceFor($generationMode, 'composition-depth') . '\Holder';

        $payloads = [
            'forty levels, a string at the bottom' => [self::body(depth: 40, width: 8000, leaf: '"bad"'), PayloadVerdict::Refused],
            'forty levels, an integer at the bottom' => [self::body(depth: 40, width: 8000, leaf: '1'), PayloadVerdict::Accepted],
        ];
        $this->assertJudgedInTime(mode: $generationMode, fqcn: $fqcn, payloads: $payloads);
    }

    #[DataProvider('modes')]
    public function testAValidBodyUnderAUnionOfTwoClassesIsJudgedInTime(string $mode): void
    {
        $generationMode = $this->generated(mode: $mode, spec: self::spec(special: [
            'type' => 'object',
            'properties' => ['v' => ['type' => 'integer'], 'tag' => ['type' => 'string'], 'kids' => ['type' => 'object', 'additionalProperties' => self::ref('Tree')]],
        ]));
        $fqcn = $this->namespaceFor($generationMode, 'composition-depth') . '\Holder';

        $payloads = [
            'forty levels, valid' => [self::body(depth: 40, width: 8000, leaf: '1'), PayloadVerdict::Accepted],
            'forty levels, a string at the bottom' => [self::body(depth: 40, width: 8000, leaf: '"bad"'), PayloadVerdict::Refused],
        ];
        $this->assertJudgedInTime(mode: $generationMode, fqcn: $fqcn, payloads: $payloads);
    }

    #[DataProvider('modes')]
    public function testEveryModeRefusesTheSameDepth(string $mode): void
    {
        $generationMode = $this->generated(mode: $mode, spec: self::spec(special: ['allOf' => [self::ref('Node'), ['type' => 'object', 'properties' => ['tag' => ['type' => 'string']]]]]));
        $fqcn = $this->namespaceFor($generationMode, 'composition-depth') . '\Holder';

        $verdicts = [];
        foreach ([30, 62, 83, 84, 100] as $depth) {
            $verdicts[$depth] = $this->judgedWithin(mode: $generationMode, fqcn: $fqcn, json: self::body(depth: $depth, width: 3, leaf: '1'))[0];
        }

        // Three levels of schema nesting a level of the body, `Node` read in place: 83 fit in the 256 levels a walk
        // allows, 84 do not.
        $this->assertSame([
            30 => PayloadVerdict::Accepted->name,
            62 => PayloadVerdict::Accepted->name,
            83 => PayloadVerdict::Accepted->name,
            84 => PayloadVerdict::Refused->name,
            100 => PayloadVerdict::Refused->name,
        ], $verdicts);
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
     * @param array<string, mixed> $spec
     */
    private function generated(string $mode, array $spec): GenerationMode
    {
        $generationMode = GenerationMode::from($mode);
        $this->generate(spec: $spec, namespace: $this->namespaceFor($generationMode, 'composition-depth'), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        return $generationMode;
    }

    /**
     * @param array<string, array{string, PayloadVerdict}> $payloads
     */
    private function assertJudgedInTime(GenerationMode $mode, string $fqcn, array $payloads): void
    {
        // Warmed up first: the classes, the framework and its caches are no part of the body's cost.
        $this->judgedWithin(mode: $mode, fqcn: $fqcn, json: self::body(depth: 2, width: 2, leaf: '1'));
        $verdicts = [];
        $expected = [];
        $slow = [];
        foreach ($payloads as $name => [$json, $verdict]) {
            $started = microtime(true);
            [$verdictName, $detail] = $this->judgedWithin(mode: $mode, fqcn: $fqcn, json: $json);
            $seconds = microtime(true) - $started;
            if ($seconds > self::SECONDS_PER_BODY) {
                $slow[$name] = round($seconds, 2);
            }
            $verdicts[$name] = $verdictName . ($detail === '' ? '' : ': ' . substr($detail, 0, 300));
            $expected[$name] = $verdict->name;
        }
        $this->assertSame([], $slow, 'judged too slowly (seconds)');
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
    }

    /**
     * The verdict on one body — the wire check first where the class has one, as a controller runs it — under
     * an alarm where the process can set one.
     *
     * @return array{string, string}
     */
    private function judgedWithin(GenerationMode $mode, string $fqcn, string $json): array
    {
        $alarmed = function_exists('pcntl_alarm') && function_exists('pcntl_signal') && function_exists('pcntl_async_signals');
        if ($alarmed) {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function (): never {
                throw new RuntimeException('the body was still being judged when the alarm rang');
            });
            pcntl_alarm((int)ceil(self::SECONDS_PER_BODY * 2));
        }
        try {
            $judgeWire = [$fqcn, 'validateOpenApiBody'];
            if (in_array($mode, [GenerationMode::Symfony, GenerationMode::Yii3], true) && is_callable($judgeWire)) {
                $wireErrors = $judgeWire($json);
                if ($wireErrors !== []) {
                    return [PayloadVerdict::Refused->name, (string)json_encode($wireErrors)];
                }
            }
            $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);

            return [$outcome->verdict->name, $outcome->verdict === PayloadVerdict::Accepted ? '' : $outcome->detail];
        } catch (RuntimeException $alarm) {
            return ['TimedOut', $alarm->getMessage()];
        } finally {
            if ($alarmed) {
                pcntl_alarm(0);
                pcntl_signal(SIGALRM, SIG_DFL);
            }
        }
    }

    /**
     * `depth` levels of one kid `a`, then `width` kids at the bottom, the last holding `leaf`.
     */
    private static function body(int $depth, int $width, string $leaf): string
    {
        $kids = [];
        for ($index = 0; $index < $width; $index++) {
            $kids[] = '"k' . $index . '":{"v":' . ($index === $width - 1 ? $leaf : '1') . '}';
        }
        $tree = '{"kids":{' . implode(',', $kids) . '}}';
        for ($level = 0; $level < $depth; $level++) {
            $tree = '{"kids":{"a":' . $tree . '}}';
        }

        return '{"t":' . $tree . '}';
    }

    /**
     * @return array<string, string>
     */
    private static function ref(string $name): array
    {
        return ['$ref' => '#/components/schemas/' . $name];
    }

    /**
     * @param array<string, mixed> $special
     * @return array<string, mixed>
     */
    private static function spec(array $special): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/holder' => ['post' => [
                    'operationId' => 'putHolder',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => self::ref('Holder')]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Node' => ['type' => 'object', 'properties' => ['v' => ['type' => 'integer'], 'kids' => ['type' => 'object', 'additionalProperties' => self::ref('Tree')]]],
                'Special' => $special,
                'Tree' => ['anyOf' => [self::ref('Node'), self::ref('Special')]],
                'Holder' => ['type' => 'object', 'properties' => ['t' => self::ref('Tree')]],
            ]],
        ];
    }
}
