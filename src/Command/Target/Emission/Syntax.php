<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

/**
 * Slot: the PHP syntax the emitted method bodies may use. Every feature is a shorter spelling of code the
 * portable strategy writes longer, with the same behaviour — never a new behaviour. A renderer or template
 * asks by name; an unknown name is an error, so a typo cannot silently fall back to the long form.
 */
interface Syntax extends EmissionStrategy
{
    /** `new Foo($x)->bar()` instead of `(new Foo($x))->bar()` (PHP 8.4). */
    public const string NEW_WITHOUT_PARENTHESES = 'newWithoutParentheses';

    /** `array_any()` / `array_all()` instead of a `foreach` that returns or breaks on the first hit (PHP 8.4). */
    public const string ARRAY_PREDICATES = 'arrayPredicates';

    /** `return clone($this, ['name' => $value]);` instead of a cloned `$copy` assigned and returned (PHP 8.5). */
    public const string CLONE_WITH = 'cloneWith';

    /** `array_last($list)` instead of `$list[array_key_last($list)]` on a list known not to be empty (PHP 8.5). */
    public const string ARRAY_FIRST_LAST = 'arrayFirstLast';

    /** @var list<string> the features PHP 8.4 has */
    public const array PHP84_FEATURES = [self::NEW_WITHOUT_PARENTHESES, self::ARRAY_PREDICATES];

    /** @var list<string> */
    public const array FEATURES = [...self::PHP84_FEATURES, self::CLONE_WITH, self::ARRAY_FIRST_LAST];

    public function uses(string $feature): bool;
}
