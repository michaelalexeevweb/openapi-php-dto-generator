<?php

declare(strict_types=1);

// Runtime DTOs and the runtime services as an application holds them after `--runtime-services-directory`:
// `<root>/Dto` (namespace `Portable\Dto`) and `<root>/Services` (`Portable\Services`), with the vendor
// packages but WITHOUT this package. The two may come from different versions — that is the point.
//
//   php portable-run.php schemas <root> <vendor>              class => its getOpenApiSchema(), as JSON
//   php portable-run.php run <root> <vendor> <payloads.json>  one line per class, payload and surface
//
// `run` ends with a line `ASKED<TAB><json>`: the classes of this package something asked for (none expected).

use Symfony\Component\HttpFoundation\Request;

[, $command, $root, $vendor] = $argv;
(require __DIR__ . '/side-autoload.php')($vendor, null, [
    'Portable\Dto\\' => $root . '/Dto',
    'Portable\Services\\' => $root . '/Services',
]);

$asked = [];
spl_autoload_register(static function (string $class) use (&$asked): void {
    if (str_starts_with($class, 'OpenapiPhpDtoGenerator\\')) {
        $asked[] = $class;
    }
});

/**
 * @return list<class-string>
 */
function portableDtoClasses(string $root): array
{
    $classes = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/Dto', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $relative = substr($file->getPathname(), strlen($root . '/Dto/'), -4);
            $class = 'Portable\Dto\\' . str_replace('/', '\\', $relative);
            if (class_exists($class) && is_a($class, 'Portable\Services\GeneratedDtoInterface', true) && method_exists($class, 'getOpenApiSchema')) {
                $classes[] = $class;
            }
        }
    }
    sort($classes);

    return $classes;
}

function portableOutcome(callable $call): string
{
    try {
        $plain = static fn(mixed $value): mixed => is_object($value)
            ? ['@class' => $value::class, '@value' => (new Portable\Services\DtoNormalizer())->toArray($value)]
            : $value;
        $value = $call();
        $text = 'OK ' . json_encode(is_array($value) ? array_map($plain, $value) : $plain($value), JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (Throwable $throwable) {
        $text = 'EXC ' . $throwable::class . ': ' . $throwable->getMessage();
        if (method_exists($throwable, 'violations')) {
            $violations = array_map(
                callback: static fn(object $violation): string => $violation->error->name . '@' . $violation->subject . ':' . json_encode($violation->params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                array: $throwable->violations(),
            );
            $text .= ' || ' . implode(' | ', $violations);
        }
    }

    return str_replace(["\r", "\n"], ['\r', '\n'], $text);
}

if ($command === 'schemas') {
    $schemas = [];
    foreach (portableDtoClasses($root) as $class) {
        $schemas[$class] = $class::getOpenApiSchema();
    }
    echo json_encode($schemas, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} elseif ($command === 'run') {
    /** @var array<class-string, list<string>> $payloads */
    $payloads = json_decode((string)file_get_contents($argv[4]), true, 512, JSON_THROW_ON_ERROR);
    foreach ($payloads as $class => $jsons) {
        foreach ($jsons as $index => $json) {
            $key = $class . ' #' . $index;
            echo $key, " value\t", portableOutcome(static fn(): mixed => (new Portable\Services\DtoDeserializer())->deserializeValue(json_decode($json, true), $class)), "\n";
            $body = static fn(string $contentType, string $content): Request => Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => $contentType], content: $content);
            echo $key, " body\t", portableOutcome(static fn(): mixed => (new Portable\Services\DtoDeserializer())->deserialize($body('application/json', $json), $class)), "\n";
            echo $key, " collection\t", portableOutcome(static fn(): array => (new Portable\Services\DtoDeserializer())->deserializeCollection($body('application/json', '[' . $json . ',' . $json . ']'), $class)), "\n";
            echo $key, " stream\t", portableOutcome(static function () use ($body, $json, $class): array {
                $items = [];
                $stream = (new Portable\Services\DtoDeserializer())->deserializeStream($body('application/x-ndjson', $json . "\n" . $json), $class);
                foreach ($stream as $item) {
                    $items[] = $item;
                }

                return $items;
            }), "\n";
        }
    }
    echo "ASKED\t", json_encode(array_values(array_unique($asked)), JSON_THROW_ON_ERROR), "\n";
} else {
    throw new InvalidArgumentException('unknown command ' . $command);
}
