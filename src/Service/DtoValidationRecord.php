<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\Violation;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function count;
use function sprintf;

/**
 * What one validation found, kept for that one call only: {@see DtoValidator::validateReportingViolations()} makes
 * a new record each time, so a validation run inside another leaves the outer one's record as it found it. Every
 * failure is the sentence the walk compares, removes duplicates of and counts; the record keeps the violation each
 * sentence reports and the checks that could not be finished, and answers whether a container stops walking.
 *
 * @internal
 */
final class DtoValidationRecord
{
    /**
     * How many failures one validation reports. A container stops walking its members once it holds
     * this many, and the list a validation returns is cut to it: the value is refused either way, and
     * a request of a hundred thousand wrong members would otherwise pay a message, a path and a
     * violation for each — seconds of work bought with a megabyte (5.3.14). Below it nothing changes:
     * every failure is reported, in the order it always was.
     */
    public const int MAX_REPORTED_ERRORS = DtoVerdict::MAX_REPORTED_FAILURES;

    /**
     * Every check of the running validation that could not be finished, by the message that reports
     * it — mapped to whether the regex engine gave up (the other kinds: the depth limit, an equality
     * walk past its limits, invalid UTF-8 the match never ran on). Recorded where the check fails, and
     * the only thing {@see incompleteVerdict()} and {@see engineGaveUp()} consult: they used to search
     * the message TEXT for the phrase, and a message carries the member names the request chose, so a
     * map key spelling the phrase turned an ordinary mismatch into a give-up and stopped an `anyOf`
     * before the sibling that matched. A request cannot write into this map.
     *
     * @var array<string, bool>
     */
    private array $unfinishedChecks = [];

    /**
     * Each failure one call of {@see DtoValidator::validateReportingEngine()} reported, by the sentence it was reported with
     * in the default words — see {@see violation()}.
     *
     * @var array<string, Violation>
     */
    private array $violationsByMessage = [];

    /**
     * The subject of each sentence a shared check (`DtoSchemaKeywords`) wrote in the running validation,
     * by sentence — see {@see sharedCheckError()}. Its violation is read off only for a sentence that is
     * reported in the end; read off where it was written, every wrong member of a list cost a regex per
     * message template.
     *
     * @var array<string, string>
     */
    private array $sharedCheckSubjects = [];

    /**
     * A failure, reported in the default words and recorded for {@see DtoValidator::validateReportingViolations()}: the
     * sentence is what the walk compares, removes duplicates of and counts, as it always did.
     *
     * @param list<string|int|float> $params the values the sentence names after the subject, in its order
     */
    public function violation(ValidationError $error, string $subject, array $params = []): string
    {
        $violation = new Violation(error: $error, subject: $subject, params: array_map(strval(...), $params));
        $message = (string)$violation;
        // A sentence a shared check wrote first stays the one read off it, as it was recorded then.
        if (!array_key_exists($message, $this->sharedCheckSubjects)) {
            $this->violationsByMessage[$message] ??= $violation;
        }

        return $message;
    }

    public function recordedViolation(string $message): ?Violation
    {
        $recorded = $this->violationsByMessage[$message] ?? null;
        if ($recorded !== null || !array_key_exists($message, $this->sharedCheckSubjects)) {
            return $recorded;
        }

        return $this->violationsByMessage[$message] = DtoServiceSupport::violationReadOff($message, $this->sharedCheckSubjects[$message]);
    }

    /**
     * Whether a container stops walking its members here: the regex engine gave up on the member just
     * checked — each further one would burn the whole limit again — or the container holds as many
     * failures as a validation reports ({@see MAX_REPORTED_ERRORS}).
     *
     * @param array<string> $errors the container's failures so far, the member's among them
     * @param array<string> $memberErrors
     */
    public function stopsTheWalk(array $errors, array $memberErrors): bool
    {
        return count($errors) >= self::MAX_REPORTED_ERRORS || $this->engineGaveUp($memberErrors);
    }

    /**
     * The failures a shared check (`DtoSchemaKeywords`) wrote about `$subject`, each recorded as the
     * violation it reports — read off with the subject known. The equality limit is no verdict: it is
     * recorded as a check that could not be finished, as every other one is.
     *
     * @param array<int, string> $messages
     * @return array<int, string>
     */
    public function sharedCheckErrors(array $messages, string $subject): array
    {
        foreach ($messages as $message) {
            $this->sharedCheckError(message: $message, subject: $subject);
        }

        return $messages;
    }

    public function sharedCheckError(string $message, string $subject): string
    {
        if (!array_key_exists($message, $this->violationsByMessage)) {
            $this->sharedCheckSubjects[$message] ??= $subject;
        }
        // The one sentence that is no verdict, compared as written: no read-off to learn it.
        if ($message === sprintf(ValidationError::EqualityLimit->template(), $subject)) {
            $this->unfinished($message);
        }

        return $message;
    }

    /**
     * The errors that say a subschema was NOT checked to the end — the depth limit, an equality walk
     * that could not finish, a pattern PCRE could not run on the value. Where a keyword turns "has errors" into "did not match" (`not`, `if`, a
     * `oneOf` count, `contains`), these must not: an unfinished check is not a verdict.
     *
     * @param array<string> $errors
     * @return array<string>
     */
    public function incompleteVerdict(array $errors): array
    {
        // A pattern that could not run has no verdict either: `not: {pattern}` passed a value the
        // engine gave up on, and `if: {pattern}` sent it to `else`. Invalid UTF-8 in the value is the
        // same kind of failure — the match never ran on it. A pattern PCRE cannot COMPILE is
        // deliberately NOT recorded: that is the document's, the same for every value, and it stays a
        // failed branch (a sibling decides, `not` holds, `if` takes `else`), as it was before run-time
        // failures refused and as the emitted interpreter treats it.
        return array_values(array_filter(
            array: $errors,
            callback: fn(string $error): bool => array_key_exists($error, $this->unfinishedChecks),
        ));
    }

    /**
     * Records `$message` as a check that could not be finished — see {@see $unfinishedChecks} — and
     * returns it, to be reported like any other error.
     */
    public function unfinished(string $message, bool $engineGaveUp = false): string
    {
        // A message already recorded as a give-up stays one.
        $this->unfinishedChecks[$message] = $engineGaveUp || ($this->unfinishedChecks[$message] ?? false);

        return $message;
    }

    /**
     * Whether a member's errors say the regex engine gave up on it. A container stops at that member:
     * the request is refused either way, and the next member would cost the same burn again.
     *
     * @param array<string> $errors
     */
    public function engineGaveUp(array $errors): bool
    {
        foreach ($errors as $error) {
            if ($this->unfinishedChecks[$error] ?? false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$error` is a check the regex engine gave up on — see {@see $unfinishedChecks}.
     */
    public function gaveUpOn(string $error): bool
    {
        return $this->unfinishedChecks[$error] ?? false;
    }
}
