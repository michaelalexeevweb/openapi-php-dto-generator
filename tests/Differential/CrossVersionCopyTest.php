<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Differential;

use PHPUnit\Framework\TestCase;

/**
 * The fast half of the release differential (`make differential`, README.md beside this file): runtime
 * DTOs and runtime services copied with `--runtime-services-directory` by the latest release and by this
 * checkout, mixed both ways and upgraded in place, on the demo corpus. Every difference must be one
 * `allowed.php` explains as intended.
 *
 * Needs the release's sources without the network: the git tag in this clone, or the package's dist zip
 * in the composer cache. A shallow clone with neither skips.
 */
final class CrossVersionCopyTest extends TestCase
{
    private const string SPEC = __DIR__ . '/../../OpenApiExamples/example-3.0.yaml';

    private string $work;

    protected function setUp(): void
    {
        $this->work = (string)realpath(sys_get_temp_dir()) . '/opdg-cross-version-' . bin2hex(random_bytes(6));
        mkdir($this->work);
    }

    protected function tearDown(): void
    {
        BaseCheckout::remove($this->work);
    }

    public function testCopiesOfTheLatestReleaseAndOfThisCheckoutWorkTogether(): void
    {
        $repositoryRoot = dirname(__DIR__, 2);
        $base = getenv('BASE') ?: BaseCheckout::latestTag($repositoryRoot);
        if (!is_string($base) || $base === '') {
            self::markTestSkipped('no release tag in this clone (shallow?); `make differential BASE=<tag>` runs it');
        }
        $tagged = trim((string)shell_exec('git -C ' . escapeshellarg($repositoryRoot) . ' tag --list ' . escapeshellarg($base))) === $base;
        if (!$tagged && BaseCheckout::cachedDist($base) === null) {
            self::markTestSkipped(sprintf('release %s: neither a git tag here nor a dist zip in the composer cache', $base));
        }

        BaseCheckout::extract(repositoryRoot: $repositoryRoot, tag: $base, target: $this->work . '/base');
        $copies = new CrossVersionCopies(
            repositoryRoot: $repositoryRoot,
            baseRoot: $this->work . '/base',
            baseVendor: BaseCheckout::vendorFor(repositoryRoot: $repositoryRoot, tag: $base, baseRoot: $this->work . '/base'),
            workDirectory: $this->work . '/cross',
        );
        $records = $copies->compare(spec: (string)realpath(self::SPEC), label: 'example-3.0');

        $runs = glob($this->work . '/cross/example-3.0/*.txt') ?: [];
        self::assertCount(5, $runs, 'base-on-base, base-on-candidate, candidate-on-candidate, candidate-on-base, upgraded');
        foreach ($runs as $run) {
            $output = (string)file_get_contents($run);
            self::assertStringContainsString("ASKED\t[]\n", $output, basename($run) . ': the copies reached into this package');
            self::assertStringEndsWith("@process\texit 0\n", $output, basename($run) . ': the copies did not load or run');
            self::assertGreaterThan(1000, substr_count($output, "\n"), basename($run) . ': too few payloads ran');
        }

        $allowed = AllowList::fromFile(__DIR__ . '/allowed.php');
        ['explained' => $explained, 'unexplained' => $unexplained] = $allowed->classify($records);
        self::assertSame([], array_slice($unexplained, 0, 5), sprintf('%d differences no entry of allowed.php explains', count($unexplained)));
        $bugs = array_filter(
            array: $explained,
            callback: static fn(int $count, string $id): bool => $count > 0 && in_array($id, $allowed->knownBugs(), true),
            mode: ARRAY_FILTER_USE_BOTH,
        );
        self::assertSame([], $bugs, 'a known bug of allowed.php still shows');
    }
}
