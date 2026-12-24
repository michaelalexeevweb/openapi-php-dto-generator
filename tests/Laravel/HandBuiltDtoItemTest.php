<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\TestCase;

/**
 * A laravel DTO built by hand with an item that is not the class its list or map promises — an int, a
 * string, an array, a null — where PHP's `array` lets it: `toArray()`, `jsonSerialize()` and `json_encode()`
 * write the item as it is, for the application's validation of the response to name. Up to 5.4 the item
 * closures were typed (`static fn(JsonSerializable $item)`, `static fn(Shade $item)`, `static fn(array $row)`)
 * and each threw a TypeError; so did `->toArray()` on a property held as `mixed`. A sound DTO is written as before.
 */
final class HandBuiltDtoItemTest extends TestCase
{
    public const array SPEC = [
        'openapi' => '3.1.0',
        'info' => ['title' => 'T', 'version' => '1.0.0'],
        'paths' => [],
        'components' => ['schemas' => [
            'Shade' => ['type' => 'string', 'enum' => ['red', 'blue']],
            'Tag' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string']]],
            'Shelf' => [
                'type' => 'object',
                'required' => ['tags'],
                'properties' => [
                    'tags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']],
                    'tagsByName' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Tag']],
                    'tagRows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']]],
                    'tagRowsByName' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']]],
                    'shades' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Shade']],
                    'shadesByName' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Shade']],
                    // An inline `discriminator` over no class: held as `mixed`.
                    'pick' => ['oneOf' => [['type' => 'null']], 'discriminator' => ['propertyName' => 'kind', 'mapping' => ['tag' => '#/components/schemas/Tag']]],
                ],
            ],
        ]],
    ];

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/hand-built-dto-item-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->directory);
    }

    public function testAnItemThatIsNotTheClassIsWrittenAsItIs(): void
    {
        $namespace = 'HandBuiltDtoItem' . bin2hex(random_bytes(4));
        (new GenerateDtoCommand())->generateFromArray(self::SPEC, $this->directory, $namespace, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL);
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        $shelfClass = $namespace . '\Shelf';
        $tagClass = $namespace . '\Tag';
        $shadeClass = $namespace . '\Shade';
        $tag = new $tagClass(label: 'a');

        $shelf = new $shelfClass(
            tags: [1, $tag, 'x', ['label' => 'b'], null],
            tagsByName: ['a' => $tag, 'b' => 2],
            tagRows: [[$tag, 3], 4, null],
            tagRowsByName: ['a' => [$tag, 'x'], 'b' => 5],
            shades: [$shadeClass::from('red'), 'green', 6],
            shadesByName: ['a' => $shadeClass::from('blue'), 'b' => null],
            pick: 7,
        );
        $expected = '{"tags":[1,{"label":"a"},"x",{"label":"b"},null],"tagsByName":{"a":{"label":"a"},"b":2},'
            . '"tagRows":[[{"label":"a"},3],4,null],"tagRowsByName":{"a":[{"label":"a"},"x"],"b":5},'
            . '"shades":["red","green",6],"shadesByName":{"a":"blue","b":null},"pick":7}';
        $this->assertTrue(method_exists($shelf, 'toArray'));
        $this->assertSame($expected, json_encode($shelf->toArray()));
        $this->assertSame($expected, json_encode($shelf));

        // A sound shelf is written as before: each item as its class writes it, a map as an object.
        $sound = new $shelfClass(tags: [$tag], tagsByName: [], tagRows: [[$tag]], shades: [$shadeClass::from('red')], pick: new $tagClass());
        $this->assertSame('{"tags":[{"label":"a"}],"tagsByName":{},"tagRows":[[{"label":"a"}]],"shades":["red"],"pick":{}}', json_encode($sound));
    }
}
