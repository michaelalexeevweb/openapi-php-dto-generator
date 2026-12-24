<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Differential;

use OpenapiPhpDtoGenerator\Tests\Fuzz\KeywordSoakTest;
use RuntimeException;
use TypeError;

/**
 * Runtime DTOs and runtime services from DIFFERENT versions, as an application holds them after
 * `--runtime-services-directory` (`Portable\Dto` + `Portable\Services`, no package installed):
 *
 *   base-dtos       base DTOs on the candidate's services     must agree with base DTOs on base services
 *   candidate-dtos  candidate DTOs on the base's services     agree, or fail as documented
 *   upgrade         the candidate run over the base's copies  replaces them: the same files as a fresh
 *                                                             candidate run, nothing stale, and it loads
 *
 * Every payload comes from the DTO's own `getOpenApiSchema()` (the keyword soak's draws, seeded by class).
 *
 * @phpstan-import-type DiffRecord from OutputDiff
 */
final class CrossVersionCopies
{
    private const array GENERIC_PAYLOADS = ['null', '1', '"a"', '[]', '{}', '{"a":1}'];

    public function __construct(
        private readonly string $repositoryRoot,
        private readonly string $baseRoot,
        private readonly string $baseVendor,
        private readonly string $workDirectory,
    ) {
    }

    /**
     * @return list<DiffRecord>
     */
    public function compare(string $spec, string $label): array
    {
        $directory = $this->workDirectory . '/' . $label;
        BaseCheckout::remove($directory);
        mkdir($directory, 0o755, true);

        $records = [];
        $this->generate(side: 'base', spec: $spec, target: $directory . '/base-on-base');
        $this->generate(side: 'candidate', spec: $spec, target: $directory . '/candidate-on-candidate');
        $this->assemble(dtos: $directory . '/base-on-base', services: $directory . '/candidate-on-candidate', target: $directory . '/base-on-candidate');
        $this->assemble(dtos: $directory . '/candidate-on-candidate', services: $directory . '/base-on-base', target: $directory . '/candidate-on-base');

        $basePayloads = $this->payloads(root: $directory . '/base-on-base', file: $directory . '/base-payloads.json');
        $candidatePayloads = $this->payloads(root: $directory . '/candidate-on-candidate', file: $directory . '/candidate-payloads.json');
        $pairs = [
            'cross-base-dtos' => ['base-on-base', 'base-on-candidate', $basePayloads],
            'cross-candidate-dtos' => ['candidate-on-candidate', 'candidate-on-base', $candidatePayloads],
        ];
        foreach ($pairs as $side => [$reference, $crossed, $payloads]) {
            $this->exercise(root: $directory . '/' . $reference, payloads: $payloads, result: $directory . '/' . $reference . '.txt');
            $this->exercise(root: $directory . '/' . $crossed, payloads: $payloads, result: $directory . '/' . $crossed . '.txt');
            array_push($records, ...OutputDiff::results(
                baseFile: $directory . '/' . $reference . '.txt',
                candidateFile: $directory . '/' . $crossed . '.txt',
                side: $side,
                mode: 'runtime',
                doc: $label,
            ));
        }

        // The upgrade: the base's copies first, then the candidate's run over the same directory.
        $this->generate(side: 'base', spec: $spec, target: $directory . '/upgraded');
        $this->generate(side: 'candidate', spec: $spec, target: $directory . '/upgraded');
        array_push($records, ...OutputDiff::trees(
            baseDirectory: $directory . '/candidate-on-candidate',
            candidateDirectory: $directory . '/upgraded',
            side: 'upgrade',
            mode: 'runtime',
            doc: $label,
        ));
        $this->exercise(root: $directory . '/upgraded', payloads: $candidatePayloads, result: $directory . '/upgraded.txt');
        array_push($records, ...OutputDiff::results(
            baseFile: $directory . '/candidate-on-candidate.txt',
            candidateFile: $directory . '/upgraded.txt',
            side: 'upgrade',
            mode: 'runtime',
            doc: $label,
        ));

        return $records;
    }

    private function generate(string $side, string $spec, string $target): void
    {
        [$root, $vendor] = $side === 'base'
            ? [$this->baseRoot, $this->baseVendor]
            : [$this->repositoryRoot, $this->repositoryRoot . '/vendor'];
        $result = ProcessPool::php([__DIR__ . '/side.php', $root, $vendor, 'portable', $spec, $target]);
        $answer = json_decode(trim($result['output']), true);
        if ($result['exitCode'] !== 0 || !is_array($answer) || $answer['exitCode'] !== 0) {
            throw new RuntimeException(sprintf("%s generation into %s failed:\n%s%s", $side, $target, $result['output'], $result['errors']));
        }
    }

    private function assemble(string $dtos, string $services, string $target): void
    {
        foreach (['Dto' => $dtos, 'Services' => $services] as $part => $from) {
            foreach (OutputDiff::files($from . '/' . $part) as $name => $content) {
                $path = $target . '/' . $part . '/' . $name;
                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0o755, true);
                }
                file_put_contents($path, $content);
            }
        }
    }

    /**
     * The payloads of every DTO class under `$root`, drawn from its schema, written to `$file`.
     */
    private function payloads(string $root, string $file): string
    {
        $result = ProcessPool::php([__DIR__ . '/portable-run.php', 'schemas', $root, $this->repositoryRoot . '/vendor']);
        $schemas = json_decode(trim($result['output']), true);
        if ($result['exitCode'] !== 0 || !is_array($schemas)) {
            throw new RuntimeException("reading the schemas of {$root} failed:\n" . $result['output'] . $result['errors']);
        }
        $payloads = [];
        // the soak's drawing reads keywords loosely: a notice about a missing key is not a finding here
        set_error_handler(static fn(): bool => true, E_WARNING | E_NOTICE);
        foreach ($schemas as $class => $schema) {
            mt_srand(crc32((string)$class));
            try {
                $payloads[$class] = KeywordSoakTest::payloads(is_array($schema) || is_bool($schema) ? $schema : true);
            } catch (TypeError) {
                // a schema the soak's drawing does not read (a `null` keyword value): generic values only
                $payloads[$class] = self::GENERIC_PAYLOADS;
            }
        }
        restore_error_handler();
        mt_srand();
        file_put_contents($file, json_encode($payloads, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $file;
    }

    /**
     * Runs the payloads; a child that dies is a result too — the line `@process` says how it ended.
     */
    private function exercise(string $root, string $payloads, string $result): void
    {
        $run = ProcessPool::php([__DIR__ . '/portable-run.php', 'run', $root, $this->repositoryRoot . '/vendor', $payloads]);
        $ending = $run['exitCode'] === 0 ? 'exit 0' : sprintf('exit %d: %s', $run['exitCode'], str_replace("\n", '\n', trim(substr($run['errors'] !== '' ? $run['errors'] : $run['output'], -600))));
        file_put_contents($result, $run['output'] . "@process\t" . $ending . "\n");
    }
}
