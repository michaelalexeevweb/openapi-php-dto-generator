<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * Yii3: a component that is a request body AND sits inside another schema gets a twin, `<Name>Nested`, which
 * every nested place names (5.3.4).
 *
 * A request body class carries `#[FromBody]`, and yiisoft/hydrator applies a class's data attribute whenever it
 * builds one — a list item or a property included: the nested instance re-read the WHOLE request body instead
 * of its own value, saw none of its keys, and `{"f": [{"a": 1}]}` was refused as missing `a`. The twin is the
 * same DTO without the attribute; the body keeps its name, so an action's signature does not change.
 *
 * Runs on the prepared root document, before its schemas are registered. A reference is nested unless it is
 * a media type's schema itself (a request or response body) or a member of an `allOf` (a class extending or
 * composing the body); references into other documents are left alone.
 *
 * @internal
 */
final class Yii3NestedPayloadTwins
{
    private const string SCHEMA_PREFIX = '#/components/schemas/';
    private const string REQUEST_BODY_PREFIX = '#/components/requestBodies/';
    private const string TWIN_SUFFIX = 'Nested';

    /**
     * @param array<mixed> $document
     * @return array<mixed>
     */
    public static function withTwins(array $document): array
    {
        $schemas = is_array($document['components']['schemas'] ?? null) ? $document['components']['schemas'] : [];
        if ($schemas === []) {
            return $document;
        }
        [$bodyNames, $bodies] = self::requestBodies($document);
        // Only what a request hydrates: a response is built in code, and its classes keep naming the body.
        $hydrated = self::reachableComponents(names: $bodyNames, schemas: $schemas);
        $nested = [];
        foreach ([...array_map(static fn(string $name): mixed => $schemas[$name], $hydrated), ...$bodies] as $node) {
            self::collectNestedReferences(node: $node, parentKey: null, grandparentKey: null, found: $nested);
        }
        $twins = [];
        foreach ($bodyNames as $name) {
            $schema = $schemas[$name] ?? null;
            if (!array_key_exists($name, $nested) || !is_array($schema) || !self::isObjectClass($schema)) {
                continue;
            }
            $twin = $name . self::TWIN_SUFFIX;
            for ($counter = 2; array_key_exists($twin, $schemas) || in_array($twin, $twins, true); $counter++) {
                $twin = $name . self::TWIN_SUFFIX . $counter;
            }
            $twins[$name] = $twin;
        }
        if ($twins === []) {
            return $document;
        }
        foreach ($hydrated as $name) {
            $schemas[$name] = self::withNestedReferencesToTwins(node: $schemas[$name], twins: $twins, parentKey: null, grandparentKey: null);
        }
        foreach ($twins as $name => $twin) {
            $schemas[$twin] = $schemas[$name];
        }
        $document['components']['schemas'] = $schemas;
        $requestBodies = is_array($document['components']['requestBodies'] ?? null) ? $document['components']['requestBodies'] : [];
        if ($requestBodies !== []) {
            $document['components']['requestBodies'] = self::withNestedReferencesToTwins(node: $requestBodies, twins: $twins, parentKey: null, grandparentKey: null);
        }
        foreach (['paths', 'webhooks'] as $section) {
            foreach (is_array($document[$section] ?? null) ? $document[$section] : [] as $path => $pathItem) {
                foreach (is_array($pathItem) ? $pathItem : [] as $method => $operation) {
                    if (is_array($operation) && is_array($operation['requestBody'] ?? null)) {
                        $document[$section][$path][$method]['requestBody'] = self::withNestedReferencesToTwins(
                            node: $operation['requestBody'],
                            twins: $twins,
                            parentKey: null,
                            grandparentKey: null,
                        );
                    }
                }
            }
        }

        return $document;
    }

    /**
     * The component names a request body's media type names as its schema, directly or through a
     * `requestBodies` component, and every request body object as written.
     *
     * @param array<mixed> $document
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private static function requestBodies(array $document): array
    {
        $bodies = [];
        foreach (['paths', 'webhooks'] as $section) {
            foreach (is_array($document[$section] ?? null) ? $document[$section] : [] as $pathItem) {
                foreach (is_array($pathItem) ? $pathItem : [] as $operation) {
                    if (is_array($operation) && array_key_exists('requestBody', $operation)) {
                        $bodies[] = $operation['requestBody'];
                    }
                }
            }
        }
        $requestBodies = is_array($document['components']['requestBodies'] ?? null) ? $document['components']['requestBodies'] : [];
        $names = [];
        $resolved = [];
        foreach ($bodies as $body) {
            $reference = is_array($body) ? ($body['$ref'] ?? null) : null;
            if (is_string($reference) && str_starts_with($reference, self::REQUEST_BODY_PREFIX)) {
                $body = $requestBodies[substr($reference, strlen(self::REQUEST_BODY_PREFIX))] ?? null;
            }
            $resolved[] = $body;
            foreach (is_array($body) && is_array($body['content'] ?? null) ? $body['content'] : [] as $mediaType) {
                $name = self::componentName(is_array($mediaType) ? ($mediaType['schema']['$ref'] ?? null) : null);
                if ($name !== null) {
                    $names[] = $name;
                }
            }
        }

        return [array_values(array_unique($names)), $resolved];
    }

    /**
     * The components a request hydrates: the bodies, and every component their schemas name, transitively.
     *
     * @param list<string> $names
     * @param array<mixed> $schemas
     * @return list<string>
     */
    private static function reachableComponents(array $names, array $schemas): array
    {
        $reached = [];
        $pending = $names;
        while ($pending !== []) {
            $name = array_pop($pending);
            if (array_key_exists($name, $reached) || !array_key_exists($name, $schemas)) {
                continue;
            }
            $reached[$name] = true;
            $found = [];
            self::collectReferences(node: $schemas[$name], found: $found);
            foreach (array_keys($found) as $referenced) {
                $pending[] = (string)$referenced;
            }
        }

        return array_map(strval(...), array_keys($reached));
    }

    /**
     * @param array<array-key, true> $found a component named by digits is an integer key
     */
    private static function collectReferences(mixed $node, array &$found): void
    {
        if (!is_array($node)) {
            return;
        }
        $name = self::componentName($node['$ref'] ?? null);
        if ($name !== null) {
            $found[$name] = true;
        }
        foreach ($node as $child) {
            self::collectReferences(node: $child, found: $found);
        }
    }

    /**
     * @param array<string, true> $found
     */
    private static function collectNestedReferences(mixed $node, int|string|null $parentKey, int|string|null $grandparentKey, array &$found): void
    {
        if (!is_array($node) || self::isMediaTypeSchema(parentKey: $parentKey, grandparentKey: $grandparentKey, node: $node) || self::isAllOfMember($grandparentKey, $node)) {
            return;
        }
        $name = self::componentName($node['$ref'] ?? null);
        if ($name !== null) {
            $found[$name] = true;
        }
        foreach ($node as $key => $child) {
            self::collectNestedReferences(node: $child, parentKey: $key, grandparentKey: $parentKey, found: $found);
        }
    }

    /**
     * @param array<string, string> $twins
     */
    private static function withNestedReferencesToTwins(mixed $node, array $twins, int|string|null $parentKey, int|string|null $grandparentKey): mixed
    {
        if (!is_array($node) || self::isMediaTypeSchema(parentKey: $parentKey, grandparentKey: $grandparentKey, node: $node) || self::isAllOfMember($grandparentKey, $node)) {
            return $node;
        }
        $rewritten = [];
        foreach ($node as $key => $child) {
            if ($key === '$ref' && is_string($child)) {
                $rewritten[$key] = self::twinReference(reference: $child, twins: $twins);

                continue;
            }
            if ($key === 'mapping' && $parentKey === 'discriminator' && is_array($child)) {
                $rewritten[$key] = array_map(
                    static fn(mixed $target): mixed => is_string($target) ? self::twinReference(reference: $target, twins: $twins) : $target,
                    $child,
                );

                continue;
            }
            $rewritten[$key] = self::withNestedReferencesToTwins(node: $child, twins: $twins, parentKey: $key, grandparentKey: $parentKey);
        }

        return $rewritten;
    }

    /**
     * A reference, or a discriminator's bare component name, moved to the twin when it names a twinned body.
     *
     * @param array<string, string> $twins
     */
    private static function twinReference(string $reference, array $twins): string
    {
        $name = self::componentName($reference);
        if ($name !== null && array_key_exists($name, $twins)) {
            return self::SCHEMA_PREFIX . $twins[$name];
        }

        return array_key_exists($reference, $twins) ? $twins[$reference] : $reference;
    }

    /**
     * A media type's own `schema` that is only a reference: the body or the response itself, not a nested place.
     *
     * @param array<mixed> $node
     */
    private static function isMediaTypeSchema(int|string|null $parentKey, int|string|null $grandparentKey, array $node): bool
    {
        return $parentKey === 'schema' && is_string($grandparentKey) && str_contains($grandparentKey, '/') && array_key_exists('$ref', $node);
    }

    /**
     * A reference that is a member of an `allOf`: the schema around it extends or composes the class, which is
     * inheritance, not a value built from a nested place — `allOf: [{$ref: Body}, …]` keeps naming the body.
     *
     * @param array<mixed> $node
     */
    private static function isAllOfMember(int|string|null $grandparentKey, array $node): bool
    {
        return $grandparentKey === 'allOf' && array_key_exists('$ref', $node);
    }

    private static function componentName(mixed $reference): ?string
    {
        if (!is_string($reference) || !str_starts_with($reference, self::SCHEMA_PREFIX)) {
            return null;
        }
        $name = substr($reference, strlen(self::SCHEMA_PREFIX));

        return $name === '' || str_contains($name, '/') ? null : $name;
    }

    /**
     * @param array<mixed> $schema
     */
    private static function isObjectClass(array $schema): bool
    {
        return ($schema['type'] ?? null) === 'object' || is_array($schema['properties'] ?? null);
    }
}
