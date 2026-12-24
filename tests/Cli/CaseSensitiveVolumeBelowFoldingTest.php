<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\Generation\OutputPaths;
use PHPUnit\Framework\TestCase;

/**
 * A case-sensitive volume mounted below a folding one (macOS): an output directory not created yet, below a
 * directory whose name has no lowercase letter, kept apart from a `--ref` directory spelled in the other case.
 * The probe flipped the case of the whole absolute path; the ancestors above the mount fold case, the volume's
 * own components had nothing to flip, so the flipped path was the same directory and `OUT/shared` was moved
 * into `out/shared`.
 */
final class CaseSensitiveVolumeBelowFoldingTest extends TestCase
{
    private string $root;

    private string $mountPoint;

    private bool $mounted = false;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->markTestSkipped('needs hdiutil to mount a case-sensitive volume');
        }
        $this->root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('cs_volume_', true);
        $this->mountPoint = $this->root . '/volume';
        mkdir($this->mountPoint, 0o755, true);
        $image = $this->root . '/volume.dmg';
        exec(sprintf('hdiutil create -quiet -size 4m -fs %s -volname ProbeCase %s 2>&1', escapeshellarg('Case-sensitive APFS'), escapeshellarg($image)), result_code: $created);
        if ($created === 0) {
            exec(sprintf('hdiutil attach -quiet -nobrowse -mountpoint %s %s 2>&1', escapeshellarg($this->mountPoint), escapeshellarg($image)), result_code: $attached);
            $this->mounted = $attached === 0;
        }
        if (!$this->mounted) {
            $this->markTestSkipped('could not mount a case-sensitive volume');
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

    public function testAnOutputDirectoryOnACaseSensitiveVolumeIsNotTheRefDirectorySpelledInTheOtherCase(): void
    {
        foreach (['W', '1'] as $name) {
            $working = $this->mountPoint . '/' . $name;
            mkdir($working);
            $refFile = $working . '/OUT/shared/Badge.php';

            $this->assertSame($refFile, OutputPaths::spelledBelowRoot(path: $refFile, roots: [$working . '/out']), $name);
        }
        $this->assertSame(
            $this->mountPoint . '/OUT/shared/Badge.php',
            OutputPaths::spelledBelowRoot(path: $this->mountPoint . '/OUT/shared/Badge.php', roots: [$this->mountPoint . '/out']),
        );
    }

    public function testAFoldingFilesystemStillReadsTheRefDirectoryInTheOtherCase(): void
    {
        $working = $this->root . '/Plain';
        mkdir($working);
        if (!file_exists($this->root . '/PLAIN')) {
            $this->markTestSkipped('the temporary directory is case-sensitive');
        }

        $this->assertSame(
            $working . '/out/shared/Badge.php',
            OutputPaths::spelledBelowRoot(path: $working . '/OUT/shared/Badge.php', roots: [$working . '/out']),
        );
    }
}
