<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use Closure;
use OpenapiPhpDtoGenerator\Service\DtoValidationRecord;
use OpenapiPhpDtoGenerator\Service\DtoValidationWalk;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

/**
 * The limits of the keyword walk, pinned at their edges: the nesting depth every applicator counts, the
 * 100-failure cap each member loop stops at (asked of the walk itself, before `validate()` cuts the report
 * again and would hide a loop that kept going), and the keyword order a loop's early exit must not cut short.
 * Each case pins a decision that mutation testing (`infection.json5`) found no other test holding.
 */
final class KeywordWalkLimitsTest extends TestCase
{
    private const int DEPTH = DtoValidationWalk::MAX_VALIDATION_DEPTH;
    private const int CAP = DtoValidationRecord::MAX_REPORTED_ERRORS;
    private const string TOO_DEEP = 'levels of schema nesting';

    private DtoValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new DtoValidator();
    }

    /**
     * @param Closure(array<string, mixed>, mixed): array{array<string, mixed>, mixed} $wrap
     */
    #[DataProvider('applicators')]
    public function testEveryApplicatorCountsOneLevelOfNesting(Closure $wrap, int $levelsPerWrap): void
    {
        $wraps = intdiv(self::DEPTH, $levelsPerWrap);

        $this->assertSame([], $this->tooDeep($wrap, $wraps - 1), 'one level below the limit');
        $this->assertNotSame([], $this->tooDeep($wrap, $wraps), 'at the limit');
    }

    /**
     * One applicator around a schema and its value, and how many levels of nesting one wrap adds.
     *
     * @return iterable<string, array{Closure(array<string, mixed>, mixed): array{array<string, mixed>, mixed}, int}>
     */
    public static function applicators(): iterable
    {
        yield 'items' => [static fn(array $schema, mixed $value): array => [['type' => 'array', 'items' => $schema], [$value]], 1];
        yield 'contains' => [static fn(array $schema, mixed $value): array => [['type' => 'array', 'contains' => $schema], [$value]], 1];
        yield 'prefixItems' => [static fn(array $schema, mixed $value): array => [['type' => 'array', 'prefixItems' => [$schema]], [$value]], 1];
        yield 'unevaluatedItems' => [static fn(array $schema, mixed $value): array => [['type' => 'array', 'unevaluatedItems' => $schema], [$value]], 1];
        yield 'properties' => [static fn(array $schema, mixed $value): array => [['type' => 'object', 'properties' => ['a' => $schema]], (object)['a' => $value]], 1];
        yield 'patternProperties' => [static fn(array $schema, mixed $value): array => [['type' => 'object', 'patternProperties' => ['^a$' => $schema]], (object)['a' => $value]], 1];
        yield 'additionalProperties' => [static fn(array $schema, mixed $value): array => [['type' => 'object', 'additionalProperties' => $schema], (object)['a' => $value]], 1];
        yield 'unevaluatedProperties' => [static fn(array $schema, mixed $value): array => [['type' => 'object', 'unevaluatedProperties' => $schema], (object)['a' => $value]], 1];
        yield 'dependentSchemas' => [static fn(array $schema, mixed $value): array => [['dependentSchemas' => ['a' => ['properties' => ['a' => $schema]]]], (object)['a' => $value]], 2];
        yield 'allOf' => [static fn(array $schema, mixed $value): array => [['allOf' => [$schema]], $value], 1];
        yield 'anyOf' => [static fn(array $schema, mixed $value): array => [['anyOf' => [$schema]], $value], 1];
        yield 'oneOf' => [static fn(array $schema, mixed $value): array => [['oneOf' => [$schema]], $value], 1];
        yield 'not' => [static fn(array $schema, mixed $value): array => [['not' => ['not' => $schema]], $value], 2];
        yield 'if' => [static fn(array $schema, mixed $value): array => [['if' => $schema], $value], 1];
        yield 'then' => [static fn(array $schema, mixed $value): array => [['if' => true, 'then' => $schema], $value], 1];
        yield 'else' => [static fn(array $schema, mixed $value): array => [['if' => ['type' => 'string'], 'else' => $schema], $value], 1];
    }

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $wrap
     */
    #[DataProvider('evaluatingApplicators')]
    public function testAMemberEvaluatedDeepDownIsUnevaluatedOnlyPastTheLimit(string $kind, Closure $wrap, int $wrapsAtTheLimit): void
    {
        $this->assertSame(0, $this->unevaluatedCount($kind, $wrap, $wrapsAtTheLimit - 1), 'one level below the limit');
        $this->assertSame(1, $this->unevaluatedCount($kind, $wrap, $wrapsAtTheLimit), 'at the limit');
    }

    /**
     * An in-place applicator around the declaration that evaluates a member, and the wraps at which the
     * nesting limit leaves that member unevaluated.
     *
     * @return iterable<string, array{string, Closure(array<string, mixed>): array<string, mixed>, int}>
     */
    public static function evaluatingApplicators(): iterable
    {
        $allOf = static fn(array $schema): array => ['allOf' => [$schema]];
        $anyOf = static fn(array $schema): array => ['anyOf' => [$schema]];
        $oneOf = static fn(array $schema): array => ['oneOf' => [$schema]];
        $if = static fn(array $schema): array => ['if' => $schema];
        $then = static fn(array $schema): array => ['if' => ['minProperties' => 0, 'minItems' => 0], 'then' => $schema];
        $else = static fn(array $schema): array => ['if' => ['maxProperties' => 0, 'maxItems' => 0], 'else' => $schema];
        foreach (['properties', 'items'] as $kind) {
            yield $kind . ' through allOf' => [$kind, $allOf, self::DEPTH];
            yield $kind . ' through anyOf' => [$kind, $anyOf, self::DEPTH - 1];
            yield $kind . ' through oneOf' => [$kind, $oneOf, self::DEPTH - 1];
            yield $kind . ' through if' => [$kind, $if, self::DEPTH - 1];
            yield $kind . ' through then' => [$kind, $then, self::DEPTH];
            yield $kind . ' through else' => [$kind, $else, self::DEPTH];
        }
        yield 'properties through dependentSchemas' => ['properties', static fn(array $schema): array => ['dependentSchemas' => ['a' => $schema]], self::DEPTH];
    }

    public function testAnItemTheContainsSchemaMatchesDeepDownIsUnevaluatedOnlyPastTheLimit(): void
    {
        $unevaluated = function (int $wraps): int {
            $contains = ['type' => 'integer'];
            for ($level = 0; $level < $wraps; $level++) {
                $contains = ['allOf' => [$contains]];
            }
            $errors = $this->validator->validate('f', [1], ['contains' => $contains, 'unevaluatedItems' => false]);

            return count(array_filter($errors, static fn(string $error): bool => str_contains($error, 'unevaluated')));
        };

        $this->assertSame(0, $unevaluated(self::DEPTH - 2));
        $this->assertSame(1, $unevaluated(self::DEPTH - 1));
    }

    public function testThePropertyNamesSchemaIsOneLevelBelowItsObject(): void
    {
        $tooDeep = function (int $wraps): int {
            [$schema, $value] = [['type' => 'object', 'propertyNames' => ['type' => 'string']], (object)['k' => 1]];
            for ($level = 0; $level < $wraps; $level++) {
                [$schema, $value] = [['type' => 'object', 'properties' => ['a' => $schema]], (object)['a' => $value]];
            }

            return count($this->validator->validate('f', $value, $schema));
        };

        $this->assertSame(0, $tooDeep(self::DEPTH - 2));
        $this->assertSame(1, $tooDeep(self::DEPTH - 1));
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('evaluatedTwice')]
    public function testMembersEvaluatedByTwoKeywordsAreBothEvaluated(mixed $value, array $schema): void
    {
        $this->assertSame([], $this->validator->validate('f', $value, $schema));
    }

    /**
     * A member one keyword evaluates beside one an in-place applicator evaluates: neither may hide the other.
     *
     * @return iterable<string, array{mixed, array<string, mixed>}>
     */
    public static function evaluatedTwice(): iterable
    {
        $object = (object)['a' => 1, 'b' => 2];
        $declared = ['properties' => ['a' => []], 'unevaluatedProperties' => false];
        $b = ['properties' => ['b' => []]];
        yield 'properties and anyOf' => [$object, [...$declared, 'anyOf' => [$b]]];
        yield 'properties and oneOf' => [$object, [...$declared, 'oneOf' => [$b]]];
        yield 'properties and if' => [$object, [...$declared, 'if' => $b]];
        yield 'properties and then' => [$object, [...$declared, 'if' => true, 'then' => $b]];
        yield 'properties and else' => [$object, [...$declared, 'if' => false, 'else' => $b]];
        yield 'properties and dependentSchemas' => [$object, [...$declared, 'dependentSchemas' => ['a' => $b]]];

        $list = [1, 'x'];
        $contained = ['contains' => ['type' => 'string'], 'unevaluatedItems' => false];
        $first = ['prefixItems' => [[]]];
        yield 'contains and allOf' => [$list, [...$contained, 'allOf' => [$first]]];
        yield 'contains and anyOf' => [$list, [...$contained, 'anyOf' => [$first]]];
        yield 'contains and if' => [$list, [...$contained, 'if' => $first]];
        yield 'contains and then' => [$list, [...$contained, 'if' => true, 'then' => $first]];
        yield 'contains and else' => [$list, [...$contained, 'if' => false, 'else' => $first]];
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('subschemasEvaluatingEveryMember')]
    public function testASubschemaWithItsOwnUnevaluatedSchemaEvaluatesEveryMember(mixed $value, array $schema): void
    {
        $this->assertSame([], $this->validator->validate('f', $value, $schema));
    }

    /**
     * An in-place applicator around a subschema with an `unevaluated*` schema of its own: that subschema
     * evaluates every member, for the `false` around it as well.
     *
     * @return iterable<string, array{mixed, array<string, mixed>}>
     */
    public static function subschemasEvaluatingEveryMember(): iterable
    {
        $object = (object)['a' => 1, 'b' => 2];
        $properties = ['unevaluatedProperties' => ['type' => 'integer']];
        yield 'properties through allOf' => [$object, ['allOf' => [$properties], 'unevaluatedProperties' => false]];
        yield 'properties through anyOf' => [$object, ['anyOf' => [$properties], 'unevaluatedProperties' => false]];
        yield 'properties through if' => [$object, ['if' => $properties, 'unevaluatedProperties' => false]];
        yield 'properties through then' => [$object, ['if' => true, 'then' => $properties, 'unevaluatedProperties' => false]];
        yield 'properties through else' => [$object, ['if' => false, 'else' => $properties, 'unevaluatedProperties' => false]];
        yield 'properties through dependentSchemas' => [$object, ['dependentSchemas' => ['a' => $properties], 'unevaluatedProperties' => false]];

        $list = [1, 2];
        $items = ['unevaluatedItems' => ['type' => 'integer']];
        yield 'items through allOf' => [$list, ['allOf' => [$items], 'unevaluatedItems' => false]];
        yield 'items through anyOf' => [$list, ['anyOf' => [$items], 'unevaluatedItems' => false]];
        yield 'items through if' => [$list, ['if' => $items, 'unevaluatedItems' => false]];
        yield 'items through then' => [$list, ['if' => true, 'then' => $items, 'unevaluatedItems' => false]];
        yield 'items through else' => [$list, ['if' => false, 'else' => $items, 'unevaluatedItems' => false]];
    }

    public function testTheConditionalsAddTheirRefusalsToEachOther(): void
    {
        $this->assertSame(
            ['f must not match the \'not\' schema.', 'f must be greater than or equal to 5.'],
            $this->validator->validate('f', 1, ['not' => ['type' => 'integer'], 'if' => true, 'then' => ['minimum' => 5]]),
        );
        $this->assertSame(
            ['f must not match the \'not\' schema.', 'f must be greater than or equal to 5.'],
            $this->validator->validate('f', 1, ['not' => ['type' => 'integer'], 'if' => ['type' => 'string'], 'else' => ['minimum' => 5]]),
        );

        $deep = ['type' => 'integer'];
        for ($level = 0; $level < self::DEPTH; $level++) {
            $deep = ['allOf' => [$deep]];
        }
        $errors = $this->validator->validate('f', 1, ['not' => ['type' => 'integer'], 'if' => ['allOf' => [$deep, ['properties' => ['x' => $deep]]]]]);
        $this->assertSame('f must not match the \'not\' schema.', $errors[0]);
        $this->assertCount(1, array_filter($errors, static fn(string $error): bool => str_contains($error, self::TOO_DEEP)));
    }

    public function testAOneOfBranchThatCouldNotFinishRefusesEvenBesideAMatch(): void
    {
        $deep = ['type' => 'integer'];
        for ($level = 0; $level < self::DEPTH; $level++) {
            $deep = ['allOf' => [$deep]];
        }

        $errors = $this->validator->validate('f', 1, ['oneOf' => [$deep, ['type' => 'integer']]]);

        $this->assertNotSame([], $errors);
        $this->assertSame($errors, array_values(array_filter($errors, static fn(string $error): bool => str_contains($error, self::TOO_DEEP))));
    }

    public function testASubschemaClosedWithFalseEvaluatesOnlyWhatItDeclares(): void
    {
        // Refused twice, once by each `false`: the inner one does not evaluate `b` for the outer one.
        $this->assertSame(
            ['f has unevaluated property "b" which is not allowed.', 'f has unevaluated property "b" which is not allowed.'],
            $this->validator->validate('f', (object)['a' => 1, 'b' => 2], ['allOf' => [['properties' => ['a' => []], 'unevaluatedProperties' => false]], 'unevaluatedProperties' => false]),
        );
        $this->assertSame(
            ['f has an unevaluated item at index 1 which is not allowed.', 'f has an unevaluated item at index 1 which is not allowed.'],
            $this->validator->validate('f', [1, 2], ['allOf' => [['prefixItems' => [[]], 'unevaluatedItems' => false]], 'unevaluatedItems' => false]),
        );
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('cappedMemberLoops')]
    public function testAMemberLoopStopsAtTheCap(mixed $value, array $schema): void
    {
        $walk = (new ReflectionMethod(DtoValidator::class, 'walk'))->invoke($this->validator, new DtoValidationRecord());
        $this->assertInstanceOf(DtoValidationWalk::class, $walk);

        $this->assertCount(self::CAP, $walk->validateConstraints('f', $value, $schema, 0));
    }

    /**
     * A keyword whose members fail one by one, beside a keyword that comes after it in the walk and fails as
     * well: the walk stops at the cap, so the second keyword is never reached.
     *
     * @return iterable<string, array{mixed, array<string, mixed>}>
     */
    public static function cappedMemberLoops(): iterable
    {
        $keys = [];
        for ($index = 0; $index < self::CAP + 50; $index++) {
            $keys['k' . $index] = 'x';
        }
        $object = (object)$keys;
        $list = array_fill(0, self::CAP + 50, 'x');
        $later = ['dependentRequired' => ['k0' => ['absent']]];

        yield 'patternProperties' => [$object, ['type' => 'object', 'patternProperties' => ['^k' => ['type' => 'integer']], 'propertyNames' => ['maxLength' => 1]]];
        yield 'propertyNames' => [$object, ['type' => 'object', 'propertyNames' => ['maxLength' => 1], 'additionalProperties' => false]];
        yield 'additionalProperties false' => [$object, ['type' => 'object', 'additionalProperties' => false, ...$later]];
        yield 'additionalProperties schema' => [$object, ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], ...$later]];
        yield 'unevaluatedProperties false' => [$object, ['type' => 'object', 'unevaluatedProperties' => false]];
        yield 'unevaluatedProperties schema' => [$object, ['type' => 'object', 'unevaluatedProperties' => ['type' => 'integer']]];
        yield 'items' => [$list, ['type' => 'array', 'items' => ['type' => 'integer'], 'contains' => ['type' => 'integer']]];
        yield 'unevaluatedItems false' => [$list, ['type' => 'array', 'unevaluatedItems' => false]];
        yield 'unevaluatedItems schema' => [$list, ['type' => 'array', 'unevaluatedItems' => ['type' => 'integer']]];
    }

    /**
     * @param array<string, mixed> $contains
     */
    #[DataProvider('containsCompositions')]
    public function testContainsAsksTheCompositionOfEveryItem(array $contains): void
    {
        $this->assertSame(["f must contain at least 1 item(s) matching the 'contains' schema."], $this->validator->validate('f', [1, 'short'], ['type' => 'array', 'contains' => $contains]));
        $this->assertSame([], $this->validator->validate('f', [1, 12], ['type' => 'array', 'contains' => $contains]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function containsCompositions(): iterable
    {
        yield 'allOf' => [['allOf' => [['type' => 'integer'], ['minimum' => 10]]]];
        yield 'oneOf' => [['oneOf' => [['type' => 'integer', 'minimum' => 10], ['type' => 'string', 'minLength' => 10]]]];
        yield 'anyOf' => [['anyOf' => [['type' => 'integer', 'minimum' => 10], ['type' => 'string', 'minLength' => 10]]]];
        yield 'if' => [['if' => ['type' => 'integer'], 'then' => ['minimum' => 10], 'else' => ['minLength' => 10]]];
    }

    public function testANullableBranchAdmitsNullThatNoOtherBranchMatches(): void
    {
        $this->assertSame([], $this->validator->validate('f', null, ['oneOf' => [['type' => 'string', 'nullable' => true], ['type' => 'integer']]]));
    }

    public function testTheUnionsAddTheirRefusalsToTheOnesBeforeThem(): void
    {
        $this->assertSame(
            ['f must be greater than or equal to 5.', 'f does not match any oneOf branch (expected string, got integer).'],
            $this->validator->validate('f', 1, ['allOf' => [['minimum' => 5]], 'oneOf' => [['type' => 'string']]]),
        );
    }

    public function testTooManyItemsIsTheOnlyRefusalOfAnArrayThatIsTooLong(): void
    {
        $this->assertSame(
            ['f must contain at most 2 items.'],
            $this->validator->validate('f', [1, 2, 3], ['type' => 'array', 'minItems' => 5, 'maxItems' => 2]),
        );
    }

    public function testAContainsCheckThatCouldNotFinishIsReported(): void
    {
        [$deep, $value] = [['type' => 'integer'], 1];
        for ($level = 0; $level < self::DEPTH; $level++) {
            [$deep, $value] = [['allOf' => [$deep]], $value];
        }

        $errors = $this->validator->validate('f', [$value], ['type' => 'array', 'contains' => $deep]);

        $this->assertNotSame([], array_filter($errors, static fn(string $error): bool => str_contains($error, self::TOO_DEEP)));
    }

    public function testEveryItemTheContainsCheckCouldNotFinishIsReportedOnce(): void
    {
        $deep = ['type' => 'integer'];
        for ($level = 0; $level < self::DEPTH; $level++) {
            $deep = ['allOf' => [$deep]];
        }

        $errors = $this->validator->validate('f', [1, 1], ['type' => 'array', 'uniqueItems' => true, 'contains' => ['allOf' => [$deep, $deep]]]);

        $this->assertSame('f must contain unique items.', $errors[0]);
        $tooDeep = array_values(array_filter($errors, static fn(string $error): bool => str_contains($error, self::TOO_DEEP)));
        $this->assertCount(2, $tooDeep);
        $this->assertStringStartsWith('f.0 ', $tooDeep[0]);
        $this->assertStringStartsWith('f.1 ', $tooDeep[1]);
    }

    public function testARequiredPropertyAfterOneTheDirectionLeavesOutIsStillRequired(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['ro' => ['readOnly' => true], 'wo' => ['writeOnly' => true], 'b' => []],
            'required' => ['ro', 'wo', 'b'],
        ];

        $this->assertSame(['f.wo is required.', 'f.b is required.'], $this->validator->validate('f', new stdClass(), $schema));
        $this->assertSame(['f.ro is required.', 'f.b is required.'], $this->validator->judgingAResponse()->validate('f', new stdClass(), $schema));
    }

    public function testADependencyAfterOneWhosePropertyIsAbsentIsStillApplied(): void
    {
        $value = (object)['present' => 1];

        $this->assertSame(
            ['f.x is required.'],
            $this->validator->validate('f', $value, ['dependentSchemas' => ['absent' => ['required' => ['y']], 'present' => ['required' => ['x']]]]),
        );
        $this->assertSame(
            ['f.x is required when present is present.'],
            $this->validator->validate('f', $value, ['dependentRequired' => ['absent' => ['y'], 'present' => ['x']]]),
        );
    }

    public function testTheKeywordsAfterAPassingMemberLoopAreStillAsked(): void
    {
        $this->assertSame(
            ['f has additional property "ab" which is not allowed.'],
            $this->validator->validate('f', (object)['ab' => 1], ['type' => 'object', 'propertyNames' => ['maxLength' => 5], 'additionalProperties' => false]),
        );
        $this->assertSame(
            ['f.x is required when ab is present.'],
            $this->validator->validate('f', (object)['ab' => 1], ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'dependentRequired' => ['ab' => ['x']]]),
        );
        $this->assertSame(
            ['f.x is required when ab is present.'],
            $this->validator->validate('f', (object)['ab' => 1], ['type' => 'object', 'properties' => ['ab' => []], 'additionalProperties' => false, 'dependentRequired' => ['ab' => ['x']]]),
        );
    }

    public function testAKeyPatternTheEngineGivesUpOnStopsAtTheFirstKey(): void
    {
        $verdict = $this->validator->validateReportingEngine(
            subject: 'f',
            value: (object)[str_repeat('a', 30) . '!' => 1, str_repeat('a', 31) . '!' => 1],
            constraints: ['patternProperties' => ['^(a+)+$' => ['type' => 'string']]],
        );

        $this->assertTrue($verdict['engineGaveUp']);
        $this->assertSame(['f key "' . str_repeat('a', 30) . '!" could not be checked: the regex engine gave up on pattern ^(a+)+$.'], $verdict['errors']);

        // Nothing after it is asked either: each further key could cost the same burn.
        $this->assertCount(1, $this->validator->validate(
            subject: 'f',
            value: (object)[str_repeat('a', 30) . '!' => 1, 'other' => 1],
            constraints: ['patternProperties' => ['^(a+)+$' => ['type' => 'string']], 'additionalProperties' => false],
        ));
    }

    public function testAKeyPatternPcreCannotCompileMatchesNoKey(): void
    {
        $this->assertSame([], $this->validator->validate('f', (object)['a' => 'x'], ['patternProperties' => ['(' => ['type' => 'integer']]]));
    }

    public function testANumberIsCheckedForItsBoundsAndItsFormatBoth(): void
    {
        $this->assertSame(
            ['f must be less than or equal to 10.', 'f must be within int32 range (-2147483648 to 2147483647).'],
            $this->validator->validate('f', 2 ** 40, ['maximum' => 10, 'format' => 'int32']),
        );
    }

    public function testAllFiveNumericBoundsAreCheckedTogether(): void
    {
        $bounds = ['minimum' => 10, 'maximum' => 20, 'exclusiveMinimum' => 5, 'exclusiveMaximum' => 30, 'multipleOf' => 2];
        $expected = ['f must be greater than or equal to 10.', 'f must be a multiple of 2.'];

        $this->assertSame($expected, $this->validator->validate('f', 7, $bounds));
        $this->assertSame($expected, $this->validator->validate('f', 7, array_map(strval(...), $bounds)), 'the bounds written as strings');
    }

    public function testAValueAtItsMaximumLengthIsStillMatchedAgainstThePattern(): void
    {
        $this->assertSame(['f must match pattern ^z.'], $this->validator->validate('f', 'abc', ['maxLength' => 3, 'pattern' => '^z']));
    }

    public function testLengthBoundsWrittenAsStringsAreRead(): void
    {
        $this->assertSame(['f length must be at most 3 characters.'], $this->validator->validate('f', 'abcdefg', ['minLength' => '1', 'maxLength' => '3']));
        $this->assertSame(['f length must be at least 5 characters.'], $this->validator->validate('f', 'ab', ['minLength' => '5', 'maxLength' => '9']));
    }

    /**
     * @param Closure(array<string, mixed>, mixed): array{array<string, mixed>, mixed} $wrap
     * @return list<string>
     */
    private function tooDeep(Closure $wrap, int $wraps): array
    {
        [$schema, $value] = [['type' => 'integer'], 1];
        for ($level = 0; $level < $wraps; $level++) {
            [$schema, $value] = $wrap($schema, $value);
        }

        return array_values(array_filter(
            $this->validator->validate('f', $value, $schema),
            static fn(string $error): bool => str_contains($error, self::TOO_DEEP),
        ));
    }

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $wrap
     */
    private function unevaluatedCount(string $kind, Closure $wrap, int $wraps): int
    {
        $schema = $kind === 'properties' ? ['properties' => ['a' => []]] : ['prefixItems' => [[]]];
        for ($level = 0; $level < $wraps; $level++) {
            $schema = $wrap($schema);
        }
        $schema[$kind === 'properties' ? 'unevaluatedProperties' : 'unevaluatedItems'] = false;
        $value = $kind === 'properties' ? (object)['a' => 1] : [1];

        return count(array_filter(
            $this->validator->validate('f', $value, $schema),
            static fn(string $error): bool => str_contains($error, 'unevaluated'),
        ));
    }
}
