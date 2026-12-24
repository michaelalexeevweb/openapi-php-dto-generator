<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\Generation\OutputPaths;
use PHPUnit\Framework\TestCase;

/**
 * A case-sensitive volume holding one file under two names that differ in case — a hard link, a link — is not one
 * that folds case (5.4.0): judged so, a `--ref` directory was written to the other spelling's directory.
 */
final class CaseSensitiveVolumeTwoNamesTest extends TestCase
{
    private string $root;

    private string $mountPoint;

    private bool $mounted = false;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('cs_volume_', true);
        $this->mountPoint = $this->root . '/volume';
        mkdir($this->mountPoint, 0o755, true);
        if (PHP_OS_FAMILY !== 'Darwin') {
            return;
        }
        $image = $this->root . '/volume.dmg';
        exec(sprintf('hdiutil create -quiet -size 4m -fs "Case-sensitive APFS" -volname ProbeCase %s 2>&1', escapeshellarg($image)), result_code: $created);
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

    public function testTwoNamesOfOneFileAreTwoEntries(): void
    {
        mkdir($this->mountPoint . '/2024');
        mkdir($this->mountPoint . '/lane');
        if (file_exists($this->mountPoint . '/LANE')) {
            $this->markTestSkipped('the volume folds case');
        }
        symlink($this->mountPoint . '/lane', $this->mountPoint . '/LANE');
        touch($this->mountPoint . '/2024/a');
        link($this->mountPoint . '/2024/a', $this->mountPoint . '/2024/A');

        foreach (['/2024', '/lane'] as $name) {
            $anchor = $this->mountPoint . $name;
            $this->assertSame(
                $anchor . '/OUT/shared/Badge.php',
                OutputPaths::spelledBelowRoot(path: $anchor . '/OUT/shared/Badge.php', roots: [$anchor . '/out']),
                $anchor,
            );
        }
    }
}
