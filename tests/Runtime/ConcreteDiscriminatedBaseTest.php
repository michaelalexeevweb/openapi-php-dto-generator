<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A concrete (non-abstract) discriminated base, `Wagon` with `discriminator.mapping` to `Cart`, is judged
 * as the subtype its tag names — and built as it, at the top of a body as one level down: a field of the
 * subtype the judge accepted is never dropped, and what is written back reads back the same.
 */
final class ConcreteDiscriminatedBaseTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-concrete-base-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testABodyOfTheBaseIsBuiltAsTheSubtypeItsTagNames(): void
    {
        $namespace = $this->generate();
        $deserializer = new DtoDeserializer();
        $normalizer = new DtoNormalizer();
        $json = '{"kind":"cart","colour":"red","wheels":4}';

        $dto = $deserializer->deserialize(request: self::jsonRequest($json), dtoClass: $namespace . '\Wagon');
        $this->assertInstanceOf($namespace . '\Cart', $dto);
        $this->assertInstanceOf(GeneratedDtoInterface::class, $dto);
        $written = $normalizer->validateAndNormalizeToJson(dto: $dto);
        $this->assertSame($json, $written);

        // Round trip: what was written reads back as the same class and writes the same JSON.
        $again = $deserializer->deserialize(request: self::jsonRequest($written), dtoClass: $namespace . '\Wagon');
        $this->assertInstanceOf($namespace . '\Cart', $again);
        $this->assertSame($written, $normalizer->validateAndNormalizeToJson(dto: $again));

        // The same body one level down, and handed over decoded.
        $yard = $deserializer->deserialize(request: self::jsonRequest('{"wagon":' . $json . '}'), dtoClass: $namespace . '\Yard');
        $this->assertSame('{"wagon":' . $json . '}', $normalizer->validateAndNormalizeToJson(dto: $yard));
        $this->assertInstanceOf($namespace . '\Cart', $deserializer->deserializeValue(data: json_decode($json), type: $namespace . '\Wagon'));
    }

    public function testATagNamingTheBaseItselfBuildsTheBase(): void
    {
        $namespace = $this->generate();
        $dto = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"kind":"plain","colour":"red"}'), dtoClass: $namespace . '\Wagon');

        $this->assertSame($namespace . '\Wagon', $dto::class);
        $this->assertSame('{"kind":"plain","colour":"red"}', (new DtoNormalizer())->validateAndNormalizeToJson(dto: $dto));
    }

    public function testTheSubtypesFieldsAreJudged(): void
    {
        $namespace = $this->generate();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "wheels" must be of type integer');
        (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"kind":"cart","wheels":"four"}'), dtoClass: $namespace . '\Wagon');
    }

    private function generate(): string
    {
        $namespace = 'ConcreteBase' . bin2hex(random_bytes(6));
        $directory = $this->root . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [
                    'Wagon' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string'], 'colour' => ['type' => 'string']],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['cart' => '#/components/schemas/Cart', 'plain' => '#/components/schemas/Wagon'],
                        ],
                    ],
                    'Cart' => ['allOf' => [
                        ['$ref' => '#/components/schemas/Wagon'],
                        ['type' => 'object', 'properties' => ['wheels' => ['type' => 'integer']]],
                    ]],
                    'Yard' => ['type' => 'object', 'properties' => ['wagon' => ['$ref' => '#/components/schemas/Wagon']]],
                ]],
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
