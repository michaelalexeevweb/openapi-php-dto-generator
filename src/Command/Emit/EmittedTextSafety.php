<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use PhpToken;

use function count;
use function dechex;
use function implode;
use function ord;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtoupper;
use function substr;

/**
 * The last pass over every generated PHP file: document text that reached a string literal or a comment
 * keeps its VALUE, but no character in it can change what a reviewer sees.
 *
 * A literal written as the document spells it carried the document's bytes into the file as they were:
 *
 *   - a bidirectional control (U+202E, U+2066, …) reorders the rest of its line on screen — Trojan Source,
 *     CVE-2021-42574 — so the code a pull request shows is not the code that runs;
 *   - a NUL byte makes git call the whole file binary, and the diff of everything else in it disappears
 *     behind "Binary files differ";
 *   - a carriage return, a zero-width or line-separator character, invalid UTF-8 hide or move text in a
 *     terminal, an editor or a phpDoc parser.
 *
 * In a single-quoted literal such a character is spelled as a double-quoted escape beside the rest —
 * `('a' . "\u{202E}" . 'b')`, the same string, valid wherever a constant expression is — and in a
 * double-quoted one it is escaped in place. In a comment it is written out as the escape text, since
 * the comment only describes. A file with none of them is returned unchanged, byte for byte.
 *
 * @internal
 */
final class EmittedTextSafety
{
    /**
     * The bytes of every character this pass rewrites, matched byte-wise so that invalid UTF-8 is
     * found too: C0 controls but tab and line feed, DEL, C1 controls, the Arabic letter mark, zero-width
     * and directional marks, the line and paragraph separators, the embedding, override and isolate
     * controls, word joiner and invisible operators, and the byte order mark.
     */
    private const string SUSPECT_BYTES = '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xD8\x9C|\xE2\x80[\x8B-\x8F\xA8-\xAE]|\xE2\x81[\xA0-\xA9]|\xEF\xBB\xBF/';

    /** One well-formed UTF-8 character at the offset. */
    private const string UTF8_CHARACTER = '/\G(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})/';

    public static function apply(string $php): string
    {
        if (!self::needsRewrite($php)) {
            return $php;
        }

        $result = '';
        // A nowdoc has no escapes at all: its text is left as it is.
        $inNowdoc = false;
        foreach (PhpToken::tokenize($php) as $token) {
            $text = $token->text;
            if ($token->id === T_START_HEREDOC) {
                $inNowdoc = str_contains($text, "'");
            }
            if (!self::needsRewrite($text)) {
                $result .= $text;
                continue;
            }
            $result .= match ($token->id) {
                T_CONSTANT_ENCAPSED_STRING => str_starts_with($text, "'")
                    ? self::singleQuoted(substr($text, 1, -1))
                    : self::doubleQuoted($text),
                T_ENCAPSED_AND_WHITESPACE => $inNowdoc ? $text : self::doubleQuoted($text),
                T_COMMENT, T_DOC_COMMENT => self::comment($text),
                default => $text,
            };
        }

        return $result;
    }

    private static function needsRewrite(string $text): bool
    {
        return preg_match(self::SUSPECT_BYTES, $text) === 1 || preg_match('//u', $text) !== 1;
    }

    /**
     * The body of a single-quoted literal, as source, rewritten into runs: the plain ones stay
     * single-quoted, the others become one double-quoted run of escapes.
     */
    private static function singleQuoted(string $body): string
    {
        // Single-quoted semantics: only `\\` and `\'` are escapes, every other backslash is itself.
        $value = '';
        $length = strlen($body);
        for ($i = 0; $i < $length; $i++) {
            if ($body[$i] === '\\' && $i + 1 < $length && ($body[$i + 1] === '\\' || $body[$i + 1] === "'")) {
                $value .= $body[++$i];
                continue;
            }
            $value .= $body[$i];
        }

        $parts = [];
        $plain = '';
        $escaped = '';
        foreach (self::characters($value) as [$character, $escape]) {
            if ($escape === null) {
                if ($escaped !== '') {
                    $parts[] = '"' . $escaped . '"';
                    $escaped = '';
                }
                $plain .= $character;
                continue;
            }
            if ($plain !== '') {
                $parts[] = "'" . PhpEmission::escapeSingleQuoted($plain) . "'";
                $plain = '';
            }
            $escaped .= $escape;
        }
        if ($plain !== '') {
            $parts[] = "'" . PhpEmission::escapeSingleQuoted($plain) . "'";
        }
        if ($escaped !== '') {
            $parts[] = '"' . $escaped . '"';
        }

        return count($parts) === 1 ? $parts[0] : '(' . implode(' . ', $parts) . ')';
    }

    /**
     * A double-quoted literal or a piece of one: each character is replaced by its escape in place. A
     * raw character right after an odd run of backslashes followed a backslash that stood for itself,
     * and that backslash is doubled first, or it would begin the escape.
     */
    private static function doubleQuoted(string $source): string
    {
        $result = '';
        $backslashes = 0;
        foreach (self::characters($source) as [$character, $escape]) {
            if ($escape === null) {
                $result .= $character;
                $backslashes = $character === '\\' ? $backslashes + 1 : 0;
                continue;
            }
            $result .= ($backslashes % 2 === 1 ? '\\' : '') . $escape;
            $backslashes = 0;
        }

        return $result;
    }

    private static function comment(string $text): string
    {
        $result = '';
        foreach (self::characters($text) as [$character, $escape]) {
            $result .= $escape ?? $character;
        }

        return $result;
    }

    /**
     * The characters of `$text`, each with the escape it is written as, or null when it is written as
     * itself. A byte that starts no well-formed UTF-8 character is a character of its own.
     *
     * @return list<array{string, string|null}>
     */
    private static function characters(string $text): array
    {
        $characters = [];
        $length = strlen($text);
        for ($offset = 0; $offset < $length; $offset += strlen($character)) {
            if (preg_match(self::UTF8_CHARACTER, $text, $match, 0, $offset) !== 1) {
                $character = $text[$offset];
                $characters[] = [$character, sprintf('\x%02X', ord($character))];
                continue;
            }
            $character = $match[0];
            if (preg_match(self::SUSPECT_BYTES, $character) !== 1) {
                $characters[] = [$character, null];
                continue;
            }
            $characters[] = [
                $character,
                strlen($character) === 1
                    ? sprintf('\x%02X', ord($character))
                    : '\u{' . strtoupper(dechex(self::codePoint($character))) . '}',
            ];
        }

        return $characters;
    }

    /**
     * The code point of a well-formed UTF-8 character of two or three bytes — every suspect one is.
     */
    private static function codePoint(string $character): int
    {
        return strlen($character) === 2
            ? ((ord($character[0]) & 0x1F) << 6) | (ord($character[1]) & 0x3F)
            : ((ord($character[0]) & 0x0F) << 12) | ((ord($character[1]) & 0x3F) << 6) | (ord($character[2]) & 0x3F);
    }
}
