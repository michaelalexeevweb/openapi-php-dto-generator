<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Docs;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SimpleXMLElement;
use SplFileInfo;

/**
 * CI runs `phpunit.xml`'s testsuites as separate jobs, one suite each. A test file that no suite lists
 * would then run nowhere in CI, and one that two suites list would run twice: the suites must
 * PARTITION `tests/`. A plain `vendor/bin/phpunit` runs every suite, so it still runs everything once.
 */
final class PhpunitSuitesPartitionTest extends TestCase
{
    public function testEveryTestFileBelongsToExactlyOneSuite(): void
    {
        $root = dirname(__DIR__, 2);
        $config = simplexml_load_file($root . '/phpunit.xml');
        self::assertInstanceOf(SimpleXMLElement::class, $config);

        $owners = [];
        foreach ($config->testsuites->testsuite as $suite) {
            $name = (string)$suite['name'];
            $excluded = [];
            foreach ($suite->exclude as $exclude) {
                $excluded[] = (string)realpath($root . '/' . (string)$exclude);
            }
            foreach ($suite->directory as $directory) {
                foreach ($this->testFilesUnder($root . '/' . (string)$directory) as $file) {
                    if (!in_array($file, $excluded, true)) {
                        $owners[$file][] = $name;
                    }
                }
            }
            foreach ($suite->file as $file) {
                $owners[(string)realpath($root . '/' . (string)$file)][] = $name;
            }
        }

        $problems = [];
        foreach ($this->testFilesUnder($root . '/tests') as $file) {
            $suites = $owners[$file] ?? [];
            if (count($suites) !== 1) {
                $problems[] = sprintf('%s: %s', substr($file, strlen($root) + 1), $suites === [] ? 'no suite' : implode(', ', $suites));
            }
        }
        self::assertGreaterThan(1, count($config->testsuites->testsuite), 'CI shards by suite: expected several');
        self::assertSame([], $problems, 'each test file must be in exactly one testsuite of phpunit.xml');
    }

    /**
     * @return list<string>
     */
    private function testFilesUnder(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isFile() && str_ends_with($entry->getFilename(), 'Test.php')) {
                $files[] = (string)$entry->getRealPath();
            }
        }
        sort($files);

        return $files;
    }
}
