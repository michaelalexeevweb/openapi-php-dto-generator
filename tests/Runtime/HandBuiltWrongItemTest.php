<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\TestCase;

/**
 * A DTO built by hand with an item that is no object where the schema lists maps (`f: [1]` for
 * `items: {type: object, additionalProperties: …}`) or a value that is no object in a map of maps: the
 * validation names it, as it names `[1]` in a list of lists, and `toArray()` writes it as it is. Up to 5.4 the
 * generated `toArray()` mapped each item with `static fn(?array $item)`, and both threw a `TypeError` — in
 * runtime mode through `DtoNormalizer::validate()` and `toArray()`, in laravel mode through the DTO's own.
 */
final class HandBuiltWrongItemTest extends TestCase
{
    private const array SPEC = [
        'openapi' => '3.1.0',
        'info' => ['title' => 'T', 'version' => '1.0.0'],
        'paths' => [],
        'components' => ['schemas' => ['Shelf' => [
            'type' => 'object',
            'properties' => [
                'boxes' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]],
                'rooms' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]],
                'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'integer']]],
            ],
        ]]],
    ];

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/hand-built-item-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->directory);
    }

    public function testTheRuntimeValidationNamesAnItemThatIsNoObject(): void
    {
        $class = $this->generated(mode: 'runtime', namespace: 'HandBuiltItemRuntime');
        $normalizer = new DtoNormalizer();

        $shelf = new $class(boxes: [1, ['a' => 2], 'x'], rooms: ['hall' => 3], rows: [1]);
        $this->assertInstanceOf(GeneratedDtoInterface::class, $shelf);
        $this->assertSame(
            ['field "boxes".0 must be of type object.', 'field "boxes".2 must be of type object.', 'field "rooms".hall must be of type object.', 'field "rows".0 must be of type array.'],
            $normalizer->validate($shelf),
        );
        $this->assertSame('{"boxes":[1,{"a":2},"x"],"rooms":{"hall":3},"rows":[1]}', json_encode($normalizer->toArray($shelf)));
        $this->assertSame('{"boxes":[1,{"a":2},"x"],"rooms":{"hall":3},"rows":[1]}', json_encode($shelf->toArray()));

        // A sound shelf still writes its maps as objects.
        $sound = new $class(boxes: [['a' => 2], []], rooms: ['hall' => ['w' => 1]], rows: [[1]]);
        $this->assertInstanceOf(GeneratedDtoInterface::class, $sound);
        $this->assertSame([], $normalizer->validate($sound));
        $this->assertSame('{"boxes":[{"a":2},{}],"rooms":{"hall":{"w":1}},"rows":[[1]]}', json_encode($normalizer->toArray($sound)));
    }

    public function testTheLaravelDtoWritesAnItemThatIsNoObjectAsItIs(): void
    {
        $class = $this->generated(mode: 'laravel', namespace: 'HandBuiltItemLaravel');

        $shelf = new $class(boxes: [1, ['a' => 2]], rooms: ['hall' => 3]);
        $this->assertTrue(method_exists($shelf, 'toArray'));
        $this->assertSame('{"boxes":[1,{"a":2}],"rooms":{"hall":3}}', json_encode($shelf->toArray()));
    }

    /**
     * @return class-string
     */
    private function generated(string $mode, string $namespace): string
    {
        (new GenerateDtoCommand())->generateFromArray(self::SPEC, $this->directory . '/' . $mode, $namespace, $mode);
        foreach (glob($this->directory . '/' . $mode . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        /** @var class-string $class */
        $class = $namespace . '\Shelf';

        return $class;
    }
}
