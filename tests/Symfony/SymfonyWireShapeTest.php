<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Symfony;

use DateTimeImmutable;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Recipe\ReadmeRecipe;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use stdClass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\BackedEnumValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

/**
 * What a Symfony-mode DTO looks like on the wire when it goes through the stock serializer and
 * argument resolvers: keys in schema order, a null the schema allows kept, a query DTO
 * `#[MapQueryString]` can actually bind — and a property that was never set left out once the
 * README's `OmitUnsetFieldsNormalizer` recipe is registered, written as null without it.
 */
final class SymfonyWireShapeTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-symfony-wire';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    /**
     * The serializer writes keys in property declaration order once a class carries an #[Ignore],
     * and every class with an optional property does. Required properties used to be promoted and so
     * declared after every optional one.
     */
    public function testKeysFollowTheSchemaOrder(): void
    {
        $namespace = 'WireOrder';
        $this->generate($namespace);
        $widget = $namespace . '\Widget';
        $gadget = $namespace . '\Gadget';

        $dto = new $widget(beta: 'b', delta: null);
        $dto->setAlpha('a');
        $dto->setGamma('g');
        $dto->setPart(new $gadget(tint: 'azure'));

        $this->assertSame(
            expected: '{"alpha":"a","beta":"b","gamma":"g","delta":null,"part":{"tint":"azure"},"size":3}',
            actual: $this->serializer()->serialize($dto, 'json'),
        );
    }

    /**
     * Null on an optional property the schema does not let be null can only mean "never set", so it
     * is left out. A null the schema allows stays — under a parent that skips nulls too, and under a
     * caller that asks to skip them everywhere.
     */
    public function testANeverSetPropertyIsLeftOutAndAnAllowedNullIsKept(): void
    {
        $namespace = 'WireNulls';
        $this->generate($namespace);
        $widget = $namespace . '\Widget';
        $gadget = $namespace . '\Gadget';

        $bare = new $widget(beta: 'b', delta: null);
        // gamma is optional AND nullable: with nothing registered, unset and explicit null cannot be told
        // apart on the way out, so it is written as the null the schema allows (the generated normalizer
        // leaves it out — the test below). size is written with its default, which is its value.
        $this->assertSame('{"beta":"b","gamma":null,"delta":null,"size":3}', $this->serializer()->serialize($bare, 'json'));
        $this->assertNull($bare->getGamma());
        $this->assertFalse($bare->isGammaProvided());

        $nested = new $widget(beta: 'b', delta: null);
        $nested->setPart(new $gadget(tint: null));
        $this->assertSame(
            expected: '{"beta":"b","gamma":null,"delta":null,"part":{"tint":null},"size":3}',
            actual: $this->serializer()->serialize($nested, 'json'),
        );
        $this->assertSame(
            expected: '{"beta":"b","gamma":null,"delta":null,"part":{"tint":null},"size":3}',
            actual: $this->serializer()->serialize($nested, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]),
        );
    }

    /**
     * A generated object with nothing set is written `{}`, not `[]`, wherever it sits below another one:
     * a property, a list item, a map value. The property carries `PRESERVE_EMPTY_OBJECTS`, and the
     * context reaches the object. The ROOT object is the caller's to say — the serializer reads that
     * flag from the call alone. "Nothing set" is nothing on the wire once the generated normalizer
     * leaves the unset fields out.
     */
    public function testAnEmptyNestedObjectIsWrittenAsAnObject(): void
    {
        $namespace = 'WireEmptyObject';
        $target = $this->outputDirectory . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Lid' => [
                        'type' => 'object',
                        'properties' => [
                            'shade' => ['type' => 'string'],
                            'note' => ['type' => ['string', 'null']],
                        ],
                    ],
                    'Crate' => [
                        'type' => 'object',
                        'properties' => [
                            'lid' => ['$ref' => '#/components/schemas/Lid'],
                            'lids' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Lid']],
                            'lidsByName' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Lid']],
                        ],
                    ],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace, mode: 'symfony');
        require_once $target . '/Lid.php';
        require_once $target . '/Crate.php';
        $lid = $namespace . '\Lid';
        $crate = $namespace . '\Crate';
        $serializer = $this->serializer($namespace);

        $built = new $crate();
        $built->setLid(new $lid());
        $built->setLids([new $lid()]);
        $built->setLidsByName(['a' => new $lid()]);
        $this->assertSame(
            expected: '{"lid":{},"lids":[{}],"lidsByName":{"a":{}}}',
            actual: $serializer->serialize($built, 'json'),
        );

        $read = $serializer->deserialize('{"lid":{},"lids":[{}]}', $crate, 'json');
        $this->assertSame('{"lid":{},"lids":[{}]}', $serializer->serialize($read, 'json'));

        $this->assertSame('[]', $serializer->serialize(new $lid(), 'json'));
        $this->assertSame('{}', $serializer->serialize(new $lid(), 'json', [AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true]));

        // Without the normalizer the nullable note nobody set goes out as null, so the object is not empty.
        $shadeOnly = new $crate();
        $shadeOnly->setLid(new $lid());
        $this->assertSame('{"lid":{"note":null}}', $this->serializer()->serialize($shadeOnly, 'json'));
    }

    /**
     * The callbacks a property's `#[Context]` names — `[self::class, 'writeOpenApiObjects']`,
     * `[self::class, 'formatOpenApiDateTime']` — are methods of the wire-format trait, not of the class.
     * The serializer resolves them on the class all the same, and the class itself declares none of them.
     */
    public function testTheContextCallbacksResolveFromTheWireFormatTrait(): void
    {
        $namespace = 'WireFromTrait';
        $target = $this->outputDirectory . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Ledger' => [
                        'type' => 'object',
                        'required' => ['counts', 'at', 'days'],
                        'properties' => [
                            'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                            'at' => ['type' => 'string', 'format' => 'date-time'],
                            'days' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'format' => 'date']],
                        ],
                    ],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace, mode: 'symfony');
        require_once $target . '/Ledger.php';
        $ledger = $namespace . '\Ledger';

        $source = (string)file_get_contents($target . '/Ledger.php');
        $this->assertStringContainsString('use OpenApiSymfonyWireFormat;', $source);
        $this->assertStringNotContainsString('function writeOpenApiObjects', $source);
        $this->assertStringNotContainsString('function formatOpenApiDateTime', $source);
        foreach (['writeOpenApiObjects', 'formatOpenApiDateTime', 'formatOpenApiDate'] as $callback) {
            $this->assertTrue(is_callable([$ledger, $callback]), $callback);
            $declaredIn = (string)(new ReflectionMethod($ledger, $callback))->getFileName();
            $this->assertSame('OpenApiSymfonyWireFormat.php', basename($declaredIn), $callback);
        }

        $built = new $ledger(
            counts: [],
            at: new DateTimeImmutable('2026-03-10T12:00:00.250000+00:00'),
            days: ['mon' => new DateTimeImmutable('2026-03-09T08:00:00+00:00')],
        );
        $this->assertSame(
            expected: '{"counts":{},"at":"2026-03-10T12:00:00.250000+00:00","days":{"mon":"2026-03-09"}}',
            actual: $this->serializer()->serialize($built, 'json'),
        );
    }

    /**
     * The README's normalizer recipe leaves an optional field nobody set out of the response — at the root,
     * in a nested object, in a list item and in a map value — and keeps a field set to null. Without
     * it the same objects go out with that field as null, as before 3.0. The getters answer null for a
     * field nobody set either way; none of them throws.
     */
    public function testTheReadmeNormalizerLeavesFieldsNobodySetOut(): void
    {
        $namespace = 'WireOmitUnset';
        $target = $this->outputDirectory . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Lid' => [
                        'type' => 'object',
                        'properties' => [
                            'shade' => ['type' => 'string'],
                            'note' => ['type' => ['string', 'null']],
                            'any' => ['description' => 'anything'],
                            'size' => ['type' => 'integer', 'default' => 3],
                        ],
                    ],
                    'Crate' => [
                        'type' => 'object',
                        'required' => ['label'],
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'tag' => ['type' => ['string', 'null']],
                            'lid' => ['$ref' => '#/components/schemas/Lid'],
                            'lids' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Lid']],
                            'lidsByName' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Lid']],
                        ],
                    ],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace, mode: 'symfony');
        $listed = scandir($target);
        $this->assertIsArray($listed);
        // DTOs and the traits they share only: the normalizer is the application's copy of the recipe.
        $this->assertSame(['.', '..', 'Crate.php', 'Lid.php', 'OpenApiSymfonyFormatChecks.php', 'OpenApiSymfonyKeywordChecks.php', 'OpenApiSymfonyValidation.php', 'OpenApiSymfonyWireFormat.php'], $listed);
        foreach (['Lid', 'Crate'] as $class) {
            require_once $target . '/' . $class . '.php';
        }
        $crate = $namespace . '\Crate';

        $payload = '{"label":"a","lid":{"note":null},"lids":[{},{"shade":"x","any":null},{"note":"n","size":4}],"lidsByName":{"k":{"size":3}}}';
        $omitting = $this->serializer($namespace);
        $read = $omitting->deserialize($payload, $crate, 'json');

        $this->assertNull($read->getTag());
        $this->assertFalse($read->isTagProvided());
        $this->assertNull($read->getLid()->getShade());
        $this->assertNull($read->getLid()->getAny());
        $this->assertSame(3, $read->getLid()->getSize());

        $this->assertSame($payload, $omitting->serialize($read, 'json'));
        // The caller's own `ignored_attributes` still hold, at the root and below it.
        $this->assertSame(
            expected: '{"lid":{"note":null},"lids":[{},{"any":null},{"note":"n","size":4}],"lidsByName":{"k":{"size":3}}}',
            actual: $omitting->serialize($read, 'json', [AbstractNormalizer::IGNORED_ATTRIBUTES => ['label', 'shade']]),
        );

        $this->assertSame(
            expected: '{"label":"a","tag":null,"lid":{"note":null,"any":null,"size":3},'
                . '"lids":[{"note":null,"any":null,"size":3},{"shade":"x","note":null,"any":null,"size":3},{"note":"n","any":null,"size":4}],'
                . '"lidsByName":{"k":{"note":null,"any":null,"size":3}}}',
            actual: $this->serializer()->serialize($read, 'json'),
        );
    }

    /**
     * A default fills an optional property, so it never holds null unless the schema allows one —
     * and its PHP type says so.
     */
    public function testAnOptionalPropertyWithADefaultIsNotNullable(): void
    {
        $namespace = 'WireDefault';
        $this->generate($namespace);

        $size = new ReflectionProperty($namespace . '\Widget', 'size');
        $type = $size->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertFalse($type->allowsNull());
    }

    /**
     * A required property's PHP type refuses null before the validator runs, so NotNull on it never
     * fired; only a type that admits null keeps it.
     */
    public function testARequiredPropertyCarriesNoDeadNotNull(): void
    {
        $namespace = 'WireNotNull';
        $this->generate($namespace);

        $source = (string)file_get_contents($this->outputDirectory . '/' . $namespace . '/Widget.php');
        $this->assertStringNotContainsString('#[Assert\NotNull]', $source);
    }

    /**
     * `#[MapQueryString]` reads the query string alone, so a path parameter in the DTO failed every
     * request; the route value reaches the controller as an argument of its own.
     */
    public function testTheQueryDtoBindsFromTheQueryStringAlone(): void
    {
        $namespace = 'WireQuery';
        $this->generate($namespace);
        $fqcn = $namespace . '\WidgetsGetQueryParams';
        $this->assertFalse(property_exists($fqcn, 'widgetId'), 'the path parameter is not part of it');

        $resolved = $this->resolveQuery($fqcn, '/widgets/7?colour=azure');
        $this->assertSame('azure', $resolved->getColour()->value);

        // An empty query string is resolved differently across Symfony 7.4 patch releases (older ones
        // refuse a non-nullable argument outright), so the default is read off the class instead.
        $defaulted = new $fqcn();
        $this->assertSame('crimson', $defaulted->getColour()->value);
        $this->assertFalse($defaulted->isColourProvided());
    }

    public function testRuntimeServicesDirectoryIsIgnoredOutsideRuntimeMode(): void
    {
        $specFile = $this->outputDirectory . '/spec.json';
        file_put_contents($specFile, (string)json_encode(self::spec()));
        $commonDirectory = $this->outputDirectory . '/Common';

        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => $specFile,
            '--directory' => $this->outputDirectory . '/Cli',
            '--namespace' => 'WireCli',
            '--mode' => 'symfony',
            '--runtime-services-directory' => $commonDirectory,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('--runtime-services-directory and --runtime-services-namespace are ignored', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->assertDirectoryDoesNotExist($commonDirectory);
    }

    /**
     * A route value is a controller argument of its own, and an inline `enum` on it still gets its
     * class, so Symfony resolves and checks the argument itself.
     */
    public function testAnInlineEnumOnARouteParameterKeepsItsClass(): void
    {
        $target = $this->outputDirectory . '/WireRoute';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/shapes/{shapeKind}' => [
                    'delete' => [
                        'parameters' => [[
                            'name' => 'shapeKind',
                            'in' => 'path',
                            'required' => true,
                            'schema' => ['type' => 'string', 'enum' => ['circle', 'square']],
                        ]],
                        'responses' => ['204' => ['description' => 'gone']],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $target, 'WireRoute', 'symfony');
        $listed = scandir($target);
        $this->assertIsArray($listed);
        $this->assertContains('ShapesDeletePathParamsShapeKind.php', $listed);
        require_once $target . '/ShapesDeletePathParamsShapeKind.php';

        $request = Request::create('/shapes/square');
        $request->attributes->set('shapeKind', 'square');
        $argument = new ArgumentMetadata('shapeKind', 'WireRoute\ShapesDeletePathParamsShapeKind', false, false, null);
        $resolved = (new BackedEnumValueResolver())->resolve($request, $argument);
        $this->assertSame('square', $resolved[0]->value);
    }

    /**
     * The README recipe for a response that leaves a key out: the DTO built from an ARRAY by the
     * serializer's own `denormalize()` — the constructor takes the required fields, a setter each key
     * the array carries. With the README's `OmitUnsetFieldsNormalizer` registered, an absent key stays
     * out of the output and a null is written as null. `ALLOW_EXTRA_ATTRIBUTES => false` turns a typo
     * key into an `ExtraAttributesException`; a missing required field is a
     * `MissingConstructorArgumentsException`; an absent optional key is fine.
     */
    public function testTheArrayRecipeWritesTheKeysTheArrayCarries(): void
    {
        $namespace = 'WireArrayRecipe';
        $this->generate($namespace);
        $widget = $namespace . '\Widget';
        $serializer = $this->serializer($namespace);
        $context = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $withNull = $serializer->denormalize(['beta' => 'b', 'delta' => null, 'gamma' => null], $widget, null, $context);
        $this->assertSame('{"beta":"b","gamma":null,"delta":null}', $serializer->serialize($withNull, 'json'));

        $absent = $serializer->denormalize(['beta' => 'b', 'delta' => 'd'], $widget, null, $context);
        $this->assertSame('{"beta":"b","delta":"d"}', $serializer->serialize($absent, 'json'));

        try {
            $serializer->denormalize(['beta' => 'b', 'delta' => null, 'gama' => null], $widget, null, $context);
            $this->fail('a typo key is refused');
        } catch (ExtraAttributesException $exception) {
            $this->assertSame(['gama'], $exception->getExtraAttributes());
        }

        try {
            $serializer->denormalize(['delta' => null], $widget, null, $context);
            $this->fail('a missing required field is refused');
        } catch (MissingConstructorArgumentsException $exception) {
            $this->assertSame(['beta'], $exception->getMissingConstructorArguments());
        }
    }

    /**
     * `create()` writes what it is passed: `gamma: null` is `"gamma": null` even with the
     * `OmitUnsetFieldsNormalizer` registered. Before 3.0 a null argument meant "not set", and the key
     * left the output.
     */
    public function testCreateWritesAnExplicitNull(): void
    {
        $namespace = 'WireCreateNull';
        $this->generate($namespace);
        $widget = $namespace . '\Widget';

        $this->assertSame(
            expected: '{"beta":"b","gamma":null,"delta":null}',
            actual: $this->serializer($namespace)->serialize($widget::create(beta: 'b', delta: null, gamma: null), 'json'),
        );

        // A nullable property with a schema default: left out it keeps the default, passed null it is null.
        $defaults = 'WireCreateNullDefault';
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => ['Lamp' => [
                    'type' => 'object',
                    'properties' => ['glow' => ['type' => ['string', 'null'], 'default' => 'warm']],
                ]]],
            ],
            outputDirectory: $this->outputDirectory . '/' . $defaults,
            namespace: $defaults,
            mode: 'symfony',
        );
        require_once $this->outputDirectory . '/' . $defaults . '/Lamp.php';
        $lamp = $defaults . '\Lamp';
        $this->assertSame('{"glow":"warm"}', $this->serializer($defaults)->serialize($lamp::create(), 'json'));
        $this->assertSame('{"glow":null}', $this->serializer($defaults)->serialize($lamp::create(glow: null), 'json'));
    }

    /**
     * `create()` builds the DTO in one expression. An argument is written as passed: a property the
     * schema lets be null (`gamma`) is set to null — left out of `create()`, it is the null of its
     * default, which the setter records as given. Null on any other optional property means "not set".
     */
    public function testCreateBuildsTheDtoInOneExpression(): void
    {
        $namespace = 'WireCreate';
        $this->generate($namespace);
        $widget = $namespace . '\Widget';
        $gadget = $namespace . '\Gadget';

        $dto = $widget::create(beta: 'b', delta: null, alpha: 'a', part: $gadget::create(tint: 'azure'));

        $this->assertTrue($dto->isAlphaProvided());
        $this->assertTrue($dto->isGammaProvided());
        $this->assertSame(
            expected: '{"alpha":"a","beta":"b","gamma":null,"delta":null,"part":{"tint":"azure"},"size":3}',
            actual: $this->serializer()->serialize($dto, 'json'),
        );
    }

    /**
     * A date is a DateTimeImmutable to the code that reads it and the schema's string on the wire: a
     * date stays a date and a date-time keeps its precision, in a property and in a map alike.
     */
    public function testDatesReadAsObjectsAndLeaveAsTheSchemaWritesThem(): void
    {
        $namespace = 'WireDates';
        $this->generate($namespace);
        $gadget = $namespace . '\Gadget';

        $json = '{"tint":null,"madeOn":"2026-03-10","seen":{"first":"2026-03-10T12:00:00.123456+03:00","last":"2026-03-11T08:00:00+00:00"}}';
        $dto = $this->serializer()->deserialize($json, $gadget, 'json');

        $this->assertInstanceOf(DateTimeImmutable::class, $dto->getMadeOn());
        $this->assertInstanceOf(DateTimeImmutable::class, $dto->getSeen()['first']);
        $this->assertSame($json, $this->serializer()->serialize($dto, 'json'));
    }

    /**
     * `create()` names its local in camelCase, and a property already called `dto` does not shadow it.
     * A class with no constraint imports no Assert.
     */
    public function testCreateKeepsItsLocalApartFromThePropertyNames(): void
    {
        $target = $this->outputDirectory . '/WireLocal';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Parcel' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'dto' => ['type' => 'string'],
                            'builtDto' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $target, 'WireLocal', 'symfony');
        $source = (string)file_get_contents($target . '/Parcel.php');
        $this->assertStringContainsString('$builtDto2 = new self(id: $id);', $source);
        $this->assertStringNotContainsString('Constraints as Assert', $source);

        require_once $target . '/Parcel.php';
        $parcel = \WireLocal\Parcel::create(id: 1, dto: 'a', builtDto: 'b');
        $this->assertSame(['a', 'b'], [$parcel->getDto(), $parcel->getBuiltDto()]);
    }

    /**
     * `#[MapQueryString]` casts a single query value but leaves the items of a list as strings; the
     * DTO reads them itself, and an item that is not of the type still fails at its index.
     */
    public function testAQueryListIsReadItemByItem(): void
    {
        $target = $this->outputDirectory . '/WireList';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/gadgets' => [
                    'get' => [
                        'parameters' => [
                            ['name' => 'counts', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                            ['name' => 'weights', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'number']]],
                            ['name' => 'flags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'boolean']]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $target, 'WireList', 'symfony');
        require_once $target . '/GadgetsGetQueryParams.php';
        $fqcn = \WireList\GadgetsGetQueryParams::class;

        $resolved = $this->resolveQuery($fqcn, '/gadgets?counts[]=1&counts[]=-22&weights[]=1.5&weights[]=2&flags[]=true&flags[]=0');
        $this->assertSame([1, -22], $resolved->getCounts());
        $this->assertSame([1.5, 2.0], $resolved->getWeights());
        $this->assertSame([true, false], $resolved->getFlags());

        try {
            $this->resolveQuery($fqcn, '/gadgets?counts[]=1&counts[]=x');
            $this->fail('a non-numeric item must not pass');
        } catch (HttpException $exception) {
            $failure = $exception->getPrevious();
            $this->assertInstanceOf(ValidationFailedException::class, $failure);
            // Symfony 8 refuses the item in the serializer already, Symfony 7 leaves it to the DTO's
            // check: the wording differs, the item it is pinned to does not.
            $this->assertSame('counts[1]', $failure->getViolations()->get(0)->getPropertyPath());
        }
    }

    /**
     * A format is one sentence wherever the value sits: a plain property and a list item are both
     * checked by the callback, as in the runtime mode. A plain one used to get `Assert\Uuid` and its
     * `This is not a valid UUID.`.
     */
    public function testAFormatIsWordedAlikeOnAPropertyAndAnItem(): void
    {
        $target = $this->outputDirectory . '/WireFormat';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Ticket' => [
                        'type' => 'object',
                        'required' => ['code', 'codes'],
                        'properties' => [
                            'code' => ['type' => 'string', 'format' => 'uuid'],
                            'codes' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid']],
                            'mail' => ['type' => ['string', 'null'], 'format' => 'email'],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $target, 'WireFormat', 'symfony');
        $source = (string)file_get_contents($target . '/Ticket.php');
        $this->assertStringNotContainsString('Assert\Uuid', $source);
        $this->assertStringNotContainsString('Assert\Email', $source);
        require_once $target . '/Ticket.php';

        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->assertCount(0, $validator->validate(\WireFormat\Ticket::create(code: $uuid, codes: [$uuid], mail: null)));

        $messages = [];
        foreach ($validator->validate(\WireFormat\Ticket::create(code: 'x', codes: [$uuid, 'x'], mail: 'nope')) as $violation) {
            $messages[$violation->getPropertyPath()] = (string)$violation->getMessage();
        }
        $this->assertSame(expected: [
            'code' => 'field "code" must match format uuid.',
            'codes[1]' => 'field "codes"[1] must match format uuid.',
            'mail' => 'field "mail" must match format email.',
        ], actual: $messages);

        $this->assertCount(1, $validator->validate(\WireFormat\Ticket::create(code: '', codes: [])), 'an empty string is one mistake');
    }

    /**
     * A query list binds in the form its `style` and `explode` name as well as PHP's bracket form: the
     * DTO takes the string through its constructor and splits it there. An item that is not of the
     * type is still one violation at its index.
     */
    public function testAQueryListBindsInTheFormItsStyleNames(): void
    {
        $target = $this->outputDirectory . '/WireStyle';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/levers' => [
                    'get' => [
                        'parameters' => [
                            ['name' => 'sizes', 'in' => 'query', 'required' => true, 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]]],
                            ['name' => 'marks', 'in' => 'query', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'boolean']]],
                            ['name' => 'labels', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                            ['name' => 'spans', 'in' => 'query', 'style' => 'spaceDelimited', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'number']]],
                            ['name' => 'codes', 'in' => 'query', 'style' => 'pipeDelimited', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                            ['name' => 'tints', 'in' => 'query', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tint']]],
                            ['name' => 'tiers', 'in' => 'query', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tier']]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Tint' => ['type' => 'string', 'enum' => ['amber', 'teal']],
                    'Tier' => ['type' => 'integer', 'enum' => [1, 2]],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $target, 'WireStyle', 'symfony');
        foreach (['Tint', 'Tier', 'LeversGetQueryParams'] as $class) {
            require_once $target . '/' . $class . '.php';
        }
        $fqcn = \WireStyle\LeversGetQueryParams::class;

        $joined = $this->resolveQuery($fqcn, '/levers?sizes=1,22&marks=true,0&labels=a,b&spans=1.5%202&codes=x|y&tints=amber,teal&tiers=2,1');
        $this->assertSame([1, 22], $joined->getSizes());
        $this->assertSame([true, false], $joined->getMarks());
        $this->assertSame(['a,b'], $joined->getLabels(), 'exploded: a lone value is a list of one');
        $this->assertSame([1.5, 2.0], $joined->getSpans());
        $this->assertSame(['x', 'y'], $joined->getCodes());
        $this->assertSame([\WireStyle\Tint::AMBER, \WireStyle\Tint::TEAL], $joined->getTints());
        $this->assertSame([\WireStyle\Tier::VALUE_2, \WireStyle\Tier::VALUE_1], $joined->getTiers());
        $this->assertTrue($joined->isTintsProvided());

        $bracketed = $this->resolveQuery($fqcn, '/levers?sizes[]=3&labels[]=a&labels[]=b&tints[]=teal&tiers[]=2');
        $this->assertSame([3], $bracketed->getSizes());
        $this->assertSame(['a', 'b'], $bracketed->getLabels());
        $this->assertSame([\WireStyle\Tint::TEAL], $bracketed->getTints());
        $this->assertSame([\WireStyle\Tier::VALUE_2], $bracketed->getTiers());
        $this->assertNull($bracketed->getMarks());
        $this->assertFalse($bracketed->isMarksProvided());

        $this->assertSame([7], $this->resolveQuery($fqcn, '/levers?sizes=7')->getSizes());

        $refusals = [
            '/levers?sizes=1,x' => 'sizes[1]',
            '/levers?sizes=1,0' => 'sizes[1]',
            '/levers?sizes=1&tints=amber,grey' => 'tints[1]',
            '/levers?sizes=1&tiers=1,9' => 'tiers[1]',
        ];
        foreach ($refusals as $uri => $path) {
            try {
                $this->resolveQuery($fqcn, $uri);
                $this->fail($uri . ' must not pass');
            } catch (HttpException $exception) {
                $failure = $exception->getPrevious();
                $this->assertInstanceOf(ValidationFailedException::class, $failure);
                $this->assertCount(1, $failure->getViolations(), $uri . ': ' . $failure->getMessage());
                $this->assertSame($path, $failure->getViolations()->get(0)->getPropertyPath(), $uri);
            }
        }
    }

    /**
     * An item of the wrong type is one mistake, so it is one message: a bound on the items is not
     * also asked about a value that is not a number at all. A number out of the bound still fails.
     */
    public function testAnItemOfTheWrongTypeIsReportedOnce(): void
    {
        $target = $this->outputDirectory . '/WireItemOnce';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/sprockets' => [
                    'get' => [
                        'parameters' => [
                            ['name' => 'sizes', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Sprocket' => [
                        'type' => 'object',
                        'required' => ['sizes', 'labels', 'weights'],
                        'properties' => [
                            'sizes' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
                            'labels' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 2]],
                            'weights' => ['type' => 'object', 'additionalProperties' => ['type' => 'number', 'maximum' => 10]],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $target, 'WireItemOnce', 'symfony');
        require_once $target . '/SprocketsGetQueryParams.php';
        require_once $target . '/Sprocket.php';

        foreach (['/sprockets?sizes[]=2&sizes[]=x' => 'sizes[1]', '/sprockets?sizes[]=2&sizes[]=0' => 'sizes[1]'] as $uri => $path) {
            try {
                $this->resolveQuery(\WireItemOnce\SprocketsGetQueryParams::class, $uri);
                $this->fail($uri . ' must not pass');
            } catch (HttpException $exception) {
                $failure = $exception->getPrevious();
                $this->assertInstanceOf(ValidationFailedException::class, $failure);
                $this->assertCount(1, $failure->getViolations(), $uri . ': ' . $failure->getMessage());
                $this->assertSame($path, $failure->getViolations()->get(0)->getPropertyPath(), $uri);
            }
        }

        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $cases = [
            '{"sizes":["x"],"labels":["ab"],"weights":{}}' => 'sizes[0]',
            '{"sizes":[0],"labels":["ab"],"weights":{}}' => 'sizes[0]',
            '{"sizes":[1],"labels":[5],"weights":{}}' => 'labels[0]',
            '{"sizes":[1],"labels":["a"],"weights":{}}' => 'labels[0]',
            '{"sizes":[1],"labels":["ab"],"weights":{"a":"heavy"}}' => 'weights',
            '{"sizes":[1],"labels":["ab"],"weights":{"a":11}}' => 'weights',
        ];
        foreach ($cases as $json => $path) {
            try {
                $sprocket = $this->serializer()->deserialize($json, \WireItemOnce\Sprocket::class, 'json');
            } catch (NotNormalizableValueException $exception) {
                // Symfony 8 refuses an item of the wrong type in the serializer already — one
                // refusal, and validation never runs. Symfony 7 leaves it to the DTO's check.
                $this->assertStringStartsWith($path, (string)$exception->getPath(), $json);

                continue;
            }
            $violations = $validator->validate($sprocket);
            $this->assertCount(1, $violations, $json . ': ' . $violations);
            $this->assertStringStartsWith($path, $violations->get(0)->getPropertyPath(), $json);
        }
    }

    /**
     * An empty map is `{}` on the way out, as the schema says. The serializer normalizes the PHP array
     * the DTO holds, and `{"widths":{}}` came back `{"widths":[]}` — on its own, inside a nested object,
     * as the value of a map, as the item of a list and as a map of dates. A map with keys is written as
     * it was, and a null map stays null.
     */
    public function testAnEmptyMapIsWrittenAsAnObject(): void
    {
        $target = $this->outputDirectory . '/WireEmptyMap';
        $map = static fn(array $values): array => ['type' => 'object', 'additionalProperties' => $values];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Crate' => [
                        'type' => 'object',
                        'required' => ['widths', 'grid', 'rows', 'box', 'maybe', 'shapes', 'days'],
                        'properties' => [
                            'widths' => $map(['type' => 'integer']),
                            'grid' => $map($map(['type' => 'integer'])),
                            'rows' => ['type' => 'array', 'items' => $map(['type' => 'integer'])],
                            'box' => ['$ref' => '#/components/schemas/Box'],
                            'maybe' => ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'integer']],
                            'shapes' => $map(['$ref' => '#/components/schemas/Box']),
                            'days' => $map(['type' => 'string', 'format' => 'date']),
                        ],
                    ],
                    'Box' => [
                        'type' => 'object',
                        'required' => ['widths'],
                        'properties' => ['widths' => $map(['type' => 'integer'])],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $target, 'WireEmptyMap', 'symfony');
        require_once $target . '/Box.php';
        require_once $target . '/Crate.php';

        foreach ([
            '{"widths":{},"grid":{"row":{}},"rows":[{},{"a":1}],"box":{"widths":{}},"maybe":{},"shapes":{},"days":{}}',
            '{"widths":{"a":1},"grid":{},"rows":[],"box":{"widths":{"b":2}},"maybe":null,"shapes":{"c":{"widths":{}}},"days":{"d":"2024-05-06"}}',
        ] as $json) {
            $crate = $this->serializer()->deserialize($json, \WireEmptyMap\Crate::class, 'json');

            $this->assertSame(expected: $json, actual: $this->serializer()->serialize($crate, 'json'));
        }
    }

    /**
     * Null comes in only where the schema allows it. A required nullable property still has to be
     * present — the serializer would pass null for a missing typed nullable argument — and an optional
     * one that may not be null refuses an explicit null; an empty query value is a parameter not sent.
     */
    public function testNullIsTakenOnlyWhereTheSchemaAllowsIt(): void
    {
        $target = $this->outputDirectory . '/WireNull';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/ratings' => [
                    'get' => [
                        'parameters' => [['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Rating' => [
                        'type' => 'object',
                        'required' => ['score'],
                        'properties' => [
                            'score' => ['type' => ['integer', 'null']],
                            'note' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
        $generator = new GenerateDtoCommand();
        $generator->generateFromArray($spec, $target, 'WireNull', 'symfony');
        require_once $target . '/Rating.php';
        require_once $target . '/RatingsGetQueryParams.php';

        $rating = $this->serializer()->deserialize('{"score":null}', \WireNull\Rating::class, 'json');
        $this->assertNull($rating->getScore());

        foreach (['{}' => MissingConstructorArgumentsException::class, '{"score":1,"note":null}' => NotNormalizableValueException::class] as $json => $refusal) {
            try {
                $this->serializer()->deserialize($json, \WireNull\Rating::class, 'json');
                $this->fail($json . ' must not pass');
            } catch (MissingConstructorArgumentsException | NotNormalizableValueException $exception) {
                $this->assertInstanceOf($refusal, $exception, $json);
            }
        }

        // An empty query value of an optional parameter is a parameter not sent (5.3.2), as in every mode:
        // a form's empty filter. Not null held as a value — the parameter is simply absent.
        $query = $this->resolveQuery(\WireNull\RatingsGetQueryParams::class, '/ratings?limit=');
        $this->assertNull($query->getLimit());
        $this->assertFalse($query->isLimitProvided());
    }

    /**
     * An untyped required property (`hue: {}`, or `true`) is `mixed`, and `mixed` admits null: typed
     * so in the constructor, the serializer passed null for the missing key and `{}` was accepted.
     * Reduced from the JSON-Schema-Test-Suite's dynamicRef.json ("incorrect extended schema"), where
     * `required: [a]` with `a: true` sat behind a `$dynamicRef`.
     */
    public function testARequiredUntypedPropertyMustBePresent(): void
    {
        $target = $this->outputDirectory . '/WireUntyped';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Swatch' => [
                        'type' => 'object',
                        'required' => ['hue', 'tint'],
                        'properties' => [
                            'hue' => new stdClass(),
                            'tint' => true,
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray(json_decode((string)json_encode($spec), true), $target, 'WireUntyped', 'symfony');
        require_once $target . '/Swatch.php';

        $swatch = $this->serializer()->deserialize('{"hue":null,"tint":{"x":1}}', \WireUntyped\Swatch::class, 'json');
        $this->assertNull($swatch->getHue());
        $this->assertSame(['x' => 1], $swatch->getTint());

        foreach (['{}' => ['hue', 'tint'], '{"hue":1}' => ['tint'], '{"tint":null}' => ['hue']] as $json => $missing) {
            try {
                $this->serializer()->deserialize($json, \WireUntyped\Swatch::class, 'json');
                $this->fail($json . ' must not pass');
            } catch (MissingConstructorArgumentsException $exception) {
                $this->assertSame($missing, $exception->getMissingConstructorArguments(), $json);
            }
        }
    }

    /**
     * A required property's schema default is there for the code that builds the DTO, never for a
     * payload: `create()` fills it, the constructor the serializer calls still demands it.
     */
    public function testARequiredDefaultFillsCreateButNotAPayload(): void
    {
        $target = $this->outputDirectory . '/WireReceipt';
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Receipt' => [
                        'type' => 'object',
                        'required' => ['status', 'id'],
                        'properties' => [
                            'status' => ['type' => 'string', 'default' => 'done'],
                            'id' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $target, 'WireReceipt', 'symfony');
        require_once $target . '/Receipt.php';

        $constructor = new ReflectionMethod(\WireReceipt\Receipt::class, '__construct');
        foreach ($constructor->getParameters() as $parameter) {
            $this->assertFalse($parameter->isDefaultValueAvailable(), $parameter->getName());
        }

        $receipt = \WireReceipt\Receipt::create(id: 7);
        $this->assertSame('{"status":"done","id":7}', $this->serializer()->serialize($receipt, 'json'));
        $this->assertSame('held', \WireReceipt\Receipt::create(id: 7, status: 'held')->getStatus());

        $this->expectException(MissingConstructorArgumentsException::class);
        $this->serializer()->deserialize('{"id":7}', \WireReceipt\Receipt::class, 'json');
    }

    /**
     * DTOs shared through one directory cannot be in two modes: replacing them names the clash.
     */
    public function testReplacingAnotherModesDtosIsReported(): void
    {
        $specFile = $this->outputDirectory . '/spec.json';
        file_put_contents($specFile, (string)json_encode(self::spec()));
        $directory = $this->outputDirectory . '/Shared';

        $run = function (string $mode) use ($specFile, $directory): string {
            $tester = new CommandTester(new GenerateDtoCommand());
            $this->assertSame(expected: 0, actual: $tester->execute([
                '--file' => $specFile,
                '--directory' => $directory,
                '--namespace' => 'WireShared',
                '--mode' => $mode,
            ]));

            // The console wraps the warning to its width, at a place that depends on the path's length:
            // read as one line.
            return (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        };

        $run('runtime');
        $this->assertStringNotContainsString('being replaced', $run('runtime'), 'same mode again is no clash');
        $this->assertStringContainsString('--mode=runtime; they are being replaced by symfony', $run('symfony'));
    }

    private function resolveQuery(string $fqcn, string $uri): object
    {
        $resolver = new RequestPayloadValueResolver(
            serializer: $this->serializer(),
            validator: Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
        );
        $attribute = new MapQueryString();
        $attribute->metadata = new ArgumentMetadata('query', $fqcn, false, false, null, false, [$attribute]);
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
        $event = new ControllerArgumentsEvent(
            kernel: $kernel,
            controller: static fn(): null => null,
            arguments: [$attribute],
            request: Request::create($uri),
            requestType: HttpKernelInterface::MAIN_REQUEST,
        );

        $resolver->onKernelControllerArguments($event);
        $resolved = $event->getArguments()[0];
        $this->assertInstanceOf($fqcn, $resolved);

        return $resolved;
    }

    private function generate(string $namespace): void
    {
        $target = $this->outputDirectory . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(self::spec(), $target, $namespace, 'symfony');
        foreach (['WidgetsGetQueryParamsColour', 'WidgetsGetQueryParams', 'Gadget', 'Widget'] as $class) {
            require_once $target . '/' . $class . '.php';
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/widgets/{widgetId}' => [
                    'get' => [
                        'parameters' => [
                            ['name' => 'widgetId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                            [
                                'name' => 'colour',
                                'in' => 'query',
                                'schema' => ['type' => 'string', 'enum' => ['crimson', 'azure'], 'default' => 'crimson'],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Gadget' => [
                        'type' => 'object',
                        'required' => ['tint'],
                        'properties' => [
                            'tint' => ['type' => ['string', 'null']],
                            'madeOn' => ['type' => 'string', 'format' => 'date'],
                            'seen' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => 'string', 'format' => 'date-time'],
                            ],
                        ],
                    ],
                    'Widget' => [
                        'type' => 'object',
                        'required' => ['beta', 'delta'],
                        'properties' => [
                            'alpha' => ['type' => 'string'],
                            'beta' => ['type' => 'string'],
                            'gamma' => ['type' => ['string', 'null']],
                            'delta' => ['type' => ['string', 'null']],
                            'part' => ['$ref' => '#/components/schemas/Gadget'],
                            'size' => ['type' => 'integer', 'default' => 3],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * The stock serializer; with a namespace, the README's `OmitUnsetFieldsNormalizer` recipe goes
     * first for the DTOs generated there, as `autoconfigure` or a services.yaml tag puts it.
     */
    private function serializer(?string $omitUnsetFieldsIn = null): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizerClass = ReadmeRecipe::load(
            readme: 'README.symfony.md',
            heading: '## Absent optional fields in the response',
            className: 'OmitUnsetFieldsNormalizer',
        );

        return new Serializer(
            normalizers: [
                ...($omitUnsetFieldsIn === null ? [] : [new $normalizerClass($omitUnsetFieldsIn . '\\')]),
                new BackedEnumNormalizer(),
                new DateTimeNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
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
