<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

/**
 * The class name a schema name becomes, and the component a schema pointer names: pure functions of
 * the text, shared by document loading, registration and every emitter.
 *
 * @internal
 */
final class SchemaNames
{
    /**
     * Names PHP refuses as a class name, lowercased. Two groups, one symptom: the hard keywords
     * (`list`, `match`, `readonly`, `static`, …) make the `class X` line a parse error, while the
     * soft-reserved type names (`int`, `string`, `mixed`, `never`, …) and `self`/`parent` fail at
     * load time with "Cannot use X as a class name as it is reserved". A schema is free to be called
     * any of them, so `avoidReservedPhpClassName()` renames the class, not the schema.
     *
     * @var array<int, string>
     */
    private const array PHP_RESERVED_CLASS_NAMES = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone',
        'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty',
        'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'eval',
        'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto',
        'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'interface',
        'isset', 'list', 'match', 'namespace', 'new', 'or', 'print', 'private', 'protected',
        'public', 'readonly', 'require', 'require_once', 'return', 'static', 'switch', 'throw',
        'trait', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield',
        // Soft-reserved: legal as an identifier elsewhere, rejected as a class name.
        'bool', 'false', 'float', 'int', 'iterable', 'mixed', 'never', 'null', 'numeric', 'object',
        'parent', 'resource', 'self', 'string', 'true', 'void',
    ];

    /**
     * The class name for a whole schema name, safe to declare in PHP.
     *
     * `normalizeClassName()` is also used for FRAGMENTS that are concatenated into a larger name
     * (`$ownerClassName . normalizeClassName($propertyName)`, route segments, `…Item`). A fragment
     * may legitimately be a keyword — `ProbeList` is a fine class name — so the reserved-word guard
     * belongs here, where the name stands on its own, and not in the normalizer.
     *
     * Every schema-name-to-class-name conversion must go through this method: `$ref` resolution looks
     * the class up by the same derived name, so a site left on the raw normalizer would not find it.
     */
    public static function schemaClassName(string $schemaName): string
    {
        return self::avoidReservedPhpClassName(self::normalizeClassName($schemaName));
    }

    /**
     * A schema named `Parent`, `List` or `Int` produced a file PHP cannot load at all — either
     * `Cannot use "Parent" as a class name as it is reserved` or a parse error on the class keyword.
     * Such a name gets a `Schema` suffix (`ParentSchema`), which is neutral about the kind: the same
     * name may end up a DTO, an enum or a union interface.
     *
     * If the document ALSO declares a schema that normalizes to the suffixed name, `registerSchema()`
     * reports it as a name collision — loudly, and with both names in the message.
     */
    public static function avoidReservedPhpClassName(string $className): string
    {
        return in_array(strtolower($className), self::PHP_RESERVED_CLASS_NAMES, true)
            ? $className . 'Schema'
            : $className;
    }

    public static function normalizeClassName(string $name): string
    {
        // A pure function of the name, asked ~13 000 times for a document of 60 classes.
        static $normalized = [];

        return $normalized[$name] ??= self::normalizedClassName($name);
    }

    private static function normalizedClassName(string $name): string
    {
        $name = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name) ?? $name;
        $splitResult = preg_split('/[^A-Za-z0-9]+/', $name);
        $parts = array_values(array_filter($splitResult !== false ? $splitResult : [], static fn(string $part): bool => $part !== ''));

        if ($parts === []) {
            return 'GeneratedDto';
        }

        $normalized = '';
        foreach ($parts as $part) {
            $normalized .= ucfirst(strtolower($part));
        }

        if (is_numeric($normalized[0])) {
            return 'Value' . $normalized;
        }

        return $normalized;
    }

    /**
     * The component a `#/components/schemas/…` pointer starts in, its segment unescaped (RFC 6901):
     * `slash~1field` names `slash/field` and `tilde~0field` names `tilde~field`. Read as written,
     * the reference named no schema, and the subschema under it was dropped unchecked. A pointer
     * that goes on below the component keeps only its first segment here — see
     * `schemaInsideComponent()`.
     */
    public static function componentNameInPointer(string $ref): string
    {
        $path = substr($ref, strlen('#/components/schemas/'));
        if (str_contains($path, '/')) {
            return $path;
        }

        return str_replace(['~1', '~0'], ['/', '~'], $path);
    }

    /**
     * Returns the schema name when the pointer addresses a top-level schema exactly
     * (#/components/schemas/Name), or null for an internal pointer or a deeper pointer
     * (e.g. #/components/schemas/Name/properties/id).
     */
    public static function externalPointerSchemaName(string $pointer): ?string
    {
        $prefix = '#/components/schemas/';
        if (!str_starts_with($pointer, $prefix)) {
            return null;
        }

        $path = substr($pointer, strlen($prefix));
        if ($path === '' || str_contains($path, '/')) {
            return null;
        }

        return $path;
    }
}
