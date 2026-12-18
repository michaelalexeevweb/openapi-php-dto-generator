<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Schema;

use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each rule of {@see SchemaNormalizer} on its own, and each site it must leave as written.
 */
final class SchemaNormalizerTest extends TestCase
{
    private const string REF = '#/components/schemas/';

    /**
     * @param array<string, mixed> $property
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $components
     */
    #[DataProvider('propertyRewrites')]
    public function testAPropertySchemaComesOutCanonical(string $openApi, array $property, array $expected, array $components = []): void
    {
        $normalized = (new SchemaNormalizer())->normalize(self::document(openApi: $openApi, property: $property, components: $components));

        $this->assertSame($expected, $normalized['components']['schemas']['Probe']['properties']['shade']);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3?: array<string, mixed>}>
     */
    public static function propertyRewrites(): iterable
    {
        $teal = ['Teal' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]]];

        $branches = [['$ref' => self::REF . 'Teal'], ['required' => ['tag'], 'properties' => ['tag' => true]]];
        yield 'rule 10: a union of objects beside an object member moves beside the allOf' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['oneOf' => $branches, 'discriminator' => ['propertyName' => 'tag']]]],
            ['allOf' => [['$ref' => self::REF . 'Teal']], 'oneOf' => $branches, 'discriminator' => ['propertyName' => 'tag']],
            $teal,
        ];
        yield 'rule 10: a union of scalars stays inside the allOf' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]]],
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]]],
            $teal,
        ];
        yield 'rule 10: the keyword already beside the allOf, nothing moves' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['oneOf' => $branches]], 'oneOf' => [['required' => ['a']], ['required' => ['b']]]],
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['oneOf' => $branches]], 'oneOf' => [['required' => ['a']], ['required' => ['b']]]],
            $teal,
        ];

        yield 'one-member allOf merged with its annotations' => [
            '3.1.0',
            ['description' => 'A shade.', 'allOf' => [['type' => 'string', 'maxLength' => 4]]],
            ['type' => 'string', 'maxLength' => 4, 'description' => 'A shade.'],
        ];
        yield 'nested one-member wrappers' => [
            '3.1.0',
            ['allOf' => [['oneOf' => [['anyOf' => [['type' => 'integer']]]]]]],
            ['type' => 'integer'],
        ];
        yield 'bare wrapper around a reference is the reference' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal']]],
            ['$ref' => self::REF . 'Teal'],
            $teal,
        ];
        yield 'one-member union of a reference is the reference (a union of one class is the class)' => [
            '3.1.0',
            ['type' => 'array', 'items' => ['oneOf' => [['$ref' => self::REF . 'Teal']]]],
            ['type' => 'array', 'items' => ['$ref' => self::REF . 'Teal']],
            $teal,
        ];
        yield 'annotated one-member union of a reference is kept' => [
            '3.1.0',
            ['anyOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'Kept.'],
            ['anyOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'Kept.'],
            $teal,
        ];
        yield 'annotated wrapper around a reference is the annotated reference' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'Kept.'],
            ['$ref' => self::REF . 'Teal', 'description' => 'Kept.'],
            $teal,
        ];
        yield '3.0 nullable reference idiom is the marked bare reference' => [
            '3.0.3',
            ['allOf' => [['$ref' => self::REF . 'Teal']], 'nullable' => true],
            ['$ref' => self::REF . 'Teal', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true],
            $teal,
        ];
        yield '3.0 nullable beside a reference is marked honoured' => [
            '3.0.3',
            ['$ref' => self::REF . 'Teal', 'nullable' => true, 'description' => 'D.'],
            ['$ref' => self::REF . 'Teal', 'nullable' => true, 'description' => 'D.', SchemaNormalizer::HONOURED_NULLABLE => true],
            $teal,
        ];
        yield '3.1 annotated reference stays bare' => [
            '3.1.0',
            ['$ref' => self::REF . 'Teal', 'description' => 'D.', 'x-note' => 'n'],
            ['$ref' => self::REF . 'Teal', 'description' => 'D.', 'x-note' => 'n'],
            $teal,
        ];
        yield 'reference with an asserting sibling kept' => [
            '3.1.0',
            ['type' => 'array', 'items' => ['$ref' => self::REF . 'Teal', 'minProperties' => 1]],
            ['type' => 'array', 'items' => ['$ref' => self::REF . 'Teal', 'minProperties' => 1]],
            $teal,
        ];
        yield '3.1 nullable beside a reference kept (no keyword there)' => [
            '3.1.0',
            ['$ref' => self::REF . 'Teal', 'nullable' => true, 'description' => 'D.'],
            ['$ref' => self::REF . 'Teal', 'nullable' => true, 'description' => 'D.'],
            $teal,
        ];
        yield '3.0 annotated reference stays bare (siblings honoured)' => [
            '3.0.3',
            ['$ref' => self::REF . 'Teal', 'title' => 'T', 'deprecated' => true],
            ['$ref' => self::REF . 'Teal', 'title' => 'T', 'deprecated' => true],
            $teal,
        ];
        yield 'annotated reference inside a bare wrapper is the annotated reference' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal', 'description' => 'D.']]],
            ['$ref' => self::REF . 'Teal', 'description' => 'D.'],
            $teal,
        ];
        yield 'annotated reference inside an annotated wrapper merges' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal', 'description' => 'D.']], 'title' => 'T'],
            ['$ref' => self::REF . 'Teal', 'description' => 'D.', 'title' => 'T'],
            $teal,
        ];
        yield 'nested reference wrappers merge' => [
            '3.1.0',
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.']], 'x-note' => 'n'],
            ['$ref' => self::REF . 'Teal', 'description' => 'D.', 'x-note' => 'n'],
            $teal,
        ];
        yield 'nested reference wrapper beside an assertion kept' => [
            '3.1.0',
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.']], 'maxProperties' => 2],
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.']], 'maxProperties' => 2],
            $teal,
        ];
        // Prose that disagrees asserts nothing: the outer side's is kept (metamorphic seed 130376).
        yield 'nested reference wrappers disagreeing on prose merged, the outer kept' => [
            '3.1.0',
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'In.']], 'description' => 'Out.'],
            ['$ref' => self::REF . 'Teal', 'description' => 'Out.'],
            $teal,
        ];
        yield 'nested reference wrappers disagreeing on a default kept' => [
            '3.1.0',
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'default' => ['a' => 'x']]], 'default' => ['a' => 'y']],
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'default' => ['a' => 'x']]], 'default' => ['a' => 'y']],
            $teal,
        ];
        yield '3.0 nullable beside a nested reference wrapper kept (it does not spread)' => [
            '3.0.3',
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.']], 'nullable' => true],
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.']], 'nullable' => true],
            $teal,
        ];
        yield '3.0 nullable beside an annotated wrapped reference merges' => [
            '3.0.3',
            ['allOf' => [['$ref' => self::REF . 'Teal', 'description' => 'D.']], 'nullable' => true],
            ['$ref' => self::REF . 'Teal', 'description' => 'D.', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true],
            $teal,
        ];
        yield '3.0 nullable beside a wrapped bounded reference is the bare bounded reference (a bound refuses no null)' => [
            '3.0.3',
            ['allOf' => [['$ref' => self::REF . 'Teal', 'minProperties' => 1]], 'nullable' => true],
            ['$ref' => self::REF . 'Teal', 'minProperties' => 1, 'nullable' => true],
            $teal,
        ];
        yield '3.0 nullable beside a wrapped reference with an enum kept (it would widen the enum)' => [
            '3.0.3',
            ['allOf' => [['$ref' => self::REF . 'Teal', 'enum' => [['hue' => 'red']]]], 'nullable' => true],
            ['allOf' => [['$ref' => self::REF . 'Teal', 'enum' => [['hue' => 'red']]]], 'nullable' => true],
            $teal,
        ];
        yield 'wrapped bounded reference is the bare bounded reference' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal', 'maxProperties' => 2]], 'description' => 'D.'],
            ['$ref' => self::REF . 'Teal', 'maxProperties' => 2, 'description' => 'D.'],
            $teal,
        ];
        yield 'wrapped reference with a shaping sibling kept' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal', 'required' => ['hue']]], 'description' => 'D.'],
            ['allOf' => [['$ref' => self::REF . 'Teal', 'required' => ['hue']]], 'description' => 'D.'],
            $teal,
        ];
        yield '3.0 nullable fragment beside a reference is the nullable reference' => [
            '3.0.3',
            ['description' => 'D.', 'allOf' => [['nullable' => true], ['$ref' => self::REF . 'Teal']]],
            ['$ref' => self::REF . 'Teal', 'description' => 'D.', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true],
            $teal,
        ];
        yield '3.0 nullable fragment beside several references lifts' => [
            '3.0.3',
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['$ref' => self::REF . 'Navy'], ['nullable' => true]]],
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['$ref' => self::REF . 'Navy']], 'nullable' => true],
            $teal + ['Navy' => ['type' => 'object']],
        ];
        yield '3.0 nullable fragment beside an inline member kept' => [
            '3.0.3',
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['type' => 'object'], ['nullable' => true]]],
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['type' => 'object'], ['nullable' => true]]],
            $teal,
        ];
        yield '3.1 nullable fragment beside a reference kept (no keyword there)' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['nullable' => true]]],
            ['allOf' => [['$ref' => self::REF . 'Teal'], ['nullable' => true]]],
            $teal,
        ];
        yield 'reference with siblings as an allOf member kept (a parent is found by its $ref)' => [
            '3.1.0',
            ['allOf' => [['$ref' => self::REF . 'Teal', 'description' => 'D.'], ['type' => 'object', 'required' => ['hue']]]],
            ['allOf' => [['$ref' => self::REF . 'Teal', 'description' => 'D.'], ['type' => 'object', 'required' => ['hue']]]],
            $teal,
        ];
        yield 'annotated reference wrapper as a union member is the bare reference' => [
            '3.1.0',
            ['oneOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.'], ['type' => 'integer']]],
            ['oneOf' => [['$ref' => self::REF . 'Teal', 'description' => 'D.'], ['type' => 'integer']]],
            $teal,
        ];
        yield '3.0 nullable reference as a union member is bare and marked' => [
            '3.0.3',
            ['anyOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'nullable' => true], ['type' => 'integer']]],
            ['anyOf' => [['$ref' => self::REF . 'Teal', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true], ['type' => 'integer']]],
            $teal,
        ];
        yield '3.1 nullable reference wrapper as a union member is bare, unmarked' => [
            '3.1.0',
            ['anyOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'nullable' => true], ['type' => 'integer']]],
            ['anyOf' => [['$ref' => self::REF . 'Teal', 'nullable' => true], ['type' => 'integer']]],
            $teal,
        ];
        yield '3.0 nullable reference written bare as a union member is marked' => [
            '3.0.3',
            ['anyOf' => [['$ref' => self::REF . 'Teal', 'nullable' => true, 'title' => 'T.'], ['type' => 'integer']]],
            ['anyOf' => [['$ref' => self::REF . 'Teal', 'nullable' => true, 'title' => 'T.', SchemaNormalizer::HONOURED_NULLABLE => true], ['type' => 'integer']]],
            $teal,
        ];
        yield 'annotated reference wrapper as an allOf member kept' => [
            '3.1.0',
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.'], ['type' => 'object', 'required' => ['hue']]]],
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.'], ['type' => 'object', 'required' => ['hue']]]],
            $teal,
        ];
        yield 'scalar fragments folded' => [
            '3.1.0',
            ['title' => 'T', 'allOf' => [['enum' => ['a', 'b']], ['type' => 'string'], ['maxLength' => 1]]],
            ['enum' => ['a', 'b'], 'type' => 'string', 'maxLength' => 1, 'title' => 'T'],
        ];
        yield '3.0 nullable fragment beside an enum without null is kept' => [
            '3.0.3',
            ['allOf' => [['type' => 'string', 'nullable' => true], ['enum' => ['a']]]],
            ['allOf' => [['type' => 'string', 'nullable' => true], ['enum' => ['a']]]],
        ];
        yield '3.0 nullable fragment beside a bound folded' => [
            '3.0.3',
            ['allOf' => [['type' => 'string', 'nullable' => true], ['minLength' => 2]]],
            ['type' => 'string', 'nullable' => true, 'minLength' => 2],
        ];
        yield 'fragments with two different types kept' => [
            '3.1.0',
            ['allOf' => [['type' => 'string'], ['type' => 'integer']]],
            ['allOf' => [['type' => 'string'], ['type' => 'integer']]],
        ];
        yield '3.0 boolean exclusive flag apart from its bound modifies nothing' => [
            '3.0.3',
            ['allOf' => [['type' => 'number', 'minimum' => 1], ['exclusiveMinimum' => true]]],
            ['type' => 'number', 'minimum' => 1],
        ];
        yield 'one-type list is the type' => [
            '3.1.0',
            ['type' => ['integer'], 'items' => ['type' => ['string']]],
            ['type' => 'integer', 'items' => ['type' => 'string']],
        ];
        yield 'type list written once, in one order, null last' => [
            '3.1.0',
            ['type' => ['null', 'boolean', 'string', 'boolean']],
            ['type' => ['string', 'boolean', 'null']],
        ];
        yield '3.0 boolean exclusive bounds are the numeric ones' => [
            '3.0.3',
            ['type' => 'number', 'minimum' => 1, 'exclusiveMinimum' => true, 'maximum' => 9, 'exclusiveMaximum' => false],
            ['type' => 'number', 'exclusiveMinimum' => 1, 'maximum' => 9],
        ];
        // No keyword in 3.1, but it has one reading, and every layer read it so: written canonical, so
        // nothing downstream has to know the boolean spelling.
        yield '3.1 boolean exclusive bound as the numeric one too' => [
            '3.1.0',
            ['type' => 'number', 'minimum' => 1, 'exclusiveMinimum' => true],
            ['type' => 'number', 'exclusiveMinimum' => 1],
        ];
        yield 'a bound written as a string is the number' => [
            '3.1.0',
            ['type' => 'number', 'minimum' => '1', 'maximum' => '2.5', 'multipleOf' => '0.5'],
            ['type' => 'number', 'minimum' => 1, 'maximum' => 2.5, 'multipleOf' => 0.5],
        ];
        yield 'a count written as a string is the number' => [
            '3.0.3',
            ['type' => 'string', 'minLength' => '2', 'maxLength' => '8'],
            ['type' => 'string', 'minLength' => 2, 'maxLength' => 8],
        ];
        yield '3.0 flag beside a string bound' => [
            '3.0.3',
            ['type' => 'number', 'minimum' => '1', 'exclusiveMinimum' => true],
            ['type' => 'number', 'exclusiveMinimum' => 1],
        ];
        yield 'a flag beside no numeric bound goes' => [
            '3.0.3',
            ['type' => 'number', 'minimum' => 'low', 'exclusiveMinimum' => true],
            ['type' => 'number', 'minimum' => 'low'],
        ];
        yield 'integer bounds as whole floats are integers, multipleOf 1 says nothing' => [
            '3.1.0',
            ['type' => 'integer', 'minimum' => 1.0, 'exclusiveMaximum' => 50.0, 'multipleOf' => 1.0],
            ['type' => 'integer', 'minimum' => 1, 'exclusiveMaximum' => 50],
        ];
        yield 'number bounds and multipleOf 1 kept' => [
            '3.1.0',
            ['type' => 'number', 'minimum' => 1.0, 'multipleOf' => 1, 'maximum' => 2.5],
            ['type' => 'number', 'minimum' => 1.0, 'multipleOf' => 1, 'maximum' => 2.5],
        ];
        yield 'const no enum class could carry is the one-value enum' => [
            '3.1.0',
            ['type' => 'boolean', 'const' => true, 'description' => 'On.'],
            ['type' => 'boolean', 'enum' => [true], 'description' => 'On.'],
        ];
        yield 'string const stays (as an enum it would be an enum class)' => [
            '3.1.0',
            ['type' => 'string', 'const' => 'red'],
            ['type' => 'string', 'const' => 'red'],
        ];
        yield 'vacuous additionalProperties, items and required go' => [
            '3.1.0',
            ['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => []]], 'required' => [], 'additionalProperties' => true],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'array']]],
        ];
        yield 'additionalProperties true kept where it makes the object a map' => [
            '3.1.0',
            ['type' => 'object', 'additionalProperties' => true],
            ['type' => 'object', 'additionalProperties' => true],
        ];
        yield 'additionalProperties empty schema kept (extra keys described)' => [
            '3.1.0',
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => []],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => []],
        ];
        yield 'additionalProperties true kept where minProperties counts keys' => [
            '3.1.0',
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'minProperties' => 1, 'additionalProperties' => true],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'minProperties' => 1, 'additionalProperties' => true],
        ];
        yield 'object const stays' => [
            '3.1.0',
            ['type' => 'object', 'const' => ['tint' => 'red']],
            ['type' => 'object', 'const' => ['tint' => 'red']],
        ];
        yield 'string format beside a type without string says nothing' => [
            '3.1.0',
            ['type' => ['integer', 'null'], 'format' => 'date-time'],
            ['type' => ['integer', 'null']],
        ];
        yield 'string format kept beside a string, a typeless schema and a numeric format' => [
            '3.1.0',
            ['type' => 'object', 'properties' => [
                'a' => ['type' => ['string', 'integer'], 'format' => 'date'],
                'b' => ['format' => 'date'],
                'c' => ['type' => 'integer', 'format' => 'int64'],
            ]],
            ['type' => 'object', 'properties' => [
                'a' => ['type' => ['string', 'integer'], 'format' => 'date'],
                'b' => ['format' => 'date'],
                'c' => ['type' => 'integer', 'format' => 'int64'],
            ]],
        ];
        yield 'one-value examples is example' => [
            '3.1.0',
            ['type' => 'string', 'examples' => ['abc']],
            ['type' => 'string', 'example' => 'abc'],
        ];
        yield 'several examples kept' => [
            '3.1.0',
            ['type' => 'string', 'examples' => ['abc', 'def']],
            ['type' => 'string', 'examples' => ['abc', 'def']],
        ];
        yield 'additionalProperties never meets foreign properties' => [
            '3.1.0',
            ['allOf' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]], 'additionalProperties' => false],
            ['allOf' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]], 'additionalProperties' => false],
        ];
        yield 'disagreeing keyword kept' => [
            '3.1.0',
            ['allOf' => [['type' => 'string', 'maxLength' => 3]], 'maxLength' => 5],
            ['allOf' => [['type' => 'string', 'maxLength' => 3]], 'maxLength' => 5],
        ];
        yield '3.1 null union folded into a type list' => [
            '3.1.0',
            ['oneOf' => [['type' => 'null'], ['type' => 'string', 'enum' => ['a']]], 'description' => 'D.'],
            ['type' => ['string', 'null'], 'enum' => ['a', null], 'description' => 'D.'],
        ];
        yield '3.1 null union around a reference is the marked nullable reference' => [
            '3.1.0',
            ['oneOf' => [['type' => 'null'], ['$ref' => self::REF . 'Teal', 'description' => 'Inner.']], 'title' => 'T.'],
            ['$ref' => self::REF . 'Teal', 'nullable' => true, 'title' => 'T.', 'description' => 'Inner.', SchemaNormalizer::HONOURED_NULLABLE => true],
            $teal,
        ];
        yield 'a 3.0 document keeps a null union around a reference: 3.0 defines no type null' => [
            '3.0.3',
            ['anyOf' => [['$ref' => self::REF . 'Teal'], ['type' => 'null']]],
            ['anyOf' => [['$ref' => self::REF . 'Teal'], ['type' => 'null']]],
            $teal,
        ];
        yield 'a null union around a reference with an asserting keyword in it is kept' => [
            '3.1.0',
            ['anyOf' => [['$ref' => self::REF . 'Teal', 'minProperties' => 1], ['type' => 'null']]],
            ['anyOf' => [['$ref' => self::REF . 'Teal', 'minProperties' => 1], ['type' => 'null']]],
            $teal,
        ];
        yield '3.1 null union around a nullable reference keeps oneOf' => [
            '3.1.0',
            ['oneOf' => [['$ref' => self::REF . 'Maybe'], ['type' => 'null']]],
            ['oneOf' => [['$ref' => self::REF . 'Maybe'], ['type' => 'null']]],
            ['Maybe' => ['type' => ['string', 'null']]],
        ];
        yield '3.1 type list puts null last' => [
            '3.1.0',
            ['type' => ['null', 'integer']],
            ['type' => ['integer', 'null']],
        ];
        yield '3.0 nullable enum lists null' => [
            '3.0.3',
            ['type' => 'string', 'nullable' => true, 'enum' => ['a']],
            ['type' => 'string', 'nullable' => true, 'enum' => ['a', null]],
        ];
        yield 'alias chain followed to its end' => [
            '3.1.0',
            ['$ref' => self::REF . 'First', 'description' => 'D.'],
            ['$ref' => self::REF . 'Teal', 'description' => 'D.'],
            [...$teal, 'First' => ['$ref' => self::REF . 'Second'], 'Second' => ['$ref' => self::REF . 'Teal', 'title' => 'S']],
        ];
        yield 'a nullable alias is followed and its nullable carried, as the 3.0 nullable reference' => [
            '3.0.3',
            ['$ref' => self::REF . 'Second', 'description' => 'D.'],
            ['$ref' => self::REF . 'Teal', 'description' => 'D.', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true],
            [...$teal, 'First' => ['$ref' => self::REF . 'Teal', 'nullable' => true], 'Second' => ['$ref' => self::REF . 'First', 'title' => 'S.']],
        ];
        yield 'a nullable alias as an allOf member is the 3.0 nullable wrapper there' => [
            '3.0.3',
            ['allOf' => [['$ref' => self::REF . 'First'], ['properties' => ['a' => ['type' => 'string']]]]],
            ['allOf' => [['allOf' => [['$ref' => self::REF . 'Teal']], 'nullable' => true], ['properties' => ['a' => ['type' => 'string']]]]],
            [...$teal, 'First' => ['$ref' => self::REF . 'Teal', 'nullable' => true]],
        ];
        $pair = ['oneOf' => [['type' => 'string'], ['type' => 'integer']]];
        yield 'allOf of a union and a constraint is the union with the constraint' => [
            '3.1.0',
            ['allOf' => [$pair, ['maxLength' => 3], true], 'description' => 'D.'],
            [...$pair, 'maxLength' => 3, 'description' => 'D.'],
        ];
        yield '3.0 nullable beside a wrapped union stands beside the union' => [
            '3.0.3',
            ['allOf' => [$pair], 'nullable' => true, 'minProperties' => 1],
            // A key count null passes keeps the union's honoured `nullable`, as its 3.1 null pair has it.
            [...$pair, 'nullable' => true, 'minProperties' => 1, SchemaNormalizer::HONOURED_NULLABLE => true],
        ];
        yield 'allOf of a union below items is the union with its constraints' => [
            '3.1.0',
            ['type' => 'array', 'items' => ['allOf' => [['anyOf' => [['type' => 'object'], ['type' => 'boolean']]], ['maxProperties' => 3]]]],
            ['type' => 'array', 'items' => ['anyOf' => [['type' => 'object'], ['type' => 'boolean']], 'maxProperties' => 3]],
        ];
        yield 'allOf of a union beside a member that shapes an object kept' => [
            '3.1.0',
            ['allOf' => [$pair, ['properties' => ['a' => ['type' => 'string']]]]],
            ['allOf' => [$pair, ['properties' => ['a' => ['type' => 'string']]]]],
        ];
        yield 'allOf of two unions kept' => [
            '3.1.0',
            ['allOf' => [$pair, ['anyOf' => [['minLength' => 1], ['minimum' => 1]]]]],
            ['allOf' => [$pair, ['anyOf' => [['minLength' => 1], ['minimum' => 1]]]]],
        ];
        yield 'allOf of a union with a keyword on two sides kept' => [
            '3.1.0',
            ['allOf' => [[...$pair, 'maxLength' => 5], ['maxLength' => 3]]],
            ['allOf' => [[...$pair, 'maxLength' => 5], ['maxLength' => 3]]],
        ];
        yield 'data values and extensions untouched' => [
            '3.1.0',
            ['type' => 'object', 'default' => ['allOf' => [['type' => 'string']]], 'x-meta' => ['allOf' => [1]]],
            ['type' => 'object', 'default' => ['allOf' => [['type' => 'string']]], 'x-meta' => ['allOf' => [1]]],
        ];
        yield 'a property named like a keyword is a property' => [
            '3.1.0',
            ['type' => 'object', 'properties' => ['allOf' => ['allOf' => [['type' => 'string']]]]],
            ['type' => 'object', 'properties' => ['allOf' => ['type' => 'string']]],
        ];
    }

    /**
     * Every spelling of a nullable enum comes out as ONE enum that lists null — the form the generator
     * reads its enum class from (`enumClassSpelling()`): the members without null make the class, the
     * declared null makes it `?Class`. The 3.0 one used to lose its class to that null member.
     *
     * @param array<string, mixed> $property
     * @param array<string, mixed> $expected
     */
    #[DataProvider('nullableEnumSpellings')]
    public function testANullableEnumComesOutAsOneEnumListingNull(string $openApi, array $property, array $expected): void
    {
        $normalized = (new SchemaNormalizer())->normalize(self::document(openApi: $openApi, property: $property, components: []));

        $this->assertSame($expected, $normalized['components']['schemas']['Probe']['properties']['shade']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function nullableEnumSpellings(): iterable
    {
        $nullable30 = ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green', null]];
        $nullable31 = ['type' => ['string', 'null'], 'enum' => ['red', 'green', null]];

        yield '3.0 nullable enum' => ['3.0.3', ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green']], $nullable30];
        yield '3.0 nullable enum listing null' => ['3.0.3', $nullable30, $nullable30];
        yield '3.0 nullable enum as a list item' => [
            '3.0.3',
            ['type' => 'array', 'items' => ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green']]],
            ['type' => 'array', 'items' => $nullable30],
        ];
        yield '3.0 nullable enum as a map value' => [
            '3.0.3',
            ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green']]],
            ['type' => 'object', 'additionalProperties' => $nullable30],
        ];
        yield '3.1 type list' => ['3.1.0', ['type' => ['null', 'string'], 'enum' => ['red', 'green', null]], $nullable31];
        yield '3.1 oneOf of an enum and null' => [
            '3.1.0',
            ['oneOf' => [['type' => 'string', 'enum' => ['red', 'green']], ['type' => 'null']]],
            $nullable31,
        ];
        yield '3.1 anyOf of null and an enum' => [
            '3.1.0',
            ['anyOf' => [['type' => 'null'], ['type' => 'string', 'enum' => ['red', 'green']]]],
            $nullable31,
        ];
        yield '3.1 type list as a list item' => [
            '3.1.0',
            ['type' => 'array', 'items' => ['oneOf' => [['type' => 'string', 'enum' => ['red', 'green']], ['type' => 'null']]]],
            ['type' => 'array', 'items' => $nullable31],
        ];
        yield '3.1 type list as a map value' => [
            '3.1.0',
            ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null'], 'enum' => ['red', 'green', null]]],
            ['type' => 'object', 'additionalProperties' => $nullable31],
        ];
    }

    public function testANullableEnumComponentListsNull(): void
    {
        $components = ['Shade' => ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green']]];
        $normalized = (new SchemaNormalizer())->normalize(self::document(openApi: '3.0.3', property: ['type' => 'string'], components: $components));

        $this->assertSame(['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green', null]], $normalized['components']['schemas']['Shade']);
    }

    public function testGenerationRunsEveryRule(): void
    {
        $this->assertSame(SchemaNormalizer::ALL_RULES, SchemaNormalizer::GENERATION_RULES);
        $property = ['type' => 'object', 'properties' => [
            'nullableRef' => ['$ref' => self::REF . 'Teal', 'nullable' => true],
            'nullableEnum' => ['type' => 'string', 'enum' => ['a'], 'nullable' => true],
        ]];
        $normalized = (new SchemaNormalizer(SchemaNormalizer::GENERATION_RULES))->normalize(self::document(openApi: '3.0.3', property: $property, components: ['Teal' => ['type' => 'object']]));
        $properties = $normalized['components']['schemas']['Probe']['properties']['shade']['properties'];

        $this->assertSame(['$ref' => self::REF . 'Teal', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true], $properties['nullableRef']);
        $this->assertSame(['type' => 'string', 'enum' => ['a', null], 'nullable' => true], $properties['nullableEnum']);
    }

    public function testTheGenerationRulesCollapseFoldAndRespellNullUnionsAndFollowAliases(): void
    {
        $property = ['type' => 'object', 'properties' => [
            'wrapped' => ['allOf' => [['type' => 'string']]],
            'union' => ['oneOf' => [['$ref' => self::REF . 'Teal']]],
            'split' => ['allOf' => [['type' => 'string'], ['maxLength' => 3]]],
            'aliased' => ['$ref' => self::REF . 'Alias'],
            'nullPair' => ['oneOf' => [['type' => 'null'], ['type' => 'integer']]],
            // A pair of a reference: the marked nullable reference, as the 3.0 idiom is.
            'refNullPair' => ['oneOf' => [['type' => 'null'], ['$ref' => self::REF . 'Teal']]],
        ]];
        $components = ['Alias' => ['$ref' => self::REF . 'Teal'], 'Teal' => ['type' => 'object']];
        $normalized = (new SchemaNormalizer(SchemaNormalizer::GENERATION_RULES))->normalize(self::document(openApi: '3.1.0', property: $property, components: $components));
        $properties = $normalized['components']['schemas']['Probe']['properties']['shade']['properties'];

        $this->assertSame(['type' => 'string'], $properties['wrapped']);
        $this->assertSame(['$ref' => self::REF . 'Teal'], $properties['union']);
        $this->assertSame(['type' => 'string', 'maxLength' => 3], $properties['split']);
        $this->assertSame(['$ref' => self::REF . 'Teal'], $properties['aliased']);
        $this->assertSame(['type' => ['integer', 'null']], $properties['nullPair']);
        $this->assertSame(['$ref' => self::REF . 'Teal', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true], $properties['refNullPair']);
    }

    /**
     * "One of M, or null" for an inline union M has one canonical form in both versions: the union with a
     * marked honoured `nullable` beside it, as a reference gets it. 3.1 writes the null pair of the union
     * (`anyOf|oneOf: [{oneOf|anyOf: M}, {type: null}]`), 3.0 the idiom `{allOf: [{oneOf|anyOf: M}],
     * nullable: true}` — below a property, a list item and a map value alike.
     *
     * @param array<string, mixed> $union
     */
    #[DataProvider('nullableInlineUnions')]
    public function testANullableInlineUnionHasOneFormInBothVersions(string $outer, array $union): void
    {
        $inner = array_key_exists('oneOf', $union) ? 'oneOf' : 'anyOf';
        $spelled31 = [$outer => [$union, ['type' => 'null']], 'description' => 'D.'];
        $spelled30 = ['allOf' => [$union], 'nullable' => true, 'description' => 'D.'];
        // An `enum` beside the honoured `nullable` lists null, as a 3.0 one does (README.validation).
        $listed = is_array($union['enum'] ?? null) ? array_replace($union, ['enum' => [...$union['enum'], null]]) : $union;
        $expected = $listed + ['nullable' => true, 'description' => 'D.', SchemaNormalizer::HONOURED_NULLABLE => true];
        $components = [
            'Teal' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string']]],
            'Plum' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string']]],
        ];
        $sites = static fn(array $schema): array => ['type' => 'object', 'properties' => [
            'value' => $schema,
            'list' => ['type' => 'array', 'items' => $schema],
            'map' => ['type' => 'object', 'additionalProperties' => $schema],
        ]];

        $normalized = [];
        foreach (['3.1.0' => $spelled31, '3.0.3' => $spelled30] as $version => $spelled) {
            $document = self::document(openApi: $version, property: $sites($spelled), components: $components);
            $normalized[$version] = (new SchemaNormalizer(SchemaNormalizer::GENERATION_RULES))->normalize($document)['components']['schemas']['Probe']['properties']['shade'];
        }

        $this->assertSame($sites($expected), $normalized['3.1.0'], $outer . ' of ' . $inner);
        $this->assertSame($normalized['3.0.3'], $normalized['3.1.0'], $outer . ' of ' . $inner);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function nullableInlineUnions(): iterable
    {
        $references = [['$ref' => self::REF . 'Teal'], ['$ref' => self::REF . 'Plum']];
        $inline = [
            ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
            ['type' => 'object', 'properties' => ['tone' => ['type' => 'integer']]],
        ];
        foreach (['anyOf', 'oneOf'] as $outer) {
            foreach (['oneOf', 'anyOf'] as $inner) {
                yield $outer . ' of ' . $inner . ' of references' => [$outer, [$inner => $references]];
                yield $outer . ' of ' . $inner . ' of inline objects' => [$outer, [$inner => $inline]];
            }
            yield $outer . ' of a discriminated oneOf' => [$outer, ['oneOf' => $references, 'discriminator' => ['propertyName' => 'kind']]];
            // Keywords asserting on the union's value stay beside it; neither spelling lets them reach null.
            yield $outer . ' of a oneOf with minProperties' => [$outer, ['oneOf' => $inline, 'minProperties' => 1]];
            yield $outer . ' of an anyOf with maxProperties' => [$outer, ['anyOf' => $references, 'maxProperties' => 2]];
            yield $outer . ' of a oneOf with required and properties' => [$outer, [
                'oneOf' => $inline,
                'required' => ['hue'],
                'properties' => ['hue' => ['type' => 'string']],
            ]];
            yield $outer . ' of an anyOf with an enum' => [$outer, ['anyOf' => $inline, 'enum' => [['hue' => 'red'], ['tone' => 1]]]];
            yield $outer . ' of a discriminated oneOf with type and minProperties' => [$outer, [
                'oneOf' => $references,
                'discriminator' => ['propertyName' => 'kind'],
                'type' => 'object',
                'minProperties' => 1,
            ]];
        }
    }

    /**
     * Where a member of the union can be null the union takes null itself — and `oneOf` then refuses it
     * where `anyOf` admits it: the 3.1 pair is kept as written. A 3.1 `nullable` beside it is no keyword.
     */
    public function testANullPairOfAUnionThatCanBeNullIsKept(): void
    {
        $property = ['type' => 'object', 'properties' => [
            'nullMember' => ['anyOf' => [['oneOf' => [['type' => 'object'], ['type' => ['string', 'null']]]], ['type' => 'null']]],
            'annotated' => ['anyOf' => [['oneOf' => [['type' => 'object'], ['type' => 'string']]], ['type' => 'null']], 'nullable' => true],
            'plain' => ['oneOf' => [['type' => 'object'], ['type' => 'string']], 'nullable' => true],
            // A keyword beside the union refusing null speaks for no member: the member admitting null keeps it.
            'nullMemberAsserted' => ['anyOf' => [['oneOf' => [['type' => 'object'], ['type' => ['object', 'null']]], 'type' => 'object', 'minProperties' => 1], ['type' => 'null']]],

            // `not` and a conditional judge null under a 3.0 `nullable` (README.validation), not beside the
            // 3.1 null member: two schemas.
            'negated' => ['anyOf' => [['oneOf' => [['type' => 'object'], ['type' => 'string']], 'not' => ['required' => ['tone']]], ['type' => 'null']]],
            'conditional' => ['anyOf' => [['anyOf' => [['type' => 'object'], ['type' => 'string']], 'if' => ['required' => ['hue']], 'then' => ['minProperties' => 2]], ['type' => 'null']]],
        ]];
        $normalized = (new SchemaNormalizer(SchemaNormalizer::GENERATION_RULES))->normalize(self::document(openApi: '3.1.0', property: $property, components: []));
        $properties = $normalized['components']['schemas']['Probe']['properties']['shade']['properties'];

        $this->assertSame($property['properties']['nullMember'], $properties['nullMember']);
        $this->assertSame($property['properties']['annotated'], $properties['annotated']);
        $this->assertSame($property['properties']['plain'], $properties['plain']);
        $this->assertSame($property['properties']['nullMemberAsserted'], $properties['nullMemberAsserted']);
        $this->assertSame($property['properties']['negated'], $properties['negated']);
        $this->assertSame($property['properties']['conditional'], $properties['conditional']);

        // The 3.0 spelling beside `not` stays unmarked: its `nullable` is the keyword the classifier reads.
        $negated30 = ['oneOf' => [['type' => 'object'], ['type' => 'string']], 'not' => ['required' => ['tone']], 'nullable' => true];
        $normalized30 = (new SchemaNormalizer(SchemaNormalizer::GENERATION_RULES))->normalize(self::document(
            openApi: '3.0.3',
            property: ['type' => 'object', 'properties' => ['negated' => $negated30]],
            components: [],
        ));
        $this->assertSame($negated30, $normalized30['components']['schemas']['Probe']['properties']['shade']['properties']['negated']);
    }

    public function testAWrapperAtTheTopOfAComponentIsAClassOfItsOwn(): void
    {
        $components = [
            'Teal' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
            'Child' => ['allOf' => [['$ref' => self::REF . 'Teal']]],
            'Facade' => ['oneOf' => [['$ref' => self::REF . 'Teal']]],
            'Nullish' => ['$ref' => self::REF . 'Teal', 'nullable' => true],
            'Inline' => ['allOf' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]], 'title' => 'I'],
            'Described' => ['$ref' => self::REF . 'Teal', 'description' => 'An alias.'],
            'Coral' => ['type' => 'array', 'items' => ['type' => 'string']],
            'Kiwi' => ['allOf' => [['$ref' => self::REF . 'Coral', 'maxItems' => 1]], 'title' => 'K'],
            'Either' => ['allOf' => [['oneOf' => [['$ref' => self::REF . 'Teal'], ['$ref' => self::REF . 'Coral']]], ['minProperties' => 1]]],
        ];
        $normalized = (new SchemaNormalizer())->normalize(self::document(openApi: '3.0.3', property: ['type' => 'string'], components: $components));
        $schemas = $normalized['components']['schemas'];

        $this->assertSame($components['Child'], $schemas['Child']);
        $this->assertSame($components['Facade'], $schemas['Facade']);
        $this->assertSame($components['Nullish'], $schemas['Nullish']);
        $this->assertSame($components['Described'], $schemas['Described']);
        $this->assertSame(['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'title' => 'I'], $schemas['Inline']);
        // An `allOf` around a union of classes at a component's top is a class of its own (rule 7 is for values).
        $this->assertSame($components['Either'], $schemas['Either']);
        // A bounded reference is no parent: the component is the list Coral names, with the bound.
        $this->assertSame(['maxItems' => 1, 'title' => 'K', 'type' => 'array', 'items' => ['type' => 'string']], $schemas['Kiwi']);
    }

    public function testAComponentTopNamingAValueIsThatValue(): void
    {
        $components = [
            'Teal' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
            'Coral' => ['type' => 'array', 'items' => ['type' => 'string']],
            'Lagoon' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            'Amber' => ['type' => 'string', 'enum' => ['red', 'green']],
            'Count' => ['type' => 'number', 'maximum' => 9],
            'Either' => ['anyOf' => [['type' => 'string'], ['$ref' => self::REF . 'Count']]],
            'CoralAlias' => ['$ref' => self::REF . 'Coral'],
            // a list, a map, an enum, a union of scalars, through an alias: no parent, the value itself
            'Short' => ['allOf' => [['$ref' => self::REF . 'Coral']], 'maxItems' => 1],
            'Dictionary' => ['type' => 'object', 'allOf' => [['$ref' => self::REF . 'Lagoon']]],
            'MaybeCoral' => ['allOf' => [['$ref' => self::REF . 'CoralAlias']], 'nullable' => true, 'title' => 'M'],
            'Paint' => ['allOf' => [['$ref' => self::REF . 'Amber']], 'description' => 'A paint.'],
            'Loose' => ['allOf' => [['$ref' => self::REF . 'Either']]],
            'Medley' => ['oneOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['allOf' => [['$ref' => self::REF . 'Lagoon']]]]],
            'MaybeMedley' => ['allOf' => [['$ref' => self::REF . 'Medley']], 'nullable' => true],
            // an object is a parent; a scalar takes no container bound beside it
            'Child' => ['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'A child.'],
            'Odd' => ['allOf' => [['$ref' => self::REF . 'Amber']], 'maxItems' => 1],
            // a narrowed scalar is the scalar narrowed; a shared keyword keeps both as members
            'Small' => ['$ref' => self::REF . 'Count', 'minimum' => 1, 'description' => 'Small.'],
            'Smaller' => ['$ref' => self::REF . 'Count', 'maximum' => 2],
            'Named' => ['$ref' => self::REF . 'Count', 'description' => 'Only named.'],
            'Narrow' => ['$ref' => self::REF . 'Small', 'enum' => [2.5]],
            // a cycle of narrowings stays as written
            'Ping' => ['$ref' => self::REF . 'Pong', 'minimum' => 1],
            'Pong' => ['$ref' => self::REF . 'Ping', 'maximum' => 2],
        ];
        $schemas = (new SchemaNormalizer())->normalize(self::document(openApi: '3.0.3', property: ['type' => 'string'], components: $components))['components']['schemas'];

        // A list or a map with a count bound beside it is its body with the bound (a class of its own
        // holding the bound alone checked none of the items or values).
        $this->assertSame(['maxItems' => 1, 'type' => 'array', 'items' => ['type' => 'string']], $schemas['Short']);
        $this->assertSame(['$ref' => self::REF . 'Lagoon', 'type' => 'object'], $schemas['Dictionary']);
        $this->assertSame(['$ref' => self::REF . 'Coral', 'nullable' => true, 'title' => 'M', SchemaNormalizer::HONOURED_NULLABLE => true], $schemas['MaybeCoral']);
        $this->assertSame(['$ref' => self::REF . 'Amber', 'description' => 'A paint.'], $schemas['Paint']);
        $this->assertSame(['$ref' => self::REF . 'Either'], $schemas['Loose']);
        // A union of values (a list, a wrapped map) is a value too.
        $this->assertSame(['$ref' => self::REF . 'Medley', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true], $schemas['MaybeMedley']);
        $this->assertSame($components['Child'], $schemas['Child']);
        $this->assertSame($components['Odd'], $schemas['Odd']);
        $this->assertSame(['minimum' => 1, 'description' => 'Small.', 'type' => 'number', 'maximum' => 9], $schemas['Small']);
        $this->assertSame(['allOf' => [['maximum' => 2], ['type' => 'number', 'maximum' => 9]]], $schemas['Smaller']);
        $this->assertSame($components['Named'], $schemas['Named']);
        $this->assertSame(['enum' => [2.5], 'minimum' => 1, 'description' => 'Small.', 'type' => 'number', 'maximum' => 9], $schemas['Narrow']);
        $this->assertSame($components['Ping'], $schemas['Ping']);
        $this->assertSame($components['Pong'], $schemas['Pong']);
    }

    /**
     * @param array<string, mixed> $beside
     */
    #[DataProvider('keywordsBesideAWrappedContainer')]
    public function testAWrappedListOrMapAtAUseSiteIsTheBareReferenceWhateverStandsBeside(array $beside): void
    {
        $components = [
            'Teal' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
            'Coral' => ['type' => 'array', 'items' => ['type' => 'string']],
            'Lagoon' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            'Amber' => ['type' => 'string', 'enum' => ['red', 'green']],
        ];
        foreach (['Coral', 'Lagoon'] as $container) {
            $shade = (new SchemaNormalizer())->normalize(self::document(
                openApi: '3.1.0',
                property: ['allOf' => [['$ref' => self::REF . $container]]] + $beside,
                components: $components,
            ))['components']['schemas']['Probe']['properties']['shade'];

            // The value was typed by the component's name, a class no mode writes for a list (5.3.12).
            $this->assertSame(['$ref' => self::REF . $container] + $beside, $shade);
        }
        // A class keeps its wrapper, and so does a scalar: beside those the generator reads the spellings apart.
        foreach (['Teal', 'Amber'] as $other) {
            $wrapped = ['allOf' => [['$ref' => self::REF . $other]]] + $beside;
            $shade = (new SchemaNormalizer())->normalize(self::document(openApi: '3.1.0', property: $wrapped, components: $components))['components']['schemas']['Probe']['properties']['shade'];

            $this->assertSame($wrapped, $shade);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function keywordsBesideAWrappedContainer(): iterable
    {
        yield 'unevaluatedItems' => [['unevaluatedItems' => false]];
        yield 'unevaluatedProperties' => [['unevaluatedProperties' => false]];
        yield 'contains' => [['contains' => ['type' => 'string', 'minLength' => 2]]];
        yield 'not' => [['not' => ['maxItems' => 0]]];
        yield 'if and then' => [['if' => ['minItems' => 2], 'then' => ['maxItems' => 3]]];
        yield 'a union' => [['anyOf' => [['maxItems' => 1], ['minItems' => 3]]]];
    }

    public function testADiscriminatedMemberAndItsMappingFollowAnAliasTogether(): void
    {
        $union = [
            'oneOf' => [['$ref' => self::REF . 'CatAlias'], ['allOf' => [['$ref' => self::REF . 'Dog']]]],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => self::REF . 'CatAlias']],
        ];
        $components = [
            'Cat' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
            'CatAlias' => ['$ref' => self::REF . 'Cat'],
            'Dog' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
        ];
        $normalized = (new SchemaNormalizer())->normalize(self::document(openApi: '3.1.0', property: $union, components: $components));

        // The member and the mapping value name the same class; the wrapped member keeps its spelling.
        $this->assertSame(
            expected: [
                'oneOf' => [['$ref' => self::REF . 'Cat'], ['allOf' => [['$ref' => self::REF . 'Dog']]]],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => self::REF . 'Cat']],
            ],
            actual: $normalized['components']['schemas']['Probe']['properties']['shade'],
        );
        $this->assertSame($components['CatAlias'], $normalized['components']['schemas']['CatAlias']);
    }

    public function testAnAliasChainIsFollowedIntoAnotherFile(): void
    {
        $document = self::document(openApi: '3.1.0', property: ['$ref' => 'other.json' . self::REF . 'Alias'], components: []);
        $other = [
            'openapi' => '3.1.0',
            'components' => ['schemas' => [
                'Alias' => ['$ref' => self::REF . 'Teal'],
                'Teal' => ['type' => 'object'],
                'Inner' => ['$ref' => self::REF . 'Alias'],
            ]],
        ];
        $normalized = (new SchemaNormalizer())->normalizeDocuments(document: $document, externals: ['other.json' => $other]);

        $this->assertSame(['$ref' => 'other.json' . self::REF . 'Teal'], $normalized['document']['components']['schemas']['Probe']['properties']['shade']);
        $this->assertSame(['$ref' => self::REF . 'Teal'], $normalized['externals']['other.json']['components']['schemas']['Inner']);
    }

    public function testAnAliasChainIsFollowedThroughADocumentTheLoaderReads(): void
    {
        $document = self::document(openApi: '3.0.3', property: ['$ref' => 'other.json' . self::REF . 'Halo'], components: [
            'Ring' => ['$ref' => 'other.json' . self::REF . 'Halo', 'nullable' => true],
            'Echo' => ['$ref' => self::REF . 'Ring'],
        ]);
        $other = ['components' => ['schemas' => [
            'Halo' => ['$ref' => '#/components/schemas/Circle', 'description' => 'An alias there.'],
            'Circle' => ['type' => 'object'],
        ]]];
        $asked = [];
        $loader = static function (string $file, ?string $reader) use ($other, &$asked): ?array {
            $asked[] = [$file, $reader];

            return $file === 'other.json' ? $other : null;
        };
        $schemas = (new SchemaNormalizer(documentLoader: $loader))->normalize($document)['components']['schemas'];

        $this->assertSame(['$ref' => 'other.json' . self::REF . 'Circle'], $schemas['Probe']['properties']['shade']);
        // The alias of a nullable alias: the end, the nullable carried (a component top keeps it bare).
        $this->assertSame(['$ref' => 'other.json' . self::REF . 'Circle', 'nullable' => true], $schemas['Echo']);
        $this->assertSame([['other.json', null]], $asked);
    }

    /**
     * Rule 5 through a file spelled with a directory: `./shared/colours.yaml#/…/Shade`, `Shade` an alias
     * there of its own `Colour` and `Hue` one of `../widgets.yaml#/…/Size`. The loader refused any spelling
     * with a `/`, so the alias was left as written. The ends are spelled from the root, and every file is
     * asked for once, by its path from the root's directory.
     */
    public function testAnAliasChainIsFollowedThroughAFileSpelledWithADirectory(): void
    {
        $document = self::document(openApi: '3.1.0', property: ['$ref' => './shared/colours.yaml' . self::REF . 'Shade'], components: [
            'Tone' => ['$ref' => './shared/colours.yaml' . self::REF . 'Hue'],
        ]);
        $files = [
            'shared/colours.yaml' => ['components' => ['schemas' => [
                'Shade' => ['$ref' => self::REF . 'Colour'],
                'Colour' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                'Hue' => ['$ref' => '../widgets.yaml' . self::REF . 'Size'],
            ]]],
            'widgets.yaml' => ['components' => ['schemas' => [
                'Size' => ['type' => 'integer', 'minimum' => 1],
            ]]],
        ];
        $asked = [];
        $loader = static function (string $file, ?string $reader) use ($files, &$asked): ?array {
            $asked[] = [$file, $reader];

            return $files[$file] ?? null;
        };
        $schemas = (new SchemaNormalizer(documentLoader: $loader))->normalize($document)['components']['schemas'];

        $this->assertSame(['$ref' => './shared/colours.yaml' . self::REF . 'Colour'], $schemas['Probe']['properties']['shade']);
        $this->assertSame(['$ref' => 'widgets.yaml' . self::REF . 'Size'], $schemas['Tone']);
        $this->assertSame([['shared/colours.yaml', null], ['widgets.yaml', null]], $asked);
    }

    public function testAScalarOrNullComponentIsTheNullableAliasOfTheScalar(): void
    {
        $components = [
            'Code' => ['type' => 'string', 'maxLength' => 3],
            'Teal' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
            'CodeOrNull' => ['anyOf' => [['$ref' => self::REF . 'Code'], ['type' => 'null']]],
            'TealOrNull' => ['anyOf' => [['$ref' => self::REF . 'Teal'], ['type' => 'null']]],
        ];
        $normalized = (new SchemaNormalizer())->normalize(self::document(openApi: '3.1.0', property: ['$ref' => self::REF . 'CodeOrNull'], components: $components));
        $schemas = $normalized['components']['schemas'];

        $this->assertSame(['$ref' => self::REF . 'Code', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true], $schemas['CodeOrNull']);
        // Around an object the pair stays a union of its own.
        $this->assertSame($components['TealOrNull'], $schemas['TealOrNull']);
        $this->assertSame(['$ref' => self::REF . 'Code', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true], $schemas['Probe']['properties']['shade']);
    }

    public function testAnOperationSchemaIsNormalizedAndItsNamesKept(): void
    {
        $document = [
            'openapi' => '3.1.0',
            'paths' => ['/api/test/widgets' => ['post' => [
                'requestBody' => ['content' => ['application/json' => [
                    'schema' => ['allOf' => [['type' => 'object']]],
                    'example' => ['allOf' => [['x' => 1]]],
                ]]],
            ]]],
        ];
        $normalized = (new SchemaNormalizer())->normalize($document);
        $media = $normalized['paths']['/api/test/widgets']['post']['requestBody']['content']['application/json'];

        $this->assertSame(['type' => 'object'], $media['schema']);
        $this->assertSame(['allOf' => [['x' => 1]]], $media['example']);
    }

    public function testAReferenceToANonSchemaObjectKeepsItsSiblings(): void
    {
        $parameter = ['$ref' => '#/components/parameters/Limit', 'description' => 'How many.'];
        $response = ['$ref' => '#/components/responses/Done', 'description' => 'Done.'];
        $document = [
            'openapi' => '3.1.0',
            'paths' => ['/api/test/widgets' => ['get' => [
                'parameters' => [$parameter],
                'responses' => ['200' => $response],
            ]]],
        ];
        $operation = (new SchemaNormalizer())->normalize($document)['paths']['/api/test/widgets']['get'];

        $this->assertSame([$parameter], $operation['parameters']);
        $this->assertSame($response, $operation['responses']['200']);
    }

    public function testVacuousKeywordsStayWhereUnevaluatedKeywordsReadThem(): void
    {
        $property = [
            'type' => 'object',
            'allOf' => [['type' => 'object', 'additionalProperties' => true], ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]],
            'unevaluatedProperties' => false,
        ];
        $normalized = (new SchemaNormalizer())->normalize(self::document(openApi: '3.1.0', property: $property, components: []));

        // `additionalProperties: true` evaluates every key, so the outer `unevaluatedProperties: false` passes them.
        $this->assertSame($property, $normalized['components']['schemas']['Probe']['properties']['shade']);

        $items = ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => true, 'unevaluatedItems' => false];
        $normalized = (new SchemaNormalizer())->normalize(self::document(openApi: '3.1.0', property: $items, components: []));

        $this->assertSame($items, $normalized['components']['schemas']['Probe']['properties']['shade']);
    }

    public function testPlainSpellingsLeaveOpenApiObjectsAlone(): void
    {
        $parameter = ['name' => 'limit', 'in' => 'query', 'required' => false, 'examples' => [['value' => 5]], 'schema' => ['type' => ['integer']]];
        $media = ['schema' => ['type' => 'object', 'required' => []], 'examples' => [['value' => ['a' => 1]]]];
        $document = [
            'openapi' => '3.1.0',
            'paths' => ['/api/test/widgets' => ['post' => [
                'parameters' => [$parameter],
                'requestBody' => ['required' => true, 'content' => ['application/json' => $media]],
            ]]],
        ];
        $operation = (new SchemaNormalizer())->normalize($document)['paths']['/api/test/widgets']['post'];

        $this->assertSame(array_replace($parameter, ['schema' => ['type' => 'integer']]), $operation['parameters'][0]);
        $this->assertSame(array_replace($media, ['schema' => ['type' => 'object']]), $operation['requestBody']['content']['application/json']);
        $this->assertTrue($operation['requestBody']['required']);
    }

    /**
     * @param array<string, mixed> $property
     * @param array<string, mixed> $components
     * @return array<string, mixed>
     */
    private static function document(string $openApi, array $property, array $components): array
    {
        return [
            'openapi' => $openApi,
            'info' => ['title' => 'Normalizer', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['shade' => $property]]] + $components],
        ];
    }
}
