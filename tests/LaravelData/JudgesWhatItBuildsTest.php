<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\LaravelData;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Laravel\LaravelJudgesWhatItBuildsTest;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * What the validator judges is what laravel-data builds. `from($request)` validates and builds the request's
 * `all()` — the JSON body with every query key it lacks merged in, after middleware rewrote its strings. Judged
 * over the untouched raw body instead, a query key reached the Data class unchecked (a TypeError, a value under
 * `minLength`), and a body middleware had touched lost its JSON shapes to the judge.
 */
final class JudgesWhatItBuildsTest extends TestCase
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

    public function testAQueryKeyMergedIntoTheBodyIsJudged(): void
    {
        $fqcn = $this->generate(LaravelJudgesWhatItBuildsTest::orderSchemas(), 'Order');
        $body = '{"pet":{"kind":"cat","lives":3}}';

        $errors = $this->errorsFor(fqcn: $fqcn, uri: '/a?node[v]=abc', json: $body);
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('node.v', $errors);

        foreach (['/a?pets=zzz', '/a?pets[0][kind]=dog&pets[0][bark]=1', '/a?pets[1][kind]=dog&pets[1][bark]=woof', '/a?opt[kind]=cat', '/a?node=abc'] as $uri) {
            $this->assertNotNull($this->errorsFor(fqcn: $fqcn, uri: $uri, json: $body), $uri . ' must be refused');
        }
        $this->assertNotNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"pet":{"kind":"cat","lives":3},"pets":{}}'));

        $this->assertNull($this->errorsFor(fqcn: $fqcn, uri: '/a?pets[0][kind]=dog&pets[0][bark]=woof', json: $body));
        $this->assertNull($this->errorsFor(fqcn: $fqcn, uri: '/a?pet[kind]=dog', json: $body));
        $this->assertNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"pet":{"kind":"cat","lives":3},"node":{}}'));
    }

    public function testStringsRewrittenByMiddlewareAreJudgedAsRewritten(): void
    {
        $fqcn = $this->generate(
            schemas: [
                'Profile' => [
                    'type' => 'object',
                    'required' => ['nick'],
                    'properties' => [
                        'nick' => ['type' => 'string'],
                        'bio' => ['type' => 'string', 'maxLength' => 3],
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1]],
                        'box' => ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]],
                    ],
                ],
            ],
            rootClass: 'Profile',
        );

        $errors = $this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"nick":""}', middleware: true);
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('nick', $errors);
        $this->assertNotNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"nick":"a","tags":["  "]}', middleware: true));
        $this->assertNotNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"nick":"a","bio":"   abcd"}', middleware: true));
        // The body middleware touched still says which value was a JSON object, and which a string.
        $this->assertNotNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"nick":" a ","box":{"n":"5"}}', middleware: true));
        $this->assertNotNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"nick":" a ","tags":{"0":"x"}}', middleware: true));

        $this->assertNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"nick":" a ","bio":" ab ","tags":[" x "],"box":{"n":5}}', middleware: true));
    }

    /**
     * laravel-data builds a mapped property from its PHP name when the body sent that name alone: the value is
     * judged under the wire name it stands for.
     */
    public function testAPropertySentByItsPhpNameIsJudgedUnderItsWireName(): void
    {
        $fqcn = $this->generate(['Card' => ['type' => 'object', 'properties' => ['first_name' => ['type' => 'string', 'maxLength' => 3], 'n' => ['type' => 'integer']]]], 'Card');

        $this->assertSame(['first_name' => ['field "first_name" length must be at most 3 characters.']], $this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"firstName":"toolong"}'));
        $this->assertNotNull($this->errorsFor(fqcn: $fqcn, uri: '/a?firstName=toolong', json: '{"n":1}'));
        $this->assertNotNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"first_name":"toolong"}'));
        $this->assertNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"firstName":"ab"}'));
        $this->assertNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"first_name":"ab","n":1}'));
        $this->assertNull($this->errorsFor(fqcn: $fqcn, uri: '/a', json: '{"first_name":" ab ","n":1}', middleware: true));
    }

    /**
     * @return array<string, array<int, string>>|null
     */
    private function errorsFor(string $fqcn, string $uri, string $json, bool $middleware = false): ?array
    {
        $container = Container::getInstance();
        $request = Request::create(uri: $uri, method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json);
        if ($middleware) {
            $request->json()->replace(self::trimmed($request->json()->all()));
        }
        $container->instance('request', $request);

        try {
            $fqcn::from($request);

            return null;
        } catch (ValidationException $exception) {
            return $exception->errors();
        } catch (Throwable $exception) {
            $this->fail($uri . ' ' . $json . ' threw instead of failing validation: ' . $exception::class . ' ' . $exception->getMessage());
        } finally {
            $container->forgetInstance('request');
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function trimmed(array $data): array
    {
        return array_map(
            callback: static function (mixed $value): mixed {
                if (is_array($value)) {
                    return self::trimmed($value);
                }
                if (!is_string($value)) {
                    return $value;
                }
                $trimmed = trim($value);

                return $trimmed === '' ? null : $trimmed;
            },
            array: $data,
        );
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     */
    private function generate(array $schemas, string $rootClass): string
    {
        $namespace = 'LdJudged' . substr(md5((string)$this->name()), 0, 8);
        $this->outputDirectory = sys_get_temp_dir() . '/ld-judged-' . strtolower($namespace);
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [
                    '/a' => [
                        'post' => [
                            'operationId' => 'post' . $rootClass,
                            'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $rootClass]]]],
                            'responses' => ['200' => ['description' => 'ok']],
                        ],
                    ],
                ],
                'components' => ['schemas' => $schemas],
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

        return $namespace . '\\' . $rootClass;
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
