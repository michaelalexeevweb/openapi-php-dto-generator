<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Service\DtoClassMetadata;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Service\DtoScalarCasting;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use OpenapiPhpDtoGenerator\Tests\Runtime\LongRunning\LongRunningScenario;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * A long-running PHP server — FrankenPHP worker mode, RoadRunner, Swoole — serves every request from
 * the same process, so whatever one request leaves in static state, the next one sees.
 *
 * One process here serves 1500 requests, interleaved at random but reproducibly, through the runtime
 * services and through the real Symfony serializer and validator (and Laravel's validator), with the
 * services built ONCE the way a worker's container keeps them. Every outcome must equal what a FRESH
 * process makes of the same request — computed in a subprocess per request. And the process must not
 * grow: the static caches stop at their first-pass size, memory stays in a narrow band.
 */
final class LongRunningProcessTest extends TestCase
{
    private const int REQUESTS = 1500;
    private const int SEED = 20261205;
    private const int PARALLEL_REFERENCES = 8;
    /** What 1500 requests may add to the heap once the caches are warm: nothing that grows with them. */
    private const int MEMORY_BAND_BYTES = 128 * 1024;

    private const array SERVICES_WITH_STATIC_CACHES = [
        DtoClassMetadata::class,
        DtoScalarCasting::class,
        DtoNormalizer::class,
        DtoValidator::class,
        DtoServiceSupport::class,
    ];

    private static string $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/opg-long-running-' . bin2hex(random_bytes(6));
        LongRunningScenario::generate(self::$root);
        LongRunningScenario::registerAutoloader(self::$root);
    }

    public static function tearDownAfterClass(): void
    {
        self::remove(self::$root);
    }

    public function testAWorkerServesEveryRequestAsAFreshProcessWouldAndDoesNotGrow(): void
    {
        $keys = LongRunningScenario::requestKeys();
        $references = $this->freshProcessReferences($keys);
        $services = LongRunningScenario::services();

        // Warm-up: every request once, in order. After it, every cache has seen every class and pattern.
        foreach ($keys as $key) {
            $this->assertSame($references[$key], LongRunningScenario::outcome($key, $services), $key . ' (warm-up)');
        }
        $cacheSizes = self::staticCacheSizes();
        gc_collect_cycles();
        $baseline = memory_get_usage();

        mt_srand(self::SEED);
        $mismatches = [];
        for ($i = 0; $i < self::REQUESTS; $i++) {
            $key = $keys[mt_rand(0, count($keys) - 1)];
            $outcome = LongRunningScenario::outcome($key, $services);
            if ($outcome !== $references[$key]) {
                $mismatches[] = sprintf('#%d %s: %s', $i, $key, json_encode($outcome));
            }
            if (str_starts_with($key, 'laravel:')) {
                $this->assertSame([], self::raisedLaravelFlags(), sprintf('#%d %s left a flag up', $i, $key));
            }
        }

        $this->assertSame([], $mismatches, 'a worker answered differently from a fresh process');
        $this->assertSame($cacheSizes, self::staticCacheSizes(), 'a static cache grew with traffic');
        gc_collect_cycles();
        $this->assertLessThan(
            expected: self::MEMORY_BAND_BYTES,
            actual: memory_get_usage() - $baseline,
            message: sprintf('%d requests grew the heap', self::REQUESTS),
        );
    }

    /**
     * The scenario covers what the worker must keep apart: both verdicts, `{}` and `[]`, `null` and absence.
     */
    public function testTheReferencesCoverBothVerdictsAndEveryMode(): void
    {
        $verdicts = [];
        foreach (['runtime:orderFull', 'runtime:orderBadIdAndColour', 'symfony:orderFull', 'symfony:orderBadIdAndColour', 'laravel:orderFull', 'laravel:orderBadIdAndColour'] as $key) {
            $verdicts[$key] = LongRunningScenario::outcome($key, LongRunningScenario::services())['verdict'];
        }

        $this->assertSame(
            expected: [
                'runtime:orderFull' => 'built',
                'runtime:orderBadIdAndColour' => 'refused',
                'symfony:orderFull' => 'built',
                'symfony:orderBadIdAndColour' => 'refused',
                'laravel:orderFull' => 'built',
                'laravel:orderBadIdAndColour' => 'refused',
            ],
            actual: $verdicts,
        );

        $services = LongRunningScenario::services();
        $emptyObject = LongRunningScenario::outcome('runtime:orderShapeEmptyObject', $services);
        $emptyList = LongRunningScenario::outcome('runtime:orderShapeEmptyList', $services);
        $this->assertStringContainsString('"shape":{}', (string)($emptyObject['toJson'] ?? ''));
        $this->assertStringContainsString('"shape":[]', (string)($emptyList['toJson'] ?? ''));

        $nullNote = LongRunningScenario::outcome('runtime:orderNullNote', $services);
        $noNote = LongRunningScenario::outcome('runtime:orderMinimal', $services);
        $this->assertTrue(($nullNote['state'] ?? [])['isNoteProvided'] ?? null);
        $this->assertFalse(($noNote['state'] ?? [])['isNoteProvided'] ?? null);
    }

    /**
     * One subprocess per request, a few at a time.
     *
     * @param list<string> $keys
     * @return array<string, array<string, mixed>>
     */
    private function freshProcessReferences(array $keys): array
    {
        $script = __DIR__ . '/LongRunning/fresh-request.php';
        $references = [];
        foreach (array_chunk($keys, self::PARALLEL_REFERENCES) as $batch) {
            $running = [];
            foreach ($batch as $key) {
                $process = proc_open(
                    command: [PHP_BINARY, '-d', 'memory_limit=512M', $script, self::$root, $key],
                    descriptor_spec: [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    pipes: $pipes,
                );
                if (!is_resource($process)) {
                    throw new RuntimeException('Cannot start ' . $script);
                }
                $running[$key] = [$process, $pipes];
            }
            foreach ($running as $key => [$process, $pipes]) {
                $stdout = (string)stream_get_contents($pipes[1]);
                $stderr = (string)stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                $this->assertSame(0, $exitCode, $key . ': ' . $stderr . $stdout);
                $this->assertSame('', $stderr, $key . ' wrote to stderr');
                $decoded = json_decode($stdout, true);
                $this->assertIsArray($decoded, $key . ': ' . $stdout);
                $references[$key] = $decoded;
            }
        }

        return $references;
    }

    /**
     * Entries per static cache of the runtime services.
     *
     * @return array<string, int>
     */
    private static function staticCacheSizes(): array
    {
        $sizes = [];
        foreach (self::SERVICES_WITH_STATIC_CACHES as $class) {
            foreach ((new ReflectionClass($class))->getStaticProperties() as $name => $value) {
                $sizes[$class . '::$' . $name] = is_array($value) ? count($value, COUNT_RECURSIVE) : 1;
            }
        }

        return $sizes;
    }

    /**
     * The one static a generated DTO holds (Laravel mode, `openApiJsonShapesKnown`) must be down between
     * requests.
     *
     * @return list<string>
     */
    private static function raisedLaravelFlags(): array
    {
        $raised = [];
        foreach (get_declared_classes() as $class) {
            if (!str_starts_with($class, LongRunningScenario::NAMESPACES['laravel'] . '\\')) {
                continue;
            }
            foreach ((new ReflectionClass($class))->getStaticProperties() as $name => $value) {
                // The verdicts of a walk (5.4.0) are at rest when no walk or build runs, none is kept, no work counted, no
                // depth reached and no subtree accepted.
                if ($value !== false && !($name === 'openApiWalkVerdicts' && $value === [0, [], 0, 0, 0, []])) {
                    $raised[] = $class . '::$' . $name;
                }
            }
        }

        return $raised;
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            @rmdir($path);

            return;
        }
        @unlink($path);
    }
}
