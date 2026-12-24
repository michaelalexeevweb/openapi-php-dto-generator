<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use DateTimeImmutable;
use DateTimeZone;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\Violation;
use ReflectionProperty;

/**
 * What the validator, the deserializer and the normalizer share, so that none of the three depends on
 * another: the spelling of a message, one question about a schema's containers, and the notes a built
 * DTO keeps of the body it was sent. The keyword checks they share — patterns, `null`, formats — are
 * {@see DtoSchemaKeywords}.
 *
 * Pure functions; the notes live in the DTO itself. Not instantiable.
 *
 * @internal machinery shared by the runtime services and the DTOs generated for them, not an API
 */
final class DtoServiceSupport
{
    /**
     * The failure a sentence in the default words reports, read back off it — for the checks the emitted
     * trait shares with this class (`DtoSchemaKeywords`), which write their sentence without recording it.
     * The longest template that matches wins, so `%s must be %s` takes only what nothing more specific
     * does; a sentence no template reads is a type failure of its subject at least.
     */
    public static function violationReadOff(string $message, ?string $subject = null): Violation
    {
        // With the subject known, it is matched as written: a value the sentence quotes is never taken
        // for a part of it. What follows it is then read by the template's own pattern.
        if ($subject !== null && str_starts_with($message, $subject)) {
            $afterSubject = substr($message, strlen($subject));
            foreach (self::readOffPatterns() as $reading) {
                if ($reading['afterSubject'] !== null && preg_match($reading['afterSubject'], $afterSubject, $match) === 1) {
                    return new Violation(error: $reading['error'], subject: $subject, params: array_values(array_slice($match, 1)));
                }
            }
        }
        // A subject spelled as the validators spell one first — a name holding a space is quoted, so a
        // name that spells a template (`f."e length must be at most 3 characters"`) is read whole, never
        // cut at the words it holds. A subject of another spelling is read by the lazy pattern.
        foreach (['subjectPath', 'whole'] as $kind) {
            foreach (self::readOffPatterns() as $reading) {
                if (preg_match($reading[$kind], $message, $match) === 1) {
                    return new Violation(error: $reading['error'], subject: $match[1], params: array_values(array_slice($match, 2)));
                }
            }
        }

        // No template says it — a cast's own sentence (`param "0" expects int, got object`): the sentence whole,
        // said of what it names. Before 5.4 the sentence itself was the subject of a `not_allowed` failure, so
        // its message() read `… got object. is not allowed by the schema`.
        // Without its full stop, as every template is: the report adds it.
        $sentence = (string)preg_replace('/\.?\s*$/', '', $message);

        return new Violation(error: ValidationError::Unreadable, subject: $subject ?? self::subjectNamedIn($sentence), params: [$sentence]);
    }

    /**
     * The subject a sentence of no template names: the first parameter it quotes with the path below it
     * (`param "l".1`, `Required parameter "x" not found` → `param "x"`), a validator path (`body.a`), or
     * `body` where it names none.
     */
    private static function subjectNamedIn(string $sentence): string
    {
        if (preg_match('/\b(?:param|parameter|field) ("(?:[^"\\\]|\\\.)*")((?:\.[^\s.,:]+)*)/i', $sentence, $named) === 1) {
            return 'param ' . $named[1] . $named[2];
        }
        if (preg_match('/^body(?:\.[^\s.,:]+)*/', $sentence, $path) === 1) {
            return $path[0];
        }

        return 'body';
    }

    /**
     * Every code with the patterns that read its sentence back — the whole sentence, and what follows a
     * known subject (null for a template that does not open with it) — its template longest first. Built
     * once per process: built on every read-off, each refused value compiled a pattern per template,
     * and a list of wrong members cost a quarter of a millisecond apiece (5.3.14).
     *
     * @return list<array{error: ValidationError, subjectPath: non-empty-string, whole: non-empty-string, afterSubject: non-empty-string|null}>
     */
    private static function readOffPatterns(): array
    {
        static $patterns = null;
        if ($patterns === null) {
            $sorted = ValidationError::cases();
            usort($sorted, static fn(ValidationError $a, ValidationError $b): int => strlen($b->template()) <=> strlen($a->template()));
            $patterns = [];
            foreach ($sorted as $error) {
                $template = $error->template();
                $patterns[] = [
                    'error' => $error,
                    'subjectPath' => self::templatePattern(template: $template, subject: self::SUBJECT_PATH_PATTERN),
                    'whole' => '/^' . str_replace('%s', '(.+?)', preg_quote($template, '/')) . '$/s',
                    'afterSubject' => str_starts_with($template, '%s')
                        ? '/^' . str_replace('%s', '(.+?)', preg_quote(substr($template, 2), '/')) . '$/s'
                        : null,
                ];
            }
        }

        return $patterns;
    }

    /**
     * A subject as the validators spell it, as a capturing group: an optional word before a quoted name
     * (`field "f"`, `param "x"`), segments joined by dots — a name holding a dot, a bracket, a space or a
     * quote in quotes, its quote and backslash escaped — and an optional ` key "…"` for a property name.
     */
    public const string SUBJECT_PATH_PATTERN = '((?:[^\s"]+ (?="))?(?:"(?:[^"\\\]|\\\.)*"|[^\s".]+)'
        . '(?:\.(?:"(?:[^"\\\]|\\\.)*"|[^\s".]+))*(?: key "(?:[^"\\\]|\\\.)*")?)';

    /**
     * The pattern that reads a sentence of `$template` back: the subject by `$subject`, every value after
     * it lazily.
     *
     * @return non-empty-string
     */
    public static function templatePattern(string $template, string $subject): string
    {
        if (!str_starts_with($template, '%s')) {
            return '/^' . str_replace('%s', '(.+?)', preg_quote($template, '/')) . '$/s';
        }

        return '/^' . $subject . str_replace('%s', '(.+?)', preg_quote(substr($template, 2), '/')) . '$/s';
    }

    /**
     * How many `anyOf`/`oneOf`/`allOf` levels {@see admitsObjectContainerOnly()} reads through.
     */
    private const int MAX_NESTED_UNION_DEPTH = 16;

    /**
     * The generated member that notes the fields of a built DTO holding a JSON OBJECT as a PHP list.
     *
     * A union with an `array` member and an object one (`anyOf: [{type: array}, {type: object}]`) is
     * typed `array`: once it holds them, `{}` is the empty PHP array `[]` is, and `{"0": 1}` the list
     * `[1]` is. The deserializer still sees the `stdClass` it decoded and notes the field here; the
     * normalizer, re-validation and a generated `toArray()` write such a field back as the object (`{}`,
     * `{"0":1}`). A member of the DTO, so the note travels with every copy of the object, and a DTO built
     * by hand has none. Named `receivedEmptyJsonObjects` before 3.0, when only `{}` was noted.
     */
    public const string RECEIVED_JSON_OBJECTS = 'receivedJsonObjects';

    /**
     * The `in` values of a `getNormalizationMap()` row that bind a property to an OpenAPI parameter —
     * request transport, never part of a payload. `body` and `querystring` are not among them.
     *
     * @var list<string>
     */
    public const array PARAMETER_LOCATIONS = ['path', 'query', 'header', 'cookie'];

    /**
     * The generated member that notes the body keys a built DTO was sent but declares no property
     * for, with the values sent.
     *
     * A `required` name the use site lays on the class (`allOf: [$ref: Lid], required: [ear]`) has
     * no property to hold it, so the key is gone once the payload is built and a check of the built
     * object can never find it. The deserializer notes the keys it saw here; the validator's
     * `required` asks them too, and a sibling union branch judging the built object sees their values.
     */
    public const string RECEIVED_UNDECLARED_KEYS = 'receivedUndeclaredKeys';

    /**
     * The note member of each class, by class and member name; null where the class declares none
     * (a DTO generated before 3.0, or a class with no field that can hold `{}`).
     *
     * @var array<string, array<string, ReflectionProperty|null>>
     */
    private static array $noteProperties = [];

    private function __construct()
    {
    }

    /** The UTF-8 byte order mark, `U+FEFF` as UTF-8 writes it. */
    public const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /**
     * A JSON body without the UTF-8 byte order mark an editor or a Windows tool puts at its start: RFC 8259
     * §8.1 lets a reader ignore it, and refused as `Syntax error`, a body saved by such a tool never read.
     * Only at the start — anywhere else it is text of a string, or no JSON.
     */
    public static function withoutByteOrderMark(string $content): string
    {
        return str_starts_with($content, self::BYTE_ORDER_MARK) ? substr($content, strlen(self::BYTE_ORDER_MARK)) : $content;
    }

    /**
     * One shape for every message this package writes: a full stop at the end, and a capital at the
     * start unless the sentence begins with a name the document chose.
     *
     * The validator, the normalizer and the deserializer all call it for the messages they build, so
     * there is ONE spelling of the rule rather than three.
     *
     * The two halves are not a style preference, they are what the messages already are:
     *
     *     Required parameter "value.id" not found in request.   a sentence with its own subject
     *     param "platforms" expects array, got string.          a SUBJECT LABEL plus a predicate
     *
     * The second kind is shared by three modes and spelled differently on purpose — `param "f"` in
     * runtime mode, `field "f"` in Symfony mode, and in Laravel mode the bare property path, because
     * Laravel keys its error bag by that path and the message sits beside the key. Capitalising there
     * would rewrite an identifier the document owns: `children.leaves.title` is not
     * `Children.leaves.title`. So the subject is left as its owner spelled it, and only a sentence
     * opening with an English word is capitalised.
     *
     * The full stop is unconditional, because these are read as a list — `DtoNormalizer` joins them
     * with `', '` behind `DTO validation failed:` — and half of them ending in one reads as a defect.
     *
     * Idempotent: what has been through already may go through again, which is what lets each class
     * finalise at its own exit without minding what another one did.
     *
     * @param array<int, string> $messages
     * @param string|null $subject the subject label these messages may begin with, when the caller
     *        knows it; a message starting with it keeps its spelling
     * @return array<int, string>
     */
    public static function finalizeMessages(array $messages, ?string $subject = null): array
    {
        // The ordinary verdict is "nothing wrong": no closure to build for an empty list.
        if ($messages === []) {
            return $messages;
        }

        return array_map(
            callback: static fn(string $message): string => self::finalizeMessage($message, $subject),
            array: $messages,
        );
    }

    public static function finalizeMessage(string $message, ?string $subject = null): string
    {
        $message = rtrim($message);
        if ($message === '') {
            return $message;
        }

        // A message that opens with the subject opens with a name, not a word.
        $startsWithSubject = $subject !== null && $subject !== '' && str_starts_with($message, $subject);
        if (!$startsWithSubject) {
            $message = ucfirst($message);
        }

        return str_ends_with($message, '.') ? $message : $message . '.';
    }

    /**
     * Whether the only JSON container a schema admits is an object, so that a PHP list held for it
     * is that object keyed `0..n-1` (`{}` among them) and never a JSON array.
     *
     * `type` decides when it is there. Without it, a property-level `anyOf`/`oneOf` decides: every
     * branch other than `type: null` that admits a container admits an object, and none admits an
     * array — `[{type: object}, {type: null}]`, `[map, string]`. A branch naming no type admits
     * either, so it answers no. A branch that is a union itself — `oneOf: [{oneOf: [{type: object}]}]`
     * — answers by ITS branches: read one level deep, the nested object member was an untyped branch,
     * and `{}` held as `[]` was refused as "expected object, got array". An `allOf` — on its own or
     * as such a branch — admits only an object when one of its members does. The deserializer, the
     * normalizer and the emitted `toArray()` read a hydrated union value by it, the way they read a
     * `type: object` map.
     *
     * @param array<array-key, mixed> $constraints
     */
    public static function admitsObjectContainerOnly(array $constraints, int $depth = 0): bool
    {
        if (array_key_exists('type', $constraints)) {
            $type = $constraints['type'];
            $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);

            return in_array('object', $types, true) && !in_array('array', $types, true);
        }

        // An `allOf` admits what EVERY member admits: one member that admits only an object is
        // enough. Not read, `{allOf: [{type: object}]}` as a list item or a map value took `[1, 2]`
        // for an object.
        if (self::allOfAdmitsObjectContainerOnly($constraints, $depth)) {
            return true;
        }

        $sawObject = false;
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $branches = $constraints[$keyword] ?? null;
            if (!is_array($branches)) {
                continue;
            }
            foreach ($branches as $branch) {
                if (!is_array($branch)) {
                    return false;
                }
                $type = $branch['type'] ?? null;
                $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);
                if ($types === [] && self::allOfAdmitsObjectContainerOnly($branch, $depth)) {
                    $sawObject = true;

                    continue;
                }
                if ($types === [] && self::isBareUnion($branch) && $depth < self::MAX_NESTED_UNION_DEPTH) {
                    if (!self::admitsObjectContainerOnly($branch, $depth + 1)) {
                        return false;
                    }
                    $sawObject = true;

                    continue;
                }
                if ($types === [] || in_array('array', $types, true)) {
                    return false;
                }
                $sawObject = $sawObject || in_array('object', $types, true);
            }
        }

        return $sawObject;
    }

    /**
     * Whether a schema's `allOf` has a member that admits no container but an object, read through
     * nested compositions as deep as {@see admitsObjectContainerOnly()} reads its unions.
     *
     * @param array<array-key, mixed> $constraints
     */
    private static function allOfAdmitsObjectContainerOnly(array $constraints, int $depth): bool
    {
        $members = $constraints['allOf'] ?? null;
        if (!is_array($members) || $depth >= self::MAX_NESTED_UNION_DEPTH) {
            return false;
        }
        foreach ($members as $member) {
            if (is_array($member) && self::admitsObjectContainerOnly($member, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a branch names no type and is a union: an `anyOf`/`oneOf` and nothing that could admit
     * a container on its own.
     *
     * @param array<array-key, mixed> $branch
     */
    private static function isBareUnion(array $branch): bool
    {
        return (array_key_exists('anyOf', $branch) || array_key_exists('oneOf', $branch))
            && !array_key_exists('allOf', $branch)
            && !array_key_exists('x-php-instanceof', $branch);
    }

    /**
     * A name as a subject quotes it, `"name"`: a quote and a backslash in it escaped (`\"`, `\\`), as
     * `DtoSchemaKeywords::memberSubject()` escapes a member below it, so {@see firstMemberOf()} reads it back
     * whole. `param "q"x"` was the name `q` and the text `x"` before 5.3.1.
     */
    public static function quotedName(string $name): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $name) . '"';
    }

    /**
     * The first member of a path as the validator writes it (`DtoSchemaKeywords::memberSubject()`): `name` or,
     * for a name holding a dot, a bracket, a space, a quote or a backslash, `"na.me"` with `\"` and `\\`
     * escaped. The name and how it was spelled, or null where the path starts with neither.
     *
     * @return array{name: string, spelled: string}|null
     */
    public static function firstMemberOf(string $path): ?array
    {
        if (preg_match('/^"((?:[^"\\\]|\\\.)*)"/s', $path, $quoted) === 1) {
            return ['name' => (string)preg_replace('/\\\(.)/s', '$1', $quoted[1]), 'spelled' => $quoted[0]];
        }
        if (preg_match('/^[^.\[\s]+/', $path, $plain) === 1) {
            return ['name' => $plain[0], 'spelled' => $plain[0]];
        }

        return null;
    }

    /**
     * PHP property name => wire name, for every property whose two names differ: read off the
     * `openApiName` of each `getNormalizationMap()` row, which states it for every property already.
     * A class that still declares `getAliases()` — generated before 5.1, or written by hand without a
     * map — has its entries taken too.
     *
     * @return array<string, string>
     */
    public static function aliasesOf(string $className): array
    {
        $aliases = [];
        $map = [$className, 'getNormalizationMap'];
        $rows = is_callable($map) ? $map() : [];
        foreach (is_array($rows) ? $rows : [] as $propertyName => $row) {
            $wireName = is_array($row) && is_array($row['metadata'] ?? null) ? ($row['metadata']['openApiName'] ?? null) : null;
            if (is_string($propertyName) && is_string($wireName) && $wireName !== $propertyName) {
                $aliases[$propertyName] = $wireName;
            }
        }
        $declared = [$className, 'getAliases'];
        $listed = is_callable($declared) ? $declared() : [];
        foreach (is_array($listed) ? $listed : [] as $propertyName => $wireName) {
            if (is_string($propertyName) && is_string($wireName)) {
                $aliases[$propertyName] = $wireName;
            }
        }

        return $aliases;
    }

    /**
     * A `format: date-time` string as the instant it names, or null when it is not one — the one reader
     * both the deserializer (a typed `DateTimeImmutable` property) and the validator (a value held as
     * decoded data) use, so a value is never accepted in one place and refused in the other.
     *
     * Lenient where clients already depend on it, on purpose: a space separator and a missing offset are
     * taken, though RFC 3339 requires the offset. A lowercase `t` / `z` is taken (RFC 3339
     * §5.6). Refused: an offset out of range (`+25:00`, `+02:60` — PHP would read them as days), an
     * offset without its colon, a calendar overflow (Feb 30), and anything else PHP would merely parse.
     *
     * A fraction of any length is taken (RFC 3339 §5.6 sets no limit) and cut, not rounded, to the six
     * digits PHP keeps: `.1234567Z` is `.123456Z`, as PHP's own parser reads it. PHP's `u` reads six
     * digits at most, so a seventh one — .NET writes seven, Go and Java nine — was refused.
     */
    public static function parseDateTime(string $value): ?DateTimeImmutable
    {
        // createFromFormat accepts trailing characters silently, so the shape is checked first.
        if (preg_match('/^\d{4}-\d{2}-\d{2}[Tt ]\d{2}:\d{2}:\d{2}(\.\d+)?([Zz]|[+-]\d{2}:\d{2})?$/D', $value) !== 1) {
            return null;
        }
        if (preg_match('/[+-](\d{2}):(\d{2})$/D', $value, $offset) === 1 && ((int)$offset[1] > 23 || (int)$offset[2] > 59)) {
            return null;
        }
        // The formats spell `T` and `Z` upper case; the shape above leaves no other letter.
        $normalized = (string)preg_replace('/(\.\d{6})\d+/', '$1', strtoupper($value));
        foreach (GeneratedDtoInterface::DATE_TIME_FORMATS as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $normalized);
            // An overflow (Feb 30 rolled into March) is reported only as a warning.
            $errors = DateTimeImmutable::getLastErrors();
            $hasWarnings = $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
            if ($parsed instanceof DateTimeImmutable && !$hasWarnings) {
                return $parsed;
            }
        }

        return null;
    }

    /**
     * A `format: date` string as the day it names, or null when it is not one. The check is the
     * zone-free one of `DtoSchemaKeywords::isValidDateFormat()`; the object is midnight in the process
     * zone, as it always was — except on a day that zone skipped as a whole (`2011-12-30` in
     * Pacific/Apia, which moved across the date line), which has no midnight there: that day is built at
     * midnight UTC, so `format('Y-m-d')` still gives back the day that was sent.
     */
    public static function parseDate(string $value): ?DateTimeImmutable
    {
        if (!DtoSchemaKeywords::isValidDateFormat($value)) {
            return null;
        }
        $local = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($local instanceof DateTimeImmutable && $local->format('Y-m-d') === $value) {
            return $local;
        }

        $utc = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $utc instanceof DateTimeImmutable ? $utc : null;
    }

    /**
     * Notes the PHP names of the fields of `$dto` that hold a JSON object as a PHP list (`{}` as `[]`).
     *
     * @param array<string, true> $propertyNames
     */
    public static function rememberJsonObjects(object $dto, array $propertyNames): void
    {
        if ($propertyNames !== []) {
            self::noteProperty(dto: $dto, member: self::RECEIVED_JSON_OBJECTS)?->setValue($dto, $propertyNames);
        }
    }

    /**
     * The PHP names of the fields of `$dto` that hold a JSON object as a PHP list (`{}` as `[]`).
     *
     * @return array<string, true>
     */
    public static function jsonObjectsOf(object $dto): array
    {
        /** @var array<string, true> */
        return self::noteOf(dto: $dto, member: self::RECEIVED_JSON_OBJECTS);
    }

    /**
     * Notes the body keys `$dto` was sent beside its declared ones, with their raw values.
     *
     * @param array<array-key, mixed> $keys
     */
    public static function rememberUndeclaredKeysSent(object $dto, array $keys): void
    {
        if ($keys !== []) {
            self::noteProperty(dto: $dto, member: self::RECEIVED_UNDECLARED_KEYS)?->setValue($dto, $keys);
        }
    }

    /**
     * The body keys `$dto` was sent beside its declared ones, with their raw values; empty for a DTO
     * built by hand.
     *
     * @return array<array-key, mixed>
     */
    public static function undeclaredKeysSentTo(object $dto): array
    {
        return self::noteOf(dto: $dto, member: self::RECEIVED_UNDECLARED_KEYS);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function noteOf(object $dto, string $member): array
    {
        $note = self::noteProperty(dto: $dto, member: $member)?->getValue($dto);

        return is_array($note) ? $note : [];
    }

    private static function noteProperty(object $dto, string $member): ?ReflectionProperty
    {
        $class = $dto::class;
        if (!array_key_exists($class, self::$noteProperties) || !array_key_exists($member, self::$noteProperties[$class])) {
            self::$noteProperties[$class][$member] = $dto instanceof GeneratedDtoInterface && property_exists($dto, $member)
                ? new ReflectionProperty($dto, $member)
                : null;
        }

        return self::$noteProperties[$class][$member];
    }

    /**
     * A string as the scalar `$type` asks for, where it spells one — see {@see readingScalarsFromStrings()}.
     * The deserializer reads a text list item the same way (`DtoDeserializer::textListItems()`).
     */
    public static function scalarFromString(string $value, mixed $type): mixed
    {
        $types = is_array($type) ? $type : [$type];
        if (in_array('integer', $types, true) && preg_match('/^[+-]?\d+$/D', $value) === 1) {
            // Within PHP's int range only, as the cast checks: beyond it the string stays one.
            $digits = ltrim(ltrim($value, '+-'), '0');
            $bound = $value[0] === '-' ? '9223372036854775808' : '9223372036854775807';
            $fits = strlen($digits) < strlen($bound) || (strlen($digits) === strlen($bound) && strcmp($digits, $bound) <= 0);

            return $fits ? (int)$value : $value;
        }
        if (in_array('number', $types, true) && preg_match('/^[+-]?(?:\d+\.\d+|\d+|\.\d+)(?:[eE][+-]?\d+)?$/D', $value) === 1) {
            $number = (float)$value;
            if (!is_finite($number)) {
                return $value;
            }

            // `42` an integer, `42.5` a number: what `json_decode()` would have made of the same digits.
            return preg_match('/^[+-]?\d+$/D', $value) === 1 && $number === floor($number) && abs($number) < 9.2e18 ? (int)$value : $number;
        }
        if (in_array('boolean', $types, true)) {
            $lower = strtolower($value);
            if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        return $value;
    }
}
