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
 * A recursive union whose members are written inline (`Tree: oneOf: [allOf: [$ref Node, {required: [x1]}], allOf:
 * [$ref Node, {not: {required: [x1]}}]]`, `Node.kids` a list of `Tree`), built from a valid body (5.4.0).
 *
 * Laravel's `fromValidated()` builds such a value as the first member whose fold accepts it. The members' classes
 * (`TreeOneOf1`, `TreeOneOf2`) are judged by no wire schema of their own, so they kept no verdicts between the walks
 * of their builds: every level asked about the whole subtree below it again, twice per member it tried — 0.24 s at
 * 10 levels, 3.8 s at 14, past 15 s at 18, for a body of 211 bytes.
 */
final class RecursiveUnionMemberBuildParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** How long one body may take: the build it replaced took past 15 seconds at 18 levels, the fixed one 0.05. */
    private const int SECONDS_PER_BODY = 2;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-recursive-union-member-build';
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
    public function testADeepValidBodyIsBuiltInTime(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'recursive-union-member-build');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $fqcn = $namespace . '\Holder';
        // Warmed up first: the classes, the framework and its caches are no part of the body's cost.
        $this->judgedWithin(mode: $generationMode, fqcn: $fqcn, json: self::body(depth: 2, leaf: '1'));

        $payloads = [
            'eighteen levels, valid' => [self::body(depth: 18, leaf: '1'), PayloadVerdict::Accepted],
            'eighteen levels, a string at the bottom' => [self::body(depth: 18, leaf: '"bad"'), PayloadVerdict::Refused],
        ];
        $verdicts = [];
        $expected = [];
        $slow = [];
        foreach ($payloads as $name => [$json, $verdict]) {
            $started = microtime(true);
            [$verdictName, $encoded] = $this->judgedWithin(mode: $generationMode, fqcn: $fqcn, json: $json);
            $seconds = microtime(true) - $started;
            if ($seconds > self::SECONDS_PER_BODY) {
                $slow[$name] = round($seconds, 2);
            }
            $verdicts[$name] = $verdictName;
            $expected[$name] = $verdict->name;
            // Built level by level as the member each level is, nothing lost on the way out.
            if ($verdictName === PayloadVerdict::Accepted->name && $encoded !== null) {
                $this->assertSame($json, $encoded, $name);
            }
        }
        $this->assertSame([], $slow, 'built too slowly (seconds)');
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
     * The verdict on one body — the wire check first where the class has one, as a controller runs it — and what the
     * Laravel modes write back, under an alarm where the process can set one.
     *
     * @return array{string, ?string}
     */
    private function judgedWithin(GenerationMode $mode, string $fqcn, string $json): array
    {
        $alarmed = function_exists('pcntl_alarm') && function_exists('pcntl_signal') && function_exists('pcntl_async_signals');
        if ($alarmed) {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function (): never {
                throw new RuntimeException('the body was still being built when the alarm rang');
            });
            pcntl_alarm(self::SECONDS_PER_BODY * 2);
        }
        try {
            $judgeWire = [$fqcn, 'validateOpenApiBody'];
            if (in_array($mode, [GenerationMode::Symfony, GenerationMode::Yii3], true) && is_callable($judgeWire) && $judgeWire($json) !== []) {
                return [PayloadVerdict::Refused->name, null];
            }
            $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);

            return [$outcome->verdict->name, in_array($mode, [GenerationMode::Laravel, GenerationMode::LaravelData], true) ? $outcome->encoded : null];
        } catch (RuntimeException $alarm) {
            return ['TimedOut: ' . $alarm->getMessage(), null];
        } finally {
            if ($alarmed) {
                pcntl_alarm(0);
                pcntl_signal(SIGALRM, SIG_DFL);
            }
        }
    }

    /**
     * `depth` levels of one kid each, every other level with `x1` (the first member) and the rest without (the
     * second), `leaf` the `v` at the bottom.
     */
    private static function body(int $depth, string $leaf): string
    {
        $node = '{"v":' . $leaf . '}';
        for ($level = 0; $level < $depth; $level++) {
            $node = $level % 2 === 0 ? '{"kids":[' . $node . ']}' : '{"x1":1,"kids":[' . $node . ']}';
        }

        return '{"t":' . $node . '}';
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
                '/api/test/holder' => ['post' => [
                    'operationId' => 'putHolder',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Holder')]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Node' => ['type' => 'object', 'properties' => [
                    'v' => ['type' => 'integer'],
                    'x1' => ['type' => 'integer'],
                    'kids' => ['type' => 'array', 'items' => $ref('Tree')],
                ]],
                'Tree' => ['oneOf' => [
                    ['allOf' => [$ref('Node'), ['required' => ['x1']]]],
                    ['allOf' => [$ref('Node'), ['not' => ['required' => ['x1']]]]],
                ]],
                'Holder' => ['type' => 'object', 'properties' => ['t' => $ref('Tree')]],
            ]],
        ];
    }
}
