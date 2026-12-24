<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use RuntimeException;

/**
 * Which JSON Schema keyword a framework's NATIVE rule may cover, per mode, and which keywords stay with
 * the emitted interpreter in every mode — one table instead of four lists written separately in the
 * Symfony, Laravel and yii3 rule builders and in `InterpreterConstraintFilter::filterInterpreterConstraints()`.
 *
 * The CONDITIONS under which a rule is emitted stay with each builder (a `Length` needs an integral
 * count, a Laravel `min:` an integer type, a yii3 `Regex` a pattern PCRE compiles…), and each builder
 * returns the keywords it covered for the property in hand. What this table adds:
 *
 * - {@see withoutCovered()} is the one place a property's interpreter schema loses those keywords;
 * - a builder may not report a keyword its mode has no native rule for: {@see withoutCovered()} throws,
 *   so a routing slip ("`format: time` enforced nowhere", "`minProperties` dropped on the class") fails
 *   generation instead of silently moving a keyword between the native rule and the interpreter;
 * - {@see SCALAR_KEYWORDS} is the group the filter keeps for the interpreter only where a property's
 *   scalar keywords are the interpreter's (`allowScalarKeywords`).
 *
 * Nothing here decides a message: a keyword covered natively speaks with the framework's message, one
 * left to the interpreter with the interpreter's, exactly as before the table existed.
 *
 * @internal
 */
final class KeywordCoverage
{
    public const string SYMFONY = 'symfony';

    public const string LARAVEL = 'laravel';

    public const string YII3 = 'yii3';

    /**
     * Keyword => mode => the native rule that covers it there. A keyword or a mode missing here has no
     * native rule: the interpreter checks it.
     *
     * Laravel lists the presence and type keywords too (`required` → `present`/`sometimes`, `nullable`,
     * `type` → `string`/`integer`/…): its rule builder consumes them like any other.
     *
     * @var array<string, array<string, string>>
     */
    public const array NATIVE_RULES = [
        'type' => [self::LARAVEL => 'string|integer|numeric|boolean|array', self::YII3 => 'StringValue|Integer|Number|BooleanValue'],
        'nullable' => [self::LARAVEL => 'nullable'],
        'required' => [self::LARAVEL => 'present|sometimes'],
        // yii3: the raw `In` of a property held as a date, judged as the string it was sent.
        'enum' => [self::SYMFONY => 'Choice', self::LARAVEL => 'Rule::in|Rule::enum', self::YII3 => 'In'],
        'const' => [self::YII3 => 'In'],
        'format' => [self::SYMFONY => 'Email|Uuid|Date|DateTime|Time|Url|Ip|Hostname', self::LARAVEL => 'email|uuid|ipv4|ipv6|date', self::YII3 => 'Email|Ip|Url|Date|DateTime|Time'],
        'pattern' => [self::SYMFONY => 'Regex', self::LARAVEL => 'regex', self::YII3 => 'Regex'],
        'minLength' => [self::SYMFONY => 'Length', self::LARAVEL => 'min', self::YII3 => 'Length'],
        'maxLength' => [self::SYMFONY => 'Length', self::LARAVEL => 'max', self::YII3 => 'Length'],
        'minimum' => [self::SYMFONY => 'Range', self::LARAVEL => 'min', self::YII3 => 'GreaterThanOrEqual'],
        'maximum' => [self::SYMFONY => 'Range', self::LARAVEL => 'max', self::YII3 => 'LessThanOrEqual'],
        'exclusiveMinimum' => [self::SYMFONY => 'GreaterThan', self::YII3 => 'GreaterThan'],
        'exclusiveMaximum' => [self::SYMFONY => 'LessThan', self::YII3 => 'LessThan'],
        'multipleOf' => [self::SYMFONY => 'DivisibleBy', self::LARAVEL => 'multiple_of'],
        'minItems' => [self::SYMFONY => 'Count', self::LARAVEL => 'min', self::YII3 => 'Count'],
        'maxItems' => [self::SYMFONY => 'Count', self::LARAVEL => 'max', self::YII3 => 'Count'],
        'minProperties' => [self::SYMFONY => 'Count', self::LARAVEL => 'min'],
        'maxProperties' => [self::SYMFONY => 'Count', self::LARAVEL => 'max'],
        'uniqueItems' => [self::LARAVEL => 'distinct'],
    ];

    /**
     * The keywords that speak about a scalar (or a container's size) at the node they stand on: the
     * filter keeps them for the interpreter only where the property's own scalar keywords are its job.
     * `contentEncoding` / `contentMediaType` have no native rule anywhere but travel with this group.
     *
     * @var list<string>
     */
    public const array SCALAR_KEYWORDS = [
        'type', 'minLength', 'maxLength', 'pattern', 'format', 'contentEncoding', 'contentMediaType', 'minimum',
        'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minItems', 'maxItems',
    ];

    /**
     * Whether `$keyword` belongs to {@see SCALAR_KEYWORDS}.
     */
    public static function isScalarKeyword(string $keyword): bool
    {
        return in_array($keyword, self::SCALAR_KEYWORDS, true);
    }

    /**
     * Whether `$mode` has a native rule that can cover `$keyword`.
     */
    public static function nativelyCoverable(string $mode, string $keyword): bool
    {
        return array_key_exists($mode, self::NATIVE_RULES[$keyword] ?? []);
    }

    /**
     * Throws when a rule builder of `$mode` reports a keyword covered that no native rule of that mode
     * checks ({@see NATIVE_RULES}).
     *
     * @param array<int, string> $covered
     */
    public static function assertCoverable(string $mode, array $covered): void
    {
        foreach ($covered as $keyword) {
            if (!self::nativelyCoverable($mode, $keyword)) {
                throw new RuntimeException(sprintf('The %s rules report "%s" covered, but no native %s rule checks it.', $mode, $keyword, $mode));
            }
        }
    }

    /**
     * `$schema` without the keywords a rule builder of `$mode` reports covered for it — the interpreter
     * must not check them a second time. Throws when a reported keyword has no native rule in that mode
     * ({@see NATIVE_RULES}): the builder would be taking the keyword away from the interpreter with
     * nothing to check it instead.
     *
     * @param array<array-key, mixed> $schema
     * @param array<int, string> $covered
     * @return array<array-key, mixed>
     */
    public static function withoutCovered(string $mode, array $schema, array $covered): array
    {
        if ($covered === []) {
            return $schema;
        }
        self::assertCoverable(mode: $mode, covered: $covered);
        $kept = [];
        foreach ($schema as $keyword => $value) {
            if (!in_array($keyword, $covered, true)) {
                $kept[$keyword] = $value;
            }
        }

        return $kept;
    }
}
