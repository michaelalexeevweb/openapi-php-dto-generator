<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\LaravelData;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Spatie\LaravelData\Optional;

/**
 * laravel-data and the yii3 hydrator fill a `readOnly` property from a request, so a client could set
 * `id`. The class is the response too and keeps the property; the generator warns for every class a
 * request reaches, lists the names in `OPENAPI_READ_ONLY`, and the README recipe drops them.
 */
final class ReadOnlyInRequestTest extends TestCase
{
    private string $directory = '';

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            exec('rm -rf ' . escapeshellarg($this->directory));
        }
    }

    /** A warning for the body class and the class it nests, none for a class no request reaches. */
    #[DataProvider('modeProvider')]
    public function testEveryClassARequestReachesIsWarnedAbout(GenerationMode $mode, bool $warns): void
    {
        $command = new GenerateDtoCommand();
        $this->generate(command: $command, mode: $mode);

        $warnings = implode("\n", $command->getGenerationWarnings());
        foreach (['Widget' => '"id"', 'Part' => '"serial"'] as $class => $field) {
            $this->assertSame(
                expected: $warns,
                actual: str_contains($warnings, $class . ' reaches a request, and its readOnly property ' . $field),
                message: $warnings,
            );
        }
        $this->assertStringNotContainsString(needle: 'Report reaches a request', haystack: $warnings);
    }

    /**
     * @return iterable<string, array{GenerationMode, bool}>
     */
    public static function modeProvider(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode, in_array($mode, [GenerationMode::LaravelData, GenerationMode::Yii3], true)];
        }
    }

    /** The recipe, on the real package: the client's `id` and nested `serial` are not filled. */
    public function testTheRecipeDropsTheReadOnlyKeysBeforeHydration(): void
    {
        LaravelDataContainer::boot();
        $namespace = $this->generate(command: new GenerateDtoCommand(), mode: GenerationMode::LaravelData);
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        /** @var class-string $widget */
        $widget = $namespace . '\Widget';
        $part = $namespace . '\Part';
        $this->assertSame(expected: ['id'], actual: constant($widget . '::OPENAPI_READ_ONLY'));

        $body = (string)json_encode(['id' => 99, 'name' => 'n', 'part' => ['serial' => 'S1', 'size' => 2]]);
        $build = static function (bool $recipe) use ($widget, $part, $body): object {
            $request = Request::create(uri: '/widgets', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
            if ($recipe) {
                /** @var list<string> $own */
                $own = constant($widget . '::OPENAPI_READ_ONLY');
                /** @var list<string> $nested */
                $nested = constant($part . '::OPENAPI_READ_ONLY');
                $request->replace($request->except([...$own, ...array_map(static fn(string $name): string => 'part.' . $name, $nested)]));
            }
            Container::getInstance()->instance('request', $request);
            try {
                return $widget::from($request);
            } finally {
                Container::getInstance()->forgetInstance('request');
            }
        };

        $this->assertSame(expected: 99, actual: $build(false)->id, message: 'without the recipe the client sets it');
        $dto = $build(true);
        $this->assertInstanceOf(expected: Optional::class, actual: $dto->id);
        $this->assertSame(expected: ['name' => 'n', 'part' => ['size' => 2]], actual: $dto->toArray());
    }

    private function generate(GenerateDtoCommand $command, GenerationMode $mode): string
    {
        $this->directory = sys_get_temp_dir() . '/opg-readonly-' . bin2hex(random_bytes(6));
        $namespace = 'ReadOnly' . $mode->tag() . bin2hex(random_bytes(4));
        $widget = ['$ref' => '#/components/schemas/Widget'];
        $command->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1'],
                'paths' => ['/widgets' => ['post' => [
                    'operationId' => 'makeWidget',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $widget]]],
                    'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $widget]]]],
                ]]],
                'components' => ['schemas' => [
                    'Widget' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer', 'readOnly' => true],
                        'name' => ['type' => 'string'],
                        'part' => ['$ref' => '#/components/schemas/Part'],
                    ]],
                    'Part' => ['type' => 'object', 'properties' => [
                        'serial' => ['type' => 'string', 'readOnly' => true],
                        'size' => ['type' => 'integer'],
                    ]],
                    'Report' => ['type' => 'object', 'properties' => ['owner' => ['type' => 'string', 'readOnly' => true]]],
                ]],
            ],
            outputDirectory: $this->directory,
            namespace: $namespace,
            mode: $mode->value,
        );

        return $namespace;
    }
}
