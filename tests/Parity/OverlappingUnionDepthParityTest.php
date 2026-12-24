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
 * A union of overlapping members that each hold the same recursive schema below — `anyOf` of maps of itself, a
 * member behind `allOf`, one by `patternProperties`, one by a property, one through another alias. A value
 * below was walked once per member at every level: N members, depth D, N^D walks, and an invalid body of a few
 * hundred bytes held a worker for minutes in every mode — a request anyone could send (5.4.0). Each node naming
 * a stored schema is judged once per value, path and depth in one walk now, so the walk grows with the body.
 *
 * The same document with a tree alias — an inline object member that names the alias again — made a class per
 * level (`HolderT`, `HolderTK`, `HolderTKK`, …) until memory ran out, in every mode: the object met again below
 * its own class is that class.
 */
final class OverlappingUnionDepthParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** How long one hostile body may take to judge: the walk it replaced took minutes. */
    private const float SECONDS_PER_BODY = 5.0;

    /** How deep the hostile bodies nest: three overlapping members at this depth was minutes before. */
    private const int DEPTH = 40;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-overlapping-union-depth';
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
    public function testADeepBodyIsJudgedInTimeWithTheSameVerdict(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'overlapping-union-depth');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $payloads = [
            'maps, an integer at the bottom' => [self::nested(property: 'maps', leaf: '1'), PayloadVerdict::Accepted, 'Holder'],
            'maps, a string at the bottom' => [self::nested(property: 'maps', leaf: '"x"'), PayloadVerdict::Refused, 'Holder'],
            'mixed members, an integer at the bottom' => [self::nested(property: 'mixed', leaf: '1'), PayloadVerdict::Accepted, 'Holder'],
            'mixed members, a string at the bottom' => [self::nested(property: 'mixed', leaf: '"x"'), PayloadVerdict::Refused, 'Holder'],
            'a tree, an integer at the bottom' => [self::nested(property: 'tree', leaf: '1'), PayloadVerdict::Accepted, 'Grove'],
            'a tree, a string at the bottom' => [self::nested(property: 'tree', leaf: '"x"'), PayloadVerdict::Refused, 'Grove'],
            'a tree, a boolean one level down' => ['{"tree":{"k":true}}', PayloadVerdict::Refused, 'Grove'],
            'a tree at the top' => ['{"tree":7}', PayloadVerdict::Accepted, 'Grove'],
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
     * an alarm where the process can set one: the walk this replaced never came back.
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

    private static function nested(string $property, string $leaf): string
    {
        return '{"' . $property . '":' . str_repeat('{"k":', self::DEPTH) . $leaf . str_repeat('}', self::DEPTH) . '}';
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $maps = ['$ref' => '#/components/schemas/Maps'];
        $mixed = ['$ref' => '#/components/schemas/Mixed'];
        $tree = ['$ref' => '#/components/schemas/Tree'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/holder' => ['post' => [
                    'operationId' => 'putHolder',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Holder']]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
                '/api/test/grove' => ['post' => [
                    'operationId' => 'putGrove',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Grove']]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Maps' => ['anyOf' => [
                    ['type' => 'object', 'additionalProperties' => $maps, 'maxProperties' => 50],
                    ['type' => 'object', 'additionalProperties' => $maps, 'maxProperties' => 51],
                    ['type' => 'object', 'additionalProperties' => $maps, 'maxProperties' => 52],
                    ['type' => 'array', 'items' => $maps],
                    ['type' => 'integer'],
                ]],
                'Mixed' => ['anyOf' => [
                    ['type' => 'object', 'additionalProperties' => $mixed, 'maxProperties' => 50],
                    ['allOf' => [['type' => 'object', 'additionalProperties' => $mixed]], 'minProperties' => 1],
                    ['type' => 'object', 'patternProperties' => ['^k' => $mixed], 'maxProperties' => 60],
                    ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/MixedOrFlag'], 'maxProperties' => 80],
                    ['type' => 'integer'],
                ]],
                'MixedOrFlag' => ['oneOf' => [$mixed, ['type' => 'boolean']]],
                'Tree' => ['anyOf' => [
                    ['type' => 'object', 'properties' => ['k' => $tree], 'maxProperties' => 70],
                    ['type' => 'integer'],
                ]],
                'Holder' => [
                    'type' => 'object',
                    'properties' => ['maps' => $maps, 'mixed' => $mixed],
                ],
                'Grove' => [
                    'type' => 'object',
                    'properties' => ['tree' => $tree],
                ],
            ]],
        ];
    }
}
