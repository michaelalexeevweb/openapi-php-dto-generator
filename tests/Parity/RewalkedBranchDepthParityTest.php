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
 * The walk's remembered verdicts, measured (5.4.0).
 *
 * `unevaluatedItems` / `unevaluatedProperties` ask which items and keys the applied branches evaluated, and
 * walked those branches again to learn it — at an empty path, the items of a `contains` too. Every value met
 * there shared one key, past the eight values a key keeps the remembered verdicts were judged anew, and an
 * `anyOf` of three closed lists holding `contains: $ref` of itself, or of closed objects holding maps of
 * itself, was exponential again: a body of a few hundred bytes held a worker for more than thirty seconds,
 * valid bodies grew 3.7 times per two levels. The second walk now reads the value at its own path.
 *
 * Remembering every stored node of a walk cost 85–100 MB per 1 MB of a valid body: an entry per value.
 * A node is kept only where its walk reached enough stored nodes below it now.
 */
final class RewalkedBranchDepthParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** How long one body may take to judge: the walk it replaced took more than thirty seconds. */
    private const float SECONDS_PER_BODY = 5.0;

    /** How deep the hostile bodies nest. */
    private const int DEPTH = 14;

    /**
     * The peak memory one byte of the large valid body may add while it is judged. Remembering every stored
     * node added 350–430 bytes per byte of it; 5.3.15, which remembered none, 40–95.
     */
    private const int BYTES_PER_BODY_BYTE = 200;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-rewalked-branch-depth';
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
    public function testAClosedUnionOfItselfIsJudgedInTimeWithTheSameVerdict(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'rewalked-branch-depth');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $payloads = [
            'stacks, an integer at the bottom' => [self::stacks(leaf: '9'), PayloadVerdict::Accepted, 'Crate'],
            'stacks, a string at the bottom' => [self::stacks(leaf: '"x"'), PayloadVerdict::Refused, 'Crate'],
            'stacks, one level' => ['{"stack":[1,[2]]}', PayloadVerdict::Accepted, 'Crate'],
            'stacks, no item of itself' => ['{"stack":[]}', PayloadVerdict::Refused, 'Crate'],
            'shelves, an integer at the bottom' => [self::shelves(leaf: '9'), PayloadVerdict::Accepted, 'Cabinet'],
            'shelves, a string at the bottom' => [self::shelves(leaf: '"x"'), PayloadVerdict::Refused, 'Cabinet'],
            'shelves, a key no map evaluates' => ['{"shelf":{"k1":1,"zz":{"q":1}}}', PayloadVerdict::Accepted, 'Cabinet'],
            'shelves, a closed key refused' => ['{"shelf":{"k1":1,"k2":2,"k3":3,"k4":4,"k5":5,"k6":6,"k7":7,"k8":8,"k9":9,"z":"x"}}', PayloadVerdict::Refused, 'Cabinet'],
        ];
        $verdicts = [];
        $expected = [];
        $slow = [];
        foreach ($payloads as $name => [$json, $verdict, $class]) {
            $started = microtime(true);
            [$verdictName, $detail] = $this->judgedWithin(mode: $generationMode, fqcn: $namespace . '\\' . $class, json: $json);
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

    #[DataProvider('modes')]
    public function testALargeValidBodyCostsNoEntryPerValue(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'rewalked-branch-memory');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $fqcn = $namespace . '\Ledger';
        // Warmed up first: the classes, the framework and its caches are no part of the body's cost.
        $this->assertSame(PayloadVerdict::Accepted, $this->payloadOutcome($generationMode, $fqcn, '{"note":[[1,"b",null],{"a":true}]}')->verdict);

        $json = (string)json_encode(['note' => self::document(depth: 14)]);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $outcome = $this->payloadOutcome($generationMode, $fqcn, $json);
        $added = memory_get_peak_usage() - $before;

        $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $outcome->detail);
        $this->assertLessThan(
            self::BYTES_PER_BODY_BYTE * strlen($json),
            $added,
            sprintf('a %d KB body added %.1f MB while it was judged', intdiv(strlen($json), 1024), $added / 1048576),
        );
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

    /** Eight integers and a list of the same, `DEPTH` levels down. */
    private static function stacks(string $leaf): string
    {
        return '{"stack":' . str_repeat('[1,2,3,4,5,6,7,8,', self::DEPTH) . $leaf . str_repeat(']', self::DEPTH) . '}';
    }

    /** Eight small maps and a map of the same, `DEPTH` levels down. */
    private static function shelves(string $leaf): string
    {
        $level = '';
        for ($key = 1; $key <= 8; $key++) {
            $level .= '"k' . $key . '":{"k9":' . $key . '},';
        }

        return '{"shelf":' . str_repeat('{' . $level . '"k9":', self::DEPTH) . $leaf . str_repeat('}', self::DEPTH) . '}';
    }

    /**
     * Lists of lists of small integers, about 220 KB at depth 14: a stored node for every few bytes.
     *
     * @return list<mixed>
     */
    private static function document(int $depth): array
    {
        if ($depth === 0) {
            return [1, 2, 3, 4];
        }
        $below = self::document(depth: $depth - 1);

        return [$below, $below, 5];
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $stack = ['$ref' => '#/components/schemas/Stack'];
        $shelf = ['$ref' => '#/components/schemas/Shelf'];
        $note = ['$ref' => '#/components/schemas/Note'];
        $body = static fn(string $name): array => [
            'required' => true,
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $name]]],
        ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/crate' => ['post' => ['operationId' => 'putCrate', 'requestBody' => $body('Crate'), 'responses' => ['204' => ['description' => 'stored']]]],
                '/api/test/cabinet' => ['post' => ['operationId' => 'putCabinet', 'requestBody' => $body('Cabinet'), 'responses' => ['204' => ['description' => 'stored']]]],
                '/api/test/ledger' => ['post' => ['operationId' => 'putLedger', 'requestBody' => $body('Ledger'), 'responses' => ['204' => ['description' => 'stored']]]],
            ],
            'components' => ['schemas' => [
                // `unevaluatedItems` reads the `contains` of an applied `allOf` member again.
                'Stack' => ['anyOf' => [
                    ['type' => 'array', 'allOf' => [['contains' => $stack]], 'unevaluatedItems' => false, 'maxItems' => 100],
                    ['type' => 'array', 'allOf' => [['contains' => $stack]], 'unevaluatedItems' => false, 'maxItems' => 101],
                    ['type' => 'array', 'allOf' => [['contains' => $stack]], 'unevaluatedItems' => false, 'maxItems' => 102],
                    ['type' => 'integer'],
                ]],
                // `unevaluatedProperties` beside a union of maps.
                'Shelf' => ['anyOf' => [
                    [
                        'type' => 'object',
                        'anyOf' => [['patternProperties' => ['^k' => $shelf]], ['patternProperties' => ['^.' => $shelf], 'maxProperties' => 9]],
                        'unevaluatedProperties' => false,
                    ],
                    [
                        'type' => 'object',
                        'anyOf' => [['patternProperties' => ['^k' => $shelf]], ['patternProperties' => ['^.' => $shelf], 'maxProperties' => 8]],
                        'unevaluatedProperties' => false,
                        'maxProperties' => 7,
                    ],
                    ['type' => 'integer'],
                ]],
                'Note' => ['anyOf' => [
                    ['type' => 'object', 'additionalProperties' => $note],
                    ['type' => 'array', 'items' => $note],
                    ['type' => 'string'],
                    ['type' => 'number'],
                    ['type' => 'boolean'],
                    ['type' => 'null'],
                ]],
                'Crate' => ['type' => 'object', 'properties' => ['stack' => $stack]],
                'Cabinet' => ['type' => 'object', 'properties' => ['shelf' => $shelf]],
                'Ledger' => ['type' => 'object', 'properties' => ['note' => $note]],
            ]],
        ];
    }
}
