<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;

/**
 * Where a symfony class branch ("is that class", `x-php-instanceof`) meets the decoded array rather than a built
 * object, and the schema it judges that array by (`x-php-raw-object`).
 *
 * The serializer builds a class only where a property's PHP type names it. Everywhere else — a property held as
 * `array` and what lies below it, a recursive fold re-entered below a raw container, a class's own `oneOf` /
 * `anyOf` judged against its payload view — the value is the decoded array, and a bare class branch refuses it.
 * Every place that attaches the schema for such a branch lives here, so the rule is read and changed in one class.
 *
 * Asked by `SymfonyEmitter` alone; it asks nothing back. Made with it, see `DtoGenerator::beginRun()`.
 *
 * @internal
 */
final class SymfonyRawBranches
{
    public function __construct(
        private readonly NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
    ) {
    }

    /**
     * The constraints with every class branch that meets the decoded array pointing at the schema that array is
     * judged by (`x-php-raw-object`) — the one rule for where that is, read off `RawReach`:
     *
     * - the class's own `oneOf` / `anyOf` / `allOf` chain (`OwnView`): every class, see
     *   `symfonyWithOwnClassBranchesWrittenOut()`;
     * - below a property held beside `array` (`OwnView`, `$rawHeld`): the class written out, see
     *   `SymfonySchemaDecisions::symfonyRawObjectSchemasOfHeldClasses()`;
     * - everywhere a value is built (`Built`): a class that reaches itself;
     * - everywhere, where nothing is built (`RawView`): every class — see `symfonyEveryClassBranchWrittenOut()`.
     *
     * A schema written out for a held property wins over a fold marker; a branch already pointing somewhere keeps
     * it otherwise. Applying it twice changes nothing.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, array<string, array<string, mixed>>> $rawHeld property => class => its schema for the array
     * @return array<string, mixed>
     */
    public function attached(array $constraints, RawReach $reach, array $rawHeld = []): array
    {
        if ($reach === RawReach::OwnView) {
            $constraints = $this->symfonyWithRawObjectSchemasAttached(constraints: $constraints, rawObjectSchemas: $rawHeld);
            $constraints = $this->symfonyWithOwnClassBranchesWrittenOut(constraints: $constraints);
        }

        return $this->symfonyEveryClassBranchWrittenOut($constraints, 0, cyclicOnly: $reach !== RawReach::RawView);
    }

    /**
     * The class's own `oneOf` / `anyOf` branches that name a class, written out (`x-php-raw-object`).
     *
     * The class judges its own payload view, an array, and "is that class" never matches an array: a
     * class merged from `allOf: [{anyOf: [...]}, {oneOf: [{$ref: Probe}]}]` refused every payload as
     * matching no `oneOf` branch, valid ones included (5.3.8). The value is that class's fields, so it is
     * judged against the class written out, as a raw object a property holds is.
     *
     * Asked again after the steps that put the document's branches back
     * (`DtoParts::withUnevaluatedPropertiesEvaluated()`): those came back as bare "is that class", and a class
     * merged from `allOf: [{oneOf: [$ref Pebble]}, {anyOf: [$ref Hoop, …]}]` refused every payload as matching
     * no `oneOf` branch (5.3.9).
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function symfonyWithOwnClassBranchesWrittenOut(array $constraints, int $depth = 0): array
    {
        if ($depth >= 8) {
            return $constraints;
        }
        $written = $constraints;
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            if (!is_array($constraints[$keyword] ?? null)) {
                continue;
            }
            $branches = [];
            foreach ($constraints[$keyword] as $index => $branch) {
                if (!is_array($branch)) {
                    $branches[$index] = $branch;

                    continue;
                }
                $branches[$index] = $this->symfonyWithOwnClassBranchesWrittenOut(
                    constraints: $this->symfonyClassBranchFolded($branch),
                    depth: $depth + 1,
                );
            }
            $written[$keyword] = $branches;
        }

        return $written;
    }

    /**
     * The extracted class constraints with each property's "is that class" union branch carrying the
     * class written out, see `SymfonySchemaDecisions::symfonyRawObjectSchemasOfHeldClasses()`.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, array<string, array<string, mixed>>> $rawObjectSchemas
     * @return array<string, mixed>
     */
    private function symfonyWithRawObjectSchemasAttached(array $constraints, array $rawObjectSchemas): array
    {
        if ($rawObjectSchemas === [] || !is_array($constraints['properties'] ?? null)) {
            return $constraints;
        }
        $properties = [];
        foreach ($constraints['properties'] as $name => $propertyConstraints) {
            $schemas = $rawObjectSchemas[(string)$name] ?? [];
            $properties[$name] = is_array($propertyConstraints) && $schemas !== []
                ? $this->symfonyClassBranchesWithRawObjectSchema(schema: $propertyConstraints, rawObjectSchemas: $schemas)
                : $propertyConstraints;
        }

        return ['properties' => $properties] + $constraints;
    }

    /**
     * @param array<mixed> $schema
     * @param array<string, array<string, mixed>> $rawObjectSchemas
     * @return array<mixed>
     */
    private function symfonyClassBranchesWithRawObjectSchema(array $schema, array $rawObjectSchemas, int $depth = 0): array
    {
        if ($depth >= 8) {
            return $schema;
        }
        $branchClass = is_string($schema['x-php-instanceof'] ?? null) ? PhpEmission::shortClassName($schema['x-php-instanceof']) : null;
        if (is_string($branchClass) && array_key_exists($branchClass, $rawObjectSchemas)) {
            $schema['x-php-raw-object'] = $rawObjectSchemas[$branchClass];
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $index => $branch) {
                if (is_array($branch)) {
                    $schema[$keyword][$index] = $this->symfonyClassBranchesWithRawObjectSchema(
                        schema: $branch,
                        rawObjectSchemas: $rawObjectSchemas,
                        depth: $depth + 1,
                    );
                }
            }
        }
        // Below a raw value its items and properties are raw too; a hydrated object is still judged by
        // its class, so the written-out schema only ever meets a decoded array.
        foreach (['items', 'additionalProperties'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) && !array_is_list($schema[$keyword])) {
                $schema[$keyword] = $this->symfonyClassBranchesWithRawObjectSchema(
                    schema: $schema[$keyword],
                    rawObjectSchemas: $rawObjectSchemas,
                    depth: $depth + 1,
                );
            }
        }
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $child) {
            if (is_array($child)) {
                $schema['properties'][$name] = $this->symfonyClassBranchesWithRawObjectSchema(
                    schema: $child,
                    rawObjectSchemas: $rawObjectSchemas,
                    depth: $depth + 1,
                );
            }
        }

        return $schema;
    }

    /**
     * The recursive folds the constraints reach, each class branch in them written out for the raw value a
     * cycle below a raw container meets (`RawReach::RawView`),
     * and the folds those written-out classes reach in turn.
     *
     * @param array<string, mixed> $validationConstraints
     * @return array<string, array<string, mixed>>
     */
    public function foldsReachedFrom(array $validationConstraints): array
    {
        $folds = [];
        $pending = $this->constraints->recursiveFoldsReachedFrom($validationConstraints);
        while ($pending !== []) {
            $reached = [];
            foreach ($pending as $className => $fold) {
                $folds[$className] = $this->attached(constraints: $fold, reach: RawReach::RawView);
                $reached = [...$reached, ...$this->constraints->recursiveFoldsReachedFrom($folds[$className])];
            }
            $pending = array_diff_key($reached, $folds);
        }
        ksort($folds);

        return $folds;
    }

    /**
     * A class branch of a fold pointing at that class's own fold for the decoded array: the class read as a
     * root nothing materializes. Written out in place instead, each class held the next written out, and one
     * schema came to tens of megabytes; through the folds every class is written once.
     *
     * @param array<mixed> $branch
     * @return array<mixed>
     */
    private function symfonyClassBranchFolded(array $branch, bool $cyclicOnly = false): array
    {
        $branchClass = is_string($branch['x-php-instanceof'] ?? null) ? PhpEmission::shortClassName($branch['x-php-instanceof']) : null;
        if ($branchClass === null || array_key_exists('x-php-raw-object', $branch)) {
            return $branch;
        }
        if ($cyclicOnly && !$this->nested->refReachesItself('#/components/schemas/' . $branchClass)) {
            return $branch;
        }
        $marker = $this->constraints->recursiveFoldMarker($branchClass);
        if ($marker !== []) {
            $branch['x-php-raw-object'] = $marker;
        }

        return $branch;
    }

    /**
     * Every class branch of the tree pointing at its class's fold for the decoded array, or only a class that
     * reaches itself (`$cyclicOnly`, where values are built).
     *
     * Where nothing is built — a fold re-entered below a raw container — "is that class" met the decoded array and
     * refused it: `{"f": [{"z": {"f": [{"y": "s"}]}}]}` was refused for an item whose `z` names the class around
     * the list (5.3.8). Where values are built, a class that reaches itself is folded, not written out, and below a
     * raw container its branch met the decoded array as well: `items: {oneOf: [$ref Two, $ref Self]}` refused
     * `{"x": "one"}`, which only the class matches (5.3.8).
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function symfonyEveryClassBranchWrittenOut(array $schema, int $depth, bool $cyclicOnly = false): array
    {
        if ($depth >= 24) {
            return $schema;
        }
        $schema = $this->symfonyClassBranchFolded($schema, $cyclicOnly);
        foreach (['oneOf', 'anyOf', 'allOf', 'prefixItems'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $index => $branch) {
                if (is_array($branch)) {
                    $schema[$keyword][$index] = $this->symfonyEveryClassBranchWrittenOut($branch, $depth + 1, $cyclicOnly);
                }
            }
        }
        foreach (['not', 'if', 'then', 'else', 'items', 'additionalProperties', 'contains'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) && !array_is_list($schema[$keyword])) {
                $schema[$keyword] = $this->symfonyEveryClassBranchWrittenOut($schema[$keyword], $depth + 1, $cyclicOnly);
            }
        }
        foreach (['properties', 'patternProperties', 'dependentSchemas'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $name => $child) {
                if (is_array($child)) {
                    $schema[$keyword][$name] = $this->symfonyEveryClassBranchWrittenOut($child, $depth + 1, $cyclicOnly);
                }
            }
        }

        return $schema;
    }
}
