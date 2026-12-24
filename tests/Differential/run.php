<?php

declare(strict_types=1);

// The release gate: the candidate (this checkout) against a released base, on the same inputs.
//
//   php tests/Differential/run.php [--base=5.3.15] [--documents=200] [--seed=54] [--jobs=8]
//                                  [--only=generator,runtime,cross] [--work=DIR] [--keep]
//
// Exit 0 when every difference is an intended change of `allowed.php`; 1 with a compact report of the rest
// (or while a known bug of `allowed.php` still matches); 2 when the run itself broke. See README.md beside this file.

use OpenapiPhpDtoGenerator\Tests\Differential\AllowList;
use OpenapiPhpDtoGenerator\Tests\Differential\BaseCheckout;
use OpenapiPhpDtoGenerator\Tests\Differential\CrossVersionCopies;
use OpenapiPhpDtoGenerator\Tests\Differential\OutputDiff;
use OpenapiPhpDtoGenerator\Tests\Differential\ProcessPool;
use OpenapiPhpDtoGenerator\Tests\Fuzz\FuzzSpec;
use OpenapiPhpDtoGenerator\Tests\Fuzz\KeywordSoakTest;
use OpenapiPhpDtoGenerator\Tests\Fuzz\ParameterSoakTest;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;

$repositoryRoot = dirname(__DIR__, 2);
require $repositoryRoot . '/vendor/autoload.php';
ini_set('memory_limit', '2G');

const KEYWORD_SCHEMAS_PER_DOCUMENT = 10;
const MODES = ['runtime', 'symfony', 'laravel', 'laravel-data', 'yii3'];
define('GOLDEN_CORPUS', [
    'example-3.0' => $repositoryRoot . '/OpenApiExamples/example-3.0.yaml',
    'example-3.1' => $repositoryRoot . '/OpenApiExamples/example-3.1.yaml',
    'example-multi-file' => $repositoryRoot . '/OpenApiExamples/example-multi-file/api.yaml',
]);

$options = getopt('', ['base:', 'documents:', 'seed:', 'jobs:', 'only:', 'work:', 'keep']);
$started = microtime(true);
$say = static function (string $line) use ($started): void {
    fwrite(STDERR, sprintf("[%6.1fs] %s\n", microtime(true) - $started, $line));
};

$base = (string)($options['base'] ?? getenv('BASE') ?: BaseCheckout::latestTag($repositoryRoot));
if ($base === '') {
    fwrite(STDERR, "no base: pass --base=<tag> (no X.Y.Z tag in this clone)\n");
    exit(2);
}
$documentCount = (int)($options['documents'] ?? getenv('DIFFERENTIAL_DOCUMENTS') ?: 200);
$seed = (int)($options['seed'] ?? getenv('DIFFERENTIAL_SEED') ?: 54);
$jobs = (int)($options['jobs'] ?? getenv('DIFFERENTIAL_JOBS') ?: min(8, (int)trim((string)shell_exec('getconf _NPROCESSORS_ONLN 2>/dev/null')) ?: 4));
$only = explode(',', (string)($options['only'] ?? 'generator,runtime,cross'));
$work = (string)($options['work'] ?? sys_get_temp_dir() . '/opdg-differential-' . $base . '-' . getmypid());
$keep = array_key_exists('keep', $options);

BaseCheckout::remove($work);
mkdir($work, 0o755, true);
$say(sprintf('base %s vs candidate %s, %d documents, seed %d, %d jobs, work %s', $base, trim((string)shell_exec('git -C ' . escapeshellarg($repositoryRoot) . ' rev-parse --short HEAD')), $documentCount, $seed, $jobs, $work));

$baseRoot = $work . '/base';
$source = BaseCheckout::extract(repositoryRoot: $repositoryRoot, tag: $base, target: $baseRoot);
$baseVendor = BaseCheckout::vendorFor(repositoryRoot: $repositoryRoot, tag: $base, baseRoot: $baseRoot);
$say(sprintf('base from %s, vendor %s', $source, $baseVendor === $repositoryRoot . '/vendor' ? 'shared (same composer.lock)' : $baseVendor));

$sides = [
    'base' => ['root' => $baseRoot, 'vendor' => $baseVendor],
    'candidate' => ['root' => $repositoryRoot, 'vendor' => $repositoryRoot . '/vendor'],
];
$allowed = AllowList::fromFile(__DIR__ . '/allowed.php');
// Classified as they come: a wide run has hundreds of thousands of differences, nearly all explained,
// and only the counts of those are kept.
$total = 0;
$explained = [];
$unexplained = [];
$collect = static function (array $found) use ($allowed, &$total, &$explained, &$unexplained): void {
    $total += count($found);
    $classified = $allowed->classify($found);
    foreach ($classified['explained'] as $id => $count) {
        $explained[$id] = ($explained[$id] ?? 0) + $count;
    }
    array_push($unexplained, ...$classified['unexplained']);
};
$broken = [];

/**
 * The document corpus: keyword soak documents (each a batch of drawn schemas in four spellings), fuzz
 * specs and parameter documents, 2 : 2 : 1, every one from a fixed seed, and the demo corpus. Written
 * once, read by both sides.
 */
$writeCorpus = static function (string $directory, int $count, int $seed): int {
    mkdir($directory, 0o755, true);
    $encode = static fn(mixed $value): string => (string)json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $keywordCount = intdiv($count * 2, 5);
    $parameterCount = intdiv($count, 5);
    $fuzzCount = $count - $keywordCount - $parameterCount;
    $written = 0;

    for ($index = 0; $index < $keywordCount; $index++) {
        mt_srand($seed * 7919 + $index);
        $components = [];
        $cases = [];
        $wire = [];
        for ($schemaIndex = 0; $schemaIndex < KEYWORD_SCHEMAS_PER_DOCUMENT; $schemaIndex++) {
            $schema = KeywordSoakTest::schema(depth: 0);
            $components += SoakHarness::probes(schema: $schema, index: $schemaIndex);
            foreach (KeywordSoakTest::payloads($schema) as $json) {
                $wire[] = ['schema' => $schema, 'json' => $json];
                foreach (SoakHarness::SPELLINGS as $spelling => $template) {
                    $cases[] = ['kind' => 'body', 'class' => SoakHarness::probeName($spelling, $schemaIndex), 'json' => sprintf($template, $json)];
                }
            }
        }
        $document = ['openapi' => '3.1.0', 'info' => ['title' => 'Keywords', 'version' => '1.0.0'], 'paths' => new stdClass(), 'components' => ['schemas' => $components]];
        file_put_contents(sprintf('%s/k%d-%03d.json', $directory, $seed, $index), $encode(['document' => $document, 'cases' => $cases, 'wire' => $wire]));
        $written++;
    }
    mt_srand();

    for ($index = 0; $index < $fuzzCount; $index++) {
        try {
            $spec = FuzzSpec::generate($seed * 104729 + $index, 10);
        } catch (Throwable) {
            continue;
        }
        $cases = [];
        foreach ($spec->cases as $name => $case) {
            $cases[] = ['kind' => 'body', 'class' => 'Probe', 'json' => FuzzSpec::payload($name, $case['valid']['value'])];
            foreach ($case['mutations'] as $mutation) {
                $cases[] = ['kind' => 'body', 'class' => 'Probe', 'json' => FuzzSpec::payload($name, $mutation['value'])];
            }
        }
        file_put_contents(sprintf('%s/f%d-%03d.json', $directory, $seed, $index), $encode(['document' => $spec->document(), 'cases' => $cases, 'wire' => []]));
        $written++;
    }

    // The parameter soak's drawing helpers are private to it: reach them as the soak itself does.
    $call = static fn(string $method, mixed ...$arguments): mixed => (new ReflectionMethod(ParameterSoakTest::class, $method))->invoke(null, ...$arguments);
    for ($index = 0; $index < $parameterCount; $index++) {
        mt_srand($seed * 15485863 + $index);
        $location = $call('location');
        $parameters = $call('parameters', $location);
        $cases = [];
        for ($round = 0; $round < 40; $round++) {
            $values = $call('query', $parameters, $location);
            $uri = match ($location) {
                'path' => '/items/' . implode('/', array_map(static fn(array $parameter): string => rawurlencode((string)$values[$parameter['name']]), $parameters)),
                'query' => '/items' . ($values === [] ? '' : '?' . $call('queryString', $values)),
                default => '/items',
            };
            $headers = [];
            if ($location === 'header') {
                foreach ($values as $name => $value) {
                    $headers['HTTP_' . strtoupper((string)$name)] = $value;
                }
            }
            $cases[] = [
                'kind' => 'request',
                'class' => 'ItemsGetQueryParams',
                'uri' => $uri,
                'headers' => $headers,
                'cookies' => $location === 'cookie' ? $values : [],
                'attributes' => $location === 'path' ? $values : [],
            ];
        }
        $document = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Parameters', 'version' => '1.0.0'],
            'paths' => [$call('pathTemplate', $parameters, $location) => ['get' => ['parameters' => array_column($parameters, 'spec'), 'responses' => ['204' => ['description' => 'none']]]]],
        ];
        file_put_contents(sprintf('%s/p%d-%03d.json', $directory, $seed, $index), $encode(['document' => $document, 'cases' => $cases, 'wire' => []]));
        $written++;
    }
    mt_srand();

    // The demo corpus, as files (one of them spans several): what the golden snapshots hold, by both sides.
    foreach (GOLDEN_CORPUS as $label => $spec) {
        file_put_contents(sprintf('%s/g-%s.json', $directory, $label), $encode(['file' => $spec, 'cases' => [], 'wire' => []]));
        $written++;
    }

    return $written;
};

/**
 * @param list<array{exitCode: int, output: string, errors: string}> $results
 * @param list<string> $labels
 */
$noteBroken = static function (array $results, array $labels) use (&$broken): void {
    foreach ($results as $index => $result) {
        if ($result['exitCode'] !== 0) {
            $broken[] = sprintf('%s: exit %d %s', $labels[$index], $result['exitCode'], trim(substr($result['errors'] . $result['output'], -800)));
        }
    }
};

if (array_intersect($only, ['generator', 'runtime']) !== []) {
    $docs = $work . '/docs';
    $say(sprintf('corpus: %d documents', $writeCorpus($docs, $documentCount, $seed)));

    $commands = [];
    $labels = [];
    foreach ($sides as $side => $where) {
        mkdir($work . '/generated-' . $side);
        for ($shard = 0; $shard < $jobs; $shard++) {
            $commands[] = [__DIR__ . '/side.php', $where['root'], $where['vendor'], 'generate', $docs, $work . '/generated-' . $side, (string)$shard, (string)$jobs];
            $labels[] = $side . ' generate shard ' . $shard;
        }
    }
    $noteBroken(ProcessPool::phpAll($commands, $jobs), $labels);
    $say('generated, both sides');

    if (in_array('generator', $only, true)) {
        foreach (glob($docs . '/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            foreach (MODES as $mode) {
                $collect(OutputDiff::trees(
                    baseDirectory: $work . '/generated-base/' . $id . '/' . $mode,
                    candidateDirectory: $work . '/generated-candidate/' . $id . '/' . $mode,
                    side: 'generator',
                    mode: $mode,
                    doc: $id,
                ));
            }
        }
        $say(sprintf('generator side compared: %d differences', $total));
    }

    if (in_array('runtime', $only, true)) {
        $commands = [];
        $labels = [];
        foreach ($sides as $side => $where) {
            mkdir($work . '/results-' . $side);
            for ($shard = 0; $shard < $jobs; $shard++) {
                $commands[] = [__DIR__ . '/side.php', $where['root'], $where['vendor'], 'exercise', $docs, $work . '/generated-' . $side, $work . '/results-' . $side, (string)$shard, (string)$jobs];
                $labels[] = $side . ' exercise shard ' . $shard;
            }
        }
        $noteBroken(ProcessPool::phpAll($commands, $jobs), $labels);
        $before = $total;
        foreach (glob($docs . '/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            $collect(OutputDiff::results(
                baseFile: $work . '/results-base/' . $id . '.txt',
                candidateFile: $work . '/results-candidate/' . $id . '.txt',
                side: 'runtime',
                mode: 'runtime',
                doc: $id,
            ));
        }
        $say(sprintf('runtime side compared: %d differences', $total - $before));
    }
}

if (in_array('cross', $only, true)) {
    $copies = new CrossVersionCopies(repositoryRoot: $repositoryRoot, baseRoot: $baseRoot, baseVendor: $baseVendor, workDirectory: $work . '/cross');
    $before = $total;
    foreach (GOLDEN_CORPUS as $label => $spec) {
        try {
            $collect($copies->compare(spec: $spec, label: $label));
        } catch (Throwable $throwable) {
            $broken[] = 'cross ' . $label . ': ' . $throwable->getMessage();
        }
    }
    $say(sprintf('cross-version copies compared: %d differences', $total - $before));
}

file_put_contents($work . '/unexplained.json', json_encode($unexplained, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

echo sprintf("\nDifferential %s → candidate: %d differences, %d explained, %d unexplained\n", $base, $total, $total - count($unexplained), count($unexplained));
$knownBugs = $allowed->knownBugs();
$knownBugsMatched = 0;
foreach ($explained as $id => $count) {
    $known = in_array($id, $knownBugs, true);
    $knownBugsMatched += $known ? $count : 0;
    echo sprintf("  %-8s %-55s %6d%s\n", $known ? 'BUG' : 'allowed', $id, $count, $count === 0 ? '   (matched nothing in this run)' : '');
}

// Unexplained differences grouped by their shape: the same change in a hundred documents is one line.
$outcome = static fn(array $record, string $field): string => $record['side'] === 'generator' || $record['side'] === 'upgrade'
    ? (string)preg_replace(['/\$\w+/', '/\b[A-Z]\w*/', '/\d+/', '/\s+/'], ['$x', 'X', 'N', ' '], mb_substr($record[$field], 0, 120))
    : (string)strtok($record[$field], ':');
$groups = [];
foreach ($unexplained as $record) {
    $where = $record['side'] === 'generator' ? (string)pathinfo($record['where'], PATHINFO_EXTENSION) : (string)preg_replace(['/Portable\\\Dto\\\\\w+/', '/\d+/'], ['Dto', 'N'], $record['where']);
    $key = implode(' | ', [$record['side'], $record['mode'], $where, $outcome($record, 'base'), $outcome($record, 'candidate')]);
    $groups[$key] ??= ['count' => 0, 'example' => $record];
    $groups[$key]['count']++;
}
uasort($groups, static fn(array $left, array $right): int => $right['count'] <=> $left['count']);
foreach (array_slice($groups, 0, 25, true) as $group) {
    $example = $group['example'];
    echo sprintf(
        "\n  UNEXPLAINED ×%d  %s %s  e.g. %s :: %s\n    base:      %s\n    candidate: %s\n",
        $group['count'],
        $example['side'],
        $example['mode'],
        $example['doc'],
        $example['where'],
        mb_substr(str_replace("\n", '⏎', $example['base']), 0, 400),
        mb_substr(str_replace("\n", '⏎', $example['candidate']), 0, 400),
    );
}
if (count($groups) > 25) {
    echo sprintf("\n  … %d more shapes, all in %s/unexplained.json\n", count($groups) - 25, $work);
}
foreach ($broken as $line) {
    echo "\n  BROKEN RUN  ", $line, "\n";
}

$exitCode = $broken !== [] ? 2 : ($unexplained !== [] || $knownBugsMatched > 0 ? 1 : 0);
$say(sprintf('done, exit %d%s', $exitCode, $keep || $exitCode !== 0 ? ', work kept in ' . $work : ''));
if (!$keep && $exitCode === 0) {
    BaseCheckout::remove($work);
}
exit($exitCode);
