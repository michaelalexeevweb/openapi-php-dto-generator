<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * Whether a file a `$ref` leads to is a document the generator may read (5.3.14): an OpenAPI document, a JSON
 * Schema document, or a file of schemas. What it reads is printed into the generated classes — a `default`,
 * an `enum`, a whole schema in `getOpenApiSchema()` — so a configuration file beside the spec must never pass.
 *
 * A file passes by what its root says it is, each claim checked against what follows it:
 *
 * - `openapi` / `swagger` holding a version (`3.1.0`, `2.0`);
 * - `$schema` naming a JSON Schema or OpenAPI dialect (`https://json-schema.org/…`, `https://spec.openapis.org/…`)
 *   — `azuredeploy.parameters.json`, a `composer.json`, a `wrangler.json` name a schema of their own;
 * - `components` holding OpenAPI component sections only (`schemas`, `responses`, …) — a Helm `values.yaml`
 *   names its own components there;
 * - `paths` (or `webhooks`) holding path items: keys from `/`, entries of operations;
 * - `$defs` / `definitions` holding schemas only — `bitbucket-pipelines.yml` keeps services there.
 *
 * Or by its shape: the file is a schema whole, a map of bare-named schemas (`shapes.yaml#/Side`), or a map of
 * such maps (`schemes.yaml#/schemes/Person`). Such a file names no format, so its schemas are held to what a
 * schema is: every key a JSON Schema or OpenAPI schema keyword (or an `x-` extension), all the way down, a
 * `type` of JSON types. A schema that describes nothing but its `type` (or a `const`) may carry no value of
 * its own — no `default`, `example(s)` or `const` beside it: a configuration file of typed settings
 * (`database: {type: string, default: 'mysql://…'}`, a Terraform `variables.tf.json`) is exactly such values.
 * Beside a structure — `properties`, `items`, a composition, a `$ref`, an `enum` — they are a schema's
 * annotations (`Pet.yaml` with its `example`, a colour `enum` with its `default`) and pass.
 *
 * @internal
 */
final class ReadableDocument
{
    /** JSON Schema (draft-04 to 2020-12) and OpenAPI 3.x schema keywords. */
    private const array SCHEMA_KEYWORDS = [
        '$schema', '$id', 'id', '$ref', '$anchor', '$dynamicAnchor', '$dynamicRef', '$recursiveRef', '$recursiveAnchor',
        '$defs', 'definitions', '$comment', '$vocabulary', 'title', 'description', 'default', 'examples', 'example',
        'deprecated', 'readOnly', 'writeOnly', 'type', 'enum', 'const', 'multipleOf', 'maximum', 'exclusiveMaximum',
        'minimum', 'exclusiveMinimum', 'maxLength', 'minLength', 'pattern', 'maxItems', 'minItems', 'uniqueItems',
        'maxContains', 'minContains', 'maxProperties', 'minProperties', 'required', 'dependentRequired', 'dependencies',
        'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'dependentSchemas', 'prefixItems', 'items',
        'additionalItems', 'contains', 'properties', 'patternProperties', 'additionalProperties', 'propertyNames',
        'unevaluatedItems', 'unevaluatedProperties', 'format', 'contentEncoding', 'contentMediaType', 'contentSchema',
        'nullable', 'discriminator', 'xml', 'externalDocs',
    ];

    /** A keyword whose presence makes a node a schema rather than an annotation. */
    private const array STRUCTURAL_KEYWORDS = [
        'type', 'properties', 'patternProperties', 'additionalProperties', 'items', 'prefixItems', 'allOf', 'anyOf',
        'oneOf', 'not', 'if', '$ref', '$dynamicRef', 'enum', 'const',
    ];

    /** Keywords holding one schema. */
    private const array SUBSCHEMA_KEYWORDS = [
        'not', 'if', 'then', 'else', 'additionalProperties', 'propertyNames', 'contains', 'unevaluatedItems',
        'unevaluatedProperties', 'additionalItems', 'contentSchema',
    ];

    /** Keywords holding a map of schemas. */
    private const array SCHEMA_MAP_KEYWORDS = ['properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions'];

    /** Keywords holding a list of schemas. */
    private const array SCHEMA_LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /** A value of the schema's own: allowed below the top of a file's schema, not at it. */
    private const array VALUE_KEYWORDS = ['default', 'example', 'examples', 'const'];

    private const array JSON_SCHEMA_TYPES = ['null', 'boolean', 'object', 'array', 'number', 'string', 'integer'];

    private const array COMPONENT_SECTIONS = [
        'schemas', 'responses', 'parameters', 'examples', 'requestBodies', 'headers', 'securitySchemes', 'links',
        'callbacks', 'pathItems',
    ];

    private const array PATH_ITEM_KEYS = [
        '$ref', 'summary', 'description', 'get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace',
        'servers', 'parameters',
    ];

    /** The hosts of the JSON Schema and OpenAPI dialect URIs a `$schema` may name. */
    private const array DIALECT_HOSTS = ['json-schema.org', 'spec.openapis.org'];

    /** How deep the shape of a schema is followed; below, it is taken as it is. */
    private const int PROBE_DEPTH = 32;

    /**
     * @param array<array-key, mixed> $data the parsed file
     */
    public static function admits(array $data): bool
    {
        return self::isMarkedDocument($data)
            || self::isFileSchema($data)
            || self::holdsFileSchemas($data)
            || self::holdsFileSchemaGroups($data);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function isMarkedDocument(array $data): bool
    {
        return self::isVersion($data['openapi'] ?? null)
            || self::isVersion($data['swagger'] ?? null)
            || self::namesDialect($data['$schema'] ?? null)
            || self::holdsComponentSections($data['components'] ?? null)
            || self::holdsPathItems(node: $data['paths'] ?? null, keysArePaths: true)
            || self::holdsPathItems(node: $data['webhooks'] ?? null, keysArePaths: false)
            || self::holdsSchemas($data['$defs'] ?? null)
            || self::holdsSchemas($data['definitions'] ?? null);
    }

    private static function isVersion(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            // `swagger: 2.0` unquoted reads as a number.
            $value = (string)$value;
        }

        return is_string($value) && preg_match('/^[23](\.\d+){0,2}$/', $value) === 1;
    }

    private static function namesDialect(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $host = parse_url($value, PHP_URL_HOST);
        $scheme = parse_url($value, PHP_URL_SCHEME);

        return in_array($scheme, ['http', 'https'], true) && in_array(is_string($host) ? strtolower($host) : null, self::DIALECT_HOSTS, true);
    }

    private static function holdsComponentSections(mixed $node): bool
    {
        if (!is_array($node) || $node === []) {
            return false;
        }
        foreach ($node as $section => $entries) {
            if (self::isExtension($section)) {
                continue;
            }
            if (!in_array($section, self::COMPONENT_SECTIONS, true) || !is_array($entries)) {
                return false;
            }
        }

        return true;
    }

    private static function holdsPathItems(mixed $node, bool $keysArePaths): bool
    {
        if (!is_array($node) || $node === []) {
            return false;
        }
        foreach ($node as $path => $item) {
            if (self::isExtension($path)) {
                continue;
            }
            if (($keysArePaths && !str_starts_with((string)$path, '/')) || !is_array($item)) {
                return false;
            }
            foreach (array_keys($item) as $key) {
                if (!in_array($key, self::PATH_ITEM_KEYS, true) && !self::isExtension($key)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A map of schemas, each a schema in every key (`$defs`, `definitions` of a JSON Schema document).
     */
    private static function holdsSchemas(mixed $node): bool
    {
        if (!is_array($node) || $node === []) {
            return false;
        }
        foreach ($node as $schema) {
            if (!self::isSchema(node: $schema, depth: 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A schema as a file's own: a schema with a structural keyword and no value at its top.
     */
    private static function isFileSchema(mixed $node): bool
    {
        if (!is_array($node) || array_is_list($node) || !self::isSchema(node: $node, depth: 0)) {
            return false;
        }
        // What only `type` (and `const`, a value itself) describes is a typed setting when it carries a value.
        $describesStructure = false;
        foreach (self::STRUCTURAL_KEYWORDS as $keyword) {
            if ($keyword !== 'type' && $keyword !== 'const' && array_key_exists($keyword, $node)) {
                $describesStructure = true;
            }
        }
        if ($describesStructure) {
            return true;
        }
        foreach (self::VALUE_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $node)) {
                return false;
            }
        }

        return array_key_exists('type', $node) || array_key_exists('const', $node);
    }

    /**
     * A file of bare-named schemas: every root entry a file's schema (`shapes.yaml#/Side`).
     *
     * @param array<array-key, mixed> $node
     */
    private static function holdsFileSchemas(array $node): bool
    {
        if ($node === [] || array_is_list($node)) {
            return false;
        }
        foreach ($node as $entry) {
            if (!self::isFileSchema($entry)) {
                return false;
            }
        }

        return true;
    }

    /**
     * One level down: every root entry a group of bare-named schemas (`schemes: {Person: …}`).
     *
     * @param array<array-key, mixed> $node
     */
    private static function holdsFileSchemaGroups(array $node): bool
    {
        if ($node === [] || array_is_list($node)) {
            return false;
        }
        foreach ($node as $entry) {
            if (!is_array($entry) || !self::holdsFileSchemas($entry)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A schema by every key it has: a boolean, or a map of schema keywords and `x-` extensions whose
     * subschemas are schemas too and whose `type` names JSON types.
     */
    private static function isSchema(mixed $node, int $depth): bool
    {
        if (is_bool($node)) {
            return true;
        }
        if (!is_array($node) || ($node !== [] && array_is_list($node))) {
            return false;
        }
        if ($depth > self::PROBE_DEPTH) {
            return true;
        }
        foreach ($node as $keyword => $value) {
            if (self::isExtension($keyword)) {
                continue;
            }
            if (!in_array($keyword, self::SCHEMA_KEYWORDS, true) || !self::keywordValueFits(keyword: $keyword, value: $value, depth: $depth)) {
                return false;
            }
        }

        return true;
    }

    private static function keywordValueFits(string $keyword, mixed $value, int $depth): bool
    {
        return match (true) {
            $keyword === 'type' => self::namesJsonTypes($value),
            $keyword === 'items' => is_array($value) && array_is_list($value) && $value !== []
                ? self::allSchemas(nodes: $value, depth: $depth)
                : self::isSchema(node: $value, depth: $depth + 1),
            in_array($keyword, self::SUBSCHEMA_KEYWORDS, true) => self::isSchema(node: $value, depth: $depth + 1),
            in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true) => is_array($value) && self::allSchemas(nodes: $value, depth: $depth),
            in_array($keyword, self::SCHEMA_LIST_KEYWORDS, true) => is_array($value) && array_is_list($value) && self::allSchemas(nodes: $value, depth: $depth),
            $keyword === 'required' => is_bool($value) || (is_array($value) && array_is_list($value)),
            default => true,
        };
    }

    /**
     * @param array<array-key, mixed> $nodes
     */
    private static function allSchemas(array $nodes, int $depth): bool
    {
        foreach ($nodes as $node) {
            if (!self::isSchema(node: $node, depth: $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    private static function namesJsonTypes(mixed $value): bool
    {
        $types = is_array($value) ? $value : [$value];
        if ($types === []) {
            return false;
        }
        foreach ($types as $type) {
            if (!in_array($type, self::JSON_SCHEMA_TYPES, true)) {
                return false;
            }
        }

        return true;
    }

    private static function isExtension(int|string $key): bool
    {
        return is_string($key) && str_starts_with($key, 'x-');
    }
}
