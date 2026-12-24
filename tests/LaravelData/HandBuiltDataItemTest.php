<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\LaravelData;

use DateTimeImmutable;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\Laravel\HandBuiltDtoItemTest;
use PHPUnit\Framework\TestCase;
use Spatie\LaravelData\Support\Transformation\TransformationContextFactory;

/**
 * A laravel-data DTO built by hand with an item that is no `Data` in its list or map of a `Data` class
 * (`#[DataCollectionOf]`): `toArray()`, `toJson()` and `json_encode()` write the item as it is, and the
 * `Data` items beside it as laravel-data writes them. Up to 5.4 laravel-data transformed every item through a
 * closure typed `BaseData $data`, and an int there was a TypeError. A sound DTO is written as before.
 */
final class HandBuiltDataItemTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/hand-built-data-item-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->directory);
    }

    public function testAnItemThatIsNoDataIsWrittenAsItIs(): void
    {
        LaravelDataContainer::boot();
        $namespace = 'HandBuiltDataItem' . bin2hex(random_bytes(4));
        (new GenerateDtoCommand())->generateFromArray(HandBuiltDtoItemTest::SPEC, $this->directory, $namespace, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA);
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        $shelfClass = $namespace . '\Shelf';
        $tagClass = $namespace . '\Tag';
        $tag = new $tagClass(label: 'a');

        $shelf = new $shelfClass(
            tags: [1, $tag, 'x', ['label' => 'b'], null],
            tagsByName: ['a' => $tag, 'b' => 2],
            tagRows: [[$tag, 3], 4],
        );
        $expected = '{"tags":[1,{"label":"a"},"x",{"label":"b"},null],"tagsByName":{"a":{"label":"a"},"b":2},"tagRows":[[{"label":"a"},3],4]}';
        $this->assertTrue(method_exists($shelf, 'toArray') && method_exists($shelf, 'toJson'));
        $this->assertSame($expected, json_encode($shelf->toArray()));
        $this->assertSame($expected, $shelf->toJson());
        $this->assertSame($expected, json_encode($shelf));
        // The object itself is left as it was built.
        $this->assertSame([1, $tag, 'x', ['label' => 'b'], null], $shelf->tags);

        // A sound shelf is written as before, an empty map as `{}`.
        $sound = new $shelfClass(tags: [$tag, new $tagClass()], tagsByName: []);
        $this->assertSame('{"tags":[{"label":"a"},{}],"tagsByName":{}}', $sound->toJson());
    }

    /**
     * Two lists laravel-data transforms item by item with no `#[DataCollectionOf]` of theirs: one whose item
     * class only the docblock names (`array<ShelfItem>`, its item an `allOf` beside a discriminated union),
     * and a map of a discriminated union of one string alias, which wrote `#[DataCollectionOf(Label::class)]`
     * for a class never written — `CannotFindDataClass` from every transform.
     */
    public function testAListTheDocblockTypesAndAMapOfAnAliasAreWritten(): void
    {
        LaravelDataContainer::boot();
        $namespace = 'HandBuiltDataItem' . bin2hex(random_bytes(4));
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Shelf', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                'Cat' => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string']]],
                'Gear' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                'Label' => ['type' => 'string', 'maxLength' => 8],
                'Shelf' => ['type' => 'object', 'properties' => [
                    'items' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Gear'],
                            ['anyOf' => [['$ref' => '#/components/schemas/Cat']], 'discriminator' => ['propertyName' => 't']],
                        ],
                    ]],
                    'labels' => ['type' => 'object', 'additionalProperties' => [
                        'anyOf' => [['$ref' => '#/components/schemas/Label']],
                        'discriminator' => ['propertyName' => 't'],
                    ]],
                ]],
            ]],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $this->directory, $namespace, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA);
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        $shelfClass = $namespace . '\Shelf';
        $itemClass = $namespace . '\ShelfItemsItem';
        $this->assertTrue(class_exists($itemClass));

        $shelf = new $shelfClass(items: [null, new $itemClass(a: 1), 2], labels: ['x' => 'y', 'z' => 3]);
        $expected = '{"items":[null,{"a":1},2],"labels":{"x":"y","z":3}}';
        $this->assertTrue(method_exists($shelf, 'toArray') && method_exists($shelf, 'toJson'));
        $this->assertSame($expected, json_encode($shelf->toArray()));
        $this->assertSame($expected, $shelf->toJson());
        $this->assertSame($expected, json_encode($shelf));
    }

    /**
     * Asked not to map the property names (`withPropertyNameMapping(false)`), laravel-data writes each value
     * under its PHP name, and every step of the class's own `transform()` looked for it under the wire name:
     * an item that is no `Data` was lost and the list became a map (`{"tagList":{"1":…}}`), an empty object
     * went out as `[]`, a date-time lost its microseconds. With the mapping on nothing changes.
     */
    public function testEveryStepFindsTheValueWithThePropertyNamesUnmapped(): void
    {
        LaravelDataContainer::boot();
        $namespace = 'HandBuiltDataItem' . bin2hex(random_bytes(4));
        $tagSchema = ['$ref' => '#/components/schemas/Tag'];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Box', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                'Tag' => ['type' => 'object', 'required' => ['tag_name'], 'properties' => [
                    'tag_name' => ['type' => 'string'],
                    'made_at' => ['type' => 'string', 'format' => 'date-time'],
                    'sub_tags' => ['type' => 'array', 'items' => $tagSchema],
                ]],
                'Box' => ['type' => 'object', 'properties' => [
                    'tag_list' => ['type' => 'array', 'items' => $tagSchema],
                    'by-name' => ['type' => 'object', 'additionalProperties' => $tagSchema],
                    'inner_box' => ['$ref' => '#/components/schemas/Box'],
                    'widths_map' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                    'title' => ['type' => 'string'],
                ]],
            ]],
        ];
        (new GenerateDtoCommand())->generateFromArray($spec, $this->directory, $namespace, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA);
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        $boxClass = $namespace . '\Box';
        $tagClass = $namespace . '\Tag';
        $tag = static fn(string $name): object => new $tagClass(tagName: $name);
        $unmapped = static fn(): TransformationContextFactory => TransformationContextFactory::create()->withPropertyNameMapping(false);

        $cases = [
            'list, stray first' => [
                new $boxClass(tagList: [7, $tag('a'), $tag('b')]),
                '{"tag_list":[7,{"tag_name":"a"},{"tag_name":"b"}]}',
                '{"tagList":[7,{"tagName":"a"},{"tagName":"b"}]}',
            ],
            'map, stray between' => [
                new $boxClass(byName: ['x' => $tag('a'), 'y' => 5, 'z' => $tag('c')]),
                '{"by-name":{"x":{"tag_name":"a"},"y":5,"z":{"tag_name":"c"}}}',
                '{"byName":{"x":{"tagName":"a"},"y":5,"z":{"tagName":"c"}}}',
            ],
            'nested box' => [
                new $boxClass(innerBox: new $boxClass(tagList: [9, $tag('n')]), title: 'out'),
                '{"inner_box":{"tag_list":[9,{"tag_name":"n"}]},"title":"out"}',
                '{"innerBox":{"tagList":[9,{"tagName":"n"}]},"title":"out"}',
            ],
            'stray inside an item' => [
                new $boxClass(tagList: [new $tagClass(tagName: 'a', subTags: ['bad', $tag('s')])]),
                '{"tag_list":[{"tag_name":"a","sub_tags":["bad",{"tag_name":"s"}]}]}',
                '{"tagList":[{"tagName":"a","subTags":["bad",{"tagName":"s"}]}]}',
            ],
            'empty objects' => [
                new $boxClass(tagList: [1], byName: [], innerBox: new $boxClass(), widthsMap: []),
                '{"tag_list":[1],"by-name":{},"inner_box":{},"widths_map":{}}',
                '{"tagList":[1],"byName":{},"innerBox":{},"widthsMap":{}}',
            ],
            'microseconds' => [
                new $boxClass(tagList: [new $tagClass(tagName: 'd', madeAt: new DateTimeImmutable('2020-01-02T03:04:05.123456+00:00'))]),
                '{"tag_list":[{"tag_name":"d","made_at":"2020-01-02T03:04:05.123456+00:00"}]}',
                '{"tagList":[{"tagName":"d","madeAt":"2020-01-02T03:04:05.123456+00:00"}]}',
            ],
            'sound' => [
                new $boxClass(tagList: [$tag('a')], byName: ['x' => $tag('b')], title: 'T'),
                '{"tag_list":[{"tag_name":"a"}],"by-name":{"x":{"tag_name":"b"}},"title":"T"}',
                '{"tagList":[{"tagName":"a"}],"byName":{"x":{"tagName":"b"}},"title":"T"}',
            ],
        ];
        foreach ($cases as $label => [$box, $mapped, $unmappedJson]) {
            $this->assertTrue(method_exists($box, 'transform') && method_exists($box, 'toJson'));
            $this->assertSame($mapped, $box->toJson(), $label);
            $this->assertSame($mapped, json_encode($box->transform()), $label);
            $this->assertSame($unmappedJson, json_encode($box->transform($unmapped())), $label);
        }
    }
}
