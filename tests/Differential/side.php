<?php

declare(strict_types=1);

// One side of the differential, in a child process: `php side.php <packageRoot> <vendor> <command> …`.
// The package is the one under `<packageRoot>/src` (the base checkout or the candidate); the vendor
// packages are `<vendor>`'s. Every command writes plain text files the orchestrator (`run.php`) compares
// line by line, so nothing here judges: it only records what this side did.
//
//   generate <docsDir> <outDir> <shard> <shards>              every document in the five modes
//   exercise <docsDir> <generatedDir> <resultDir> <shard> <shards>   the runtime DTOs through the services
//   portable <spec> <outDir>                                   runtime DTOs + services copied, CLI as users run it

use Nyholm\Psr7\Factory\Psr17Factory;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoDeserializerPsr7;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

[, $packageRoot, $vendor, $command] = $argv;
(require __DIR__ . '/side-autoload.php')($vendor, $packageRoot);

const DIFFERENTIAL_MODES = ['runtime', 'symfony', 'laravel', 'laravel-data', 'yii3'];

/**
 * @return list<string> the documents of this shard, by file
 */
function shardDocuments(string $docsDirectory, int $shard, int $shards): array
{
    $files = glob($docsDirectory . '/*.json') ?: [];
    sort($files);

    return array_values(array_filter($files, static fn(string $file): bool => crc32(basename($file)) % $shards === $shard));
}

function documentNamespace(string $id, string $mode): string
{
    return 'D' . ucfirst((string)preg_replace('/\W/', '', $id)) . ucfirst(str_replace('-', '', $mode));
}

function oneLine(string $text): string
{
    return str_replace(["\r", "\n"], ['\r', '\n'], $text);
}

function describeThrowable(Throwable $throwable): string
{
    $text = 'EXC ' . $throwable::class . ': ' . $throwable->getMessage();
    if ($throwable instanceof ValidationFailedException) {
        $violations = array_map(
            callback: static fn(object $violation): string => $violation->error->name . '@' . $violation->subject . ':' . json_encode($violation->params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            array: $throwable->violations(),
        );
        $text .= ' || ' . implode(' | ', $violations);
    }
    if ($throwable->getPrevious() !== null) {
        $text .= ' <- ' . $throwable->getPrevious()::class;
    }

    return oneLine($text);
}

/**
 * What a built value IS, readable: a generated DTO as its class and its normalized array, an enum as its
 * case, a date as its instant and zone. No object ids, no private state — the two sides' DTOs may keep
 * different bookkeeping inside.
 */
function plainValue(mixed $value): mixed
{
    if ($value instanceof GeneratedDtoInterface) {
        try {
            $array = (new DtoNormalizer())->toArray($value);
        } catch (Throwable $throwable) {
            $array = describeThrowable($throwable);
        }

        return ['@class' => $value::class, '@value' => plainValue($array)];
    }
    if ($value instanceof UnitEnum) {
        return '@enum ' . $value::class . '::' . $value->name;
    }
    if ($value instanceof DateTimeInterface) {
        return '@date ' . $value->format('Y-m-d\TH:i:s.uP');
    }
    if (is_object($value)) {
        return ['@object' => $value::class, '@value' => plainValue(get_object_vars($value))];
    }
    if (is_array($value)) {
        return array_map(plainValue(...), $value);
    }

    return $value;
}

function describeValue(mixed $value): string
{
    return oneLine('OK ' . json_encode(plainValue($value), JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

function attempt(callable $call): string
{
    try {
        return describeValue($call());
    } catch (Throwable $throwable) {
        return describeThrowable($throwable);
    }
}

/**
 * A stream read to its end or to its refusal: what came out before the refusal is part of the answer.
 */
function attemptStream(callable $stream): string
{
    $items = [];
    try {
        foreach ($stream() as $key => $item) {
            $items[$key] = $item;
        }

        return describeValue($items);
    } catch (Throwable $throwable) {
        return describeThrowable($throwable) . ' AFTER ' . describeValue($items);
    }
}

function jsonRequest(string $contentType, string $body): Request
{
    return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => $contentType], content: $body);
}

function generateCommand(array $arguments): void
{
    [$docsDirectory, $outDirectory, $shard, $shards] = $arguments;
    foreach (shardDocuments(docsDirectory: $docsDirectory, shard: (int)$shard, shards: (int)$shards) as $file) {
        $id = basename($file, '.json');
        $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        foreach (DIFFERENTIAL_MODES as $mode) {
            $target = $outDirectory . '/' . $id . '/' . $mode;
            if (!is_dir($target)) {
                mkdir($target, 0o755, true);
            }
            ob_start();
            try {
                $generator = (new GenerateDtoCommand())->withGeneratorVersion(false);
                $generator->symfonyPathParams = true;
                if (array_key_exists('file', $data)) {
                    $generator->generateFromFile($data['file'], $target, documentNamespace(id: $id, mode: $mode), $mode);
                } else {
                    $generator->generateFromArray($data['document'], $target, documentNamespace(id: $id, mode: $mode), $mode);
                }
                file_put_contents($target . '/_WARNINGS.txt', implode("\n", $generator->getGenerationWarnings()) . "\n");
            } catch (Throwable $throwable) {
                file_put_contents($target . '/_ERROR.txt', $throwable::class . ': ' . $throwable->getMessage() . "\n");
            } finally {
                ob_end_clean();
            }
        }
    }
}

/**
 * @return array<string, string> lower-cased class name => file
 */
function registerGeneratedClasses(string $directory, string $namespace): array
{
    $map = [];
    foreach (glob($directory . '/*.php') ?: [] as $file) {
        $map[strtolower(basename($file, '.php'))] = $file;
    }
    spl_autoload_register(static function (string $class) use ($namespace, $map): void {
        if (str_starts_with($class, $namespace . '\\')) {
            $file = $map[strtolower(substr($class, strlen($namespace) + 1))] ?? null;
            if ($file !== null) {
                require_once $file;
            }
        }
    });

    return $map;
}

/**
 * @param array<string, string> $results
 * @param array{kind: string, class: string, json?: string, uri?: string, headers?: array<string, string>, cookies?: array<string, string>, attributes?: array<string, string>} $case
 */
function exerciseCase(array &$results, string $key, array $case, string $class, string $previousJson, bool $everySurface): void
{
    if ($case['kind'] === 'request') {
        $request = Request::create(uri: $case['uri'], method: 'GET', cookies: $case['cookies'], server: $case['headers']);
        foreach ($case['attributes'] as $name => $value) {
            $request->attributes->set($name, $value);
        }
    } else {
        $request = jsonRequest(contentType: 'application/json', body: $case['json']);
    }
    $built = null;
    try {
        $built = (new DtoDeserializer())->deserialize($request, $class);
        $results[$key . ' des'] = describeValue($built);
    } catch (Throwable $throwable) {
        $results[$key . ' des'] = describeThrowable($throwable);
    }
    if ($built !== null) {
        $results[$key . ' norm'] = attempt(static fn(): array => (new DtoNormalizer())->validateAndNormalizeToArray($built));
        $results[$key . ' json'] = attempt(static fn(): string => (new DtoNormalizer())->toJson($built));
    }
    if ($case['kind'] !== 'body' || !$everySurface) {
        return;
    }

    $json = $case['json'];
    $deserializer = new DtoDeserializer();
    $results[$key . ' coll'] = attempt(static fn(): array => $deserializer->deserializeCollection(jsonRequest(contentType: 'application/json', body: "[{$json},{$previousJson}]"), $class));
    $results[$key . ' collNull'] = attempt(static fn(): array => $deserializer->deserializeCollection(jsonRequest(contentType: 'application/json', body: "[null,{$json}]"), $class, true));
    $results[$key . ' ndjson'] = attemptStream(static fn(): iterable => $deserializer->deserializeStream(jsonRequest(contentType: 'application/x-ndjson', body: "{$json}\n\n{$previousJson}\r\n{$json}"), $class));
    $results[$key . ' seq'] = attemptStream(static fn(): iterable => $deserializer->deserializeStream(jsonRequest(contentType: 'application/json-seq', body: "\x1E{$json}\n\x1E{$previousJson}\n\x1E{$json}"), $class));
    $results[$key . ' valueArray'] = attempt(static fn(): mixed => $deserializer->deserializeValue(json_decode($json, true), $class));
    $results[$key . ' valueObject'] = attempt(static fn(): mixed => $deserializer->deserializeValue(json_decode($json, false), $class, 'items.3'));
    $assoc = json_decode($json, true);
    if (is_array($assoc)) {
        $form = http_build_query($assoc);
        $formRequest = Request::create(uri: '/', method: 'POST', parameters: $assoc, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: $form);
        $results[$key . ' form'] = attempt(static fn(): mixed => $deserializer->deserialize($formRequest, $class));
        $results[$key . ' query'] = attempt(static fn(): mixed => $deserializer->deserialize(Request::create(uri: '/?' . $form, method: 'GET'), $class));
    }
    $factory = new Psr17Factory();
    $psr7 = new DtoDeserializerPsr7($deserializer);
    $psr7Request = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/json')->withBody($factory->createStream($json));
    $results[$key . ' psr7'] = attempt(static fn(): mixed => $psr7->deserializePsr7($psr7Request, $class));
    $psr7StreamRequest = $factory->createServerRequest('POST', '/')->withHeader('Content-Type', 'application/jsonl')->withBody($factory->createStream("{$json}\n{$previousJson}\n"));
    $results[$key . ' psr7Stream'] = attemptStream(static fn(): iterable => $psr7->deserializeStreamPsr7($psr7StreamRequest, $class));
    // the same deserializer once more: nothing of the calls above may have stayed behind in it
    $results[$key . ' again'] = attempt(static fn(): mixed => $deserializer->deserialize(jsonRequest(contentType: 'application/json', body: $json), $class));
}

/**
 * A probe DTO built by hand, not by the deserializer: what the normalizer then says of it.
 *
 * @param array<string, string> $results
 */
function exerciseHandBuilt(array &$results, string $key, string $class, string $json): void
{
    foreach (['assoc' => true, 'object' => false] as $spelling => $associative) {
        $body = json_decode($json, $associative);
        $value = $associative ? ($body['f'] ?? null) : ($body->f ?? null);
        try {
            $dto = new $class(f: $value);
        } catch (Throwable $throwable) {
            $results[$key . ' hand ' . $spelling] = 'CTOR ' . $throwable::class;
            continue;
        }
        $normalizer = new DtoNormalizer();
        $results[$key . ' hand ' . $spelling . ' validate'] = attempt(static fn(): array => array_map(strval(...), $normalizer->validate($dto)));
        $results[$key . ' hand ' . $spelling . ' toArray'] = attempt(static fn(): array => $normalizer->toArray($dto));
        $results[$key . ' hand ' . $spelling . ' json'] = attempt(static fn(): string => $normalizer->validateAndNormalizeToJson($dto));
    }
}

/**
 * @param array<string, string> $results
 * @param array{schema: mixed, json: string} $wire
 */
function exerciseWire(array &$results, string $key, array $wire, bool $everySurface): void
{
    if (!is_array($wire['schema'])) {
        return;
    }
    $schema = $wire['schema'];
    $validators = [
        'plain' => static fn(): DtoValidator => new DtoValidator(),
        'wire' => static fn(): DtoValidator => (new DtoValidator())->judgingTheWire(),
        'strings' => static fn(): DtoValidator => (new DtoValidator())->readingScalarsFromStrings(),
    ];
    foreach ($validators as $name => $make) {
        $results[$key . ' ' . $name] = attempt(static fn(): array => $make()->validate('f', json_decode($wire['json'], false), $schema));
    }
    if (!$everySurface) {
        return;
    }
    $reporting = [
        'response' => static fn(): DtoValidator => (new DtoValidator())->judgingAResponse(),
        'emptyArrays' => static fn(): DtoValidator => (new DtoValidator())->readingEmptyArraysAsJsonArrays(),
    ];
    foreach ($reporting as $name => $make) {
        $results[$key . ' ' . $name] = attempt(static fn(): mixed => $make()->validateReportingViolations('f', json_decode($wire['json'], true), $schema));
    }
    foreach (['int', 'float', 'string', 'bool', 'DateTimeImmutable'] as $type) {
        $results[$key . ' collection ' . $type] = attempt(static fn(): array => (new DtoDeserializer())->deserializeCollection(jsonRequest(contentType: 'application/json', body: '[' . $wire['json'] . ']'), $type));
        $results[$key . ' value ' . $type] = attempt(static fn(): mixed => (new DtoDeserializer())->deserializeValue(json_decode($wire['json'], true), $type, 'x', true));
    }
}

function exerciseCommand(array $arguments): void
{
    [$docsDirectory, $generatedDirectory, $resultDirectory, $shard, $shards] = $arguments;
    foreach (shardDocuments(docsDirectory: $docsDirectory, shard: (int)$shard, shards: (int)$shards) as $file) {
        $id = basename($file, '.json');
        $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $namespace = documentNamespace(id: $id, mode: 'runtime');
        $classes = registerGeneratedClasses(directory: $generatedDirectory . '/' . $id . '/runtime', namespace: $namespace);
        $results = [];
        $previousJson = '{}';
        foreach ($data['cases'] as $index => $case) {
            $key = 'case ' . $index;
            if (!array_key_exists(strtolower($case['class']), $classes)) {
                $results[$key] = 'NO CLASS ' . $case['class'];
                continue;
            }
            $class = $namespace . '\\' . $case['class'];
            exerciseCase(results: $results, key: $key, case: $case, class: $class, previousJson: $previousJson, everySurface: $index % 3 === 0);
            if ($case['kind'] === 'body' && preg_match('/^P(Inline|Component|Item)N\d+$/', $case['class']) === 1) {
                exerciseHandBuilt(results: $results, key: $key, class: $class, json: $case['json']);
            }
            $previousJson = $case['json'] ?? '{}';
        }
        foreach ($data['wire'] as $index => $wire) {
            exerciseWire(results: $results, key: 'wire ' . $index, wire: $wire, everySurface: $index % 4 === 0);
        }
        $lines = '';
        foreach ($results as $key => $result) {
            $lines .= $key . "\t" . $result . "\n";
        }
        file_put_contents($resultDirectory . '/' . $id . '.txt', $lines);
    }
}

function portableCommand(array $arguments): void
{
    [$spec, $outDirectory] = $arguments;
    $tester = new CommandTester(new GenerateDtoCommand());
    $exitCode = $tester->execute([
        '--file' => $spec,
        '--directory' => $outDirectory . '/Dto',
        '--namespace' => 'Portable\Dto',
        '--mode' => 'runtime',
        '--runtime-services-directory' => $outDirectory . '/Services',
        '--runtime-services-namespace' => 'Portable\Services',
        '--no-generator-version' => true,
    ]);
    echo json_encode(['exitCode' => $exitCode, 'display' => $tester->getDisplay()], JSON_THROW_ON_ERROR), "\n";
}

match ($command) {
    'generate' => generateCommand(array_slice($argv, 4)),
    'exercise' => exerciseCommand(array_slice($argv, 4)),
    'portable' => portableCommand(array_slice($argv, 4)),
    default => throw new InvalidArgumentException('unknown command ' . $command),
};
