<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command;

use Closure;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationPlan;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationPlanCheck;
use OpenapiPhpDtoGenerator\Command\Generation\OutputPaths;
use RuntimeException;
use Throwable;

/**
 * The one executor of a generation plan: stages every output, then replaces the previous generation,
 * the files outside it and the files the plan removes in one transaction — a failure at any step puts
 * every one of them back. What may be done is decided before, by {@see GenerationPlanCheck}.
 *
 * @internal
 */
final class GeneratedFilePublisher
{
    /**
     * The most bytes one run may write. The largest public specifications generate a few megabytes;
     * a document that makes the generator write more than this is almost certainly made to — a 600-byte
     * one wrote 15 MB of one enum repeated — and the cap is the last line that holds whatever got
     * through the checks on the way in.
     */
    public const int MAX_OUTPUT_BYTES = 64 * 1024 * 1024;

    /**
     * @param (Closure(string, string): bool)|null $rename the one filesystem move every step goes
     *        through — installing, backing up, removing a planned deletion, rolling back; a test passes
     *        one that fails where the filesystem would, to reach the rollback
     * @param int $maxOutputBytes the cap on the run's output; a test lowers it to reach it cheaply
     * @param (Closure(string, string): bool)|null $write the one write of a staged file's bytes (path,
     *        contents); a test passes one that fails, as `$rename`
     */
    public function __construct(
        private readonly ?Closure $rename = null,
        private readonly int $maxOutputBytes = self::MAX_OUTPUT_BYTES,
        private readonly ?Closure $write = null,
    ) {
    }

    /**
     * Bytes handed over as they are: a plan of them, checked and carried out as any other.
     *
     * @param array<string, string> $files
     * @param list<string> $ownedDirectories
     * @param list<string> $inputFiles the documents being read: an owned directory must not hold one
     * @param bool $checksParse false where the PHP running the generator is older than the syntax the
     *        target writes (`--php=8.5` on 8.3): its parser would refuse correct output
     */
    public function publish(array $files, array $ownedDirectories, array $inputFiles = [], bool $checksParse = true): void
    {
        $this->publishPlan(
            plan: GenerationPlan::ofFiles(files: $files, ownedDirectories: $ownedDirectories, inputDocuments: $inputFiles),
            checksParse: $checksParse,
        );
    }

    /**
     * Only the check: what `publishPlan()` would refuse, refused, and nothing written — the plan-only run.
     */
    public function checkPlan(GenerationPlan $plan, bool $checksParse = true): void
    {
        (new GenerationPlanCheck(maxOutputBytes: $this->maxOutputBytes, checksParse: $checksParse))->validated($plan);
    }

    /**
     * Checks the plan ({@see GenerationPlanCheck}), then carries it out.
     *
     * Owned directories get entirely new CONTENTS; the directory itself stays — its inode, its
     * permissions, a mount point — and its parent need not be writable, because the staging and the
     * backup both live inside it. Files outside them (explicit ref mappings, a shared services or traits
     * directory) are replaced individually, preserving unrelated files; a planned deletion is moved
     * aside the same way. Backups survive until every step succeeds.
     */
    public function publishPlan(GenerationPlan $plan, bool $checksParse = true): void
    {
        $plan = (new GenerationPlanCheck(maxOutputBytes: $this->maxOutputBytes, checksParse: $checksParse))->validated($plan);
        $owned = $plan->ownedDirectories;

        /** @var array<string, array{stage: string, backup: string|null, installed: bool}> $operations */
        $operations = [];
        /** @var array<string, array{stage: string, backup: string, retired: list<string>, installed: list<string>}> $rootOperations */
        $rootOperations = [];
        /** @var array<string, string> $removed path => where it was moved aside */
        $removed = [];
        /** @var list<string> $createdDirectories */
        $createdDirectories = [];
        try {
            foreach ($owned as $root) {
                $this->ensureDirectory($root, $createdDirectories);
                $stage = $this->temporaryPath($root . DIRECTORY_SEPARATOR . 'x');
                if (!@mkdir($stage, 0o775)) {
                    throw new RuntimeException(sprintf('Cannot create staging directory: %s', $stage));
                }
                $rootOperations[$root] = [
                    'stage' => $stage,
                    'backup' => $this->temporaryPath($root . DIRECTORY_SEPARATOR . 'x'),
                    'retired' => [],
                    'installed' => [],
                ];
            }
            foreach ($plan->contents() as $path => $content) {
                $root = OutputPaths::containingRoot($path, $owned);
                if ($root !== null) {
                    $stage = $rootOperations[$root]['stage'] . substr($path, strlen($root));
                    $this->ensureDirectory(dirname($stage), $createdDirectories);
                } else {
                    $this->ensureDirectory(dirname($path), $createdDirectories);
                    $stage = $this->temporaryPath($path);
                    $operations[$path] = ['stage' => $stage, 'backup' => null, 'installed' => false];
                }
                $written = $this->write !== null ? ($this->write)($stage, $content) : @file_put_contents($stage, $content) === strlen($content);
                if (!$written) {
                    throw new RuntimeException(sprintf('Cannot write generated file: %s', $path));
                }
            }

            foreach ($rootOperations as $root => $operation) {
                if (!@mkdir($operation['backup'], 0o775)) {
                    throw new RuntimeException(sprintf('Cannot create backup directory: %s', $operation['backup']));
                }
                foreach ($this->entries($root, except: [$operation['stage'], $operation['backup']]) as $entry) {
                    $this->move($root . DIRECTORY_SEPARATOR . $entry, $operation['backup'] . DIRECTORY_SEPARATOR . $entry);
                    $rootOperations[$root]['retired'][] = $entry;
                }
                foreach ($this->entries($operation['stage']) as $entry) {
                    $this->move($operation['stage'] . DIRECTORY_SEPARATOR . $entry, $root . DIRECTORY_SEPARATOR . $entry);
                    $rootOperations[$root]['installed'][] = $entry;
                }
            }
            // A file inside an owned directory went with the directory's old contents already.
            foreach (array_keys($plan->deletions) as $path) {
                if (OutputPaths::containingRoot($path, $owned) !== null || !is_file($path)) {
                    continue;
                }
                $aside = $this->temporaryPath($path);
                $this->move($path, $aside);
                $removed[$path] = $aside;
            }
            foreach ($operations as $target => $operation) {
                if (file_exists($target) || is_link($target)) {
                    $backup = $this->temporaryPath($target);
                    $this->move($target, $backup);
                    $operations[$target]['backup'] = $backup;
                }
                $this->move($operation['stage'], $target);
                $operations[$target]['installed'] = true;
            }
        } catch (Throwable $error) {
            $rollbackErrors = [];
            foreach (array_reverse($removed, true) as $path => $aside) {
                try {
                    $this->move($aside, $path);
                } catch (RuntimeException $rollbackError) {
                    $rollbackErrors[] = $rollbackError->getMessage();
                }
            }
            foreach (array_reverse($rootOperations, true) as $root => $operation) {
                try {
                    foreach ($operation['installed'] as $entry) {
                        $this->remove($root . DIRECTORY_SEPARATOR . $entry);
                    }
                    foreach ($operation['retired'] as $entry) {
                        $this->move($operation['backup'] . DIRECTORY_SEPARATOR . $entry, $root . DIRECTORY_SEPARATOR . $entry);
                    }
                    $this->remove($operation['backup']);
                    $this->remove($operation['stage']);
                } catch (RuntimeException $rollbackError) {
                    $rollbackErrors[] = $rollbackError->getMessage();
                }
            }
            foreach (array_reverse($operations, true) as $target => $operation) {
                try {
                    if ($operation['installed']) {
                        $this->remove($target);
                    }
                    if ($operation['backup'] !== null) {
                        $this->move($operation['backup'], $target);
                    }
                    $this->remove($operation['stage']);
                } catch (RuntimeException $rollbackError) {
                    $rollbackErrors[] = $rollbackError->getMessage();
                }
            }
            foreach (array_reverse($createdDirectories) as $directory) {
                @rmdir($directory); // Remove only empty directories created during preparation.
            }
            if ($rollbackErrors !== []) {
                throw new RuntimeException(
                    message: $error->getMessage() . ' Rollback requires attention: ' . implode('; ', $rollbackErrors),
                    previous: $error,
                );
            }
            throw $error;
        }

        // Publication is complete. A cleanup failure must not turn it into a failed generation after
        // some backups have already been removed; retain the remaining backup and report its location.
        $leftovers = array_values($removed);
        foreach ($rootOperations as $operation) {
            $leftovers[] = $operation['backup'];
            $leftovers[] = $operation['stage'];
        }
        foreach ($operations as $operation) {
            if ($operation['backup'] !== null) {
                $leftovers[] = $operation['backup'];
            }
        }
        foreach ($leftovers as $leftover) {
            try {
                $this->remove($leftover);
            } catch (RuntimeException $error) {
                error_log($error->getMessage());
            }
        }
    }

    /**
     * @param list<string> $except
     * @return list<string>
     */
    private function entries(string $directory, array $except = []): array
    {
        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException(sprintf('Cannot read output directory: %s', $directory));
        }
        $names = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($directory . DIRECTORY_SEPARATOR . $entry, $except, true)) {
                continue;
            }
            $names[] = $entry;
        }

        return $names;
    }

    private function move(string $source, string $target): void
    {
        if (!($this->rename !== null ? ($this->rename)($source, $target) : @rename($source, $target))) {
            throw new RuntimeException(sprintf('Cannot move generated output from %s to %s.', $source, $target));
        }
    }

    private function temporaryPath(string $target): string
    {
        return dirname($target) . '/.openapi-' . bin2hex(random_bytes(12));
    }

    /** @param list<string> $created */
    private function ensureDirectory(string $directory, array &$created): void
    {
        if (is_dir($directory)) {
            return;
        }
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException(sprintf('Cannot create directory: %s', $directory));
        }
        $this->ensureDirectory(dirname($directory), $created);
        if (!@mkdir($directory, 0o775)) {
            throw new RuntimeException(sprintf('Cannot create directory: %s', $directory));
        }
        $created[] = $directory;
    }

    private function remove(string $path): void
    {
        // is_dir() follows links. Test the link first, including dangling directory links.
        if (is_link($path) || is_file($path)) {
            if (!@unlink($path)) {
                throw new RuntimeException(sprintf('Cannot remove output backup: %s', $path));
            }
            return;
        }
        if (!file_exists($path)) {
            return;
        }
        $entries = scandir($path);
        if ($entries === false) {
            throw new RuntimeException(sprintf('Cannot read output backup: %s', $path));
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . DIRECTORY_SEPARATOR . $entry);
            }
        }
        if (!@rmdir($path)) {
            throw new RuntimeException(sprintf('Cannot remove output backup directory: %s', $path));
        }
    }
}
