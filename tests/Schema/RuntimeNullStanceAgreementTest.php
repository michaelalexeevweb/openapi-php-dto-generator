<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Schema;

use OpenapiPhpDtoGenerator\Schema\NullStance;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use PHPUnit\Framework\TestCase;

/**
 * The runtime keeps its own reading of null ({@see DtoSchemaKeywords::schemaNullStance()}): the kernel is
 * copied into the generated code of the framework modes, which cannot depend on the generator's
 * {@see NullStance}. The builder reads null by it after the judge has let the value through, so it may be
 * more lenient than the judge, never stricter: a null the generator's answer admits is never one the
 * runtime refuses.
 *
 * Checked on random schemas of the keywords the runtime reads, spelled as the generator hands them to it:
 * a `nullable: true` beside an `enum` or a `const` has its null written into them (`ConstraintExtractor`),
 * and none stands beside an `allOf`.
 */
final class RuntimeNullStanceAgreementTest extends TestCase
{
    private const int SCHEMAS = 50000;
    private const int MAX_DEPTH = 3;
    private const array TYPES = ['string', 'integer', 'null', 'object'];

    public function testTheRuntimeNeverRefusesANullTheGeneratorAdmits(): void
    {
        mt_srand(seed: 5);
        $refused = [];
        for ($index = 0; $index < self::SCHEMAS; $index++) {
            $schema = $this->randomSchema(depth: 0);
            $generator = NullStance::of(schema: $schema, honoursNullable: static fn(array $node): bool => ($node['nullable'] ?? null) === true);
            if ($generator === true && DtoSchemaKeywords::schemaNullStance(schema: $schema, depth: 0) === false) {
                $refused[] = json_encode($schema, JSON_THROW_ON_ERROR);
            }
        }

        $this->assertSame([], array_slice(array_values(array_unique($refused)), 0, 10));
    }

    /**
     * @return array<string, mixed>
     */
    private function randomSchema(int $depth): array
    {
        $schema = [];
        if (mt_rand(0, 2) === 0) {
            $first = self::TYPES[mt_rand(0, 3)];
            $schema['type'] = mt_rand(0, 1) === 1 ? $first : array_values(array_unique([$first, self::TYPES[mt_rand(0, 3)]]));
        }
        if (mt_rand(0, 4) === 0) {
            $schema['enum'] = mt_rand(0, 1) === 1 ? ['a', null] : ['a'];
        }
        if (mt_rand(0, 6) === 0) {
            $schema['const'] = mt_rand(0, 1) === 1 ? null : 'a';
        }
        if ($depth < self::MAX_DEPTH) {
            foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
                if (mt_rand(0, 4) !== 0) {
                    continue;
                }
                $count = mt_rand(1, 3);
                for ($member = 0; $member < $count; $member++) {
                    $schema[$keyword][] = $this->randomSchema(depth: $depth + 1);
                }
            }
        }
        if (mt_rand(0, 4) === 0 && !array_key_exists('allOf', $schema)) {
            $schema['nullable'] = true;
            if (is_array($schema['enum'] ?? null) && !in_array(null, $schema['enum'], true)) {
                $schema['enum'][] = null;
            }
            if (array_key_exists('const', $schema) && $schema['const'] !== null) {
                $schema['enum'] = [...(is_array($schema['enum'] ?? null) ? $schema['enum'] : []), $schema['const'], null];
                $schema = array_diff_key($schema, ['const' => true]);
            }
            foreach (['oneOf', 'anyOf'] as $keyword) {
                if (is_array($schema[$keyword] ?? null)) {
                    $schema[$keyword][] = ['type' => 'null'];
                }
            }
        }

        return $schema;
    }
}
