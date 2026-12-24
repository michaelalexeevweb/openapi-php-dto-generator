<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use function array_key_exists;
use function array_keys;
use function count;
use function is_array;
use function is_int;
use function sprintf;

/**
 * The keys and items a schema location evaluated — by its own keywords and by every in-place applicator that
 * applies — which `unevaluatedProperties` and `unevaluatedItems` judge the rest of. Stateless: the walk it asks
 * whether a branch applies is handed in.
 *
 * @internal
 */
final class DtoEvaluatedLocations
{
    /**
     * Collects the object keys considered "evaluated" at this schema location — by its own
     * properties/patternProperties/additionalProperties and by every in-place applicator
     * (allOf, passing anyOf/oneOf branches, the applicable if/then/else, matching
     * dependentSchemas) that applies to the same object. Backs `unevaluatedProperties`,
     * which only inspects keys left over after all of these.
     *
     * A branch contributes annotations only when it actually applies (a failing anyOf/oneOf
     * branch, or the non-taken if/then/else arm, is discarded) — mirroring the JSON Schema
     * rule that annotations from unsuccessful subschemas are dropped.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, true>
     */
    public function collectEvaluatedProperties(DtoValidationWalk $walk, string $subject, mixed $value, array $constraints, int $depth, bool $asSubschema = false): array
    {
        if (!is_array($value) || $depth >= DtoValidationWalk::MAX_VALIDATION_DEPTH) {
            return [];
        }
        $constraints = $walk->wireSchemas->withReferencedWireSchema($constraints);

        // An in-place subschema carrying its own `unevaluatedProperties` (anything but `false`) has evaluated
        // every position that reached it — the ones it did not, it just did. Its annotation belongs to
        // the location above, which read none of it: `allOf: [{unevaluatedProperties: {…}}], unevaluatedProperties: false`
        // refused what the branch had already checked. Not for the location's OWN keyword, which is
        // the one asking.
        if ($asSubschema && array_key_exists('unevaluatedProperties', $constraints) && $constraints['unevaluatedProperties'] !== false) {
            $all = [];
            foreach (array_keys($value) as $key) {
                $all[(string)$key] = true;
            }

            return $all;
        }

        // The annotation walk reads the same subschema keys the validation walk reads, so it needs
        // the same rewrite: `items: true` marks every index evaluated, `false` marks none.
        $constraints = DtoValidationWalk::expandBooleanSubschemas($constraints);

        $evaluated = [];

        if (is_array($constraints['properties'] ?? null)) {
            // A declared name that reads as an integer ("7") is an int key in PHP: no is_string() filter.
            foreach (array_keys($constraints['properties']) as $propName) {
                if (array_key_exists($propName, $value)) {
                    $evaluated[(string)$propName] = true;
                }
            }
        }

        if (is_array($constraints['patternProperties'] ?? null)) {
            // A pattern that reads as an integer ("1") is an int key in PHP: read it as the string it is.
            foreach (array_keys($constraints['patternProperties']) as $pattern) {
                foreach (array_keys($value) as $key) {
                    $matches = $walk->scalars->keyMatchesPattern((string)$key, (string)$pattern);
                    // Undecided marks nothing — an unevaluated key is the closed answer — and stops:
                    // the validation walk has refused this object already.
                    if ($matches === null) {
                        break 2;
                    }
                    if ($matches) {
                        $evaluated[(string)$key] = true;
                    }
                }
            }
        }

        // additionalProperties as a schema (or `true`) evaluates every remaining key.
        $additional = $constraints['additionalProperties'] ?? null;
        if ($additional === true || is_array($additional)) {
            foreach (array_keys($value) as $key) {
                $evaluated[(string)$key] = true;
            }
        }

        if (is_array($constraints['allOf'] ?? null)) {
            foreach ($constraints['allOf'] as $branch) {
                if (is_array($branch)) {
                    $evaluated += $this->collectEvaluatedProperties($walk, $subject, $value, $branch, $depth + 1, asSubschema: true);
                }
            }
        }

        foreach (['anyOf', 'oneOf'] as $unionKey) {
            if (!is_array($constraints[$unionKey] ?? null)) {
                continue;
            }
            foreach ($constraints[$unionKey] as $branch) {
                if (
                    is_array($branch)
                    && $walk->matchesOpenApiType($value, $branch['type'] ?? null)
                    && $walk->validateConstraints($subject, $value, $branch, $depth + 1) === []
                ) {
                    $evaluated += $this->collectEvaluatedProperties($walk, $subject, $value, $branch, $depth + 1, asSubschema: true);
                }
            }
        }

        if (is_array($constraints['if'] ?? null)) {
            $ifApplies = $walk->validateConstraints($subject, $value, $constraints['if'], $depth + 1) === [];
            if ($ifApplies) {
                $evaluated += $this->collectEvaluatedProperties($walk, $subject, $value, $constraints['if'], $depth + 1, asSubschema: true);
                if (is_array($constraints['then'] ?? null)) {
                    $evaluated += $this->collectEvaluatedProperties($walk, $subject, $value, $constraints['then'], $depth + 1, asSubschema: true);
                }
            } elseif (is_array($constraints['else'] ?? null)) {
                $evaluated += $this->collectEvaluatedProperties($walk, $subject, $value, $constraints['else'], $depth + 1, asSubschema: true);
            }
        }

        if (is_array($constraints['dependentSchemas'] ?? null)) {
            foreach ($constraints['dependentSchemas'] as $ifProp => $schema) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $ifProp = (string)$ifProp;
                if (array_key_exists($ifProp, $value) && is_array($schema)) {
                    $evaluated += $this->collectEvaluatedProperties($walk, $subject, $value, $schema, $depth + 1, asSubschema: true);
                }
            }
        }

        return $evaluated;
    }

    /**
     * Array counterpart of {@see collectEvaluatedProperties}: collects the list indices
     * considered "evaluated" by prefixItems/items/contains and by in-place applicators.
     * Backs `unevaluatedItems`.
     *
     * @param array<string, mixed> $constraints
     * @return array<int, true>
     */
    public function collectEvaluatedItems(DtoValidationWalk $walk, string $subject, mixed $value, array $constraints, int $depth, bool $asSubschema = false): array
    {
        if (!is_array($value) || $depth >= DtoValidationWalk::MAX_VALIDATION_DEPTH) {
            return [];
        }
        $constraints = $walk->wireSchemas->withReferencedWireSchema($constraints);

        // An in-place subschema carrying its own `unevaluatedItems` (anything but `false`) has evaluated
        // every position that reached it — the ones it did not, it just did. Its annotation belongs to
        // the location above, which read none of it: `allOf: [{unevaluatedItems: {…}}], unevaluatedItems: false`
        // refused what the branch had already checked. Not for the location's OWN keyword, which is
        // the one asking.
        if ($asSubschema && array_key_exists('unevaluatedItems', $constraints) && $constraints['unevaluatedItems'] !== false) {
            $all = [];
            foreach (array_keys($value) as $key) {
                $all[$key] = true;
            }

            return $all;
        }

        // The annotation walk reads the same subschema keys the validation walk reads, so it needs
        // the same rewrite: `items: true` marks every index evaluated, `false` marks none.
        $constraints = DtoValidationWalk::expandBooleanSubschemas($constraints);

        $evaluated = [];

        $prefixCount = 0;
        if (is_array($constraints['prefixItems'] ?? null)) {
            $prefixCount = count($constraints['prefixItems']);
            foreach (array_keys($value) as $key) {
                if (is_int($key) && $key < $prefixCount) {
                    $evaluated[$key] = true;
                }
            }
        }

        // `items` (a schema, not `false`) is a suffix validator covering every index at or
        // beyond the prefix length → all such positions are evaluated.
        $items = $constraints['items'] ?? null;
        if (is_array($items)) {
            foreach (array_keys($value) as $key) {
                if (is_int($key) && $key >= $prefixCount) {
                    $evaluated[$key] = true;
                }
            }
        }

        // `contains` evaluates each index whose item matches the contains schema.
        $contains = $constraints['contains'] ?? null;
        if (is_array($contains)) {
            foreach ($value as $key => $itemValue) {
                if (is_int($key) && $walk->validateConstraints(sprintf('%s.%s', $subject, (string)$key), $itemValue, $contains, $depth + 1) === []) {
                    $evaluated[$key] = true;
                }
            }
        }

        if (is_array($constraints['allOf'] ?? null)) {
            foreach ($constraints['allOf'] as $branch) {
                if (is_array($branch)) {
                    $evaluated += $this->collectEvaluatedItems($walk, $subject, $value, $branch, $depth + 1, asSubschema: true);
                }
            }
        }

        foreach (['anyOf', 'oneOf'] as $unionKey) {
            if (!is_array($constraints[$unionKey] ?? null)) {
                continue;
            }
            foreach ($constraints[$unionKey] as $branch) {
                if (
                    is_array($branch)
                    && $walk->matchesOpenApiType($value, $branch['type'] ?? null)
                    && $walk->validateConstraints($subject, $value, $branch, $depth + 1) === []
                ) {
                    $evaluated += $this->collectEvaluatedItems($walk, $subject, $value, $branch, $depth + 1, asSubschema: true);
                }
            }
        }

        if (is_array($constraints['if'] ?? null)) {
            $ifApplies = $walk->validateConstraints($subject, $value, $constraints['if'], $depth + 1) === [];
            if ($ifApplies) {
                $evaluated += $this->collectEvaluatedItems($walk, $subject, $value, $constraints['if'], $depth + 1, asSubschema: true);
                if (is_array($constraints['then'] ?? null)) {
                    $evaluated += $this->collectEvaluatedItems($walk, $subject, $value, $constraints['then'], $depth + 1, asSubschema: true);
                }
            } elseif (is_array($constraints['else'] ?? null)) {
                $evaluated += $this->collectEvaluatedItems($walk, $subject, $value, $constraints['else'], $depth + 1, asSubschema: true);
            }
        }

        return $evaluated;
    }
}
