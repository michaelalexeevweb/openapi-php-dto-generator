<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use OpenapiPhpDtoGenerator\Contract\ValidationError;

use function array_diff_key;
use function array_key_exists;
use function array_keys;
use function array_push;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * The object keywords of a JSON object or a generated DTO's payload: the property counts, `properties`,
 * `required`, `patternProperties`, `propertyNames`, `additionalProperties`, `dependentRequired`,
 * `dependentSchemas` and `unevaluatedProperties`. Stateless: the walk it recurses through is handed in.
 *
 * @internal
 */
final class DtoObjectKeywords
{
    public function __construct(
        private readonly DtoEvaluatedLocations $evaluated,
    ) {
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $constraints
     * @param array<array-key, mixed> $undeclaredKeysSent keys a generated DTO was sent beside its properties
     * @return array<string>
     */
    public function validateObjectConstraints(
        DtoValidationWalk $walk,
        string $subject,
        array $value,
        array $constraints,
        int $depth,
        array $undeclaredKeysSent = [],
        bool $propertyRulesOwnedByDto = true,
    ): array {
        $errors = [];
        // A DTO's undeclared keys were in the body as well: counted on what the object holds alone, a
        // union member built from `{"other": 1}` had no key, and `minProperties: 1` beside the union
        // refused the body that met it.
        $count = count($value) + count(array_diff_key($undeclaredKeysSent, $value));

        if (array_key_exists('minProperties', $constraints) || array_key_exists('maxProperties', $constraints)) {
            $errors = $walk->record->sharedCheckErrors(
                messages: DtoSchemaKeywords::propertyCountErrors(
                    subject: $subject,
                    count: $count,
                    schema: DtoValidationWalk::withCanonicalCounts($constraints, ['minProperties', 'maxProperties']),
                ),
                subject: $subject,
            );
        }

        $definedPropertyNames = null;
        if (is_array($constraints['properties'] ?? null)) {
            $definedPropertyNames = $this->validateDeclaredProperties(
                walk: $walk,
                subject: $subject,
                value: $value,
                properties: $constraints['properties'],
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
            );
        }

        if (is_array($constraints['required'] ?? null)) {
            array_push(
                $errors,
                ...$this->requiredErrors(
                    walk: $walk,
                    subject: $subject,
                    value: $value,
                    required: $constraints['required'],
                    constraints: $constraints,
                    undeclaredKeysSent: $undeclaredKeysSent,
                ),
            );
        }

        // patternProperties: every key matching a pattern is validated against its schema. The keys
        // that matched are remembered, so `additionalProperties` below does not run every pattern over
        // every key a second time.
        $patternMatchedKeys = [];
        if (
            is_array($constraints['patternProperties'] ?? null)
            && !$this->validatePatternProperties(
                walk: $walk,
                subject: $subject,
                value: $value,
                patternProperties: $constraints['patternProperties'],
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
                patternMatchedKeys: $patternMatchedKeys,
            )
        ) {
            return $errors;
        }

        // propertyNames: every key (as a string) must validate against the schema.
        if (
            is_array($constraints['propertyNames'] ?? null)
            && !$this->validatePropertyNames(
                walk: $walk,
                subject: $subject,
                value: $value,
                propertyNames: $constraints['propertyNames'],
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
            )
        ) {
            return $errors;
        }

        $additionalProperties = $constraints['additionalProperties'] ?? null;
        if (
            ($additionalProperties === false || is_array($additionalProperties))
            && !$this->validateAdditionalProperties(
                walk: $walk,
                subject: $subject,
                value: $value,
                additionalProperties: $additionalProperties,
                definedPropertyNames: $definedPropertyNames,
                patternMatchedKeys: $patternMatchedKeys,
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
            )
        ) {
            return $errors;
        }

        if (array_key_exists('dependentRequired', $constraints) && is_array($constraints['dependentRequired'])) {
            array_push($errors, ...$this->dependentRequiredErrors($walk, $subject, $value, $constraints['dependentRequired'], $undeclaredKeysSent));
        }

        if (array_key_exists('dependentSchemas', $constraints) && is_array($constraints['dependentSchemas'])) {
            foreach ($constraints['dependentSchemas'] as $ifProp => $schema) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $ifProp = (string)$ifProp;
                if (!is_array($schema) || !array_key_exists($ifProp, $value)) {
                    continue;
                }
                array_push($errors, ...$walk->validateConstraints($subject, $value, $schema, $depth + 1, propertyRulesOwnedByDto: $propertyRulesOwnedByDto));
            }
        }

        // unevaluatedProperties (JSON Schema 2019-09/2020-12): applies to keys not already
        // "evaluated" by this schema's own properties/patternProperties/additionalProperties
        // NOR by any in-place applicator (allOf, passing anyOf/oneOf branches, the applicable
        // if/then/else, matching dependentSchemas). `true` places no constraint.
        if (array_key_exists('unevaluatedProperties', $constraints) && $constraints['unevaluatedProperties'] !== true) {
            $this->validateUnevaluatedProperties(
                walk: $walk,
                subject: $subject,
                value: $value,
                constraints: $constraints,
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
            );
        }

        return $errors;
    }

    /**
     * `properties`: every declared member the object holds, against its schema. Returns the declared names,
     * which `additionalProperties` asks about afterwards.
     *
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $properties
     * @param array<string> $errors
     * @return list<string>
     */
    private function validateDeclaredProperties(
        DtoValidationWalk $walk,
        string $subject,
        array $value,
        array $properties,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
    ): array {
        $definedPropertyNames = [];
        foreach ($properties as $propName => $propSchema) {
            // A name that reads as an integer (`7`) is an int key of the map.
            $propName = (string)$propName;
            if (!is_array($propSchema)) {
                continue;
            }
            $definedPropertyNames[] = $propName;
            if (!array_key_exists($propName, $value)) {
                continue;
            }
            array_push(
                $errors,
                ...$walk->validateConstraints(
                    subject: DtoSchemaKeywords::memberSubject($subject, $propName),
                    value: $value[$propName],
                    constraints: $propSchema,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                ),
            );
        }

        return $definedPropertyNames;
    }

    /**
     * `required`, read for the direction judged: `writeOnly` is not required of a response, `readOnly` not
     * of a request.
     *
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $required
     * @param array<string, mixed> $constraints
     * @param array<array-key, mixed> $undeclaredKeysSent
     * @return array<string>
     */
    private function requiredErrors(DtoValidationWalk $walk, string $subject, array $value, array $required, array $constraints, array $undeclaredKeysSent): array
    {
        $errors = [];
        foreach ($required as $requiredProp) {
            if (!is_string($requiredProp)) {
                continue;
            }
            // A response leaves out what is `writeOnly` (OpenAPI: "SHOULD NOT be sent as part of the
            // response"), so it is not required there.
            if ($walk->judgesAResponse && (($constraints['properties'][$requiredProp] ?? null)['writeOnly'] ?? false) === true) {
                continue;
            }
            // The mirror: a request does not send what is `readOnly` (OpenAPI: "SHOULD NOT be sent as part
            // of the request"), so it is required of a response only.
            if (!$walk->judgesAResponse && (($constraints['properties'][$requiredProp] ?? null)['readOnly'] ?? false) === true) {
                continue;
            }
            if (!array_key_exists($requiredProp, $value) && !array_key_exists($requiredProp, $undeclaredKeysSent)) {
                $errors[] = $walk->record->violation(ValidationError::Required, DtoSchemaKeywords::memberSubject($subject, $requiredProp));
            }
        }

        return $errors;
    }

    /**
     * `patternProperties`. False once a pattern or a member's check gave up: nothing further is tried.
     *
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $patternProperties
     * @param array<string> $errors
     * @param array<string, true> $patternMatchedKeys the keys a pattern matched, added to as they are found
     */
    private function validatePatternProperties(
        DtoValidationWalk $walk,
        string $subject,
        array $value,
        array $patternProperties,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
        array &$patternMatchedKeys,
    ): bool {
        foreach ($patternProperties as $pattern => $schema) {
            // A name that reads as an integer (`7`) is an int key of the map.
            $pattern = (string)$pattern;
            if (!is_array($schema)) {
                continue;
            }
            foreach ($value as $key => $itemValue) {
                $matches = $walk->scalars->keyMatchesPattern((string)$key, $pattern);
                if ($matches === null) {
                    // Undecided is not "unmatched": the value would skip the schema the pattern
                    // guards. Refused here, and no further key is tried — each one could cost
                    // the same burn.
                    $errors[] = $walk->record->unfinished(
                        message: $walk->record->violation(ValidationError::KeyNotChecked, $subject, [(string)$key, DtoScalarKeywords::PATTERN_GAVE_UP, $pattern]),
                        engineGaveUp: true,
                    );

                    return false;
                }
                if (!$matches) {
                    continue;
                }
                $patternMatchedKeys[(string)$key] = true;
                $keyErrors = $walk->validateConstraints(
                    subject: DtoSchemaKeywords::memberSubject($subject, (string)$key),
                    value: $itemValue,
                    constraints: $schema,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                // A member that passed adds nothing and stops nothing: the common case pays one comparison.
                if ($keyErrors !== []) {
                    array_push($errors, ...$keyErrors);
                    if ($walk->record->stopsTheWalk(errors: $errors, memberErrors: $keyErrors)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * `propertyNames`. False once a key's check gave up.
     *
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $propertyNames
     * @param array<string> $errors
     */
    private function validatePropertyNames(
        DtoValidationWalk $walk,
        string $subject,
        array $value,
        array $propertyNames,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
    ): bool {
        foreach (array_keys($value) as $key) {
            $keyErrors = $walk->validateConstraints(
                // The key in quotes, a quote or a backslash in it escaped as `memberSubject()` escapes a name:
                // `key "a"b"` read as the key `a` and a stray `b"` (5.4).
                subject: sprintf('%s key "%s"', $subject, str_replace(['\\', '"'], ['\\\\', '\"'], (string)$key)),
                value: (string)$key,
                constraints: $propertyNames,
                depth: $depth + 1,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
            );
            // A member that passed adds nothing and stops nothing: the common case pays one comparison.
            if ($keyErrors !== []) {
                array_push($errors, ...$keyErrors);
                if ($walk->record->stopsTheWalk(errors: $errors, memberErrors: $keyErrors)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * `additionalProperties`, as `false` or as a schema. False once a member's check gave up.
     *
     * @param array<array-key, mixed> $value
     * @param array<string, mixed>|false $additionalProperties
     * @param list<string>|null $definedPropertyNames
     * @param array<string, true> $patternMatchedKeys
     * @param array<string> $errors
     */
    private function validateAdditionalProperties(
        DtoValidationWalk $walk,
        string $subject,
        array $value,
        array|false $additionalProperties,
        ?array $definedPropertyNames,
        array $patternMatchedKeys,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
    ): bool {
        // A key is "additional" only if it is neither a declared property nor matched by
        // any patternProperties entry (JSON Schema semantics).
        $isKnownKey = static fn(string $key): bool => array_key_exists($key, $patternMatchedKeys)
            || ($definedPropertyNames !== null && in_array($key, $definedPropertyNames, true));

        if ($additionalProperties === false) {
            // No guard on $definedPropertyNames: a schema with only patternProperties (or
            // a bare additionalProperties:false) must still reject unknown keys.
            foreach (array_keys($value) as $key) {
                if (!$isKnownKey((string)$key)) {
                    $errors[] = $walk->record->violation(ValidationError::AdditionalProperty, $subject, [(string)$key]);
                    if (count($errors) >= DtoValidationRecord::MAX_REPORTED_ERRORS) {
                        return false;
                    }
                }
            }

            return true;
        }

        foreach ($value as $key => $itemValue) {
            if ($isKnownKey((string)$key)) {
                continue;
            }
            $keyErrors = $walk->validateConstraints(
                subject: DtoSchemaKeywords::memberSubject($subject, (string)$key),
                value: $itemValue,
                constraints: $additionalProperties,
                depth: $depth + 1,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
            );
            // A member that passed adds nothing and stops nothing: the common case pays one comparison.
            if ($keyErrors !== []) {
                array_push($errors, ...$keyErrors);
                if ($walk->record->stopsTheWalk(errors: $errors, memberErrors: $keyErrors)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $dependentRequired
     * @param array<array-key, mixed> $undeclaredKeysSent
     * @return array<string>
     */
    private function dependentRequiredErrors(DtoValidationWalk $walk, string $subject, array $value, array $dependentRequired, array $undeclaredKeysSent): array
    {
        $errors = [];
        foreach ($dependentRequired as $ifProp => $deps) {
            // A name that reads as an integer (`7`) is an int key of the map.
            $ifProp = (string)$ifProp;
            if (!is_array($deps) || (!array_key_exists($ifProp, $value) && !array_key_exists($ifProp, $undeclaredKeysSent))) {
                continue;
            }
            foreach ($deps as $dep) {
                if (is_string($dep) && !array_key_exists($dep, $value) && !array_key_exists($dep, $undeclaredKeysSent)) {
                    $errors[] = $walk->record->violation(ValidationError::DependentRequired, DtoSchemaKeywords::memberSubject($subject, $dep), [$ifProp]);
                }
            }
        }

        return $errors;
    }

    /**
     * `unevaluatedProperties`, as `false` or as a schema: asked of the keys nothing else evaluated. Stops at
     * the first member whose check gave up.
     *
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $constraints
     * @param array<string> $errors
     */
    private function validateUnevaluatedProperties(
        DtoValidationWalk $walk,
        string $subject,
        array $value,
        array $constraints,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
    ): void {
        $unevaluated = $constraints['unevaluatedProperties'] ?? null;
        $evaluatedKeys = $this->evaluated->collectEvaluatedProperties($walk, $subject, $value, $constraints, $depth);
        foreach ($value as $key => $itemValue) {
            $keyStr = (string)$key;
            if (array_key_exists($keyStr, $evaluatedKeys)) {
                continue;
            }
            if ($unevaluated === false) {
                $errors[] = $walk->record->violation(ValidationError::UnevaluatedProperty, $subject, [$keyStr]);
                if (count($errors) >= DtoValidationRecord::MAX_REPORTED_ERRORS) {
                    return;
                }
            } elseif (is_array($unevaluated) && $unevaluated !== []) {
                $keyErrors = $walk->validateConstraints(
                    subject: DtoSchemaKeywords::memberSubject($subject, $keyStr),
                    value: $itemValue,
                    constraints: $unevaluated,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                // A member that passed adds nothing and stops nothing: the common case pays one comparison.
                if ($keyErrors !== []) {
                    array_push($errors, ...$keyErrors);
                    if ($walk->record->stopsTheWalk(errors: $errors, memberErrors: $keyErrors)) {
                        return;
                    }
                }
            }
        }
    }
}
