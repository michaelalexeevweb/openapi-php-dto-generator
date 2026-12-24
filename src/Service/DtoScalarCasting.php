<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use BackedEnum;
use DateTimeImmutable;
use DateTimeZone;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use ReflectionClass;
use RuntimeException;
use stdClass;
use UnitEnum;

use function array_is_list;
use function array_key_exists;
use function array_map;
use function class_exists;
use function enum_exists;
use function floor;
use function gettype;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function json_encode;
use function ltrim;
use function preg_match;
use function preg_replace_callback;
use function sprintf;
use function strcmp;
use function strlen;
use function strtolower;

/**
 * The leaves of the deserializer's cast: a scalar, an enum case or a date read off one value, by the rules of
 * the source it came from — JSON carries its own types, a parameter's text is read as the type it spells —
 * and the sentences a value is refused with. Holds no state of a request.
 *
 * @internal
 */
final class DtoScalarCasting
{
    /**
     * Enum cases cache to avoid repeated reflection per castToEnum call.
     * Key: enum class-string → list of UnitEnum cases
     *
     * @var array<class-string, list<UnitEnum>>
     */
    private static array $enumCasesCache = [];

    /**
     * A null value: let through where the schema (a JSON body) or the declared type (any other source)
     * admits it, refused otherwise.
     */
    public function refuseNullUnlessAllowed(
        string $paramPath,
        string $typeName,
        string $source,
        bool $allowsNull,
        bool $schemaAllowsNull,
    ): void {
        if ($source === 'json') {
            // Explicit null in JSON body: only allowed if schema declares nullable: true
            if ($schemaAllowsNull) {
                return;
            }
            throw new RuntimeException(DtoServiceSupport::finalizeMessage(
                message: sprintf('param "%s" expects %s, got null', $paramPath, self::typeAsTheClientReadsIt($typeName)),
                subject: 'param "',
            ));
        }
        if ($allowsNull) {
            return;
        }
        throw new RuntimeException(
            message: sprintf('Cannot cast null to non-nullable type %s.', self::typeAsTheClientReadsIt($typeName)),
        );
    }

    /**
     * A type as a refusal names it: a PHP type or a class PHP ships (`int`, `DateTimeImmutable`) by its name,
     * a class of the application by what the client sends for it — `enum`, `object` — and never by its name,
     * which is the server's vocabulary (5.3.7).
     */
    private static function typeAsTheClientReadsIt(string $typeName): string
    {
        if (enum_exists($typeName)) {
            return 'enum';
        }
        if (!class_exists($typeName) && !interface_exists($typeName)) {
            return $typeName;
        }

        return (new ReflectionClass($typeName))->isInternal() ? $typeName : 'object';
    }

    /**
     * An integer of a JSON value, read strictly.
     */
    public function castJsonInt(mixed $value, string $paramPath): int
    {
        // Strict still means "an integer per the spec": JSON Schema 2020-12 §6.1.1 counts a
        // number with a zero fractional part as one, and PHP decodes `42.0` to a float. A real
        // fractional part, an out-of-range magnitude and a numeric STRING are all still refused.
        if (!is_int($value) && !(is_float($value) && $this->isStrictIntValue($value))) {
            // An integer too large for PHP arrives as a float, so the type message would
            // answer "expects int, got float" to someone who did send an integer. Say what
            // actually happened instead; a float with a real fractional part keeps the
            // type message, because there the type IS the problem.
            throw new RuntimeException(
                message: is_float($value) && is_finite($value) && floor($value) === $value
                    // Finalized as every other refusal of this class is: with its full stop.
                    ? $this->finalizeParamMessage(sprintf(
                        'param "%s" must be within integer range (%s to %s), got %s',
                        $paramPath,
                        (string)PHP_INT_MIN,
                        (string)PHP_INT_MAX,
                        // `%.0F` writes no decimal point, so every trailing zero is significant: 1e20 is
                        // `100000000000000000000`, not `1`.
                        sprintf('%.0F', $value),
                    ))
                    : $this->expectsTypeMessage(paramPath: $paramPath, expectedType: 'int', value: $value),
            );
        }

        return (int)$value;
    }

    /**
     * A number of a JSON value, read strictly.
     */
    public function castJsonFloat(mixed $value, string $paramPath): float
    {
        if (!is_float($value) && !is_int($value)) {
            throw new RuntimeException(
                message: $this->expectsTypeMessage(paramPath: $paramPath, expectedType: 'float', value: $value),
            );
        }
        // `1e400` decodes to INF, which toJson() cannot write back: a bad request, not a 500.
        if (is_float($value) && !is_finite($value)) {
            throw new RuntimeException(
                message: $this->finalizeParamMessage("param \"{$paramPath}\" must be a finite number"),
            );
        }
        return (float)$value;
    }

    /**
     * A number of a value carried as text: a path, query, header, cookie or form value.
     */
    public function castTextFloat(mixed $value, string $paramPath): float
    {
        if ((is_float($value) || is_string($value)) && is_numeric($value) && !is_finite((float)$value)) {
            throw new RuntimeException(
                message: $this->finalizeParamMessage("param \"{$paramPath}\" must be a finite number"),
            );
        }
        if (!$this->isStrictFloatValue($value)) {
            throw new RuntimeException(
                message: $this->expectsTypeMessage(paramPath: $paramPath, expectedType: 'float', value: $value),
            );
        }

        return (float)$value;
    }

    /**
     * A boolean of a value carried as text: a path, query, header, cookie or form value.
     */
    public function castTextBool(mixed $value, string $paramPath): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $lower = strtolower($value);
            if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
            throw new RuntimeException(
                message: $this->expectsTypeMessage(paramPath: $paramPath, expectedType: 'bool', value: $value),
            );
        }
        // Numeric scalars coerce (0/1 → bool) to match the lenient string handling above.
        // Arrays, objects and other non-scalars are NOT booleans — reject instead of the
        // silent (bool) cast, which would turn e.g. a multi-value form field into true.
        if (is_int($value) || is_float($value)) {
            return (bool)$value;
        }
        throw new RuntimeException(
            message: $this->expectsTypeMessage(paramPath: $paramPath, expectedType: 'bool', value: $value),
        );
    }

    public function prependParamPath(string $message, string $prefix): string
    {
        // Both spellings carry a subject: `param "x" expects int` and `Required parameter "x" not found
        // in request.` — a nested DTO's message named the bare key, so a missing `discriminator.id`
        // read exactly like a missing root `id`. A closed object's `Unknown property "x"` too: without
        // the path, a stray key in `closed` or in the second item of a list read as one at the root.
        return preg_replace_callback(
            pattern: '/\b(param|parameter|Unknown property) "([^"]+)"/i',
            callback: static fn(array $m): string => sprintf('%s "%s.%s"', $m[1], $prefix, $m[2]),
            subject: $message,
        ) ?? $message;
    }

    /**
     * Parses a date/time string strictly according to the schema format.
     * Rejects empty strings and strings that don't match the expected format.
     */
    public function parseDateTimeStrict(string $value, string $paramPath, ?string $temporalFormat): DateTimeImmutable
    {
        if ($value === '') {
            $hint = $this->temporalFormatHint($temporalFormat);
            throw new RuntimeException(
                message: $this->finalizeParamMessage("param \"{$paramPath}\" expects a valid date{$hint}, got empty string"),
            );
        }

        // date or date-time: a value in the date shape is the date branch, anything else must be a date-time.
        if ($temporalFormat === DtoClassMetadata::FORMAT_DATE_OR_DATE_TIME) {
            // In UTC: the union goes back out as a date-time, and a date read in the server's zone came
            // back as a different instant on every server — `+09:00` under Asia/Tokyo.
            $dt = DateTimeImmutable::createFromFormat('Y-m-d|', $value, new DateTimeZone('UTC'));
            if ($dt !== false && $dt->format('Y-m-d') === $value) {
                return $dt;
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
                throw new RuntimeException(
                    message: $this->finalizeParamMessage(
                        message: "param \"{$paramPath}\" expects a date in Y-m-d format or a valid date-time"
                        . " (e.g. 2026-03-10 or 2026-03-10T12:00:00+00:00), got \"{$value}\"",
                    ),
                );
            }
        }

        // date format: only Y-m-d
        if ($temporalFormat === 'Y-m-d') {
            // One reader with the validator, zone-free (`DtoServiceSupport::parseDate()`).
            $dt = DtoServiceSupport::parseDate($value);
            if ($dt === null) {
                throw new RuntimeException(
                    message: $this->finalizeParamMessage(
                        message: "param \"{$paramPath}\" expects a date in Y-m-d format (e.g. 2026-03-10), got \"{$value}\"",
                    ),
                );
            }
            return $dt;
        }

        $expected = $temporalFormat === DtoClassMetadata::FORMAT_DATE_OR_DATE_TIME
            ? 'a date in Y-m-d format or a valid date-time (e.g. 2026-03-10 or 2026-03-10T12:00:00+00:00)'
            : 'a valid date-time (e.g. 2026-03-10T12:00:00+00:00)';

        // One reader with the validator: a value is never taken here and refused there, or the reverse.
        $parsed = DtoServiceSupport::parseDateTime($value);
        if ($parsed !== null) {
            return $parsed;
        }

        throw new RuntimeException(
            message: $this->finalizeParamMessage("param \"{$paramPath}\" expects {$expected}, got \"{$value}\""),
        );
    }

    private function temporalFormatHint(?string $temporalFormat): string
    {
        return match ($temporalFormat) {
            'Y-m-d' => ' in Y-m-d format',
            DtoClassMetadata::FORMAT_DATE_OR_DATE_TIME => ' in Y-m-d format or a valid date-time',
            default => '-time',
        };
    }

    public function getTypeString(mixed $value): string
    {
        if ($value instanceof stdClass) {
            return 'object';
        }

        if (is_object($value)) {
            return 'object';
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return 'array';
            }

            return 'object';
        }

        return match (gettype($value)) {
            'integer' => 'int',
            'double' => 'float',
            'boolean' => 'bool',
            'NULL' => 'null',
            default => gettype($value),
        };
    }

    public function castToEnum(mixed $value, string $enumClass, ?string $paramPath = null, string $source = 'json'): UnitEnum
    {
        if (!enum_exists($enumClass)) {
            throw new RuntimeException(
                message: "Unsupported type: {$enumClass}",
            );
        }

        // Fetch and cache enum cases – avoids new ReflectionClass + cases() call on every cast.
        if (!array_key_exists($enumClass, self::$enumCasesCache)) {
            /** @var class-string<UnitEnum> $enumClass */
            $reflection = new ReflectionClass($enumClass);
            self::$enumCasesCache[$enumClass] = $reflection->getMethod('cases')->invoke(null);
        }

        /** @var list<UnitEnum> $cases */
        $cases = self::$enumCasesCache[$enumClass];

        $allowed = [];
        foreach ($cases as $case) {
            if ($case instanceof BackedEnum) {
                if ($case->value === $value) {
                    return $case;
                }
                // JSON has one number type: `1.0` is the integer 1 (JSON Schema 2020-12 §6.1.1), and
                // PHP decodes it to a float that never strict-equals the int case. A real fraction and
                // an out-of-range magnitude still match nothing.
                if (is_int($case->value) && is_float($value) && $this->isStrictIntValue($value) && (int)$value === $case->value) {
                    return $case;
                }
                // Non-JSON sources (query/path/form) deliver every value as a string, so an
                // int-backed enum case (value 1) never strict-equals the incoming "1". Allow a
                // string<->scalar match for those sources; JSON stays strict.
                if ($source !== 'json' && is_scalar($value) && (string)$case->value === (string)$value) {
                    return $case;
                }
                $allowed[] = $case->value;
            } else {
                // Pure UnitEnum: match by name only
                if ($case->name === $value) {
                    return $case;
                }
                $allowed[] = $case->name;
            }
        }

        // The validator's own sentence, its values as JSON spells them — and no enum class: the class is the
        // server's vocabulary (5.3.7). 5.3.12 and before answered `expects enum App\Dto\Role, got "admin"`.
        $allowedStr = implode(', ', array_map(
            callback: static function (int|string $allowedValue): string {
                $json = json_encode($allowedValue);

                return $json === false ? (string)$allowedValue : $json;
            },
            array: $allowed,
        ));
        if ($paramPath !== null) {
            throw new RuntimeException(
                message: DtoServiceSupport::finalizeMessage(
                    message: sprintf(ValidationError::NotInEnum->template(), "param \"{$paramPath}\"", $allowedStr),
                    subject: 'param "',
                ),
            );
        }

        $actualValue = $this->formatValueForError($value);
        throw new RuntimeException(
            message: "Invalid enum value {$actualValue}: must be one of: {$allowedStr}.",
        );
    }

    private function formatValueForError(mixed $value): string
    {
        if (is_string($value)) {
            return '"' . $value . '"';
        }

        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        return $this->getTypeString($value);
    }

    public function expectsTypeMessage(string $paramPath, string $expectedType, mixed $value): string
    {
        $actualType = is_string($value) && in_array(
            needle: $value,
            haystack: ['int', 'float', 'string', 'bool', 'array', 'object', 'null'],
            strict: true,
        )
            ? $value
            : $this->getTypeString($value);

        return DtoServiceSupport::finalizeMessage(
            message: "param \"{$paramPath}\" expects {$expectedType}, got {$actualType}",
            subject: 'param "',
        );
    }

    /**
     * The single exit for a message this class writes about a FIELD.
     *
     * `expectsTypeMessage()` above finalises the message it builds, so its `param "x" expects int,
     * got string.` has always carried the full stop the convention asks for. The messages built at
     * the other places did not, and they reach the client in the same list: `hydrateFast()` collects
     * whatever the cast closure threw and rethrows it joined by newlines, without a finalising step
     * of its own — deliberately, since a generated DTO owes nothing to the validator. So the full
     * stop is applied where the sentence is WRITTEN, and this is the one place that says how.
     *
     * The subject is passed so the leading `param "…"` keeps the spelling the document chose:
     * `finalizeMessage()` capitalises only a sentence that opens with an English word.
     */
    public function finalizeParamMessage(string $message): string
    {
        return DtoServiceSupport::finalizeMessage($message, 'param "');
    }

    public function isStrictIntValue(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }

        // JSON Schema 2020-12 §6.1.1: `integer` matches any NUMBER with a zero fractional part, so a
        // payload of `42.0` is an integer — PHP just decodes it to a float. The magnitude still has to
        // fit an int, or the cast would saturate silently.
        if (is_float($value)) {
            // The comparisons are STRICT, and that is the whole boundary. `(float)PHP_INT_MAX` is not
            // PHP_INT_MAX: 2^63-1 has no double, so the cast rounds UP to 2^63 — and `<=` therefore
            // admitted exactly the first ILLEGAL value, which `(int)` then wrapped to PHP_INT_MIN. A
            // client sent 9223372036854775808 and the DTO held -9223372036854775808, with `validate()`
            // approving it, because the range check downstream only ever saw the wrapped int.
            //
            // Refusing the boundary costs nothing, and that is measured rather than assumed: both
            // legal extremes FIT an int, so `json_decode()` hands them over as `integer` and never
            // reaches this branch —
            //     json_decode('9223372036854775807')  -> integer
            //     json_decode('-9223372036854775808') -> integer
            // A float equal to ±2^63 can only have come from a number outside the range. (This is
            // where `uint64` differs and stays unfixable: its legal maximum does NOT fit, so it
            // arrives as the same double as the first illegal value. See `DtoValidator`.)
            return is_finite($value)
                && floor($value) === $value
                && $value > (float)PHP_INT_MIN
                && $value < (float)PHP_INT_MAX;
        }

        if (!is_string($value)) {
            return false;
        }

        if (preg_match('/^[+-]?\d+$/D', $value) !== 1) {
            return false;
        }

        // Reject magnitudes outside PHP's int range: (int) cast would silently saturate to
        // PHP_INT_MAX/MIN, corrupting the value (and then passing int64 range validation).
        return $this->intStringInRange($value);
    }

    private function intStringInRange(string $value): bool
    {
        $negative = $value[0] === '-';
        $digits = ltrim(ltrim($value, '+-'), '0');
        if ($digits === '') {
            return true; // value is zero (any number of leading zeros)
        }

        // |PHP_INT_MIN| = 9223372036854775808, |PHP_INT_MAX| = 9223372036854775807.
        $bound = $negative ? '9223372036854775808' : '9223372036854775807';
        if (strlen($digits) !== strlen($bound)) {
            return strlen($digits) < strlen($bound);
        }

        return strcmp($digits, $bound) <= 0;
    }

    private function isStrictFloatValue(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }

        // `1e400` overflows to INF: accepted, it came back out of toJson() as "Inf and NaN cannot be
        // JSON encoded" — a 500 for what is a bad request.
        if (is_float($value)) {
            return is_finite($value);
        }

        if (!is_string($value)) {
            return false;
        }

        return preg_match('/^[+-]?(?:\d+\.\d+|\d+|\.\d+)(?:[eE][+-]?\d+)?$/D', $value) === 1
            && is_finite((float)$value);
    }
}
