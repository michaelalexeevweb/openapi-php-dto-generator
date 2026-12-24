<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use OpenapiPhpDtoGenerator\Contract\ValidationError;

use function array_is_list;
use function array_key_exists;
use function array_push;
use function array_unique;
use function array_values;
use function count;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function sprintf;

/**
 * The array keywords of a JSON array: the item counts, `uniqueItems`, `items`, `contains`, `prefixItems` and
 * `unevaluatedItems`. Stateless: the walk it recurses through is handed in.
 *
 * @internal
 */
final class DtoArrayKeywords
{
    public function __construct(
        private readonly DtoEvaluatedLocations $evaluated,
    ) {
    }

    /**
     * @param array<mixed> $value
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    public function validateArray(DtoValidationWalk $walk, string $subject, array $value, array $constraints, int $depth, bool $propertyRulesOwnedByDto = true): array
    {
        $errors = [];
        $count = count($value);

        if (array_key_exists('minItems', $constraints) || array_key_exists('maxItems', $constraints)) {
            $countSchema = DtoValidationWalk::withCanonicalCounts($constraints, ['minItems', 'maxItems']);
            $errors = $walk->record->sharedCheckErrors(
                messages: DtoSchemaKeywords::itemCountErrors(subject: $subject, count: $count, schema: $countSchema),
                subject: $subject,
            );
            $maxItems = DtoSchemaKeywords::intConstraint($countSchema['maxItems'] ?? null);
            if ($maxItems !== null && $count > $maxItems) {
                // The array is refused already, and counting was the cheap question: walking every item
                // too let a request ten thousand items long pay a document pattern ten thousand times.
                // The `maxItems` refusal alone, as it always was: it comes last.
                return array_slice($errors, -1);
            }
        }

        if (($constraints['uniqueItems'] ?? false) === true) {
            array_push($errors, ...$walk->record->sharedCheckErrors(DtoSchemaKeywords::uniqueItemsErrors($subject, $value), $subject));
        }

        $itemConstraints = $constraints['items'] ?? null;
        // `!== []` is deliberately absent: `{}` decodes to an empty PHP array, and an EMPTY SCHEMA is
        // not an absent one — it matches every value. Treating the two alike meant `items: {}` marked
        // nothing as evaluated, so `unevaluatedItems: false` cut a valid array; `contains: {}` found no
        // match, so `minContains` could not be satisfied; and `additionalProperties: {}` left extra keys
        // unevaluated for `unevaluatedProperties: false` to reject. Measured on all three.
        if (is_array($itemConstraints)) {
            // Per JSON Schema 2020-12, `items` is a suffix validator: when `prefixItems` is
            // also present it applies only to indices ≥ count(prefixItems). The prefix
            // positions are validated by their own `prefixItems` schemas below.
            $prefixCount = (array_key_exists('prefixItems', $constraints) && is_array($constraints['prefixItems']))
                ? count($constraints['prefixItems'])
                : 0;

            // One item schema, applied to every element: whether it uses a composition keyword is a
            // property of the SCHEMA, so it is answered once here instead of on each element. Worth
            // ~18% of a long list, measured; the elements themselves are unchanged.
            $itemsHaveComposition = array_key_exists('allOf', $itemConstraints)
                || array_key_exists('oneOf', $itemConstraints)
                || array_key_exists('anyOf', $itemConstraints)
                || array_key_exists('enum', $itemConstraints)
                || array_key_exists('const', $itemConstraints)
                || array_key_exists('not', $itemConstraints)
                || array_key_exists('if', $itemConstraints);

            // An item schema that says nothing but `type` — a list of ids, a list of names — is the
            // common case, and the full walk paid a dozen key probes and a `sprintf()` per element to
            // learn "is it an integer". An element that passes the type test is done; one that fails,
            // or is an object (a date the walk normalises before testing), still takes the full walk,
            // so the verdict and its wording stay the walk's own.
            $onlyItemType = count($itemConstraints) === 1
                && is_string($itemConstraints['type'] ?? null)
                && $depth + 1 < DtoValidationWalk::MAX_VALIDATION_DEPTH
                    ? $itemConstraints['type']
                    : null;
            // An item the fast path passes is still a level below the list: counted once for all of them, as the
            // full walk counts each, so a verdict kept for an object above knows how deep its subtree went.
            if ($onlyItemType !== null && count($value) > $prefixCount) {
                $walk->reachedDepth($depth + 1);
            }

            foreach ($value as $index => $itemValue) {
                if (is_int($index) && $index < $prefixCount) {
                    continue;
                }

                if (
                    $onlyItemType !== null
                    && !is_object($itemValue)
                    && $walk->matchesOpenApiType(value: $itemValue, type: $onlyItemType)
                ) {
                    continue;
                }

                $itemErrors = $walk->validateConstraints(
                    subject: sprintf('%s.%s', $subject, (string)$index),
                    value: $itemValue,
                    constraints: $itemConstraints,
                    depth: $depth + 1,
                    hasComposition: $itemsHaveComposition,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                // A member that passed adds nothing and stops nothing: the common case pays one comparison.
                if ($itemErrors !== []) {
                    array_push($errors, ...$itemErrors);
                    if ($walk->record->stopsTheWalk(errors: $errors, memberErrors: $itemErrors)) {
                        return $errors;
                    }
                }
            }
        }

        $containsSchema = $constraints['contains'] ?? null;
        if (is_array($containsSchema)) {
            // Same reasoning as `items` above: one schema, every element, so the question is asked
            // once rather than per element.
            $containsHasComposition = array_key_exists('allOf', $containsSchema)
                || array_key_exists('oneOf', $containsSchema)
                || array_key_exists('anyOf', $containsSchema)
                || array_key_exists('enum', $containsSchema)
                || array_key_exists('const', $containsSchema)
                || array_key_exists('not', $containsSchema)
                || array_key_exists('if', $containsSchema);
            $matchCount = 0;
            $incompleteMatch = [];
            foreach ($value as $index => $itemValue) {
                // Only an unfinished check of these errors is ever reported, and it must say which
                // member it could not finish — `items` names it the same way.
                $itemErrors = $walk->validateConstraints(
                    subject: sprintf('%s.%s', $subject, (string)$index),
                    value: $itemValue,
                    constraints: $containsSchema,
                    depth: $depth + 1,
                    hasComposition: $containsHasComposition,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                if ($itemErrors === []) {
                    $matchCount++;
                }
                $incompleteMatch = [...$incompleteMatch, ...$walk->record->incompleteVerdict($itemErrors)];
                if ($walk->record->engineGaveUp($itemErrors)) {
                    return [...$errors, ...$incompleteMatch];
                }
            }
            // An item whose match could not be decided makes the count unknown.
            if ($incompleteMatch !== []) {
                $errors = [...$errors, ...array_values(array_unique($incompleteMatch))];
            }

            array_push($errors, ...$walk->record->sharedCheckErrors(
                messages: DtoSchemaKeywords::containsCountErrors(
                    subject: $subject,
                    matchCount: $matchCount,
                    schema: DtoValidationWalk::withCanonicalCounts($constraints, ['minContains', 'maxContains']),
                ),
                subject: $subject,
            ));
        }

        if (array_key_exists('prefixItems', $constraints) && is_array($constraints['prefixItems'])) {
            foreach ($constraints['prefixItems'] as $index => $itemSchema) {
                if (!is_array($itemSchema) || !array_key_exists($index, $value)) {
                    break;
                }
                array_push(
                    $errors,
                    ...$walk->validateConstraints(
                        subject: sprintf('%s.%s', $subject, (string)$index),
                        value: $value[$index],
                        constraints: $itemSchema,
                        depth: $depth + 1,
                        propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                    ),
                );
            }
        }

        // unevaluatedItems (JSON Schema 2019-09/2020-12): applies to list positions not
        // already "evaluated" by prefixItems/items/contains NOR by an in-place applicator.
        // Only meaningful for JSON arrays (lists); `true` places no constraint.
        if (
            array_key_exists('unevaluatedItems', $constraints)
            && $constraints['unevaluatedItems'] !== true
            && array_is_list($value)
        ) {
            $unevaluated = $constraints['unevaluatedItems'];
            $evaluatedIndices = $this->evaluated->collectEvaluatedItems($walk, $subject, $value, $constraints, $depth);
            foreach ($value as $index => $itemValue) {
                if (array_key_exists($index, $evaluatedIndices)) {
                    continue;
                }
                if ($unevaluated === false) {
                    $errors[] = $walk->record->violation(ValidationError::UnevaluatedItem, $subject, [(string)$index]);
                    if (count($errors) >= DtoValidationRecord::MAX_REPORTED_ERRORS) {
                        return $errors;
                    }
                } elseif (is_array($unevaluated) && $unevaluated !== []) {
                    $itemErrors = $walk->validateConstraints(
                        subject: sprintf('%s.%s', $subject, (string)$index),
                        value: $itemValue,
                        constraints: $unevaluated,
                        depth: $depth + 1,
                        propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                    );
                    // A member that passed adds nothing and stops nothing: the common case pays one comparison.
                    if ($itemErrors !== []) {
                        array_push($errors, ...$itemErrors);
                        if ($walk->record->stopsTheWalk(errors: $errors, memberErrors: $itemErrors)) {
                            return $errors;
                        }
                    }
                }
            }
        }

        return $errors;
    }
}
