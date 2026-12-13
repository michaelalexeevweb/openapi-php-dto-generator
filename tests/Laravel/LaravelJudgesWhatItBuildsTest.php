<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use Illuminate\Http\Request;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * What the validator judges is what `fromValidated()` builds. Laravel validates `Request::all()` — the JSON
 * body with every query key it lacks merged in, after middleware (`TrimStrings`, `ConvertEmptyStringsToNull`)
 * rewrote its strings — and `validated()` hands exactly that on. Judged over the untouched raw body instead,
 * a query key reached the DTO unchecked (a TypeError, a value under `minLength`) and a trimmed string was
 * refused for the spaces `validated()` no longer held.
 */
final class LaravelJudgesWhatItBuildsTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-laravel-judges-what-it-builds';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outputDirectory . '/*') ?: [] as $entry) {
            foreach (glob($entry . '/*.php') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($entry);
        }
        @rmdir($this->outputDirectory);
    }

    public function testAQueryKeyMergedIntoTheBodyIsJudged(): void
    {
        $fqcn = $this->generate(key: 'query-merged', schemas: self::orderSchemas(), rootClass: 'Order');
        $body = '{"pet":{"kind":"cat","lives":3}}';

        $node = $this->validate(fqcn: $fqcn, uri: '/a?node[v]=abc', json: $body);
        $this->assertTrue($node->fails());
        $this->assertTrue($node->errors()->has('node.v'), json_encode($node->errors()->toArray()) ?: '');

        $this->assertRefused(fqcn: $fqcn, uri: '/a?pets=zzz', json: $body);
        $this->assertRefused(fqcn: $fqcn, uri: '/a?pets[0][kind]=dog&pets[0][bark]=1', json: $body);
        $this->assertRefused(fqcn: $fqcn, uri: '/a?pets[1][kind]=dog&pets[1][bark]=woof', json: $body);
        $this->assertRefused(fqcn: $fqcn, uri: '/a?opt[kind]=cat', json: $body);
        $this->assertRefused(fqcn: $fqcn, uri: '/a?node=abc', json: $body);

        // A query key the body lacks is part of the payload Laravel validates: a conforming one is built.
        $dto = $this->assertBuilt(fqcn: $fqcn, uri: '/a?pets[0][kind]=dog&pets[0][bark]=woof', json: $body);
        $this->assertSame('{"pet":{"kind":"cat","lives":3},"pets":[{"kind":"dog","bark":"woof"}]}', json_encode($dto));
        // The body wins over the query for a key both name, as `Request::all()` merges them.
        $dto = $this->assertBuilt(fqcn: $fqcn, uri: '/a?pet[kind]=dog', json: $body);
        $this->assertSame('{"pet":{"kind":"cat","lives":3}}', json_encode($dto));
        // The raw body still says which value was a JSON object: `{}` for a list is refused.
        $this->assertRefused(fqcn: $fqcn, uri: '/a', json: '{"pet":{"kind":"cat","lives":3},"pets":{}}');
        $this->assertBuilt(fqcn: $fqcn, uri: '/a', json: '{"pet":{"kind":"cat","lives":3},"node":{}}');
    }

    public function testStringsRewrittenByMiddlewareAreJudgedAsRewritten(): void
    {
        $fqcn = $this->generate(
            key: 'middleware',
            schemas: [
                'Profile' => [
                    'type' => 'object',
                    'required' => ['nick'],
                    'properties' => [
                        'nick' => ['type' => 'string'],
                        'bio' => ['type' => 'string', 'maxLength' => 3],
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1]],
                    ],
                ],
            ],
            rootClass: 'Profile',
        );

        $nick = $this->validate(fqcn: $fqcn, uri: '/a', json: '{"nick":""}', middleware: true);
        $this->assertTrue($nick->fails());
        $this->assertTrue($nick->errors()->has('nick'));
        $this->assertRefused(fqcn: $fqcn, uri: '/a', json: '{"nick":"a","tags":["  "]}', middleware: true);
        $this->assertRefused(fqcn: $fqcn, uri: '/a', json: '{"nick":"a","bio":"   abcd"}', middleware: true);

        $dto = $this->assertBuilt(fqcn: $fqcn, uri: '/a', json: '{"nick":" a ","bio":" ab ","tags":[" x "]}', middleware: true);
        $this->assertSame('{"nick":"a","bio":"ab","tags":["x"]}', json_encode($dto));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function orderSchemas(): array
    {
        return [
            'Order' => [
                'type' => 'object',
                'required' => ['pet'],
                'properties' => [
                    'pet' => ['$ref' => '#/components/schemas/Pet'],
                    'pets' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Pet']],
                    'node' => ['$ref' => '#/components/schemas/Node'],
                    'opt' => ['anyOf' => [['$ref' => '#/components/schemas/Cat'], ['type' => 'null']]],
                ],
            ],
            'Pet' => [
                'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']],
            ],
            'Cat' => ['type' => 'object', 'required' => ['kind', 'lives'], 'properties' => ['kind' => ['type' => 'string'], 'lives' => ['type' => 'integer', 'maximum' => 9]]],
            'Dog' => ['type' => 'object', 'required' => ['kind', 'bark'], 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'string', 'minLength' => 2]]],
            'Node' => ['type' => 'object', 'properties' => ['v' => ['type' => 'integer'], 'next' => ['$ref' => '#/components/schemas/Node']]],
        ];
    }

    /**
     * @param class-string $fqcn
     */
    private function assertRefused(string $fqcn, string $uri, string $json, bool $middleware = false): void
    {
        try {
            $refused = $this->validate(fqcn: $fqcn, uri: $uri, json: $json, middleware: $middleware)->fails();
        } catch (Throwable $exception) {
            $this->fail($uri . ' ' . $json . ' threw instead of failing validation: ' . $exception->getMessage());
        }
        $this->assertTrue($refused, $uri . ' ' . $json . ' must be refused');
    }

    /**
     * @param class-string $fqcn
     */
    private function assertBuilt(string $fqcn, string $uri, string $json, bool $middleware = false): object
    {
        $validator = $this->validate(fqcn: $fqcn, uri: $uri, json: $json, middleware: $middleware);
        $this->assertFalse($validator->fails(), $uri . ' ' . $json . ': ' . (json_encode($validator->errors()->toArray()) ?: ''));
        $dto = call_user_func([$fqcn, 'fromValidated'], $validator->validated());
        $this->assertIsObject($dto);

        return $dto;
    }

    /**
     * The request as Laravel validates it: `all()`, and with `$middleware` the JSON bag rewritten the way the
     * default stack's `TrimStrings` and `ConvertEmptyStringsToNull` rewrite it, the raw body untouched.
     *
     * @param class-string $fqcn
     */
    private function validate(string $fqcn, string $uri, string $json, bool $middleware = false): Validator
    {
        $request = Request::create(uri: $uri, method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json);
        if ($middleware) {
            $request->json()->replace(self::trimmed($request->json()->all()));
        }
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make($request->all(), $rules);
        call_user_func([$fqcn, 'withValidator'], $validator, $request->getContent());

        return $validator;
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
     * @return class-string
     */
    private function generate(string $key, array $schemas, string $rootClass): string
    {
        $namespace = 'LvJudged' . substr(md5($key), 0, 10);
        $target = $this->outputDirectory . '/' . $namespace;
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }
        (new GenerateDtoCommand())->generateFromArray(
            openApi: ['openapi' => '3.1.0', 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => $schemas]],
            outputDirectory: $target,
            namespace: $namespace,
            mode: 'laravel',
        );
        spl_autoload_register(static function (string $class) use ($target, $namespace): void {
            if (!str_starts_with($class, $namespace . '\\')) {
                return;
            }
            $file = $target . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        /** @var class-string $fqcn */
        $fqcn = $namespace . '\\' . $rootClass;

        return $fqcn;
    }
}
