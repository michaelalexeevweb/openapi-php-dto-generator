<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use ErrorException;
use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use stdClass;
use Throwable;

/**
 * One oddity per document: a property schema of an unusual but legal shape — a union with a scalar member
 * beside a discriminator, nested compositions, references to aliases, boolean and empty schemas, `const` and
 * `enum` mixes, nullable spellings of 3.0 and 3.1 — placed as an optional and a required property, a list
 * item, a map value and a component, and in a second document as a query and a header parameter, a body, a
 * form field and a response item. In every mode the generator either refuses the document cleanly (a
 * `RuntimeException` with a message) or writes classes that all pass `php -l` and load in a fresh process.
 *
 * 5.4 wrote `final class Cat extends Top` for `Top: {oneOf: [$ref: Cat, {type: string}], discriminator: …}`
 * and no `Top`, in all five modes — the run reported success and the first request was a fatal error.
 *
 * The default set runs in well under two minutes; `OPG_ODD_SHAPES=all` runs the wider one.
 */
final class OddShapeGenerationTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-odd-shape-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o755, true);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    #[DataProvider('modes')]
    public function testEveryOddShapeIsRefusedCleanlyOrLoads(GenerationMode $mode): void
    {
        $crashes = [];
        $generated = 0;
        foreach (self::shapes() as $name => [$schema, $version]) {
            foreach (self::documents(schema: $schema, version: $version) as $placement => $document) {
                $namespace = 'Odd' . ucfirst($name) . ucfirst($placement) . str_replace('-', '', ucwords($mode->value, '-'));
                $target = $this->root . '/' . $mode->value . '/' . $name . '-' . $placement;
                mkdir($target, 0o755, true);
                $failure = self::generationFailure(document: $document, target: $target, namespace: $namespace, mode: $mode);
                if ($failure === null) {
                    ++$generated;

                    continue;
                }
                SoakHarness::deleteRecursively($target);
                if (!$failure instanceof RuntimeException || $failure instanceof ErrorException || trim($failure->getMessage()) === '') {
                    $crashes[] = sprintf('%s/%s: %s %s @ %s:%d', $name, $placement, get_class($failure), $failure->getMessage(), basename($failure->getFile()), $failure->getLine());
                }
            }
        }
        $this->assertSame([], $crashes, 'generation must refuse with a message, never crash');
        $this->assertGreaterThan(0, $generated);

        $directory = $this->root . '/' . $mode->value;
        $files = self::phpFiles($directory);
        $lint = self::processOutcome(['php', '-l', ...$files]);
        $this->assertSame(0, $lint['status'], $lint['output']);
        $load = self::processOutcome(['php', dirname(__DIR__) . '/fixtures/load-generated-classes.php', dirname(__DIR__, 2), $directory, $mode->value]);
        $this->assertSame(0, $load['status'], $load['output']);
        $this->assertStringContainsString('LOADED ' . count($files), $load['output']);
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

    /**
     * The shapes, each with the OpenAPI version it is spelled in.
     *
     * @return array<string, array{mixed, string}>
     */
    private static function shapes(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $string = ['type' => 'string'];
        $integer = ['type' => 'integer'];
        $shapes = [
            // Unions with a scalar member beside a discriminator, and their neighbours.
            'valueUnion' => ['oneOf' => [$ref('Cat'), $string], 'discriminator' => ['propertyName' => 't']],
            'valueUnionAnyOf' => ['anyOf' => [$ref('Cat'), $string, ['type' => 'null']], 'discriminator' => ['propertyName' => 't']],
            'valueUnionTwoClasses' => ['oneOf' => [$ref('Cat'), $ref('Dog'), $integer], 'discriminator' => ['propertyName' => 't', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']]],
            'valueUnionNamed' => $ref('Pet'),
            'discriminated' => ['oneOf' => [$ref('Cat'), $ref('Dog')], 'discriminator' => ['propertyName' => 't']],
            'discriminatedNullable' => ['oneOf' => [$ref('Cat'), $ref('Dog'), ['type' => 'null']], 'discriminator' => ['propertyName' => 't']],
            'discriminatedInline' => ['oneOf' => [['type' => 'object', 'required' => ['t'], 'properties' => ['t' => $string, 'a' => $integer]], $ref('Dog')], 'discriminator' => ['propertyName' => 't']],
            // laravel-data wrote `mixed|array $q` for the dispatching constructor, a fatal error on load (5.4).
            'discriminatedNullOnly' => ['anyOf' => [['type' => 'null']], 'discriminator' => ['propertyName' => 't', 'mapping' => ['c' => '#/components/schemas/Cat']]],
            // `oneOf: []` read first left the union a class its `anyOf` members implemented: no mode loaded (5.4).
            'emptyOneOfBesideAnyOf' => ['oneOf' => [], 'anyOf' => [$ref('Cat'), $ref('Gear')]],
            'discriminatedList' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Cat'), $ref('Dog')], 'discriminator' => ['propertyName' => 't']]],
            'unionOfScalarsAndClasses' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Cat'), $ref('Dog'), $string, ['type' => 'null']]]],
            // Nested compositions.
            'nested' => ['allOf' => [['oneOf' => [$ref('Cat'), ['type' => 'object', 'properties' => ['a' => $integer]]]], ['not' => ['type' => 'null']]]],
            'allOfBesideUnion' => ['allOf' => [$ref('Cat')], 'oneOf' => [['type' => 'object', 'properties' => ['q' => $integer]], ['type' => 'object', 'properties' => ['w' => $string]]]],
            'allOfTwoClasses' => ['allOf' => [$ref('Cat'), $ref('Dog')]],
            // A discriminated `anyOf` inside an `allOf` beside a `$ref`, with a keyword that keeps it from merging: the
            // implicit mapping took the `allOf` reference for a variant, and the class extended `Cat` while `Cat`
            // extended it; the framework modes made the members implement or extend a final class (5.4).
            'allOfRefBesideDiscriminatedAnyOf' => ['allOf' => [$ref('Cat'), ['anyOf' => [$ref('Gear'), $ref('Pet'), $ref('Cat')], 'discriminator' => ['propertyName' => 't', 'mapping' => ['cat' => '#/components/schemas/Cat', 'gear' => '#/components/schemas/Gear']], 'format' => 'uri-template']]],
            'allOfRefsBesideDiscriminatedAnyOf' => ['allOf' => [['$ref' => '#/components/schemas/Gear', 'nullable' => true], $ref('Labels'), ['anyOf' => [$ref('Cat'), $ref('Pet')], 'discriminator' => ['propertyName' => 't', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']]]], 'type' => 'object'],
            'allOfRefBesideImplicitDiscriminator' => ['type' => 'array', 'items' => ['allOf' => [$ref('Cat'), ['anyOf' => [$ref('Gear')], 'discriminator' => ['propertyName' => 't'], 'format' => 'uri-template']]]],
            'listOrClass' => ['oneOf' => [$ref('Gear'), ['type' => 'array', 'items' => $ref('Gear')]]],
            'mapOfMaps' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['oneOf' => [$integer, $ref('Gear')]]]],
            'closed' => ['type' => 'object', 'properties' => ['a' => $integer], 'additionalProperties' => false, 'patternProperties' => ['^x-' => $string], 'unevaluatedProperties' => false],
            'tuple' => ['type' => 'array', 'prefixItems' => [$integer, $ref('Gear')], 'items' => false],
            // References to aliases.
            'scalarAlias' => $ref('Label'),
            'listAlias' => $ref('Labels'),
            'mapAlias' => $ref('Sizes'),
            'aliasOfAlias' => $ref('Tags'),
            'refWithSiblings' => ['$ref' => '#/components/schemas/Gear', 'description' => 'd', 'required' => ['a']],
            'refIntoAProperty' => ['$ref' => '#/components/schemas/Gear/properties/a'],
            // Boolean and empty schemas.
            'trueSchema' => true,
            'falseSchema' => false,
            'emptySchema' => new stdClass(),
            'nullOnly' => ['type' => 'null'],
            'everyType' => ['type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null']],
            // const and enum mixes.
            'constNull' => ['const' => null],
            'constObject' => ['const' => ['a' => [1, null]]],
            'enumMixed' => ['enum' => [1, 'a', null, true, 1.5]],
            'enumSpellings' => ['type' => 'string', 'enum' => ['a', 'A', 'a ', '', 'class', '1', "x'y", 'é']],
            'enumNullable' => ['type' => ['string', 'null'], 'enum' => ['a', null]],
            'enumWithConst' => ['type' => 'string', 'enum' => ['a', 'b'], 'const' => 'a'],
            // Nullable variants, in both spellings.
            'nullable30' => ['3.0.3', ['type' => 'string', 'nullable' => true, 'enum' => ['a', null]]],
            'nullableRefAllOf30' => ['3.0.3', ['nullable' => true, 'allOf' => [$ref('Gear')]]],
            'nullableUnion30' => ['3.0.3', ['nullable' => true, 'oneOf' => [$ref('Cat'), $ref('Dog')], 'discriminator' => ['propertyName' => 't']]],
            'exclusiveFlags30' => ['3.0.3', ['type' => 'integer', 'exclusiveMinimum' => true, 'minimum' => 1]],
            'anyOfNull' => ['anyOf' => [$ref('Gear'), ['type' => 'null']]],
            'objectOrNull' => ['type' => ['object', 'null'], 'properties' => ['x' => $integer], 'required' => ['x']],
            'dateUnion' => ['oneOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'string', 'format' => 'date-time'], $integer]],
            'sameTypeUnion' => ['oneOf' => [['type' => 'string', 'maxLength' => 3], ['type' => 'string', 'minLength' => 5]]],
        ];
        if (getenv('OPG_ODD_SHAPES') === 'all') {
            $shapes += [
                'intOrString' => ['type' => ['integer', 'string'], 'minimum' => 3, 'minLength' => 2],
                'boolOrInt' => ['type' => ['boolean', 'integer']],
                'listOfNull' => ['type' => 'array', 'items' => ['type' => 'null']],
                'arrayOrObject' => ['type' => ['array', 'object'], 'items' => $integer, 'properties' => ['x' => $string]],
                'itemsOnly' => ['items' => $string],
                'propertiesOnly' => ['properties' => ['z' => $string]],
                'notNull' => ['not' => ['type' => 'null']],
                'ifOnly' => ['if' => $string],
                'containsOnly' => ['contains' => $ref('Gear'), 'minContains' => 2],
                'overlapping' => ['oneOf' => [$string, ['type' => 'string', 'maxLength' => 3]]],
                'mapsOfTwoKinds' => ['oneOf' => [['type' => 'object', 'additionalProperties' => $integer], ['type' => 'object', 'additionalProperties' => $string]]],
                'listsOfTwoKinds' => ['oneOf' => [['type' => 'array', 'items' => $integer], ['type' => 'array', 'items' => $string]]],
                'allOfRefNarrowed' => ['allOf' => [$ref('Gear'), ['type' => 'object', 'required' => ['z', 'a'], 'properties' => ['a' => ['type' => 'integer', 'minimum' => 5], 'z' => $string]]]],
                'numericNames' => ['type' => 'object', 'required' => ['0'], 'properties' => ['0' => $integer, '1' => $string, '-1' => $string, '01' => $string]],
                'uniqueObjects' => ['type' => 'array', 'uniqueItems' => true, 'items' => $ref('Gear')],
                'discriminatorMappingNumbers' => ['oneOf' => [$ref('Cat'), $ref('Dog')], 'discriminator' => ['propertyName' => 't', 'mapping' => ['1' => '#/components/schemas/Cat', '2' => '#/components/schemas/Dog']]],
                'discriminatorBareNames' => ['oneOf' => [$ref('Cat'), $ref('Dog')], 'discriminator' => ['propertyName' => 't', 'mapping' => ['d' => 'Dog']]],
                'defaultObject' => ['type' => 'object', 'default' => ['a' => ['b' => [1, null]]]],
                'defaultUnion' => ['oneOf' => [$integer, $string], 'default' => 1],
                'defaultQuoted' => ['type' => 'string', 'default' => "it's \\ \${x} \" */ ?>"],
                'patternQuoted' => ['type' => 'string', 'pattern' => "^'\"\\$\\{x\\}$"],
                'contentEncoded' => ['type' => 'string', 'contentEncoding' => 'base64', 'contentMediaType' => 'image/png'],
                'docblockHostile' => ['type' => 'string', 'title' => '*/ evil', 'description' => "line1\n*/\n@param x <?php \\", 'deprecated' => true],
                'nullableMap30' => ['3.0.3', ['type' => 'object', 'nullable' => true, 'additionalProperties' => ['nullable' => true, 'type' => 'integer']]],
                'nullableEmpty30' => ['3.0.3', ['nullable' => true]],
            ];
        }

        $versioned = [];
        foreach ($shapes as $name => $shape) {
            $versioned[$name] = is_array($shape) && array_is_list($shape) && count($shape) === 2 && is_string($shape[0])
                ? [$shape[1], $shape[0]]
                : [$shape, '3.1.0'];
        }

        return $versioned;
    }

    /**
     * The shape in its places: a document of components (an optional and a required property, a list item, a
     * map value, a component of its own) and one of an operation (a query and a header parameter, the body, a
     * form field, a response item).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function documents(mixed $schema, string $version): array
    {
        $string = ['type' => 'string'];
        $object = static fn(array $properties, array $more = []): array => ['type' => 'object', 'properties' => $properties] + $more;
        $components = [
            'Cat' => $object(['t' => $string, 'm' => ['type' => 'boolean']], ['required' => ['t']]),
            'Dog' => $object(['t' => $string, 'b' => ['type' => 'integer']], ['required' => ['t']]),
            'Gear' => $object(['a' => ['type' => 'integer'], 'b' => ['type' => 'array', 'items' => $string]]),
            'Pet' => ['oneOf' => [['$ref' => '#/components/schemas/Cat'], $string], 'discriminator' => ['propertyName' => 't']],
            'Label' => ['type' => 'string', 'maxLength' => 8],
            'Labels' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Label']],
            'Sizes' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            'Tags' => ['$ref' => '#/components/schemas/Labels'],
        ];
        $head = ['openapi' => $version, 'info' => ['title' => 'T', 'version' => '1']];

        return [
            'components' => $head + [
                'paths' => new stdClass(),
                'components' => ['schemas' => $components + [
                    'Holder' => $object(
                        ['p' => $schema, 'r' => $schema, 'l' => ['type' => 'array', 'items' => $schema], 'm' => ['type' => 'object', 'additionalProperties' => $schema]],
                        ['required' => ['r']],
                    ),
                    'Shape' => $schema,
                ]],
            ],
            'operation' => $head + [
                'paths' => ['/api/test/shapes' => ['post' => [
                    'operationId' => 'postShape',
                    'parameters' => [
                        ['name' => 'q', 'in' => 'query', 'schema' => $schema],
                        ['name' => 'X-Shape', 'in' => 'header', 'required' => true, 'schema' => $schema],
                    ],
                    'requestBody' => ['required' => true, 'content' => [
                        'application/json' => ['schema' => $schema],
                        'application/x-www-form-urlencoded' => ['schema' => $object(['f' => $schema])],
                    ]],
                    'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => $schema]]]]],
                ]]],
                'components' => ['schemas' => $components],
            ],
        ];
    }

    /**
     * What generating the document threw — a PHP warning or notice included — or null when it generated.
     *
     * @param array<string, mixed> $document
     */
    private static function generationFailure(array $document, string $target, string $namespace, GenerationMode $mode): ?Throwable
    {
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });
        ob_start();
        try {
            // Through JSON, as a document read from a file is: `{}` an empty array, `stdClass` nowhere.
            $decoded = json_decode((string)json_encode($document, JSON_PRESERVE_ZERO_FRACTION), true);
            (new GenerateDtoCommand())->generateFromArray(is_array($decoded) ? $decoded : [], $target, $namespace, $mode->value);
        } catch (Throwable $failure) {
            return $failure;
        } finally {
            ob_end_clean();
            restore_error_handler();
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @param list<string> $command
     * @return array{status: int, output: string}
     */
    private static function processOutcome(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('The process could not be started.');
        }
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return ['status' => proc_close($process), 'output' => $output];
    }
}
