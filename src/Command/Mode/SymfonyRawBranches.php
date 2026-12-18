<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use Closure;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;

/**
 * Where a symfony class branch ("is that class", `x-php-instanceof`) meets the decoded array rather than a built
 * object, and the schema it judges that array by (`x-php-raw-object`).
 *
 * The serializer builds a class only where a property's PHP type names it. Everywhere else — a property held as
 * `array` and what lies below it, a recursive fold, a class's own `oneOf` / `anyOf` judged against its payload
 * view — the value is the decoded array, and a bare class branch refuses it.
 *
 * Derived, not listed (5.3.12): ONE walk over the constraints carries what the PHP side holds at each position
 * ({@see HeldType}), and the marker follows from that alone. The walk knows two things about a keyword — the shape
 * of its value ({@see SUBSCHEMAS}) and whether it is applied to the value itself ({@see IN_PLACE}) or to a part
 * of it — and three about values:
 *
 * - the class being written judges its own payload view, an array: its `oneOf` / `anyOf` / `allOf` / `not` / `if`
 *   meet that array, and so does every keyword that is not a property the class declares;
 * - a property of that class holds what its PHP type says;
 * - a keyword applied in place hands on what the value is, and a keyword applied to a part of it meets what the
 *   type says a part is ({@see HeldType::part()}).
 *
 * Up to 5.3.12 three walks did this, each with its own list of keywords and its own depth bound, over a list of
 * properties "held as `array`" that read the type by its first spelling only: a keyword or a depth one of them
 * lacked, a type written `array<string, mixed>`, was a class branch left bare.
 *
 * Asked by `SymfonyEmitter` alone; it asks nothing back. Made with it, see `DtoGenerator::beginRun()`.
 *
 * @internal
 */
final class SymfonyRawBranches
{
    private const string ONE = 'one';

    private const string LIST = 'list';

    private const string MAP = 'map';

    /** Every keyword whose value holds schemas, and how: one schema, a list of them, a map of names to them. */
    private const array SUBSCHEMAS = [
        'allOf' => self::LIST,
        'anyOf' => self::LIST,
        'oneOf' => self::LIST,
        'not' => self::ONE,
        'if' => self::ONE,
        'then' => self::ONE,
        'else' => self::ONE,
        'dependentSchemas' => self::MAP,
        'items' => self::ONE,
        'prefixItems' => self::LIST,
        'contains' => self::ONE,
        'unevaluatedItems' => self::ONE,
        'properties' => self::MAP,
        'patternProperties' => self::MAP,
        'additionalProperties' => self::ONE,
        'unevaluatedProperties' => self::ONE,
        'propertyNames' => self::ONE,
    ];

    /** The keywords of {@see SUBSCHEMAS} applied to the value itself; every other one is applied to a part of it. */
    private const array IN_PLACE = ['allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'dependentSchemas'];

    public function __construct(
        private readonly NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
    ) {
    }

    /**
     * A class's own constraints, every class branch that meets the decoded array pointing at the schema that
     * array is judged by.
     *
     * The class judges its payload view, an array: every keyword but its `properties` meets that array, and each
     * property holds what its PHP type says. A name the class declares no property for is never in that view.
     * Applying it twice changes nothing.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, HeldType> $heldTypes what each property holds, by OpenAPI name
     * @param Closure(string, string): (array<string, mixed>|null) $writtenOut the schema a class is written out
     *                                                                         as below a property, by property
     *                                                                         and class; null to leave it to
     *                                                                         the class's fold
     * @return array<string, mixed>
     */
    public function ofClass(array $constraints, array $heldTypes, Closure $writtenOut): array
    {
        $derived = $this->derived(node: $constraints, held: HeldType::decoded(), writtenOut: null, withoutKeyword: 'properties');
        if (!is_array($constraints['properties'] ?? null)) {
            return $derived;
        }
        $properties = [];
        foreach ($constraints['properties'] as $name => $property) {
            $name = (string)$name;
            $properties[$name] = is_array($property)
                ? $this->derived(
                    node: $property,
                    held: $heldTypes[$name] ?? HeldType::built(),
                    writtenOut: static fn(string $class): ?array => $writtenOut($name, $class),
                )
                : $property;
        }
        $derived['properties'] = $properties;

        return $derived;
    }

    /**
     * Constraints that only ever meet the decoded value — a recursive fold, a class-level union judged against
     * the class's payload view — every class branch pointing at its class's fold.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function ofDecoded(array $constraints): array
    {
        return $this->derived(node: $constraints, held: HeldType::decoded(), writtenOut: null);
    }

    /**
     * The recursive folds the constraints reach, each class branch in them pointing at its class's fold — nothing
     * is built of a fold's value — and the folds those reach in turn.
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
                $folds[$className] = $this->ofDecoded($fold);
                $reached = [...$reached, ...$this->constraints->recursiveFoldsReachedFrom($folds[$className])];
            }
            $pending = array_diff_key($reached, $folds);
        }
        ksort($folds);

        return $folds;
    }

    /**
     * The one walk: the node judged for what is held here, then every subschema for what is held there.
     *
     * @param array<mixed> $node
     * @param (Closure(string): (array<string, mixed>|null))|null $writtenOut
     * @return array<mixed>
     */
    private function derived(array $node, HeldType $held, ?Closure $writtenOut, ?string $withoutKeyword = null): array
    {
        $node = $this->classBranchJudged(branch: $node, held: $held, writtenOut: $writtenOut);
        // The schema a decoded value is judged by meets nothing else, whatever stands around the branch.
        if (is_array($node['x-php-raw-object'] ?? null)) {
            $node['x-php-raw-object'] = $this->derived(node: $node['x-php-raw-object'], held: HeldType::decoded(), writtenOut: null);
        }
        foreach (self::SUBSCHEMAS as $keyword => $shape) {
            if ($keyword === $withoutKeyword || !is_array($node[$keyword] ?? null)) {
                continue;
            }
            $heldThere = in_array($keyword, self::IN_PLACE, true) ? $held : $held->part();
            if ($shape === self::ONE) {
                // A list here is no schema (`items` of 3.0 as a tuple): nothing to judge.
                if (!array_is_list($node[$keyword])) {
                    $node[$keyword] = $this->derived(node: $node[$keyword], held: $heldThere, writtenOut: $writtenOut);
                }

                continue;
            }
            foreach ($node[$keyword] as $key => $subschema) {
                if (is_array($subschema)) {
                    $node[$keyword][$key] = $this->derived(node: $subschema, held: $heldThere, writtenOut: $writtenOut);
                }
            }
        }

        return $node;
    }

    /**
     * A class branch with the schema its decoded value is judged by, where one may arrive.
     *
     * The class written out for the property it stands in wins; a branch pointing somewhere keeps it otherwise,
     * and any other points at its class's fold — the class read as a root nothing materializes, written once
     * (`OPENAPI_RECURSIVE_SCHEMAS`) however many branches name it.
     *
     * A class that reaches itself points at its fold where values are built as well: the fold is how such a
     * class is judged at all, never the class written out (5.3.8).
     *
     * @param array<mixed> $branch
     * @param (Closure(string): (array<string, mixed>|null))|null $writtenOut
     * @return array<mixed>
     */
    private function classBranchJudged(array $branch, HeldType $held, ?Closure $writtenOut): array
    {
        $branchClass = is_string($branch['x-php-instanceof'] ?? null) ? PhpEmission::shortClassName($branch['x-php-instanceof']) : null;
        if ($branchClass === null) {
            return $branch;
        }
        $decoded = $held->mayBeDecoded();
        $schema = $decoded && $writtenOut !== null ? $writtenOut($branchClass) : null;
        if ($schema !== null) {
            $branch['x-php-raw-object'] = $schema;

            return $branch;
        }
        if (array_key_exists('x-php-raw-object', $branch)) {
            return $branch;
        }
        if (!$decoded && !$this->nested->refReachesItself('#/components/schemas/' . $branchClass)) {
            return $branch;
        }
        $marker = $this->constraints->recursiveFoldMarker($branchClass);
        if ($marker !== []) {
            $branch['x-php-raw-object'] = $marker;
        }

        return $branch;
    }
}
