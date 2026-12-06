<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `DtoValidator::validate()` takes a RAW schema, and since 3.2 reads it in the canonical form first — the
 * spelling `SchemaNormalizer` writes for a document, which the shared checks of `DtoSchemaKeywords` read:
 * a number written as a string is the number, an OpenAPI 3.0 boolean `exclusiveMinimum` is the numeric one.
 * The answers below were recorded against 3.1.1, which read both spellings itself; they must not move.
 */
final class RawSchemaCanonicalFormTest extends TestCase
{
    /**
     * @param array<string, mixed> $schema
     * @param list<string> $expected
     */
    #[DataProvider('rawSchemaProvider')]
    public function testARawSchemaIsJudgedAsBeforeTheCanonicalStep(array $schema, mixed $value, array $expected): void
    {
        $this->assertSame($expected, (new DtoValidator())->validate('payload', $value, $schema));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: mixed, 2: list<string>}>
     */
    public static function rawSchemaProvider(): iterable
    {
        yield 'minimum string below' => [['minimum' => '5'], 4, ['payload must be greater than or equal to 5.']];
        yield 'minimum string at' => [['minimum' => '5'], 5, []];
        yield 'maximum string above' => [['maximum' => '10'], 11, ['payload must be less than or equal to 10.']];
        yield 'maximum float string' => [['maximum' => '2.5'], 2.75, ['payload must be less than or equal to 2.5.']];
        yield 'exclusiveMinimum string at' => [['exclusiveMinimum' => '5'], 5, ['payload must be greater than 5.']];
        yield 'exclusiveMaximum string at' => [['exclusiveMaximum' => '10'], 10, ['payload must be less than 10.']];
        yield 'multipleOf string' => [['multipleOf' => '3'], 7, ['payload must be a multiple of 3.']];
        yield 'multipleOf string ok' => [['multipleOf' => '3'], 9, []];
        yield 'multipleOf decimal string' => [['multipleOf' => '0.5'], 1.25, ['payload must be a multiple of 0.5.']];
        yield '3.0 exclusive at bound' => [['minimum' => 5, 'exclusiveMinimum' => true], 5, ['payload must be greater than 5.']];
        yield '3.0 exclusive above' => [['minimum' => 5, 'exclusiveMinimum' => true], 6, []];
        yield '3.0 exclusive max at bound' => [['maximum' => 10, 'exclusiveMaximum' => true], 10, ['payload must be less than 10.']];
        yield '3.0 exclusive float bound' => [['type' => 'number', 'minimum' => 1.5, 'exclusiveMinimum' => true, 'maximum' => 2.5, 'exclusiveMaximum' => true], 2.5, ['payload must be less than 2.5.']];
        yield '3.0 false flag' => [['minimum' => 5, 'exclusiveMinimum' => false], 5, []];
        yield '3.0 lone flag' => [['exclusiveMinimum' => true], 0, []];
        yield '3.0 flag beside string bound' => [['minimum' => '5', 'exclusiveMinimum' => true], 5, ['payload must be greater than 5.']];
        yield '3.0 flag beside junk bound' => [['minimum' => 'abc', 'exclusiveMinimum' => true], 0, []];
        yield '3.0 flag nested in items' => [['type' => 'array', 'items' => ['minimum' => 0, 'exclusiveMinimum' => true]], [1, 0], ['payload.1 must be greater than 0.']];
        yield 'minLength string' => [['minLength' => '3'], 'ab', ['payload length must be at least 3 characters.']];
        yield 'maxLength string' => [['maxLength' => '2'], 'abc', ['payload length must be at most 2 characters.']];
        yield 'maxLength whole float string' => [['maxLength' => '2.0'], 'abc', ['payload length must be at most 2 characters.']];
        yield 'minItems string' => [['type' => 'array', 'minItems' => '2'], [1], ['payload must contain at least 2 items.']];
        yield 'maxItems string' => [['type' => 'array', 'maxItems' => '1'], [1, 2], ['payload must contain at most 1 items.']];
        yield 'minProperties string' => [['type' => 'object', 'minProperties' => '2'], ['a' => 1], ['payload must have at least 2 properties.']];
        yield 'maxProperties string' => [['type' => 'object', 'maxProperties' => '0'], ['a' => 1], ['payload must have at most 0 properties.']];
        yield 'minContains string' => [['type' => 'array', 'contains' => ['const' => 1], 'minContains' => '2'], [1, 2], ['payload must contain at least 2 item(s) matching the \'contains\' schema.']];
        yield 'maxContains string' => [['type' => 'array', 'contains' => ['const' => 1], 'maxContains' => '1'], [1, 1], ['payload must contain at most 1 item(s) matching the \'contains\' schema.']];
        yield 'fractional count string ignored' => [['minLength' => '2.5'], 'a', []];
    }
}
