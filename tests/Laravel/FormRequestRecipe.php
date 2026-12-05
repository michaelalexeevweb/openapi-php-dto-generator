<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\Factory as FactoryContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;
use OpenapiPhpDtoGenerator\Tests\Recipe\ReadmeRecipe;

/**
 * The FormRequest README.laravel.md offers instead of the generated ones ("One FormRequest base class
 * instead of the generated ones"), read out of the README, with the one-method subclass an application writes per DTO — and
 * driven the way the framework's `validateResolved()` drives it: `rules()` and `withValidator()` on a
 * validator of `validationData()`, then `toDto()`.
 *
 * `laravel/framework` is not a dev dependency, so the base class is the stub where the real one is absent.
 */
final class FormRequestRecipe
{
    /** @var array<class-string, class-string<FormRequest>> DTO => its subclass */
    private static array $subclasses = [];

    /**
     * A request for one DTO, with the container the framework hands it (the validator factory bound) and,
     * for a path, the route that matched it.
     *
     * @param class-string $dtoClass
     * @param array<string, string> $server
     * @param array<string, string> $cookies
     */
    public static function request(
        string $dtoClass,
        string $json = '',
        string $uri = '/',
        string $method = 'POST',
        ?string $routeUri = null,
        array $server = ['CONTENT_TYPE' => 'application/json'],
        array $cookies = [],
    ): FormRequest {
        $class = self::subclassFor($dtoClass);
        $request = $class::create(uri: $uri, method: $method, cookies: $cookies, server: $server, content: $json);
        $container = new Container();
        $container->instance(FactoryContract::class, self::factory());
        $request->setContainer($container);
        if ($routeUri !== null) {
            $route = new Route(methods: [$method], uri: $routeUri, action: []);
            $route->bind($request);
            $request->setRouteResolver(static fn(): Route => $route);
        }

        return $request;
    }

    /**
     * The validator the framework runs for the request, with `withValidator()` applied; once it has run,
     * `toDto()` reads it.
     */
    public static function validator(FormRequest $request): Validator
    {
        $validator = self::factory()->make($request->validationData(), $request->rules());
        $request->withValidator($validator);
        $validator->passes();
        $request->setValidator($validator);

        return $validator;
    }

    public static function factory(): Factory
    {
        return new Factory(new Translator(new ArrayLoader(), 'en'));
    }

    /**
     * @param class-string $dtoClass
     * @return class-string<FormRequest>
     */
    private static function subclassFor(string $dtoClass): string
    {
        if (!array_key_exists($dtoClass, self::$subclasses)) {
            if (!class_exists(FormRequest::class)) {
                require_once __DIR__ . '/Stub/form-request.php';
            }
            $base = ReadmeRecipe::load(
                readme: 'README.laravel.md',
                heading: '### One FormRequest base class instead of the generated ones',
                className: 'OpenApiFormRequest',
            );
            $short = 'RecipeFormRequest' . count(self::$subclasses);
            eval(sprintf(
                'namespace OpenapiPhpDtoGenerator\Tests\Laravel\Recipe; final class %s extends \%s { protected function dtoClass(): string { return %s; } }',
                $short,
                $base,
                var_export($dtoClass, true),
            ));
            /** @var class-string<FormRequest> $subclass */
            $subclass = 'OpenapiPhpDtoGenerator\Tests\Laravel\Recipe\\' . $short;
            self::$subclasses[$dtoClass] = $subclass;
        }

        return self::$subclasses[$dtoClass];
    }
}
