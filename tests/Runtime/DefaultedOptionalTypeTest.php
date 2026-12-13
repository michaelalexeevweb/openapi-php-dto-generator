<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\UnsetValue;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use TypeError;

/**
 * An optional property with a schema `default` that does not admit null always has a value: the default
 * when the key is missing, what was sent otherwise. Its constructor took `null` anyway
 * (`int|UnsetValue|null $page = 1`) and its getter said `?int`, so every reader null-checked a value
 * that cannot be null. The constructor keeps `UnsetValue` — the field can still be left out of the
 * written payload — and the getter answers the default for it. A `nullable` property with a default
 * keeps `null` in both.
 */
final class DefaultedOptionalTypeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-defaulted-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testANonNullableDefaultedPropertyAdmitsNoNull(): void
    {
        $class = $this->generate() . '\Gadget';

        $nonNullable = ['page' => 'int', 'label' => 'string', 'on' => 'bool', 'ratio' => 'float', 'tags' => 'array', 'day' => 'DateTimeImmutable'];
        foreach ($nonNullable as $property => $type) {
            $getter = new ReflectionMethod($class, 'get' . ucfirst($property));
            $this->assertSame($type, (string)$getter->getReturnType(), $property);
            $parameter = $this->constructorParameter($class, $property);
            $this->assertFalse((bool)$parameter->getType()?->allowsNull(), $property . ' takes null');
            $this->assertTrue($parameter->isDefaultValueAvailable(), $property);
        }
        $hue = new ReflectionMethod($class, 'getHue');
        $this->assertFalse((bool)$hue->getReturnType()?->allowsNull());
        $this->assertFalse((bool)$this->constructorParameter($class, 'hue')->getType()?->allowsNull());

        // `nullable: true` beside a default stays as it was.
        $this->assertSame('?string', (string)(new ReflectionMethod($class, 'getTint'))->getReturnType());
        $this->assertTrue((bool)$this->constructorParameter($class, 'tint')->getType()?->allowsNull());
    }

    public function testTheDefaultFillsAMissingKeyAndNullIsRefused(): void
    {
        $class = $this->generate() . '\Gadget';
        $deserializer = new DtoDeserializer();
        $normalizer = new DtoNormalizer();

        $empty = $deserializer->deserialize(request: self::jsonRequest('{}'), dtoClass: $class);
        $this->assertSame(1, $empty->getPage());
        $this->assertSame('plain', $empty->getLabel());
        $this->assertFalse($empty->getOn());
        $this->assertSame(0.5, $empty->getRatio());
        $this->assertSame([], $empty->getTags());
        $this->assertSame('red', $empty->getHue()->value);
        $this->assertSame('2020-01-02', $empty->getDay()->format('Y-m-d'));
        $this->assertSame('dim', $empty->getTint());

        $sent = $deserializer->deserialize(request: self::jsonRequest('{"page":3,"tags":["a"],"day":"2021-05-06"}'), dtoClass: $class);
        $this->assertSame(3, $sent->getPage());
        $this->assertSame(['a'], $sent->getTags());
        $this->assertSame('2021-05-06', $sent->getDay()->format('Y-m-d'));
        $this->assertSame('{"page":3,"tags":["a"],"day":"2021-05-06"}', $normalizer->toJson(dto: $sent));

        foreach (['page', 'label', 'on', 'ratio', 'tags', 'hue', 'day'] as $property) {
            try {
                $deserializer->deserialize(request: self::jsonRequest(sprintf('{"%s":null}', $property)), dtoClass: $class);
                $this->fail($property . ': an explicit null must be refused');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($deserializer->deserialize(request: self::jsonRequest('{"tint":null}'), dtoClass: $class)->getTint());
    }

    public function testAnUnsetPropertyIsLeftOutAndReadsAsItsDefault(): void
    {
        $class = $this->generate() . '\Gadget';
        $normalizer = new DtoNormalizer();

        $dto = new $class(page: UnsetValue::UNSET, tags: UnsetValue::UNSET, day: UnsetValue::UNSET, on: true);
        $this->assertSame(1, $dto->getPage());
        $this->assertSame([], $dto->getTags());
        // Since 3.0 the getter of a date answers the object, so the default reads as one too.
        $this->assertSame('2020-01-02', $dto->getDay()->format('Y-m-d'));
        $this->assertFalse($dto->isPageProvided());
        // Left out on the wire, as before: an argument not passed is its default and is written, one
        // passed as `UnsetValue::UNSET` is not.
        $this->assertSame('{"label":"plain","on":true,"ratio":0.5,"hue":"red","tint":"dim"}', $normalizer->toJson(dto: $dto));
        $this->assertSame(['label', 'on', 'ratio', 'hue', 'tint'], array_keys($dto->toArray()));

        $this->expectException(TypeError::class);
        new $class(page: null);
    }

    public function testAQueryParameterWithADefaultAdmitsNoNull(): void
    {
        $class = $this->generate() . '\GadgetsGetQueryParams';
        $deserializer = new DtoDeserializer();

        $this->assertSame('int', (string)(new ReflectionMethod($class, 'getLimit'))->getReturnType());
        $this->assertSame(10, $deserializer->deserialize(request: Request::create(uri: '/gadgets'), dtoClass: $class)->getLimit());
        $this->assertSame(4, $deserializer->deserialize(request: Request::create(uri: '/gadgets?limit=4'), dtoClass: $class)->getLimit());
    }

    private function constructorParameter(string $class, string $name): ReflectionParameter
    {
        foreach ((new ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
            if ($parameter->getName() === $name) {
                return $parameter;
            }
        }
        $this->fail('no constructor parameter ' . $name);
    }

    private function generate(): string
    {
        $namespace = 'Defaulted' . bin2hex(random_bytes(6));
        $directory = $this->root . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [
                    '/gadgets' => [
                        'get' => [
                            'operationId' => 'gadgetsList',
                            'parameters' => [['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 10]]],
                            'responses' => ['200' => ['description' => 'ok']],
                        ],
                    ],
                ],
                'components' => ['schemas' => ['Gadget' => [
                    'type' => 'object',
                    'properties' => [
                        'page' => ['type' => 'integer', 'default' => 1],
                        'label' => ['type' => 'string', 'default' => 'plain'],
                        'on' => ['type' => 'boolean', 'default' => false],
                        'ratio' => ['type' => 'number', 'default' => 0.5],
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []],
                        'hue' => ['type' => 'string', 'enum' => ['red', 'blue'], 'default' => 'red'],
                        'day' => ['type' => 'string', 'format' => 'date', 'default' => '2020-01-02'],
                        'tint' => ['type' => 'string', 'default' => 'dim', 'nullable' => true],
                    ],
                ]]],
            ],
            outputDirectory: $directory,
            namespace: $namespace,
        );
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace . '\\')) {
                require_once $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            }
        });

        return $namespace;
    }

    private static function jsonRequest(string $body): Request
    {
        return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
