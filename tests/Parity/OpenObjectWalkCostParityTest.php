<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The Laravel modes' walks that put each JSON object of the body back (request) and write each empty container
 * by the wire schema (response) cost as much as the body, not as the branches of a union to the power of its
 * depth (5.4.0). A union of maps of itself that differ only in a keyword the walks do not read (`maxProperties`)
 * walked a valid body of 68 bytes, ten levels deep, in seconds — each branch walked the whole value, and so did
 * each branch of the union below it, eight unions down: N^7. Such a definition leaves every container as sent
 * and is no longer walked (`OPENAPI_AS_SENT_DEFINITIONS`); branches alike in what the walks read are walked once;
 * and what branches that differ wrote at a place is kept for the walk, so the union below is walked once a place.
 *
 * Runtime is the oracle: each valid body goes back exactly as sent, in time, and an invalid one is refused.
 */
final class OpenObjectWalkCostParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** How long one body may take: the walks this replaced took seconds at ten levels and minutes at twenty. */
    private const float SECONDS_PER_BODY = 5.0;

    /** How deep the bodies nest. */
    private const int DEPTH = 40;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-open-object-walk-cost';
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
    public function testADeepBodyIsWalkedInTimeAndWrittenBackAsSent(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'open-object-walk-cost');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $wide = '{"snarl":{' . implode(',', array_map(
            callback: static fn(int $index): string => '"k' . $index . '":{"k":{"k":{}}}',
            array: range(1, 200),
        )) . '}}';
        $valid = [
            'maps alike, an empty object at the bottom' => self::nested(property: 'knot', leaf: '{}'),
            'maps alike, an integer at the bottom' => self::nested(property: 'knot', leaf: '1'),
            'maps alike, lists between' => '{"knot":' . str_repeat('{"k":[', 20) . '{}' . str_repeat(']}', 20) . '}',
            'maps that differ, an empty object at the bottom' => self::nested(property: 'snarl', leaf: '{}'),
            'maps that differ, wide' => $wide,
        ];
        $invalid = [
            'maps alike, a string at the bottom' => self::nested(property: 'knot', leaf: '"x"'),
            'maps that differ, a string at the bottom' => self::nested(property: 'snarl', leaf: '"x"'),
        ];
        $outcomes = [];
        $slow = [];
        foreach ([...$valid, ...$invalid] as $name => $json) {
            $started = microtime(true);
            $outcomes[$name] = $this->outcomeWithin(mode: $generationMode, fqcn: $namespace . '\Coil', json: $json);
            $seconds = microtime(true) - $started;
            if ($seconds > self::SECONDS_PER_BODY) {
                $slow[$name] = round($seconds, 2);
            }
        }

        $this->assertSame([], $slow, 'walked too slowly (seconds)');
        $this->assertSame(
            [...$valid, ...array_map(static fn(): string => PayloadVerdict::Refused->name, $invalid)],
            $outcomes,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /**
     * What the body is written back as, or its verdict when it is refused — under an alarm where the process
     * can set one: the walk this replaced did not come back for minutes.
     */
    private function outcomeWithin(GenerationMode $mode, string $fqcn, string $json): string
    {
        $alarmed = function_exists('pcntl_alarm') && function_exists('pcntl_signal') && function_exists('pcntl_async_signals');
        if ($alarmed) {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function (): never {
                throw new RuntimeException('the body was still being walked when the alarm rang');
            });
            pcntl_alarm((int)ceil(self::SECONDS_PER_BODY * 2));
        }
        try {
            $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            if ($outcome->verdict !== PayloadVerdict::Accepted) {
                return $outcome->verdict->name;
            }
            if ($outcome->encoded !== null) {
                return $outcome->encoded;
            }
            $this->assertInstanceOf(GeneratedDtoInterface::class, $outcome->dto);

            return (new DtoNormalizer())->toJson($outcome->dto);
        } catch (RuntimeException $alarm) {
            return 'TimedOut: ' . $alarm->getMessage();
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
     * `Knot`: five maps of itself alike but for `maxProperties`, a list of itself, an integer. `Snarl`: five maps of
     * itself that each name a pattern of their own — the walks read those, so each branch is walked.
     *
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $knot = ['$ref' => '#/components/schemas/Knot'];
        $snarl = ['$ref' => '#/components/schemas/Snarl'];
        $knotMaps = [];
        $snarlMaps = [];
        foreach (range(1, 5) as $index) {
            $knotMaps[] = ['type' => 'object', 'additionalProperties' => $knot, 'maxProperties' => 300 + $index];
            $snarlMaps[] = ['type' => 'object', 'additionalProperties' => $snarl, 'patternProperties' => ['^shade' . $index . '$' => ['type' => 'integer']]];
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Knot' => ['anyOf' => [...$knotMaps, ['type' => 'array', 'items' => $knot], ['type' => 'integer']]],
                'Snarl' => ['anyOf' => [...$snarlMaps, ['type' => 'array', 'items' => $snarl], ['type' => 'integer']]],
                'Coil' => ['type' => 'object', 'properties' => ['knot' => $knot, 'snarl' => $snarl]],
            ]],
        ];
    }
}
