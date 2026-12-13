<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Schema;

use OpenapiPhpDtoGenerator\Schema\SchemaClassification;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchemaClassifierTest extends TestCase
{
    private const string REF = '#/components/schemas/';

    /**
     * @param array<array-key, mixed>|bool $node
     * @param array<string, mixed> $expected the classification's fields that matter for the case
     */
    #[DataProvider('nodes')]
    public function testANodeIsClassified(string $openApi, array|bool $node, array $expected): void
    {
        $classification = (new SchemaClassifier(openApi30: str_starts_with($openApi, '3.0')))->classify($node);

        $actual = [];
        foreach (array_keys($expected) as $field) {
            $actual[$field] = $classification->{$field};
        }
        $this->assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<array-key, mixed>|bool, 2: array<string, mixed>}>
     */
    public static function nodes(): iterable
    {
        $reference = ['kind' => SchemaClassification::KIND_REFERENCE, 'reference' => self::REF . 'Teal', 'component' => 'Teal'];

        yield 'bare reference' => ['3.1.0', ['$ref' => self::REF . 'Teal'], $reference + ['admitsNull' => false, 'annotations' => []]];
        yield 'annotated reference' => [
            '3.1.0',
            ['$ref' => self::REF . 'Teal', 'description' => 'D.', 'x-note' => 'n'],
            $reference + ['admitsNull' => false, 'annotations' => ['description' => 'D.', 'x-note' => 'n']],
        ];
        yield 'the wrapper spelling reads the same' => [
            '3.0.3',
            ['allOf' => [['$ref' => self::REF . 'Teal']], 'nullable' => true, 'title' => 'T'],
            $reference + ['admitsNull' => true, 'annotations' => ['title' => 'T']],
        ];
        yield '3.1 nullable beside a reference is no keyword: the plain reference' => [
            '3.1.0',
            ['$ref' => self::REF . 'Teal', 'nullable' => true],
            $reference + ['admitsNull' => false],
        ];
        yield 'reference with an asserting sibling is no plain reference' => [
            '3.1.0',
            ['$ref' => self::REF . 'Teal', 'minProperties' => 1],
            ['reference' => null],
        ];
        yield 'null pair of a reference' => [
            '3.1.0',
            ['anyOf' => [['$ref' => self::REF . 'Teal'], ['type' => 'null']]],
            $reference + ['admitsNull' => true],
        ];
        yield 'external reference names its component' => [
            '3.1.0',
            ['$ref' => 'other.yaml#/components/schemas/Olive'],
            ['kind' => SchemaClassification::KIND_REFERENCE, 'component' => 'Olive'],
        ];
        yield 'nullable date' => [
            '3.1.0',
            ['type' => ['string', 'null'], 'format' => 'date'],
            ['kind' => SchemaClassification::KIND_SCALAR, 'admitsNull' => true, 'scalarType' => 'string', 'temporalFormat' => 'date'],
        ];
        yield '3.0 nullable enum' => [
            '3.0.3',
            ['type' => 'string', 'enum' => ['a', null], 'nullable' => true],
            ['kind' => SchemaClassification::KIND_ENUM, 'admitsNull' => true, 'scalarType' => 'string'],
        ];
        yield 'list' => ['3.1.0', ['type' => 'array', 'items' => ['type' => 'string']], ['kind' => SchemaClassification::KIND_LIST, 'admitsNull' => false]];
        yield 'map' => ['3.1.0', ['type' => 'object', 'additionalProperties' => ['type' => 'integer']], ['kind' => SchemaClassification::KIND_MAP]];
        yield 'object' => ['3.1.0', ['properties' => ['a' => ['type' => 'string']]], ['kind' => SchemaClassification::KIND_OBJECT]];
        yield 'union' => [
            '3.1.0',
            ['oneOf' => [['type' => 'string'], ['$ref' => self::REF . 'Teal']]],
            ['kind' => SchemaClassification::KIND_UNION, 'admitsNull' => false],
        ];
        yield 'union with a nullable member admits null' => [
            '3.1.0',
            ['anyOf' => [['type' => ['string', 'null']], ['type' => 'integer']]],
            ['kind' => SchemaClassification::KIND_UNION, 'admitsNull' => true],
        ];
        yield 'discriminated union' => [
            '3.1.0',
            ['oneOf' => [['$ref' => self::REF . 'Cat'], ['$ref' => self::REF . 'Dog']], 'discriminator' => ['propertyName' => 'kind']],
            ['kind' => SchemaClassification::KIND_DISCRIMINATED_UNION, 'admitsNull' => false],
        ];
        yield 'null' => ['3.1.0', ['type' => 'null'], ['kind' => SchemaClassification::KIND_NULL, 'admitsNull' => true]];
        yield 'anything' => ['3.1.0', ['description' => 'Any.'], ['kind' => SchemaClassification::KIND_MIXED, 'admitsNull' => true, 'annotations' => ['description' => 'Any.']]];
        yield 'true' => ['3.1.0', true, ['kind' => SchemaClassification::KIND_MIXED, 'admitsNull' => true]];
    }

    public function testTheNormalizedNullableReferenceClassifiesAsTheWrittenOne(): void
    {
        $document = [
            'openapi' => '3.0.3',
            'components' => ['schemas' => [
                'Teal' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
                'Probe' => ['type' => 'object', 'properties' => [
                    'shade' => ['$ref' => self::REF . 'Teal', 'nullable' => true, 'description' => 'D.'],
                ]],
            ]],
        ];
        $classifier = new SchemaClassifier(openApi30: true);
        $written = $classifier->classify($document['components']['schemas']['Probe']['properties']['shade']);
        $normalized = (new SchemaNormalizer())->normalize($document);

        $this->assertEquals($written, $classifier->classify($normalized['components']['schemas']['Probe']['properties']['shade']));
    }

    public function testTheHonouredNullableMarkerAdmitsNullInEitherReading(): void
    {
        $marked = ['$ref' => self::REF . 'Teal', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true, 'description' => 'D.'];
        $classification = (new SchemaClassifier())->classify($marked);

        $this->assertTrue($classification->admitsNull);
        $this->assertSame(['description' => 'D.'], $classification->annotations);
        $this->assertFalse((new SchemaClassifier())->classify(['$ref' => self::REF . 'Teal', 'nullable' => true])->admitsNull);
    }

    /**
     * @param array<string, mixed> $schemas the root document's components
     * @param array<string, array<string, mixed>> $externalSchemas each external file's components
     */
    #[DataProvider('references')]
    public function testAReferenceAdmitsNullThroughTheDocument(string $openApi, array $schemas, array $externalSchemas, string $ref, bool $admitsNull): void
    {
        $externals = [];
        foreach ($externalSchemas as $file => $components) {
            $externals[$file] = ['components' => ['schemas' => $components]];
        }
        $classifier = SchemaClassifier::forDocument(
            document: ['openapi' => $openApi, 'components' => ['schemas' => $schemas]],
            externals: $externals,
            openApiVersion: $openApi,
        );

        $this->assertSame($admitsNull, $classifier->referenceAdmitsNull($ref));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, array<string, mixed>>, string, bool}>
     */
    public static function references(): iterable
    {
        $teal = ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]];
        $nullableTeal = $teal + ['nullable' => true];

        yield 'a plain class' => ['3.0.3', ['Teal' => $teal], [], self::REF . 'Teal', false];
        yield '3.0 nullable component' => ['3.0.3', ['Teal' => $nullableTeal], [], self::REF . 'Teal', true];
        yield '3.1 nullable is no keyword' => ['3.1.0', ['Teal' => $nullableTeal], [], self::REF . 'Teal', false];
        yield '3.1 type list' => ['3.1.0', ['Teal' => ['type' => ['object', 'null']]], [], self::REF . 'Teal', true];
        yield 'the honoured marker in 3.1' => ['3.1.0', ['Teal' => ['$ref' => self::REF . 'Ochre', SchemaNormalizer::HONOURED_NULLABLE => true], 'Ochre' => $teal], [], self::REF . 'Teal', true];
        yield 'an alias chain to a nullable end' => ['3.0.3', ['Azure' => ['$ref' => self::REF . 'Crate'], 'Crate' => ['$ref' => self::REF . 'Teal'], 'Teal' => $nullableTeal], [], self::REF . 'Azure', true];
        yield 'an alias chain to a plain end' => ['3.0.3', ['Azure' => ['$ref' => self::REF . 'Crate'], 'Crate' => $teal], [], self::REF . 'Azure', false];
        yield 'a cycle' => ['3.0.3', ['Azure' => ['$ref' => self::REF . 'Crate'], 'Crate' => ['$ref' => self::REF . 'Azure']], [], self::REF . 'Azure', false];
        yield 'a self-referencing union' => ['3.0.3', ['Azure' => ['oneOf' => [['$ref' => self::REF . 'Azure'], ['type' => 'string']]]], [], self::REF . 'Azure', false];
        yield 'an unknown component' => ['3.0.3', [], [], self::REF . 'Teal', false];
        yield 'a wrapped reference' => ['3.0.3', ['Azure' => ['allOf' => [['$ref' => self::REF . 'Teal']], 'description' => 'D.'], 'Teal' => $nullableTeal], [], self::REF . 'Azure', true];
        yield 'a wrapped reference with a bound' => ['3.1.0', ['Azure' => ['allOf' => [['$ref' => self::REF . 'Teal', 'maxLength' => 3]]], 'Teal' => ['type' => ['string', 'null']]], [], self::REF . 'Azure', true];
        yield 'a wrapper an assertion stands beside' => ['3.1.0', ['Azure' => ['allOf' => [['$ref' => self::REF . 'Teal']], 'type' => 'string'], 'Teal' => ['type' => ['string', 'null']]], [], self::REF . 'Azure', false];
        yield 'a null member' => ['3.1.0', ['Azure' => ['oneOf' => [['$ref' => self::REF . 'Teal'], ['type' => 'null']]], 'Teal' => $teal], [], self::REF . 'Azure', true];
        yield 'a member naming a nullable component' => ['3.0.3', ['Azure' => ['anyOf' => [['$ref' => self::REF . 'Teal', 'description' => 'D.'], ['type' => 'string']]], 'Teal' => $nullableTeal], [], self::REF . 'Azure', true];
        yield 'a 3.0 nullable member reference' => ['3.0.3', ['Azure' => ['anyOf' => [['$ref' => self::REF . 'Teal', 'nullable' => true], ['type' => 'string']]], 'Teal' => $teal], [], self::REF . 'Azure', true];
        yield 'an inline nullable member' => ['3.0.3', ['Azure' => ['anyOf' => [['type' => 'string', 'nullable' => true], ['type' => 'integer']]]], [], self::REF . 'Azure', true];
        // 3.0 `nullable` beside an `enum` that leaves null out is "one of these, or null" (README.validation), as
        // the wire schema judges it.
        yield 'an inline nullable member whose enum leaves null out' => ['3.0.3', ['Azure' => ['anyOf' => [['type' => 'string', 'nullable' => true, 'enum' => ['alpha']], ['type' => 'integer']]]], [], self::REF . 'Azure', true];
        yield 'a member asserting beside its reference' => ['3.1.0', ['Azure' => ['anyOf' => [['$ref' => self::REF . 'Teal', 'type' => 'object'], ['type' => 'string']]], 'Teal' => ['type' => ['object', 'null']]], [], self::REF . 'Azure', false];
        yield 'into another document' => ['3.0.3', [], ['other.yaml' => ['Teal' => $nullableTeal]], 'other.yaml' . self::REF . 'Teal', true];
        yield 'a chain read in the document that declares it' => ['3.0.3', ['Teal' => $teal], ['other.yaml' => ['Azure' => ['$ref' => self::REF . 'Teal'], 'Teal' => $nullableTeal]], 'other.yaml' . self::REF . 'Azure', true];
        yield 'from another document back to the root' => ['3.0.3', ['Teal' => $nullableTeal], ['other.yaml' => ['Azure' => ['$ref' => '#/components/schemas/Crate'], 'Crate' => $teal]], 'other.yaml' . self::REF . 'Azure', false];
        // A local reference below the top of a component of another document is that document's too: it was
        // looked up in the root, which has no such component — or one of the same name that says otherwise.
        $unionOfOther = ['oneOf' => [['$ref' => self::REF . 'Teal'], ['type' => 'string']]];
        $memberOfOther = ['anyOf' => [['$ref' => 'other.yaml' . self::REF . 'Ochre'], ['type' => 'integer']]];
        yield 'a member of a union in another document' => ['3.0.3', ['Azure' => $memberOfOther], ['other.yaml' => ['Ochre' => $unionOfOther, 'Teal' => $nullableTeal]], self::REF . 'Azure', true];
        yield 'a member of a union in another document, its name in the root too' => ['3.0.3', ['Azure' => $memberOfOther, 'Teal' => $teal], ['other.yaml' => ['Ochre' => $unionOfOther, 'Teal' => $nullableTeal]], self::REF . 'Azure', true];
    }

    public function testDeclaresNullReadsOnlyTheOwnSpelling(): void
    {
        $classifier30 = new SchemaClassifier(openApi30: true);
        $classifier31 = new SchemaClassifier();

        $this->assertTrue($classifier30->declaresNull(['type' => 'string', 'nullable' => true]));
        $this->assertFalse($classifier31->declaresNull(['type' => 'string', 'nullable' => true]));
        $this->assertTrue($classifier31->declaresNull(['type' => ['string', 'null']]));
        $this->assertTrue($classifier31->declaresNull(['type' => 'null']));
        $this->assertTrue($classifier31->declaresNull(['$ref' => self::REF . 'Teal', SchemaNormalizer::HONOURED_NULLABLE => true]));
        $this->assertFalse($classifier31->declaresNull(['type' => 'string', 'enum' => ['alpha', null]]));
        $this->assertFalse($classifier31->declaresNull(['oneOf' => [['type' => 'string'], ['type' => 'null']]]));
        $this->assertFalse($classifier30->declaresNull(['$ref' => self::REF . 'Teal']));
        // The marker on a body a reference was inlined as speaks for no reference.
        $this->assertFalse($classifier31->declaresNull(['anyOf' => [['type' => 'string']], SchemaNormalizer::HONOURED_NULLABLE => true]));
    }

    public function testHonoursNullableReadsTheKeywordOnly(): void
    {
        $classifier30 = new SchemaClassifier(openApi30: true);
        $classifier31 = new SchemaClassifier();

        $this->assertTrue($classifier30->honoursNullable(['type' => 'string', 'nullable' => true]));
        $this->assertFalse($classifier31->honoursNullable(['type' => 'string', 'nullable' => true]));
        $this->assertTrue($classifier31->honoursNullable(['$ref' => self::REF . 'Teal', 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true]));
        // An inline union's honoured `nullable` (the 3.1 null pair of a union, normalized) is read alike.
        $union = ['oneOf' => [['$ref' => self::REF . 'Teal'], ['$ref' => self::REF . 'Plum']], 'nullable' => true];
        $this->assertTrue($classifier31->honoursNullable($union + [SchemaNormalizer::HONOURED_NULLABLE => true]));
        $this->assertTrue($classifier31->declaresNull(['anyOf' => $union['oneOf'], 'nullable' => true, SchemaNormalizer::HONOURED_NULLABLE => true]));
        $this->assertFalse($classifier31->honoursNullable($union));
        // The 3.1 null spelling is no `nullable` keyword: declaresNull() reads it, this does not.
        $this->assertFalse($classifier30->honoursNullable(['type' => ['string', 'null']]));
        $this->assertFalse($classifier30->honoursNullable(['type' => 'string', 'nullable' => false]));
    }

    public function testANullPairOfAReferenceNamesTheReference(): void
    {
        $classifier = new SchemaClassifier();
        $teal = ['$ref' => self::REF . 'Teal', 'description' => 'D.'];

        $this->assertSame(['keyword' => 'anyOf', 'ref' => self::REF . 'Teal'], $classifier->nullPairedReference(['anyOf' => [$teal, ['type' => 'null']]]));
        $this->assertSame(['keyword' => 'oneOf', 'ref' => self::REF . 'Teal'], $classifier->nullPairedReference(['oneOf' => [['type' => 'null'], $teal], 'title' => 'T']));
        $this->assertNull($classifier->nullPairedReference(['anyOf' => [$teal, ['type' => 'null', 'description' => 'N.']]]));
        $this->assertNull($classifier->nullPairedReference(['anyOf' => [['$ref' => self::REF . 'Teal', 'minProperties' => 1], ['type' => 'null']]]));
        $this->assertNull($classifier->nullPairedReference(['anyOf' => [$teal, ['type' => 'null'], ['type' => 'string']]]));
        $this->assertNull($classifier->nullPairedReference(['anyOf' => [['type' => 'string'], ['type' => 'null']]]));
    }
}
