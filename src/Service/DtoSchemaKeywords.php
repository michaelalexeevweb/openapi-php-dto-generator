<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use LogicException;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use stdClass;

use function abs;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_push;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function count;
use function ctype_xdigit;
use function explode;
use function filter_var;
use function floor;
use function fmod;
use function function_exists;
use function get_object_vars;
use function hex2bin;
use function idn_to_ascii;
use function idn_to_utf8;
use function implode;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_object;
use function is_string;
use function json_encode;
use function ksort;
use function ltrim;
use function pack;
use function preg_match;
use function preg_replace;
use function quoted_printable_decode;
use function restore_error_handler;
use function rtrim;
use function serialize;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function str_split;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * The JSON Schema keyword checks written ONCE: the runtime validator calls them, and the generator
 * copies their source into each framework mode's validation trait (`KernelSource`), renamed to the
 * trait's private methods. So a format, a decimal `multipleOf`, a JSON-equality fingerprint, a content
 * decoding or a pattern translation answers the same in every mode by construction.
 *
 * Rules for what lives here, because the trait gets the code verbatim:
 *
 * - static, pure, no state;
 * - a method the trait copies calls only other methods of this class (`self::x()`), PHP's own
 *   functions and classes, and the constants `MAX_VALIDATION_DEPTH` and `MAX_REPORTED_ERRORS`;
 * - a method whose answer is the host's own (how a date-time property is read, what an object looks
 *   like as a payload) is a HOOK: the runtime body below serves the runtime services, and each trait
 *   brings its own method under the trait's name. Those are listed in `KernelSource::HOST_HOOKS` and
 *   are the only methods here that may use another class of this package.
 *
 * @internal machinery shared by the runtime services and the generated validation traits, not an API
 */
final class DtoSchemaKeywords
{
    /** How deep a fingerprint or an embedded document is walked before the check gives up. */
    private const int MAX_VALIDATION_DEPTH = 256;

    /**
     * How many failures one check collects before it stops walking further members — the limit of a
     * validation's report (`DtoValidator::MAX_REPORTED_ERRORS`, the trait's `OPENAPI_MAX_VALIDATION_ERRORS`).
     */
    private const int MAX_REPORTED_ERRORS = 100;

    /** How many `anyOf`/`oneOf`/`allOf` levels the null stance reads through. */
    private const int MAX_NESTED_UNION_DEPTH = 16;

    /**
     * ECMA-262's General_Category values that PCRE does not know by that name — the long names and
     * their aliases — mapped to the short name PCRE does know. ECMA-262 accepts both spellings under
     * its `u` flag (`\p{Letter}` and `\p{L}`); PCRE only the short one, and a long name was a pattern
     * that never compiled.
     *
     * `LC` goes to `L&`, the spelling every PCRE version reads; the short names map to themselves only
     * where that is needed, so the rest pass through untouched.
     *
     * @var array<string, string>
     */
    public const array UNICODE_GENERAL_CATEGORIES = [
        'Cased_Letter' => 'L&',
        'LC' => 'L&',
        'Close_Punctuation' => 'Pe',
        'Connector_Punctuation' => 'Pc',
        'Control' => 'Cc',
        'cntrl' => 'Cc',
        'Currency_Symbol' => 'Sc',
        'Dash_Punctuation' => 'Pd',
        'Decimal_Number' => 'Nd',
        'digit' => 'Nd',
        'Enclosing_Mark' => 'Me',
        'Final_Punctuation' => 'Pf',
        'Format' => 'Cf',
        'Initial_Punctuation' => 'Pi',
        'Letter' => 'L',
        'Letter_Number' => 'Nl',
        'Line_Separator' => 'Zl',
        'Lowercase_Letter' => 'Ll',
        'Mark' => 'M',
        'Combining_Mark' => 'M',
        'Math_Symbol' => 'Sm',
        'Modifier_Letter' => 'Lm',
        'Modifier_Symbol' => 'Sk',
        'Nonspacing_Mark' => 'Mn',
        'Number' => 'N',
        'Open_Punctuation' => 'Ps',
        'Other' => 'C',
        'Other_Letter' => 'Lo',
        'Other_Number' => 'No',
        'Other_Punctuation' => 'Po',
        'Other_Symbol' => 'So',
        'Paragraph_Separator' => 'Zp',
        'Private_Use' => 'Co',
        'Punctuation' => 'P',
        'punct' => 'P',
        'Separator' => 'Z',
        'Space_Separator' => 'Zs',
        'Spacing_Mark' => 'Mc',
        'Surrogate' => 'Cs',
        'Symbol' => 'S',
        'Titlecase_Letter' => 'Lt',
        'Unassigned' => 'Cn',
        'Uppercase_Letter' => 'Lu',
    ];

    /**
     * Whether `$value` is a valid string of `format`. A format with no check here — `password`,
     * `binary`, one this package does not know — accepts every value.
     *
     * A format this package checks is a format of TEXT, and bytes that are not UTF-8 are no value of
     * any of them — a JSON body cannot even carry such a string, a query, header, cookie or form field
     * can. They are refused here, once, because a check written for text fails OPEN on them: a `/u`
     * pattern makes `preg_match()` answer false rather than 0, and `/a%FF%0D%0AX:%20y` from a query
     * string passed as a uri-reference, line break and all.
     */
    public static function isValidStringFormat(string $value, string $format): bool
    {
        $valid = match ($format) {
            'date' => self::isValidDateFormat($value),
            'date-time', 'datetime' => self::isValidDateTimeFormat($value),
            'time' => self::isValidTimeFormat($value),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            // The filter validates the domain as ASCII, so `a@пример.рф` — what idn-email is for — failed.
            'idn-email' => self::isValidIdnEmail($value),
            'uuid' => self::isValidUuid($value),
            // `uri` and `iri` are ABSOLUTE — only the `*-reference` forms allow a relative value. `url` is no
            // JSON Schema format, but a spec that writes it means one: it reads as `uri` (5.3.5).
            'uri', 'url' => self::isValidUri($value),
            'iri' => self::isValidIri($value),
            'uri-reference' => self::isValidUriReference($value),
            'iri-reference' => self::isValidIriReference($value),
            'uri-template' => self::isValidUriTemplate($value),
            'duration' => self::isValidDuration($value),
            'json-pointer' => self::isValidJsonPointer($value),
            'relative-json-pointer' => self::isValidRelativeJsonPointer($value),
            'regex' => self::isValidRegexFormat($value),
            // ASCII first: the filter asks the C library's `isalnum()`, which under a UTF-8 locale (macOS,
            // many container images) takes a Latin-1 byte such as `\xE9` for a letter — and under "C" does
            // not. A hostname is ASCII by definition (RFC 1123); `idn-hostname` is the format for more.
            'hostname' => self::isValidHostname($value),
            'idn-hostname' => self::isValidIdnHostname($value),
            'ipv4' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'ipv6' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'byte' => self::isValidBase64($value),
            default => null,
        };

        // `regex` is the exception: a byte-oriented PCRE pattern is a pattern, and its own check — does it
        // compile — answers it without a text pattern that could fail open.
        if ($valid === null || $format === 'regex') {
            return $valid ?? true;
        }

        return $valid && preg_match('//u', $value) === 1;
    }

    /**
     * A calendar day, which has no zone: read in UTC, which skips no day. Read in the process zone it
     * depended on where the server ran — `2011-12-30` does not exist in Pacific/Apia (the island moved
     * across the date line), so it rolled into the 31st and was refused there alone.
     */
    public static function isValidDateFormat(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * HOOK — how a date-time string is read is the host's: the runtime services read it as the
     * deserializer builds a `DateTimeImmutable` property, each framework mode as its own reader does.
     */
    public static function isValidDateTimeFormat(string $value): bool
    {
        return DtoServiceSupport::parseDateTime($value) !== null;
    }

    /**
     * RFC 3339 full-time: `HH:MM:SS[.frac]` with a required `Z` or numeric offset, `z` as well (RFC 3339
     * §5.6 NOTE: the letters may be lowercase). A leap second `:60` is a time only where it falls on the
     * last minute of a UTC day — `23:59:60Z`, `15:59:60-08:00` — once the offset is taken away.
     */
    public static function isValidTimeFormat(string $value): bool
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d):([0-5]\d|60)(?:\.\d+)?(?:[Zz]|([+-])([01]\d|2[0-3]):([0-5]\d))$/D', $value, $parts) !== 1) {
            return false;
        }
        if ($parts[3] !== '60') {
            return true;
        }
        $offset = ((int)($parts[5] ?? 0) * 60 + (int)($parts[6] ?? 0)) * (($parts[4] ?? '') === '-' ? -1 : 1);

        return (((int)$parts[1] * 60 + (int)$parts[2] - $offset) % 1440 + 1440) % 1440 === 23 * 60 + 59;
    }

    public static function isValidUuid(string $value): bool
    {
        // The shape only, as JSON Schema's `uuid` asks: version and variant nibbles are not looked at.
        // Pinning them refused the nil and max UUIDs and the GUIDs .NET writes.
        return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', $value) === 1;
    }

    /**
     * A hostname as RFC 1123 spells one, as browsers and PHP's URL functions take it: dot-separated labels of
     * ASCII letters, digits and hyphens, 1-63 bytes each, none starting or ending with a hyphen, 253 bytes at
     * most. A hyphen pair is a hyphen pair anywhere (`r3---sn-abc.example`, `ab--cd.example`), and an A-label
     * (`xn--ls8h.la`) is a label: the IDNA2008 rules belong to `idn-hostname`. A trailing dot (`example.com.`)
     * names a fully qualified name, no hostname.
     */
    public static function isValidHostname(string $value): bool
    {
        if ($value === '' || strlen($value) > 253) {
            return false;
        }
        foreach (explode('.', $value) as $label) {
            if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?$/D', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * An absolute URI by RFC 3986's grammar, which is not the same thing as a URL: `urn:isbn:0451450523` and
     * `x:` are ones too. Up to 5.4 `FILTER_VALIDATE_URL` and a loose pattern judged it: `1http://a`,
     * `http://a/b?c#d#e`, `http://a/<b>` and `%zz` passed, and `x:` did not.
     */
    public static function isValidUri(string $value): bool
    {
        return self::isValidUriShape(value: $value, international: false, relative: false);
    }

    /** An absolute IRI (RFC 3987): a URI that may hold any character from U+00A0 on as it is. */
    public static function isValidIri(string $value): bool
    {
        return self::isValidUriShape(value: $value, international: true, relative: false);
    }

    /**
     * RFC 3986 URI-reference, absolute or relative; the empty string is a same-document reference. Up to 5.4
     * only whitespace and control characters were refused: `\\host\share`, `/%zz`, `/a"b` and `1:b` passed.
     */
    public static function isValidUriReference(string $value): bool
    {
        return self::isValidUriShape(value: $value, international: false, relative: true);
    }

    /** An IRI-reference (RFC 3987): a URI-reference that may hold any character from U+00A0 on as it is. */
    public static function isValidIriReference(string $value): bool
    {
        return self::isValidUriShape(value: $value, international: true, relative: true);
    }

    /**
     * The grammar of RFC 3986 (and, `international`, of RFC 3987) for `uri`, `iri` and their `-reference`
     * forms, read as leniently as browsers and PHP's URL functions read it (5.4): the characters of the
     * grammar plus `[` `]` `{` `}` `|` `^` and a backtick in the path, query and fragment
     * (`?filter[color]=red`, `?ids[]=1`, `/users/{id}`, `?q=a|b`), each `%` before two hex digits, one fragment
     * at most; a scheme of a letter and letters, digits, `+`, `-`, `.` — or, `relative`, none, and then no colon
     * in the first segment, which would read as one; an authority after `//` (a host, an IP literal in
     * brackets, a numeric port, one userinfo), brackets in it only around an IP literal. White space, `"`,
     * `<`, `>` and `\` stay refused. Read part by part with patterns of one character class each, so a long
     * value costs a scan and never a backtracking stack.
     */
    public static function isValidUriShape(string $value, bool $international, bool $relative): bool
    {
        // `!== 0`: on bytes that are not UTF-8 a `/u` pattern cannot run and answers false — a refusal.
        $outside = $international
            ? '/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?#%\[\]{}|^`\x{A0}-\x{10FFFF}]/u'
            : '/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?#%\[\]{}|^`]/';
        if (
            preg_match($outside, $value) !== 0
            || preg_match('/%(?![0-9A-Fa-f]{2})/', $value) !== 0
            || substr_count($value, '#') > 1
        ) {
            return false;
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $value) === 1) {
            $rest = substr($value, strcspn($value, ':') + 1);
        } elseif ($relative && !str_contains(substr($value, 0, strcspn($value, '/?#')), ':')) {
            $rest = $value;
        } else {
            return false;
        }
        if (!str_starts_with($rest, '//')) {
            // No authority: the rest is a path, a query and a fragment.
            return true;
        }
        $authorityLength = strcspn($rest, '/?#', 2);
        $authority = substr($rest, 2, $authorityLength);
        $at = strrpos($authority, '@');
        if ($at !== false) {
            if (str_contains(substr($authority, 0, $at), '@') || strpbrk(substr($authority, 0, $at), '[]{}|^`') !== false) {
                return false;
            }
            $authority = substr($authority, $at + 1);
        }
        if (str_starts_with($authority, '[')) {
            $close = strpos($authority, ']');
            if ($close === false) {
                return false;
            }
            $literal = substr($authority, 1, $close - 1);
            $port = substr($authority, $close + 1);
            $hostIsSound = filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                || preg_match('/^v[0-9A-Fa-f]+\.[A-Za-z0-9\-._~!$&\'()*+,;=:]+$/D', $literal) === 1;
        } else {
            $colon = strpos($authority, ':');
            $host = $colon === false ? $authority : substr($authority, 0, $colon);
            $port = $colon === false ? '' : substr($authority, $colon);
            $hostIsSound = strpbrk($host, '[]{}|^`') === false;
        }

        return $hostIsSound && ($port === '' || preg_match('/^:[0-9]*$/D', $port) === 1);
    }

    public static function isValidIdnEmail(string $value): bool
    {
        // Whatever the filter accepts stays accepted, first: a bracketed IP domain, a quoted local part — but
        // not a domain ending in a dot, which the filter takes and no hostname is.
        if (!str_ends_with($value, '.') && filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false) {
            return true;
        }

        // The filter checks the domain as ASCII: the local part is re-checked against a placeholder
        // domain, and the domain goes to the internationalized hostname check. Split at the LAST `@`:
        // a quoted local part may hold one. RFC 6531 lets the local part hold ANY character past ASCII
        // (UTF8-non-ascii) — a combining mark, a C1 control, a noncharacter — where the filter knows fewer:
        // each stands for a letter there.
        $at = strrpos($value, '@');
        if ($at === false || $at === 0 || $at === strlen($value) - 1) {
            return false;
        }
        $localPart = preg_replace('/[^\x00-\x7F]/u', 'a', substr($value, 0, $at));

        return is_string($localPart)
            && filter_var($localPart . '@example.com', FILTER_VALIDATE_EMAIL) !== false
            && self::isValidIdnHostname(substr($value, $at + 1));
    }

    /**
     * RFC 6570: literals of the characters it allows (the apostrophe too, erratum 6937), each `%` before two
     * hex digits, and `{expression}` blocks — an optional operator, then a comma-separated list of varspecs,
     * each a varname of ASCII letters, digits, `_` and percent-encoded octets, dot-separated, with an optional
     * `:` prefix-length or `*` explode modifier. Every valid expression is set aside; a brace left over means
     * the template is malformed. Up to 5.4 `a%`, `{%GG}` passed and `{a.b}` did not.
     */
    public static function isValidUriTemplate(string $value): bool
    {
        $varchar = '(?:[A-Za-z0-9_]|%[0-9A-Fa-f]{2})';
        $varspec = $varchar . '(?:\.?' . $varchar . ')*(?::[1-9][0-9]{0,3}|\*)?';
        // An expression stands as one literal character, so the literal around it cannot close a `%` triplet
        // across it.
        $literals = preg_replace('~\{[+#./;?&=,!@|]?' . $varspec . '(?:,' . $varspec . ')*\}~', 'x', $value);

        // `=== 1`: on bytes that are not UTF-8 the pattern cannot run, and answers false — a refusal.
        return is_string($literals)
            && preg_match('/^(?:[\x21\x23\x24\x26-\x3B\x3D\x3F-\x5B\x5D\x5F\x61-\x7A\x7E\x{A0}-\x{10FFFF}]|%[0-9A-Fa-f]{2})*$/uD', $literals) === 1;
    }

    /**
     * ISO 8601 duration: the week form `PnW` alone, or at least one date or time component, with a
     * `T` followed by a time component.
     */
    public static function isValidDuration(string $value): bool
    {
        return preg_match('/^P(?:\d+W|(?=\d|T)(\d+Y)?(\d+M)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+(\.\d+)?S)?)?)$/D', $value) === 1;
    }

    /** RFC 6901: the empty string, or `/`-prefixed tokens in which `~` escapes only `0` and `1`. */
    public static function isValidJsonPointer(string $value): bool
    {
        return preg_match('#^(/(?:[^/~]|~[01])*)*$#uD', $value) === 1;
    }

    /** A non-negative integer without leading zeros, then `#` or a JSON Pointer: `0`, `1/foo`, `2#`. */
    public static function isValidRelativeJsonPointer(string $value): bool
    {
        return preg_match('!^(0|[1-9][0-9]*)(?:#|(?:/(?:[^/~]|~[01])*)*)$!uD', $value) === 1;
    }

    /**
     * Whether the value compiles as a pattern. No `u` flag: `format: regex` asks only that, and UTF-8
     * mode would refuse a valid byte-oriented pattern.
     *
     * PHP compiles only to match, so the pattern is matched — once, against `''` — under a match, depth and
     * heap limit of one, placed after the value's own leading option settings (the last one wins) and before
     * anything else — a backtracking verb such as `(*COMMIT)` is pattern, not a setting, and a limit after it
     * would not compile. A catastrophic pattern (`(a*)*` repeated) stops at once with a limit error instead
     * of spending the backtrack limit, or memory without bound, on every value. A limit error means the
     * pattern compiled; only a compile failure (`PREG_INTERNAL_ERROR`) is "not a regex".
     */
    public static function isValidRegexFormat(string $value): bool
    {
        $regex = self::delimitPattern($value, unicode: false);
        $settings = preg_match('/^#(?:\(\*(?:UTF8?|UCP|NO_AUTO_POSSESS|NO_DOTSTAR_ANCHOR|NO_JIT|NO_START_OPT|NOTEMPTY(?:_ATSTART)?'
            . '|CR|LF|CRLF|ANYCRLF|ANY|NUL|BSR_ANYCRLF|BSR_UNICODE|LIMIT_(?:MATCH|DEPTH|HEAP|RECURSION)=\d+)\))*/', $regex, $leading) === 1
            ? $leading[0]
            : '#';
        $limited = $settings . '(*LIMIT_MATCH=1)(*LIMIT_DEPTH=1)(*LIMIT_HEAP=1)' . substr($regex, strlen($settings));
        set_error_handler(static fn(): bool => true);
        try {
            return preg_match($limited, '') !== false || preg_last_error() !== PREG_INTERNAL_ERROR;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * An internationalized hostname by IDNA2008 (RFC 5890-5893), as far as PHP's IDNA reader carries it and
     * a few patterns the rest: converted both ways with the Bidi and CONTEXTJ rules and STD3's ASCII, so an
     * A-label (`xn--…`) must be valid Punycode of a valid label; every label of letters, marks, digits and
     * hyphens (`¡`, `☃` are DISALLOWED) and the code points RFC 5892 makes exceptions of, the CONTEXTO
     * rules on those, and no trailing dot — `example.` is a fully qualified name, not a hostname.
     */
    public static function isValidIdnHostname(string $value): bool
    {
        // `idn_to_ascii('')` throws, and no hostname is longer than 253 bytes.
        if ($value === '' || strlen($value) > 253) {
            return false;
        }
        // RFC 5891: a label must not begin with a combining mark — checked here, because an older
        // symfony/polyfill-intl-idn converts such a label without complaint. The separators are the
        // four UTS #46 maps to a dot.
        if (preg_match('/(?:^|[.\x{3002}\x{FF0E}\x{FF61}])\p{M}/u', $value) === 1) {
            return false;
        }
        if (!function_exists('idn_to_ascii')) {
            // Neither ext-intl nor the polyfill: each label 1-63 letters, digits, marks or hyphens, no hyphen
            // at either end, rather than refusing every value.
            foreach (explode('.', $value) as $label) {
                if (preg_match('/^(?!-)[\p{L}\p{N}\p{M}-]{1,63}(?<!-)$/uD', $label) !== 1 || !self::isValidIdnLabel($label)) {
                    return false;
                }
            }

            return true;
        }
        $flags = IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_NONTRANSITIONAL_TO_UNICODE;
        $ascii = idn_to_ascii($value, $flags, INTL_IDNA_VARIANT_UTS46, $toAscii);
        if (!is_string($ascii) || ($toAscii['errors'] ?? 0) !== 0 || str_ends_with($ascii, '.')) {
            return false;
        }
        // Back to Unicode: an A-label is judged as the label it stands for.
        $unicode = idn_to_utf8($ascii, $flags, INTL_IDNA_VARIANT_UTS46, $toUnicode);
        if (!is_string($unicode) || ($toUnicode['errors'] ?? 0) !== 0) {
            return false;
        }
        foreach (explode('.', $unicode) as $label) {
            if (!self::isValidIdnLabel($label)) {
                return false;
            }
        }

        return filter_var($ascii, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * One U-label by what RFC 5892 says beyond the IDNA reader: letters, marks, digits, the hyphen and the
     * code points it lets in by exception or by context (PVALID `ß ς ۽ ۾ ་ 〇`, CONTEXTJ `ZWNJ ZWJ`, CONTEXTO
     * `· ͵ ׳ ״ ・`); none of the DISALLOWED exceptions (`ـ ߺ 〮 〯 〱-〵 〻`); and each CONTEXTO rule (Appendix A):
     * a middle dot between two `l`, a keraia before Greek, a geresh or gershayim after Hebrew, a katakana
     * middle dot beside Hiragana, Katakana or Han, Arabic-Indic digits not mixed with the extended ones.
     */
    public static function isValidIdnLabel(string $label): bool
    {
        return preg_match('/^[\p{L}\p{M}\p{N}\-\x{B7}\x{375}\x{5F3}\x{5F4}\x{30FB}\x{200C}\x{200D}\x{DF}\x{3C2}\x{6FD}\x{6FE}\x{F0B}\x{3007}]+$/uD', $label) === 1
            && preg_match('/[\x{640}\x{7FA}\x{302E}\x{302F}\x{3031}-\x{3035}\x{303B}]/u', $label) === 0
            && preg_match('/(?<!l)\x{B7}|\x{B7}(?!l)|\x{375}(?!\p{Greek})|(?<!\p{Hebrew})[\x{5F3}\x{5F4}]/u', $label) === 0
            && (!str_contains($label, "\u{30FB}") || preg_match('/[\p{Hiragana}\p{Katakana}\p{Han}]/u', str_replace("\u{30FB}", '', $label)) === 1)
            && (preg_match('/[\x{660}-\x{669}]/u', $label) === 0 || preg_match('/[\x{6F0}-\x{6F9}]/u', $label) === 0);
    }

    public static function isValidBase64(string $value): bool
    {
        if ($value === '') {
            return true;
        }

        // The alphabet, padding and MIME line breaks (RFC 2045), nothing else: a space or a tab is not
        // base64.
        if (preg_match('/[^A-Za-z0-9+\/=\r\n]/', $value) === 1) {
            return false;
        }
        // Padded to whole quanta, and canonical (RFC 4648 §3.2, §3.5): PHP's strict decoder also takes
        // `YQ` without its `==` and `QR==` with stray bits.
        $trimmed = str_replace(["\r", "\n"], '', $value);
        if ($trimmed === '' || strlen($trimmed) % 4 !== 0) {
            return false;
        }
        $decoded = base64_decode($trimmed, true);
        if ($decoded === false) {
            return false;
        }

        return rtrim(base64_encode($decoded), '=') === rtrim($trimmed, '=');
    }

    /**
     * The integer range an OpenAPI numeric format implies: `int32` / `int64` / `uint32` / `uint64`
     * hold whole numbers inside their range. `float` / `double` are PHP's double and add no bound.
     *
     * @return array<int, string>
     */
    public static function validateNumericFormat(string $subject, int|float $value, string $format): array
    {
        return match ($format) {
            'int32' => self::validateIntegerFormat($subject, $value, -2147483648, 2147483647, $format),
            'int64' => self::validateIntegerFormat($subject, $value, PHP_INT_MIN, PHP_INT_MAX, $format),
            'uint32' => self::validateIntegerFormat($subject, $value, 0, 4294967295, $format),
            // 2^64-1 exceeds PHP_INT_MAX, so the upper bound can only be expressed as a float.
            'uint64' => self::validateIntegerFormat($subject, $value, 0, 18446744073709551615.0, $format),
            default => [],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function validateIntegerFormat(string $subject, int|float $value, int $min, int|float $max, string $format): array
    {
        $maxLabel = $format === 'uint64' ? '18446744073709551615' : (string)$max;

        if (is_float($value) && (is_nan($value) || is_infinite($value) || floor($value) !== $value)) {
            return [sprintf(ValidationError::FormatInteger->template(), $subject, $format)];
        }

        // A float can't represent the int64 boundary: (float)PHP_INT_MAX rounds up to 2^63, so
        // `$value > $max` misses an overflowing float. Any float at or beyond 2^63 is refused.
        // `uint64` gets no such guard on purpose: its maximum and 2^64 are THE SAME float once decoded,
        // and refusing the documented maximum costs more than accepting one impossible value.
        if (is_float($value) && $format === 'int64' && $value >= 9223372036854775808.0) {
            return [sprintf(ValidationError::FormatRange->template(), $subject, $format, (string)$min, $maxLabel)];
        }

        if ($value < $min || $value > $max) {
            return [sprintf(ValidationError::FormatRange->template(), $subject, $format, (string)$min, $maxLabel)];
        }

        return [];
    }

    /**
     * `multipleOf` as JSON means it: the quotient is a whole number in DECIMAL. A float ratio with a
     * tolerance said `1e-12` is a multiple of `0.1`. Both numbers are read at the shortest decimal
     * spelling that round-trips, scaled to one exponent, and divided as a digit string.
     */
    public static function isDecimalMultiple(int|float $value, int|float $of): bool
    {
        if (!is_finite((float)$value) || !is_finite((float)$of) || $of <= 0) {
            return false;
        }
        [$valueDigits, $valueExponent] = self::decimalParts($value);
        [$ofDigits, $ofExponent] = self::decimalParts($of);
        if ($valueDigits === '0') {
            return true;
        }
        $shift = $valueExponent - $ofExponent;
        if ($shift < 0) {
            // Scaling the value down must not cut off a non-zero digit.
            if (strlen($valueDigits) <= -$shift || substr($valueDigits, $shift) !== str_repeat('0', -$shift)) {
                return false;
            }
            $valueDigits = substr($valueDigits, 0, $shift);
        } else {
            $valueDigits .= str_repeat('0', $shift);
        }
        // Seventeen digits at most, so `$remainder * 10` cannot overflow; only an integer divisor
        // can be longer, and next to a float value that is past exactness anyway.
        if (strlen($ofDigits) > 17) {
            return fmod((float)$value, (float)$of) === 0.0;
        }
        $divisor = (int)$ofDigits;
        $remainder = 0;
        foreach (str_split($valueDigits) as $digit) {
            $remainder = ($remainder * 10 + (int)$digit) % $divisor;
        }

        return $remainder === 0;
    }

    /**
     * @return array{0: string, 1: int} significant digits and the power of ten they are scaled by
     */
    public static function decimalParts(int|float $number): array
    {
        if (is_int($number)) {
            return [ltrim((string)$number, '-'), 0];
        }
        $number = abs($number);
        $rendered = sprintf('%.16e', $number);
        for ($precision = 0; $precision < 17; $precision++) {
            $candidate = sprintf('%.' . $precision . 'e', $number);
            if ((float)$candidate === $number) {
                $rendered = $candidate;
                break;
            }
        }
        [$mantissa, $exponent] = explode('e', $rendered);
        $fraction = strlen(explode('.', $mantissa . '.')[1]);
        $digits = ltrim(str_replace('.', '', $mantissa), '0');

        return [$digits === '' ? '0' : $digits, (int)$exponent - $fraction];
    }

    /** A number as a message spells it: the JSON spelling, so `1.0E-5` reads `1.0e-5`. */
    public static function stringifyNumber(int|float $value): string
    {
        $rendered = json_encode($value);

        return is_string($rendered) ? $rendered : (string)$value;
    }

    /**
     * The numeric keywords: what the canonical form writes as a JSON number.
     *
     * @var list<string>
     */
    public const array NUMBER_KEYWORDS = [
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength',
        'minItems', 'maxItems', 'minProperties', 'maxProperties', 'minContains', 'maxContains',
    ];

    /**
     * A schema's numeric keywords in their canonical form — what `SchemaNormalizer` writes for a document
     * and what the runtime validator applies to a raw schema handed to its public `validate()`:
     *
     * - a number written as a string (`minimum: "5"`) is that number;
     * - the OpenAPI 3.0 boolean `exclusiveMinimum: true` beside a numeric `minimum` is the numeric
     *   `exclusiveMinimum` (the same for the maximum); a `false` flag, or a flag beside no numeric bound,
     *   modifies nothing and goes.
     *
     * So every check downstream reads ONE spelling: a bound is an int or a float, and an `exclusive*`
     * is a bound of its own. The array is returned unchanged when it is already canonical.
     *
     * @param array<array-key, mixed> $schema
     * @param list<string> $keywords the numeric keywords to look at, all of them by default
     * @return array<array-key, mixed>
     */
    public static function withCanonicalNumbers(array $schema, array $keywords = self::NUMBER_KEYWORDS): array
    {
        foreach ($keywords as $keyword) {
            $value = $schema[$keyword] ?? null;
            if (is_string($value) && is_numeric($value)) {
                $schema[$keyword] = self::canonicalNumber($value);
            }
        }
        foreach (['minimum' => 'exclusiveMinimum', 'maximum' => 'exclusiveMaximum'] as $bound => $exclusive) {
            $flag = $schema[$exclusive] ?? null;
            if (!is_bool($flag)) {
                continue;
            }
            $value = $schema[$bound] ?? null;
            if ($flag && (is_int($value) || is_float($value))) {
                $schema[$exclusive] = $value;
                $schema = self::withoutKeyword($schema, $bound);

                continue;
            }
            $schema = self::withoutKeyword($schema, $exclusive);
        }

        return $schema;
    }

    /** A numeric string as the int or float it spells; anything else as it is. */
    public static function canonicalNumber(mixed $value): mixed
    {
        if (!is_string($value) || !is_numeric($value)) {
            return $value;
        }
        return filter_var($value, FILTER_VALIDATE_INT) !== false ? (int)$value : (float)$value;
    }

    /**
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    public static function withoutKeyword(array $schema, string $keyword): array
    {
        $rest = [];
        foreach ($schema as $key => $value) {
            if ($key !== $keyword) {
                $rest[$key] = $value;
            }
        }

        return $rest;
    }

    /** A count keyword's value as an integer: an int, or a float with no fraction. */
    public static function intConstraint(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int)$value;
        }

        return null;
    }

    /**
     * `minimum`, `maximum`, `exclusiveMinimum`, `exclusiveMaximum` and `multipleOf` over a number, in their
     * canonical form only: every bound an int or a float, a 3.0 boolean `exclusiveMinimum` already written as
     * the numeric one. Two integers compare as integers — the only way
     * `9007199254740993` can be told from `9007199254740992` — anything else as floats; a message keeps an
     * integer bound an integer.
     *
     * @param array<array-key, mixed> $schema
     * @return array<int, string>
     */
    public static function numericErrors(string $subject, int|float $value, array $schema): array
    {
        $errors = [];

        $exclusiveMinimum = $schema['exclusiveMinimum'] ?? null;
        if ((is_int($exclusiveMinimum) || is_float($exclusiveMinimum)) && !($value > $exclusiveMinimum)) {
            $errors[] = sprintf(ValidationError::ExclusiveMinimum->template(), $subject, self::stringifyNumber($exclusiveMinimum));
        }
        $minimum = $schema['minimum'] ?? null;
        if ((is_int($minimum) || is_float($minimum)) && !($value >= $minimum)) {
            $errors[] = sprintf(ValidationError::Minimum->template(), $subject, self::stringifyNumber($minimum));
        }

        $exclusiveMaximum = $schema['exclusiveMaximum'] ?? null;
        if ((is_int($exclusiveMaximum) || is_float($exclusiveMaximum)) && !($value < $exclusiveMaximum)) {
            $errors[] = sprintf(ValidationError::ExclusiveMaximum->template(), $subject, self::stringifyNumber($exclusiveMaximum));
        }
        $maximum = $schema['maximum'] ?? null;
        if ((is_int($maximum) || is_float($maximum)) && !($value <= $maximum)) {
            $errors[] = sprintf(ValidationError::Maximum->template(), $subject, self::stringifyNumber($maximum));
        }

        $multipleOf = $schema['multipleOf'] ?? null;
        if (is_int($value) && is_int($multipleOf) && $multipleOf > 0) {
            // Two integers: exact. Through floats 9007199254740993 was "not a multiple of 3".
            if ($value % $multipleOf !== 0) {
                $errors[] = sprintf(ValidationError::MultipleOf->template(), $subject, (string)$multipleOf);
            }
        } elseif ((is_int($multipleOf) || is_float($multipleOf)) && $multipleOf > 0 && !self::isDecimalMultiple($value, $multipleOf)) {
            // Not a decimal multiple — but a float COMPUTED in PHP (`3 * 1e-8`) is off by one ulp, so a
            // whole, NON-ZERO ratio within 1e-9 still counts (a tolerance around zero said `1e-12` is a
            // multiple of `0.1`). Only for a value that LOOKS computed, 16 or more significant digits: a
            // JSON number is spelled as sent, and `1.0000000001` is no multiple of 1. Past 2^53 every
            // ratio is whole.
            $ratio = $value / $multipleOf;
            if (
                round($ratio) === 0.0
                || abs($ratio - round($ratio)) > 1e-9
                || abs($ratio) >= 2 ** 53
                || self::significantDigits((float)$value) < 16
            ) {
                $errors[] = sprintf(ValidationError::MultipleOf->template(), $subject, self::stringifyNumber($multipleOf));
            }
        }

        return $errors;
    }

    /** How many significant digits the shortest round-trip spelling of a float has. */
    public static function significantDigits(float $value): int
    {
        $mantissa = (string)preg_replace('/[eE].*$/', '', ltrim(var_export($value, true), '-'));

        return strlen(rtrim(ltrim(str_replace('.', '', $mantissa), '0'), '0'));
    }

    /**
     * `minLength` / `maxLength` over a string of `$length` characters — the caller counts them once, since
     * it also needs the count to skip a pattern over a value already too long.
     *
     * @param array<array-key, mixed> $schema
     * @return array<int, string>
     */
    public static function lengthErrors(string $subject, int $length, array $schema): array
    {
        $errors = [];
        // An integer, as a document writes a length, is read without a call: this runs for every string.
        $minLength = $schema['minLength'] ?? null;
        $minLength = is_int($minLength) ? $minLength : self::intConstraint($minLength);
        if ($minLength !== null && $length < $minLength) {
            $errors[] = sprintf(ValidationError::MinLength->template(), $subject, (string)$minLength);
        }
        $maxLength = $schema['maxLength'] ?? null;
        $maxLength = is_int($maxLength) ? $maxLength : self::intConstraint($maxLength);
        if ($maxLength !== null && $length > $maxLength) {
            $errors[] = sprintf(ValidationError::MaxLength->template(), $subject, (string)$maxLength);
        }

        return $errors;
    }

    /**
     * `minItems` / `maxItems` over a list of `$count` items, the counts in their canonical form.
     *
     * @param array<array-key, mixed> $schema
     * @return array<int, string>
     */
    public static function itemCountErrors(string $subject, int $count, array $schema): array
    {
        $errors = [];
        $minItems = self::intConstraint($schema['minItems'] ?? null);
        if ($minItems !== null && $count < $minItems) {
            $errors[] = sprintf(ValidationError::MinItems->template(), $subject, (string)$minItems);
        }
        $maxItems = self::intConstraint($schema['maxItems'] ?? null);
        if ($maxItems !== null && $count > $maxItems) {
            $errors[] = sprintf(ValidationError::MaxItems->template(), $subject, (string)$maxItems);
        }

        return $errors;
    }

    /**
     * `minProperties` / `maxProperties` over an object of `$count` members, the counts in their canonical
     * form. The caller counts: which members an object has is the host's question.
     *
     * @param array<array-key, mixed> $schema
     * @return array<int, string>
     */
    public static function propertyCountErrors(string $subject, int $count, array $schema): array
    {
        $errors = [];
        $minProperties = self::intConstraint($schema['minProperties'] ?? null);
        if ($minProperties !== null && $count < $minProperties) {
            $errors[] = sprintf(ValidationError::MinProperties->template(), $subject, (string)$minProperties, $minProperties === 1 ? 'property' : 'properties');
        }
        $maxProperties = self::intConstraint($schema['maxProperties'] ?? null);
        if ($maxProperties !== null && $count > $maxProperties) {
            $errors[] = sprintf(ValidationError::MaxProperties->template(), $subject, (string)$maxProperties, $maxProperties === 1 ? 'property' : 'properties');
        }

        return $errors;
    }

    /**
     * `minContains` (one by default) / `maxContains` over the `$matchCount` items that matched `contains`,
     * the counts in their canonical form.
     *
     * @param array<array-key, mixed> $schema
     * @return array<int, string>
     */
    public static function containsCountErrors(string $subject, int $matchCount, array $schema): array
    {
        $errors = [];
        $minContains = self::intConstraint($schema['minContains'] ?? null) ?? 1;
        if ($matchCount < $minContains) {
            $errors[] = sprintf(ValidationError::MinContains->template(), $subject, (string)$minContains);
        }
        $maxContains = self::intConstraint($schema['maxContains'] ?? null);
        if ($maxContains !== null && $matchCount > $maxContains) {
            $errors[] = sprintf(ValidationError::MaxContains->template(), $subject, (string)$maxContains);
        }

        return $errors;
    }

    /**
     * `uniqueItems: true` over a list: JSON equality, by fingerprint. An item whose fingerprint could not be
     * taken is no verdict — the equality limit is reported instead, and the caller treats it as unfinished.
     *
     * @param array<array-key, mixed> $items
     * @return array<int, string>
     */
    public static function uniqueItemsErrors(string $subject, array $items): array
    {
        $seen = [];
        foreach ($items as $item) {
            $fingerprint = self::jsonValueFingerprint($item);
            if ($fingerprint === null) {
                return [sprintf(ValidationError::EqualityLimit->template(), $subject)];
            }
            if (array_key_exists($fingerprint, $seen)) {
                return [sprintf(ValidationError::UniqueItems->template(), $subject)];
            }
            $seen[$fingerprint] = true;
        }

        return [];
    }

    /**
     * `enum`: the value must equal one of the members, by JSON equality (no scalar coercion). The
     * equality limit — a value too deep to fingerprint — is reported as such, never as a mismatch.
     *
     * @param array<array-key, mixed> $enum
     * @return array<int, string>
     */
    public static function enumErrors(string $subject, mixed $value, array $enum): array
    {
        $fingerprint = self::jsonValueFingerprint($value);
        if ($fingerprint === null) {
            return [sprintf(ValidationError::EqualityLimit->template(), $subject)];
        }
        $allowed = [];
        foreach ($enum as $candidate) {
            if (self::equalsSchemaValue(fingerprint: $fingerprint, value: $value, schemaValue: $candidate)) {
                return [];
            }
            $candidate = self::schemaValue($candidate);
            $json = json_encode($candidate);
            $allowed[] = $json !== false ? $json : var_export($candidate, true);
        }

        return [sprintf(ValidationError::NotInEnum->template(), $subject, implode(', ', $allowed))];
    }

    /**
     * `const`: the value must equal it, by JSON equality, nested containers included.
     *
     * @return array<int, string>
     */
    public static function constErrors(string $subject, mixed $value, mixed $const): array
    {
        $fingerprint = self::jsonValueFingerprint($value);
        if ($fingerprint === null) {
            return [sprintf(ValidationError::EqualityLimit->template(), $subject)];
        }
        if (self::equalsSchemaValue(fingerprint: $fingerprint, value: $value, schemaValue: $const)) {
            return [];
        }
        $const = self::schemaValue($const);
        $expected = json_encode($const);

        return [sprintf(ValidationError::NotConst->template(), $subject, $expected !== false ? $expected : var_export($const, true))];
    }

    /**
     * Whether a value (its fingerprint given) equals a `const` or an `enum` item. Where the host holds
     * objects as PHP arrays ({@see listStandsForObject()}), an object whose keys read as a list
     * (`{"0": "a"}`) arrived as the list, and the list is compared too.
     */
    public static function equalsSchemaValue(string $fingerprint, mixed $value, mixed $schemaValue): bool
    {
        $decoded = self::schemaValue($schemaValue);
        if ($fingerprint === self::jsonValueFingerprint($decoded)) {
            return true;
        }

        return self::listStandsForObject($value)
            && $decoded !== self::schemaValue(value: $schemaValue, objectsAsArrays: true)
            && $fingerprint === self::jsonValueFingerprint(self::schemaValue(value: $schemaValue, objectsAsArrays: true));
    }

    /**
     * HOOK — whether a PHP list may be an object the host decoded into an array. Never in the runtime
     * services, which keep objects as `stdClass`.
     */
    public static function listStandsForObject(mixed $value): bool
    {
        return false;
    }

    /**
     * The subject of a member of an object: `<subject>.<name>`, the name in double quotes where it holds what
     * a path is read by — a dot, a bracket, a space, a quote or a backslash (escaped) — or is empty. Read back,
     * `."pc.comment"` is the member named `pc.comment` and `.pc.comment` the member `comment` of `pc`: before
     * 5.3 both were `.pc.comment`, and a refusal of one was reported under the name of the other.
     */
    public static function memberSubject(string $subject, string|int $name): string
    {
        $name = (string)$name;
        if ($name !== '' && strpbrk($name, '.[ "\\') === false) {
            return $subject . '.' . $name;
        }

        return $subject . '."' . str_replace(['\\', '"'], ['\\\\', '\"'], $name) . '"';
    }

    /**
     * A value written in a schema — a `const`, an `enum` item, a `default` — as JSON reads it. A schema
     * is PHP arrays, where `{}` and `{"0": "a"}` would be lists; the generator writes such an object as
     * `['x-php-object' => <members>]`, and here it is the object again.
     */
    public static function schemaValue(mixed $value, bool $objectsAsArrays = false): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $marked = count($value) === 1 && array_key_exists('x-php-object', $value) && is_array($value['x-php-object']);
        $members = [];
        foreach ($marked ? $value['x-php-object'] : $value as $key => $item) {
            $members[$key] = self::schemaValue(value: $item, objectsAsArrays: $objectsAsArrays);
        }

        return $marked && !$objectsAsArrays ? (object)$members : $members;
    }

    /**
     * The sentence for a value `type` refused — the caller has asked its own type matcher. One name gets
     * the message that says what went wrong where a bare "must be of type" would mislead: an associative
     * array for `array`, an integer past PHP's range (it arrives as a float with no fraction, an integer
     * by JSON Schema), a number past the float range. A list of names is named as the list.
     */
    public static function typeError(string $subject, mixed $value, mixed $type): string
    {
        if (is_array($type)) {
            return sprintf(ValidationError::Type->template(), $subject, implode('|', array_filter($type, 'is_string')));
        }
        $name = is_string($type) ? $type : '';

        return match (true) {
            $name === 'array' && is_array($value) => sprintf(ValidationError::AssociativeArray->template(), $subject),
            $name === 'integer' && is_float($value) && is_finite($value) && floor($value) === $value => sprintf(
                ValidationError::IntegerRange->template(),
                $subject,
                (string)PHP_INT_MIN,
                (string)PHP_INT_MAX,
                sprintf('%.0F', $value),
            ),
            in_array($name, ['number', 'integer'], true) && is_float($value) && !is_finite($value) => sprintf(ValidationError::FiniteNumber->template(), $subject),
            default => sprintf(ValidationError::Type->template(), $subject, $name),
        };
    }

    /** A value's JSON type as OpenAPI names it, so both halves of a message speak one vocabulary. */
    public static function jsonTypeName(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => array_is_list($value) ? 'array' : 'object',
            default => 'object',
        };
    }

    /**
     * The sentence for a `oneOf` / `anyOf` no branch gave a reason against: every branch was gated out by
     * its declared type. Naming the types the union does accept, in document order and without repeats
     * (`integer or string`), turns an unactionable sentence into one the caller can act on.
     *
     * @param array<array-key, mixed> $branches
     */
    public static function unionMismatchError(string $subject, string $kind, array $branches, mixed $value): string
    {
        $types = [];
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $declared = is_array($branch['type'] ?? null) ? $branch['type'] : [$branch['type'] ?? null];
            foreach ($declared as $type) {
                if (is_string($type) && $type !== '' && !in_array($type, $types, true)) {
                    $types[] = $type;
                }
            }
        }
        if ($types === []) {
            return sprintf(ValidationError::NoBranch->template(), $subject, $kind);
        }
        $last = array_pop($types);
        $expected = $types === [] ? $last : implode(', ', $types) . ' or ' . $last;

        return sprintf(ValidationError::NoBranchExpected->template(), $subject, $kind, $expected, self::jsonTypeName($value));
    }

    /**
     * The sentence for a value its `not` matched. `not: {}` is how a boolean schema `false` is spelled once
     * expanded, and a document that wrote `false` never mentioned `not`: it reads as the refusal it is.
     *
     * @param array<array-key, mixed> $not
     */
    public static function notError(string $subject, array $not): string
    {
        return $not === []
            ? sprintf(ValidationError::NotAllowed->template(), $subject)
            : sprintf(ValidationError::MatchesNot->template(), $subject);
    }

    /**
     * `contentEncoding` / `contentMediaType` over a string, up to the embedded document: the string must
     * decode under the encoding, the decoded bytes must parse as a JSON media type. `judge` says whether a
     * `contentSchema` is left for the caller to apply to `document` (decoded with its objects as
     * `\stdClass`: decoded to arrays, `[]` passed `type: object`). An unknown encoding or a media type that
     * is not JSON asserts nothing further.
     *
     * @param array<array-key, mixed> $schema
     * @return array{errors: array<int, string>, document: mixed, judge: bool}
     */
    public static function contentDocument(string $subject, string $value, array $schema): array
    {
        $decoded = $value;
        $encoding = $schema['contentEncoding'] ?? null;
        if (is_string($encoding)) {
            $decodedValue = self::decodeContent($value, $encoding);
            if ($decodedValue === null) {
                return ['errors' => [sprintf(ValidationError::ContentEncoding->template(), $subject, $encoding)], 'document' => null, 'judge' => false];
            }
            $decoded = $decodedValue;
        }
        $mediaType = $schema['contentMediaType'] ?? null;
        if (!is_string($mediaType) || !self::isJsonMediaType($mediaType)) {
            return ['errors' => [], 'document' => null, 'judge' => false];
        }
        $document = json_decode($decoded);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['errors' => [sprintf(ValidationError::ContentMediaType->template(), $subject, $mediaType)], 'document' => null, 'judge' => false];
        }
        $contentSchema = $schema['contentSchema'] ?? null;

        return ['errors' => [], 'document' => $document, 'judge' => is_array($contentSchema) && $contentSchema !== []];
    }

    /**
     * What a property's own constraints say about `null`: the OpenAPI 3.0 `nullable` when it is there,
     * `true` for a `null` type (3.1 `type: [string, "null"]`), a `oneOf` / `anyOf` member that admits
     * null or an `allOf` every member of which lets it through (one of them saying so), and null when
     * they say nothing — the caller then decides by whether the property is required and its PHP type
     * admits null. The deserializer reads a property's null (and a list item's) by it, and the validator
     * a raw object's property, so a null the one refuses is never one the other lets in.
     *
     * @param array<array-key, mixed> $constraints
     */
    public static function constraintsAdmitNull(array $constraints): ?bool
    {
        if (array_key_exists('nullable', $constraints)) {
            return $constraints['nullable'] === true;
        }
        if (self::typeAdmitsNull($constraints['type'] ?? null)) {
            return true;
        }
        // The members are read through nested unions: `allOf: [{type: string, nullable: true}]` on an
        // optional property took its null for "just optional" and refused it.
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            if (self::compositionNullStance($constraints, $keyword, 0) === true) {
                return true;
            }
        }

        return null;
    }

    /**
     * Whether a schema lets `null` through: true when it says so (`nullable: true`, a `null` type, an
     * `enum` or `const` that lists null, a composition that does), null when it does not speak about
     * null at all (no `type`, `nullable`, `enum`, `const` or composition that does), false when it
     * keeps null out.
     *
     * @param array<array-key, mixed> $schema
     */
    public static function schemaNullStance(array $schema, int $depth): ?bool
    {
        $stances = [];
        if (array_key_exists('nullable', $schema)) {
            $stances[] = $schema['nullable'] === true;
        } elseif (array_key_exists('type', $schema)) {
            $stances[] = self::typeAdmitsNull($schema['type']);
        }
        if (array_key_exists('enum', $schema)) {
            $stances[] = is_array($schema['enum']) && in_array(null, $schema['enum'], true);
        }
        if (array_key_exists('const', $schema)) {
            $stances[] = $schema['const'] === null;
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            $stances[] = self::compositionNullStance($schema, $keyword, $depth);
        }

        return self::allNullStances($stances);
    }

    /**
     * A `oneOf` / `anyOf` lets null through when one member does (a member that does not speak about
     * null lets everything through); an `allOf` when every member does. Null when the keyword is absent
     * or its members do not speak about null, false past the nesting bound.
     *
     * @param array<array-key, mixed> $schema
     */
    public static function compositionNullStance(array $schema, string $keyword, int $depth): ?bool
    {
        $members = $schema[$keyword] ?? null;
        if (!is_array($members) || $members === []) {
            return null;
        }
        if ($depth >= self::MAX_NESTED_UNION_DEPTH) {
            return false;
        }
        $stances = [];
        foreach ($members as $member) {
            $stances[] = is_array($member) ? self::schemaNullStance($member, $depth + 1) : null;
        }
        if ($keyword === 'allOf') {
            return self::allNullStances($stances);
        }
        if (in_array(true, $stances, true)) {
            return true;
        }

        return in_array(null, $stances, true) ? null : false;
    }

    /**
     * Stances that must all hold: false when one keeps null out, true when one lets it through and the
     * rest do not speak, null when none speaks.
     *
     * @param list<bool|null> $stances
     */
    public static function allNullStances(array $stances): ?bool
    {
        if (in_array(false, $stances, true)) {
            return false;
        }

        return in_array(true, $stances, true) ? true : null;
    }

    /** Whether a `type` — one name or a list — admits null: `null`, or a list naming it. */
    public static function typeAdmitsNull(mixed $type): bool
    {
        return $type === 'null' || (is_array($type) && in_array('null', $type, true));
    }

    /**
     * JSON equality: numeric value, unordered object keys, ordered lists, no scalar coercion.
     * A missing fingerprint means traversal could not finish; callers must reject it.
     */
    public static function jsonValueFingerprint(mixed $value, int $depth = 0): ?string
    {
        if ($depth >= self::MAX_VALIDATION_DEPTH) {
            return null;
        }
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return serialize($value);
            }
            // The upper bound is exclusive: (float)PHP_INT_MAX is already 2^63.
            if ($value >= PHP_INT_MIN && $value < -(float)PHP_INT_MIN && floor($value) === $value) {
                $value = (int)$value;
            } else {
                // Binary representation stays exact even when serialize_precision is overridden.
                return 'float:' . bin2hex(pack('E', $value));
            }
        }
        // A hydrated date has no public state: through get_object_vars() every date was `{}`, so two
        // distinct dates were equal under uniqueItems.
        if ($value instanceof DateTimeInterface) {
            return 'date-time:' . $value->format('Y-m-d\TH:i:s.uP');
        }
        $isObject = is_object($value) || (is_array($value) && !array_is_list($value));
        if (is_object($value)) {
            $value = self::objectPayload($value);
        }
        if (!is_array($value)) {
            return serialize($value);
        }
        if ($isObject) {
            ksort($value, SORT_STRING);
        }
        $members = [];
        foreach ($value as $key => $item) {
            $fingerprint = self::jsonValueFingerprint($item, $depth + 1);
            if ($fingerprint === null) {
                return null;
            }
            $members[$key] = $fingerprint;
        }

        return ($isObject ? 'object:' : 'array:') . serialize($members);
    }

    /**
     * HOOK — an object as the payload it stands for: a generated DTO by its own wire view, any other
     * object by its public state.
     *
     * @return array<array-key, mixed>
     */
    public static function objectPayload(object $value): array
    {
        return self::generatedDtoPayload($value) ?? get_object_vars($value);
    }

    /**
     * A generated DTO's payload, or null for any other object and for a DTO missing a required field —
     * the deserializer reports that itself, and the object keywords are skipped rather than reported a
     * second, vaguer time.
     *
     * @return array<string, mixed>|null
     */
    public static function generatedDtoPayload(mixed $value): ?array
    {
        if (!$value instanceof GeneratedDtoInterface || $value instanceof BackedEnum) {
            return null;
        }

        try {
            return $value->toArray();
        } catch (LogicException $e) {
            // The ONE expected failure. Anything else is a defect in the generated code and must surface:
            // catching Throwable hid a `TypeError` from the map-item cast. Same narrow catch as
            // `DtoNormalizer::tryFastArray()`.
            if (!str_contains($e->getMessage(), GeneratedDtoInterface::FIELD_NOT_PROVIDED_MESSAGE)) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Decodes `contentEncoding`, or null when the value is not valid in it. The identity codecs
     * (`7bit`, `8bit`, `binary`) and an unknown one (`base32`) take the value as it is.
     */
    public static function decodeContent(string $value, string $encoding): ?string
    {
        switch (strtolower($encoding)) {
            case 'base64':
                if (!self::isValidBase64($value)) {
                    return null;
                }
                $decoded = base64_decode($value, true);

                return $decoded === false ? null : $decoded;
            case 'base16':
                if ($value === '') {
                    return '';
                }
                if (strlen($value) % 2 !== 0 || !ctype_xdigit($value)) {
                    return null;
                }
                $decoded = hex2bin($value);

                return $decoded === false ? null : $decoded;
            case 'quoted-printable':
                return quoted_printable_decode($value);
            default:
                return $value;
        }
    }

    /** `application/json` and every structured-suffix `+json` type (`application/ld+json`, …). */
    public static function isJsonMediaType(string $mediaType): bool
    {
        $normalized = strtolower(trim(explode(';', $mediaType)[0]));

        return $normalized === 'application/json' || str_ends_with($normalized, '+json');
    }

    /**
     * The one wire-shape question the type check cannot answer: a JSON array where only `object` is
     * allowed. `type: object` accepts any PHP array, because a hydrated map `{}` IS `[]` — but an
     * embedded document is decoded with its objects as stdClass, so every array in it is a JSON array.
     * Walked along the keywords that address a position; a union branch cannot be decided alone and is
     * left to the ordinary check.
     *
     * @return array<int, string>
     */
    public static function contentShapeErrors(string $subject, mixed $value, mixed $schema, int $depth): array
    {
        if (!is_array($schema) || $depth >= self::MAX_VALIDATION_DEPTH) {
            return [];
        }

        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);
        if (is_array($value) && in_array('object', $types, true) && !in_array('array', $types, true)) {
            return [sprintf(ValidationError::Type->template(), $subject, implode('|', array_filter($types, 'is_string')))];
        }

        $errors = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            array_push($errors, ...self::contentShapeErrors($subject, $value, $branch, $depth + 1));
        }

        if ($value instanceof stdClass) {
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $extra = is_array($schema['patternProperties'] ?? null) ? null : ($schema['additionalProperties'] ?? null);
            foreach (get_object_vars($value) as $name => $member) {
                array_push($errors, ...self::contentShapeErrors(self::memberSubject($subject, $name), $member, $properties[$name] ?? $extra, $depth + 1));
                if (count($errors) >= self::MAX_REPORTED_ERRORS) {
                    return $errors;
                }
            }
        } elseif (is_array($value)) {
            $prefix = is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [];
            foreach ($value as $index => $member) {
                array_push($errors, ...self::contentShapeErrors("{$subject}[{$index}]", $member, $prefix[$index] ?? $schema['items'] ?? null, $depth + 1));
                if (count($errors) >= self::MAX_REPORTED_ERRORS) {
                    return $errors;
                }
            }
        }

        return $errors;
    }

    /**
     * A document pattern (ECMA-262) as a delimited PCRE regex: an already escaped delimiter is not
     * escaped twice, `\d` `\w` `\b` keep their ASCII meaning under the Unicode modifier, and the
     * escapes and classes PCRE spells differently are translated.
     */
    public static function delimitPattern(string $pattern, bool $unicode = true): string
    {
        $delimited = '#';
        $length = strlen($pattern);
        $inClass = false;
        $classOpenedAt = -1;
        for ($i = 0; $i < $length; $i++) {
            $character = $pattern[$i];
            if ($character === '\\' && $i + 1 < $length) {
                $next = $pattern[$i + 1];
                // ECMA-262 `\uXXXX` and `\u{X…}` are PCRE's `\x{…}`; PCRE has no `\u` at all.
                if ($next === 'u' && preg_match('/\G(?:\{([0-9A-Fa-f]{1,6})\}|([0-9A-Fa-f]{4}))/', $pattern, $hex, 0, $i + 2) === 1) {
                    $delimited .= '\x{' . ($hex[1] !== '' ? $hex[1] : $hex[2]) . '}';
                    $i += 1 + strlen($hex[0]);
                    continue;
                }
                // ECMA-262 `\p{…}` under the `u` flag names a property as PCRE does not, and the name is
                // translated. Without the flag it is a plain `p`.
                if ($unicode && ($next === 'p' || $next === 'P') && preg_match('/\G\{([A-Za-z0-9_]+(?:=[A-Za-z0-9_]+)?)\}/', $pattern, $property, 0, $i + 2) === 1) {
                    $delimited .= '\\' . $next . '{' . self::unicodePropertyName($property[1]) . '}';
                    $i += 1 + strlen($property[0]);
                    continue;
                }
                $i++;
                // ECMA-262 `\v` is the one vertical TAB; PCRE's is a class that also holds `\n` and `\r`.
                if ($next === 'v') {
                    $delimited .= '\x{B}';
                    continue;
                }
                // ECMA-262 `\d` `\w` `\b` are ASCII, even under its `u` flag. PHP's `u` also turns on
                // Unicode properties, where `\d` matches `٣` and `\w` matches `ж`: spell them out. Inside
                // a class as ranges; `\b` there is a backspace in both dialects.
                $ascii = !$unicode ? null : ($inClass ? match ($next) {
                    'd' => '0-9',
                    'D' => '\x{0}-\x{2F}\x{3A}-\x{10FFFF}',
                    'w' => 'A-Za-z0-9_',
                    'W' => '\x{0}-\x{2F}\x{3A}-\x{40}\x{5B}-\x{5E}\x{60}\x{7B}-\x{10FFFF}',
                    default => null,
                } : match ($next) {
                    'd' => '[0-9]',
                    'D' => '[^0-9]',
                    'w' => '[A-Za-z0-9_]',
                    'W' => '[^A-Za-z0-9_]',
                    'b' => '(?:(?<=[A-Za-z0-9_])(?![A-Za-z0-9_])|(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]))',
                    'B' => '(?:(?<=[A-Za-z0-9_])(?=[A-Za-z0-9_])|(?<![A-Za-z0-9_])(?![A-Za-z0-9_]))',
                    default => null,
                });
                $delimited .= $ascii ?? '\\' . $next;
                continue;
            }
            if ($inClass && $character === '[' && ($pattern[$i + 1] ?? '') === ':') {
                // A POSIX class carries its own `]`; copied whole, it cannot close the outer class.
                $end = strpos($pattern, ':]', $i + 2);
                if ($end !== false) {
                    $delimited .= substr($pattern, $i, $end + 2 - $i);
                    $i = $end + 1;
                    continue;
                }
            }
            // ECMA-262 `[^]` is any character and `[]` none; PCRE reads the `]` as a member and the
            // class never closes, so every value failed as "invalid regex".
            if (!$inClass && $character === '[' && substr($pattern, $i, 3) === '[^]') {
                $delimited .= '[\s\S]';
                $i += 2;
                continue;
            }
            if (!$inClass && $character === '[' && ($pattern[$i + 1] ?? '') === ']') {
                $delimited .= '(?!)';
                $i++;
                continue;
            }
            // ECMA-262 `.` stops at every line terminator; PCRE's stops at `\n` alone.
            if (!$inClass && $character === '.') {
                $delimited .= $unicode ? '[^\n\r\x{2028}\x{2029}]' : '[^\n\r]';
                continue;
            }
            if (!$inClass && $character === '[') {
                $inClass = true;
                $classOpenedAt = ($pattern[$i + 1] ?? '') === '^' ? $i + 1 : $i;
            } elseif ($inClass && $character === ']' && $i > $classOpenedAt + 1) {
                // PCRE reads a `]` right after `[` or `[^` as a literal member, not as the end.
                $inClass = false;
            }
            $delimited .= $character === '#' ? '\#' : $character;
        }

        // `D`: ECMA-262 `$` is the very end. PCRE's also matches before a final `\n`, and
        // `^[a-z]+$` let "abc\n" through to a log line or a header.
        return $delimited . ($unicode ? '#uD' : '#D');
    }

    /**
     * HOOK (the trait writes the table out as a `match`) — the PCRE spelling of an ECMA-262 Unicode
     * property name, the part between the braces of `\p{…}`:
     *
     * - a General_Category value, alone or as `General_Category=…` / `gc=…`: its short name
     *   (`Letter` → `L`, `gc=Lu` → `Lu`);
     * - `Script=…` / `sc=…`: the bare script name, which is how PCRE has always read a script;
     * - anything else — a binary property (`Alphabetic`), `Script_Extensions=…` — as written: PCRE
     *   reads those under the same names, and one it does not know stays a pattern that does not
     *   compile, reported as such.
     */
    public static function unicodePropertyName(string $name): string
    {
        $parts = explode('=', $name, 2);
        if (count($parts) === 1) {
            return self::UNICODE_GENERAL_CATEGORIES[$name] ?? $name;
        }

        return match ($parts[0]) {
            'General_Category', 'gc' => self::UNICODE_GENERAL_CATEGORIES[$parts[1]] ?? $parts[1],
            'Script', 'sc' => $parts[1],
            default => $name,
        };
    }
}
