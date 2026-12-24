<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Differential;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadVerdict;
use OpenapiPhpDtoGenerator\Tests\Parity\RunsPayloadsThroughModes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * symfony, laravel and laravel-data DTOs of this checkout beside the latest release's validation traits — a
 * traits directory another document's run left behind (5.4.0). The release's trait knows no
 * `x-openapi-fold-of`: read by it, a branch pointing at another class's fold was judged by its `type` alone,
 * silently. A DTO that points at a fold of another class demands `openApiFoldsReadable()`, a method only the new
 * trait has — symfony's class-level `Callback` constraint, the first line of Laravel's `withValidator()` — so a
 * stale trait fails every body loudly, as yii3's class-level entry does (`Yii3FoldCrossVersionTest`).
 *
 * Needs the release's sources without the network, as `CrossVersionCopyTest` does.
 */
final class FrameworkFoldCrossVersionTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** Deep enough for the head of the chain to point at the folds of a class below it. */
    private const int CHAIN = 12;

    private string $work;

    protected function setUp(): void
    {
        $this->work = (string)realpath(sys_get_temp_dir()) . '/opdg-framework-fold-' . bin2hex(random_bytes(6));
        mkdir($this->work);
        $this->outputDirectory = $this->work;
    }

    protected function tearDown(): void
    {
        BaseCheckout::remove($this->work);
    }

    #[DataProvider('modes')]
    public function testTheReleasesTraitsRefuseDtosThatPointAtAFoldLoudly(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $repositoryRoot = dirname(__DIR__, 2);
        $base = $this->releaseExtracted($repositoryRoot);
        $baseVendor = BaseCheckout::vendorFor(repositoryRoot: $repositoryRoot, tag: $base, baseRoot: $this->work . '/base');

        $namespace = 'Stale' . $generationMode->tag();
        $here = 'Fresh' . $generationMode->tag();
        $this->generateHere(namespace: $here, target: $this->work . '/here', mode: $mode);
        $this->generateHere(namespace: $namespace, target: $this->work . '/mixed', mode: $mode);
        $this->generateWithTheRelease(baseVendor: $baseVendor, namespace: $namespace, target: $this->work . '/release-traits', mode: $mode);
        $traits = 0;
        foreach (glob($this->work . '/release-traits/*.php') ?: [] as $file) {
            if (preg_match('/^trait /m', (string)file_get_contents($file)) === 1) {
                copy($file, $this->work . '/mixed/' . basename($file));
                $traits++;
            }
        }
        self::assertGreaterThan(0, $traits, 'the release wrote no trait');
        $probe = (string)file_get_contents($this->work . '/mixed/Probe.php');
        self::assertMatchesRegularExpression('/\'x-openapi-fold-of\' => \'' . $namespace . '\\\\\\\ProbeP+\'/', $probe, 'the probe points at no fold of another class');
        self::assertStringContainsString('openApiFoldsReadable', $probe, 'the probe demands no fold-reading trait');
        self::assertStringNotContainsString('openApiFoldsReadable', (string)file_get_contents($this->work . '/mixed/Plain.php'));

        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $this->registerGeneratedAutoloader(namespace: $here, target: $this->work . '/here');
        $this->registerGeneratedAutoloader(namespace: $namespace, target: $this->work . '/mixed');
        $missing = $generationMode === GenerationMode::Symfony
            ? 'openApiFoldsReadable'
            : 'Call to undefined method ' . $namespace . '\Probe::openApiFoldsReadable()';
        $crashes = 0;
        foreach (self::payloads() as $case => [$json, $expected]) {
            // This checkout's own traits judge the body as the schema says.
            $fresh = $this->payloadOutcome($generationMode, $here . '\Probe', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            self::assertSame($expected, $fresh->verdict, $case . ': ' . $fresh->detail);
            // The release's pass no body: those the native rules let through stop at the missing method.
            $stale = $this->payloadOutcome($generationMode, $namespace . '\Probe', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            self::assertNotSame(PayloadVerdict::Accepted, $stale->verdict, $case);
            if ($stale->verdict === PayloadVerdict::Crashed) {
                self::assertStringContainsString($missing, (string)$stale->throwable?->getMessage(), $case);
                $crashes++;
            }
        }
        self::assertGreaterThan(0, $crashes, 'no body reached the guard');
        // A class that points at no fold of another judges with the release's traits as before.
        self::assertSame(PayloadVerdict::Accepted, $this->payloadOutcome($generationMode, $namespace . '\Plain', '{"p":5}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict);
        self::assertSame(PayloadVerdict::Refused, $this->payloadOutcome($generationMode, $namespace . '\Plain', '{"p":1}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([GenerationMode::Symfony, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /**
     * A chain of inline objects with a `oneOf` at every other level, at the head of a probe; and a plain class
     * with one small union.
     *
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        $node = ['type' => 'object', 'properties' => ['p' => ['type' => 'string', 'maxLength' => 3]]];
        for ($level = 0; $level < self::CHAIN; $level++) {
            $node = ['type' => 'object', 'properties' => ['p' => ['type' => 'object', 'properties' => ['p' => ['oneOf' => [$node, ['type' => 'integer']]]]]]];
        }
        $schemas = [
            'Plain' => ['type' => 'object', 'properties' => ['p' => ['oneOf' => [['type' => 'integer', 'minimum' => 3], ['type' => 'boolean']]]]],
            'Probe' => ['type' => 'object', 'properties' => ['p' => $node]],
        ];
        $paths = [];
        foreach (array_keys($schemas) as $name) {
            $paths['/api/test/' . strtolower($name)] = ['post' => [
                'operationId' => 'post' . $name,
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $name]]]],
                'responses' => ['204' => ['description' => 'Taken']],
            ]];
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => $paths,
            'components' => ['schemas' => $schemas],
        ];
    }

    /**
     * @return array<string, array{string, PayloadVerdict}>
     */
    private static function payloads(): array
    {
        $chain = static function (int $depth, string $leaf) use (&$chain): string {
            return $depth === 0 ? '{"p":' . $leaf . '}' : '{"p":{"p":' . $chain($depth - 1, $leaf) . '}}';
        };

        return [
            'the whole chain' => ['{"p":' . $chain(self::CHAIN, '"abc"') . '}', PayloadVerdict::Accepted],
            'the chain ends too long' => ['{"p":' . $chain(self::CHAIN, '"abcd"') . '}', PayloadVerdict::Refused],
            'a number at the first union' => ['{"p":{"p":{"p":7}}}', PayloadVerdict::Accepted],
            'a string at the first union' => ['{"p":{"p":{"p":"x"}}}', PayloadVerdict::Refused],
            // Seven levels down, at the third union.
            'a number deep down' => ['{"p":{"p":' . $chain(2, '7') . '}}', PayloadVerdict::Accepted],
            'a string deep down' => ['{"p":{"p":' . $chain(2, '"x"') . '}}', PayloadVerdict::Refused],
        ];
    }

    private function generateHere(string $namespace, string $target, string $mode): void
    {
        mkdir($target, 0o755, true);
        ob_start();
        try {
            (new GenerateDtoCommand())->withGeneratorVersion(false)->generateFromArray(self::document(), $target, $namespace, $mode);
        } finally {
            ob_end_clean();
        }
    }

    /** The release's generator, in a child process: two versions of the package never share one. */
    private function generateWithTheRelease(string $baseVendor, string $namespace, string $target, string $mode): void
    {
        mkdir($target, 0o755, true);
        $documentFile = $this->work . '/document.json';
        file_put_contents($documentFile, json_encode(self::document(), JSON_THROW_ON_ERROR));
        $script = $this->work . '/generate-with-release.php';
        file_put_contents($script, <<<'PHP'
            <?php
            [, $autoload, $vendor, $baseRoot, $document, $target, $namespace, $mode] = $argv;
            (require $autoload)($vendor, $baseRoot);
            ob_start();
            (new OpenapiPhpDtoGenerator\Command\GenerateDtoCommand())->generateFromArray(json_decode((string)file_get_contents($document), true), $target, $namespace, $mode);
            ob_end_clean();
            PHP);
        $command = [PHP_BINARY, $script, __DIR__ . '/side-autoload.php', $baseVendor, $this->work . '/base', $documentFile, $target, $namespace, $mode];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('cannot start the release\'s generator');
        }
        $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), 'the release did not generate: ' . $output);
    }

    /** The release's sources in `base/`, or the test skipped when this clone has neither its tag nor its dist. */
    private function releaseExtracted(string $repositoryRoot): string
    {
        $base = getenv('BASE') ?: BaseCheckout::latestTag($repositoryRoot);
        if (!is_string($base) || $base === '') {
            self::markTestSkipped('no release tag in this clone (shallow?)');
        }
        $tagged = trim((string)shell_exec('git -C ' . escapeshellarg($repositoryRoot) . ' tag --list ' . escapeshellarg($base))) === $base;
        if (!$tagged && BaseCheckout::cachedDist($base) === null) {
            self::markTestSkipped(sprintf('release %s: neither a git tag here nor a dist zip in the composer cache', $base));
        }
        BaseCheckout::extract(repositoryRoot: $repositoryRoot, tag: $base, target: $this->work . '/base');

        return $base;
    }
}
