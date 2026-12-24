<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use BackedEnum;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\UnsetValue;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use stdClass;
use TypeError;

use function array_diff_key;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function class_exists;
use function count;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function is_subclass_of;
use function ltrim;
use function preg_match;
use function str_contains;
use function strrpos;
use function substr;

/**
 * What a generated class says about a value, read off its static metadata once per class: the object view the
 * object keywords judge, whether a value is (or may be) that class, the rules the class holds itself — so a
 * value it was built into is not judged twice by them — and the rules a raw object it was not built from must
 * meet. Class-keyed caches only, no request data.
 *
 * @internal
 */
final class DtoClassRules
{
    /**
     * Keywords whose meaning depends on a neighbour in the same schema: one is never judged without
     * the others (see `withoutRulesHeldBy()`).
     */
    private const array INTERDEPENDENT_KEYWORDS = [
        ['items', 'prefixItems', 'additionalItems'],
        ['contains', 'minContains', 'maxContains'],
        ['if', 'then', 'else'],
        ['properties', 'additionalProperties', 'patternProperties'],
        ['minimum', 'exclusiveMinimum'],
        ['maximum', 'exclusiveMaximum'],
        ['contentEncoding', 'contentMediaType', 'contentSchema'],
    ];

    /**
     * @var array<string, array{required: list<string>, nullable: list<string>, properties: array<string, array<string, mixed>>, object: array<string, mixed>, classes: array<string, array{class: class-string, container: string|null}>}|null>
     */
    private array $rawObjectRulesCache = [];

    /**
     * The rules each generated class holds for its own properties, by wire name — see
     * {@see ownPropertyRulesOf()}.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $ownPropertyRulesCache = [];

    /**
     * The array view the object keywords need, or null when there is none.
     *
     * The plain-object arm is the one that was missing. `generatedDtoPayload()` answers for a generated
     * DTO and null for everything else, so a `stdClass` — which is exactly what a `$ref` two containers
     * deep decodes to — took the null branch and every object keyword was skipped: a missing `required`
     * property and a value below its `minimum` were both accepted in silence.
     *
     * `get_object_vars()` is the same view the emitted interpreter takes
     * (`normalizeOpenApiStructuralValue()`), which is what keeps runtime mode and the four
     * interpreter-driven modes answering alike.
     *
     * @return array<string, mixed>|null
     */
    public function objectPayloadForConstraints(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }

        if (!is_object($value)) {
            return null;
        }

        $dtoPayload = DtoSchemaKeywords::generatedDtoPayload($value);
        if ($dtoPayload !== null) {
            return $dtoPayload;
        }

        // A BackedEnum is an object with a `value` property and no object shape to check; a generated
        // DTO that could not produce its payload said so by returning null and must not be re-read
        // through reflection.
        if ($value instanceof GeneratedDtoInterface || $value instanceof BackedEnum) {
            return null;
        }

        return get_object_vars($value);
    }

    /**
     * A generated DTO's payload, plus the keys it was sent but declares no property for — with their raw
     * values: the object the body sent. The class could not hold them, so a rule the use site lays on
     * such a key (`allOf: [$ref: Coral], properties: {zeta: {minimum: 9}}`) had no value to judge and
     * passed whatever was sent; and a rule the use site lays on the object's KEYS saw the declared ones
     * alone: `anyOf: [$ref One, …], additionalProperties: false` refused `{"a": 1}` and took `{"z": 1}`,
     * the `z` gone into a built `One` before the keyword ran, where the same schema held raw refused both.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function withUndeclaredKeysSent(array $payload, object $dto): array
    {
        foreach (DtoServiceSupport::undeclaredKeysSentTo($dto) as $key => $member) {
            $key = (string)$key;
            if (!array_key_exists($key, $payload)) {
                $payload[$key] = $member;
            }
        }

        return $payload;
    }

    /**
     * A built DTO that was sent keys it declares no property for, as the object the body sent: its
     * payload with those keys and their raw values beside it. Null for any other value, and for a DTO
     * that kept every key it was sent.
     */
    public function sentObjectOf(mixed $value): ?stdClass
    {
        if (!$value instanceof GeneratedDtoInterface || $value instanceof BackedEnum) {
            return null;
        }
        $undeclared = DtoServiceSupport::undeclaredKeysSentTo($value);
        $payload = $undeclared === [] ? null : DtoSchemaKeywords::generatedDtoPayload($value);
        if ($payload === null) {
            return null;
        }
        // Two loops, not a spread: a spread renumbers the integer keys a JSON object may carry.
        $sent = new stdClass();
        foreach ($payload as $key => $member) {
            $sent->{$key} = $member;
        }
        foreach ($undeclared as $key => $member) {
            $sent->{$key} = $member;
        }

        return $sent;
    }

    public function isNonEmptyList(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value);
    }

    public function isRawObjectFor(mixed $value, string $className): bool
    {
        if (!is_array($value) && !$value instanceof stdClass) {
            return false;
        }
        if ($this->isNonEmptyList($value) || is_subclass_of($className, BackedEnum::class)) {
            return false;
        }

        return !enum_exists($className);
    }

    /**
     * A raw object is not judged: see {@see DtoCompositionKeywords::validateUnionBranchesOf()}. A backed enum is also met as its
     * wire value where nothing hydrated it, and that value is one of its cases or not.
     */
    public function isInstanceOfBranchClass(mixed $value, string $className): bool
    {
        // A non-empty JSON list is never an object nor an enum case, whatever class the branch names:
        // taken for one, a list of lists matched `oneOf: [{$ref: Shape}, {type: array, items: …}]`.
        // Nor is any array an enum case: `[""]` matched `anyOf: [$ref EnumClass, …]`.
        if ($value instanceof $className || $this->isRawObjectFor(value: $value, className: $className)) {
            return true;
        }

        if ((is_int($value) || is_string($value)) && is_subclass_of($className, BackedEnum::class)) {
            try {
                return $className::tryFrom($value) !== null;
            } catch (TypeError) {
                // An int-backed enum asked about a string, or the reverse: not one of its cases.
                return false;
            }
        }

        return false;
    }

    public function describeBranchClass(string $className): string
    {
        $separator = strrpos($className, '\\');

        return $separator === false ? $className : substr($className, $separator + 1);
    }

    /**
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function withoutKeyword(array $constraints, string $keyword): array
    {
        return array_diff_key($constraints, [$keyword => true]);
    }

    /**
     * The key-counting keywords a generated DTO's class carries itself, dropped from the schema the
     * value is checked against where they say the same thing. The class judged them already — the
     * deserializer against the RAW body, the normalizer against what the object holds — and asked
     * here of the hydrated object they counted the declared keys alone: an undeclared key the payload
     * carried was gone, and `{"a": 1, "z": 2}` failed `minProperties: 2`, which the body met.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function withObjectRulesOwnedByTheDto(object $dto, array $constraints): array
    {
        $method = [$dto::class, 'getObjectConstraints'];
        if (!is_callable($method)) {
            return $constraints;
        }
        $own = $method();
        if (!is_array($own) || $own === []) {
            return $constraints;
        }

        $kept = [];
        foreach ($constraints as $keyword => $value) {
            if (in_array($keyword, ['minProperties', 'maxProperties', 'propertyNames'], true) && array_key_exists($keyword, $own) && $own[$keyword] === $value) {
                continue;
            }
            $kept[$keyword] = $value;
        }

        return $kept;
    }

    /**
     * A generated DTO validates its own fields against its own constraints, so re-checking the
     * `properties` subschemas here would report every message twice. Dropping the keyword outright
     * was too much, though: `unevaluatedProperties` and `additionalProperties` are defined in terms
     * of WHICH keys `properties` declares, so without it a declared, perfectly valid key counted as
     * unevaluated — `{"known":"a"}` against `properties: {known}, unevaluatedProperties: false` was
     * rejected with `has unevaluated property "known"`.
     *
     * Each declared property therefore keeps its key and loses the rules the CLASS holds for it: the
     * bookkeeping keywords still see the name, and what the class judged already is not judged twice.
     * A rule the class does not hold is a use-site rule and stays: `allOf: [$ref: Coral], properties:
     * {bee: {minimum: 9}}` narrows Coral's `bee` where it is used, Coral has never heard of the bound,
     * and stripping it as "the DTO's own" accepted `{"bee": 1}`. The same for a name the class does
     * not declare at all.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function withPropertyRulesOwnedByTheDto(object $dto, array $constraints): array
    {
        $properties = $constraints['properties'] ?? null;
        if (!is_array($properties)) {
            return $this->withoutKeyword($constraints, 'properties');
        }

        $own = $this->ownPropertyRulesOf($dto::class);
        $kept = [];
        foreach ($properties as $propertyName => $rules) {
            $propertyName = (string)$propertyName;
            $kept[$propertyName] = is_array($rules) ? $this->withoutRulesHeldBy(rules: $rules, own: $own[$propertyName] ?? null) : [];
        }
        $constraints['properties'] = $kept;

        return $constraints;
    }

    /**
     * The keywords of a use-site property schema the class does not hold itself with the same value.
     * A class that does not declare the property holds nothing for it, so the whole schema stays.
     *
     * @param array<mixed> $rules
     * @param array<string, mixed>|null $own
     * @return array<mixed>
     */
    private function withoutRulesHeldBy(array $rules, ?array $own): array
    {
        if ($own === null) {
            return $rules;
        }

        $kept = [];
        foreach ($rules as $keyword => $value) {
            // `type` is the PHP type's to judge, which the class declared; the `$ref`-resolved copy
            // a union branch carries repeats it and adds nothing the hydrated value could break.
            if ($keyword === 'type' || (array_key_exists((string)$keyword, $own) && $own[(string)$keyword] === $value)) {
                continue;
            }
            $kept[$keyword] = $value;
        }

        // A kept keyword whose meaning depends on a neighbour keeps the neighbour too, even one the
        // class holds alike: `items` beside `prefixItems` judges only the positions past the tuple,
        // so a use-site `items` kept alone was laid on EVERY element and the tuple's own leading
        // string was refused as no number. The same for `then` without its `if`, a 3.0 boolean
        // `exclusiveMinimum` without its `minimum`, `additionalProperties` without `properties`.
        foreach (self::INTERDEPENDENT_KEYWORDS as $group) {
            if (array_intersect_key($kept, array_flip($group)) === []) {
                continue;
            }
            foreach ($group as $keyword) {
                if (array_key_exists($keyword, $rules)) {
                    $kept[$keyword] = $rules[$keyword];
                }
            }
        }

        return $kept;
    }

    /**
     * The constraints a generated class holds for each of its body properties, keyed by wire name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function ownPropertyRulesOf(string $className): array
    {
        if (array_key_exists($className, $this->ownPropertyRulesCache)) {
            return $this->ownPropertyRulesCache[$className];
        }
        $own = [];
        if (is_subclass_of($className, GeneratedDtoInterface::class)) {
            $constraintsByProperty = $className::getConstraints();
            foreach ($className::getNormalizationMap() as $propertyName => $entry) {
                $metadata = $entry['metadata'];
                $wireName = $metadata['openApiName'] ?? null;
                if (!is_string($wireName)) {
                    continue;
                }
                $own[$wireName] = $constraintsByProperty[$propertyName] ?? [];
            }
        }

        return $this->ownPropertyRulesCache[$className] = $own;
    }

    /**
     * The `required` wire names, the wire names that admit null and the per-property rules of a generated
     * class, read off its static metadata, or null when the class cannot be judged from them. See
     * {@see DtoCompositionKeywords::rawObjectRefusalsOfClass()}.
     *
     * @return array{required: list<string>, nullable: list<string>, properties: array<string, array<string, mixed>>, object: array<string, mixed>, classes: array<string, array{class: class-string, container: string|null}>}|null
     */
    public function rawObjectRulesOf(string $className): ?array
    {
        if (array_key_exists($className, $this->rawObjectRulesCache)) {
            return $this->rawObjectRulesCache[$className];
        }
        if (!class_exists($className) || !is_subclass_of($className, GeneratedDtoInterface::class)) {
            return $this->rawObjectRulesCache[$className] = null;
        }
        $reflection = new ReflectionClass($className);
        if ($reflection->isAbstract()) {
            return $this->rawObjectRulesCache[$className] = null;
        }

        $defaults = [];
        $phpAllowsNull = [];
        $phpClasses = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $defaults[$parameter->getName()] = $parameter->isDefaultValueAvailable();
            $phpAllowsNull[$parameter->getName()] = $parameter->getType()?->allowsNull() ?? true;
            $phpClasses[$parameter->getName()] = $this->soleTypeOf($parameter->getType());
        }

        $required = [];
        $nullable = [];
        $properties = [];
        $classes = [];
        $constraintsByProperty = $className::getConstraints();
        foreach ($className::getNormalizationMap() as $propertyName => $entry) {
            $metadata = $entry['metadata'];
            $wireName = $metadata['openApiName'] ?? null;
            if (!is_string($wireName) || in_array($metadata['in'] ?? null, DtoServiceSupport::PARAMETER_LOCATIONS, true)) {
                continue;
            }
            $properties[$wireName] = $constraintsByProperty[$propertyName] ?? [];
            // The rules the property's TYPE owns, which its constraints leave out: an `enum` moved into
            // a backed enum, a nested class, a list or map of either. Left out, a raw object breaking
            // them still "matched" the class, and a union beside it took the object or refused it twice.
            [$typeName, $container] = $this->typeOwningRulesOf(
                soleType: $phpClasses[$propertyName] ?? null,
                arrayItemType: $metadata['arrayItemType'] ?? null,
                declaringClass: $reflection,
            );
            if ($typeName !== null && is_subclass_of($typeName, BackedEnum::class)) {
                $properties[$wireName] = $this->withEnumOf(rules: $properties[$wireName], enumClass: $typeName, container: $container);
            } elseif ($typeName !== null && is_subclass_of($typeName, GeneratedDtoInterface::class)) {
                $classes[$wireName] = ['class' => $typeName, 'container' => $container];
            }
            // As the deserializer reads it: the constraints when they say, else a required property
            // whose PHP type admits null (the map's `nullable` where no constructor parameter is it).
            // A `readOnly` one is not the request's to send, and its null is left alone, as its absence is.
            $typeAllowsNull = $phpAllowsNull[$propertyName] ?? $entry['nullable'];
            if (
                ($metadata['readOnly'] ?? false) === true
                || ($typeAllowsNull && (DtoSchemaKeywords::constraintsAdmitNull($properties[$wireName]) ?? (($metadata['required'] ?? true) !== false)))
            ) {
                $nullable[] = $wireName;
            }
            if (
                ($metadata['required'] ?? false) === true
                && ($metadata['readOnly'] ?? false) !== true
                && ($metadata['writeOnly'] ?? false) !== true
                && ($defaults[$propertyName] ?? true) === false
            ) {
                $required[] = $wireName;
            }
        }

        // The names the class requires without declaring them (`getObjectConstraints()`): the raw
        // object is the one place such a name can be.
        $objectMethod = [$className, 'getObjectConstraints'];
        $objectConstraints = is_callable($objectMethod) ? $objectMethod() : [];
        $undeclared = is_array($objectConstraints) ? ($objectConstraints['required'] ?? []) : [];
        foreach (is_array($undeclared) ? $undeclared : [] as $name) {
            if (is_string($name)) {
                $required[] = $name;
            }
        }
        // And the rest of its schema-level keywords — `additionalProperties: false` above all: a raw
        // object carrying a key the closed class refuses is not that class. Left out, `oneOf: [$ref
        // Closed, {required: [llama]}]` took `{"stray": "x"}` as the undecided class branch and let it in.
        $object = [];
        foreach (is_array($objectConstraints) ? $objectConstraints : [] as $keyword => $rule) {
            if (is_string($keyword) && !in_array($keyword, ['required', 'properties'], true)) {
                $object[$keyword] = $rule;
            }
        }

        return $this->rawObjectRulesCache[$className] = [
            'required' => $required,
            'nullable' => $nullable,
            'properties' => $properties,
            'object' => $object,
            'classes' => $classes,
        ];
    }

    /**
     * The one class or `array` a constructor parameter's type names beside the `UnsetValue` sentinel and
     * null, or null when it names none or more than one.
     */
    private function soleTypeOf(?ReflectionType $type): ?string
    {
        $named = match (true) {
            $type instanceof ReflectionNamedType => [$type],
            $type instanceof ReflectionUnionType => $type->getTypes(),
            default => [],
        };
        $names = [];
        foreach ($named as $member) {
            $name = $member instanceof ReflectionNamedType ? $member->getName() : null;
            if ($name === null || in_array($name, ['null', UnsetValue::class], true)) {
                continue;
            }
            $names[] = $name;
        }

        return count($names) === 1 && ($names[0] === 'array' || class_exists($names[0])) ? $names[0] : null;
    }

    /**
     * The class whose rules a property's type owns, and where it sits: `null` for the property itself,
     * `items` for a list, `additionalProperties` for a map. A container's item class is read off the
     * map's `arrayItemType` (`?array<Teal>`, `array<string, Teal>`), a short name resolved in the
     * namespace of the class that declares it.
     *
     * @param ReflectionClass<object> $declaringClass
     * @return array{class-string|null, string|null}
     */
    private function typeOwningRulesOf(?string $soleType, mixed $arrayItemType, ReflectionClass $declaringClass): array
    {
        if ($soleType !== 'array') {
            return [$soleType !== null && class_exists($soleType) ? $soleType : null, null];
        }
        if (
            !is_string($arrayItemType)
            || preg_match('/^\??(?:array|list)<(?:(string|int)\s*,\s*)?(\\\?[A-Za-z_][A-Za-z0-9_\\\]*)>$/', $arrayItemType, $match) !== 1
        ) {
            return [null, null];
        }
        // A short name is the declaring file's own namespace; one it imported from elsewhere is not found
        // there, and is left unjudged.
        $itemType = str_contains($match[2], '\\') ? ltrim($match[2], '\\') : $declaringClass->getNamespaceName() . '\\' . $match[2];
        if (!class_exists($itemType)) {
            return [null, null];
        }

        return [$itemType, $match[1] === '' ? 'items' : 'additionalProperties'];
    }

    /**
     * The rules with the cases of a backed enum as their `enum`: on the value itself, or on the items or
     * values of the container the property is. A rule the document already gave is kept.
     *
     * @param array<string, mixed> $rules
     * @param class-string<BackedEnum> $enumClass
     * @return array<string, mixed>
     */
    private function withEnumOf(array $rules, string $enumClass, ?string $container): array
    {
        $cases = array_map(static fn(BackedEnum $case): int|string => $case->value, $enumClass::cases());
        if ($container === null) {
            return array_key_exists('enum', $rules) ? $rules : [...$rules, 'enum' => $cases];
        }
        $itemRules = $rules[$container] ?? [];
        if (!is_array($itemRules) || array_key_exists('enum', $itemRules)) {
            return $rules;
        }

        return [...$rules, $container => [...$itemRules, 'enum' => $cases]];
    }
}
