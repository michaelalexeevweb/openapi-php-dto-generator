<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

/**
 * The `x-` keywords the generator writes into a schema for its own readings — `x-php-instanceof`,
 * `x-openapi-recurse`, `x-opg-nullable`, `x-discriminator-map`, `x-parameter-in`, … — taken out of a
 * document as written (5.3.5). Read as the generator's own, a document's `x-openapi-recurse: Gadget` judged a
 * property by another class, and `x-php-loosened` switched a check off.
 *
 * Only where a keyword stands: a property NAMED `x-php-a` (a key of `properties`, `patternProperties`, …)
 * stays, and so does data — `example`, `examples`, `default`, `enum`, `const` and another extension's value
 * are never walked.
 *
 * @internal
 */
final class ReservedExtensions
{
    private const array RESERVED_PREFIXES = ['x-php-', 'x-opg-', 'x-parameter-', 'x-discriminator-'];

    private const array RESERVED_NAMES = ['x-openapi-recurse', 'x-null-is-typed'];

    /** Keys whose value is data, not schema. */
    private const array DATA_KEYWORDS = ['example', 'examples', 'default', 'enum', 'const'];

    /** Keys whose value is a map of names chosen by the document, each naming an object. */
    private const array NAME_MAPS = [
        'properties', 'patternProperties', 'dependentSchemas', 'dependentRequired', '$defs', 'definitions',
        'schemas', 'parameters', 'requestBodies', 'responses', 'headers', 'securitySchemes', 'links',
        'callbacks', 'pathItems', 'paths', 'webhooks', 'content', 'encoding', 'mapping', 'variables',
    ];

    /**
     * @param array<array-key, mixed> $document
     * @return array{0: array<array-key, mixed>, 1: array<string, string>} the document without the reserved
     *                                                                      keywords, and each one found with
     *                                                                      the first place it stood
     */
    public static function stripped(array $document): array
    {
        $found = [];
        $stripped = self::strippedNode(node: $document, inNameMap: false, pointer: '#', found: $found);

        return [is_array($stripped) ? $stripped : $document, $found];
    }

    public static function isReserved(string $keyword): bool
    {
        if (in_array($keyword, self::RESERVED_NAMES, true)) {
            return true;
        }
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($keyword, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $found
     */
    private static function strippedNode(mixed $node, bool $inNameMap, string $pointer, array &$found): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $stripped = [];
        foreach ($node as $key => $value) {
            $here = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
            if ($inNameMap || is_int($key)) {
                $stripped[$key] = self::strippedNode(node: $value, inNameMap: false, pointer: $here, found: $found);

                continue;
            }
            if (self::isReserved($key)) {
                $found[$key] ??= $here;

                continue;
            }
            $stripped[$key] = in_array($key, self::DATA_KEYWORDS, true) || str_starts_with($key, 'x-')
                ? $value
                : self::strippedNode(node: $value, inNameMap: in_array($key, self::NAME_MAPS, true), pointer: $here, found: $found);
        }

        return $stripped;
    }
}
