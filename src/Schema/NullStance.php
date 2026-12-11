<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

use Closure;

/**
 * Whether a schema admits `null` — the one answer the generator asks for it. Every keyword that can refuse
 * null is read as JSON Schema reads it: `type`, `enum`, `const`, the members of `allOf` (all), `anyOf`
 * (one), `oneOf` (exactly one), `not`, `if` / `then` / `else`, and a `$ref` by its target. The answer is
 * true, false, or null where it cannot be known (a reference that cannot be followed, a cycle).
 *
 * Two readings beyond JSON Schema, both documented, live here and nowhere else:
 *
 * - OpenAPI 3.0 `nullable: true` (and the generator's own spelling of "admits null" in any version) adds
 *   null to what the same schema object restricts the type with — its `type`, `enum` / `const`, its union —
 *   and stands as "or null" beside a `$ref` or a one-member `allOf`. An `allOf` member, a `not` and an `if`
 *   still judge null (README.validation: `nullable` belongs to its own branch).
 * - The OpenAPI convention for a COMPONENT (README.support-matrix): no `type`, keys described, nothing else
 *   narrowing it — an object, so no null unless `nullable` says so ({@see SchemaKinds::conventionallyAnObject()}).
 *
 * A reference in a wire schema (`x-php-schema-of`, `x-php-def`) carries the answer its class gave, as the
 * mark `x-php-admits-null` / `x-php-nullable`.
 *
 * @internal
 */
final class NullStance
{
    /**
     * @param (Closure(string): (array<array-key, mixed>|bool|null))|null $target the schema a `$ref` names, null
     *        when it cannot be followed
     * @param (Closure(array<array-key, mixed>): bool)|null $honoursNullable whether a node says "or null" —
     *        its `nullable: true` counts, or the normalizer marked it; null where no node carries either (a
     *        wire schema)
     * @param bool $convention whether the component convention applies (a component's reading; inline, a
     *        schema means what JSON Schema says — a component a `$ref` names is read as a component either way)
     */
    public static function of(
        mixed $schema,
        ?Closure $target = null,
        ?Closure $honoursNullable = null,
        bool $convention = false,
        int $depth = 0,
    ): ?bool {
        if (is_bool($schema)) {
            return $schema;
        }
        if (!is_array($schema) || $depth > SchemaKinds::MAX_DEPTH) {
            return null;
        }
        if (array_key_exists('x-php-schema-of', $schema) || array_key_exists('x-php-def', $schema)) {
            return ($schema['x-php-admits-null'] ?? false) === true || ($schema['x-php-nullable'] ?? false) === true;
        }

        // Whether the node says "or null" by OpenAPI's `nullable`, or by the mark the normalizer leaves beside a
        // `$ref` for it — `$honoursNullable` decides both.
        $nullable = $honoursNullable !== null && $honoursNullable($schema);
        $next = static fn(mixed $member, bool $asAComponent = false): ?bool => self::of(
            schema: $member,
            target: $target,
            honoursNullable: $honoursNullable,
            convention: $convention || $asAComponent,
            depth: $depth + 1,
        );
        // Below `not` and `if` / `then` / `else` a schema means what JSON Schema says: the convention reads a
        // component and the members it is made of, not a condition about it.
        $inline = static fn(mixed $member): ?bool => self::of(
            schema: $member,
            target: $target,
            honoursNullable: $honoursNullable,
            depth: $depth + 1,
        );
        $stances = [];

        $type = $schema['type'] ?? null;
        if (is_string($type) || is_array($type)) {
            $stances[] = $nullable || in_array('null', is_string($type) ? [$type] : $type, true);
        }
        if (is_array($schema['enum'] ?? null)) {
            $stances[] = $nullable || in_array(null, $schema['enum'], true);
        }
        if (array_key_exists('const', $schema)) {
            $stances[] = $nullable || $schema['const'] === null;
        }
        if ($convention && SchemaKinds::conventionallyAnObject(schema: $schema, kinds: SchemaKinds::admitted(schema: $schema, target: $target, convention: false))) {
            $stances[] = $nullable;
        }

        $ref = $schema['$ref'] ?? null;
        if (is_string($ref) && !$nullable) {
            $named = $target === null ? null : $target($ref);
            $stances[] = $named === null ? null : $next($named, true);
        }

        $members = is_array($schema['allOf'] ?? null) ? array_values($schema['allOf']) : [];
        if (!($nullable && count($members) === 1)) {
            foreach ($members as $member) {
                $stances[] = $next($member);
            }
        }

        if (!$nullable) {
            $anyOf = is_array($schema['anyOf'] ?? null) ? $schema['anyOf'] : [];
            if ($anyOf !== []) {
                $stances[] = self::either(array_map($next, array_values($anyOf)));
            }
            $oneOf = is_array($schema['oneOf'] ?? null) ? array_values($schema['oneOf']) : [];
            if ($oneOf !== []) {
                $branchStances = array_map($next, $oneOf);
                // 3.0: null is one match of a `oneOf` however many branches take it through `nullable`
                // (README.validation) — marked `x-php-nullable` in a wire schema.
                $throughNullable = 0;
                foreach ($oneOf as $index => $branch) {
                    $throughNullable += $branchStances[$index] === true && self::marksNullable(schema: $branch, honoursNullable: $honoursNullable) ? 1 : 0;
                }
                $stances[] = $throughNullable >= 2 ? true : self::exactlyOne($branchStances);
            }
        }

        if (array_key_exists('not', $schema)) {
            $negated = $inline($schema['not']);
            $stances[] = $negated === null ? null : !$negated;
        }

        if (array_key_exists('if', $schema)) {
            $condition = $inline($schema['if']);
            $then = array_key_exists('then', $schema) ? $inline($schema['then']) : true;
            $else = array_key_exists('else', $schema) ? $inline($schema['else']) : true;
            $stances[] = match ($condition) {
                true => $then,
                false => $else,
                null => $then === $else ? $then : null,
            };
        }

        return self::all($stances);
    }

    /**
     * Whether the schema takes null through OpenAPI's `nullable` and in fact: the mark at its top, on a
     * branch of its union, or on every member of its `allOf` — and nothing beside refusing it.
     *
     * @param (Closure(string): (array<array-key, mixed>|bool|null))|null $target
     * @param (Closure(array<array-key, mixed>): bool)|null $honoursNullable
     */
    public static function takesNullThroughNullable(mixed $schema, ?Closure $target = null, ?Closure $honoursNullable = null): bool
    {
        return self::marksNullable(schema: $schema, honoursNullable: $honoursNullable)
            && self::of(schema: $schema, target: $target, honoursNullable: $honoursNullable) === true;
    }

    /**
     * Whether `nullable` (`x-php-nullable` in a wire schema) stands at the schema's top, on a branch of its
     * union, or on every member of its `allOf`.
     *
     * @param (Closure(array<array-key, mixed>): bool)|null $honoursNullable
     */
    private static function marksNullable(mixed $schema, ?Closure $honoursNullable, int $depth = 0): bool
    {
        if (!is_array($schema) || $depth > SchemaKinds::MAX_DEPTH) {
            return false;
        }
        if (($schema['x-php-nullable'] ?? false) === true || $honoursNullable !== null && $honoursNullable($schema)) {
            return true;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (self::marksNullable(schema: $branch, honoursNullable: $honoursNullable, depth: $depth + 1)) {
                    return true;
                }
            }
        }
        $members = $schema['allOf'] ?? null;
        if (is_array($members) && $members !== [] && !array_key_exists('type', $schema)) {
            foreach ($members as $member) {
                if (!self::marksNullable(schema: $member, honoursNullable: $honoursNullable, depth: $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * @param list<bool|null> $stances
     */
    private static function all(array $stances): ?bool
    {
        if (in_array(false, $stances, true)) {
            return false;
        }

        return in_array(null, $stances, true) ? null : true;
    }

    /**
     * @param list<bool|null> $stances
     */
    private static function either(array $stances): ?bool
    {
        if (in_array(true, $stances, true)) {
            return true;
        }

        return in_array(null, $stances, true) ? null : false;
    }

    /**
     * @param list<bool|null> $stances
     */
    private static function exactlyOne(array $stances): ?bool
    {
        $taking = count(array_filter($stances, static fn(?bool $stance): bool => $stance === true));
        if ($taking > 1) {
            return false;
        }
        if (in_array(null, $stances, true)) {
            return null;
        }

        return $taking === 1;
    }
}
