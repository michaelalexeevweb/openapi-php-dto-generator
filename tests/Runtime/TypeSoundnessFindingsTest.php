<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the 100 000-schema soaks found after the type soundness pass: a value the schema admits refused
 * because the generated type was narrower, a null a component admits refused, a 3.0 spelling reading
 * otherwise than its 3.1 one, and documents the generator could not name. Each case is the smallest
 * document that showed it.
 */
final class TypeSoundnessFindingsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-soundness-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    /** An enum holds its own cases only: beside a `true` branch, any integer reaches the property. */
    public function testAnEnumBranchBesideTrueDoesNotNarrowTheProperty(): void
    {
        $class = $this->generate(properties: [
            'tint' => [
                'type' => 'integer',
                'anyOf' => [['enum' => ['amber']], true, ['type' => 'object', 'properties' => ['hue' => ['type' => 'null']], 'required' => ['hue']]],
            ],
        ]);

        $this->assertSame(7, $this->deserialize(class: $class, body: '{"tint":7}')->getTint());
    }

    /** A class reads the objects its schema describes; a `true` branch lets any object through. */
    public function testAFreeObjectBranchDoesNotNarrowThePropertyToAClass(): void
    {
        $class = $this->generate(properties: [
            'plate' => [
                'type' => 'object',
                'oneOf' => [true, ['allOf' => [['type' => 'object', 'properties' => ['rim' => ['type' => 'string']], 'required' => ['rim']]]]],
            ],
        ], openapi: '3.1.0');

        $this->assertSame(['dish' => 'x'], (array)$this->deserialize(class: $class, body: '{"plate":{"dish":"x"}}')->toArray()['plate']);
    }

    /** A union member written as no class (a nested union of a string and an object) holds nothing. */
    public function testAUnionWhoseObjectMemberIsNotWrittenDoesNotTypeTheProperty(): void
    {
        $class = $this->generate(
            properties: ['swatch' => ['$ref' => '#/components/schemas/Swatch']],
            components: ['Swatch' => [
                'type' => 'object',
                'anyOf' => [
                    ['anyOf' => [
                        ['type' => 'string'],
                        ['type' => 'object', 'properties' => ['rim' => ['type' => 'number']], 'minProperties' => 1],
                    ]],
                    ['type' => 'object', 'properties' => ['rim' => ['type' => ['array', 'null']]], 'propertyNames' => ['maxLength' => 3]],
                ],
            ]],
            openapi: '3.1.0',
        );

        $this->assertSame(['rim' => 7], (array)$this->deserialize(class: $class, body: '{"swatch":{"rim":7}}')->toArray()['swatch']);
    }

    /** A map value a pattern admits as an object is not read as the list `additionalProperties` names. */
    public function testAPatternValueObjectIsNotReadAsTheAdditionalList(): void
    {
        $class = $this->generate(properties: [
            'shelf' => [
                'type' => ['object', 'null'],
                'patternProperties' => ['^x' => ['type' => ['object', 'null']]],
                'additionalProperties' => ['allOf' => [
                    ['not' => ['type' => 'null']],
                    ['type' => ['integer', 'object', 'null'], 'minProperties' => 1],
                    ['type' => ['array', 'null'], 'minItems' => 1],
                ]],
            ],
        ], openapi: '3.1.0');

        $this->assertNotNull($this->deserialize(class: $class, body: '{"shelf":{"x1":{"z":"a"}}}')->getShelf());
    }

    /** `allOf` of an object-or-null and a condition takes null: the condition pins no type. */
    public function testAComponentAllOfWithAConditionBesideANullableMemberTakesNull(): void
    {
        $class = $this->generate(
            properties: ['lid' => ['$ref' => '#/components/schemas/Lid']],
            components: ['Lid' => ['allOf' => [
                ['type' => ['object', 'null'], 'maxProperties' => 3],
                ['if' => ['type' => 'string'], 'else' => ['type' => ['string', 'array', 'null'], 'pattern' => '^.{2}$']],
            ]]],
            openapi: '3.1.0',
        );

        $this->assertNull($this->deserialize(class: $class, body: '{"lid":null}')->getLid());
    }

    /** A member whose `type` lists null but whose own `allOf` takes objects only lends the `allOf` no null. */
    public function testAMemberThatListsNullButRefusesItLendsNoNull(): void
    {
        $class = $this->generate(
            properties: ['lid' => ['$ref' => '#/components/schemas/Lid']],
            components: ['Lid' => ['allOf' => [
                ['type' => ['object', 'null'], 'allOf' => [['type' => 'object', 'properties' => ['rim' => ['type' => 'string']]]]],
                ['maxProperties' => 3],
            ]]],
            openapi: '3.1.0',
        );

        $this->assertRejected(class: $class, body: '{"lid":null}', message: 'lid');
    }

    /**
     * 3.0 `{$ref, nullable: true}` in an `allOf` is that object or null, no parent: a closed sibling does
     * not take its keys, as the 3.1 spelling `anyOf: [{$ref}, {type: null}]` does not.
     */
    public function testANullableReferenceMemberLendsNoNamesToAClosedSibling(): void
    {
        $class = $this->generate(
            properties: ['crate' => ['allOf' => [
                ['type' => 'object', 'properties' => ['lid' => ['type' => 'string']], 'additionalProperties' => false],
                ['$ref' => '#/components/schemas/Fox', 'nullable' => true],
            ]]],
            components: ['Fox' => ['type' => 'object', 'required' => ['paw'], 'properties' => ['paw' => ['type' => 'integer']]]],
        );

        $this->assertRejected(class: $class, body: '{"crate":{"lid":"x","paw":1}}', message: 'additional property "paw"');
    }

    /** A 3.0 inline `nullable` object member still lends its names to a closed sibling, as `[object, null]` does. */
    public function testANullableInlineMemberLendsItsNamesToAClosedSibling(): void
    {
        $class = $this->generate(properties: ['crate' => ['allOf' => [
            ['type' => 'object', 'properties' => ['lid' => ['type' => 'string']], 'additionalProperties' => false],
            ['type' => 'object', 'nullable' => true, 'properties' => ['paw' => ['type' => 'integer']]],
        ]]]);

        $this->assertSame(['lid' => 'x', 'paw' => 1], $this->deserialize(class: $class, body: '{"crate":{"lid":"x","paw":1}}')->getCrate()?->toArray());
    }

    /** A component whose own keys describe an object is one, whatever null its `allOf` members admit. */
    public function testAComponentObjectByItsOwnKeysTakesNoOtherValue(): void
    {
        $class = $this->generate(
            properties: ['lid' => ['$ref' => '#/components/schemas/Lid']],
            components: ['Lid' => [
                'allOf' => [
                    ['anyOf' => [
                        ['if' => false, 'then' => ['const' => [1, 2]], 'else' => ['enum' => [[1, 2]]]],
                        ['type' => ['array', 'null'], 'items' => ['type' => 'number']],
                    ]],
                    ['if' => ['type' => ['integer', 'object', 'null'], 'multipleOf' => 3], 'then' => ['enum' => [1]]],
                ],
                'unevaluatedProperties' => false,
            ]],
            openapi: '3.1.0',
        );

        $this->assertRejected(class: $class, body: '{"lid":[1]}', message: 'lid');
        $this->assertRejected(class: $class, body: '{"lid":null}', message: 'lid');
    }

    /** A list a pattern admits as a map value takes the null items its schema allows. */
    public function testAPatternValueListTakesTheNullItemsItAllows(): void
    {
        $class = $this->generate(properties: [
            'shelf' => [
                'type' => 'object',
                'patternProperties' => ['^x' => ['type' => 'array', 'items' => ['type' => ['object', 'null'], 'properties' => ['peg' => ['enum' => [null, 'one']]]]]],
                'additionalProperties' => false,
            ],
        ], openapi: '3.1.0');

        $items = $this->deserialize(class: $class, body: '{"shelf":{"x1":[{},null]}}')->getShelf()['x1'];
        $this->assertCount(2, $items);
        $this->assertNull($items[1]);
    }

    /** A `true` branch nested in a union of scalars and a list lets an object through. */
    public function testAFreeBranchBesideScalarsAndAListTakesAnObject(): void
    {
        $class = $this->generate(properties: [
            'knob' => ['anyOf' => [
                ['type' => ['string', 'null']],
                ['anyOf' => [true, ['oneOf' => [['type' => 'boolean'], ['type' => ['number', 'null']]]]]],
                ['type' => 'array', 'items' => ['type' => 'string']],
            ]],
        ], openapi: '3.1.0');

        $this->assertNotNull($this->deserialize(class: $class, body: '{"knob":{"dial":1}}')->getKnob());
    }

    /** A date class holds the strings a date branch admits, not those a `true` branch beside it lets through. */
    public function testADateBranchBesideTrueDoesNotNarrowTheStrings(): void
    {
        $class = $this->generate(properties: [
            'stamp' => ['type' => 'string', 'anyOf' => [['type' => 'string', 'format' => 'date'], true, ['type' => 'boolean']]],
        ], openapi: '3.1.0');

        $this->assertSame('teal', $this->deserialize(class: $class, body: '{"stamp":"teal"}')->getStamp());
    }

    /** A 3.0 `nullable` branch whose `not` refuses null is no match for null, and lends `oneOf` none. */
    public function testANullableBranchWhoseNotRefusesNullDoesNotTakeIt(): void
    {
        $class = $this->generate(properties: [
            'tint' => ['oneOf' => [
                ['type' => 'string', 'nullable' => true, 'not' => ['type' => 'integer', 'nullable' => true, 'maximum' => 4]],
                ['allOf' => [
                    ['anyOf' => [['type' => 'number', 'nullable' => true], ['type' => 'string', 'nullable' => true]]],
                    ['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'exclusiveMaximum' => true],
                ]],
            ]],
        ]);

        $this->assertRejected(class: $class, body: '{"tint":null}', message: 'tint');
    }

    /** A `not` naming an object, or refusing null itself, leaves a 3.0 `nullable` branch taking null. */
    public function testANullableBranchWhoseNotTakesNoNullStillTakesIt(): void
    {
        $class = $this->generate(
            properties: [
                'tint' => ['oneOf' => [
                    ['type' => 'integer', 'nullable' => true, 'not' => ['$ref' => '#/components/schemas/Fox']],
                    ['type' => 'number', 'nullable' => true, 'maximum' => 5, 'exclusiveMaximum' => true],
                ]],
                'hue' => ['oneOf' => [
                    ['type' => 'integer', 'nullable' => true, 'minimum' => 0],
                    ['type' => 'integer', 'nullable' => true, 'not' => ['type' => 'object', 'nullable' => true, 'not' => ['type' => 'integer', 'nullable' => true]]],
                ]],
            ],
            components: ['Fox' => ['type' => 'object', 'required' => ['paw'], 'properties' => ['paw' => ['type' => 'integer']]]],
        );

        $dto = $this->deserialize(class: $class, body: '{"tint":null,"hue":null}');
        $this->assertNull($dto->getTint());
        $this->assertNull($dto->getHue());
    }

    /** A `not` is read as JSON Schema reads it, not as a component: here it refuses null, and so does the reference. */
    public function testAComponentWhoseNotRefusesNullIsNoNullableReference(): void
    {
        $class = $this->generate(
            properties: ['lid' => ['$ref' => '#/components/schemas/Lid']],
            components: ['Lid' => ['not' => ['anyOf' => [['not' => ['type' => 'boolean']], ['type' => 'integer']], 'unevaluatedProperties' => false]]],
        );

        $this->assertRejected(class: $class, body: '{"lid":null}', message: 'lid');
    }

    /** A `type: null` member beside a `const` that refuses null is no null branch: the union refuses null. */
    public function testATypeNullMemberRefusedByItsConstIsNoNullBranch(): void
    {
        $class = $this->generate(properties: ['tint' => ['oneOf' => [['type' => 'array', 'minItems' => 0, 'maxItems' => 2], ['type' => 'array', 'items' => ['type' => 'object'], 'minItems' => 1], ['allOf' => [['type' => 'null'], ['oneOf' => [['enum' => [['k' => 1], null, 1]], ['enum' => [null]], ['type' => 'string']]], ['const' => 'a']]]]]], openapi: '3.1.0');

        $this->assertRejected(class: $class, body: '{"tint":null}', message: 'tint');
    }

    /** A branch no value satisfies gets no class, and lends no class to another branch. */
    public function testAnUnsatisfiableBranchLendsNoClassToAnother(): void
    {
        $class = $this->generate(properties: ['tint' => ['oneOf' => [['allOf' => [['type' => 'object', 'patternProperties' => ['^x' => ['type' => ['integer', 'boolean', 'null'], 'minimum' => -1, 'multipleOf' => 2]], 'maxProperties' => 3], true, ['type' => 'object']]], ['oneOf' => [['type' => 'integer', 'multipleOf' => 3], ['type' => 'object', 'properties' => ['b' => ['type' => 'string', 'maxLength' => 2, 'format' => 'uri'], 'c' => ['type' => 'string', 'maxLength' => 3]], 'required' => ['b'], 'minProperties' => 1, 'dependentRequired' => ['b' => ['c']], 'dependentSchemas' => ['b' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'pattern' => 'b']], 'minProperties' => 2]]]], 'type' => 'string'], ['type' => 'string', 'format' => 'ipv4']], 'unevaluatedProperties' => false]], openapi: '3.1.0');

        $this->assertNotNull($this->deserialize(class: $class, body: '{"tint":{}}'));
    }

    /** Objects arriving by two branches need two holders: one class for both is too narrow. */
    public function testObjectsByTwoBranchesNeedTwoHolders(): void
    {
        $class = $this->generate(properties: ['tint' => ['anyOf' => [['anyOf' => [['type' => 'object', 'patternProperties' => ['^x' => ['type' => 'integer', 'maximum' => 4, 'multipleOf' => 3]], 'unevaluatedProperties' => ['type' => 'string', 'minLength' => 2]], ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => ['string', 'number', 'null'], 'maxLength' => 2, 'exclusiveMinimum' => 1, 'exclusiveMaximum' => 7], 'c' => ['enum' => ['one']]], 'required' => ['b', 'c']]], 'type' => 'object'], ['enum' => ['one']], ['type' => ['array', 'null'], 'items' => ['not' => ['type' => 'boolean'], 'type' => 'integer']]]]], openapi: '3.1.0');

        $this->assertNotNull($this->deserialize(class: $class, body: '{"tint":{}}'));
    }

    /** A 3.1 enum component whose `type` lists null but whose `enum` does not refuses null. */
    public function testA31EnumComponentWhoseEnumLeavesNullOutRefusesNull(): void
    {
        $class = $this->generate(
            properties: ['tint' => ['$ref' => '#/components/schemas/Tint']],
            components: ['Tint' => ['allOf' => [['enum' => [1]], ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 6]]]],
            openapi: '3.1.0',
        );

        $this->assertRejected(class: $class, body: '{"tint":null}', message: 'tint');
    }

    /** The component convention reads the component, not a branch of it: a branch with keys still takes null. */
    public function testTheConventionDoesNotReadAComponentsBranches(): void
    {
        $class = $this->generate(
            properties: ['tint' => ['$ref' => '#/components/schemas/Tint']],
            components: ['Tint' => ['oneOf' => [
                ['type' => 'string'],
                ['anyOf' => [['if' => ['type' => 'string', 'maxLength' => 4], 'then' => ['enum' => [true]], 'else' => true], ['type' => 'number']], 'unevaluatedProperties' => false],
                ['not' => ['type' => ['string', 'array'], 'format' => 'date']],
            ]]],
            openapi: '3.1.0',
        );

        $this->assertRejected(class: $class, body: '{"tint":null}', message: 'tint');
    }

    /** A component branch that holds no object beside the union's `type: object` gets no member class. */
    public function testAComponentBranchWithNoObjectBesideTheUnionsTypeGetsNoClass(): void
    {
        $class = $this->generate(
            properties: ['tint' => ['$ref' => '#/components/schemas/Tint']],
            components: ['Tint' => ['oneOf' => [['allOf' => [['type' => ['object', 'null'], 'properties' => ['a' => false, 'c' => ['type' => 'string', 'minLength' => 0, 'format' => 'date']], 'required' => ['c'], 'unevaluatedProperties' => ['enum' => [[1, 2]]]], ['enum' => [null, 'one', [1, 2]]]], 'type' => 'object'], ['if' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2, 'format' => 'email'], 'then' => ['type' => ['string', 'null'], 'minLength' => 0, 'maxLength' => 4, 'format' => 'date-time']]], 'type' => 'object']],
            openapi: '3.1.0',
        );

        $this->assertNotNull($this->deserialize(class: $class, body: '{"tint":{"a":1}}')->getTint());
    }

    /** A class never extends an enum an `allOf` names: the enum is merged as a value. */
    public function testAnItemAllOfNamingAnEnumGenerates(): void
    {
        $class = $this->generate(
            properties: ['rack' => ['allOf' => [
                ['type' => 'array', 'items' => ['type' => 'object', 'nullable' => true, 'required' => ['c'], 'properties' => ['c' => ['type' => 'integer']]]],
                ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/Hue'], ['type' => 'integer']]]],
            ]]],
            components: ['Hue' => ['type' => 'string', 'enum' => ['red', 'teal']]],
        );

        $this->assertSame([], $this->deserialize(class: $class, body: '{"rack":[]}')->toArray()['rack']);
        foreach (glob(dirname((string)(new ReflectionClass($class))->getFileName()) . '/*.php') ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression('/^final class \w+ extends Hue\b/m', (string)file_get_contents($file), basename($file));
        }
    }

    /** A map whose pattern values are strings is not typed by the lists `additionalProperties` names. */
    public function testAPatternValueStringIsNotTypedAsTheAdditionalList(): void
    {
        $class = $this->generate(properties: [
            'shelf' => [
                'type' => ['object', 'null'],
                'patternProperties' => ['^x' => ['const' => 'a']],
                'additionalProperties' => ['not' => ['not' => ['enum' => [1]], 'type' => ['string', 'null']], 'type' => 'array'],
            ],
        ], openapi: '3.1.0');

        $this->assertSame(['x1' => 'a'], (array)$this->deserialize(class: $class, body: '{"shelf":{"x1":"a"}}')->getShelf());
    }

    /** Keys said beside a union with a `true` branch make no class of their own: any object reaches. */
    public function testObjectKeysBesideAFreeUnionDoNotNarrowToTheBranchClass(): void
    {
        $class = $this->generate(properties: [
            'plate' => [
                'anyOf' => [
                    ['type' => 'object', 'properties' => ['rim' => ['type' => ['object', 'null'], 'properties' => ['hue' => ['type' => 'null']], 'minProperties' => 2]], 'required' => ['rim'], 'minProperties' => 1],
                    true,
                ],
                'type' => 'object',
                'unevaluatedProperties' => false,
            ],
        ], openapi: '3.1.0');

        $this->assertNotNull($this->deserialize(class: $class, body: '{"plate":{}}'));
    }

    /** Two branches naming their item alike, one a class, one an enum: the second takes the next name. */
    public function testAnItemClassAndAnItemEnumOfOneNameBothGenerate(): void
    {
        $class = $this->generate(properties: [
            'rack' => ['oneOf' => [
                ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['peg' => ['type' => 'string']], 'required' => ['peg']]],
                ['type' => 'array', 'items' => ['enum' => ['one']], 'minItems' => 2],
            ]],
        ]);

        $this->assertSame(['one', 'one'], $this->deserialize(class: $class, body: '{"rack":["one","one"]}')->toArray()['rack']);
    }

    /** A one-letter component names its inline union members as a reference to them does. */
    public function testAOneLetterUnionComponentGenerates(): void
    {
        $class = $this->generate(
            properties: ['knob' => ['$ref' => '#/components/schemas/K']],
            components: ['K' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['dial' => ['type' => 'string']], 'required' => ['dial']],
                ['type' => 'object', 'properties' => ['turn' => ['type' => 'integer']], 'required' => ['turn']],
            ]]],
        );

        $this->assertSame(['dial' => 'x'], $this->deserialize(class: $class, body: '{"knob":{"dial":"x"}}')->getKnob()?->toArray());
    }

    /** A class never extends a component no class is written for: a scalar `$ref` in an `allOf` is merged. */
    public function testAnItemClassDoesNotExtendAScalarComponent(): void
    {
        $class = $this->generate(
            properties: ['tray' => ['$ref' => '#/components/schemas/Shelf']],
            components: [
                'Hue' => ['type' => 'string', 'enum' => ['red', 'teal']],
                'Count' => ['type' => 'integer', 'maximum' => 5],
                'Shelf' => ['allOf' => [
                    ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['rim' => ['type' => 'integer']]]],
                    ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/Hue', 'nullable' => true], ['$ref' => '#/components/schemas/Count']]]],
                ]],
            ],
        );

        $this->assertSame([], $this->deserialize(class: $class, body: '{"tray":[]}')->getTray());
        $item = (new ReflectionClass($class))->getNamespaceName() . '\ProbeTrayItem';
        $this->assertTrue(class_exists($item));
        $this->assertFalse((new ReflectionClass($item))->getParentClass());
    }

    /**
     * Of two members that hold the same keys, the one built is one the value passed through: a map of objects
     * that holds `rim` refuses the list `[1]`, the member that declares `rim` a list takes it.
     */
    public function testAJudgedUnionValueIsBuiltAsTheMemberThatAcceptsIt(): void
    {
        $class = $this->generate(properties: [
            'tray' => ['anyOf' => [
                ['type' => 'object', 'properties' => ['dial' => ['type' => 'object']], 'additionalProperties' => ['type' => 'object', 'required' => ['dial']]],
                ['type' => 'object', 'properties' => ['rim' => ['type' => 'array']], 'required' => ['rim']],
            ]],
        ], openapi: '3.1.0');

        $this->assertSame('{"tray":{"rim":[1]}}', $this->deserialize(class: $class, body: '{"tray":{"rim":[1]}}')->toJson());
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $components
     */
    private function generate(array $properties, array $components = [], string $openapi = '3.0.3'): string
    {
        $namespace = 'Soundness' . bin2hex(random_bytes(8));
        $directory = $this->root . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => $openapi,
                'info' => ['title' => 'Soundness', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [...$components, 'Probe' => ['type' => 'object', 'properties' => $properties]]],
            ],
            outputDirectory: $directory,
            namespace: $namespace,
        );
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            $file = $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
                require_once $file;
            }
        });

        return $namespace . '\Probe';
    }

    private function deserialize(string $class, string $body): mixed
    {
        $request = Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $body,
        );

        return (new DtoDeserializer())->deserialize($request, $class);
    }

    private function assertRejected(string $class, string $body, string $message): void
    {
        try {
            $this->deserialize(class: $class, body: $body);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }
        $this->fail(sprintf('%s must be rejected.', $body));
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
