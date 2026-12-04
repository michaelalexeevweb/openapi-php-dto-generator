<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Docs;

use PHPUnit\Framework\TestCase;

/**
 * `src/` builds an array positively instead of `unset()`ting keys out of it (`array_diff_key()`, or a
 * rebuild that keeps what it wants): the result then states what it IS in one place. PHPStan's
 * `noIsset` bans the sibling construct; nothing bans this one, so it is checked here, on the tokens —
 * a comment that mentions the word is not a use.
 */
final class NoUnsetInSourceTest extends TestCase
{
    public function testSourceHasNoUnset(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            ...(glob($root . '/src/*.php') ?: []),
            ...(glob($root . '/src/*/*.php') ?: []),
            ...(glob($root . '/src/*/*/*.php') ?: []),
        ];
        self::assertNotSame([], $files, 'no PHP files found — the globs are wrong, not the sources');

        $found = [];
        foreach ($files as $path) {
            // Only the construct: a call is `unset` followed by `(`. `case UNSET` and `UnsetValue::UNSET`
            // tokenize as T_UNSET too.
            $tokens = array_values(array_filter(
                array: token_get_all((string)file_get_contents($path)),
                callback: static fn(array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));
            foreach ($tokens as $index => $token) {
                if (is_array($token) && $token[0] === T_UNSET && ($tokens[$index + 1] ?? null) === '('
                    && !in_array($tokens[$index - 1] ?? null, ['::', '->'], true)
                    && !(is_array($tokens[$index - 1] ?? null) && in_array($tokens[$index - 1][0], [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_CASE, T_FUNCTION, T_CONST], true))) {
                    $found[] = sprintf('%s:%d', basename(dirname($path)) . '/' . basename($path), $token[2]);
                }
            }
        }

        self::assertSame([], $found, 'unset() in src/ — rebuild the array instead');
    }
}
