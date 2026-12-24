<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Contract\Violation;
use OpenapiPhpDtoGenerator\Service\DtoValidationRecord;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use OpenapiPhpDtoGenerator\Service\DtoVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * `DtoVerdict` and `DtoValidationRecord` asked directly: what a verdict keeps of a failure, when it stays
 * aborted, and what the record remembers about an unfinished check. Each case pins a decision that mutation
 * testing (`infection.json5`) found no other test holding.
 */
final class VerdictAndRecordTest extends TestCase
{
    public function testAFailureWithOneViolationPerLineIsKeptLineByLine(): void
    {
        $first = new Violation(error: ValidationError::Type, subject: 'alpha');
        $second = new Violation(error: ValidationError::Required, subject: 'beta');
        $failure = new ValidationFailedException(message: "first line\nsecond line", violations: [$first, $second]);

        $refusals = DtoVerdict::ofFailure(failure: $failure, aborted: false)->refusals();

        $this->assertSame([['message' => 'first line', 'violation' => $first], ['message' => 'second line', 'violation' => $second]], $refusals);
        $this->assertSame(
            [['message' => 'first line', 'violation' => $first], ['message' => 'second line', 'violation' => $second]],
            DtoVerdict::accepted()->withFailure($failure)->refusals(),
        );
    }

    public function testAFailureWhoseViolationsDoNotPairWithItsLinesIsKeptWhole(): void
    {
        $violation = new Violation(error: ValidationError::Type, subject: 'alpha');
        $failure = new ValidationFailedException(message: "first line\nsecond line", violations: [$violation]);

        $this->assertSame(["first line\nsecond line"], DtoVerdict::ofFailure(failure: $failure, aborted: false)->messages());
        $this->assertSame(["first line\nsecond line"], DtoVerdict::ofFailure(failure: new RuntimeException("first line\nsecond line"), aborted: false)->messages());

        // Line by line here, but without a violation each: the lines are read off.
        $lines = DtoVerdict::accepted()->withFailure($failure)->refusals();
        $this->assertSame(['first line', 'second line'], array_column($lines, 'message'));
        $this->assertNotSame($violation, $lines[0]['violation']);
    }

    public function testAFailureWithoutAViolationHasOneReadOff(): void
    {
        $refusal = DtoVerdict::ofFailure(failure: new RuntimeException('param "alpha" is required'), aborted: false)->refusals()[0];

        $this->assertInstanceOf(Violation::class, $refusal['violation']);
        $this->assertSame(ValidationError::Required, $refusal['violation']->error);
    }

    public function testAViolationKeepsANameThatSpellsATemplate(): void
    {
        $name = 'b must be of type string';
        $verdict = (new DtoValidator())->validateReportingViolations(
            subject: 'f',
            value: (object)[$name => 1],
            constraints: ['properties' => [$name => ['type' => 'string']], 'additionalProperties' => false, 'required' => ['c is required']],
        );

        $this->assertSame(
            [
                [ValidationError::Type, 'f."' . $name . '"', ['string']],
                [ValidationError::Required, 'f."c is required"', []],
            ],
            array_map(static fn(Violation $violation): array => [$violation->error, $violation->subject, $violation->params], $verdict['violations']),
        );
    }

    /**
     * The shared checks (`DtoSchemaKeywords`) write their sentence without recording it: the violation is
     * read back off it with the subject known, so a name that spells a template stays the subject.
     *
     * @param array<string, mixed> $schema
     * @param list<string> $params
     */
    #[DataProvider('sharedChecksBesideTemplateWords')]
    public function testASharedCheckKeepsANameThatSpellsATemplate(string $name, mixed $value, array $schema, ValidationError $error, array $params): void
    {
        $verdict = (new DtoValidator())->validateReportingViolations(
            subject: 'f',
            value: (object)[$name => $value],
            constraints: ['properties' => [$name => $schema]],
        );

        $this->assertSame(
            [[$error, 'f."' . $name . '"', $params]],
            array_map(static fn(Violation $violation): array => [$violation->error, $violation->subject, $violation->params], $verdict['violations']),
        );
    }

    /**
     * @return iterable<string, array{string, mixed, array<string, mixed>, ValidationError, list<string>}>
     */
    public static function sharedChecksBesideTemplateWords(): iterable
    {
        yield 'maxLength' => ['e length must be at most 3 characters', 'abcd', ['type' => 'string', 'maxLength' => 3], ValidationError::MaxLength, ['3']];
        yield 'minLength' => ['e length must be at least 3 characters', 'ab', ['type' => 'string', 'minLength' => 3], ValidationError::MinLength, ['3']];
        yield 'pattern' => ['e must match pattern x', 'ab', ['type' => 'string', 'pattern' => '^z'], ValidationError::Pattern, ['^z']];
        yield 'format' => ['e must match format x', 'ab', ['type' => 'string', 'format' => 'email'], ValidationError::Format, ['email']];
        yield 'enum' => ['e must be one of: x', 'ab', ['enum' => ['x']], ValidationError::NotInEnum, ['"x"']];
        yield 'const' => ['e must equal x', 'ab', ['const' => 'x'], ValidationError::NotConst, ['"x"']];
        yield 'maximum' => ['e must be less than or equal to 3', 4, ['type' => 'integer', 'maximum' => 3], ValidationError::Maximum, ['3']];
    }

    public function testAnAbortedFailureStaysAbortedAndARefusedOneDoesNot(): void
    {
        $aborted = DtoVerdict::ofFailure(failure: new RuntimeException('gave up'), aborted: true);
        $refused = DtoVerdict::ofFailure(failure: new RuntimeException('wrong'), aborted: false);

        $this->assertTrue($aborted->aborted());
        $this->assertTrue($aborted->refuses());
        $this->assertFalse($refused->aborted());
        $this->assertTrue($refused->refuses());

        $this->assertTrue($aborted->withSentence('one more')->aborted());
        $this->assertFalse($refused->withSentence('one more')->aborted());
        $this->assertTrue($aborted->withFailure(new RuntimeException('more'))->aborted());
        $this->assertFalse($refused->withFailure(new RuntimeException('more'))->aborted());
    }

    public function testASentenceIsAddedToTheFailuresAlreadyThere(): void
    {
        $verdict = DtoVerdict::ofFailure(failure: new RuntimeException('first'), aborted: false)->withSentence('second');

        $this->assertSame(['first', 'second'], $verdict->messages());
    }

    public function testAMultiLineFailureLosesItsSingleViolationWhenCombined(): void
    {
        $violation = new Violation(error: ValidationError::Type, subject: 'unrelated');
        $single = DtoVerdict::ofJudge(refusals: [['message' => 'one line', 'violation' => $violation]], engineGaveUp: false);
        $multi = DtoVerdict::ofJudge(refusals: [['message' => "line a\nline b", 'violation' => $violation]], engineGaveUp: false);

        $this->assertSame($violation, DtoVerdict::accepted()->with($single, prefix: 'p: ')->refusals()[0]['violation']);
        $combined = DtoVerdict::accepted()->with($multi, prefix: 'p: ')->refusals();
        $this->assertSame(['p: line a', 'p: line b'], array_column($combined, 'message'));
        $this->assertNotSame($violation, $combined[0]['violation']);
        $this->assertNotSame($violation, $combined[1]['violation']);
    }

    public function testKeepingFiltersIntoAListAndAcceptsWhenNothingIsKept(): void
    {
        $verdict = DtoVerdict::ofJudge(
            refusals: [
                ['message' => 'drop me', 'violation' => null],
                ['message' => 'keep me', 'violation' => null],
            ],
            engineGaveUp: false,
        );

        $kept = $verdict->keeping(static fn(array $refusal): bool => $refusal['message'] === 'keep me');
        $this->assertSame(['keep me'], $kept->messages());
        $this->assertSame([0], array_keys($kept->refusals()));

        $this->assertFalse(DtoVerdict::notApplied()->keeping(static fn(): bool => true)->applied(), 'nothing to keep of a verdict never asked');

        $none = $verdict->keeping(static fn(): bool => false);
        $this->assertTrue($none->accepts());
        $this->assertFalse($none->refuses());
    }

    public function testTheSharedVerdictsAreSharedInstances(): void
    {
        $this->assertSame(DtoVerdict::notApplied(), DtoVerdict::notApplied());
        $this->assertSame(DtoVerdict::accepted(), DtoVerdict::accepted());
    }

    public function testTheExceptionSkipsARepeatedLineAndKeepsTheOnesAfterIt(): void
    {
        $exception = DtoVerdict::exceptionOf([
            ['message' => 'alpha is wrong', 'violation' => new Violation(error: ValidationError::Type, subject: 'alpha')],
            ['message' => 'alpha is wrong', 'violation' => new Violation(error: ValidationError::Type, subject: 'alpha')],
            ['message' => '', 'violation' => new Violation(error: ValidationError::Type, subject: 'empty')],
            ['message' => 'beta is wrong', 'violation' => new Violation(error: ValidationError::Type, subject: 'beta')],
        ]);

        $this->assertSame("Alpha is wrong.\nBeta is wrong.", $exception->getMessage());
        $this->assertCount(2, $exception->violations());
    }

    public function testTheReportDropsEmptyAndRepeatedLines(): void
    {
        $this->assertSame("Alpha.\nBeta.", DtoVerdict::reportOf(['alpha', '', 'beta', 'alpha']));
    }

    public function testAnUnfinishedCheckIsNotAGiveUpUnlessSaidSo(): void
    {
        $record = new DtoValidationRecord();

        $record->unfinished('could not finish');
        $this->assertFalse($record->gaveUpOn('could not finish'));
        $this->assertFalse($record->engineGaveUp(['could not finish']));
        $this->assertSame(['could not finish'], $record->incompleteVerdict(['a plain refusal', 'could not finish']));
        $this->assertFalse($record->gaveUpOn('never recorded'));

        $record->unfinished('the engine gave up', engineGaveUp: true);
        $record->unfinished('the engine gave up');
        $this->assertTrue($record->gaveUpOn('the engine gave up'), 'a give-up is not forgotten when the check is recorded again');
        $this->assertTrue($record->engineGaveUp(['a plain refusal', 'the engine gave up']));
    }
}
