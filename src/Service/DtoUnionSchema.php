<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use ReflectionMethod;
use RuntimeException;
use stdClass;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function class_exists;
use function count;
use function implode;
use function in_array;
use function is_a;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function method_exists;
use function str_ends_with;

/**
 * What a union's schema says before a value is tried against it: its members, the `oneOf` groups nested in
 * an `anyOf`, whether exactly one member may match, the member a discriminator's tag names — at any depth —
 * and the `required` names a class branch lists without declaring them. Reads constraints and classes only;
 * trying the members is {@see DtoUnionTrial}'s.
 *
 * @internal
 */
final class DtoUnionSchema
{
    public function __construct(
        private readonly DtoClassMetadata $metadata,
        private readonly DtoScalarCasting $scalars,
    ) {
    }

    /**
     * The constraints a union interface names its members in (`OPENAPI_UNION_CONSTRAINTS`), for a value
     * typed by it with no owner to read them from — the body, or an item of a body that is a list.
     * Empty for any other type.
     *
     * @return array<array-key, mixed>
     */
    public function unionInterfaceConstraintsOf(string $type): array
    {
        if (!interface_exists($type) || !defined($type . '::OPENAPI_UNION_CONSTRAINTS')) {
            return [];
        }
        $constraints = constant($type . '::OPENAPI_UNION_CONSTRAINTS');

        return is_array($constraints) ? $constraints : [];
    }

    /**
     * The first name the union branch "is `$typeName`" lists in `required` — the names the generator
     * keeps beside the marker because the class does not declare them — that the raw value lacks.
     *
     * @param array<array-key, mixed> $unionConstraints
     */
    public function missingUndeclaredRequiredName(string $typeName, array $unionConstraints, mixed $rawValue, int $depth = 0): ?string
    {
        $fields = $rawValue instanceof stdClass ? get_object_vars($rawValue) : $rawValue;
        if (!is_array($fields)) {
            return null;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($unionConstraints[$keyword] ?? null) ? $unionConstraints[$keyword] : [] as $branch) {
                $branchClass = is_array($branch) ? ($branch['x-php-instanceof'] ?? null) : null;
                // The member may stand in a union nested in this one (`unionMembersFromConstraints()`).
                if (is_array($branch) && $branchClass === null && $depth < DtoClassMetadata::MAX_UNION_BRANCH_DEPTH) {
                    $nestedName = $this->missingUndeclaredRequiredName(
                        typeName: $typeName,
                        unionConstraints: $branch,
                        rawValue: $rawValue,
                        depth: $depth + 1,
                    );
                    if ($nestedName !== null) {
                        return $nestedName;
                    }
                }
                if (!is_string($branchClass) || ltrim($branchClass, '\\') !== ltrim($typeName, '\\')) {
                    continue;
                }
                foreach (is_array($branch['required'] ?? null) ? $branch['required'] : [] as $name) {
                    if (is_string($name) && !array_key_exists($name, $fields)) {
                        return $name;
                    }
                }
            }
        }

        return null;
    }

    /**
     * The `oneOf` branch a union member came from: the branch whose `x-php-union-members` — the classes
     * the generator wrote for an `anyOf` nested there — names it, or the member itself.
     *
     * @param array<array-key, mixed> $unionConstraints
     */
    public function oneOfBranchOfMember(string $typeName, array $unionConstraints): string
    {
        $member = ltrim($typeName, '\\');
        foreach (is_array($unionConstraints['oneOf'] ?? null) ? $unionConstraints['oneOf'] : [] as $index => $branch) {
            $members = is_array($branch) ? ($branch['x-php-union-members'] ?? null) : null;
            if (is_array($members) && in_array($member, $members, true)) {
                return '#' . $index;
            }
        }

        return $member;
    }

    /**
     * The branch of a union that spells a union INTERFACE member out as its member classes — what
     * `unionMembersFromConstraints()` builds the payload from — or nothing for any other member.
     *
     * The generator writes a `$ref` to a union component beside other branches as that component's
     * `oneOf` / `anyOf` of "is that class" (`oneOf: [{anyOf: [Circle, Square]}, {type: string}]`).
     * Without its branch the interface named no member, and every object was "Unsupported type".
     *
     * @param array<array-key, mixed> $unionConstraints
     * @return array<array-key, mixed>
     */
    public function unionInterfaceBranch(string $typeName, array $unionConstraints): array
    {
        if (!interface_exists($typeName)) {
            return [];
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($unionConstraints[$keyword] ?? null) ? $unionConstraints[$keyword] : [] as $branch) {
                if (is_array($branch) && $this->unionMembersFromConstraints(typeName: $typeName, constraints: $branch) !== null) {
                    return $branch;
                }
            }
        }

        return [];
    }

    /**
     * Whether a union property's constraints are a `oneOf` with no `discriminator` to pick the member:
     * the payload must then match exactly one class member, not merely the first. Where a discriminator
     * is declared, its tag chooses — the validator checks the built member against it — and members that
     * overlap apart from the tag are the norm, not a second match. A `oneOf` wrapped in an `anyOf` beside
     * nothing but `{type: null}` is that `oneOf` (`nullWrappedOneOf()`).
     */
    public function unionMustMatchExactlyOne(mixed $constraints): bool
    {
        $constraints = $this->nullWrappedOneOf($constraints);

        return is_array($constraints)
            && is_array($constraints['oneOf'] ?? null)
            && !array_key_exists('x-discriminator-map', $constraints)
            && !array_key_exists('x-discriminator-property', $constraints);
    }

    /**
     * The classes of each `oneOf` branch of an `anyOf` (`x-php-one-of-members`, written by the generator):
     * a value two classes of one group accept fails that branch.
     *
     * @param array<array-key, mixed> $unionConstraints
     * @return list<list<string>>
     */
    public function nestedOneOfGroups(array $unionConstraints): array
    {
        $groups = [];
        foreach (is_array($unionConstraints['anyOf'] ?? null) ? $unionConstraints['anyOf'] : [] as $branch) {
            $members = is_array($branch) ? ($branch['x-php-one-of-members'] ?? null) : null;
            if (is_array($members) && count($members) > 1) {
                $groups[] = array_values(array_map(static fn(mixed $member): string => ltrim((string)$member, '\\'), $members));
            }
        }

        return $groups;
    }

    /**
     * @param list<list<string>> $groups
     */
    public function nestedOneOfGroupOf(string $typeName, array $groups): ?int
    {
        foreach ($groups as $index => $members) {
            if (in_array(ltrim($typeName, '\\'), $members, true)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The `oneOf` an `anyOf` wraps beside nothing but `{type: null}` — `anyOf: [{oneOf: [{…}, $ref
     * Mauve]}, {type: null}]`, the 3.1 "X or null" of an inline union — or the constraints unchanged. The
     * null adds no member, so the classes are the `oneOf`'s, and a payload two of them accept is refused:
     * read as an `anyOf`, the first class built ended the loop and the second was never tried. The
     * normalizer writes the pair as the `oneOf` with `nullable` beside it, keywords such as `minProperties`
     * beside it included; the wrapper still reaches here where the `oneOf` carries a `not` or a conditional
     * (a 3.0 `nullable` would let them judge null) or a member may be null.
     */
    public function nullWrappedOneOf(mixed $constraints): mixed
    {
        if (!is_array($constraints) || array_key_exists('oneOf', $constraints) || !is_array($constraints['anyOf'] ?? null)) {
            return $constraints;
        }
        $wrapped = null;
        foreach ($constraints['anyOf'] as $branch) {
            if (is_array($branch) && count($branch) === 1 && in_array($branch['type'] ?? null, ['null', ['null']], true)) {
                continue;
            }
            if ($wrapped !== null || !is_array($branch) || !is_array($branch['oneOf'] ?? null)) {
                return $constraints;
            }
            $wrapped = $branch;
        }

        return $wrapped ?? $constraints;
    }

    /**
     * Whether a union member is built from an object payload — a generated class, or a union interface
     * nested in this one — and so counts toward a `oneOf`'s single match.
     */
    public function isObjectUnionMember(string $typeName): bool
    {
        return $this->metadata->resolveTypeKind($typeName) === 'dto' || interface_exists($typeName);
    }

    /**
     * The member classes a property or item typed with a generated union INTERFACE is built from, whether
     * exactly one may accept the payload, and the union level that names them — read from the owner's
     * `getConstraints()`, where the generator spells such a union as `oneOf` / `anyOf` branches "is that
     * class". Null for any other type, or when the constraints name no member of it.
     *
     * The branches may sit one level down: `{allOf: [$ref Shape]}` is spelled `allOf: [{anyOf: [is
     * Circle, is Square]}]`, and `{oneOf: [$ref Shape, {type: null}]}` keeps the members in the inner
     * `anyOf` of its first branch. Read only at the top, those named no member, and every object was
     * "Unsupported type". `exactlyOne` and the returned constraints belong to the level that holds the
     * members — the null beside them is no member to count.
     *
     * @param array<array-key, mixed> $constraints
     * @return array{members: list<string>, exactlyOne: bool, constraints: array<array-key, mixed>}|null
     */
    public function unionMembersFromConstraints(string $typeName, array $constraints, int $depth = 0): ?array
    {
        if (!interface_exists($typeName)) {
            return null;
        }
        $keyword = is_array($constraints['oneOf'] ?? null) ? 'oneOf' : 'anyOf';
        $branches = is_array($constraints[$keyword] ?? null) ? $constraints[$keyword] : [];
        $members = [];
        foreach ($branches as $index => $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $member = $branch['x-php-instanceof'] ?? null;
            if (is_string($member)) {
                if (is_subclass_of($member, $typeName)) {
                    $members[] = $member;
                }

                continue;
            }
            // A branch that is itself a union — `oneOf: [{anyOf: [is Amber, is Teal]}, is Scarlet]` —
            // holds members too. Read only where no direct member stood beside it, Amber and Teal were
            // never tried once Scarlet was found: a payload only they accept was refused, and one Scarlet
            // accepted as well was built as Scarlet, the rest dropped. Its members count as ONE branch
            // when it is an `anyOf` (the `x-php-union-members` the generator writes for the same union
            // on a property); a nested `oneOf` keeps them apart, two of them matching being a refusal.
            $nested = $depth < DtoClassMetadata::MAX_UNION_BRANCH_DEPTH
                ? $this->unionMembersFromConstraints(typeName: $typeName, constraints: $branch, depth: $depth + 1)
                : null;
            if ($nested === null) {
                continue;
            }
            $members = [...$members, ...$nested['members']];
            if (!$nested['exactlyOne'] && count($nested['members']) > 1 && !array_key_exists('x-php-union-members', $branch)) {
                $constraints[$keyword][$index]['x-php-union-members'] = array_map(
                    callback: static fn(string $nestedMember): string => ltrim($nestedMember, '\\'),
                    array: $nested['members'],
                );
            }
        }
        if ($members !== []) {
            return ['members' => $members, 'exactlyOne' => $this->unionMustMatchExactlyOne($constraints), 'constraints' => $constraints];
        }
        if ($depth >= DtoClassMetadata::MAX_UNION_BRANCH_DEPTH) {
            return null;
        }
        foreach (is_array($constraints['allOf'] ?? null) ? $constraints['allOf'] : [] as $branch) {
            $nested = is_array($branch) ? $this->unionMembersFromConstraints(typeName: $typeName, constraints: $branch, depth: $depth + 1) : null;
            if ($nested !== null) {
                return $nested;
            }
        }

        return null;
    }

    /**
     * The constraints of a container's members: its `items`, or its `additionalProperties` schema.
     *
     * @param array<array-key, mixed> $constraints
     * @return array<array-key, mixed>
     */
    public static function containerItemConstraints(array $constraints): array
    {
        foreach (['items', 'additionalProperties'] as $keyword) {
            if (is_array($constraints[$keyword] ?? null)) {
                return $constraints[$keyword];
            }
        }

        return [];
    }

    /**
     * The member an inline `discriminator` names, as the only type to build — or every type, when the
     * union has no discriminator or the tag names none of them.
     *
     * Tried in declaration order instead, members that overlap (each requires only the tag, and takes
     * the other's keys as extra ones) were all built as the FIRST: `{"kind": "square", "side": 2}`
     * became a `Circle`, and the validator refused it as not the class its tag names. The map holds
     * class names as the generator wrote them, relative to the DTO's own namespace.
     *
     * @param array<int, string> $typeNames
     * @return array<int, string>
     */
    public function discriminatedUnionMember(array $typeNames, mixed $value, mixed $constraints): array
    {
        if (!is_array($constraints)) {
            return $typeNames;
        }
        $routed = self::memberTheTagNames(typeNames: $typeNames, value: $value, level: $constraints);
        if ($routed !== null) {
            return [$routed];
        }

        return $this->withNestedDiscriminatorsRouted(typeNames: $typeNames, value: $value, constraints: $constraints, depth: 0);
    }

    /**
     * A discriminated union one branch down — `oneOf: [{type: string}, {oneOf: [$ref Ochre, $ref Teal],
     * discriminator: …}]` — routes the same way among ITS members only: the tag picks one of them, and
     * the others of that branch are not tried, while the members beside the branch still are. Read only
     * at the top, the overlapping members of the branch both accepted a tagged object, and the outer
     * `oneOf` refused it as two matches although the discriminated branch is one.
     *
     * @param array<int, string> $typeNames
     * @param array<array-key, mixed> $constraints
     * @return array<int, string>
     */
    private function withNestedDiscriminatorsRouted(array $typeNames, mixed $value, array $constraints, int $depth): array
    {
        if ($depth >= DtoClassMetadata::MAX_UNION_BRANCH_DEPTH) {
            return $typeNames;
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            foreach (is_array($constraints[$keyword] ?? null) ? $constraints[$keyword] : [] as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                $routed = self::memberTheTagNames(typeNames: $typeNames, value: $value, level: $branch);
                if ($routed === null) {
                    $typeNames = $this->withNestedDiscriminatorsRouted(typeNames: $typeNames, value: $value, constraints: $branch, depth: $depth + 1);

                    continue;
                }
                $others = array_values(array_filter(
                    array: self::memberClassesOf(constraints: $branch, depth: 0),
                    callback: static fn(string $member): bool => $member !== ltrim($routed, '\\'),
                ));
                $typeNames = array_values(array_filter(
                    array: $typeNames,
                    callback: static fn(string $typeName): bool => !in_array(ltrim($typeName, '\\'), $others, true),
                ));
            }
        }

        return $typeNames;
    }

    /**
     * The type among `$typeNames` the discriminator declared on this level names for the value's tag,
     * or null when the level declares none, the value carries no tag, or the tag names no such type.
     *
     * @param array<int, string> $typeNames
     * @param array<array-key, mixed> $level
     */
    private static function memberTheTagNames(array $typeNames, mixed $value, array $level): ?string
    {
        $map = $level['x-discriminator-map'] ?? null;
        $property = $level['x-discriminator-property'] ?? null;
        if (!is_array($map) || !is_string($property)) {
            return null;
        }
        $fields = $value instanceof stdClass ? get_object_vars($value) : $value;
        $tag = is_array($fields) ? ($fields[$property] ?? null) : null;
        $mapped = is_string($tag) || is_int($tag) ? ($map[$tag] ?? null) : null;
        if (!is_string($mapped) || $mapped === '') {
            return null;
        }
        foreach ($typeNames as $typeName) {
            if (str_ends_with('\\' . $typeName, '\\' . ltrim($mapped, '\\'))) {
                return $typeName;
            }
        }

        return null;
    }

    /**
     * Every class a union level names as "is that class", nested unions included, without a leading
     * backslash.
     *
     * @param array<array-key, mixed> $constraints
     * @return list<string>
     */
    private static function memberClassesOf(array $constraints, int $depth): array
    {
        $member = $constraints['x-php-instanceof'] ?? null;
        if (is_string($member)) {
            return [ltrim($member, '\\')];
        }
        if ($depth >= DtoClassMetadata::MAX_UNION_BRANCH_DEPTH) {
            return [];
        }
        $members = [];
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($constraints[$keyword] ?? null) ? $constraints[$keyword] : [] as $branch) {
                if (is_array($branch)) {
                    $members = [...$members, ...self::memberClassesOf(constraints: $branch, depth: $depth + 1)];
                }
            }
        }

        return $members;
    }

    /**
     * Whether a union lists a scalar member a text value can be read as — `int`, `float`, `bool`.
     *
     * @param array<int, string> $typeNames
     */
    public function unionReadsTextAsScalar(array $typeNames): bool
    {
        return array_intersect(array_map(static fn(string $name): string => ltrim($name, '\\'), $typeNames), ['int', 'float', 'bool']) !== [];
    }

    /**
     * The class the discriminator of `$baseClass` maps the value to.
     *
     * A list item may be a member that does not extend the base: one that two discriminated unions
     * share extends neither, since a class has one parent, and nothing in PHP types a list item. The
     * mapping names it as a member of the union, so it is the class to build (`$mustExtendBase:
     * false`); a property typed with the base can hold only a subclass, and keeps the requirement.
     *
     * @param array<array-key, mixed> $value
     */
    public function resolveDiscriminatorTargetClass(string $baseClass, array $value, string $paramPath, bool $mustExtendBase = true): ?string
    {
        if (!class_exists($baseClass)) {
            return null;
        }

        /** @var class-string $baseClass */
        if (
            !method_exists($baseClass, 'getDiscriminatorPropertyName') || !method_exists(
                object_or_class: $baseClass,
                method: 'getDiscriminatorMapping',
            )
        ) {
            return null;
        }

        // A class that inherits the discriminator — a union MEMBER, an `allOf` child — only narrows to
        // its OWN subclasses. A property typed with the member, `cat: $ref Cat`, refused every `kind`
        // but the mapped ones, and a mapped `dog` with "Dog must extend or implement Cat"; yet a mapped
        // `lion` below Cat must still become a Lion, or its own fields are dropped.
        $inherited = (new ReflectionMethod($baseClass, 'getDiscriminatorMapping'))->getDeclaringClass()->getName() !== ltrim($baseClass, '\\');

        $discriminatorProperty = $baseClass::getDiscriminatorPropertyName();
        $mapping = $baseClass::getDiscriminatorMapping();
        if ($inherited) {
            $inheritedKey = is_string($discriminatorProperty) ? $value[$discriminatorProperty] ?? null : null;
            $inheritedTarget = is_array($mapping) && (is_string($inheritedKey) || is_int($inheritedKey))
                ? $mapping[(string)$inheritedKey] ?? null
                : null;

            return is_string($inheritedTarget) && class_exists($inheritedTarget) && is_a($inheritedTarget, $baseClass, true)
                ? $inheritedTarget
                : null;
        }

        if (
            !is_string($discriminatorProperty) || $discriminatorProperty === '' || !is_array(
                value: $mapping,
            ) || $mapping === []
        ) {
            throw new RuntimeException(
                message: "DTO {$baseClass} has invalid discriminator metadata.",
            );
        }

        $fullDiscriminatorPath = $paramPath . '.' . $discriminatorProperty;

        if (!array_key_exists($discriminatorProperty, $value)) {
            throw new RuntimeException(
                message: $this->scalars->finalizeParamMessage("param \"{$fullDiscriminatorPath}\" wasn't provided"),
            );
        }

        $discriminatorValue = $value[$discriminatorProperty];
        if (!is_string($discriminatorValue) && !is_int($discriminatorValue)) {
            throw new RuntimeException(
                message: $this->scalars->finalizeParamMessage(
                    message: "param \"{$fullDiscriminatorPath}\" expects a string or int discriminator value, "
                    . "got {$this->scalars->getTypeString($discriminatorValue)}",
                ),
            );
        }

        $discriminatorKey = (string)$discriminatorValue;
        if (!array_key_exists($discriminatorKey, $mapping)) {
            $allowedKeys = implode(', ', array_keys($mapping));
            throw new RuntimeException(
                message: DtoServiceSupport::finalizeMessage(
                    message: "param \"{$fullDiscriminatorPath}\" has invalid discriminator value \"{$discriminatorKey}\". Allowed: {$allowedKeys}",
                    subject: 'param "',
                ),
            );
        }

        $targetClass = $mapping[$discriminatorKey];
        if (!is_string($targetClass) || !class_exists($targetClass)) {
            throw new RuntimeException(
                message: "Discriminator mapping for \"{$fullDiscriminatorPath}\" points to unknown class \"{$targetClass}\".",
            );
        }

        // A target the base extends itself — `allOf: [$ref Cat, {anyOf: […], discriminator: {mapping: {c: Cat}}}]` —
        // is no member below the base: the value the tag names is the base, which holds the target whole (5.4.0).
        if ($mustExtendBase && is_a($baseClass, $targetClass, true)) {
            return $baseClass;
        }
        if ($mustExtendBase && !is_a($targetClass, $baseClass, true)) {
            throw new RuntimeException(
                message: "Discriminator mapping class {$targetClass} must extend or implement {$baseClass}.",
            );
        }

        return $targetClass;
    }
}
