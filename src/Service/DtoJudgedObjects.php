<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use stdClass;
use WeakMap;

use function array_is_list;
use function array_key_exists;
use function count;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_bool;
use function is_scalar;
use function is_string;
use function method_exists;

/**
 * Opt-in: the DTOs {@see DtoDeserializer} built from a JSON body its class's wire schema accepted whole — and
 * built losing nothing that schema judged — so {@see DtoNormalizer} does not judge them a second time. Handed
 * to both, it is what connects them:
 *
 * ```php
 * $judged = new DtoJudgedObjects();
 * $deserializer = new DtoDeserializer(judgedObjects: $judged);
 * $normalizer = new DtoNormalizer(judgedObjects: $judged);
 * ```
 *
 * Without it — the default — every DTO is judged by {@see DtoNormalizer::validate()} as it will be written,
 * whoever built it. With it, a DTO this holds is taken as judged, and only written. What it holds:
 *
 * - the object {@see DtoDeserializer::deserialize()} returned for a JSON body the wire schema of the class
 *   asked for accepted, built as that very class — not a subtype a discriminator picked, not a body some of
 *   whose properties a route attribute, the query or the form filled;
 * - of a class whose wire schema, and every class schema and definition it reaches, is round-trip safe: it
 *   uses only keywords whose verdict cannot change when the body is built and written back
 *   ({@see self::safeSchema()}, a whitelist — an unknown keyword is not safe). Not safe, so the DTO is judged
 *   as it is written: `readOnly`/`writeOnly` (a request and a response are judged by different rules),
 *   `minProperties`/`maxProperties`, `dependentRequired`/`dependentSchemas`, `patternProperties`,
 *   `propertyNames`, `unevaluated*`, `oneOf`, `not`, `if`, `contains`, `prefixItems`, `default`, any `anyOf`
 *   but the `[{type: null}, X]` of a nullable value, `enum`/`const` holding an array or object, `uniqueItems`
 *   over anything but plain scalars, `required` naming a key its own `properties` do not, and `pattern`,
 *   `minLength`, `maxLength`, `enum`, `const` beside a `date`, `date-time` or `time` format — the DTO holds a
 *   date and writes it in its own spelling (`Z` as `+00:00`);
 * - and only when the accepted body held no key the built object drops, at any depth: a key that no
 *   `properties` declares at its place, and no `additionalProperties` schema keeps, leaves the object unnoted;
 * - that object only: a nested DTO handed to the normalizer on its own, a copy (`clone`, a `with…()`) and
 *   anything the application built itself are judged in full;
 * - by identity, weakly: an object the application lets go of leaves the map with it, so a long-running
 *   worker keeps none. A WeakMap is per object, never per class or per request.
 *
 * The one thing it cannot see is a change made in place: a generated DTO's `addItemTo…()` adder, or a
 * nested DTO changed through one, after the body was accepted. Such a DTO is written unjudged. Call
 * {@see forget()} after changing one, or leave this off where DTOs are changed before they are written.
 */
final class DtoJudgedObjects
{
    /** Formats a DTO holds as a date object and writes in its own spelling, not the one received. */
    private const array TEMPORAL_FORMATS = ['date', 'date-time', 'datetime', 'time', 'duration'];

    /** Keywords that judge nothing, or judge a value the DTO writes back as it was received. */
    private const array PLAIN_KEYWORDS = [
        'type', 'nullable', 'title', 'description', 'deprecated', '$comment', 'example', 'examples', 'format',
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minItems', 'maxItems',
        'x-php-inline-enum',
    ];

    /** Scalar JSON types: `uniqueItems` over them compares what is written as what was received. */
    private const array SCALAR_TYPES = ['string', 'integer', 'number', 'boolean'];

    /** @var WeakMap<object, true> */
    private WeakMap $accepted;

    /**
     * Per class: whether its wire schema is round-trip safe — see {@see safeSchema()}. Class-keyed, read from
     * the generated code alone, no request data.
     *
     * @var array<string, bool>
     */
    private array $roundTripSafe = [];

    /**
     * The wire schema of each generated class the body walk meets, read once. Class-keyed, no request data.
     *
     * @var array<string, array<array-key, mixed>|bool>
     */
    private array $wireSchemas = [];

    /**
     * The schemas judging a place that names one generated class alone, by class, collected once.
     *
     * @var array<string, list<array<array-key, mixed>>>
     */
    private array $classViews = [];

    public function __construct()
    {
        $this->accepted = new WeakMap();
    }

    /**
     * Notes `$dto`, built from `$body` its wire schema accepted, where the DTO writes a body that schema judges
     * alike: its class is round-trip safe and the body held no key the object drops. Machinery for
     * {@see DtoDeserializer}, not an API to call yourself: a DTO noted here is written unjudged.
     *
     * @internal
     *
     * @param array<array-key, mixed> $body the decoded JSON body, its objects below the root as `stdClass`
     */
    public function remember(object $dto, array $body): void
    {
        if (!$this->roundTripSafe($dto::class) || !$this->keepsEveryKey(schema: ['x-php-schema-of' => $dto::class], value: (object)$body)) {
            return;
        }
        $this->accepted[$dto] = true;
    }

    /** Whether `$dto` is an object noted by {@see remember()} and not {@see forget() forgotten} since. */
    public function holds(object $dto): bool
    {
        return $this->accepted->offsetExists($dto);
    }

    /** Drops the note of `$dto`: it is judged in full again — after changing it in place, say. */
    public function forget(object $dto): void
    {
        $this->accepted->offsetUnset($dto);
    }

    /** Whether the wire schema of `$class`, and all it reaches, is round-trip safe. Worked out once per class. */
    private function roundTripSafe(string $class): bool
    {
        if (!array_key_exists($class, $this->roundTripSafe)) {
            $visited = [];
            $this->roundTripSafe[$class] = $this->safeSchema(schema: ['x-php-schema-of' => $class], visitedClasses: $visited);
        }

        return $this->roundTripSafe[$class];
    }

    /**
     * Whether every keyword of `$schema` — and of every schema below it, the class schemas `x-php-schema-of`
     * and `x-php-def-of` name included — judges the JSON a built DTO writes as it judged the body the DTO was
     * built from, given the body held no key the build drops. A whitelist: a keyword not named here is not safe.
     *
     * @param array<string, true> $visitedClasses
     */
    private function safeSchema(mixed $schema, array &$visitedClasses): bool
    {
        if (is_bool($schema)) {
            return true;
        }
        if (!is_array($schema)) {
            return false;
        }
        $temporal = in_array($schema['format'] ?? null, self::TEMPORAL_FORMATS, true);
        foreach ($schema as $keyword => $value) {
            $safe = match ((string)$keyword) {
                'enum' => !$temporal && is_array($value) && $this->scalarsOnly($value),
                'const' => !$temporal && ($value === null || is_scalar($value)),
                'minLength', 'maxLength', 'pattern' => !$temporal,
                'uniqueItems' => $value === false || $this->scalarItems($schema['items'] ?? null),
                'required' => is_array($value) && $this->declaredByProperties(names: $value, properties: $schema['properties'] ?? null),
                'properties', '$defs' => is_array($value) && $this->safeMembers(members: $value, visitedClasses: $visitedClasses),
                // One schema for every item; a tuple's positions are not walked here.
                'items', 'additionalProperties' => (is_bool($value) || $value === [] || (is_array($value) && !array_is_list($value)))
                    && $this->safeSchema(schema: $value, visitedClasses: $visitedClasses),
                'allOf' => is_array($value) && array_is_list($value) && $this->safeMembers(members: $value, visitedClasses: $visitedClasses),
                // A nullable value — null, or the one other branch — or a choice among plain scalars, which a
                // JSON body builds as the very value received: no key to drop, no spelling to change.
                'anyOf' => is_array($value) && array_is_list($value) && $this->safeMembers(members: $value, visitedClasses: $visitedClasses)
                    && ($this->nullableBranch($value) || $this->scalarBranches($value)),
                'oneOf' => is_array($value) && array_is_list($value) && $this->safeMembers(members: $value, visitedClasses: $visitedClasses)
                    && $this->scalarBranches($value),
                'x-php-schema-of' => is_string($value) && $this->safeClass(class: $value, visitedClasses: $visitedClasses),
                // The owner's whole schema is walked, its `$defs` with it.
                'x-php-def-of' => is_string($value) && is_string($schema['x-php-def'] ?? null) && $this->safeClass(class: $value, visitedClasses: $visitedClasses),
                'x-php-def' => is_string($value) && is_string($schema['x-php-def-of'] ?? null),
                default => in_array($keyword, self::PLAIN_KEYWORDS, true),
            };
            if (!$safe) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $members
     * @param array<string, true> $visitedClasses
     */
    private function safeMembers(array $members, array &$visitedClasses): bool
    {
        foreach ($members as $member) {
            if (!$this->safeSchema(schema: $member, visitedClasses: $visitedClasses)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $visitedClasses
     */
    private function safeClass(string $class, array &$visitedClasses): bool
    {
        if (array_key_exists($class, $visitedClasses)) {
            return true;
        }
        $visitedClasses[$class] = true;
        // A union interface, a parameter class: its schema is not read here, so it is not trusted.
        if (!method_exists($class, 'getOpenApiSchema')) {
            return false;
        }

        return $this->safeSchema(schema: $class::getOpenApiSchema(), visitedClasses: $visitedClasses);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private function scalarsOnly(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && !is_scalar($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<mixed> $branches
     */
    private function nullableBranch(array $branches): bool
    {
        return count($branches) === 2 && ($branches[0] === ['type' => 'null'] || $branches[1] === ['type' => 'null']);
    }

    /**
     * Whether every branch states a scalar `type` (or `null`) and nothing an object, an array or a date is
     * built from.
     *
     * @param list<mixed> $branches
     */
    private function scalarBranches(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return false;
            }
            $types = $branch['type'] ?? null;
            foreach (is_array($types) ? $types : [$types] as $type) {
                if ($type !== 'null' && !in_array($type, self::SCALAR_TYPES, true)) {
                    return false;
                }
            }
            if (in_array($branch['format'] ?? null, self::TEMPORAL_FORMATS, true)) {
                return false;
            }
            foreach (['x-php-schema-of', 'x-php-def-of', 'properties', 'items', 'allOf', 'anyOf', 'oneOf'] as $keyword) {
                if (array_key_exists($keyword, $branch)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function scalarItems(mixed $items): bool
    {
        return is_array($items)
            && in_array($items['type'] ?? null, self::SCALAR_TYPES, true)
            && !in_array($items['format'] ?? null, self::TEMPORAL_FORMATS, true)
            && !array_key_exists('x-php-schema-of', $items);
    }

    /**
     * @param array<array-key, mixed> $names
     */
    private function declaredByProperties(array $names, mixed $properties): bool
    {
        foreach ($names as $name) {
            if (!is_string($name) || !is_array($properties) || !array_key_exists($name, $properties)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether building `$value` by `$schema` keeps every key of every object in it: each is declared by a
     * `properties` at its place — of an `allOf` member, the class named there and the nullable branch too — or
     * kept by an `additionalProperties` schema there. Asked of a round-trip-safe schema only, so no other
     * keyword decides how a value is built.
     *
     * @param array<array-key, mixed>|bool $schema
     */
    private function keepsEveryKey(array|bool $schema, mixed $value): bool
    {
        if (!is_array($value) && !$value instanceof stdClass) {
            return true;
        }
        $views = $this->viewsOf($schema);
        if (is_array($value) && array_is_list($value) && $value !== []) {
            return $this->keepsEveryItemKey(views: $views, items: $value);
        }
        foreach (is_array($value) ? $value : get_object_vars($value) as $key => $member) {
            $matched = false;
            foreach ($views as $view) {
                $properties = $view['properties'] ?? null;
                $memberSchema = is_array($properties) && array_key_exists($key, $properties) ? $properties[$key] : null;
                if ($memberSchema === null && is_array($view['additionalProperties'] ?? null)) {
                    $memberSchema = $view['additionalProperties'];
                }
                if (!is_array($memberSchema) && !is_bool($memberSchema)) {
                    continue;
                }
                $matched = true;
                if (!$this->keepsEveryKey(schema: $memberSchema, value: $member)) {
                    return false;
                }
            }
            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<array-key, mixed>> $views
     * @param list<mixed> $items
     */
    private function keepsEveryItemKey(array $views, array $items): bool
    {
        foreach ($views as $view) {
            $itemSchema = $view['items'] ?? null;
            if (!is_array($itemSchema) && !is_bool($itemSchema)) {
                continue;
            }
            foreach ($items as $item) {
                if (!$this->keepsEveryKey(schema: $itemSchema, value: $item)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed>|bool $schema
     * @return list<array<array-key, mixed>>
     */
    private function viewsOf(array|bool $schema): array
    {
        $class = is_array($schema) && count($schema) === 1 ? ($schema['x-php-schema-of'] ?? null) : null;
        if (is_string($class) && array_key_exists($class, $this->classViews)) {
            return $this->classViews[$class];
        }
        $views = [];
        $this->collectViews(schema: $schema, views: $views, visited: []);
        if (is_string($class)) {
            $this->classViews[$class] = $views;
        }

        return $views;
    }

    /**
     * The schemas judging one place: `$schema`, its `allOf` and nullable `anyOf` members, the class schema an
     * `x-php-schema-of` names and the definition an `x-php-def` names, each followed in turn.
     *
     * @param array<array-key, mixed>|bool $schema
     * @param list<array<array-key, mixed>> $views
     * @param array<string, true> $visited the classes and definitions followed on the way here
     */
    private function collectViews(array|bool $schema, array &$views, array $visited): void
    {
        if (is_bool($schema)) {
            return;
        }
        $views[] = $schema;
        $members = [
            ...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []),
            ...(is_array($schema['anyOf'] ?? null) ? $schema['anyOf'] : []),
        ];
        $class = $schema['x-php-schema-of'] ?? null;
        if (is_string($class) && !array_key_exists($class, $visited) && method_exists($class, 'getOpenApiSchema')) {
            $visited[$class] = true;
            $members[] = $this->wireSchemaOf($class);
        }
        $owner = $schema['x-php-def-of'] ?? null;
        $name = $schema['x-php-def'] ?? null;
        if (is_string($owner) && is_string($name) && !array_key_exists($owner . '#' . $name, $visited) && method_exists($owner, 'getOpenApiSchema')) {
            $visited[$owner . '#' . $name] = true;
            $root = $this->wireSchemaOf($owner);
            $definitions = is_array($root) ? ($root['$defs'] ?? null) : null;
            if (is_array($definitions) && array_key_exists($name, $definitions)) {
                $members[] = $definitions[$name];
            }
        }
        foreach ($members as $member) {
            if (is_array($member) || is_bool($member)) {
                $this->collectViews(schema: $member, views: $views, visited: $visited);
            }
        }
    }

    /**
     * @return array<array-key, mixed>|bool
     */
    private function wireSchemaOf(string $class): array|bool
    {
        if (!array_key_exists($class, $this->wireSchemas)) {
            $schema = method_exists($class, 'getOpenApiSchema') ? $class::getOpenApiSchema() : false;
            $this->wireSchemas[$class] = is_array($schema) || is_bool($schema) ? $schema : false;
        }

        return $this->wireSchemas[$class];
    }
}
