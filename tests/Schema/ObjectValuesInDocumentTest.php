<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Schema;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentValues;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * `{}` and `{"0": "a"}` in a `const`, an `enum`, a `default` or an example are objects, read from a file
 * as from an array. Through 5.1 a document was read as PHP arrays, where both are lists: generation
 * stopped on the `const` and the `enum` ("which the schema itself refuses"), and warned on the example.
 */
final class ObjectValuesInDocumentTest extends TestCase
{
    private const string YAML = <<<'YAML'
        openapi: 3.1.0
        info: {title: T, version: '1'}
        paths: {}
        components:
          schemas:
            Probe:
              type: object
              properties:
                pinned: {type: object, const: {'0': alpha, '1': beta}}
                picked: {type: object, enum: [{'0': alpha}]}
                empty: {type: object, const: {}}
                withDefault: {type: object, default: {'0': alpha}}
                sample: {type: object, example: {'0': alpha, '1': beta}}
                samples: {type: object, examples: [{'0': alpha}]}
        YAML;

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/object-values-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->directory);
    }

    #[DataProvider('documents')]
    public function testAnObjectWithListKeysGeneratesWithoutAWord(string $extension): void
    {
        $file = $this->directory . '/spec.' . $extension;
        $text = $extension === 'yaml' ? self::YAML : (string)json_encode(Yaml::parse(self::YAML, Yaml::PARSE_OBJECT_FOR_MAP));
        file_put_contents($file, $text);

        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromFile($file, $this->directory . '/out', 'ObjectValues' . bin2hex(random_bytes(4)));
        } finally {
            $output = (string)ob_get_clean();
        }

        $this->assertStringNotContainsString('refuses', $output);
        $this->assertStringNotContainsString('not of the schema', $output);
        $class = (string)file_get_contents($this->directory . '/out/Probe.php');
        $this->assertStringContainsString('Example: {"0":"alpha","1":"beta"}', $class);
        $this->assertStringContainsString("'const' => ['x-php-object' => []]", $class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function documents(): iterable
    {
        yield 'YAML' => ['yaml'];
        yield 'JSON' => ['json'];
    }

    public function testOnlyValuesAreMarked(): void
    {
        $read = DocumentValues::fromObjects((object)[
            'properties' => (object)[
                // a property NAMED like a value keyword is a schema, and `{}` there stays `[]`
                'default' => new stdClass(),
                'const' => (object)['type' => 'object', 'const' => new stdClass()],
            ],
            'items' => new stdClass(),
            'default' => (object)['nested' => new stdClass(), 'list' => [new stdClass()]],
            'enum' => [(object)['x-php-object' => 'alpha'], (object)['red' => 1]],
            'x-anything' => new stdClass(),
        ]);

        $this->assertSame([
            'properties' => [
                'default' => [],
                'const' => ['type' => 'object', 'const' => ['x-php-object' => []]],
            ],
            'items' => [],
            'default' => ['nested' => ['x-php-object' => []], 'list' => [['x-php-object' => []]]],
            // an object whose only member is the mark is marked too: the mark is never ambiguous
            'enum' => [['x-php-object' => ['x-php-object' => 'alpha']], ['red' => 1]],
            'x-anything' => [],
        ], $read);
        $this->assertSame(['nested' => [], 'list' => [[]]], DocumentValues::plain($read['default']));
    }
}
