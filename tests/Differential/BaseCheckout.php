<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Differential;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/**
 * The released version the candidate is compared with: its `src/` and `templates/` in a directory of
 * their own, taken from the local git tags or, without them (a shallow CI clone), from a dist zip in the
 * composer cache. No network.
 *
 * The base runs on the candidate's `vendor/` when its `composer.lock` is the same file (`vendorFor()`);
 * otherwise it gets a `composer install` of its own.
 */
final class BaseCheckout
{
    private const string PACKAGE = 'michaelalexeevweb/openapi-php-dto-generator';

    /** The newest `X.Y.Z` tag of the repository, or null when the clone has none. */
    public static function latestTag(string $repositoryRoot): ?string
    {
        // A container without git (the PHP 8.5 image) has no tags to offer: skipped, not failed.
        if (!self::onPath('git')) {
            return null;
        }
        $tags = array_values(array: array_filter(
            array: explode("\n", self::run(['git', '-C', $repositoryRoot, 'tag', '--list'], allowFailure: true)),
            callback: static fn(string $tag): bool => preg_match('/^\d+\.\d+\.\d+$/', $tag) === 1,
        ));
        usort($tags, static fn(string $left, string $right): int => version_compare($right, $left));

        return $tags[0] ?? null;
    }

    /**
     * Writes the tag's `src/`, `templates/` and `composer.json` into `$target`.
     *
     * @return string where it came from: `git` or the zip's path
     */
    public static function extract(string $repositoryRoot, string $tag, string $target): string
    {
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }
        if (self::run(['git', '-C', $repositoryRoot, 'rev-parse', '--verify', '--quiet', 'refs/tags/' . $tag], allowFailure: true) !== '') {
            $archive = $target . '/.base.tar';
            self::run(['git', '-C', $repositoryRoot, 'archive', '--format=tar', '--output=' . $archive, $tag, 'src', 'templates', 'composer.json']);
            self::run(['tar', '-x', '-f', $archive, '-C', $target]);
            unlink($archive);

            return 'git';
        }

        $zip = self::cachedDist($tag);
        if ($zip === null) {
            throw new RuntimeException(sprintf('base %s: no such git tag here and no dist zip of %s %s in the composer cache', $tag, self::PACKAGE, $tag));
        }
        self::unzipPackage(zipFile: $zip, target: $target);

        return $zip;
    }

    /**
     * The vendor directory the base runs on: the candidate's when the lock files agree, else a fresh
     * `composer install` in the base directory (it needs its dev packages: the framework modes run on them).
     */
    public static function vendorFor(string $repositoryRoot, string $tag, string $baseRoot): string
    {
        $baseLock = self::run(['git', '-C', $repositoryRoot, 'show', $tag . ':composer.lock'], allowFailure: true);
        if ($baseLock === '' || $baseLock === trim((string)file_get_contents($repositoryRoot . '/composer.lock'))) {
            return $repositoryRoot . '/vendor';
        }
        file_put_contents($baseRoot . '/composer.lock', $baseLock . "\n");
        self::run(['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts', '--quiet', '--working-dir=' . $baseRoot]);

        return $baseRoot . '/vendor';
    }

    /** A dist zip of the package at `$tag` in the composer cache, recognised by its CHANGELOG's first version. */
    public static function cachedDist(string $tag): ?string
    {
        $home = (string)getenv('HOME');
        $cacheDirectories = array_filter([
            (string)getenv('COMPOSER_CACHE_DIR'),
            $home . '/Library/Caches/composer',
            $home . '/.cache/composer',
            $home . '/.composer/cache',
        ]);
        foreach ($cacheDirectories as $cacheDirectory) {
            foreach (glob($cacheDirectory . '/files/' . self::PACKAGE . '/*.zip') ?: [] as $zipFile) {
                if (self::distVersion($zipFile) === $tag) {
                    return $zipFile;
                }
            }
        }

        return null;
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(
            iterator: new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            mode: RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }
        rmdir($path);
    }

    private static function distVersion(string $zipFile): ?string
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return null;
        }
        $version = null;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string)$zip->getNameIndex($index);
            if (preg_match('#^[^/]+/CHANGELOG\.md$#', $name) === 1) {
                $matched = preg_match('/^## (\d+\.\d+\.\d+)\b/m', (string)$zip->getFromIndex($index), $match);
                $version = $matched === 1 ? $match[1] : null;
                break;
            }
        }
        $zip->close();

        return $version;
    }

    private static function unzipPackage(string $zipFile, string $target): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException('cannot open ' . $zipFile);
        }
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string)$zip->getNameIndex($index);
            $relative = (string)preg_replace('#^[^/]+/#', '', $name);
            if (preg_match('#^(src|templates)/.+[^/]$|^composer\.json$#', $relative) !== 1 || str_contains($relative, '..')) {
                continue;
            }
            $path = $target . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o755, true);
            }
            file_put_contents($path, (string)$zip->getFromIndex($index));
        }
        $zip->close();
    }

    private static function onPath(string $program): bool
    {
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory . DIRECTORY_SEPARATOR . $program)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $command
     */
    private static function run(array $command, bool $allowFailure = false): string
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('cannot start ' . implode(' ', $command));
        }
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 && !$allowFailure) {
            throw new RuntimeException(sprintf("%s failed (%d):\n%s", implode(' ', $command), $exitCode, $errors));
        }

        return $exitCode === 0 ? trim($output) : '';
    }
}
