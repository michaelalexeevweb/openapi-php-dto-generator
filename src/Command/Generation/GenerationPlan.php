<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use RuntimeException;

/**
 * Everything one publication changes on disk, decided before the first byte is written: the documents
 * read, every file written with what it declares and whose it is, the directories replaced whole, the
 * files removed with the proof that they are ours, and the warnings the run raised.
 *
 * Both ways of running build it alike — the PHP API (`generateFromFile()`, `generateFromArray()`,
 * `copyCommonServices()`) one per call, the CLI one per document, merged ({@see merge()}) — and both
 * hand it to the same check ({@see GenerationPlanCheck}) and the same executor
 * ({@see \OpenapiPhpDtoGenerator\Command\GeneratedFilePublisher::publishPlan()}).
 *
 * @internal
 */
final readonly class GenerationPlan
{
    /** @var list<string> the root document and every document a `$ref` led to */
    public array $inputDocuments;

    /** @var array<string, PlannedFile> path => file, in the order planned */
    public array $files;

    /** @var list<string> directories whose whole contents the plan replaces */
    public array $ownedDirectories;

    /** @var array<string, PlannedDeletion> path => deletion; never a path the plan writes */
    public array $deletions;

    /** @var list<string> */
    public array $warnings;

    /**
     * @param list<string> $inputDocuments
     * @param array<string, PlannedFile> $files
     * @param list<string> $ownedDirectories
     * @param array<string, PlannedDeletion> $deletions
     * @param list<string> $warnings
     */
    public function __construct(
        array $inputDocuments,
        array $files,
        array $ownedDirectories,
        array $deletions = [],
        array $warnings = [],
    ) {
        $this->inputDocuments = array_values(array_unique($inputDocuments));
        $this->files = $files;
        $this->ownedDirectories = array_values(array_unique($ownedDirectories));
        // A file the plan writes is not stale: another document of the run writes it again.
        $this->deletions = array_diff_key($deletions, $files);
        $this->warnings = $warnings;
    }

    /**
     * Bytes handed over as they are — what the publisher's raw entry point publishes.
     *
     * @param array<string, string> $files path => contents
     * @param list<string> $ownedDirectories
     * @param list<string> $inputDocuments
     */
    public static function ofFiles(array $files, array $ownedDirectories, array $inputDocuments = []): self
    {
        $planned = [];
        foreach ($files as $path => $content) {
            $planned[$path] = new PlannedFile(path: $path, content: $content, kind: PlannedFileKind::Unclassified, fqcn: null);
        }

        return new self(inputDocuments: $inputDocuments, files: $planned, ownedDirectories: $ownedDirectories);
    }

    /**
     * The plan of a CLI run so far with the next document's added. Two documents may plan one file — a
     * `--ref`'d document both use, the services of a shared `--runtime-services-directory` — and the same
     * bytes twice are one file; different bytes at one path would leave whichever came last, and are refused.
     */
    public function merge(self $next, string $nextDocument): self
    {
        $files = $this->files;
        foreach ($next->files as $path => $file) {
            if (array_key_exists($path, $files) && $files[$path]->content !== $file->content) {
                throw new RuntimeException(sprintf(
                    '%s: generates %s differently from a document before it.',
                    $nextDocument,
                    $path,
                ));
            }
            $files[$path] ??= $file;
        }

        return new self(
            inputDocuments: [...$this->inputDocuments, ...$next->inputDocuments],
            files: $files,
            ownedDirectories: [...$this->ownedDirectories, ...$next->ownedDirectories],
            deletions: [...$this->deletions, ...$next->deletions],
            warnings: [...$this->warnings, ...$next->warnings],
        );
    }

    /**
     * The same plan writing only `$files` — what `--only` / `--exclude` keep of it.
     *
     * @param array<string, PlannedFile> $files
     */
    public function withFiles(array $files): self
    {
        return new self(
            inputDocuments: $this->inputDocuments,
            files: $files,
            ownedDirectories: $this->ownedDirectories,
            deletions: $this->deletions,
            warnings: $this->warnings,
        );
    }

    /**
     * The same plan with every path rewritten by `$path` — the check hands the executor absolute paths.
     *
     * @param callable(string): string $path
     */
    public function withPaths(callable $path): self
    {
        $files = [];
        foreach ($this->files as $file) {
            $rewritten = $path($file->path);
            // Two spellings of one file — a `--ref`'d directory given relative, the run's own absolute — are the
            // same file: the same bytes twice are one, different bytes would leave whichever came last.
            if (array_key_exists($rewritten, $files) && $files[$rewritten]->content !== $file->content) {
                throw new RuntimeException(sprintf('%s is generated twice, with different contents.', $rewritten));
            }
            $files[$rewritten] ??= $file->withPath($rewritten);
        }
        $deletions = [];
        foreach ($this->deletions as $deletion) {
            $deletions[$path($deletion->path)] = $deletion->withPath($path($deletion->path));
        }

        return new self(
            inputDocuments: $this->inputDocuments,
            files: $files,
            ownedDirectories: array_map($path, $this->ownedDirectories),
            deletions: $deletions,
            warnings: $this->warnings,
        );
    }

    /**
     * @return array<string, string> path => contents
     */
    public function contents(): array
    {
        return array_map(static fn(PlannedFile $file): string => $file->content, $this->files);
    }
}
