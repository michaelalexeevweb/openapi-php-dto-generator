<?php

declare(strict_types=1);

/**
 * Deserializes the requests of {@see DocCommentsStrippedTest} through the runtime services and prints, as
 * JSON, what each became: the class of every value it was built into, its wire form, or the refusal. Run
 * once with doc comments kept and once with `opcache.save_comments=0`; the two answers must be the same.
 *
 * Usage: php hydrate.php <generated directory> <namespace> <requests JSON file>
 */

use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $directory, $namespace, $requestsFile] = $argv;
spl_autoload_register(static function (string $class) use ($directory, $namespace): void {
    $prefix = $namespace . '\\';
    if (str_starts_with($class, $prefix) && is_file($file = $directory . '/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

$describe = static function (mixed $value) use (&$describe): mixed {
    if ($value instanceof BackedEnum) {
        return $value::class . '::' . $value->value;
    }
    if ($value instanceof DateTimeInterface) {
        return $value::class . '@' . $value->format('c');
    }
    if ($value instanceof GeneratedDtoInterface) {
        $fields = [];
        foreach ($value::getNormalizationMap() as $name => $row) {
            $fields[$name] = $describe($value->{$row['getter']}());
        }

        return ['class' => $value::class, 'fields' => $fields];
    }
    if (is_object($value)) {
        return ['class' => $value::class, 'fields' => array_map($describe, get_object_vars($value))];
    }
    if (is_array($value)) {
        return array_map($describe, $value);
    }

    return $value;
};

$deserializer = new DtoDeserializer();
/** @var array<string, array{class: class-string, uri: string, method: string, body: string|null}> $requests */
$requests = json_decode((string)file_get_contents($requestsFile), true, flags: JSON_THROW_ON_ERROR);
$outcomes = [];
foreach ($requests as $name => $request) {
    $httpRequest = Request::create(
        uri: $request['uri'],
        method: $request['method'],
        server: $request['body'] === null ? [] : ['CONTENT_TYPE' => 'application/json'],
        content: $request['body'],
    );
    try {
        $dto = $deserializer->deserialize($httpRequest, $request['class']);
        $outcomes[$name] = [
            'verdict' => 'built',
            'value' => $describe($dto),
            'json' => $dto instanceof GeneratedDtoInterface ? $dto->toJson() : null,
        ];
    } catch (Throwable $exception) {
        $outcomes[$name] = ['verdict' => 'refused', 'exception' => $exception::class, 'message' => $exception->getMessage()];
    }
}

echo json_encode(
    [
        // Asked of a file written a moment ago, as the DTOs are: OPcache caches it only when told to.
        'commentsKept' => (new ReflectionClass(DtoDeserializer::class))->getDocComment() !== false
            || (new ReflectionClass($requests[array_key_first($requests)]['class']))->getDocComment() !== false
            || array_filter(array_map(
                static fn(ReflectionProperty $property): bool => $property->getDocComment() !== false,
                (new ReflectionClass($requests[array_key_first($requests)]['class']))->getProperties(),
            )) !== [],
        'outcomes' => $outcomes,
    ],
    JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
);
