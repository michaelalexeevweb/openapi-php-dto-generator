<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use RuntimeException;

/**
 * Path questions the publication asks: an output path made absolute the way the OS reads it, and
 * whether one path lies inside another.
 *
 * @internal
 */
final class OutputPaths
{
    /**
     * `realpath()` keeps the case it was given, so on a case-insensitive filesystem `API` and `api`
     * — one directory — compared as two and the guard let the wrong one through. Each directory on
     * the way up from `$path` is compared by device and inode instead; the string comparison stays
     * for a filesystem that reports no inode.
     */
    public static function isWithin(string $path, string $directory): bool
    {
        if ($path === $directory || str_starts_with($path, rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return true;
        }
        $target = @stat($directory);
        if ($target === false || $target['ino'] === 0) {
            return false;
        }
        for ($current = $path;; $current = $parent) {
            $stat = @stat($current);
            if ($stat !== false && $stat['dev'] === $target['dev'] && $stat['ino'] === $target['ino']) {
                return true;
            }
            $parent = dirname($current);
            if ($parent === $current) {
                return false;
            }
        }
    }

    /**
     * The root of `$roots` that `$path` is or lies below, null when none — a string question: the paths
     * are absolute ({@see absolute()}).
     *
     * @param list<string> $roots
     */
    public static function containingRoot(string $path, array $roots): ?string
    {
        foreach ($roots as $root) {
            if ($path === $root || str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                return $root;
            }
        }
        return null;
    }

    /**
     * `$path` spelled below the root of `$roots` the filesystem puts it in — reached through a symlink, or
     * spelled in another case on a case-insensitive filesystem — so that {@see containingRoot()} finds it
     * there: compared by device and inode, as {@see isWithin()}. As given where it lies in none.
     *
     * A root not created yet (a first run) is found by its nearest existing ancestor and the rest of its
     * spelling below it, that rest compared without case where the filesystem folds it. Skipped instead, a
     * `--ref` directory spelled in another case, or reached through a symlinked parent, was two directories
     * to the plan, and the run failed "Cannot move generated output".
     *
     * @param list<string> $roots
     */
    public static function spelledBelowRoot(string $path, array $roots): string
    {
        if (self::containingRoot($path, $roots) !== null) {
            return $path;
        }
        $targets = [];
        foreach ($roots as $root) {
            $anchor = $root;
            while (!file_exists($anchor) && dirname($anchor) !== $anchor) {
                $anchor = dirname($anchor);
            }
            $stat = is_dir($anchor) ? @stat($anchor) : false;
            if ($stat !== false && $stat['ino'] !== 0) {
                $rest = substr($root, strlen(rtrim($anchor, '/')));
                $targets[] = ['root' => $root, 'rest' => $rest, 'foldsCase' => $rest !== '' && self::foldsCase($anchor), 'dev' => $stat['dev'], 'ino' => $stat['ino']];
            }
        }
        if ($targets === []) {
            return $path;
        }
        for ($current = $path;; $current = $parent) {
            // Asked only of what exists: a path not written yet is no warning to a caller's error handler.
            $stat = file_exists($current) ? @stat($current) : false;
            if ($stat !== false) {
                foreach ($targets as $target) {
                    if ($stat['dev'] !== $target['dev'] || $stat['ino'] !== $target['ino']) {
                        continue;
                    }
                    $below = substr($path, strlen($current));
                    $head = substr($below, 0, strlen($target['rest']));
                    $headMatches = $head === $target['rest'] || ($target['foldsCase'] && strtolower($head) === strtolower($target['rest']));
                    $tail = substr($below, strlen($target['rest']));
                    if ($headMatches && ($tail === '' || str_starts_with($tail, '/'))) {
                        return $target['root'] . $tail;
                    }
                }
            }
            $parent = dirname($current);
            if ($parent === $current) {
                return $path;
            }
        }
    }

    /**
     * Whether the filesystem holding `$directory` (which exists) reads a name in either case: its nearest
     * component with a letter, spelled in the other case, is the same directory. Only a component whose name
     * that filesystem reads counts (it and its parent on `$directory`'s device): an ancestor above a mount, or
     * the volume root's own name, is read by another filesystem, and a case-sensitive volume mounted below a
     * folding one was judged folding. Where no such component has a letter (`/Volumes/X/2024`, a volume root),
     * the first lettered name those directories hold on that device answers instead; false when none has one.
     */
    private static function foldsCase(string $directory): bool
    {
        // The names of the directory the anchor IS: a link onto another volume is read by that volume.
        $real = realpath($directory);
        $directory = $real === false ? $directory : $real;
        $own = @stat($directory);
        if ($own === false) {
            return false;
        }
        $walked = [$directory];
        for ($current = $directory; dirname($current) !== $current; $current = dirname($current)) {
            $parent = @stat(dirname($current));
            if ($parent === false || $parent['dev'] !== $own['dev']) {
                break;
            }
            $walked[] = dirname($current);
            $name = basename($current);
            $flippedName = strtoupper($name) !== $name ? strtoupper($name) : strtolower($name);
            if ($flippedName === $name) {
                continue;
            }

            return self::sameEntry($current, dirname($current) . '/' . $flippedName);
        }
        foreach ($walked as $held) {
            $names = @scandir($held);
            foreach ($names === false ? [] : $names as $name) {
                $flippedName = strtoupper($name) !== $name ? strtoupper($name) : strtolower($name);
                $entry = @lstat($held . '/' . $name);
                if ($flippedName === $name || $entry === false || $entry['dev'] !== $own['dev']) {
                    continue;
                }

                return self::sameEntry($held . '/' . $name, $held . '/' . $flippedName);
            }
        }

        return false;
    }

    /**
     * Whether `$flipped` names the same entry as `$path`: a link is itself, not what it points at.
     */
    private static function sameEntry(string $path, string $flipped): bool
    {
        if (!file_exists($flipped) && !is_link($flipped)) {
            return false;
        }
        // Both names listed are two entries, a hard link or a link to one file: this filesystem tells them apart.
        $listed = @scandir(dirname($path));
        if ($listed !== false && in_array(basename($path), $listed, true) && in_array(basename($flipped), $listed, true)) {
            return false;
        }
        $stat = @lstat($path);
        $other = @lstat($flipped);

        return $stat !== false && $other !== false && $stat['dev'] === $other['dev'] && $stat['ino'] === $other['ino'];
    }

    /**
     * The absolute path the OS writes `$path` to, without `.` and `..`.
     */
    public static function absolute(string $path): string
    {
        $windows = DIRECTORY_SEPARATOR === '\\';
        if ($windows) {
            $path = str_replace('\\', '/', $path);
        }
        if (!str_starts_with($path, '/') && (!$windows || preg_match('~^[a-zA-Z]:/~', $path) !== 1)) {
            if ($windows && preg_match('~^[a-zA-Z]:~', $path) === 1) {
                throw new RuntimeException('Drive-relative output paths are not supported; use an absolute path.');
            }
            $cwd = getcwd();
            if ($cwd === false) {
                throw new RuntimeException('Cannot resolve the working directory.');
            }
            $path = ($windows ? str_replace('\\', '/', $cwd) : $cwd) . '/' . $path;
        }
        $prefix = '/';
        if ($windows) {
            if (preg_match('~^([a-zA-Z]:/|//[^/]+/[^/]+(?:/|$))~', $path, $match) === 1) {
                $prefix = rtrim($match[1], '/') . '/';
                $path = substr($path, strlen($match[1]));
            } else {
                $cwd = getcwd();
                if ($cwd === false || preg_match('~^[a-zA-Z]:~', $cwd) !== 1) {
                    throw new RuntimeException('Cannot resolve the output drive; use an absolute path.');
                }
                $prefix = substr($cwd, 0, 2) . '/';
            }
        }
        // `..` after a symlink means the link TARGET's parent, as the OS reads it — not the
        // directory the link sits in. Resolve the existing part up to the last `..`; what follows
        // either does not exist yet or is the output itself, which is never resolved, so a linked
        // output root is still refused.
        $segments = explode('/', $path);
        $lastParent = array_search('..', array_reverse($segments, true), true);
        if ($lastParent !== false) {
            $resolved = realpath($prefix . implode('/', array_slice($segments, 0, $lastParent + 1)));
            if ($resolved !== false) {
                $resolved = $windows ? str_replace('\\', '/', $resolved) : $resolved;
                $prefix = '/';
                if ($windows && preg_match('~^([a-zA-Z]:/)~', $resolved, $match) === 1) {
                    $prefix = $match[1];
                    $resolved = substr($resolved, strlen($match[1]));
                }
                $segments = [...explode('/', $resolved), ...array_slice($segments, $lastParent + 1)];
            }
        }
        $parts = [];
        foreach ($segments as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        $normalized = $prefix . implode('/', $parts);

        return $windows ? str_replace('/', DIRECTORY_SEPARATOR, $normalized) : $normalized;
    }
}
