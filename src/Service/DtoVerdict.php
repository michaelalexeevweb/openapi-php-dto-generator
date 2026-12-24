<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use Closure;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Contract\Violation;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function preg_match;
use function sprintf;
use function str_starts_with;

/**
 * What judging a value came to — of one value, or of a whole call over many:
 *
 * - NOT APPLIED: there was nothing to judge it by (a scalar, a class generated without a wire schema, a
 *   null the caller allows); it is judged as it is built;
 * - ACCEPTED: judged, and nothing failed — the only outcome that lets a value through unjudged after;
 * - REFUSED: judged, and these failures;
 * - ABORTED: refused, and the judging did not finish — the regex engine gave up on a check. A list stops
 *   at it: each further member would burn the backtrack limit again.
 *
 * A verdict cut to {@see MAX_REPORTED_FAILURES} or aborted is never ACCEPTED: only a judge that found
 * nothing gives that. Each failure is kept as data — the sentence and, where the judge recorded one, its
 * {@see Violation} — and turned into text once, by {@see report()} or {@see exception()}, at the outermost
 * level.
 *
 * @internal
 */
final class DtoVerdict
{
    /**
     * How many failures one call reports — every refusal of the runtime services, the validator's
     * (`DtoValidator`) and the deserializer's alike. A list stops judging its members once it holds this many:
     * the value is refused either way (5.3.14).
     */
    public const int MAX_REPORTED_FAILURES = 100;

    private const string NOT_APPLIED = 'not applied';

    private const string ACCEPTED = 'accepted';

    private const string REFUSED = 'refused';

    private const string ABORTED = 'aborted';

    /**
     * The prefix a failure is finalised with when it opens with a parameter's name: the name keeps its case.
     */
    private const string NAMED_SUBJECT = 'param "';

    /**
     * The one ACCEPTED verdict and the one NOT APPLIED verdict: a verdict is immutable, and these two carry
     * nothing of the value judged — no failure, no cause — so every call shares them. A judge says one of
     * them for nearly every value, and building a new object each time was measurable on a request.
     */
    private static ?self $acceptedVerdict = null;

    private static ?self $notAppliedVerdict = null;

    /**
     * @param list<array{message: string, violation: Violation|null}> $failures
     */
    private function __construct(
        private readonly string $outcome,
        private readonly array $failures,
        private readonly ?RuntimeException $cause = null,
    ) {
    }

    public static function notApplied(): self
    {
        return self::$notAppliedVerdict ??= new self(outcome: self::NOT_APPLIED, failures: []);
    }

    public static function accepted(): self
    {
        return self::$acceptedVerdict ??= new self(outcome: self::ACCEPTED, failures: []);
    }

    /**
     * The verdict of a judge: what it refused, and whether it gave up on a check — a give-up refuses even
     * where it left no sentence.
     *
     * @param list<array{message: string, violation: Violation}> $refusals
     */
    public static function ofJudge(array $refusals, bool $engineGaveUp): self
    {
        if ($engineGaveUp) {
            return new self(outcome: self::ABORTED, failures: $refusals);
        }

        return $refusals === [] ? self::accepted() : new self(outcome: self::REFUSED, failures: $refusals);
    }

    /**
     * The verdict of a value whose building failed: the exception's sentences, with their violations where it
     * carries them one per line.
     */
    public static function ofFailure(RuntimeException $failure, bool $aborted): self
    {
        $message = $failure->getMessage();
        $violations = $failure instanceof ValidationFailedException ? $failure->violations() : [];
        $lines = explode("\n", $message);
        $failures = [];
        if ($violations !== [] && count($violations) === count($lines)) {
            foreach ($lines as $index => $line) {
                $failures[] = ['message' => $line, 'violation' => $violations[$index]];
            }
        } else {
            $failures[] = ['message' => $message, 'violation' => null];
        }

        return new self(outcome: $aborted ? self::ABORTED : self::REFUSED, failures: $failures, cause: $failure);
    }

    /** The exception building the value failed with, where that is what refused it. */
    public function cause(): ?RuntimeException
    {
        return $this->cause;
    }

    /** Whether a schema judged the value at all. */
    public function applied(): bool
    {
        return $this->outcome !== self::NOT_APPLIED;
    }

    /** Whether the value was judged and nothing failed. */
    public function accepts(): bool
    {
        return $this->outcome === self::ACCEPTED;
    }

    public function refuses(): bool
    {
        return $this->outcome === self::REFUSED || $this->outcome === self::ABORTED;
    }

    /** Whether the judging stopped before it finished: refused, and nothing after it is worth judging. */
    public function aborted(): bool
    {
        return $this->outcome === self::ABORTED;
    }

    /** Whether this verdict holds as many failures as a call reports: a list judges no further member. */
    public function full(): bool
    {
        return count($this->failures) >= self::MAX_REPORTED_FAILURES;
    }

    /**
     * The failures with a violation each: the one the judge recorded, or read off the sentence.
     *
     * @return list<array{message: string, violation: Violation}>
     */
    public function refusals(): array
    {
        return array_map(
            callback: static fn(array $failure): array => [
                'message' => $failure['message'],
                'violation' => $failure['violation'] ?? DtoServiceSupport::violationReadOff($failure['message']),
            ],
            array: $this->failures,
        );
    }

    /**
     * This verdict of a call over many values with the verdict of one more, its failures named by `$prefix`
     * (`element 3: `), line by line — only as many as the report has room for, so a value with several
     * failures cannot carry the report past its limit. A refusal or a give-up of the value is the call's.
     */
    public function with(self $value, string $prefix): self
    {
        if (!$value->refuses()) {
            return $this;
        }
        $failures = $this->failures;
        foreach ($value->failures as $failure) {
            $lines = explode("\n", $failure['message']);
            foreach ($lines as $line) {
                if (count($failures) >= self::MAX_REPORTED_FAILURES) {
                    break 2;
                }
                // Read off the line before it is prefixed: read after, `element 3: ` became part of the subject.
                $violation = count($lines) === 1 ? $failure['violation'] : null;
                $failures[] = ['message' => $prefix . $line, 'violation' => $violation ?? ($prefix === '' ? null : self::memberViolation(line: $line, prefix: $prefix))];
            }
        }

        return new self(outcome: $this->aborted() || $value->aborted() ? self::ABORTED : self::REFUSED, failures: $failures);
    }

    /**
     * The violation of one line of a member's refusal. A line that names nothing (`Expected UploadedFile but
     * got something else.`) is said of the member itself — `param "3"`, as a member's own failures are
     * (`param "3".f`) — not of `body`: every member of the list then had the same subject, and which one
     * failed was only in the message.
     */
    private static function memberViolation(string $line, string $prefix): Violation
    {
        $violation = DtoServiceSupport::violationReadOff($line);
        if ($violation->subject !== 'body' || str_starts_with($line, 'body') || preg_match('/(\d+): $/', $prefix, $position) !== 1) {
            return $violation;
        }

        return new Violation(error: $violation->error, subject: sprintf('param "%s"', $position[1]), params: $violation->params);
    }

    /**
     * This verdict with one more failure a building step reported in its own words — kept as written, a
     * sentence of several lines as one failure. Not cut here: {@see report()} cuts, once, after dropping
     * repeats, so a step that says the same thing twice does not take a place from another failure.
     */
    public function withSentence(string $message): self
    {
        return new self(
            outcome: $this->aborted() ? self::ABORTED : self::REFUSED,
            failures: [...$this->failures, ['message' => $message, 'violation' => null]],
        );
    }

    /**
     * This verdict with the failures building a value failed with: a line each, with its violation where the
     * exception carries them one per line. Not cut here, as {@see withSentence()}.
     */
    public function withFailure(RuntimeException $failure): self
    {
        $failures = $this->failures;
        foreach (self::ofFailureLines($failure) as $line) {
            $failures[] = $line;
        }

        return new self(outcome: $this->aborted() ? self::ABORTED : self::REFUSED, failures: $failures);
    }

    /**
     * This verdict and `$other`, its failures after these: refused where either is, aborted where either is.
     */
    public function joinedWith(self $other): self
    {
        if (!$other->refuses()) {
            return $this;
        }
        if (!$this->refuses()) {
            return $other;
        }

        return new self(
            outcome: $this->aborted() || $other->aborted() ? self::ABORTED : self::REFUSED,
            failures: [...$this->failures, ...$other->failures],
        );
    }

    /**
     * This verdict with the failures `$keep` keeps — those said of what was judged here, of the reading that
     * counts. A verdict none of whose failures is kept accepts: what refused belonged to the other reading.
     *
     * @param Closure(array{message: string, violation: Violation}): bool $keep
     */
    public function keeping(Closure $keep): self
    {
        if (!$this->refuses()) {
            return $this;
        }
        $kept = array_values(array_filter($this->refusals(), $keep));
        if ($kept === []) {
            return self::accepted();
        }

        return new self(outcome: $this->outcome, failures: $kept);
    }

    /**
     * The failures as they were reported, before {@see report()} finalises them.
     *
     * @return list<string>
     */
    public function messages(): array
    {
        if ($this->failures === []) {
            return [];
        }

        return array_map(static fn(array $failure): string => $failure['message'], $this->failures);
    }

    /**
     * The text of the failures: each finalised, once, at most {@see MAX_REPORTED_FAILURES} of them.
     */
    public function report(): string
    {
        return self::reportOf($this->messages());
    }

    /**
     * The lines of a building failure, each with its violation where the exception carries them one per line.
     *
     * @return list<array{message: string, violation: Violation|null}>
     */
    private static function ofFailureLines(RuntimeException $failure): array
    {
        $lines = explode("\n", $failure->getMessage());
        $violations = $failure instanceof ValidationFailedException ? $failure->violations() : [];
        $paired = $violations !== [] && count($violations) === count($lines);
        $failures = [];
        foreach ($lines as $index => $line) {
            $failures[] = ['message' => $line, 'violation' => $paired ? $violations[$index] : null];
        }

        return $failures;
    }

    /**
     * The exception a judged value is refused with: every sentence on a line of its own, once, and its
     * violation beside it — the message and `violations()` stay one per failure, in the same order.
     */
    public function exception(?Throwable $previous = null): ValidationFailedException
    {
        return self::exceptionOf(refusals: $this->refusals(), previous: $previous);
    }

    /**
     * {@see exception()} of refusals already in hand.
     *
     * @param list<array{message: string, violation: Violation}> $refusals
     */
    public static function exceptionOf(array $refusals, ?Throwable $previous = null): ValidationFailedException
    {
        // Keyed by the sentence: searched as a list, every refusal was compared with all before it.
        $lines = [];
        $violations = [];
        foreach ($refusals as $refusal) {
            $line = DtoServiceSupport::finalizeMessage($refusal['message'], self::NAMED_SUBJECT);
            if ($line === '' || array_key_exists($line, $lines)) {
                continue;
            }
            $lines[$line] = true;
            $violations[] = $refusal['violation'];
            if (count($violations) >= self::MAX_REPORTED_FAILURES) {
                break;
            }
        }

        return new ValidationFailedException(
            message: implode("\n", array_map(strval(...), array_keys($lines))),
            violations: $violations,
            previous: $previous,
        );
    }

    /**
     * The message of a refusal made of plain sentences: each finalised, once, at most
     * {@see MAX_REPORTED_FAILURES} of them — the cut made last, so no way of collecting them can list more.
     *
     * @param array<string> $messages
     */
    public static function reportOf(array $messages): string
    {
        return implode("\n", array_slice(
            array: array_values(array_unique(array_filter(DtoServiceSupport::finalizeMessages($messages, self::NAMED_SUBJECT)))),
            offset: 0,
            length: self::MAX_REPORTED_FAILURES,
        ));
    }
}
