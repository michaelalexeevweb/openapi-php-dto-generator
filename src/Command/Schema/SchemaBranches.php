<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Schema\NullStance;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;

/**
 * What a `oneOf` / `anyOf` branch is, read the way the generator reads it: a branch that only adds
 * null, and a `$ref` whose siblings only annotate it.
 *
 * @internal
 */
final class SchemaBranches
{
    /**
     * Keywords that describe a schema without constraining it, so a component carrying only these
     * next to its `$ref` is still nothing but that reference.
     */
    public const array ALIAS_ANNOTATION_KEYWORDS = [
        'description', 'title', 'example', 'examples', 'deprecated', 'externalDocs', 'nullable',
    ];

    /**
     * Keywords that assert nothing about a value beyond the annotations an alias may carry.
     *
     * @var list<string>
     */
    public const array NON_ASSERTING_KEYWORDS = ['default', 'readOnly', 'writeOnly', '$comment', '$id', '$anchor', '$schema'];

    /**
     * A `$ref` member whose siblings only annotate it — `{$ref: Olive, title: Fern}`, a `description`,
     * an `example`, `readOnly`, an `x-` extension — is that reference: the 3.0 siblings of a `$ref`
     * are ignored, and in 3.1 these assert nothing. Read as the bare `{$ref: Olive}`, it passes the
     * null its target admits on to the union. A sibling that asserts (3.1 `{$ref: Olive, type:
     * object}`) keeps the member out.
     *
     * @phpstan-assert-if-true array{'$ref': string, ...} $branch
     */
    public static function isAnnotatedReference(SchemaClassifier $schemaClassifier, mixed $branch): bool
    {
        return is_array($branch) && $schemaClassifier->annotatedReference($branch) !== null;
    }

    /**
     * A branch that only adds null to the union: `type: null`, or the OpenAPI 3.0 `{nullable: true}`
     * idiom. It says nothing about the wire shape of the other branches.
     *
     * @param array<string, mixed> $variant
     */
    public static function isNullUnionBranch(SchemaClassifier $schemaClassifier, array $variant): bool
    {
        // The null schema: `type: null` (or `[null]`) that nothing beside it takes back (`const: "a"` beside it
        // admits nothing).
        $type = $variant['type'] ?? null;
        if ($type === 'null' || $type === ['null']) {
            return NullStance::of(schema: $variant) === true;
        }
        // `{enum: [null]}` and `{const: null}` are the same schema spelled by value: read as a member with no
        // class, laravel threw "a union with no discriminator" for a list of them beside an object (5.3.4).
        if ($type === null && (($variant['enum'] ?? null) === [null] || (array_key_exists('const', $variant) && $variant['const'] === null))) {
            return array_diff(array_keys($variant), ['enum', 'const', 'description', 'title']) === [];
        }

        return $schemaClassifier->honoursNullable($variant) && self::isNullOnlyBranch($variant);
    }

    /**
     * Whether one of a union's branches only adds null to it ({@see isNullUnionBranch()}).
     *
     * @param array<array-key, mixed> $branches
     */
    public static function listsANullBranch(SchemaClassifier $schemaClassifier, array $branches): bool
    {
        foreach ($branches as $branch) {
            if (is_array($branch) && self::isNullUnionBranch($schemaClassifier, $branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when a union variant carries no type-bearing keyword — i.e. it only constrains
     * nullability (the OpenAPI 3.0 `{nullable: true}` idiom for adding null to a oneOf/anyOf).
     *
     * @param array<string, mixed> $variant
     */
    public static function isNullOnlyBranch(array $variant): bool
    {
        foreach (
            ['type', '$ref', 'enum', 'const', 'oneOf', 'anyOf', 'allOf', 'not',
                'properties', 'items', 'additionalProperties', 'prefixItems', 'if'] as $key
        ) {
            if (array_key_exists($key, $variant)) {
                return false;
            }
        }

        return true;
    }
}
