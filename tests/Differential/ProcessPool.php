<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Differential;

use RuntimeException;

/**
 * Child PHP processes of the differential, `$jobs` at a time. Output goes to files, so a chatty child
 * cannot block on a full pipe.
 */
final class ProcessPool
{
    private const string MEMORY_LIMIT = '-dmemory_limit=4G';

    /**
     * One PHP script, waited for.
     *
     * @param list<string> $arguments
     * @return array{exitCode: int, output: string, errors: string}
     */
    public static function php(array $arguments): array
    {
        return self::run([[PHP_BINARY, self::MEMORY_LIMIT, ...$arguments]], jobs: 1)[0];
    }

    /**
     * @param list<list<string>> $phpArgumentLists
     * @return list<array{exitCode: int, output: string, errors: string}> in the order given
     */
    public static function phpAll(array $phpArgumentLists, int $jobs): array
    {
        return self::run(
            commands: array_map(static fn(array $arguments): array => [PHP_BINARY, self::MEMORY_LIMIT, ...$arguments], $phpArgumentLists),
            jobs: $jobs,
        );
    }

    /**
     * @param list<list<string>> $commands
     * @return list<array{exitCode: int, output: string, errors: string}>
     */
    private static function run(array $commands, int $jobs): array
    {
        $results = [];
        $running = [];
        $next = 0;
        while ($next < count($commands) || $running !== []) {
            while ($next < count($commands) && count($running) < max(1, $jobs)) {
                $output = (string)tempnam(sys_get_temp_dir(), 'opdg-out');
                $errors = (string)tempnam(sys_get_temp_dir(), 'opdg-err');
                $process = proc_open($commands[$next], [1 => ['file', $output, 'w'], 2 => ['file', $errors, 'w']], $pipes);
                if ($process === false) {
                    throw new RuntimeException('cannot start ' . implode(' ', $commands[$next]));
                }
                $running[$next] = ['process' => $process, 'output' => $output, 'errors' => $errors];
                $next++;
            }
            foreach ($running as $index => $child) {
                $status = proc_get_status($child['process']);
                if ($status['running']) {
                    continue;
                }
                proc_close($child['process']);
                $results[$index] = [
                    'exitCode' => $status['exitcode'],
                    'output' => (string)file_get_contents($child['output']),
                    'errors' => (string)file_get_contents($child['errors']),
                ];
                unlink($child['output']);
                unlink($child['errors']);
                $running = array_diff_key($running, [$index => true]);
            }
            usleep(20000);
        }
        ksort($results);

        return array_values($results);
    }
}
