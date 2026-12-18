<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\Factory as FactoryContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The generated `<Dto>FormRequest` and its option, end to end through the console command: laravel mode
 * writes one beside a request payload by default, `--no-laravel-form-request` writes none, another mode
 * warns that the option means nothing there — and the FormRequest that was written validates a payload
 * through the real `illuminate/validation` validator, refusing a bad one, and hands back the DTO.
 *
 * 3.0 development builds removed the FormRequest and failed on the option; this pins its return.
 */
final class LaravelFormRequestOptionTest extends TestCase
{
    private const string SPEC = <<<'YAML'
        openapi: 3.0.3
        info:
          title: Widgets
          version: 1.0.0
        paths:
          /api/catalog/widgets:
            post:
              requestBody:
                content:
                  application/json:
                    schema:
                      type: object
                      required: [name]
                      properties:
                        name:
                          type: string
                          minLength: 3
                        count:
                          type: integer
                          minimum: 1
              responses:
                '200':
                  description: OK
        YAML;

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-form-request-option';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
        file_put_contents($this->outputDirectory . '/spec.yaml', self::SPEC);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outputDirectory . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                foreach (glob($entry . '/*') ?: [] as $nested) {
                    @unlink($nested);
                }
                @rmdir($entry);
                continue;
            }
            @unlink($entry);
        }
        @rmdir($this->outputDirectory);
    }

    public function testTheFormRequestIsGeneratedByDefaultAndValidatesThroughTheRealValidator(): void
    {
        $namespace = 'LvFormRequestOptionOn';
        $tester = $this->generate(directory: 'on', options: ['--namespace' => $namespace]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $listed = scandir($this->outputDirectory . '/on');
        $this->assertIsArray($listed);
        $this->assertContains('ApiCatalogWidgetsPostRequest.php', $listed);
        $this->assertContains('ApiCatalogWidgetsPostRequestFormRequest.php', $listed);
        $this->assertStringNotContainsString('laravel-form-request', $tester->getDisplay());

        if (!class_exists(FormRequest::class)) {
            // `laravel/framework` is not a dependency of this package; the stub is a Laravel `Request`.
            require_once __DIR__ . '/Stub/form-request.php';
        }
        require_once $this->outputDirectory . '/on/ApiCatalogWidgetsPostRequest.php';
        require_once $this->outputDirectory . '/on/ApiCatalogWidgetsPostRequestFormRequest.php';
        /** @var class-string<FormRequest> $formRequestClass */
        $formRequestClass = $namespace . '\ApiCatalogWidgetsPostRequestFormRequest';

        [$request, $validator] = $this->validate(formRequestClass: $formRequestClass, json: '{"name":"Sprocket","count":2}');
        $this->assertFalse($validator->fails(), (string)json_encode($validator->errors()->toArray()));
        $request->setValidator($validator);
        $dto = $request->toDto();
        $this->assertInstanceOf($namespace . '\ApiCatalogWidgetsPostRequest', $dto);
        $this->assertSame('Sprocket', $dto->getName());
        $this->assertSame(2, $dto->getCount());

        [, $refused] = $this->validate(formRequestClass: $formRequestClass, json: '{"name":"ab","count":0}');
        $this->assertTrue($refused->fails());
        $this->assertSame(['name', 'count'], array_keys($refused->errors()->toArray()));

        // The raw body goes to `withValidator()`: `"2"` is a string on the wire, not an integer.
        [, $stringCount] = $this->validate(formRequestClass: $formRequestClass, json: '{"name":"Sprocket","count":"2"}');
        $this->assertSame(['count'], array_keys($stringCount->errors()->toArray()));
    }

    public function testNoLaravelFormRequestWritesTheDtosOnly(): void
    {
        $tester = $this->generate(directory: 'off', options: ['--namespace' => 'LvFormRequestOptionOff', '--no-laravel-form-request' => true]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        // The DTO and the traits it uses: the interpreter that judges its body, and the wire format where
        // the blank-string rule and `jsonSerialize()` live.
        $this->assertSame(['.', '..', 'ApiCatalogWidgetsPostRequest.php', 'OpenApiLaravelFormatChecks.php', 'OpenApiLaravelKeywordChecks.php', 'OpenApiLaravelValidation.php', 'OpenApiLaravelWireFormat.php'], scandir($this->outputDirectory . '/off'));
        $dto = (string)file_get_contents($this->outputDirectory . '/off/ApiCatalogWidgetsPostRequest.php');
        $this->assertStringNotContainsString('ApiCatalogWidgetsPostRequestFormRequest', $dto);
        $this->assertStringContainsString('ApiCatalogWidgetsPostRequest::fromValidated($validator->validate());', $dto);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('otherModeProvider')]
    public function testTheOptionInAnotherModeIsIgnoredWithAWarning(string $mode, array $options, string $spelling): void
    {
        $tester = $this->generate(directory: 'other-' . $mode, options: ['--mode' => $mode, ...$options]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString(
            needle: 'Option ' . $spelling . ' is ignored with --mode=' . $mode . ': only laravel mode generates a FormRequest.',
            haystack: (string)preg_replace('/\s+/', ' ', $tester->getDisplay()),
        );
        $listed = scandir($this->outputDirectory . '/other-' . $mode);
        $this->assertIsArray($listed);
        $this->assertSame([], array_values(array_filter($listed, static fn(string $file): bool => str_contains($file, 'FormRequest'))));
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function otherModeProvider(): iterable
    {
        yield 'asked for in symfony mode' => ['symfony', ['--laravel-form-request' => true], '--laravel-form-request'];
        yield 'turned off in laravel-data mode' => ['laravel-data', ['--no-laravel-form-request' => true], '--no-laravel-form-request'];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function generate(string $directory, array $options): CommandTester
    {
        $application = new Application();
        $command = new GenerateDtoCommand();
        $application->addCommand($command);
        $tester = new CommandTester($command);
        $tester->execute([
            '--file' => $this->outputDirectory . '/spec.yaml',
            '--directory' => $this->outputDirectory . '/' . $directory,
            '--mode' => 'laravel',
            ...$options,
        ]);

        return $tester;
    }

    /**
     * The FormRequest driven the way the framework's `validateResolved()` drives it: its `rules()` and
     * `withValidator()` on a validator of its `validationData()`.
     *
     * @param class-string<FormRequest> $formRequestClass
     * @return array{0: FormRequest, 1: \Illuminate\Validation\Validator}
     */
    private function validate(string $formRequestClass, string $json): array
    {
        $factory = new Factory(new Translator(new ArrayLoader(), 'en'));
        $container = new Container();
        $container->instance(FactoryContract::class, $factory);
        $request = $formRequestClass::create(
            uri: '/api/catalog/widgets',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $json,
        );
        $request->setContainer($container);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$request, 'rules']);
        $validator = $factory->make($request->validationData(), $rules);
        call_user_func([$request, 'withValidator'], $validator);

        return [$request, $validator];
    }
}
