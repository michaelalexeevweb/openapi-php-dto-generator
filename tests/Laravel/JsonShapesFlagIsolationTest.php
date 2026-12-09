<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A Laravel-mode DTO that reads the raw JSON shapes keeps one process-wide flag, `openApiJsonShapesKnown`:
 * "every JSON object of this payload is a `\stdClass`, so a PHP array is a JSON array". It is the only
 * static a generated DTO holds, and it carries a fact about ONE request.
 *
 * It used to stay raised while the errors were REPORTED, and reporting one goes through the translator —
 * a file load, which a coroutine runtime (Swoole with file hooks) may suspend on. Another request of the
 * same class running in between left the flag lowered, and the first request then judged the rest of its
 * payload as if its shapes were unknown: a JSON array went through as an object. The translator below
 * plays that second request at exactly that point.
 *
 * Now the flag is up only while the interpreter runs — no I/O, no callback — and every error is reported
 * after it is down again; a `finally` lowers it even when a check throws.
 */
final class JsonShapesFlagIsolationTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-laravel-flag';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->outputDirectory);
    }

    public function testARequestReportedInBetweenDoesNotChangeHowTheRestOfThePayloadIsJudged(): void
    {
        $object = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];
        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/widgets' => [
                    'post' => [
                        'operationId' => 'widgetsCreate',
                        'requestBody' => [
                            'content' => ['application/json' => ['schema' => $object([
                                // Its error is one the rule map has no rule for, so it is reported through
                                // `addFailure()` — and so through the translator.
                                'cond' => $object(['kind' => ['type' => 'string']]) + [
                                    'if' => ['properties' => ['kind' => ['const' => 'x']], 'required' => ['kind']],
                                    'then' => ['required' => ['extra']],
                                ],
                                // Below a union, only the interpreter asks `type: object`, and only the flag
                                // tells it that `[1]` was a JSON array.
                                'deep' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'object']], ['type' => 'integer']]],
                                // And a constraint on the whole body, judged inside the same window.
                            ]) + ['minProperties' => 1]]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ], outputDirectory: $this->outputDirectory, namespace: 'LvFlagIsolation', mode: 'laravel');

        if (!class_exists(FormRequest::class)) {
            require_once __DIR__ . '/Stub/form-request.php';
        }
        $files = glob($this->outputDirectory . '/*.php') ?: [];
        // The FormRequest names the DTO, so the DTOs go first.
        usort($files, static fn(string $a, string $b): int => (int)str_ends_with($a, 'FormRequest.php') <=> (int)str_ends_with($b, 'FormRequest.php'));
        foreach ($files as $file) {
            require_once $file;
        }

        $interleaving = new InterleavingTranslator(new ArrayLoader(), 'en');
        $factory = new Factory($interleaving);
        $verdict = static function (string $json) use ($factory): array {
            /** @var array<string, mixed> $payload */
            $payload = (array)json_decode($json, true);
            $formRequest = \LvFlagIsolation\WidgetsPostRequestFormRequest::create(
                uri: '/widgets',
                method: 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: $json,
            );

            /** @var array<string, mixed> $rules */
            $rules = $formRequest->rules();
            $validator = $factory->make($payload, $rules);
            $formRequest->withValidator($validator);

            /** @var array<int, string> $errors */
            $errors = $validator->errors()->all();

            return $errors;
        };

        $alone = $verdict('{"cond":{"kind":"x"},"deep":[[1]]}');
        // Each half alone, and the payload that passes.
        $this->assertSame(['field "deep"[0] must be of type object.'], $verdict('{"deep":[[1]]}'));
        $this->assertSame(['field "cond".extra is required.'], $verdict('{"cond":{"kind":"x"}}'));
        $this->assertSame([], $verdict('{"cond":{"kind":"x","extra":1},"deep":[{}]}'));
        $this->assertSame(['field "cond".extra is required.', 'field "deep"[0] must be of type object.'], $alone);
        $this->assertSame(['payload must have at least 1 property.'], $verdict('{}'));

        // Both, with another request validated at the moment the first error is reported.
        $interleaving->onFirstLookup = static fn(): array => $verdict('{"deep":[{}]}');
        $interleaved = $verdict('{"cond":{"kind":"x"},"deep":[[1]]}');

        // 5.0: the body is judged whole by `openApiJudgeWire()`, and its messages are added as the validator
        // wrote them — no translator lookup, so no point at which another request can run in between. Should
        // one ever come back, the request run there must not change the verdict.
        $this->assertSame($alone, $interleaved);
        // And the flags are down once a request is judged.
        foreach (['openApiJsonShapesKnown', 'openApiScalarsFromStrings'] as $flag) {
            $property = new ReflectionProperty(\LvFlagIsolation\WidgetsPostRequest::class, $flag);
            $this->assertFalse($property->getValue(), $flag . ' stays raised after the request');
        }
    }
}

/**
 * Runs a callback the first time a message is looked up — the point at which a coroutine runtime may
 * suspend a request and run another one.
 */
final class InterleavingTranslator extends Translator
{
    public ?Closure $onFirstLookup = null;
    public bool $interleaved = false;

    /**
     * @param array<string, mixed> $replace
     * @param mixed $key
     * @param null|mixed $locale
     * @param mixed $fallback
     */
    public function get($key, array $replace = [], $locale = null, $fallback = true)
    {
        $callback = $this->onFirstLookup;
        if ($callback !== null) {
            $this->onFirstLookup = null;
            $callback();
            $this->interleaved = true;
        }

        return parent::get($key, $replace, $locale, $fallback);
    }
}
