<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\Generation\OutputPaths;
use PHPUnit\Framework\TestCase;

/**
 * A case-insensitive volume mounted on its own (macOS), the output directory not created yet below a directory
 * with no lettered name of its own on that volume: the volume root, `2024`, a link onto the volume. The probe
 * found no name of the volume's to flip and judged it case-sensitive, so `OUT/shared` — the same directory as
 * `out/shared` there — was kept apart, and the first run died on "Cannot move generated output".
 */
final class FoldingVolumeAnchorWithoutLetterTest extends TestCase
{
    private string $root;

    private string $mountPoint;

    private bool $mounted = false;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->markTestSkipped('needs hdiutil to mount a case-insensitive volume');
        }
        $this->root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('ci_volume_', true);
        $this->mountPoint = $this->root . '/volume';
        mkdir($this->mountPoint, 0o755, true);
        $image = $this->root . '/volume.dmg';
        exec(sprintf('hdiutil create -quiet -size 4m -fs APFS -volname ProbeFold %s 2>&1', escapeshellarg($image)), result_code: $created);
        if ($created === 0) {
            exec(sprintf('hdiutil attach -quiet -nobrowse -mountpoint %s %s 2>&1', escapeshellarg($this->mountPoint), escapeshellarg($image)), result_code: $attached);
            $this->mounted = $attached === 0;
        }
        if (!$this->mounted) {
            $this->markTestSkipped('could not mount a case-insensitive volume');
        }
    }

    protected function tearDown(): void
    {
        if ($this->mounted) {
            exec(sprintf('hdiutil detach -quiet -force %s 2>&1', escapeshellarg($this->mountPoint)));
        }
        if (is_dir($this->root)) {
            exec(sprintf('rm -rf %s', escapeshellarg($this->root)));
        }
    }

    public function testTheRefDirectorySpelledInTheOtherCaseIsTheOutputDirectory(): void
    {
        mkdir($this->mountPoint . '/Specs');
        mkdir($this->mountPoint . '/2024');
        mkdir($this->mountPoint . '/Lane');
        symlink($this->mountPoint . '/Lane', $this->root . '/7');
        if (!file_exists($this->mountPoint . '/SPECS')) {
            $this->markTestSkipped('the mounted volume is case-sensitive');
        }

        foreach ([$this->mountPoint, $this->mountPoint . '/2024', $this->root . '/7'] as $anchor) {
            $this->assertSame(
                $anchor . '/out/shared/Badge.php',
                OutputPaths::spelledBelowRoot(path: $anchor . '/OUT/shared/Badge.php', roots: [$anchor . '/out']),
                $anchor,
            );
        }
        $this->assertSame(
            $this->mountPoint . '/2024/OUX/shared/Badge.php',
            OutputPaths::spelledBelowRoot(path: $this->mountPoint . '/2024/OUX/shared/Badge.php', roots: [$this->mountPoint . '/2024/out']),
        );
    }
}
