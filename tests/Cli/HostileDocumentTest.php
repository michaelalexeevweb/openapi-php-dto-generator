<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use LogicException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * Documents written to attack the generator (5.3.14), each run through the real command:
 *
 * - a reserved keyword (`x-php-schema-of`) reached only through a `$ref` into a place the strip did not
 *   look — under an extension, inside a `default` — named an application class the runtime services then
 *   asked for its schema, a static call into a class of the document's choosing;
 * - a `$ref` read any YAML file beside the spec — a framework's `secrets.yaml` — into the generated code, and
 *   then any configuration file whose root named one keyword of a document (`$schema`, `definitions`, …);
 * - compositions that name the next component twice, thirty deep, held the generator for hours — and in any
 *   spelling of the reference the count did not follow, or under `patternProperties`, for seconds to minutes;
 * - a `!!binary` name, a NUL byte in a `$ref`, a schema named like a class the emitted code imports and a
 *   discriminator called `this` ended in an uncaught exception or in files that never loaded.
 */
final class HostileDocumentTest extends TestCase
{
    private const string HEAD = "openapi: 3.1.0\ninfo: {title: t, version: '1'}\n";

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-hostile-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/out', 0o755, true);
        CallStaticWidgetFacade::$calls = [];
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    public function testAReservedKeywordBehindAPointerIntoAnExtensionNamesNoClass(): void
    {
        $facade = CallStaticWidgetFacade::class;
        $this->write('spec.yaml', self::HEAD . <<<YAML
            x-defs:
              Widget:
                type: object
                properties:
                  name: {type: string}
                  extra: {x-php-schema-of: '{$facade}'}
            paths:
              /widgets:
                post:
                  operationId: makeWidget
                  requestBody:
                    content:
                      application/json:
                        schema: {\$ref: '#/x-defs/Widget'}
                  responses: {'200': {description: ok}}
            YAML);

        $tester = $this->generate(mode: GenerationMode::Runtime, namespace: 'Hostile\Pointed');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('`x-php-schema-of` is a keyword the generator reserves', self::display($tester));
        $source = (string)file_get_contents($this->root . '/out/Widget.php');
        $this->assertStringNotContainsString('WidgetFacade', $source);

        require_once $this->root . '/out/Widget.php';
        $request = Request::create(
            uri: '/widgets',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"name":"n","extra":{"k":1}}',
        );
        (new DtoDeserializer())->deserialize($request, 'Hostile\Pointed\Widget');
        $this->assertSame([], CallStaticWidgetFacade::$calls, 'no class of the document\'s choosing was asked anything');
    }

    #[DataProvider('modes')]
    public function testAReservedKeywordBehindAPointerIntoDataOrAnotherFileIsStripped(GenerationMode $mode): void
    {
        $this->write('other.yaml', <<<'YAML'
            $schema: 'https://json-schema.org/draft/2020-12/schema'
            x-defs:
              Cog: {type: object, properties: {k: {x-php-schema-of: 'Acme\Facade', x-discriminator-map: {a: 'Acme\Facade'}}}}
            YAML);
        $this->write('spec.yaml', self::HEAD . <<<'YAML'
            paths:
              /widgets:
                post:
                  operationId: makeWidget
                  requestBody:
                    content:
                      application/json:
                        schema:
                          type: object
                          properties:
                            a: {$ref: '#/components/schemas/Holder/default'}
                            b: {$ref: '#/components/schemas/Holder/x-inner/Gear'}
                            c: {$ref: '#/components/schemas/Holder/properties/p/example'}
                            d: {$ref: 'other.yaml#/x-defs/Cog'}
                  responses: {'200': {description: ok}}
            components:
              schemas:
                Holder:
                  type: object
                  default: {type: object, properties: {k: {x-php-schema-of: 'Acme\Facade'}}}
                  x-inner:
                    Gear: {type: object, properties: {k: {x-php-dto: 'Acme\Facade', x-php-instanceof: 'Acme\Facade'}}}
                  properties:
                    p:
                      type: object
                      example: {type: object, properties: {k: {x-openapi-recurse: 'Acme\Facade'}}}
            YAML);

        $tester = $this->generate(mode: $mode, namespace: 'Hostile\Stripped');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        foreach ($this->phpFiles() as $path => $source) {
            // Holder carries its `default` and `example` as the data they are.
            if (basename($path) !== 'Holder.php') {
                $this->assertStringNotContainsString('Acme\Facade', $source, $path);
            }
        }
    }

    /**
     * The runtime half: a wire schema naming a class that does not declare `getOpenApiSchema()` — one with
     * `__callStatic()` answers `is_callable()` all the same — is a defect, never a static call.
     */
    public function testTheRuntimeAsksOnlyAClassThatDeclaresItsSchema(): void
    {
        try {
            (new DtoValidator())->validate('body', ['k' => 1], ['x-php-schema-of' => CallStaticWidgetFacade::class]);
            $this->fail('a class without getOpenApiSchema() was accepted as a generated one');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('declares no getOpenApiSchema()', $exception->getMessage());
        }
        $this->assertSame([], CallStaticWidgetFacade::$calls);
    }

    public function testAReferenceReadsNoFileThatIsNoDocument(): void
    {
        $this->write('config/secrets.yaml', <<<'YAML'
            parameters:
              db_password: SECRET-VALUE-1
              default: SECRET-VALUE-2
              enum: [SECRET-VALUE-3]
            services:
              mailer: {properties: {dsn: {default: 'smtp://user:SECRET-VALUE-4@host'}}}
            YAML);
        // A services file alone: `properties` is a service keyword too, `_defaults` is no schema.
        $this->write('config/services.yaml', <<<'YAML'
            services:
              _defaults: {autowire: true}
              mailer: {properties: {dsn: 'smtp://user:SECRET-VALUE-5@host'}}
            YAML);
        foreach (['config/secrets.yaml#/parameters', 'config/secrets.yaml#/services/mailer', 'config/secrets.yaml', 'config/services.yaml#/services/mailer'] as $ref) {
            $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n    Widget:\n      type: object\n      properties:\n        a: {\$ref: '" . $ref . "'}\n");

            $tester = $this->generate(mode: GenerationMode::Runtime, namespace: 'Hostile\Secrets');

            $this->assertSame(1, $tester->getStatusCode(), $ref);
            $this->assertStringContainsString('is neither an OpenAPI document nor a JSON Schema', self::display($tester), $ref);
            $this->assertStringNotContainsString('SECRET-VALUE', self::display($tester), $ref);
            $this->assertSame([], $this->phpFiles(), $ref);
        }
    }

    public function testAReferenceStillReadsASchemaFileAndADefinitionsFile(): void
    {
        $this->write('shared/colour.yaml', "type: object\nproperties:\n  hue: {type: string}\n");
        $this->write('shared/shapes.yaml', "definitions:\n  Side: {type: integer, minimum: 3}\n");
        $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n    Widget:\n      type: object\n      properties:\n        colour: {\$ref: 'shared/colour.yaml'}\n        side: {\$ref: 'shared/shapes.yaml#/definitions/Side'}\n");

        $tester = $this->generate(mode: GenerationMode::Runtime, namespace: 'Hostile\Legit');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * A file of bare-named schemas — `shapes.yaml#/Side`, or one group deeper — is a document a `$ref` reads.
     */
    public function testAReferenceStillReadsAFileOfBareNamedSchemas(): void
    {
        $this->write('shared/shapes.yaml', "Side: {type: integer, minimum: 3}\nCorner: {properties: {angle: {type: number}}}\n");
        $this->write('shared/groups.yaml', "shapes:\n  Edge: {type: string}\n  Face: {allOf: [{type: object}]}\n");
        $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n    Widget:\n      type: object\n      properties:\n        side: {\$ref: 'shared/shapes.yaml#/Side'}\n        edge: {\$ref: 'shared/groups.yaml#/shapes/Edge'}\n");

        $tester = $this->generate(mode: GenerationMode::Runtime, namespace: 'Hostile\Bare');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * A configuration file that names one root keyword of a document — a `$schema` of its own tool, a root
     * `definitions`, `components` or `items` — or whose entries look like typed settings, is no document.
     */
    #[DataProvider('configurationFiles')]
    public function testAReferenceReadsNoConfigurationFileThatLooksLikeADocument(string $path, string $contents, string $pointer): void
    {
        $this->write($path, $contents);
        $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n    Widget:\n      type: object\n      properties:\n        a: {\$ref: '" . $path . $pointer . "'}\n");

        foreach ([GenerationMode::Runtime, GenerationMode::Laravel] as $mode) {
            $tester = $this->generate(mode: $mode, namespace: 'Hostile\Config');

            $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
            $this->assertStringContainsString('is neither an OpenAPI document nor a JSON Schema', self::display($tester));
            $this->assertStringNotContainsString('SECRET-VALUE', $tester->getDisplay());
            $this->assertSame([], $this->phpFiles());
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function configurationFiles(): iterable
    {
        yield 'deployment parameters with a $schema of their own' => [
            'deploy.parameters.json',
            '{"$schema": "https://schema.example.org/deploymentParameters.json#", "contentVersion": "1.0.0.0", "parameters": {"adminPassword": {"value": "SECRET-VALUE-1"}}}',
            '#/parameters',
        ];
        yield 'package manifest with a $schema' => [
            'composer.json',
            '{"$schema": "https://getcomposer.org/schema.json", "name": "acme/widgets", "config": {"http-basic": {"repo.example.org": {"password": "SECRET-VALUE-2"}}}}',
            '#/config',
        ];
        yield 'tool settings with a relative $schema' => [
            'tool.json',
            '{"$schema": "node_modules/tool/config-schema.json", "vars": {"API_TOKEN": "SECRET-VALUE-3"}}',
            '#/vars',
        ];
        yield 'pipeline with root definitions' => [
            'pipelines.yml',
            "image: php:8.4\ndefinitions:\n  services:\n    database:\n      image: db:16\n      variables: {PASSWORD: SECRET-VALUE-4}\n",
            '#/definitions/services/database',
        ];
        yield 'chart values with root components' => [
            'values.yaml',
            "image: {repository: widgets}\ncomponents: {api: {env: {PASSWORD: SECRET-VALUE-5}}}\n",
            '#/components/api/env',
        ];
        yield 'data export with root items' => [
            'export.json',
            '{"items": [{"name": "widget store", "login": {"username": "root", "password": "SECRET-VALUE-6"}}]}',
            '#/items/0',
        ];
        yield 'variables of typed settings, one group deeper' => [
            'variables.tf.json',
            '{"variable": {"password": {"type": "string", "default": "SECRET-VALUE-7", "sensitive": true}, "colour": {"type": "string", "default": "azure"}}}',
            '#/variable/password',
        ];
        yield 'flat typed settings' => [
            'settings.yaml',
            "database: {type: string, default: 'mysql://root:SECRET-VALUE-8@db'}\ndebug: {type: boolean, default: false}\n",
            '#/database',
        ];
        yield 'typed constants and examples' => [
            'constants.yaml',
            "token: {type: string, const: SECRET-VALUE-14}\nhost: {type: string, example: 'db.example.org'}\n",
            '#/token',
        ];
        yield 'settings with an enum and a key beside it' => [
            'features.yaml',
            "payments: {enum: [crimson], api_key: SECRET-VALUE-9}\n",
            '#/payments',
        ];
        yield 'empty paths beside settings' => [
            'lint.yaml',
            "apis: {main: {root: spec.yaml}}\npaths: {}\nx-token: SECRET-VALUE-10\n",
            '#/x-token',
        ];
        yield 'paths that are no path items' => [
            'proxy.yaml',
            "paths:\n  /widgets: {upstream: 'http://user:SECRET-VALUE-11@backend'}\n",
            '#/paths/~1widgets',
        ];
        yield 'openapi that is no version' => [
            'service.yaml',
            "openapi: enabled\ncredentials: {token: SECRET-VALUE-12}\n",
            '#/credentials',
        ];
        yield 'service account' => [
            'credentials.json',
            '{"type": "service_account", "project_id": "widgets", "private_key": "SECRET-VALUE-13"}',
            '',
        ];
    }

    /**
     * Every kind of document a `$ref` read before still reads: an OpenAPI document, a JSON Schema document
     * by its `$schema`, its `$defs` or `definitions`, a schema whole, bare-named schemas and groups of them —
     * values on their properties included.
     */
    public function testAReferenceStillReadsEveryKindOfSchemaDocument(): void
    {
        $this->write('shared/openapi.yaml', "openapi: 3.0.3\ninfo: {title: t, version: '1'}\npaths: {}\ncomponents:\n  schemas:\n    Gadget: {type: object, properties: {size: {type: integer, default: 3}}}\n");
        $this->write('shared/components.yaml', "components:\n  schemas:\n    Gear: {type: object, properties: {teeth: {type: integer}}}\n");
        $this->write('shared/dialect.json', '{"$schema": "https://json-schema.org/draft/2020-12/schema", "type": "object", "default": {}, "properties": {"hue": {"type": "string"}}}');
        $this->write('shared/defs.yaml', "\$defs:\n  Tint: {type: string, default: azure, enum: [azure, crimson]}\n");
        $this->write('shared/whole.yaml', "type: object\nrequired: [hue]\nproperties:\n  hue: {type: string, default: azure}\n  shade: {\$ref: '#/\$defs/Shade'}\n\$defs:\n  Shade: {type: number}\n");
        $this->write('shared/schemes.yaml', "schemes:\n  Person:\n    type: object\n    x-label: person\n    properties:\n      name: {type: string, default: alpha, example: beta}\n      tags: {type: array, items: {type: string}}\n");
        // Values beside a structure are a schema's annotations: an object with its `example`, an `enum` with its `default`.
        $this->write('shared/pet.yaml', "type: object\nproperties:\n  name: {type: string}\nexample: {name: alpha}\ndefault: {name: beta}\n");
        $this->write('shared/sides.yaml', "Side: {type: object, properties: {length: {type: integer}}, example: {length: 3}}\nEdge: {allOf: [{type: object}], examples: [{}]}\n");
        $this->write('shared/colour.yaml', "type: string\nenum: [azure, crimson]\ndefault: azure\n");
        $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n    Widget:\n      type: object\n      properties:\n"
            . "        gadget: {\$ref: 'shared/openapi.yaml#/components/schemas/Gadget'}\n"
            . "        gear: {\$ref: 'shared/components.yaml#/components/schemas/Gear'}\n"
            . "        dialect: {\$ref: 'shared/dialect.json'}\n"
            . "        tint: {\$ref: 'shared/defs.yaml#/\$defs/Tint'}\n"
            . "        whole: {\$ref: 'shared/whole.yaml'}\n"
            . "        person: {\$ref: 'shared/schemes.yaml#/schemes/Person'}\n"
            . "        pet: {\$ref: 'shared/pet.yaml'}\n"
            . "        side: {\$ref: 'shared/sides.yaml#/Side'}\n"
            . "        colour: {\$ref: 'shared/colour.yaml'}\n");

        foreach (GenerationMode::cases() as $mode) {
            $tester = $this->generate(mode: $mode, namespace: 'Hostile\Kinds');

            $this->assertSame(0, $tester->getStatusCode(), $mode->value . ': ' . $tester->getDisplay());
        }
    }

    /**
     * A reference that spells the component through a file — this file's own name, `./` before it, another
     * file — or a pointer deeper into a component is read as the component it reaches, and counted so: each
     * escaped the count before, and twelve levels took 4–14 s.
     *
     * A component no class is written for under `patternProperties` or `propertyNames` is inlined into the
     * checks, with the maps below it: sixteen levels wrote 17 MB.
     */
    #[DataProvider('expandingShapes')]
    public function testCompositionsReachedInAnySpellingAreRefusedAtOnce(GenerationMode $mode, string $shape): void
    {
        $this->writeExpandingShape(shape: $shape, depth: 30);

        $started = microtime(true);
        $tester = $this->generate(mode: $mode, namespace: 'Hostile\Spelling');

        $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertMatchesRegularExpression('/reads? more than \d+ schemas through (its|their) compositions/', self::display($tester));
        $this->assertSame([], $this->phpFiles());
        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    /**
     * @return iterable<string, array{GenerationMode, string}>
     */
    public static function expandingShapes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            foreach (['own file', 'other file', 'alternating files', 'deeper pointer', 'pattern properties', 'map and pattern properties', 'map and property names', 'many roots'] as $shape) {
                yield $mode->value . ' ' . $shape => [$mode, $shape];
            }
        }
    }

    /**
     * The same shapes a few levels deep are an ordinary document, and generate.
     */
    #[DataProvider('modes')]
    public function testShallowCompositionsInAnySpellingStillGenerate(GenerationMode $mode): void
    {
        foreach (['own file', 'alternating files', 'pattern properties', 'map and property names'] as $shape) {
            $this->writeExpandingShape(shape: $shape, depth: 4);

            $tester = $this->generate(mode: $mode, namespace: 'Hostile\Shallow');

            $this->assertSame(0, $tester->getStatusCode(), $shape . ': ' . $tester->getDisplay());
        }
    }

    #[DataProvider('diamonds')]
    public function testCompositionsThatNameTheNextComponentTwiceAreRefusedAtOnce(GenerationMode $mode, string $keyword): void
    {
        $this->write('spec.yaml', self::diamond(keyword: $keyword, depth: 30));

        $started = microtime(true);
        $tester = $this->generate(mode: $mode, namespace: 'Hostile\Diamond');

        $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('reads more than 20000 schemas through its compositions', self::display($tester));
        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    /**
     * @return iterable<string, array{GenerationMode, string}>
     */
    public static function diamonds(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            foreach (['allOf', 'oneOf', 'anyOf', 'if'] as $keyword) {
                yield $mode->value . ' ' . $keyword => [$mode, $keyword];
            }
        }
    }

    /**
     * Below the budget, a class every composition reaches twice is read once per class: eight levels took
     * seconds in symfony and laravel, the class read 2^8 times.
     */
    #[DataProvider('modes')]
    public function testAShallowDiamondStillGenerates(GenerationMode $mode): void
    {
        $this->write('spec.yaml', self::diamond(keyword: 'allOf', depth: 8));

        $tester = $this->generate(mode: $mode, namespace: 'Hostile\Shallow');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * Laravel inlines a class's property tree into its rules path by path; three properties naming the
     * next class, thirty deep, are 3^16 paths there. The other modes name the class once.
     */
    #[DataProvider('modes')]
    public function testAPropertyTreeOfTooManyPathsIsRefusedInLaravelOnly(GenerationMode $mode): void
    {
        $spec = self::HEAD . "paths: {}\ncomponents:\n  schemas:\n";
        for ($level = 0; $level < 30; $level++) {
            $next = "{\$ref: '#/components/schemas/S" . ($level + 1) . "'}";
            $spec .= "    S{$level}:\n      type: object\n      properties:\n        a: {$next}\n        b: {$next}\n        c: {type: array, items: {$next}}\n";
        }
        $this->write('spec.yaml', $spec . "    S30: {type: object, properties: {z: {type: string}}}\n");

        $started = microtime(true);
        $tester = $this->generate(mode: $mode, namespace: 'Hostile\Tree');

        if (in_array($mode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)) {
            $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
            $this->assertStringContainsString('would walk more than 100000 nested property paths', self::display($tester));
        } else {
            $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        }
        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    /**
     * A class's own map value naming the next class beside a property naming it: laravel walks both, 2^N paths,
     * and thirty levels wrote 88 MB in 25 s. The path count follows map values now; the other modes name the
     * class once.
     */
    #[DataProvider('modes')]
    public function testAMapValueBesideAPropertyIsCountedInLaravel(GenerationMode $mode): void
    {
        $spec = self::HEAD . "paths: {}\ncomponents:\n  schemas:\n";
        for ($level = 0; $level < 30; $level++) {
            $next = "{\$ref: '#/components/schemas/S" . ($level + 1) . "'}";
            $spec .= "    S{$level}: {type: object, additionalProperties: {$next}, properties: {b: {$next}}}\n";
        }
        $this->write('spec.yaml', $spec . "    S30: {type: object, properties: {z: {type: string}}}\n");

        $started = microtime(true);
        $tester = $this->generate(mode: $mode, namespace: 'Hostile\MapTree');

        if (in_array($mode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)) {
            $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
            $this->assertStringContainsString('would walk more than 100000 nested property paths', self::display($tester));
        } else {
            $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        }
        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    public function testABinaryNameIsRefused(): void
    {
        $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n    Widget:\n      type: object\n      required: [!!binary /w==]\n      properties:\n        !!binary /w==: {type: string}\n");

        $tester = $this->generate(mode: GenerationMode::Runtime, namespace: 'Hostile\Binary');

        $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('is not valid UTF-8 text', self::display($tester));
    }

    public function testANonUtf8StringGivenAsAnArrayIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('#/components/schemas/Widget/description: the value is not valid UTF-8 text');

        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 't', 'version' => '1'],
                'components' => ['schemas' => ['Widget' => ['type' => 'object', 'description' => "bad \xff byte"]]],
            ],
            outputDirectory: $this->root . '/out',
            namespace: 'Hostile\Bytes',
        );
    }

    public function testANulByteInAReferenceIsRefused(): void
    {
        $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n    Widget:\n      type: object\n      properties:\n        a: {\$ref: \"other\\0.yaml#/components/schemas/Gear\"}\n");

        $tester = $this->generate(mode: GenerationMode::Runtime, namespace: 'Hostile\Nul');

        $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Referenced OpenAPI file not found: other\0.yaml', self::display($tester));
    }

    #[DataProvider('libraryNames')]
    public function testASchemaNamedLikeAnImportedLibraryClassIsRefused(GenerationMode $mode, string $schemaName): void
    {
        $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n    {$schemaName}:\n      type: object\n      properties:\n        at: {type: string, format: date-time}\n    Holder:\n      type: object\n      properties:\n        it: {\$ref: '#/components/schemas/{$schemaName}'}\n");

        $tester = $this->generate(mode: $mode, namespace: 'Hostile\Library');

        $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Nothing was generated.', self::display($tester));
        $this->assertSame([], $this->phpFiles());
    }

    /**
     * @return iterable<string, array{GenerationMode, string}>
     */
    public static function libraryNames(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value . ' DateTimeImmutable' => [$mode, 'DateTimeImmutable'];
        }
        yield 'runtime UnsetValue' => [GenerationMode::Runtime, 'UnsetValue'];
    }

    #[DataProvider('modes')]
    public function testADiscriminatorNamedThisCompiles(GenerationMode $mode): void
    {
        $this->write('spec.yaml', self::HEAD . <<<'YAML'
            paths: {}
            components:
              schemas:
                Shape:
                  oneOf: [{$ref: '#/components/schemas/Circle'}, {$ref: '#/components/schemas/Square'}]
                  discriminator: {propertyName: this}
                Circle: {type: object, required: [this], properties: {this: {type: string}, r: {type: number}}}
                Square: {type: object, required: [this], properties: {this: {type: string}, s: {type: number}}}
            YAML);

        $tester = $this->generate(mode: $mode, namespace: 'Hostile\This');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        foreach (array_keys($this->phpFiles()) as $path) {
            $lint = [];
            exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($path)), $lint, $status);
            $this->assertSame(0, $status, implode("\n", $lint));
        }
    }

    /**
     * @return iterable<string, array{GenerationMode}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    private static function diamond(string $keyword, int $depth): string
    {
        $spec = self::HEAD . "paths: {}\ncomponents:\n  schemas:\n";
        for ($level = 0; $level < $depth; $level++) {
            $next = "{\$ref: '#/components/schemas/S" . ($level + 1) . "'}";
            $spec .= $keyword === 'if'
                ? "    S{$level}:\n      if: {$next}\n      then: {$next}\n      else: {$next}\n"
                : "    S{$level}:\n      {$keyword}:\n        - {$next}\n        - {$next}\n        - {type: object, properties: {p{$level}: {type: string}}}\n";
        }

        return $spec . "    S{$depth}: {type: object, properties: {z: {type: string}}}\n";
    }

    /**
     * Components `S0` … `S{depth}`, each reaching the next twice in the spelling `$shape` names; `many roots`
     * is forty one-line components over a diamond each fits the budget of one component.
     */
    private function writeExpandingShape(string $shape, int $depth): void
    {
        $components = [];
        $other = [];
        $leaf = '{type: object, properties: {k: {type: string}}}';
        if ($shape === 'many roots') {
            for ($root = 0; $root < 40; $root++) {
                $components[] = "    T{$root}: {allOf: [{\$ref: '#/components/schemas/S0'}, {\$ref: '#/components/schemas/S0'}]}";
            }
            $shape = 'local';
            $depth = 9;
        }
        for ($level = 0; $level < $depth; $level++) {
            $next = 'S' . ($level + 1);
            $local = "{\$ref: '#/components/schemas/{$next}'}";
            $line = match ($shape) {
                'local' => "{allOf: [{$local}, {$local}]}",
                'own file' => "{allOf: [{\$ref: 'spec.yaml#/components/schemas/{$next}'}, {\$ref: './spec.yaml#/components/schemas/{$next}'}]}",
                'other file' => "{allOf: [{\$ref: 'other.yaml#/components/schemas/{$next}'}, {\$ref: './other.yaml#/components/schemas/{$next}'}]}",
                'alternating files' => "{allOf: [{\$ref: '" . ($level % 2 === 0 ? 'other' : 'spec') . ".yaml#/components/schemas/{$next}'}, {\$ref: './" . ($level % 2 === 0 ? 'other' : 'spec') . ".yaml#/components/schemas/{$next}'}]}",
                'deeper pointer' => "{type: object, properties: {k: {allOf: [{\$ref: '#/components/schemas/{$next}/properties/k'}, {\$ref: '#/components/schemas/{$next}/properties/k'}]}}}",
                'pattern properties' => "{type: object, patternProperties: {'^a': {$local}, '^b': {$local}}}",
                'map and pattern properties' => "{type: object, additionalProperties: {$local}, patternProperties: {'^a': {$local}}}",
                'map and property names' => "{type: object, additionalProperties: {$local}, propertyNames: {$local}}",
                default => throw new LogicException($shape),
            };
            // `other file` keeps the whole chain in the other file; `alternating files` every odd level.
            if ($shape === 'other file' || ($shape === 'alternating files' && $level % 2 === 1)) {
                $other[] = "    S{$level}: {$line}";
            } else {
                $components[] = "    S{$level}: {$line}";
            }
        }
        $last = "    S{$depth}: {$leaf}";
        if ($shape === 'other file' || ($shape === 'alternating files' && $depth % 2 === 1)) {
            $other[] = $last;
        } else {
            $components[] = $last;
        }
        if ($shape === 'other file') {
            $components[] = "    Widget: {type: object, properties: {r: {\$ref: 'other.yaml#/components/schemas/S0'}}}";
        }
        $this->write('other.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n" . ($other === [] ? "    Unused: {type: string}\n" : implode("\n", $other) . "\n"));
        $this->write('spec.yaml', self::HEAD . "paths: {}\ncomponents:\n  schemas:\n" . implode("\n", $components) . "\n");
    }

    /** What the run printed, its lines rejoined: the console wraps a message at any word. */
    private static function display(CommandTester $tester): string
    {
        return (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function write(string $path, string $contents): void
    {
        if (!is_dir(dirname($this->root . '/' . $path))) {
            mkdir(dirname($this->root . '/' . $path), 0o755, true);
        }
        file_put_contents($this->root . '/' . $path, $contents);
    }

    private function generate(GenerationMode $mode, string $namespace): CommandTester
    {
        SoakHarness::deleteRecursively($this->root . '/out');
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $this->root . '/spec.yaml',
            '--directory' => $this->root . '/out',
            '--namespace' => $namespace,
            '--mode' => $mode->value,
        ]);

        return $tester;
    }

    /**
     * @return array<string, string>
     */
    private function phpFiles(): array
    {
        $files = [];
        foreach (glob($this->root . '/out/*.php') ?: [] as $path) {
            $files[$path] = (string)file_get_contents($path);
        }

        return $files;
    }
}

/**
 * Stands for any application class with `__callStatic()` — a facade, an active-record model, a proxy.
 */
final class CallStaticWidgetFacade
{
    /** @var list<string> */
    public static array $calls = [];

    /**
     * @param array<mixed> $arguments
     */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        self::$calls[] = $method;

        return [];
    }
}
