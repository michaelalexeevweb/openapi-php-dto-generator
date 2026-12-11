<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

use Closure;

/**
 * Which JSON types a schema admits a value of — `null`, `boolean`, `integer`, `number`, `string`, `array`,
 * `object` — read SOUNDLY: a type listed may still be refused by a bound, but a type left out is never
 * admitted. `allOf` keeps what every member admits, `anyOf` / `oneOf` what one of them does, a `$ref` what
 * its target does; `not`, `if` and the bounds narrow nothing here.
 *
 * The one reading beyond JSON Schema is the OpenAPI convention the generator documents
 * (README.support-matrix): a COMPONENT that names no `type`, describes keys (`properties`, `required`,
 * `additionalProperties`, …) and says nothing else about its type is an object — a class
 * ({@see asAClass()}).
 *
 * Asking "which types" once, instead of looking for an object keyword somewhere in a schema, is what keeps
 * a value from being written as a class: `{type: string, not: {type: object}}` is a string whatever its
 * `not` names, `{type: [string, array]}` no object at all, `anyOf: [{if: true}]` anything.
 *
 * @internal
 */
final class SchemaKinds
{
    public const array ALL = ['null', 'boolean', 'integer', 'number', 'string', 'array', 'object'];

    /** How many `$ref` / applicator hops are followed; past it, a reference keeps the class it names. */
    public const int MAX_DEPTH = 16;

    /** Keywords that describe an object's keys: beside no `type`, the convention reads an object. */
    public const array KEY_DESCRIBING_KEYWORDS = [
        'properties', 'patternProperties', 'additionalProperties', 'unevaluatedProperties', 'propertyNames',
        'required', 'minProperties', 'maxProperties', 'dependentRequired', 'dependentSchemas', 'discriminator',
    ];

    /**
     * @param (Closure(string): (array<array-key, mixed>|bool|null))|null $target the schema a `$ref` names;
     *        null when it cannot be followed (then it is read as the class it names)
     * @param bool $convention whether the OpenAPI convention applies to this schema and its members — a
     *        component's reading; inline, a schema means what JSON Schema says (a component a `$ref` names is
     *        read as a component either way)
     * @return list<string>
     */
    public static function admitted(mixed $schema, ?Closure $target = null, int $depth = 0, bool $convention = true): array
    {
        if (is_bool($schema)) {
            return $schema ? self::ALL : [];
        }
        if (!is_array($schema)) {
            return self::ALL;
        }
        // Past the depth cap — a cycle through references and applicators — the class it always had.
        if ($depth > self::MAX_DEPTH) {
            return ['object'];
        }

        $kinds = self::ALL;
        $type = $schema['type'] ?? null;
        if (is_string($type) || is_array($type)) {
            $types = is_string($type) ? [$type] : array_values(array_filter($type, is_string(...)));
            if (in_array('number', $types, true)) {
                $types[] = 'integer';
            }
            // The generator's own spelling of "admits null", in every version.
            if (($schema['nullable'] ?? false) === true) {
                $types[] = 'null';
            }
            $kinds = self::intersect($kinds, $types);
        }
        foreach (['enum' => $schema['enum'] ?? null, 'const' => array_key_exists('const', $schema) ? [$schema['const']] : null] as $values) {
            if (is_array($values)) {
                $kinds = self::intersect($kinds, self::ofValues($values));
            }
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            $kinds = self::intersect($kinds, self::admitted(schema: $member, target: $target, depth: $depth + 1, convention: $convention));
        }
        foreach (['anyOf', 'oneOf'] as $union) {
            $members = $schema[$union] ?? null;
            if (!is_array($members) || $members === []) {
                continue;
            }
            $admitted = [];
            foreach ($members as $member) {
                $admitted = [...$admitted, ...self::admitted(schema: $member, target: $target, depth: $depth + 1, convention: $convention)];
            }
            $kinds = self::intersect($kinds, $admitted);
        }

        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $named = $target === null ? null : $target($ref);

            return self::intersect($kinds, $named === null ? ['object'] : self::admitted(schema: $named, target: $target, depth: $depth + 1, convention: true));
        }

        if (!$convention || !self::conventionallyAnObject(schema: $schema, kinds: $kinds)) {
            return $kinds;
        }

        return ($schema['nullable'] ?? false) === true ? ['null', 'object'] : ['object'];
    }

    /**
     * Whether the schema is an object by the OpenAPI convention alone: no `type`, no `$ref`, keys described,
     * and nothing else in it narrowing the types it admits.
     *
     * @param array<array-key, mixed> $schema
     * @param list<string> $kinds what the schema admits without the convention
     */
    public static function conventionallyAnObject(array $schema, array $kinds): bool
    {
        if (array_key_exists('type', $schema) || array_key_exists('$ref', $schema) || $kinds !== self::ALL) {
            return false;
        }
        foreach (self::KEY_DESCRIBING_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The schema of a component the generator wrote as a CLASS, as it judges it: a class holds an object,
     * so one with no `type` of its own that admits objects only by the convention says `type: object`
     * (`WireSchema::of()`, README.support-matrix). A class written for a schema that admits more is not
     * excused: it stays as written, and the value it refuses is a finding. Below it, and inline, a schema means what JSON Schema says. For the soaks,
     * which hand that schema to a validator that knows no class.
     */
    public static function asAClass(mixed $schema): mixed
    {
        if (!is_array($schema) || array_key_exists('type', $schema) || self::admitted($schema) !== ['object']) {
            return $schema;
        }
        $schema['type'] = 'object';

        return $schema;
    }

    /**
     * Whether this node itself — not a member or a target of it — is an object by the convention alone.
     *
     * @param array<array-key, mixed> $schema
     * @param (Closure(string): (array<array-key, mixed>|bool|null))|null $target as for {@see admitted()}
     */
    public static function isObjectByConvention(array $schema, ?Closure $target = null): bool
    {
        $own = [];
        foreach ($schema as $keyword => $value) {
            if (!in_array($keyword, self::KEY_DESCRIBING_KEYWORDS, true)) {
                $own[$keyword] = $value;
            }
        }

        return self::conventionallyAnObject(schema: $schema, kinds: self::admitted(schema: $own, target: $target));
    }

    /**
     * The JSON types of the values an `enum` / `const` lists — a whole number is an integer and a number.
     *
     * @param array<mixed> $values
     * @return list<string>
     */
    public static function ofValues(array $values): array
    {
        $kinds = [];
        foreach ($values as $value) {
            $kinds = [...$kinds, ...match (true) {
                $value === null => ['null'],
                is_bool($value) => ['boolean'],
                is_int($value) => ['integer', 'number'],
                is_float($value) => floor($value) === $value ? ['integer', 'number'] : ['number'],
                is_string($value) => ['string'],
                is_array($value) && array_is_list($value) => ['array'],
                default => ['object'],
            }];
        }

        return self::intersect(self::ALL, $kinds);
    }

    /**
     * @param list<string> $kinds
     * @param list<string> $others
     * @return list<string>
     */
    public static function intersect(array $kinds, array $others): array
    {
        return array_values(array_filter($kinds, static fn(string $kind): bool => in_array($kind, $others, true)));
    }
}
