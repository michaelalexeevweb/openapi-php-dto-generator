<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A `--ref` directory below the output directory, named through a symlink or in another case on a filesystem
 * that folds case, is that directory still: its files go with the output directory's new contents. They were
 * staged beside it, carried away with its old contents, and the run stopped at "Cannot move generated output".
 */
final class RefDirectorySpelledApartTest extends TestCase
{
    private string $root;

    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('ref_spelled_', true);
        mkdir($this->root . '/specs', 0o755, true);
        $workingDirectory = getcwd();
        $this->assertIsString($workingDirectory);
        $this->workingDirectory = $workingDirectory;
        chdir($this->root);
        file_put_contents(filename: 'specs/shared.json', data: json_encode(value: ['openapi' => '3.1.0', 'components' => ['schemas' => [
            'Badge' => ['type' => 'object', 'properties' => ['color' => ['type' => 'string']]],
        ]]], flags: JSON_THROW_ON_ERROR));
        file_put_contents(filename: 'specs/api.json', data: json_encode(value: ['openapi' => '3.1.0', 'components' => ['schemas' => [
            'Widget' => ['type' => 'object', 'properties' => ['badge' => ['$ref' => 'shared.json#/components/schemas/Badge']]],
        ]]], flags: JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        if (is_link($this->root . '/linked')) {
            unlink($this->root . '/linked');
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testARefDirectoryReachedThroughASymlink(): void
    {
        mkdir('out');
        symlink($this->root . '/out', 'linked');

        $tester = $this->generate(refDirectory: 'linked/shared');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertGenerated();
    }

    public function testARefDirectorySpelledInAnotherCase(): void
    {
        mkdir('out');
        if (!is_dir('OUT')) {
            $this->markTestSkipped('The filesystem tells case apart: OUT is another directory there.');
        }

        $tester = $this->generate(refDirectory: 'OUT/shared');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertGenerated();
    }

    /**
     * A first run: the output directory does not exist yet, so its spelling could not be compared by inode.
     */
    public function testARefDirectorySpelledInAnotherCaseOnAFirstRun(): void
    {
        if (!is_dir(strtoupper($this->root . '/specs'))) {
            $this->markTestSkipped('The filesystem tells case apart: OUT is another directory there.');
        }

        $tester = $this->generate(refDirectory: 'OUT/shared');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertGenerated();
    }

    /**
     * The output directory, not created yet, named through a symlinked parent; the `--ref` directory by the real path.
     */
    public function testAFirstRunThroughASymlinkedParent(): void
    {
        mkdir('real');
        symlink($this->root . '/real', 'linked');

        $tester = $this->generate(refDirectory: 'real/out/shared', directory: 'linked/out');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertGenerated(directory: 'real/out');
    }

    private function generate(string $refDirectory, string $directory = 'out'): CommandTester
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => 'specs/api.json',
            '--directory' => $directory,
            '--namespace' => 'Acme\Dto',
            '--ref' => ['specs/shared.json=' . $refDirectory . '=Acme\Dto\Shared'],
        ]);

        return $tester;
    }

    private function assertGenerated(string $directory = 'out'): void
    {
        $this->assertContains('Widget.php', (array)scandir($directory));
        $this->assertContains('shared', (array)scandir($directory));
        $this->assertContains('Badge.php', (array)scandir($directory . '/shared'));
        $this->assertSame([], glob($directory . '/shared/.openapi-*') ?: [], 'no staged file left behind');
        $this->assertSame([], glob($directory . '/.openapi-*') ?: [], 'no staging or backup directory left behind');
    }
}
