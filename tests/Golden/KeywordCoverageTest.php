<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\Emit\KeywordCoverage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The one coverage table: a rule builder reporting a keyword its mode has no native rule for fails
 * generation, so a keyword cannot silently leave the interpreter with nothing to check it instead.
 * The golden corpus proves the builders' reports fit the table (every mode generates through it).
 */
final class KeywordCoverageTest extends TestCase
{
    public function testACoveredKeywordLeavesTheInterpreterSchemaAndTheRestStays(): void
    {
        $schema = ['type' => 'string', 'minLength' => 2, 'contentEncoding' => 'base64'];

        $this->assertSame(
            expected: ['type' => 'string', 'contentEncoding' => 'base64'],
            actual: KeywordCoverage::withoutCovered(mode: KeywordCoverage::SYMFONY, schema: $schema, covered: ['minLength']),
        );
    }

    public function testAKeywordWithoutANativeRuleCannotBeReportedCovered(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"exclusiveMinimum"');

        // Laravel's `min:` is inclusive: an exclusive bound always stays with the interpreter.
        KeywordCoverage::withoutCovered(mode: KeywordCoverage::LARAVEL, schema: ['exclusiveMinimum' => 1], covered: ['exclusiveMinimum']);
    }

    public function testTheTableNamesOnlyTheThreeRuleModes(): void
    {
        foreach (KeywordCoverage::NATIVE_RULES as $keyword => $rules) {
            $this->assertSame([], array_diff(array_keys($rules), [KeywordCoverage::SYMFONY, KeywordCoverage::LARAVEL, KeywordCoverage::YII3]), $keyword);
        }
        $this->assertFalse(KeywordCoverage::nativelyCoverable(KeywordCoverage::YII3, 'multipleOf'));
        $this->assertTrue(KeywordCoverage::isScalarKeyword('contentMediaType'));
        $this->assertFalse(KeywordCoverage::isScalarKeyword('uniqueItems'));
    }
}
