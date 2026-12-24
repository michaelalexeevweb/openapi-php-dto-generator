<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use BackedEnum;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use stdClass;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_push;
use function array_unique;
use function array_values;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function sprintf;
use function str_ends_with;
use function strrpos;
use function substr;

/**
 * The keywords that apply other subschemas to the same value: `allOf`, `oneOf`, `anyOf` and the discriminator,
 * `enum` and `const`, `not` and `if`/`then`/`else` — and the union branch that names a generated class, judged
 * against a raw object by that class's own rules. Stateless: the walk it recurses through is handed in.
 *
 * @internal
 */
final class DtoCompositionKeywords
{
    /**
     * The composition keywords, in the order their messages are reported: `allOf`, `oneOf`, `anyOf`, the
     * discriminator, `enum`, `const`, then `not` and `if`/`then`/`else`.
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    public function validateComposition(
        DtoValidationWalk $walk,
        string $subject,
        mixed $value,
        array $constraints,
        int $depth,
        bool $nullAdmitted,
        bool $propertyRulesOwnedByDto,
    ): array {
        $errors = [];

        // allOf: every branch must pass; errors from all failing branches are collected.
        if (array_key_exists('allOf', $constraints) && is_array($constraints['allOf'])) {
            foreach ($constraints['allOf'] as $branch) {
                if (!is_array($branch) || ($nullAdmitted && $this->checksOnlyClasses($branch))) {
                    continue;
                }
                array_push($errors, ...$walk->validateConstraints($subject, $value, $branch, $depth + 1, propertyRulesOwnedByDto: $propertyRulesOwnedByDto));
            }
        }

        if (
            array_key_exists('oneOf', $constraints)
            && is_array($constraints['oneOf'])
            && !($nullAdmitted && $this->checksOnlyClasses(['oneOf' => $constraints['oneOf']]))
        ) {
            $errors = [...$errors, ...$walk->validateUnionBranches(
                subject: $subject,
                value: $value,
                branches: $constraints['oneOf'],
                isOneOf: true,
                depth: $depth,
            )];
        }

        if (
            array_key_exists('anyOf', $constraints)
            && is_array($constraints['anyOf'])
            && !($nullAdmitted && $this->checksOnlyClasses(['anyOf' => $constraints['anyOf']]))
        ) {
            $errors = [...$errors, ...$walk->validateUnionBranches(
                subject: $subject,
                value: $value,
                branches: $constraints['anyOf'],
                isOneOf: false,
                depth: $depth,
            )];
        }

        // The discriminator picks the variant: a value built as one member while its tag names
        // another — or names none — matched a branch all the same, and passed.
        $discriminatorMap = $constraints['x-discriminator-map'] ?? null;
        $discriminatorProperty = $constraints['x-discriminator-property'] ?? null;
        if (is_array($discriminatorMap) && is_string($discriminatorProperty) && $value instanceof GeneratedDtoInterface) {
            array_push($errors, ...$this->validateDiscriminatorChoice(
                walk: $walk,
                subject: $subject,
                value: $value,
                propertyName: $discriminatorProperty,
                map: $discriminatorMap,
            ));
        }

        // A wire schema keeps the `discriminator` as written. The deserializer builds the member the tag maps
        // to, so a body that holds by a sibling branch alone is refused when that member is built: the
        // member is asked of it here as well. `anyOf: [$ref Cat, {required: [t]}]` with `c: Cat` passed
        // `{"t": "c", "m": null}` in `validate()` while the request was refused for `Cat.m` (5.4).
        // A class composed of `allOf` and a union under a written mapping is a discriminator base: the deserializer
        // picks its member by the tag alone and refuses a tag the mapping lacks, whatever branch the object holds
        // by — so here as well (5.4.0). A property-level union keeps its reading.
        if (
            $errors === []
            && is_array($constraints['discriminator'] ?? null)
            && is_array($constraints['allOf'] ?? null)
            && (is_array($constraints['oneOf'] ?? null) || is_array($constraints['anyOf'] ?? null))
        ) {
            array_push($errors, ...$walk->tagTheMappingLacks(subject: $subject, value: $value, discriminator: $constraints['discriminator']));
        }
        $taggedMember = $errors === [] && array_key_exists('discriminator', $constraints)
            ? $this->wireMemberTheTagNames(constraints: $constraints, value: $value)
            : null;
        if ($taggedMember !== null) {
            array_push($errors, ...$walk->validateConstraints($subject, $value, $taggedMember, $depth + 1));
        }

        // A value of the wrong type is told so once (5.3.7): `?flag=nonsense` for `{type: integer, enum:
        // [0, 1]}` was "must be one of: 0, 1." AND "must be of type integer." The `type` beside them
        // refuses the value already, so the verdict is the same without the second sentence.
        // Asked only where an `enum` or a `const` would read it.
        $typeRefuses = (array_key_exists('enum', $constraints) || array_key_exists('const', $constraints))
            && $walk->typeRefuses(value: $value, constraints: $constraints);

        // enum: compare JSON values without coercing strings or booleans.
        if (!$typeRefuses && array_key_exists('enum', $constraints) && is_array($constraints['enum'])) {
            // A backed enum getter returns the enum object; the schema's enum list holds raw
            // scalars. The fingerprint compares it by ->value.
            array_push($errors, ...$walk->record->sharedCheckErrors(DtoSchemaKeywords::enumErrors($subject, $value, $constraints['enum']), $subject));
        }

        // const: compare the complete JSON value, including nested containers.
        if (!$typeRefuses && array_key_exists('const', $constraints)) {
            array_push($errors, ...$walk->record->sharedCheckErrors(DtoSchemaKeywords::constErrors($subject, $value, $constraints['const']), $subject));
        }

        if (array_key_exists('not', $constraints) || array_key_exists('if', $constraints)) {
            array_push($errors, ...$this->validateConditionals($walk, $subject, $value, $constraints, $depth));
        }

        return $errors;
    }

    /**
     * `not` and `if`/`then`/`else`: both ask a subschema whether it holds, and fail closed where it could not
     * be checked to the end.
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateConditionals(DtoValidationWalk $walk, string $subject, mixed $value, array $constraints, int $depth): array
    {
        $errors = [];

        // not: value must NOT satisfy the given schema.
        if (array_key_exists('not', $constraints) && is_array($constraints['not'])) {
            // Asked of the DTO's values too, as `if` is below: with its property rules left to the
            // DTO, the emptied `not: {properties: …}` matched every object and refused them all.
            $notErrors = $walk->validateConstraints($subject, $value, $constraints['not'], $depth + 1, propertyRulesOwnedByDto: false);
            // A branch that could not be checked to the end did not "fail to match": fail closed.
            $errors = [...$errors, ...$walk->record->incompleteVerdict($notErrors)];
            if ($notErrors === []) {
                // `not: {}` is how {@see DtoValidationWalk::booleanSchemaAsArray()} spells the schema `false`.
                $errors[] = $walk->record->sharedCheckError(DtoSchemaKeywords::notError($subject, $constraints['not']), $subject);
            }
        }

        // if/then/else: conditional schema application.
        if (array_key_exists('if', $constraints) && is_array($constraints['if'])) {
            // The condition is asked of the DTO's values as well: with its property rules left to
            // the DTO, `if: {properties: {kind: {const: cat}}}` held for every member, and a
            // discriminated union's `then` of each member applied to all of them.
            $ifErrors = $walk->validateConstraints($subject, $value, $constraints['if'], $depth + 1, propertyRulesOwnedByDto: false);
            $incompleteIf = $walk->record->incompleteVerdict($ifErrors);
            if ($incompleteIf !== []) {
                $errors = [...$errors, ...$incompleteIf];
            } elseif ($ifErrors === []) {
                if (array_key_exists('then', $constraints) && is_array($constraints['then'])) {
                    $errors = [...$errors, ...$walk->validateConstraints($subject, $value, $constraints['then'], $depth + 1, propertyRulesOwnedByDto: false)];
                }
            } else {
                if (array_key_exists('else', $constraints) && is_array($constraints['else'])) {
                    $errors = [...$errors, ...$walk->validateConstraints($subject, $value, $constraints['else'], $depth + 1, propertyRulesOwnedByDto: false)];
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<int, mixed> $branches
     * @return array<string>
     */
    public function validateUnionBranchesOf(DtoValidationWalk $walk, string $subject, mixed $value, array $branches, bool $isOneOf, int $depth): array
    {
        $validBranches = 0;
        // A class branch is judged on the hydrated value. A payload still raw here — an object-shaped
        // array or a `stdClass` nothing turned into a generated object class — cannot be told from
        // that class, so the branch neither matches nor fails: it is undecided. Every other branch is
        // judged as usual. The whole union used to be skipped instead, so `oneOf: [$ref EnumClass,
        // {type: object, additionalProperties: {type: string}}]` let `{"k": 1}` through.
        $undecidedBranches = 0;
        $nullableBranchAdmitsNull = false;
        $errors = [];
        // Read the way `DtoDeserializer` reads, `[]` is the empty JSON ARRAY: the deserializer builds
        // `{}` into the class and leaves `[]` a list, so a class branch is not undecided about it.
        // Counted as a raw object, `anyOf: [{type: array, minItems: 1}, $ref Circle]` accepted the `[]`
        // its list member refuses. A caller validating an associatively decoded payload keeps the
        // default reading, where `[]` may still be `{}`.
        $emptyListIsNoObject = $value === [] && $walk->emptyArrayIsJsonArray;

        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }

            // A wire schema's class branch (`x-php-schema-of`) the same: the `[]` is a list there too.
            $branchClass = $branch['x-php-instanceof'] ?? $branch['x-php-schema-of'] ?? null;
            if ($emptyListIsNoObject && is_string($branchClass) && !enum_exists($branchClass)) {
                $errors[] = $walk->record->violation(ValidationError::ClassBranch, $subject, [$walk->classRules->describeBranchClass($branchClass)]);

                continue;
            }

            // OpenAPI 3.0 `nullable: true` lets null into a branch its `type` alone would keep it out
            // of. It says "or null", not "this branch is null", so it never makes null match twice:
            // `nullable` on the property AND on a branch is a common way to write one thing.
            if ($value === null && ($branch['nullable'] ?? false) === true) {
                $nullableBranchAdmitsNull = true;

                continue;
            }

            // Type-gate: a branch whose declared type can't match the value would fail its
            // own type check anyway, so skip it. Branches without a type are always evaluated. The list
            // of the union's `array` member is no object (see DtoValidationWalk::validateUnionBranches()).
            if (
                !$walk->matchesOpenApiType(value: $value, type: $branch['type'] ?? null)
                // The list is never null: outside a union with an `array` member the slot is null, and a
                // null value equal to it gated `{type: [object, null]}` out for the very null it admits.
                || (is_array($value) && $walk->listOfTheArrayMember() === $value && $walk->typePinsObject($branch['type'] ?? null))
            ) {
                continue;
            }

            if ($this->rawValueLeavesClassBranchUndecided(walk: $walk, value: $value, branch: $branch)) {
                // Undecided only while the class's own rules have nothing against the raw object. A
                // missing `required` name or a property value its rule refuses rules the class out —
                // counted undecided instead, `oneOf: [{required: [hyena]}, $ref Umber]` accepted
                // `{"vole": 7}` against `Umber.vole: string` with no branch matched.
                $classRefusals = $this->rawObjectRefusalsOfClass(
                    walk: $walk,
                    subject: $subject,
                    value: $value,
                    className: (string)$branch['x-php-instanceof'],
                    depth: $depth,
                );
                if ($classRefusals === []) {
                    $undecidedBranches++;

                    continue;
                }
                array_push($errors, ...$classRefusals);

                continue;
            }

            // A spelled-out branch judging a built DTO keeps its property rules: the DTO may be the class
            // of a SIBLING branch, and its own validation never heard of this branch's rules. Stripped,
            // `required: [walrus]` alone was left of `{walrus: $ref Coral}`, so a built `{walrus: 7,
            // crane: "c"}` of the other member matched it too and `oneOf` refused a valid payload. The
            // key-counting rules the DTO's class owns stay dropped, as everywhere: the class counted
            // them against the raw body, the built object holds its declared keys alone — unless the
            // body sent keys the class declares none for: then the branch is asked of the object that
            // was SENT, the built one's values with the undeclared ones beside them, and nothing is
            // dropped. Judged on the declared keys alone, `{"lemur": "x"}` built as an open `Amber`
            // matched the integer map beside it too, and `oneOf` refused it twice. A branch naming a
            // class for the value itself is asked of the built object still: the sent one is raw, and
            // a raw object leaves every class undecided.
            $sentObject = $this->namesAClassForTheValue($branch) ? null : $walk->classRules->sentObjectOf($value);
            if ($sentObject !== null) {
                $branchErrors = $walk->validateConstraints(
                    subject: $subject,
                    value: $sentObject,
                    constraints: $branch,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: false,
                );
            } elseif ($value instanceof GeneratedDtoInterface && !$value instanceof BackedEnum) {
                $branchErrors = $walk->validateConstraints(
                    subject: $subject,
                    value: $value,
                    constraints: $walk->classRules->withObjectRulesOwnedByTheDto(dto: $value, constraints: $branch),
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: false,
                );
            } else {
                $branchErrors = $walk->validateConstraints($subject, $value, $branch, $depth + 1);
            }
            // `oneOf` counts matches, and a branch that could not be finished may have been one.
            if ($isOneOf && $branchErrors !== [] && $walk->record->incompleteVerdict($branchErrors) !== []) {
                return $walk->record->incompleteVerdict($branchErrors);
            }
            // `anyOf` stops at its first match, so a branch that could not be finished is only an
            // answer when no sibling matches — and dropping it there hid the failure from the list
            // walk, which then paid the whole backtrack limit again on every item of a request it
            // went on to accept. A branch the engine gave up on refuses the value, as it does under
            // `oneOf`, `not`, `if` and `contains`, and as the emitted interpreter's throw does. A
            // sibling listed EARLIER that matches still ends the `anyOf` before the pattern runs.
            if (!$isOneOf && $branchErrors !== [] && $walk->record->engineGaveUp($branchErrors)) {
                return array_values(array: array_filter(
                    array: $branchErrors,
                    callback: fn(string $error): bool => $walk->record->gaveUpOn($error),
                ));
            }
            if ($branchErrors === []) {
                $validBranches++;
                if (!$isOneOf) {
                    return [];
                }
                continue;
            }

            array_push($errors, ...$branchErrors);
        }

        if ($validBranches === 0 && $nullableBranchAdmitsNull) {
            return [];
        }

        // Only a branch nobody can judge is left: the value may be that class, as it always could.
        // Beside exactly one match it is not counted against `oneOf` either — it may not be one.
        if ($undecidedBranches > 0 && $validBranches <= 1) {
            return [];
        }

        if ($isOneOf) {
            if ($validBranches === 1) {
                return [];
            }

            if ($validBranches > 1) {
                return [
                    $walk->record->violation(ValidationError::SeveralOneOfBranches, $subject),
                ];
            }
        }

        if ($errors !== []) {
            return array_values(array_unique($errors));
        }

        // Every branch was gated out by its type, so there is no branch reason to report: the types the
        // union does accept are named instead.
        return [$walk->record->sharedCheckError(
            message: DtoSchemaKeywords::unionMismatchError(subject: $subject, kind: $isOneOf ? 'oneOf' : 'anyOf', branches: $branches, value: $value),
            subject: $subject,
        )];
    }

    /**
     * The member a discriminated union's value was built as, against the one its tag names. The map
     * holds class names as the generator wrote them, relative to the DTO's own namespace.
     *
     * @param array<mixed> $map discriminator value => class name
     * @return list<string>
     */
    private function validateDiscriminatorChoice(DtoValidationWalk $walk, string $subject, GeneratedDtoInterface $value, string $propertyName, array $map): array
    {
        $payload = $walk->classRules->objectPayloadForConstraints($value) ?? [];
        $tag = $payload[$propertyName] ?? null;
        if ($tag instanceof BackedEnum) {
            $tag = $tag->value;
        }
        $mapped = is_string($tag) || is_int($tag) ? ($map[$tag] ?? null) : null;
        if (!is_string($mapped) || $mapped === '') {
            return [$walk->record->violation(
                error: ValidationError::DiscriminatorValue,
                subject: $subject,
                params: [$propertyName, implode(', ', array_map('strval', array_keys($map)))],
            )];
        }

        return str_ends_with('\\' . $value::class, '\\' . ltrim($mapped, '\\'))
            ? []
            : [$walk->record->violation(ValidationError::DiscriminatorClass, $subject, [$propertyName])];
    }

    /**
     * The class branch of a wire schema's `oneOf` / `anyOf` that its `discriminator.mapping` names for the
     * value's tag, or null: no mapping, no tag, or a target that is no branch of the union. The mapping
     * holds references (`#/components/schemas/Cat`) or names; the branch is `x-php-schema-of` the class.
     *
     * @param array<array-key, mixed> $constraints
     * @return array<array-key, mixed>|null
     */
    private function wireMemberTheTagNames(array $constraints, mixed $value): ?array
    {
        $discriminator = $constraints['discriminator'] ?? null;
        $property = is_array($discriminator) ? ($discriminator['propertyName'] ?? null) : null;
        $mapping = is_array($discriminator) ? ($discriminator['mapping'] ?? null) : null;
        if (!is_string($property) || !is_array($mapping)) {
            return null;
        }
        $fields = $value instanceof stdClass ? get_object_vars($value) : (is_array($value) && !array_is_list($value) ? $value : null);
        $tag = is_array($fields) ? ($fields[$property] ?? null) : null;
        $target = is_string($tag) || is_int($tag) ? ($mapping[$tag] ?? null) : null;
        if (!is_string($target) || $target === '') {
            return null;
        }
        $name = substr($target, (int)strrpos('/' . $target, '/'));
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($constraints[$keyword] ?? null) ? $constraints[$keyword] : [] as $branch) {
                $class = is_array($branch) ? ($branch['x-php-schema-of'] ?? null) : null;
                if (is_string($class) && str_ends_with('\\' . ltrim($class, '\\'), '\\' . $name)) {
                    return $branch;
                }
            }
        }
        // The target may be a member of a union branch (`oneOf: [$ref Pet, …]`, `Pet` a union of `Cat`): the
        // deserializer builds the class the tag names among every member, nested ones too, so it is asked
        // here as well. `{"t": "c", "m": null}` with `c: Cat` held by a sibling branch passed `validate()`
        // while the request was refused for `Cat.m`.
        $nested = $this->nestedMemberClass(constraints: $constraints, name: $name, depth: 0);

        return $nested === null ? null : ['x-php-schema-of' => $nested];
    }

    /**
     * The class named `$name` that a union branch below `$constraints` is `x-php-schema-of`, or null.
     *
     * @param array<array-key, mixed> $constraints
     */
    private function nestedMemberClass(array $constraints, string $name, int $depth): ?string
    {
        if ($depth >= DtoValidationWalk::MAX_VALIDATION_DEPTH) {
            return null;
        }
        $class = $constraints['x-php-schema-of'] ?? null;
        if ($depth > 0 && is_string($class) && str_ends_with('\\' . ltrim($class, '\\'), '\\' . $name)) {
            return $class;
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            foreach (is_array($constraints[$keyword] ?? null) ? $constraints[$keyword] : [] as $branch) {
                $found = is_array($branch) ? $this->nestedMemberClass(constraints: $branch, name: $name, depth: $depth + 1) : null;
                if ($found !== null) {
                    return $found;
                }
            }
        }
        $then = $constraints['then'] ?? null;

        return is_array($then) ? $this->nestedMemberClass(constraints: $then, name: $name, depth: $depth + 1) : null;
    }

    /**
     * Whether a subschema asserts nothing but "is that class": `x-php-instanceof` branches, the
     * `oneOf` / `anyOf` / `allOf` the generator spells a union component with, and null branches
     * beside them. A null admitted by `nullable` skips such a subschema, which only judges objects.
     *
     * @param array<array-key, mixed> $constraints
     */
    private function checksOnlyClasses(array $constraints, int $depth = 0): bool
    {
        if ($depth >= DtoValidationWalk::MAX_VALIDATION_DEPTH) {
            return false;
        }
        $judgesAClass = false;
        foreach ($constraints as $keyword => $value) {
            if ($keyword === 'x-php-instanceof') {
                $judgesAClass = true;
            } elseif (in_array($keyword, ['allOf', 'oneOf', 'anyOf'], true) && is_array($value)) {
                foreach ($value as $branch) {
                    if (!is_array($branch)) {
                        return false;
                    }
                    if ($this->isNullOnlyBranch($branch)) {
                        continue;
                    }
                    if (!$this->checksOnlyClasses($branch, $depth + 1)) {
                        return false;
                    }
                    $judgesAClass = true;
                }
            } elseif (!in_array($keyword, ['nullable', 'x-php-union-members', 'x-php-one-of-members', 'required'], true)) {
                return false;
            }
        }

        return $judgesAClass;
    }

    /**
     * Whether a union branch admits null and nothing else: `{type: "null"}`, `{type: ["null"]}`.
     *
     * @param array<array-key, mixed> $branch
     */
    private function isNullOnlyBranch(array $branch): bool
    {
        return array_keys($branch) === ['type'] && in_array($branch['type'], ['null', ['null']], true);
    }

    /**
     * Whether a schema names a generated class for the value it is applied to: at its root, or in a
     * subschema applied to the same value (`allOf`, `anyOf`, `oneOf`, `not`, `if`, `then`, `else`).
     *
     * @param array<array-key, mixed> $schema
     */
    private function namesAClassForTheValue(array $schema, int $depth = 0): bool
    {
        if (array_key_exists('x-php-instanceof', $schema)) {
            return true;
        }
        if ($depth >= DtoValidationWalk::MAX_VALIDATION_DEPTH) {
            return true;
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $subschema) {
                if (is_array($subschema) && $this->namesAClassForTheValue(schema: $subschema, depth: $depth + 1)) {
                    return true;
                }
            }
        }
        foreach (['not', 'if', 'then', 'else'] as $keyword) {
            $subschema = $schema[$keyword] ?? null;
            if (is_array($subschema) && $this->namesAClassForTheValue(schema: $subschema, depth: $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the branch names a generated object class and the value is a raw object nothing hydrated
     * into it: an object-shaped array or a `stdClass`. A backed enum is never undecided — no array is
     * one of its cases — and neither is a non-empty JSON list, which is no object.
     *
     * @param array<mixed> $branch
     */
    private function rawValueLeavesClassBranchUndecided(DtoValidationWalk $walk, mixed $value, array $branch): bool
    {
        $className = $branch['x-php-instanceof'] ?? null;

        return is_string($className)
            && $walk->classRules->isRawObjectFor(value: $value, className: $className);
    }

    /**
     * What a generated class's own rules say against a raw object it was not built from: a `required`
     * name the object lacks, a key its schema-level keywords refuse (`additionalProperties: false`), or a
     * property whose value its rule refuses. Empty when nothing refutes it, which leaves the branch
     * undecided — and always for a class that cannot be judged this way: an abstract one (a variant
     * decides), one with no metadata, or a check that could not be finished.
     *
     * Only what the class states for certain is asked. A `required` property is missing only when its
     * constructor has no default to fill it and it is neither `readOnly` nor `writeOnly`. A `null` value
     * is refused where the property does not admit null — read as the deserializer reads it: the
     * constraints' `nullable` or `null` type when they say, else a required property whose PHP type
     * admits null — and is otherwise passed without its rules, which judge the non-null value. Left to
     * the class, `{"puffin": null}` against a `puffin: string` it requires was no refusal, and a union
     * holding the raw object took it.
     *
     * A property whose PHP type is a generated class — alone, as the items of a list or the values of a
     * map — is judged the same way, one level down: the constraints say nothing about it, its class does.
     *
     * @return list<string>
     */
    private function rawObjectRefusalsOfClass(DtoValidationWalk $walk, string $subject, mixed $value, string $className, int $depth): array
    {
        if ($depth >= DtoValidationWalk::MAX_VALIDATION_DEPTH) {
            return [];
        }
        $payload = $walk->classRules->objectPayloadForConstraints($value);
        $rules = $walk->classRules->rawObjectRulesOf($className);
        if ($payload === null || $rules === null) {
            return [];
        }

        $properties = [];
        $nullRefusals = [];
        foreach ($rules['properties'] as $wireName => $propertyRules) {
            $properties[$wireName] = ($payload[$wireName] ?? null) === null ? [] : $propertyRules;
            if (
                array_key_exists($wireName, $payload)
                && $payload[$wireName] === null
                && !in_array($wireName, $rules['nullable'], true)
            ) {
                $nullRefusals[] = $walk->record->violation(ValidationError::NotNull, DtoSchemaKeywords::memberSubject($subject, $wireName));
            }
        }
        $refusals = [...$nullRefusals, ...$walk->validateConstraints(
            subject: $subject,
            value: $value,
            constraints: [...$rules['object'], 'required' => $rules['required'], 'properties' => $properties],
            depth: $depth + 1,
        )];
        foreach ($rules['classes'] as $wireName => $typed) {
            $member = $payload[$wireName] ?? null;
            if ($member === null) {
                continue;
            }
            $memberSubject = DtoSchemaKeywords::memberSubject($subject, $wireName);
            if ($typed['container'] === null) {
                $members = [$memberSubject => $member];
            } elseif (
                ($typed['container'] === 'items' && is_array($member) && array_is_list($member))
                || ($typed['container'] === 'additionalProperties' && (is_array($member) || $member instanceof stdClass))
            ) {
                // Any other shape is the constraints' `type` to refuse.
                $members = [];
                foreach ((array)$member as $key => $item) {
                    $members[sprintf('%s[%s]', $memberSubject, $key)] = $item;
                }
            } else {
                continue;
            }
            foreach ($members as $itemSubject => $item) {
                $refusals = [...$refusals, ...$this->rawMemberRefusals(
                    walk: $walk,
                    subject: $itemSubject,
                    value: $item,
                    className: $typed['class'],
                    depth: $depth + 1,
                )];
            }
        }

        return $walk->record->incompleteVerdict($refusals) === [] ? array_values(array_unique($refusals)) : [];
    }

    /**
     * A value a property typed with a generated class holds raw: an object that class's rules refuse, or
     * no object at all. Null is left to the property's own nullability, and a class that cannot be judged
     * from its metadata refuses nothing.
     *
     * @param class-string $className
     * @return list<string>
     */
    private function rawMemberRefusals(DtoValidationWalk $walk, string $subject, mixed $value, string $className, int $depth): array
    {
        if ($value === null || $walk->classRules->rawObjectRulesOf($className) === null) {
            return [];
        }
        if (!$walk->classRules->isRawObjectFor(value: $value, className: $className)) {
            return [$walk->record->violation(ValidationError::NotAnObject, $subject)];
        }

        return $this->rawObjectRefusalsOfClass(walk: $walk, subject: $subject, value: $value, className: $className, depth: $depth);
    }
}
