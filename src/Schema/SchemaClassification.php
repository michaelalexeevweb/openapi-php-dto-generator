<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

/**
 * What one schema node of a normalized document IS, as {@see SchemaClassifier} reads it: the answer the
 * generator's spelling predicates (`allOfWrapped*`, `nullable*Reference`, `unwrap*`, …) each give a part
 * of. Immutable.
 *
 * @internal
 */
final readonly class SchemaClassification
{
    /** A `$ref` to a schema component: the class, enum or alias that component is. */
    public const string KIND_REFERENCE = 'reference';

    /** A scalar with an `enum` (or `const`). */
    public const string KIND_ENUM = 'enum';

    /** A string, integer, number or boolean. */
    public const string KIND_SCALAR = 'scalar';

    /** `type: array` (or `items` alone). */
    public const string KIND_LIST = 'list';

    /** An object of no declared properties whose `additionalProperties` is a schema: a map. */
    public const string KIND_MAP = 'map';

    /** An object of declared properties (or an `allOf` of them): a class of its own. */
    public const string KIND_OBJECT = 'object';

    /** A `oneOf` / `anyOf` without a discriminator. */
    public const string KIND_UNION = 'union';

    /** A `oneOf` / `anyOf` with a `discriminator`. */
    public const string KIND_DISCRIMINATED_UNION = 'discriminatedUnion';

    /** Only null: `{type: null}`, `{const: null}`, `{enum: [null]}`. */
    public const string KIND_NULL = 'null';

    /** Anything at all: `{}`, `true`, annotations only, or a shape nothing above names. */
    public const string KIND_MIXED = 'mixed';

    /**
     * @param string $kind one of the KIND_* constants
     * @param bool $admitsNull whether null is a valid value, in this node's own spelling (a reference
     *                         admits null where the use site says so, not where the component does)
     * @param string|null $reference the `$ref` as written, for {@see KIND_REFERENCE}
     * @param string|null $component the component a local `$ref` names (`#/components/schemas/X` → `X`)
     * @param array<string, mixed> $annotations description, title, example(s), deprecated, `x-*` — what a
     *                                          docblock may read
     * @param string|null $scalarType the one non-null scalar `type`, for {@see KIND_SCALAR} / {@see KIND_ENUM}
     * @param string|null $temporalFormat `date` or `date-time` on a string
     * @param list<array<array-key, mixed>|bool> $members the union members as written, null member included
     */
    public function __construct(
        public string $kind,
        public bool $admitsNull,
        public ?string $reference = null,
        public ?string $component = null,
        public array $annotations = [],
        public ?string $scalarType = null,
        public ?string $temporalFormat = null,
        public array $members = [],
    ) {
    }

    public function isReference(): bool
    {
        return $this->kind === self::KIND_REFERENCE;
    }

    public function isUnion(): bool
    {
        return $this->kind === self::KIND_UNION || $this->kind === self::KIND_DISCRIMINATED_UNION;
    }

    public function isContainer(): bool
    {
        return $this->kind === self::KIND_LIST || $this->kind === self::KIND_MAP;
    }
}
