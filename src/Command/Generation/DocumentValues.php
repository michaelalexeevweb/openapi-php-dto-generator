<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;
use stdClass;

use function array_is_list;
use function array_key_exists;
use function array_map;
use function count;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;

/**
 * A document read as objects (`json_decode()` without `associative`, YAML with `PARSE_OBJECT_FOR_MAP`)
 * turned into the arrays the generator reads, keeping the one thing arrays lose: in a VALUE — `const`,
 * `enum`, `default`, `example`, `examples` — an object whose keys read as a list (`{}`, `{"0": "a"}`)
 * is an object, not the list PHP would make of it. Such an object becomes
 * `['x-php-object' => <its members>]`, read back by `DtoSchemaKeywords::schemaValue()` (JSON) and `plain()` (PHP code); an object whose
 * only member is named `x-php-object` is wrapped too, so the mark is never ambiguous.
 *
 * A schema position stays as it was read: `properties: {}` is still `[]`. An object as the value of `type` is
 * marked too, so it is reported as the object it is.
 *
 * @internal
 */
final class DocumentValues
{
    public const string OBJECT_MARK = 'x-php-object';

    /** Keywords and OpenAPI containers whose value maps NAMES to schemas or objects. */
    private const array NAME_KEYED_KEYWORDS = [
        'properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions', 'schemas', 'responses',
        'content', 'headers', 'requestBodies', 'securitySchemes', 'links', 'callbacks', 'encoding', 'paths',
        'pathItems', 'webhooks', 'parameters',
    ];

    public static function fromObjects(mixed $node): mixed
    {
        return self::walk(node: $node, namesKeys: false);
    }

    /**
     * A value as PHP code holds it — a `default` written into a class: the mark dropped, the object's
     * members the array they are in PHP.
     */
    public static function plain(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (count($value) === 1 && array_key_exists(self::OBJECT_MARK, $value) && is_array($value[self::OBJECT_MARK])) {
            $value = $value[self::OBJECT_MARK];
        }

        return array_map(self::plain(...), $value);
    }

    private static function walk(mixed $node, bool $namesKeys): mixed
    {
        if ($node instanceof stdClass) {
            $node = get_object_vars($node);
        }
        if (!is_array($node)) {
            return $node;
        }
        $result = [];
        foreach ($node as $key => $value) {
            // `type` is no data, but an object there is told from a list the same way, so its message can
            // say which it is: `type: {}` was refused as "an empty list of types".
            if (!$namesKeys && (in_array($key, SchemaNormalizer::DATA_VALUED_KEYWORDS, true) || $key === 'type')) {
                $result[$key] = self::value($value);

                continue;
            }
            if (!$namesKeys && is_string($key) && str_starts_with($key, 'x-')) {
                $result[$key] = self::walk(node: $value, namesKeys: true);

                continue;
            }
            $result[$key] = self::walk(node: $value, namesKeys: !$namesKeys && in_array($key, self::NAME_KEYED_KEYWORDS, true));
        }

        return $result;
    }

    /**
     * Data: every object in it that arrays would misread is marked, at any depth.
     */
    private static function value(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $members = array_map(self::value(...), get_object_vars($value));
            if (array_is_list($members) || (count($members) === 1 && array_key_exists(self::OBJECT_MARK, $members))) {
                return [self::OBJECT_MARK => $members];
            }

            return $members;
        }

        return is_array($value) ? array_map(self::value(...), $value) : $value;
    }
}
