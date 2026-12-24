<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command;

use PhpToken;

/**
 * The generated classes a generated class's code names, read from its tokens: what `--only` keeps with it and
 * `--exclude` refuses to drop under it (`GeneratedClassFilter`), and what its interpreter constants may point at
 * (`SharedSchemaFolds`). One reading for both: a fold may only be held by a class the code needs already.
 *
 * @internal
 */
final class GeneratedClassReferences
{
    /**
     * The tags whose first word is a type. The rest — `@see`, `@deprecated` — carry text, and the text
     * of a generated docblock is the document's own description.
     */
    private const string TYPE_TAG = '/^(?:(?:phpstan|psalm)-)?(?:var|param|return|throws|property(?:-read|-write)?|extends|implements|mixin|template(?:-\w+)?)$/';

    /**
     * Every generated class the source names: a qualified name (a `use` line, an inline `\Fqcn`), a
     * short name — imported or of the same namespace —, a class string, and the type in a
     * `@var`/`@param`/… tag (not the description after it), which the runtime mode reads to know a
     * list's item class. `header` is what the declaration line itself names: the parent and the
     * implemented interfaces.
     *
     * @param array<int, PhpToken> $tokens
     * @param array<string, mixed> $classes the generated classes, by qualified name
     * @return array{all: list<string>, header: list<string>}
     */
    public static function in(array $tokens, array $classes): array
    {
        $namespace = '';
        $imports = [];
        $names = [];
        $header = [];
        $inHeader = false;
        $headerSeen = false;
        foreach ($tokens as $index => $token) {
            if ($token->id === T_NAMESPACE) {
                $name = self::nextSignificant(tokens: $tokens, index: $index);
                $namespace = $name !== null ? $name->text : '';
                continue;
            }
            if ($token->id === T_USE) {
                $imported = self::nextSignificant(tokens: $tokens, index: $index);
                if ($imported !== null && in_array($imported->id, [T_NAME_QUALIFIED, T_STRING], true)) {
                    $segments = explode('\\', $imported->text);
                    $imports[end($segments)] = $imported->text;
                }
            }
            if (!$headerSeen && in_array($token->id, [T_CLASS, T_INTERFACE, T_ENUM], true)) {
                $previous = self::previousSignificant(tokens: $tokens, index: $index);
                $inHeader = $previous === null || !in_array($previous->id, [T_DOUBLE_COLON, T_NEW], true);
                $headerSeen = $inHeader;
            } elseif ($inHeader && $token->text === '{') {
                $inHeader = false;
            }

            $spelled = [];
            if (in_array($token->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $spelled[] = $token->text;
            } elseif ($token->id === T_CONSTANT_ENCAPSED_STRING) {
                $spelled[] = str_replace('\\\\', '\\', substr($token->text, 1, -1));
            } elseif ($token->id === T_DOC_COMMENT) {
                preg_match_all('/@([\w-]+)[ \t]+([^\n]*)/', $token->text, $tags, PREG_SET_ORDER);
                foreach ($tags as [, $tagName, $tagText]) {
                    if (preg_match(self::TYPE_TAG, $tagName) !== 1) {
                        continue;
                    }
                    preg_match_all('/\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\[A-Za-z_][A-Za-z0-9_]*)*/', self::leadingType($tagText), $words);
                    array_push($spelled, ...$words[0]);
                }
            }
            foreach ($spelled as $name) {
                $resolved = self::resolveName(name: $name, namespace: $namespace, imports: $imports, classes: $classes);
                if ($resolved === null) {
                    continue;
                }
                $names[$resolved] = true;
                if ($inHeader) {
                    $header[] = $resolved;
                }
            }
        }

        return [
            'all' => array_keys($names),
            'header' => $header,
        ];
    }

    /**
     * The type a tag opens with — `array<string, list<Item>>|null` — and not the description after it:
     * `@var string a Holder's note` names no class. The type ends at the first blank outside `<>`, `()`,
     * `{}` and `[]`, so a generic's `, ` stays inside it.
     */
    private static function leadingType(string $tagText): string
    {
        $depth = 0;
        $length = strlen($tagText);
        for ($index = 0; $index < $length; $index++) {
            $character = $tagText[$index];
            if (str_contains('<({[', $character)) {
                $depth++;
            } elseif (str_contains('>)}]', $character)) {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && ctype_space($character)) {
                return substr($tagText, 0, $index);
            }
        }

        return $tagText;
    }

    /**
     * @param array<string, string> $imports
     * @param array<string, mixed> $classes
     */
    private static function resolveName(string $name, string $namespace, array $imports, array $classes): ?string
    {
        $qualified = ltrim($name, '\\');
        $candidates = [$qualified, ltrim($namespace . '\\' . $qualified, '\\')];
        if (array_key_exists($qualified, $imports)) {
            array_unshift($candidates, $imports[$qualified]);
        }
        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $classes)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<int, PhpToken> $tokens
     */
    private static function nextSignificant(array $tokens, int $index): ?PhpToken
    {
        for ($next = $index + 1; $next < count($tokens); $next++) {
            if (!$tokens[$next]->isIgnorable()) {
                return $tokens[$next];
            }
        }

        return null;
    }

    /**
     * @param array<int, PhpToken> $tokens
     */
    private static function previousSignificant(array $tokens, int $index): ?PhpToken
    {
        for ($previous = $index - 1; $previous >= 0; $previous--) {
            if (!$tokens[$previous]->isIgnorable()) {
                return $tokens[$previous];
            }
        }

        return null;
    }
}
