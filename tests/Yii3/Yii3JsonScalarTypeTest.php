<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Yii3;

use PHPUnit\Framework\TestCase;

/**
 * A JSON body says `true`, `5` and `1.5`; `"1"`, `1` and `"0"` are no boolean there, and `"5"` and `"1.5"`
 * no number. yii3's raw `#[Validate]` used the lenient rules a query string needs, so a JSON body took
 * them — at the top, in a nested object and as a list item. A parameter and a form body arrive as text
 * and keep the lenient reading.
 */
final class Yii3JsonScalarTypeTest extends TestCase
{
    use GeneratesYii3Input;

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $scalars = [
            'flag' => ['type' => 'boolean'],
            'size' => ['type' => 'integer'],
            'weight' => ['type' => 'number'],
            'level' => ['$ref' => '#/components/schemas/Level'],
        ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/widgets' => [
                    'post' => [
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]],
                        ],
                        'responses' => ['204' => ['description' => 'OK']],
                    ],
                    'get' => [
                        'parameters' => [
                            ['name' => 'flag', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                            ['name' => 'size', 'in' => 'query', 'schema' => ['type' => 'integer']],
                            ['name' => 'weight', 'in' => 'query', 'schema' => ['type' => 'number']],
                            ['name' => 'level', 'in' => 'query', 'schema' => ['$ref' => '#/components/schemas/Level']],
                        ],
                        'responses' => ['204' => ['description' => 'OK']],
                    ],
                ],
                '/api/test/gadgets' => [
                    'post' => [
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/x-www-form-urlencoded' => ['schema' => ['$ref' => '#/components/schemas/Gadget']]],
                        ],
                        'responses' => ['204' => ['description' => 'OK']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Level' => ['type' => 'integer', 'enum' => [1, 2]],
                    'Knob' => ['type' => 'object', 'properties' => $scalars],
                    'Widget' => [
                        'type' => 'object',
                        'properties' => [
                            ...$scalars,
                            'knob' => ['$ref' => '#/components/schemas/Knob'],
                            'flags' => ['type' => 'array', 'items' => ['type' => 'boolean']],
                            'sizes' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            'weights' => ['type' => 'array', 'items' => ['type' => 'number']],
                            'levels' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Level']],
                            'tally' => ['oneOf' => [['type' => 'integer'], ['type' => 'boolean']]],
                        ],
                    ],
                    'Gadget' => ['type' => 'object', 'properties' => $scalars],
                ],
            ],
        ];
    }

    public function testAJsonBodyRefusesAStringOrZeroOneForAScalar(): void
    {
        $class = $this->generateSpec(self::spec()) . '\Widget';
        $verdict = fn(array $payload): array => $this->messages((new Yii3Container())->hydrateValidated($class, $payload));

        $this->assertSame(expected: [], actual: $verdict([
            'flag' => true,
            'size' => 5,
            'weight' => 1.5,
            'level' => 2,
            'knob' => ['flag' => false, 'size' => -3, 'weight' => 2, 'level' => 1],
            'flags' => [true, false],
            'sizes' => [1, 42.0],
            'weights' => [1, 2.5],
            'levels' => [1, 2],
        ]));
        // An integral float IS an integer in JSON, and an integer is a number.
        $this->assertSame([], $verdict(['size' => 42.0, 'weight' => 7]));
        // A union of scalars reads its numeric member the same way.
        $this->assertSame([], $verdict(['tally' => 5]));
        $this->assertSame([], $verdict(['tally' => false]));
        $this->assertArrayHasKey('tally', $verdict(['tally' => '5']));
        $this->assertArrayHasKey('tally', $verdict(['tally' => '1']));

        $refused = [
            'flag' => ['"1"' => '1', '1' => 1, '"0"' => '0', '0' => 0, '"true"' => 'true'],
            'size' => ['"5"' => '5', 'true' => true],
            'weight' => ['"5"' => '5', '"1.5"' => '1.5', 'true' => true],
            'level' => ['"1"' => '1'],
        ];
        foreach ($refused as $name => $values) {
            foreach ($values as $spelled => $value) {
                $this->assertNotSame([], $verdict([$name => $value]), $name . ' ' . $spelled);
                $this->assertNotSame([], $verdict(['knob' => [$name => $value]]), 'knob.' . $name . ' ' . $spelled);
            }
        }
        $listed = [
            'flags' => ['"1"' => '1', '1' => 1, '"0"' => '0'],
            'sizes' => ['"5"' => '5'],
            'weights' => ['"1.5"' => '1.5', '"5"' => '5'],
            'levels' => ['"1"' => '1'],
        ];
        foreach ($listed as $name => $values) {
            foreach ($values as $spelled => $value) {
                $this->assertArrayHasKey($name . '.1', $verdict([$name => [$name === 'flags' ? true : 1, $value]]), $name . ' item ' . $spelled);
            }
        }
    }

    public function testAFormBodyAndAParameterKeepTheTextReading(): void
    {
        $namespace = $this->generateSpec(self::spec());

        $form = (new Yii3Container())->hydrateValidatedInput(
            class: $namespace . '\Gadget',
            payload: ['flag' => '1', 'size' => '5', 'weight' => '1.5', 'level' => '2'],
        );
        $this->assertSame([], $this->messages($form->getValidationResult() ?? $this->fail('no verdict')));
        $this->assertSame(expected: ['flag' => true, 'size' => 5, 'weight' => 1.5], actual: [
            'flag' => $form->getFlag(),
            'size' => $form->getSize(),
            'weight' => $form->getWeight(),
        ]);

        $query = (new Yii3Container())->hydrateValidatedInput(
            class: $namespace . '\ApiTestWidgetsGetQueryParams',
            payload: [],
            method: 'GET',
            uri: '/api/test/widgets',
            query: ['flag' => 'true', 'size' => '5', 'weight' => '1.5', 'level' => '1'],
        );
        $this->assertSame([], $this->messages($query->getValidationResult() ?? $this->fail('no verdict')));
        $this->assertSame([true, 5, 1.5], [$query->getFlag(), $query->getSize(), $query->getWeight()]);
    }
}
