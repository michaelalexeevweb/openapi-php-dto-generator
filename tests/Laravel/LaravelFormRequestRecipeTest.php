<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;

/**
 * README.laravel's FormRequest ("One FormRequest base class instead of the generated ones"), read out of
 * the README and
 * driven through the real validator over generated DTOs: a plain body, a body that is a union with a
 * discriminator, and one without — each with a payload that passes AND one that fails, so a recipe that
 * accepts everything cannot pass.
 */
final class LaravelFormRequestRecipeTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-form-request-recipe';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outputDirectory . '/*/*.php') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->outputDirectory . '/*') ?: [] as $directory) {
            @rmdir($directory);
        }
        @rmdir($this->outputDirectory);
    }

    public function testAPlainBodyIsValidatedAndBuilt(): void
    {
        $namespace = $this->generate(namespace: 'RecipePlain', body: [
            'type' => 'object',
            'required' => ['title'],
            'properties' => [
                'title' => ['type' => 'string', 'minLength' => 3],
                'note' => ['type' => 'string'],
                'flags' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            ],
        ]);
        $dtoClass = $namespace . '\WidgetsPostRequest';

        $request = FormRequestRecipe::request(dtoClass: $dtoClass, json: '{"title":"abc","flags":{"a":1}}');
        $validator = FormRequestRecipe::validator($request);
        $this->assertSame([], $validator->errors()->all());
        $dto = $request->toDto();
        $this->assertInstanceOf($dtoClass, $dto);
        $this->assertSame('abc', $dto->getTitle());
        $this->assertFalse($dto->isNoteProvided());

        $this->assertSame(['title'], array_keys(FormRequestRecipe::validator(FormRequestRecipe::request(dtoClass: $dtoClass, json: '{"title":"a"}'))->errors()->toArray()));
        // The raw body reaches `withValidator()`: a JSON array where the schema says object is refused.
        $this->assertSame(
            expected: ['field "flags" must be of type object.'],
            actual: FormRequestRecipe::validator(FormRequestRecipe::request(dtoClass: $dtoClass, json: '{"title":"abc","flags":[1]}'))->errors()->all(),
        );
    }

    public function testABodyWithADiscriminatorIsBuiltAsTheVariantItNames(): void
    {
        $namespace = $this->generate(namespace: 'RecipeTagged', body: ['$ref' => '#/components/schemas/Shape'], schemas: [
            'Circle' => ['type' => 'object', 'required' => ['kind', 'radius'], 'properties' => ['kind' => ['type' => 'string'], 'radius' => ['type' => 'integer', 'minimum' => 1]]],
            'Square' => ['type' => 'object', 'required' => ['kind', 'side'], 'properties' => ['kind' => ['type' => 'string'], 'side' => ['type' => 'integer']]],
            'Shape' => [
                'oneOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['circle' => '#/components/schemas/Circle', 'square' => '#/components/schemas/Square']],
            ],
        ]);

        $request = FormRequestRecipe::request(dtoClass: $namespace . '\Shape', json: '{"kind":"square","side":2}');
        $this->assertSame([], FormRequestRecipe::validator($request)->errors()->all());
        $this->assertInstanceOf($namespace . '\Square', $request->toDto());

        $this->assertSame(['radius'], $this->failedKeys($namespace . '\Shape', '{"kind":"circle","radius":0}'));
        $this->assertSame(['kind'], $this->failedKeys($namespace . '\Shape', '{"kind":"triangle"}'));
    }

    public function testABodyThatIsAOneOfWithoutADiscriminatorTakesTheOneMemberItPasses(): void
    {
        $namespace = $this->generate(namespace: 'RecipeOneOf', body: ['$ref' => '#/components/schemas/Shape'], schemas: [
            'Circle' => ['type' => 'object', 'required' => ['radius'], 'properties' => ['radius' => ['type' => 'integer']]],
            'Square' => ['type' => 'object', 'required' => ['side'], 'properties' => ['side' => ['type' => 'integer']]],
            'Shape' => ['oneOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']]],
        ]);
        $this->assertSame(
            expected: ['oneOf' => [$namespace . '\Circle', $namespace . '\Square']],
            actual: constant($namespace . '\Shape::OPENAPI_UNION_MEMBERS'),
        );

        $request = FormRequestRecipe::request(dtoClass: $namespace . '\Shape', json: '{"side":4}');
        $this->assertSame([], FormRequestRecipe::validator($request)->errors()->all());
        $this->assertInstanceOf($namespace . '\Square', $request->toDto());

        $this->assertSame(
            expected: ['The payload matches none of Circle, Square.'],
            actual: FormRequestRecipe::validator(FormRequestRecipe::request(dtoClass: $namespace . '\Shape', json: '{"edge":1}'))->errors()->all(),
        );
        $this->assertSame(
            expected: ['The payload matches more than one of Circle, Square.'],
            actual: FormRequestRecipe::validator(FormRequestRecipe::request(dtoClass: $namespace . '\Shape', json: '{"radius":1,"side":1}'))->errors()->all(),
        );
    }

    public function testABodyThatIsAnAnyOfTakesTheFirstMemberItPasses(): void
    {
        $namespace = $this->generate(namespace: 'RecipeAnyOf', body: ['$ref' => '#/components/schemas/Shape'], schemas: [
            'Circle' => ['type' => 'object', 'required' => ['radius'], 'properties' => ['radius' => ['type' => 'integer']]],
            'Square' => ['type' => 'object', 'required' => ['side'], 'properties' => ['side' => ['type' => 'integer']]],
            'Shape' => ['anyOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']]],
        ]);

        $request = FormRequestRecipe::request(dtoClass: $namespace . '\Shape', json: '{"radius":1,"side":1}');
        $this->assertSame([], FormRequestRecipe::validator($request)->errors()->all());
        $this->assertInstanceOf($namespace . '\Circle', $request->toDto());
        $this->assertSame(['payload'], $this->failedKeys($namespace . '\Shape', '{"edge":1}'));
    }

    /**
     * @param class-string $dtoClass
     * @return list<string>
     */
    private function failedKeys(string $dtoClass, string $json): array
    {
        return array_keys(FormRequestRecipe::validator(FormRequestRecipe::request(dtoClass: $dtoClass, json: $json))->errors()->toArray());
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, array<string, mixed>> $schemas
     */
    private function generate(string $namespace, array $body, array $schemas = []): string
    {
        $target = $this->outputDirectory . '/' . $namespace;
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => ['/widgets' => ['post' => [
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $body]]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]]],
            ] + ($schemas === [] ? [] : ['components' => ['schemas' => $schemas]]),
            outputDirectory: $target,
            namespace: $namespace,
            mode: 'laravel',
        );
        spl_autoload_register(static function (string $class) use ($target, $namespace): void {
            $file = $target . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
                require_once $file;
            }
        });

        return $namespace;
    }
}
