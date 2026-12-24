<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Schema\SpecDiagnostics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A spelling 5.3.15 generated that only documents, or whose meaning is plain, is a warning and a reading —
 * never a refusal: a blank annotation or shaping keyword (YAML `description:`, `items:`, `properties:`, …) is
 * read as absent, a number as a `description` / `title` as the string, `'true'` / `'false'` as the boolean,
 * YAML's unquoted `type: null` as `"null"`, a blank property as `{}`. What has no reading stays an error.
 */
final class LooseSpellingDiagnosticsTest extends TestCase
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $read the schema as the warning reads it
     */
    #[DataProvider('looseSpellings')]
    public function testALooseSpellingIsAWarningAndARead(array $schema, string $warning, array $read): void
    {
        $document = self::document(['W' => $schema]);
        ['findings' => $findings, 'repairs' => $repairs] = SpecDiagnostics::inspect($document);

        $this->assertSame([], array_values(array_filter($findings, static fn(array $finding): bool => $finding['severity'] === SpecDiagnostics::ERROR)), json_encode($findings) ?: '');
        $messages = array_column($findings, 'message');
        $this->assertNotSame([], array_filter($messages, static fn(string $message): bool => str_contains($message, $warning)), implode("\n", $messages));
        $this->assertSame(self::document(['W' => $read]), SpecDiagnostics::repaired($document, $repairs));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string, mixed>}>
     */
    public static function looseSpellings(): iterable
    {
        $at = '#/components/schemas/W';
        yield 'blank description' => [['type' => 'object', 'description' => null], '"description" at ' . $at . '/description is blank; read as absent', ['type' => 'object']];
        yield 'number description' => [['type' => 'string', 'description' => 404], 'read as the string "404"', ['type' => 'string', 'description' => '404']];
        yield 'float title' => [['type' => 'string', 'title' => 2.0], 'read as the string "2.0"', ['type' => 'string', 'title' => '2.0']];
        yield 'list description' => [['type' => 'string', 'description' => ['a']], 'not a string; ignored', ['type' => 'string']];
        yield 'blank format' => [['type' => 'string', 'format' => null], '"format" at ' . $at . '/format is blank', ['type' => 'string']];
        yield 'deprecated string' => [['type' => 'string', 'deprecated' => 'true'], 'is the string "true", not a boolean; read as true', ['type' => 'string', 'deprecated' => true]];
        yield 'deprecated number' => [['type' => 'string', 'deprecated' => 1], '"deprecated" at ' . $at . '/deprecated is 1, not a boolean; ignored', ['type' => 'string']];
        yield 'readOnly string' => [['type' => 'string', 'readOnly' => 'true'], 'read as true', ['type' => 'string', 'readOnly' => true]];
        yield 'writeOnly false string' => [['type' => 'string', 'writeOnly' => 'false'], 'read as false', ['type' => 'string', 'writeOnly' => false]];
        yield 'nullable string' => [['type' => 'string', 'nullable' => 'true'], 'read as true', ['type' => 'string', 'nullable' => true]];
        yield 'yaml type null' => [['type' => null], 'is the YAML null, not the string "null"', ['type' => 'null']];
        yield 'yaml type null in a list' => [['type' => ['string', null]], 'Quote it', ['type' => ['string', 'null']]];
        yield 'blank properties' => [['type' => 'object', 'properties' => null], '"properties" at ' . $at . '/properties is blank', ['type' => 'object']];
        yield 'blank property' => [['type' => 'object', 'properties' => ['a' => null]], 'read as `{}`, a property of any value', ['type' => 'object', 'properties' => ['a' => []]]];
        yield 'blank required' => [['type' => 'object', 'required' => null], '"required" at ' . $at . '/required is blank', ['type' => 'object']];
        yield 'blank items' => [['type' => 'array', 'items' => null], '"items" at ' . $at . '/items is blank', ['type' => 'array']];
        yield 'blank anyOf' => [['anyOf' => null], '"anyOf" at ' . $at . '/anyOf is blank', []];
        yield 'blank additionalProperties' => [['type' => 'object', 'additionalProperties' => null], 'is blank', ['type' => 'object']];
        yield 'blank not' => [['not' => null], '"not" at ' . $at . '/not is blank', []];
        yield 'swagger 2 discriminator' => [['type' => 'object', 'discriminator' => 'k'], 'the Swagger 2 spelling; ignored', ['type' => 'object']];
        yield 'blank mapping' => [
            ['oneOf' => [['$ref' => '#/components/schemas/W']], 'discriminator' => ['propertyName' => 'k', 'mapping' => null]],
            '"mapping" at ' . $at . '/discriminator/mapping is blank',
            ['oneOf' => [['$ref' => '#/components/schemas/W']], 'discriminator' => ['propertyName' => 'k']],
        ];
        yield '$ref with a trailing space' => [['$ref' => '#/components/schemas/W '], 'with white space around it; read as "#/components/schemas/W"', ['$ref' => '#/components/schemas/W']];
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('noReading')]
    public function testASpellingWithNoReadingStaysAnError(array $schema, string $error): void
    {
        $findings = SpecDiagnostics::of(self::document(['W' => $schema, 'Gear' => ['type' => 'string']]));
        $errors = array_column(array_filter($findings, static fn(array $finding): bool => $finding['severity'] === SpecDiagnostics::ERROR), 'message');

        $this->assertNotSame([], array_filter($errors, static fn(string $message): bool => str_contains($message, $error)), json_encode($findings) ?: '');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function noReading(): iterable
    {
        yield 'nullable yes' => [['type' => 'string', 'nullable' => 'yes'], 'not a boolean'];
        yield 'readOnly and writeOnly as strings' => [['type' => 'string', 'readOnly' => 'true', 'writeOnly' => 'true'], 'are both true'];
        yield 'format a number' => [['type' => 'string', 'format' => 1], 'not a string'];
        yield 'dangling $ref' => [['$ref' => '#/components/schemas/Nope'], 'nothing in this document is at that pointer'];
        yield 'dangling $ref with a space' => [['$ref' => '#/components/schemas/Nope '], 'nothing in this document is at that pointer'];
        yield 'discriminator a number' => [['oneOf' => [['$ref' => '#/components/schemas/Gear']], 'discriminator' => 5], 'it must be an object'];
        yield 'a property a number' => [['type' => 'object', 'properties' => ['a' => 1]], 'it must be a boolean or a schema'];
        yield 'example data as a schema' => [['$ref' => '#/components/examples/Sample/value'], 'which is no schema of this document'];
        yield 'a parameter as a schema' => [['$ref' => '#/components/parameters/Page'], 'which is no schema of this document'];
        yield 'a media type example as a schema' => [['$ref' => '#/paths/~1a/get/responses/200/content/application~1json/example'], 'which is no schema of this document'];
    }

    /**
     * A `$ref` to a schema an extension holds — of `components`, of the document, of an operation — is a
     * schema, as a Reference Object there is a component.
     */
    public function testAReferenceIntoAnExtensionNamesASchema(): void
    {
        $document = self::document(['W' => ['type' => 'object', 'properties' => [
            'a' => ['$ref' => '#/components/x-schemas/Tile'],
            'b' => ['$ref' => '#/x-shared/Tile'],
            'c' => ['$ref' => '#/paths/~1a/get/x-schemas/Tile'],
            'd' => ['$ref' => '#/components/x-tile'],
        ]]]);

        $this->assertSame([], SpecDiagnostics::of($document));
    }

    /**
     * @param array<string, mixed> $schemas
     * @return array<string, mixed>
     */
    private static function document(array $schemas): array
    {
        $tile = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'x-shared' => ['Tile' => $tile],
            'paths' => ['/a' => ['get' => [
                'x-schemas' => ['Tile' => $tile],
                'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['example' => ['type' => 'string']]]]],
            ]]],
            'components' => [
                'x-schemas' => ['Tile' => $tile],
                'x-tile' => $tile,
                'examples' => ['Sample' => ['value' => ['type' => 'string']]],
                'parameters' => ['Page' => ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
                'schemas' => $schemas,
            ],
        ];
    }
}
