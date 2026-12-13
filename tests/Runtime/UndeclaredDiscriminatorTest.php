<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A `discriminator.propertyName` no member declares is required on input — it chooses the member — and
 * was dropped from `toArray()`: the member had no field to keep it in, so a payload did not round-trip.
 * It is kept now, and the document is told, with the pointer of the `propertyName`, once.
 */
final class UndeclaredDiscriminatorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-undeclared-discriminator-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testTheDiscriminatorValueRoundTrips(): void
    {
        $namespace = 'UndeclaredDiscriminator' . bin2hex(random_bytes(6));
        $directory = $this->root . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(openApi: $this->document(), outputDirectory: $directory, namespace: $namespace);
        // Members implement the union interface: loaded on demand, in the order PHP needs them.
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace . '\\') && is_file($directory . '/' . substr($class, strlen($namespace) + 1) . '.php')) {
                require_once $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            }
        });
        $deserializer = new DtoDeserializer();

        $square = $deserializer->deserialize(request: $this->request(['kind' => 'square', 'side' => 2]), dtoClass: $namespace . '\Shape');
        $this->assertSame($namespace . '\Square', $square::class);
        $this->assertSame(['side' => 2, 'kind' => 'square'], (new DtoNormalizer())->toArray($square));

        $parrot = $deserializer->deserialize(request: $this->request(['family' => 'Parrot', 'name' => 'Kea', 'words' => 3]), dtoClass: $namespace . '\Parrot');
        $this->assertSame(['name' => 'Kea', 'family' => 'Parrot', 'words' => 3], (new DtoNormalizer())->toArray($parrot));
    }

    #[DataProvider('modes')]
    public function testEveryModeReportsTheUndeclaredDiscriminatorOnce(GenerationMode $mode): void
    {
        $generator = new GenerateDtoCommand();
        $generator->generateFromArray(
            openApi: $this->document(),
            outputDirectory: $this->root . '/' . $mode->tag(),
            namespace: 'UndeclaredDiscriminator' . $mode->tag(),
            mode: $mode->value,
        );

        $reported = array_values(array_filter(
            array: $generator->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, '/discriminator/propertyName'),
        ));
        $this->assertSame(expected: [
            '"propertyName" at #/components/schemas/Shape/discriminator/propertyName is "kind", which is not declared by Square, Circle; it is required on input and written back on output — declare it.',
            '"propertyName" at #/components/schemas/Bird/discriminator/propertyName is "family", which is not declared by Bird; it is required on input and written back on output — declare it.',
        ], actual: $reported);
        // The modes whose serializer does not write the discriminator itself give the member a field
        // to keep it in; Symfony's `DiscriminatorMap` and laravel-data's morph base write it already.
        $square = (string)file_get_contents($this->root . '/' . $mode->tag() . '/Square.php');
        $keepsAField = !in_array($mode, [GenerationMode::Symfony, GenerationMode::LaravelData], true);
        $this->assertSame($keepsAField, str_contains($square, '$kind'), $square);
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

    public function testADeclaredDiscriminatorIsNotReported(): void
    {
        $document = $this->document();
        $document['components']['schemas']['Square']['properties']['kind'] = ['type' => 'string'];
        $document['components']['schemas']['Circle']['properties']['kind'] = ['type' => 'string'];
        $document['components']['schemas']['Bird']['properties']['family'] = ['type' => 'string'];
        $generator = new GenerateDtoCommand();
        $generator->generateFromArray(openApi: $document, outputDirectory: $this->root . '/declared', namespace: 'DeclaredDiscriminator');

        $this->assertSame(expected: [], actual: array_values(array_filter(
            array: $generator->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, 'discriminator'),
        )));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function request(array $payload): Request
    {
        return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string)json_encode($payload));
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Discriminators', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                'Shape' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Square'], ['$ref' => '#/components/schemas/Circle']],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                        'square' => '#/components/schemas/Square',
                        'circle' => '#/components/schemas/Circle',
                    ]],
                ],
                'Square' => ['type' => 'object', 'properties' => ['side' => ['type' => 'integer']]],
                'Circle' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'integer']]],
                'Bird' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string']],
                    'discriminator' => ['propertyName' => 'family'],
                ],
                'Parrot' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Bird'],
                    ['type' => 'object', 'properties' => ['words' => ['type' => 'integer']]],
                ]],
            ]],
        ];
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach ((array)scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
