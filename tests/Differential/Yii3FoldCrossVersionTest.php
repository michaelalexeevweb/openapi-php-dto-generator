<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Differential;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * yii3 DTOs the latest release wrote, judged by this checkout's validation traits — a shared traits
 * directory regenerated while the DTOs of another document stayed as they were (5.4.0): their recursive
 * markers name no class holding the fold (`x-openapi-fold-of`), and the new trait reads them as the old one
 * did. Every payload gets the very verdict it got from the release's own traits, and this checkout's DTOs
 * accept and refuse the same payloads.
 *
 * Needs the release's sources without the network, as `CrossVersionCopyTest` does.
 */
final class Yii3FoldCrossVersionTest extends TestCase
{
    private const int CHAIN = 8;

    private string $work;

    protected function setUp(): void
    {
        $this->work = (string)realpath(sys_get_temp_dir()) . '/opdg-yii3-fold-' . bin2hex(random_bytes(6));
        mkdir($this->work);
    }

    protected function tearDown(): void
    {
        BaseCheckout::remove($this->work);
    }

    public function testTheNewTraitsJudgeTheReleasesDtosAsTheReleaseDid(): void
    {
        $repositoryRoot = dirname(__DIR__, 2);
        $base = $this->releaseExtracted($repositoryRoot);
        $baseVendor = BaseCheckout::vendorFor(repositoryRoot: $repositoryRoot, tag: $base, baseRoot: $this->work . '/base');

        // The release writes two copies; one keeps its traits, the other gets this checkout's.
        $this->generateWithTheRelease(baseVendor: $baseVendor, namespace: 'FoldRelease', target: $this->work . '/release');
        $this->generateWithTheRelease(baseVendor: $baseVendor, namespace: 'FoldMixed', target: $this->work . '/mixed');
        $this->generateHere(namespace: 'FoldMixed', target: $this->work . '/mixed-traits');
        $traits = 0;
        foreach (glob($this->work . '/mixed-traits/*.php') ?: [] as $file) {
            if (preg_match('/^trait /m', (string)file_get_contents($file)) === 1) {
                copy($file, $this->work . '/mixed/' . basename($file));
                $traits++;
            }
        }
        self::assertGreaterThan(0, $traits, 'this checkout wrote no yii3 trait');
        $this->generateHere(namespace: 'FoldHere', target: $this->work . '/here');
        self::assertStringContainsString('x-openapi-fold-of', (string)file_get_contents($this->work . '/here/Probe.php'), 'this checkout points at no fold');
        self::assertStringNotContainsString('x-openapi-fold-of', (string)file_get_contents($this->work . '/mixed/Probe.php'), 'the release pointed at a fold');
        $releaseCode = implode('', array_map(file_get_contents(...), glob($this->work . '/mixed/*.php') ?: []));
        self::assertStringContainsString("'x-openapi-recurse' => ", $releaseCode, 'the release wrote no recursive marker for the new trait to read');

        $verdicts = [];
        foreach (['release' => 'FoldRelease', 'mixed' => 'FoldMixed', 'here' => 'FoldHere'] as $directory => $namespace) {
            self::registerAutoloader(namespace: $namespace, directory: $this->work . '/' . $directory);
            foreach (self::payloads() as $case => $payload) {
                $verdicts[$directory][$case] = self::verdict(class: $namespace . '\Probe', payload: $payload);
            }
        }

        self::assertSame($verdicts['release'], $verdicts['mixed'], 'the new traits judge the release\'s DTOs otherwise');
        self::assertSame(
            array_map(static fn(string $verdict): bool => $verdict === 'valid', $verdicts['release']),
            array_map(static fn(string $verdict): bool => $verdict === 'valid', $verdicts['here']),
            'this checkout\'s DTOs accept or refuse otherwise',
        );
        self::assertContains('valid', $verdicts['release']);
        self::assertNotSame(['valid'], array_values(array_unique($verdicts['release'])), 'no payload was refused');
    }

    /**
     * The other way round: this checkout's DTOs beside the release's trait copies, which know no
     * `x-openapi-fold-of`. Read by them, a branch pointing at a fold was judged by its `type` alone — an `anyOf`
     * passed invalid bodies, a `oneOf` refused every one. A DTO that points at a fold names an entry only the
     * new trait has, so the validator refuses it outright — no body passes — and a DTO that points at none
     * judges as before.
     */
    public function testTheReleasesTraitsRefuseDtosThatPointAtAFold(): void
    {
        $repositoryRoot = dirname(__DIR__, 2);
        $base = $this->releaseExtracted($repositoryRoot);
        $baseVendor = BaseCheckout::vendorFor(repositoryRoot: $repositoryRoot, tag: $base, baseRoot: $this->work . '/base');

        $this->generateHere(namespace: 'FoldNewMixed', target: $this->work . '/new-mixed');
        $this->generateWithTheRelease(baseVendor: $baseVendor, namespace: 'FoldNewMixed', target: $this->work . '/release-traits');
        $traits = 0;
        foreach (glob($this->work . '/release-traits/*.php') ?: [] as $file) {
            if (preg_match('/^trait /m', (string)file_get_contents($file)) === 1) {
                copy($file, $this->work . '/new-mixed/' . basename($file));
                $traits++;
            }
        }
        self::assertGreaterThan(0, $traits, 'the release wrote no yii3 trait');
        self::assertStringContainsString('x-openapi-fold-of', (string)file_get_contents($this->work . '/new-mixed/Probe.php'), 'this checkout points at no fold');
        self::registerAutoloader(namespace: 'FoldNewMixed', directory: $this->work . '/new-mixed');

        // Nothing passes: a body the native rules let through reaches the class-level entry, and the validator
        // refuses the class; one they stop never gets there.
        $crashes = 0;
        foreach (self::payloads() as $case => $payload) {
            $verdict = self::verdict(class: 'FoldNewMixed\Probe', payload: $payload);
            self::assertNotSame('valid', $verdict, $case);
            if (str_starts_with($verdict, 'crash ')) {
                self::assertStringContainsString('InvalidArgumentException: Method "validateOpenApiConstraintsReadingFolds" does not exist', $verdict, $case);
                $crashes++;
            }
        }
        self::assertGreaterThan(0, $crashes, 'no body reached the class-level entry');
        // A class that points at no fold of another keeps the entry every trait has.
        self::assertSame('valid', self::verdict(class: 'FoldNewMixed\Link7', payload: ['p' => 5]));
        self::assertNotSame('valid', self::verdict(class: 'FoldNewMixed\Link7', payload: ['p' => 1]));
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

    /**
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $schemas = [
            'Probe' => ['type' => 'object', 'properties' => [
                'chain' => ['oneOf' => [$ref('Link0'), ['type' => 'string']]],
                'tree' => ['anyOf' => [$ref('Node'), ['type' => 'integer']]],
                'loose' => ['type' => 'object', 'additionalProperties' => ['oneOf' => [$ref('Link0'), ['type' => 'boolean']]]],
                // Beside an array branch the object stays the decoded array, judged by the fold the marker names.
                'raw' => ['oneOf' => [['type' => 'array', 'items' => ['type' => 'string']], $ref('Link0')]],
            ]],
            // A class that reaches itself: its markers are the release's too.
            'Node' => ['type' => 'object', 'required' => ['label'], 'properties' => [
                'label' => ['type' => 'string', 'minLength' => 2],
                'children' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Node'), ['type' => 'string']]]],
            ]],
        ];
        for ($index = 0; $index < self::CHAIN; $index++) {
            $next = $index + 1 < self::CHAIN ? $ref('Link' . ($index + 1)) : ['type' => 'integer', 'minimum' => 3];
            $schemas['Link' . $index] = ['type' => 'object', 'properties' => ['p' => ['oneOf' => [$next, ['type' => 'string']]]]];
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function payloads(): array
    {
        $chain = static function (int $levels, mixed $innermost): array {
            $value = $innermost;
            for ($level = 0; $level < $levels; $level++) {
                $value = ['p' => $value];
            }

            return $value;
        };
        $node = ['label' => 'ab', 'children' => [['label' => 'cd', 'children' => ['x', ['label' => 'ef']]]]];

        return [
            'chain end in bounds' => ['chain' => $chain(self::CHAIN, 5)],
            'chain end below its minimum' => ['chain' => $chain(self::CHAIN, 1)],
            'chain string halfway' => ['chain' => $chain(3, 'x')],
            'chain number halfway' => ['chain' => $chain(3, 7)],
            'chain a string' => ['chain' => 'x'],
            'chain a number' => ['chain' => 7],
            'tree valid' => ['tree' => $node],
            'tree short label deep' => ['tree' => ['label' => 'ab', 'children' => [['label' => 'cd', 'children' => [['label' => 'e']]]]]],
            'tree label missing deep' => ['tree' => ['label' => 'ab', 'children' => [['children' => []]]]],
            'tree an integer' => ['tree' => 4],
            'map chain in bounds' => ['loose' => ['a' => $chain(self::CHAIN, 4), 'b' => true]],
            'map chain below its minimum' => ['loose' => ['a' => $chain(self::CHAIN, 2)]],
            'map chain number halfway' => ['loose' => ['a' => $chain(4, 1.5)]],
            'map a string' => ['loose' => ['a' => 'x']],
            'raw chain in bounds' => ['raw' => $chain(self::CHAIN, 3)],
            'raw chain below its minimum' => ['raw' => $chain(self::CHAIN, 0)],
            'raw chain number halfway' => ['raw' => $chain(2, 9)],
            'raw a list' => ['raw' => ['a', 'b']],
            'raw a list of numbers' => ['raw' => [1, 2]],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function verdict(string $class, array $payload): string
    {
        try {
            $result = (new Yii3Container())->hydrateValidatedInput(class: $class, payload: $payload)->getValidationResult();
        } catch (Throwable $crash) {
            return 'crash ' . $crash::class . ': ' . str_replace(['FoldRelease', 'FoldMixed', 'FoldHere'], 'Fold', $crash->getMessage());
        }
        if ($result === null) {
            return 'no verdict';
        }

        return $result->isValid() ? 'valid' : (string)json_encode($result->getErrorMessagesIndexedByPath());
    }

    private function generateHere(string $namespace, string $target): void
    {
        mkdir($target, 0o755, true);
        ob_start();
        try {
            (new GenerateDtoCommand())->withGeneratorVersion(false)->generateFromArray(self::document(), $target, $namespace, 'yii3');
        } finally {
            ob_end_clean();
        }
    }

    /** The release's generator, in a child process: two versions of the package never share one. */
    private function generateWithTheRelease(string $baseVendor, string $namespace, string $target): void
    {
        mkdir($target, 0o755, true);
        $documentFile = $this->work . '/document.json';
        file_put_contents($documentFile, json_encode(self::document(), JSON_THROW_ON_ERROR));
        $script = $this->work . '/generate-with-release.php';
        file_put_contents($script, <<<'PHP'
            <?php
            [, $autoload, $vendor, $baseRoot, $document, $target, $namespace] = $argv;
            (require $autoload)($vendor, $baseRoot);
            ob_start();
            (new OpenapiPhpDtoGenerator\Command\GenerateDtoCommand())->generateFromArray(json_decode((string)file_get_contents($document), true), $target, $namespace, 'yii3');
            ob_end_clean();
            PHP);
        $command = [PHP_BINARY, $script, __DIR__ . '/side-autoload.php', $baseVendor, $this->work . '/base', $documentFile, $target, $namespace];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('cannot start the release\'s generator');
        }
        $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), 'the release did not generate: ' . $output);
    }

    private static function registerAutoloader(string $namespace, string $directory): void
    {
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace . '\\')) {
                $file = $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
    }
}
