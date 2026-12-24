<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistryReads;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;

/**
 * What of a class's constraints the emitted interpreter checks, for symfony and yii3: the keywords no
 * attribute, rule or nested class covers. A scalar keyword stays where a native constraint does not
 * reach it, a subschema below a container or inside an applicator is kept whole and marked where a
 * built class could stand, and `unevaluated*` decides which applicators travel with it. The schema
 * it returns is what `SchemaInterpreterRenderer` writes into the class's constant.
 *
 * @internal
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 */
final class InterpreterConstraintFilter
{
    /**
     * Keywords that grant permission rather than assert anything. They survive the filter so the
     * callback knows a null is allowed, but they cannot make a schema worth entering.
     *
     * @var array<int, string>
     */
    private const array INTERPRETER_ANNOTATION_KEYWORDS = ['nullable'];

    /** The keywords whose subschemas judge a value below the one they stand on, or its keys. */
    private const array KEYWORDS_JUDGING_ANOTHER_VALUE = [
        'properties', 'patternProperties', 'additionalProperties', 'unevaluatedProperties', 'propertyNames',
        'items', 'prefixItems', 'unevaluatedItems', 'contains',
    ];

    /**
     * Marks a subschema written AROUND a built class rather than by it — the keywords beside
     * `allOf: [$ref Coral]` on a property held as Coral, and everything below them. Coral never heard
     * of those, so the interpreter judges them against its payload view instead of skipping the value
     * as "a nested DTO that checks itself".
     */
    public const string AROUND_NESTED_DTO_MARKER = 'x-php-around-dto';

    /** What a property's use-site schema holds when it is nothing but the reference to its built class. */
    private const array KEYWORDS_OF_A_BARE_CLASS_REFERENCE = ['type', 'nullable', 'x-openapi-recurse', ConstraintExtractor::FOLD_HELD_BY];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly SchemaRegistryView $view,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistryReads $registry,
        private readonly InheritanceModel $inheritance,
        private readonly SchemaClassifier $schemaClassifier,
        private readonly ConstraintExtractor $constraints,
    ) {
    }

    /** @param array<string, mixed> $constraints */
    public function enumRequiresJsonEquality(array $constraints): bool
    {
        foreach ($constraints['enum'] ?? [] as $value) {
            if (is_int($value) || is_float($value) || is_array($value) || is_object($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fold only compatible fragments. Different values for the same keyword remain independent
     * assertions; nullable stays scoped to its own branch instead of granting every branch null.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function foldScalarAllOfConstraints(array $constraints): array
    {
        return $this->inheritance->allOfFragmentsMerged(schema: $constraints, depth: 0) ?? $constraints;
    }

    /**
     * What an `allOf` branch EVALUATES, with nothing it asserts: each position it addresses maps to
     * `true`. `additionalProperties: false` and the like are left out — they are assertions.
     *
     * A branch that is a class reaching itself stands as the marker of its fold (`x-openapi-recurse`), which
     * names no position: read as evaluating nothing, an `unevaluatedProperties: false` beside `allOf: [$ref
     * Fern]` refused every key of a valid Fern (5.3.12). Its positions are the fold's, as a class written out
     * names them itself.
     *
     * @param list<string> $foldsEntered the classes whose fold this branch is already read inside
     */
    private function evaluationShadow(mixed $branch, array $foldsEntered = []): mixed
    {
        if (!is_array($branch)) {
            return true;
        }
        $folded = $branch['x-openapi-recurse'] ?? null;
        if (is_string($folded) && !in_array($folded, $foldsEntered, true)) {
            $branch = [...$this->constraints->recursiveFoldOf($folded), ...array_diff_key($branch, ['x-openapi-recurse' => true])];
            $foldsEntered[] = $folded;
        }

        $shadow = [];
        foreach (['properties', 'patternProperties'] as $mapKey) {
            if (is_array($branch[$mapKey] ?? null)) {
                $shadow[$mapKey] = array_map(static fn(mixed $_schema): bool => true, $branch[$mapKey]);
            }
        }
        foreach (['additionalProperties', 'unevaluatedProperties', 'items', 'unevaluatedItems'] as $singleKey) {
            if (array_key_exists($singleKey, $branch) && $branch[$singleKey] !== false) {
                $shadow[$singleKey] = true;
            }
        }
        if (is_array($branch['prefixItems'] ?? null)) {
            $shadow['prefixItems'] = array_map(static fn(mixed $_schema): bool => true, $branch['prefixItems']);
        }
        if (is_array($branch['allOf'] ?? null)) {
            $shadow['allOf'] = array_map(fn(mixed $member): mixed => $this->evaluationShadow($member, $foldsEntered), $branch['allOf']);
        }

        return $shadow === [] ? true : $shadow;
    }

    /**
     * What the folds `allOf` branches re-enter apply to the value itself: each fold named by a branch, or by an
     * `allOf` member of one, without the subschemas that judge another value — a property's, an item's. An
     * `anyOf` there decides which names the class evaluates; one below a property decides nothing here.
     *
     * @param array<mixed> $branches
     * @param list<string> $foldsEntered
     * @return list<array<mixed>>
     */
    private function foldsAppliedBy(array $branches, array $foldsEntered = []): array
    {
        $applied = [];
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $entered = $foldsEntered;
            $folded = $branch['x-openapi-recurse'] ?? null;
            if (is_string($folded) && !in_array($folded, $entered, true)) {
                $branch = array_diff_key($this->constraints->recursiveFoldOf($folded), array_flip(self::KEYWORDS_JUDGING_ANOTHER_VALUE));
                $entered[] = $folded;
                $applied[] = array_diff_key($branch, ['allOf' => true]);
            }
            if (is_array($branch['allOf'] ?? null)) {
                $applied = [...$applied, ...$this->foldsAppliedBy($branch['allOf'], $entered)];
            }
        }

        return $applied;
    }

    /**
     * The JSON type a union branch admits, read from the branch as the document wrote it: its own
     * `type`, the first typed `allOf` member, every member of a nested `oneOf`/`anyOf`, or `object`
     * for a branch made of object keywords. Null when nothing says.
     *
     * @param array<mixed> $branch
     * @return string|list<string>|null
     */
    public function interpreterShadowType(array $branch): string|array|null
    {
        $type = $branch['type'] ?? null;
        if (is_string($type)) {
            return $type;
        }
        if (is_array($type)) {
            $typeNames = array_values(array_filter($type, is_string(...)));
            if ($typeNames !== []) {
                return $typeNames;
            }
        }
        foreach (is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [] as $member) {
            $memberType = is_array($member) ? $this->interpreterShadowType($member) : null;
            if ($memberType !== null) {
                return $memberType;
            }
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($branch[$keyword] ?? null) || $branch[$keyword] === []) {
                continue;
            }
            $types = [];
            foreach ($branch[$keyword] as $member) {
                $memberType = is_array($member) ? $this->interpreterShadowType($member) : null;
                if ($memberType === null) {
                    return null;
                }
                $types = [...$types, ...(array)$memberType];
            }

            return array_values(array_unique($types));
        }
        foreach (['properties', 'required', 'additionalProperties', 'patternProperties', 'propertyNames'] as $objectKeyword) {
            if (array_key_exists($objectKeyword, $branch)) {
                return 'object';
            }
        }

        return null;
    }

    /**
     * Whether a branch applied to the object itself is read as a class (`x-php-instanceof`) or left to one
     * (`x-php-checked-by-class`): such a branch evaluates no names. Only the applicators reach it — a class
     * under a property or an item judges another value, and the names of this one are known all the same.
     * Matched anywhere in the subtree, a class three properties down dropped the `unevaluatedProperties: false`
     * of a `oneOf` branch, which then matched beside its neighbour (5.3.8).
     */
    private static function appliesAClassBranch(mixed $node, int $depth = 0): bool
    {
        if (!is_array($node) || $depth > 32) {
            return false;
        }
        // …unless it carries the class's schema for the decoded array (`x-php-raw-object`): judged against
        // that, the branch evaluates what the schema does.
        if ((array_key_exists('x-php-instanceof', $node) && !array_key_exists('x-php-raw-object', $node)) || array_key_exists('x-php-checked-by-class', $node)) {
            return true;
        }
        foreach (['allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'dependentSchemas'] as $keyword) {
            $child = $node[$keyword] ?? null;
            if (!is_array($child)) {
                continue;
            }
            $members = in_array($keyword, ['allOf', 'anyOf', 'oneOf', 'dependentSchemas'], true) ? $child : [$child];
            foreach ($members as $member) {
                if (self::appliesAClassBranch($member, $depth + 1)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a `type` names `object` and nothing else beside `null`.
     */
    private function declaresObjectOnly(mixed $type): bool
    {
        $types = is_array($type) ? array_values(array_diff($type, ['null'])) : [$type];

        return $types === ['object'];
    }

    /**
     * A recursive fold as the interpreter reads it (5.3.5): filtered as a schema inside an applicator, and
     * marked whole as written around a nested DTO. The fold is re-entered wherever its class's reference
     * stood — over the decoded array below a container, and over a built DTO under a union, which only
     * the marked schema judges by its payload view instead of skipping it. Over an array the mark is moot.
     *
     * @param array<string, mixed> $fold
     * @return array<string, mixed>
     */
    public function interpreterRecursiveFold(array $fold): array
    {
        $filtered = $this->filterInterpreterConstraints(
            constraints: $fold,
            allowScalarKeywords: true,
            belowContainer: true,
            insideApplicator: true,
        );

        return $filtered === [] ? [] : $this->markedAroundANestedDto(schema: $filtered, evenTypeAlone: true);
    }

    /**
     * Keeps only the Symfony-mode keywords that need the callback path. Supported scalar / count /
     * regex constraints are intentionally removed here so the callback does not duplicate
     * attribute-based violations.
     *
     * `$unmaterializedProperties` names the class properties typed `mixed`: nothing materializes
     * under them, so an `allOf` there has no nested DTO to check it and is the callback's, exactly as
     * it is below a container.
     *
     * `$aroundNestedDtoProperties` names the class properties held as a built class whose schema
     * references that class with keywords beside the reference (`propertiesBesideTheirReferencedClass()`):
     * no attribute and no class checks those, so they are kept whole and marked for the interpreter.
     * `$requiredCheckedOnInput` names, per such property, the `required` names the mode checks on the
     * raw input already (yii3's `yii3UndeclaredRequiredRule()`): the interpreter leaves them out
     * (`withoutRequiredNames()`).
     *
     * @param array<string, mixed> $constraints
     * @param array<string, true> $forceScalarOnProperties
     * @param array<string, true> $unmaterializedProperties
     * @param array<string, true> $aroundNestedDtoProperties
     * @param array<string, list<string>> $requiredCheckedOnInput property name => required names
     * @return array<string, mixed>
     */
    public function filterInterpreterConstraints(
        array $constraints,
        bool $allowScalarKeywords = false,
        array $forceScalarOnProperties = [],
        bool $isPropertySchema = false,
        bool $belowContainer = false,
        array $unmaterializedProperties = [],
        array $aroundNestedDtoProperties = [],
        array $requiredCheckedOnInput = [],
        bool $insideApplicator = false,
    ): array {
        $context = new ConstraintFilterContext(
            allowScalarKeywords: $allowScalarKeywords,
            forceScalarOnProperties: $forceScalarOnProperties,
            isPropertySchema: $isPropertySchema,
            belowContainer: $belowContainer,
            unmaterializedProperties: $unmaterializedProperties,
            aroundNestedDtoProperties: $aroundNestedDtoProperties,
            requiredCheckedOnInput: $requiredCheckedOnInput,
            insideApplicator: $insideApplicator,
        );
        $constraints = $this->foldScalarAllOfConstraints($constraints);
        $filtered = [];

        foreach ($constraints as $key => $value) {
            // A scalar keyword (`KeywordCoverage::SCALAR_KEYWORDS`) is the interpreter's only where the
            // property's own scalar keywords are: elsewhere a native rule or the class checks it.
            if (KeywordCoverage::isScalarKeyword($key)) {
                if ($allowScalarKeywords) {
                    $filtered[$key] = $value;
                }

                continue;
            }
            $filtered = [...$filtered, ...match ($key) {
                'properties' => $this->keptProperties(key: $key, value: $value, constraints: $constraints, context: $context),
                'prefixItems' => $this->keptPrefixItems(key: $key, value: $value, constraints: $constraints, context: $context),
                'items' => $this->keptItems(key: $key, value: $value, constraints: $constraints, context: $context),
                'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems' => $this->keptKeySubschema(key: $key, value: $value, constraints: $constraints, context: $context),
                'not', 'if', 'then', 'else', 'contains', 'propertyNames', 'contentSchema' => $this->keptSubschema(key: $key, value: $value, constraints: $constraints, context: $context),
                'oneOf', 'anyOf', 'allOf' => $this->keptApplicator(key: $key, value: $value, constraints: $constraints, context: $context),
                'patternProperties', 'dependentSchemas' => $this->keptSchemaMap(key: $key, value: $value, constraints: $constraints, context: $context),
                'dependentRequired' => [$key => $value],
                'required' => $this->keptRequired(key: $key, value: $value, constraints: $constraints, context: $context),
                'const' => [$key => $value],
                'enum' => $this->keptEnum(key: $key, value: $value, constraints: $constraints, context: $context),
                'uniqueItems' => [$key => $value],
                'minProperties', 'maxProperties' => $this->keptPropertyCount(key: $key, value: $value, constraints: $constraints, context: $context),
                // Not an assertion — permission. Dropping it did not relax anything, it made the
                // callback REJECT a null the document allows: `items: {nullable: true}` and its
                // map twin both came back "must be of type string". It belongs with the other
                // annotations, which survive whatever `allowScalarKeywords` says.
                'nullable' => [$key => $value],
                'x-php-instanceof', 'x-openapi-recurse', ConstraintExtractor::FOLD_HELD_BY, 'x-php-raw-object', 'x-php-checked-by-class', ConstraintExtractor::NULL_IS_TYPED, 'x-discriminator-property', 'x-discriminator-php-property', 'x-discriminator-map', 'x-discriminator-branches' => [$key => $value],
                default => [],
            }];
        }

        // The key keywords read a value as an OBJECT only where `type` says so: a decoded `{"0": 1}` is
        // the PHP list `[1]`, and without the type the interpreter took it for a JSON array and skipped
        // `additionalProperties` altogether. The attribute that checks the type does not tell it.
        if (!array_key_exists('type', $filtered) && $this->declaresObjectOnly($constraints['type'] ?? null)) {
            foreach (['additionalProperties', 'unevaluatedProperties', 'patternProperties', 'propertyNames'] as $keyKeyword) {
                if (array_key_exists($keyKeyword, $filtered)) {
                    $filtered['type'] = $constraints['type'];

                    break;
                }
            }
        }

        // minContains / maxContains are modifiers of `contains` — the runtime callback reads them
        // but they carry no meaning on their own, so they only survive next to a kept `contains`.
        if (array_key_exists('contains', $filtered)) {
            foreach (['minContains', 'maxContains'] as $containsModifier) {
                // `2.0` is the integer 2 to JSON Schema; dropped as "not an int", the modifier was gone
                // and `contains` fell back to its default of one match.
                $modifier = $constraints[$containsModifier] ?? null;
                if (is_int($modifier) || (is_float($modifier) && floor($modifier) === $modifier)) {
                    $filtered[$containsModifier] = $constraints[$containsModifier];
                }
            }
        }

        if (is_array($filtered['properties'] ?? null)) {
            $hasAdditionalOrUnevaluated = array_key_exists('additionalProperties', $filtered)
                || array_key_exists('unevaluatedProperties', $filtered);
            if (!$hasAdditionalOrUnevaluated) {
                $hasMeaningfulPropertyConstraints = false;
                foreach ($filtered['properties'] as $schema) {
                    if ($schema !== []) {
                        $hasMeaningfulPropertyConstraints = true;
                        break;
                    }
                }
                if (!$hasMeaningfulPropertyConstraints) {
                    $filtered = array_diff_key($filtered, ['properties' => true]);
                }
            }
        }

        // Symfony and yii3 judge the built object: a branch read as "is that class" (`x-php-instanceof`) or
        // left to a class (`x-php-checked-by-class`) evaluates no names, so an `unevaluatedProperties` beside
        // it refused the very keys that branch's schema evaluates — `{"y": null}` for `allOf: [$ref One,
        // {anyOf: [$ref Four, …]}]` (5.3.4). Not judged there; the closed-object limitation covers it.
        if ($this->evaluatedNamesUnknowable(constraints: $constraints, context: $context) && in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)) {
            $filtered = array_diff_key($filtered, ['unevaluatedProperties' => true]);
        }
        if (
            array_key_exists('unevaluatedProperties', $filtered)
            && in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)
        ) {
            $applicators = array_intersect_key($filtered, array_flip(['allOf', 'anyOf', 'oneOf', 'if', 'then', 'else', 'dependentSchemas', 'not']));
            if (self::appliesAClassBranch($applicators)) {
                $filtered = array_diff_key($filtered, ['unevaluatedProperties' => true]);
            }
        }

        // `nullable` rides along, it never keeps a subschema alive on its own: it grants permission,
        // it asserts nothing, and a schema holding only permissions has nothing for the callback to
        // do. Without this the callback was emitted for classes that needed none — measured, the
        // symfony corpus grew five hundred lines of interpreter that would never report anything.
        if ($filtered !== [] && array_diff(array_keys($filtered), self::INTERPRETER_ANNOTATION_KEYWORDS) === []) {
            return [];
        }

        return $filtered;
    }

    /**
     * What of `properties` the interpreter judges: each property's schema filtered on its own, kept
     * whole and marked where it is written around a built class.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptProperties(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        if (!is_array($value)) {
            return $kept;
        }
        $kept[$key] = [];
        foreach ($value as $name => $schema) {
            // A name that reads as an integer (`7`) is an int key of the map.
            $name = (string)$name;
            // A BOOLEAN entry is that property's entire schema: `false` admits no value,
            // `true` constrains nothing. Only the array arm existed, so `false` was
            // dropped and the property went unchecked.
            if (is_bool($schema)) {
                $kept[$key][$name] = $schema;

                continue;
            }
            if (is_array($schema) && array_key_exists($name, $context->aroundNestedDtoProperties)) {
                $aroundSchema = $this->filterInterpreterConstraints(
                    constraints: $schema,
                    allowScalarKeywords: true,
                    isPropertySchema: true,
                );
                $kept[$key][$name] = $this->markedAroundANestedDto($this->withoutRequiredNames(
                    schema: $aroundSchema,
                    names: $context->requiredCheckedOnInput[$name] ?? [],
                ));

                continue;
            }
            if (is_array($schema)) {
                $filteredProperty = $this->filterInterpreterConstraints(
                    constraints: $schema,
                    allowScalarKeywords: $context->allowScalarKeywords || array_key_exists($name, $context->forceScalarOnProperties),
                    isPropertySchema: true,
                    belowContainer: $context->belowContainer || array_key_exists($name, $context->unmaterializedProperties),
                );
                // Inside `not`, `if` or a union the property's value may be a built class, which
                // knows nothing of this subschema: judged through its payload, not skipped as the
                // class's own — skipped, `not: {properties: {a: {type: integer}}}` took a built `a`
                // for an integer and refused it (5.3.4).
                $kept[$key][$name] = $context->insideApplicator
                    ? $this->markedAroundANestedDto(schema: $filteredProperty, evenTypeAlone: true)
                    : $filteredProperty;
            }
        }

        return $kept;
    }

    /**
     * `prefixItems`, member by member: a container's members are the interpreter's whole.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptPrefixItems(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        if (!is_array($value)) {
            return $kept;
        }
        $kept[$key] = [];
        foreach ($value as $schema) {
            // `[]` is the EMPTY schema — the one that accepts everything — so collapsing a
            // `false` member into it opened the very position the document closed. `true`
            // really is the empty schema, which is why only `false` needs saying.
            if (is_bool($schema)) {
                $kept[$key][] = $schema === false ? false : [];

                continue;
            }
            $member = is_array($schema)
                ? $this->filterInterpreterConstraints(
                    constraints: $schema,
                    allowScalarKeywords: true,
                    belowContainer: true,
                )
                : [];
            $kept[$key][] = $context->insideApplicator && $member !== []
                ? $this->markedAroundANestedDto(schema: $member, evenTypeAlone: true)
                : $member;
        }

        return $kept;
    }

    /**
     * `items`: every keyword of an item is the interpreter's, a boolean closes the tuple.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptItems(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        if (is_array($value)) {
            // Every keyword of an item is the callback's: Symfony mode emits no
            // `Assert\All` with a bound in it — the callback owns a scalar item's `type`,
            // and a bound beside it would ask a value of the wrong type about it as well.
            $nested = $this->filterInterpreterConstraints(
                constraints: $value,
                allowScalarKeywords: true,
                belowContainer: true,
            );
            // Inside `not`, `if` or a union an item may be a built class as well: judged through its
            // payload, not skipped as the class's own — `if: {items: {type: integer}}` took a list
            // of built objects for integers (5.3.4).
            if ($context->insideApplicator && $nested !== []) {
                $nested = $this->markedAroundANestedDto(schema: $nested, evenTypeAlone: true);
            }
            if ($nested !== []) {
                $kept[$key] = $nested;
            }
        } elseif (is_bool($value)) {
            // A BOOLEAN subschema, which is what closes a tuple: `prefixItems` names the
            // members and `items: false` says there are no others. Only the array arm
            // existed, so `false` fell through and was dropped — the emitted constraints
            // carried `prefixItems` and nothing else, and both modes that read this filter
            // accepted a tuple with extra elements while runtime mode rejected it. The
            // three keys below have had this arm all along, for the same reason.
            $kept[$key] = $value;
        }

        return $kept;
    }

    /**
     * The subschema of `additionalProperties`, `unevaluatedProperties` or `unevaluatedItems`, judged whole.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptKeySubschema(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        if (is_array($value)) {
            $nested = $this->filterInterpreterConstraints(
                constraints: $value,
                allowScalarKeywords: true,
                belowContainer: true,
            );
            if ($nested !== []) {
                $kept[$key] = $context->insideApplicator
                    ? $this->markedAroundANestedDto(schema: $nested, evenTypeAlone: true)
                    : $nested;
            }
        } elseif (is_bool($value)) {
            $kept[$key] = $value;
        }

        return $kept;
    }

    /**
     * An in-place subschema (`not`, `if`, `then`, `else`) or a container's (`contains`, `propertyNames`,
     * `contentSchema`): nothing materializes under it, so it is judged whole.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptSubschema(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        if (is_array($value)) {
            // `belowContainer: true`, and for the same reason the container keys pass it:
            // nothing materializes under any of these, so an `allOf` here has no class to
            // check it and must reach the interpreter. Without it the flag was lost at the
            // first hop and Symfony emitted `{}` for a branch carrying `required` and bounds
            // — measured against runtime, which kept them, on all four keys.
            $nested = $this->filterInterpreterConstraints(
                constraints: $value,
                allowScalarKeywords: true,
                belowContainer: true,
                insideApplicator: in_array($key, ['not', 'if', 'then', 'else'], true),
            );
            if ($nested !== []) {
                $kept[$key] = $nested;
            }
        } elseif (is_bool($value)) {
            // The seven keys above are the direct siblings of `items`, which got this arm
            // in 2.15.36 while they were left behind. A boolean is a legal subschema in
            // every one of them — `not: true` forbids every value, `then: false` makes a
            // matched condition fatal — and dropping it left the keyword doing nothing.
            $kept[$key] = $value;
        }

        return $kept;
    }

    /**
     * A union or an `allOf`: the branches the interpreter judges, those left to a class kept as
     * `x-php-checked-by-class`, and only a shadow of an `allOf` its classes check.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptApplicator(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        // Property-level anyOf uses AtLeastOneOf; object allOf uses the nested DTO
        // cascade. Plain allOf fragments that could not be folded retain independent
        // assertions here. Below a container no attribute or child DTO covers them.
        // …unless an `unevaluated*` beside it has to know which branches MATCHED: what a
        // matching branch evaluates counts, and only the interpreter can tell which did.
        // `AtLeastOneOf` answers the keyword itself, so the branches travel whole for that.
        if (
            $key === 'anyOf'
            && !$context->allowScalarKeywords
            && !array_key_exists('unevaluatedProperties', $constraints)
            && !array_key_exists('unevaluatedItems', $constraints)
        ) {
            return $kept;
        }
        if ($key === 'allOf' && $this->allOfLeftToItsClasses(allOf: $value, context: $context)) {
            // The nested DTO checks these branches, but an `unevaluated*` beside them still
            // needs what they EVALUATED: keep that shadow, every subschema `true`.
            if (
                is_array($value)
                && (array_key_exists('unevaluatedProperties', $constraints) || array_key_exists('unevaluatedItems', $constraints))
            ) {
                $kept[$key] = array_map(fn(mixed $branch): mixed => $this->evaluationShadow($branch), $value);
            }
            return $kept;
        }
        if (!is_array($value)) {
            return $kept;
        }
        $branches = [];
        $checkedByClassBranches = [];
        foreach ($value as $branch) {
            // A boolean branch is not noise. `oneOf: [true, {type: string}]` refuses every
            // string — `true` matches it as well, so TWO branches match and `oneOf` wants
            // exactly one — and dropping the `true` reversed that verdict. In `allOf` a
            // `false` branch makes the whole keyword unsatisfiable.
            if (is_bool($branch)) {
                $branches[] = $branch;

                continue;
            }
            if (!is_array($branch)) {
                continue;
            }
            $nested = $this->filterInterpreterConstraints(
                constraints: $branch,
                allowScalarKeywords: true,
                // yii3 holds a union as the decoded array and builds no branch's class, so an
                // `allOf` inside a `oneOf` / `anyOf` branch has no nested DTO to check it: the
                // branch kept only `type: object` and matched every object — `{}` for `oneOf:
                // [{allOf: [Two, Four]}, One]` was refused as matching twice (5.3.4). Symfony
                // builds ONE member, so a branch's `allOf` left to the branch's class was judged by
                // nothing whenever another member was built: `oneOf: [$ref One, {allOf: [{required:
                // [y]}]}]` took `{"a": 1}` as matching both. Judged here over what was built, it says
                // what the class would.
                belowContainer: $context->belowContainer
                    || ($key !== 'allOf' && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3)
                    || ($key !== 'allOf' && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY),
                insideApplicator: true,
            );
            // Symfony: an object branch whose `allOf` was left to the class it hydrates into is
            // that class's to judge as a whole: `{type: object, allOf: [{required: [hyena]}]}`
            // kept only `type: object`, matched every object, and a `oneOf` refused each value of
            // the other branch as matching twice. Judged like the same branch without the `type`.
            // A scalar branch has no class: its `allOf` is judged where it is kept.
            $allOfLeftToClass = $key !== 'allOf'
                && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY
                && ($branch['type'] ?? null) === 'object'
                && is_array($branch['allOf'] ?? null)
                && $branch['allOf'] !== []
                && !array_key_exists('allOf', $nested);
            if ($nested !== [] && !$allOfLeftToClass) {
                $branches[] = $nested;
            } elseif ($key !== 'allOf') {
                // Filtered to nothing, a `oneOf`/`anyOf` branch is still an alternative: the
                // class it hydrates into checks it. Dropped, the union shrank to its other
                // branches and refused the very object this one admits — `oneOf: [{type:
                // string}, {allOf: [object, object]}]` refused every object. It stays as a
                // branch nobody here can judge, typed where its type is known.
                $checkedByClassBranches[] = count($branches);
                $shadowType = $this->interpreterShadowType($branch);
                $branches[] = ['x-php-checked-by-class' => true, ...($shadowType === null ? [] : ['type' => $shadowType])];
            }
        }
        // Only a union with a branch the interpreter judges is emitted at all: one made of
        // undecidable branches alone says nothing, as before.
        if ($branches !== [] && count($checkedByClassBranches) < count($branches)) {
            $kept[$key] = $branches;
        }

        return $kept;
    }

    /**
     * A map of subschemas (`patternProperties`, `dependentSchemas`), entry by entry.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptSchemaMap(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        if (!is_array($value)) {
            return $kept;
        }
        $kept[$key] = [];
        foreach ($value as $name => $schema) {
            // A name that reads as an integer (`7`) is an int key of the map.
            $name = (string)$name;
            // `dependentSchemas: {a: false}` says an object carrying `a` is invalid — the
            // boolean IS the dependent schema, and skipping it said nothing at all.
            if (is_bool($schema)) {
                $kept[$key][$name] = $schema;

                continue;
            }
            if (is_array($schema)) {
                // No class is built for what these judge: a value under a pattern stays the decoded value, and a
                // dependent schema reads the object it stands on, the property values in it held as they came
                // (5.4.0). Left to its classes, the `allOf` of `{$ref: Wrap}` under `patternProperties`, `Wrap`
                // holding an `allOf` child, judged nothing and a child without its required key passed. A value
                // that is a built class all the same — a declared property a pattern also matches — checks itself.
                $nested = $this->filterInterpreterConstraints(
                    constraints: $schema,
                    allowScalarKeywords: true,
                    belowContainer: true,
                    insideApplicator: $key === 'dependentSchemas',
                );
                if ($nested !== []) {
                    $kept[$key][$name] = $nested;
                } elseif ($key === 'patternProperties' && (array_key_exists('additionalProperties', $constraints) || array_key_exists('unevaluatedProperties', $constraints))) {
                    // A pattern whose schema checks nothing here still evaluates its keys: dropped,
                    // `additionalProperties: false` refused every `x1` the pattern takes (5.3.4).
                    $kept[$key][$name] = true;
                }
            }
        }
        if ($kept[$key] === []) {
            $kept = array_diff_key($kept, [$key => true]);
        }

        return $kept;
    }

    /**
     * `required`, where no constructor enforces it.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptRequired(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        // At the CLASS level the constructor enforces it: a required property is a
        // parameter without a default, so repeating it in the callback would only
        // double-report. Inside a property's schema nothing does when that schema stayed a
        // map — an object constraining only its keys never becomes a DTO. Where it did
        // become one, the emitted `isGeneratedOpenApiDtoObject()` guard skips the value
        // here and lets the nested class report for itself.
        if (is_array($value) && ($context->allowScalarKeywords || $context->isPropertySchema)) {
            $kept[$key] = $value;
        }

        return $kept;
    }

    /**
     * `enum`, where no attribute checks it as JSON does.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptEnum(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        if ($context->allowScalarKeywords || $this->schemaClassifier->declaresNull($constraints) || $this->enumRequiresJsonEquality($constraints)) {
            $kept[$key] = $value;
        }

        return $kept;
    }

    /**
     * `minProperties` / `maxProperties`, where no `Count` attribute measures them.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function keptPropertyCount(string $key, mixed $value, array $constraints, ConstraintFilterContext $context): array
    {
        $kept = [];
        // On a PROPERTY these two become `#[Assert\Count]`, so the callback must not repeat
        // them. On the CLASS ITSELF there is no attribute that counts an object's own keys —
        // `Assert\Count` measures an array-typed value, not the DTO — so dropping them left
        // the keyword enforced by nothing. Measured 2026-08-31: Symfony was the one mode
        // accepting an object with too few properties once the other four refused it.
        if ($context->allowScalarKeywords || (!$context->isPropertySchema && !$context->belowContainer)) {
            $kept[$key] = $value;
        }

        return $kept;
    }

    /**
     * Whether an `allOf` is left to the classes it cascades into: above a container, no `false` branch, no
     * fragment the class merge kept apart, and nothing but branches a nested DTO checks.
     */
    private function allOfLeftToItsClasses(mixed $allOf, ConstraintFilterContext $context): bool
    {
        if ($context->belowContainer) {
            return false;
        }
        if (!is_array($allOf)) {
            return true;
        }
        // A `false` branch is not something a nested DTO can check: it makes the whole `allOf`
        // unsatisfiable, and the class it would cascade into does not exist — `allOf: [true,
        // false]` types the property `mixed`. Left to the cascade, the branch was checked by
        // nothing and every value passed; it goes to the interpreter below like a plain one.
        if (in_array(false, $allOf, true)) {
            return false;
        }
        // A fragment the class merge kept apart (`DtoParts::JUDGED_HERE`) has no class to check it.
        if (array_filter($allOf, static fn(mixed $branch): bool => is_array($branch) && ($branch[DtoParts::JUDGED_HERE] ?? false) === true) !== []) {
            return false;
        }

        return !$this->allOfHasPlainBranches($allOf);
    }

    /**
     * Whether the names an `allOf` left to its classes evaluates are beyond the shadow kept for an
     * `unevaluated*` beside it. A shadow keeps the names a branch evaluates for certain; what an `anyOf` /
     * `oneOf` / `if` / reference inside it evaluates depends on which part matched, and the shadow has none
     * of it — `{"y": null}` for `allOf: [$ref One, {anyOf: [$ref Four, …]}]` beside
     * `unevaluatedProperties: false` was refused for its `y` (5.3.4).
     *
     * @param array<string, mixed> $constraints
     */
    private function evaluatedNamesUnknowable(array $constraints, ConstraintFilterContext $context): bool
    {
        $allOf = $constraints['allOf'] ?? null;
        if (
            !is_array($allOf)
            || !$this->allOfLeftToItsClasses(allOf: $allOf, context: $context)
            || (!array_key_exists('unevaluatedProperties', $constraints) && !array_key_exists('unevaluatedItems', $constraints))
        ) {
            return false;
        }
        // …and what a branch's fold applies to the value: a class that reaches itself is read off its fold.
        $branchesJson = (string)json_encode([$allOf, $this->foldsAppliedBy($allOf)]);
        foreach (['"anyOf"', '"oneOf"', '"if"', '"dependentSchemas"', '"$ref"', '"x-php-schema-of"', '"x-php-instanceof"'] as $matchDependent) {
            if (str_contains($branchesJson, $matchDependent)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The properties held as a built class whose schema REFERENCES that very class and says more beside
     * the reference: `{allOf: [$ref Coral], required: [bee]}` or `{$ref: Coral, not: {…}}`, typed Coral.
     * What stands beside the reference is the use site's — Coral checks its own schema and never heard
     * of it — so the interpreter judges it against Coral's payload view. A property whose class was
     * written FROM its schema (an inline object, an `allOf` with an inline part) is not one: that class
     * owns every keyword there. Nor is a reference to a union, whose branches are its own.
     *
     * @param array<string, mixed> $classSchema the class schema the constraints are extracted from
     * @param array<int, SchemaProperty> $properties the class's properties, typed as rendered
     * @return array<string, true>
     */
    public function propertiesBesideTheirReferencedClass(array $classSchema, array $properties, string $className): array
    {
        $rawProperties = is_array($classSchema['properties'] ?? null) ? $classSchema['properties'] : [];
        $around = [];
        foreach ($properties as $property) {
            $rawSchema = $rawProperties[$property['openApiName']] ?? null;
            $ref = is_array($rawSchema) ? $this->shapes->referenceOrSingleRefAllOf($rawSchema) : null;
            // A discriminated union with a scalar member, written here or named: no class holds its tag to
            // the mapping, its dispatch does — judged against the built member's payload, not skipped as
            // the member's own.
            $union = $ref === null ? $rawSchema : $this->shapes->localSchemaDefinitionForRef($ref);
            if (is_array($union) && NestedContainerValidation::isDiscriminatedValueUnion($union)) {
                $around[$property['openApiName']] = true;

                continue;
            }
            if ($ref === null) {
                continue;
            }
            $referenced = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
            // A union is no built class: its member is, and the union's own branches are what the
            // enclosing schema judges it by already (`validateOpenApiApplicatorsAroundDto()`).
            if (
                array_key_exists($referenced, $this->view->dtoSchemas())
                && !$this->inheritance->rendersAsUnionInterface($referenced)
                && PhpEmission::shortClassName(ltrim($property['type'], '?')) === $referenced
            ) {
                $around[$property['openApiName']] = true;
            }
        }

        return $around;
    }

    /**
     * The use-site schema around a built class without the `required` names the mode checks on the
     * raw input already. Those are the names the class does not declare: its payload view
     * (`toOpenApiValidationPayload()`) holds only declared properties, so such a name always looked
     * absent there — `{allOf: [$ref Shape], required: [paw]}`, Shape without `paw`, refused every
     * payload that sent it.
     *
     * @param array<string, mixed> $schema
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private function withoutRequiredNames(array $schema, array $names): array
    {
        if ($names === [] || !is_array($schema['required'] ?? null)) {
            return $schema;
        }
        $required = array_values(array_filter(
            array: $schema['required'],
            callback: static fn(mixed $name): bool => !in_array($name, $names, true),
        ));
        $kept = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword !== 'required') {
                $kept[$keyword] = $value;
            }
        }

        return $required === [] ? $kept : [...$kept, 'required' => $required];
    }

    /**
     * A use-site schema marked, with every subschema below it, as written around a built class (see
     * `AROUND_NESTED_DTO_MARKER`): a branch that reaches into a nested class — `oneOf: [{properties:
     * {walrus: {properties: {crane: {minimum: 5}}}}}]`, `walrus` a built Fox — is the use site's too, and
     * Fox's own check knows nothing of `crane`'s bound there. A use-site schema holding nothing but its
     * `type` says nothing the built object can fail, so it stays as it was — and so does one that is
     * nothing but the reference itself, folded (`x-openapi-recurse`, a class reaching itself): the built
     * object is that class and checks itself. Marked, every object of a `{child: $ref Probe}` chain
     * walked the whole chain below it again — quadratic in the nesting, and each error once per
     * ancestor (5.3.14).
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function markedAroundANestedDto(array $schema, int $depth = 0, bool $evenTypeAlone = false): array
    {
        if ($schema === [] || $depth >= 64 || ($depth === 0 && !$evenTypeAlone && array_diff(array_keys($schema), self::KEYWORDS_OF_A_BARE_CLASS_REFERENCE) === [])) {
            return $schema;
        }
        $marked = [];
        foreach ($schema as $keyword => $value) {
            if (!is_array($value)) {
                $marked[$keyword] = $value;

                continue;
            }
            $marked[$keyword] = match (true) {
                in_array($keyword, ['properties', 'patternProperties', 'dependentSchemas', 'prefixItems', 'oneOf', 'anyOf', 'allOf'], true) => array_map(
                    callback: fn(mixed $child): mixed => is_array($child) ? $this->markedAroundANestedDto(schema: $child, depth: $depth + 1) : $child,
                    array: $value,
                ),
                in_array($keyword, ['items', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'contains', 'not', 'if', 'then', 'else'], true) => $this->markedAroundANestedDto(
                    schema: $value,
                    depth: $depth + 1,
                ),
                default => $value,
            };
        }

        return [...$marked, self::AROUND_NESTED_DTO_MARKER => true];
    }

    /**
     * Whether every branch is a plain fragment — a value assertion, no reference, object or union —
     * counting a branch that is an `allOf` of plain fragments as the fragments it nests.
     *
     * @param array<mixed> $branches
     */
    public function allOfHasPlainBranches(array $branches, int $depth = 0): bool
    {
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return false;
            }
            $nested = $branch['allOf'] ?? null;
            if (is_array($nested) && $nested !== [] && $depth < 8) {
                $beside = [];
                foreach ($branch as $key => $value) {
                    if ($key !== 'allOf') {
                        $beside[(string)$key] = $value;
                    }
                }
                if (!$this->inheritance->canFlattenAllOfPropertyItem($beside) || !$this->allOfHasPlainBranches($nested, $depth + 1)) {
                    return false;
                }

                continue;
            }
            if (!$this->inheritance->canFlattenAllOfPropertyItem($branch)) {
                return false;
            }
        }

        return true;
    }
}
