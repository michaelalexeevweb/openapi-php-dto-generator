<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests;

use function getenv;
use function is_string;
use function preg_match;

/**
 * The output directory of a test that generates into a fixed place beside itself.
 *
 * Infection (`infection.json5`) runs the tests of several mutants at once, one worker per thread, and tells
 * the workers apart by `TEST_TOKEN`. Two workers in the same test would generate into, and clean, the same
 * directory under each other — a mutant would read as killed by the other worker's files. Each worker gets
 * a directory of its own (`<directory>-thread<token>`, which the `output-*` entry of `.gitignore` covers); a
 * plain phpunit run, which sets no token, keeps the plain name.
 */
final class OutputDirectory
{
    public static function of(string $directory): string
    {
        $token = getenv('TEST_TOKEN');
        if (!is_string($token) || preg_match('/^\d+$/D', $token) !== 1) {
            return $directory;
        }

        return $directory . '-thread' . $token;
    }
}
