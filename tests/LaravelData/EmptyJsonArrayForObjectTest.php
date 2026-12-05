<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\LaravelData;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;

/**
 * An empty JSON array for a `type: object` whose fields are all optional is refused on a property, one
 * object further down, as an object item and as the object member of a union — the raw body says it is a
 * list, as runtime mode reads it — and taken for the empty object only as the whole body, what
 * `postJson()` sends with no data. A non-empty list is refused everywhere. Driven through
 * `from($request)` with the RAW JSON body, the path laravel-data validates, and through
 * `validateAndCreate()`, which has no raw body and reads the decoded `[]` as `{}`.
 */
final class EmptyJsonArrayForObjectTest extends TestCase
{
    private string $outputDirectory = '';

    protected function setUp(): void
    {
        LaravelDataContainer::boot();
    }

    protected function tearDown(): void
    {
        if ($this->outputDirectory === '') {
            return;
        }

        $this->deleteRecursively($this->outputDirectory);
        $this->outputDirectory = '';
    }

    public function testAnEmptyJsonArrayIsRefusedForAnObjectBelowTheRoot(): void
    {
        $fqcn = $this->generate() . '\WidgetsPostRequest';

        foreach (['{"filters":{}}', '{"outer":{"inner":{}}}', '{"deep":[{}]}', '{"nested":{}}', '[]', '{"filters":{"colour":"red","size":2}}'] as $json) {
            $this->assertNull($this->errorsFor($fqcn, $json), $json);
        }
        foreach (['{"filters":[]}', '{"outer":{"inner":[]}}', '{"outer":[]}', '{"keyed":[]}', '{"either":[]}', '{"deep":[[]]}', '{"nested":[]}'] as $json) {
            $this->assertNotNull($this->errorsFor($fqcn, $json), $json);
        }
        $this->assertSame(['filters' => ['filters expects object, got array.']], $this->errorsFor($fqcn, '{"filters":[]}'));

        $dto = $fqcn::validateAndCreate(['filters' => []]);
        $this->assertInstanceOf($fqcn, $dto);
    }

    public function testANonEmptyJsonArrayIsStillRefusedForAnObject(): void
    {
        $fqcn = $this->generate() . '\WidgetsPostRequest';

        $this->assertSame(['filters' => ['filters expects object, got array.']], $this->errorsFor($fqcn, '{"filters":["red"]}'));
        $this->assertSame(['outer.inner' => ['outer.inner expects object, got array.']], $this->errorsFor($fqcn, '{"outer":{"inner":[1]}}'));
        $this->assertSame(['payload' => ['JSON body must be an object, got array.']], $this->errorsFor($fqcn, '[1]'));
        $this->assertNotNull($this->errorsFor($fqcn, '{"keyed":[1]}'));
        $this->assertNotNull($this->errorsFor($fqcn, '{"deep":[[1]]}'));
        $this->assertNotNull($this->errorsFor($fqcn, '{"nested":[1]}'));
        $this->assertNotNull($this->errorsFor($fqcn, '{"either":[1]}'));
    }

    /**
     * @return array<string, array<int, string>>|null
     */
    private function errorsFor(string $fqcn, string $json): ?array
    {
        /** @var array<string, array<int, string>>|null $errors */
        $errors = LaravelDataContainer::withRequest(
            json: $json,
            work: static function (Request $request) use ($fqcn): ?array {
                try {
                    $fqcn::from($request);

                    return null;
                } catch (ValidationException $exception) {
                    return $exception->errors();
                }
            },
        );

        return $errors;
    }

    private function generate(): string
    {
        $namespace = 'EmptyObject' . substr(md5((string)$this->name()), 0, 8);
        $this->outputDirectory = sys_get_temp_dir() . '/ld-empty-' . strtolower($namespace);
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }

        $optionalObject = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [
                    '/widgets' => [
                        'post' => [
                            'operationId' => 'widgetsSearch',
                            'requestBody' => [
                                'content' => ['application/json' => ['schema' => $optionalObject([
                                    'filters' => $optionalObject([
                                        'colour' => ['type' => 'string'],
                                        'size' => ['type' => 'integer'],
                                    ]),
                                    // `propertyNames` and `additionalProperties: false` are the interpreter's: it is asked too.
                                    'keyed' => ['type' => 'object', 'propertyNames' => ['pattern' => '^x'], 'additionalProperties' => false, 'properties' => ['xa' => ['type' => 'integer']]],
                                    'either' => ['oneOf' => [$optionalObject(['hue' => ['type' => 'string']]), ['type' => 'string']]],
                                    'deep' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'object']], ['type' => 'integer']]],
                                    'nested' => ['oneOf' => [['oneOf' => [['type' => 'object']]], ['type' => 'string']]],
                                    'outer' => $optionalObject([
                                        'inner' => $optionalObject(['tint' => ['type' => 'string']]),
                                    ]),
                                ])]],
                            ],
                            'responses' => ['200' => ['description' => 'ok']],
                        ],
                    ],
                ],
            ],
            outputDirectory: $this->outputDirectory,
            namespace: $namespace,
            mode: GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA,
        );

        $target = $this->outputDirectory;
        spl_autoload_register(static function (string $class) use ($target, $namespace): void {
            if (!str_starts_with($class, $namespace . '\\')) {
                return;
            }
            $file = $target . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        return $namespace;
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
