<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use OpenapiPhpDtoGenerator\Contract\ValidationError;

use function in_array;
use function is_float;
use function is_int;
use function is_string;
use function mb_strlen;
use function preg_last_error;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;

/**
 * The keywords of a number and a string: the numeric bounds and formats, the length bounds, `pattern` and the
 * string formats — and the one way a document pattern is matched, against a value or an object key.
 *
 * @internal
 */
final class DtoScalarKeywords
{
    /**
     * How a check that `preg_match()` could not finish reads: the subject exhausted the backtrack limit,
     * the recursion limit or the JIT stack. Not a mismatch — the engine gave no answer — so every
     * keyword that turns "has errors" into "did not match" must treat it as unfinished, and a container
     * stops checking its other members once one has hit it: each further item would burn the whole
     * limit again.
     */
    public const string PATTERN_GAVE_UP = 'the regex engine gave up on pattern';

    /** The `preg_last_error()` codes that mean "out of resources", not "bad pattern" or "bad input". */
    private const array PREG_RESOURCE_ERRORS = [PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR];

    /** The keywords `DtoSchemaKeywords::numericErrors()` reads. */
    private const array NUMERIC_BOUND_KEYWORDS = ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'];

    /**
     * Delimited schema patterns, by pattern, translated once per validator. Only patterns the DOCUMENT
     * wrote come through here — a finite set — never a value being validated, so the cache cannot grow
     * with traffic.
     *
     * @var array<string, string>
     */
    private array $schemaRegexCache = [];

    /**
     * The numeric bounds and the numeric `format` of an integer or a float.
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    public function validateNumber(string $subject, int|float $scalar, array $constraints): array
    {
        $errors = [];
        // One pass over the five bounds: is any there, and are they all canonical already (a generated
        // DTO's always are)? A raw schema handed to `validate()` is read in the canonical form first —
        // a bound written as a string, a 3.0 boolean `exclusiveMinimum` — the one spelling the shared
        // check reads.
        $hasBound = false;
        $canonical = true;
        foreach (self::NUMERIC_BOUND_KEYWORDS as $keyword) {
            $bound = $constraints[$keyword] ?? null;
            if ($bound !== null) {
                $hasBound = true;
                $canonical = $canonical && (is_int($bound) || is_float($bound));
            }
        }
        if ($hasBound) {
            // Passed WITHOUT a float cast: an integer beyond 2^53 loses its identity as a float, so
            // `maximum: 9007199254740992` accepted `9007199254740993` — the two are one float.
            $errors = [...$errors, ...DtoSchemaKeywords::numericErrors(
                subject: $subject,
                value: $scalar,
                schema: $canonical ? $constraints : DtoSchemaKeywords::withCanonicalNumbers($constraints, self::NUMERIC_BOUND_KEYWORDS),
            )];
        }

        if (is_string($constraints['format'] ?? null)) {
            $errors = [...$errors, ...DtoSchemaKeywords::validateNumericFormat(subject: $subject, value: $scalar, format: $constraints['format'])];
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    public function validateString(DtoValidationRecord $record, string $subject, string $value, array $constraints): array
    {
        $length = mb_strlen($value);
        $errors = [];
        $minLength = $constraints['minLength'] ?? null;
        $maxLength = $constraints['maxLength'] ?? null;
        if ($minLength !== null || $maxLength !== null) {
            // Integers, as a generated DTO always writes them, need no canonical step.
            if (!is_int($minLength ?? 0) || !is_int($maxLength ?? 0)) {
                $constraints = DtoSchemaKeywords::withCanonicalNumbers($constraints, ['minLength', 'maxLength']);
                $maxLength = DtoSchemaKeywords::intConstraint($constraints['maxLength'] ?? null);
            }
            // Recorded with their subject: a name that spells a template stays the subject.
            $errors = DtoSchemaKeywords::lengthErrors($subject, $length, $constraints);
            if ($errors !== []) {
                $record->sharedCheckErrors(messages: $errors, subject: $subject);
            }
        }

        // A value already too long is refused, and the length was the cheap question: running a
        // document pattern over it as well let a long value buy a full backtrack-limit burn.
        $tooLong = is_int($maxLength) && $length > $maxLength;
        if (!$tooLong && is_string($pattern = $constraints['pattern'] ?? null) && $pattern !== '') {
            $match = $this->matchPattern(pattern: $pattern, subject: $value);

            if ($match === null) {
                // preg_match() fails for a broken schema pattern, for invalid UTF-8 in the subject
                // (the `u` modifier) and for a subject the engine ran out of resources on — blame
                // the right side.
                $errors[] = match (true) {
                    preg_last_error() === PREG_BAD_UTF8_ERROR => $record->unfinished($record->violation(ValidationError::InvalidUtf8, $subject)),
                    in_array(preg_last_error(), self::PREG_RESOURCE_ERRORS, true) => $record->unfinished(
                        message: $record->violation(ValidationError::NotChecked, $subject, [self::PATTERN_GAVE_UP, $pattern]),
                        engineGaveUp: true,
                    ),
                    default => $record->violation(ValidationError::InvalidPattern, $subject, [$pattern]),
                };
            } elseif (!$match) {
                $errors[] = $record->violation(ValidationError::Pattern, $subject, [$pattern]);
            }
        }

        $format = $constraints['format'] ?? null;
        if (is_string($format) && !DtoSchemaKeywords::isValidStringFormat($value, $format)) {
            $errors[] = $record->violation(ValidationError::Format, $subject, [$format]);
        }

        return $errors;
    }

    /**
     * A document pattern against one subject: true or false, or null when `preg_match()` failed —
     * `preg_last_error()` then says why. The warning an uncompilable pattern raises is swallowed;
     * the caller reports it.
     */
    private function matchPattern(string $pattern, string $subject): ?bool
    {
        $regex = $this->schemaRegex($pattern);
        set_error_handler(static fn(): bool => true);
        try {
            $match = preg_match($regex, $subject);
        } finally {
            restore_error_handler();
        }

        return $match === false ? null : $match === 1;
    }

    public function keyMatchesPattern(string $key, string $pattern): ?bool
    {
        $match = $this->matchPattern(pattern: $pattern, subject: $key);
        // A pattern PCRE cannot compile matches no key, as it always has; only a key the engine ran
        // out of resources on is left undecided. That one used to read as "no match" too, so its value
        // skipped the very schema the pattern guarded.
        if ($match === null && !in_array(preg_last_error(), self::PREG_RESOURCE_ERRORS, true)) {
            return false;
        }

        return $match;
    }

    /**
     * {@see DtoSchemaKeywords::delimitPattern()} for a `pattern` the document wrote, translated once per validator.
     */
    private function schemaRegex(string $pattern): string
    {
        return $this->schemaRegexCache[$pattern] ??= DtoSchemaKeywords::delimitPattern($pattern);
    }
}
