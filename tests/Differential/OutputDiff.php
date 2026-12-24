<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Differential;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;
use SplFileInfo;

/**
 * What the two sides did differently, as records an `AllowList` judges one by one:
 *
 *   side      generator | runtime | cross-…
 *   mode      the generation mode (runtime records: `runtime`)
 *   doc       the document, by id
 *   where     the file (generator) or the case and surface (runtime)
 *   base      what the base did — a changed block of lines, a result line, or `@absent`
 *   candidate the same for the candidate
 *
 * A changed file gives one record per block of changed lines (a hunk without its context), so an allowed
 * change is judged where it happens and an unrelated change in the same file still stands out.
 *
 * @phpstan-type DiffRecord array{side: string, mode: string, doc: string, where: string, base: string, candidate: string}
 */
final class OutputDiff
{
    public const string ABSENT = '@absent';

    /**
     * Two generated trees, file by file.
     *
     * @return list<DiffRecord>
     */
    public static function trees(string $baseDirectory, string $candidateDirectory, string $side, string $mode, string $doc): array
    {
        $baseFiles = self::files($baseDirectory);
        $candidateFiles = self::files($candidateDirectory);
        $names = array_unique([...array_keys($baseFiles), ...array_keys($candidateFiles)]);
        sort($names);

        $records = [];
        foreach ($names as $name) {
            $base = $baseFiles[$name] ?? null;
            $candidate = $candidateFiles[$name] ?? null;
            if ($base === $candidate) {
                continue;
            }
            $record = ['side' => $side, 'mode' => $mode, 'doc' => $doc, 'where' => $name];
            if ($base === null || $candidate === null) {
                $records[] = $record + [
                    'base' => $base === null ? self::ABSENT : '@file',
                    'candidate' => $candidate === null ? self::ABSENT : '@file',
                ];
                continue;
            }
            foreach (self::hunks(base: $base, candidate: $candidate) as [$removed, $added]) {
                $records[] = $record + ['base' => $removed, 'candidate' => $added];
            }
        }

        return $records;
    }

    /**
     * Two result files of `key<TAB>result` lines, key by key.
     *
     * @return list<DiffRecord>
     */
    public static function results(string $baseFile, string $candidateFile, string $side, string $mode, string $doc): array
    {
        $base = self::readResults($baseFile);
        $candidate = self::readResults($candidateFile);
        $keys = array_unique([...array_keys($base), ...array_keys($candidate)]);

        $records = [];
        foreach ($keys as $key) {
            $baseResult = $base[$key] ?? self::ABSENT;
            $candidateResult = $candidate[$key] ?? self::ABSENT;
            if ($baseResult !== $candidateResult) {
                $records[] = ['side' => $side, 'mode' => $mode, 'doc' => $doc, 'where' => (string)$key, 'base' => $baseResult, 'candidate' => $candidateResult];
            }
        }

        return $records;
    }

    /**
     * @return array<string, string> relative path => content
     */
    public static function files(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isFile()) {
                $files[substr($entry->getPathname(), strlen($directory) + 1)] = (string)file_get_contents($entry->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * @return list<array{0: string, 1: string}> removed lines, added lines — per block of changes
     */
    private static function hunks(string $base, string $candidate): array
    {
        $hunks = [];
        $removed = [];
        $added = [];
        $flush = static function () use (&$hunks, &$removed, &$added): void {
            if ($removed !== [] || $added !== []) {
                $hunks[] = [
                    $removed === [] ? self::ABSENT : implode("\n", $removed),
                    $added === [] ? self::ABSENT : implode("\n", $added),
                ];
            }
            $removed = [];
            $added = [];
        };
        foreach ((new Differ(new UnifiedDiffOutputBuilder()))->diffToArray($base, $candidate) as [$line, $type]) {
            $text = rtrim((string)$line, "\r\n");
            match ($type) {
                Differ::REMOVED => $removed[] = $text,
                Differ::ADDED => $added[] = $text,
                default => $flush(),
            };
        }
        $flush();

        return $hunks;
    }

    /**
     * @return array<string, string>
     */
    private static function readResults(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $results = [];
        foreach (explode("\n", (string)file_get_contents($file)) as $line) {
            if ($line === '') {
                continue;
            }
            [$key, $result] = array_pad(explode("\t", $line, 2), 2, '');
            $results[$key] = $result;
        }

        return $results;
    }
}
