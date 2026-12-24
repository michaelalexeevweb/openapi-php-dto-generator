<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\PropertyDetails;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistryReads;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaKinds;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use RuntimeException;

/**
 * The Laravel validator rules a property gets, shared by laravel and laravel-data: the rule list of
 * the property and of its items, the rule spec each keyword is written as, and the nested `a.b.*`
 * paths an object, list or free-form value expands into — with the plan and template variables the
 * nested rules are rendered from.
 *
 * What these rules cannot say goes to the interpreter, which `LaravelValidationRules` decides; it asks
 * this class, never the other way round. Made per run, see `DtoGenerator::beginRun()`.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class LaravelPropertyRules
{
    /**
     * The classes a property hands its validation to, see `laravelComposedTargets()`; null until asked,
     * new with every run.
     *
     * @var array<string, true>|null
     */
    private ?array $laravelComposedTargetCache = null;

    /** @var array<string, bool> */
    private array $laravelNestedPathsCache = [];

    /**
     * Each class's `laravelNestedValidationPlan()`, built once per run: the reachability walks ask it of
     * every class below every class, and rebuilt each time a chain of N inline objects cost N^4 (5.4.0).
     *
     * @var array<string, array{rules: list<array{suffix: string, rules: string}>, objectPaths: list<string>, scalarPaths: array<string, string>, freeFormPaths: list<string>, children: list<array{class: string, suffix: string}>}>
     */
    private array $laravelNestedPlanCache = [];

    /** @var array<string, bool> see `laravelPlanReachesItself()` */
    private array $laravelPlanReachesItselfCache = [];

    /**
     * The deepest `.*` HOP the dotted rules reach: `field.*` is hop 1, `field.*.*` is hop 2.
     *
     * A guard against a pathological schema, not a limit anyone reaches — but both halves count in the
     * same unit on purpose, because they have to agree exactly:
     *
     *  - when only the rule generator had a limit, the coverage test kept recursing to the bottom and
     *    reported the keywords down there as "a rule covers this". Neither half then enforced them —
     *    measured on a list nested twelve deep, runtime rejected the out-of-range value and Laravel
     *    accepted it;
     *  - when the two counted from different places, the hops in between were claimed by BOTH, and the
     *    sweep showed Laravel reporting one mistake twice at depths 8 and 9.
     */
    public const int LARAVEL_MAX_DOTTED_RULE_HOP = 9;

    /**
     * The most nested-DTO rule paths one property may expand to. A nested DTO's rules are inlined per
     * PATH, so a DTO two paths reach is written twice, and a chain of schemas each naming the two before
     * it grows like Fibonacci: twenty of them ended in a PHP out-of-memory fatal after eight seconds.
     */
    private const int LARAVEL_NESTED_RULE_LIMIT = 20_000;

    /**
     * How many containers below a property the raw-body walkers (`type: object` paths, free-form
     * paths) follow the inlined schema. A self-reference is inlined as `[]` and stops the walk by
     * itself; the limit is the guard for a document that nests that deep on purpose.
     */
    public const int LARAVEL_SHAPE_PATH_DEPTH = 16;

    /**
     * The most class properties the path walkers (nested rules, `type: object`, scalar, free-form, list
     * and map paths) may visit below one class. Each walks the class's property tree path by path, a class
     * two paths reach once per path: classes each naming the next three times made 3^N paths, and twelve
     * of them held the generator for minutes (5.3.14).
     */
    private const int LARAVEL_PATH_TREE_LIMIT = 100_000;

    /** @var array<string, true> classes whose property tree fits {@see LARAVEL_PATH_TREE_LIMIT} */
    private array $laravelPathTreesFitting = [];

    private int $laravelNestedRuleBudget = 0;

    private int $laravelNestedRuleDepth = 0;

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly SchemaRegistryView $view,
        private readonly PhpEmission $emission,
        private readonly SchemaRegistryReads $registry,
        private readonly UnionModel $unions,
        private readonly PropertyDetails $details,
        private readonly TypeResolver $types,
        private readonly SchemaClassifier $schemaClassifier,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly InterpreterConstraintFilter $constraintFilter,
        private readonly DtoParts $parts,
    ) {
    }

    /**
     * The rules for one property, in the ARRAY form — never a pipe string: a `|` inside a `regex`
     * pattern would split the rule list.
     *
     * `required` vs `sometimes` is where PATCH semantics come from: `sometimes` means "validate only
     * if the key is present", and `validated()` then returns only the keys the payload carried, which
     * is what `isXxxProvided()` reads.
     *
     * @param SchemaProperty $property
     * @param bool $patternAsRule whether the property is the class's OWN, see `laravelSchemaRuleSpec()`
     * @return array<int, string> each entry is already PHP source (a quoted rule or a `Rule::` call)
     */
    public function laravelRulesForProperty(array $property, bool $patternAsRule): array
    {
        return $this->laravelRuleSpecFor($property, $patternAsRule)['rules'];
    }

    /**
     * The constraint view both halves of this mode read.
     *
     * `allOf` of scalar fragments is FOLDED first, reusing what Symfony mode does (P3): the emitted
     * interpreter has no `allOf` branch for that shape either, because folding is the correct answer —
     * `allOf: [{type: string}, {minLength: 3}]` describes one string with a length, not a composition.
     * Without this the rules saw no type and no bounds, and the parity suite caught it.
     *
     * @param SchemaProperty $property
     * @return array<string, mixed>
     */
    public function laravelConstraintsFor(array $property): array
    {
        return $this->laravelFoldScalarAllOfDeeply($property['constraints'] ?? []);
    }

    /**
     * The same folding at every depth: `items: {allOf: [{type: string}, {minLength: 3}]}` describes one
     * string member, and the parity suite found that folding only the top level left it unchecked.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function laravelFoldScalarAllOfDeeply(array $schema): array
    {
        $folded = $this->constraintFilter->foldScalarAllOfConstraints($schema);

        $result = [];
        foreach ($folded as $keyword => $value) {
            if (!is_array($value)) {
                $result[$keyword] = $value;
                continue;
            }

            if ($keyword === 'items' || $keyword === 'additionalProperties' || $keyword === 'contains') {
                $result[$keyword] = $this->laravelFoldScalarAllOfDeeply($value);
                continue;
            }

            if ($keyword === 'properties') {
                $nested = [];
                foreach ($value as $name => $propertySchema) {
                    $nested[$name] = is_array($propertySchema)
                        ? $this->laravelFoldScalarAllOfDeeply($propertySchema)
                        : $propertySchema;
                }
                $result[$keyword] = $nested;
                continue;
            }

            $result[$keyword] = $value;
        }

        return $result;
    }

    /**
     * Whether the SCHEMA declares the property nullable — which is not what `$property['nullable']`
     * says. The walker sets that flag for every OPTIONAL property too, because the other modes need
     * somewhere to put "absent" and use `null` for it (`$nullable = $nullableBySchema || !$isRequired`).
     *
     * Reading the flag instead of the document is a bug with a history: it emitted a `nullable` rule for
     * every optional property, and `sometimes` already covers an absent key — so all `nullable` added
     * was permission to send a null the schema never allowed (fixed 2026-08-11). laravel-data mode asks
     * the same question of its property TYPE, where `null` and `Optional` are separate union members, so
     * the predicate lives here instead of inside its one caller.
     *
     * @param SchemaProperty $property
     */
    public function laravelSchemaDeclaresNullable(array $property): bool
    {
        // For a REQUIRED property the flag is unambiguous: it is `$nullableBySchema || !$isRequired`, and
        // the second half is false, so the flag IS the document. This is the only reading that covers a
        // nullable `$ref` — its constraint map carries no `type`, so the keyword check below cannot see
        // it, and a required nullable nested DTO was typed non-nullable until this branch existed.
        if ($this->unions->propertyIsRequiredOnInput($property)) {
            return $property['nullable'] === true;
        }

        $constraints = $this->laravelConstraintsFor($property);
        $declaredType = $constraints['type'] ?? null;

        // The walker's own reading of the document as well: a `oneOf` / `anyOf` member with
        // `nullable: true` admits null for the union, and the keywords on the property say nothing
        // of it — an optional `oneOf: [{type: number, nullable: true}, {type: string}]` was typed
        // without `null`, and an explicit null was a TypeError in laravel-data's constructor.
        return ($property['schemaNullable'] ?? false) === true
            || ($constraints['nullable'] ?? null) === true
            || (is_array($declaredType) && in_array('null', $declaredType, true));
    }

    /**
     * The rules for one property AND the keywords they actually enforce.
     *
     * The second half matters as much as the first: the interpreter is pruned by what the rules
     * consumed, and a static "these are covered" list was wrong for every keyword the translator
     * silently skips — `exclusiveMinimum`, `dependentRequired`, a format Laravel has no rule for. The
     * parity suite caught all three at once (17 disagreements against runtime mode).
     *
     * @param SchemaProperty $property
     * @param bool $patternAsRule whether the property is the class's OWN, see `laravelSchemaRuleSpec()`
     * @return array{rules: array<int, string>, consumed: array<int, string>}
     */
    public function laravelRuleSpecFor(array $property, bool $patternAsRule): array
    {
        $constraints = $this->laravelConstraintsFor($property);
        $nullable = $this->laravelSchemaDeclaresNullable($property);

        // OpenAPI `required` means "the key is there". Laravel's `required` means "present and NOT
        // EMPTY": it rejects null, `""`, `[]` and `{}`. Those are all legal values for a required
        // property, so the faithful translation is `present` — the key must exist, its value is the
        // type rules' business. Measured through the real validator against runtime mode:
        // `{"s":""}`, `{"list":[]}`, `{"map":{}}` and `{"child":null}` were all rejected under
        // `required` while the other two modes accepted them.
        // A readOnly property is required OF A RESPONSE, never of a request. `present` here demanded
        // that the client send a server-owned field, so it is `sometimes` like any optional key.
        $rules = [$this->unions->propertyIsRequiredOnInput($property) ? "'present'" : "'sometimes'"];
        $consumed = ['required'];
        // `allowEmptyValue: false`: `?q=` is a mistake, refused as runtime refuses it — a string took it (5.3.3).
        if (($property['inQuery'] ?? false) === true && ($property['allowEmptyValue'] ?? null) === false) {
            $rules[] = "'filled'";
        }

        // ONLY when the schema says so. Optional is not nullable: `sometimes` already covers the
        // absent key, while a key that IS there carrying `null` is a value the schema never allowed.
        // Laravel skips a non-implicit rule for an absent attribute but not for a present null, so
        // dropping `nullable` is exactly what makes `{"tags": null}` fail its `array` rule — which is
        // the runtime verdict. Adding it for every optional property accepted null everywhere.
        if ($nullable) {
            $rules[] = "'nullable'";
            $consumed[] = 'nullable';
        }

        if ($this->laravelIsUploadedFileProperty($property)) {
            $rules[] = "'file'";

            return ['rules' => $rules, 'consumed' => [...$consumed, 'type', 'format']];
        }

        $enumClass = $this->laravelEnumClass($property);
        // A nullable INLINE enum goes to the interpreter: its member list decides whether null is one
        // of them, which `nullable` + `Rule::enum()` cannot say. A nullable `$ref` enum has no inline
        // list to hand over, so `Rule::enum()` stays its only member check.
        if ($enumClass !== null && (!$nullable || !array_key_exists('enum', $constraints))) {
            // `Rule::enum()` pins the backing type AND the members in one first-party rule; the
            // generated enum is the single source of the allowed values.
            // Fully qualified: a nested or inlined rule names an enum of ANOTHER namespace (a shared
            // file's), which a short name resolved into the wrong one — "class not found", a 500 on
            // the first `rules()` call. The emitted file turns it into an import.
            // The facade is spelled out too, for the same reason one level up: a document may own a
            // `Rule` class in this namespace. The emitted file imports it as `Rule`, or under an alias
            // when that short name is taken.
            if ($this->laravelEnumIsIntBacked($enumClass)) {
                $rules[] = "'integer'";
            }
            $rules[] = sprintf('\Illuminate\Validation\Rule::enum(\%s::class)', $this->laravelEnumFqcn($enumClass));

            return ['rules' => $rules, 'consumed' => [...$consumed, 'type', 'enum']];
        }

        $schemaSpec = $this->laravelSchemaRuleSpec(
            schema: $constraints,
            phpType: $property['type'],
            patternAsRule: $patternAsRule,
        );

        return [
            'rules' => [...$rules, ...$schemaSpec['rules']],
            'consumed' => [...$consumed, ...$schemaSpec['consumed']],
        ];
    }

    /**
     * Rules for the properties of a nested DTO, keyed by the dotted path Laravel expects
     * (`author.name`, `tags.*.name`). Without this the nested payload would be typed but never
     * validated: Laravel has no `#[Assert\Valid]` cascade, the rule set is one flat map.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $visitedClasses guards a self-referential schema
     * @return array<string, array<int, string>>
     */
    public function laravelNestedRules(array $property, array $visitedClasses = []): array
    {
        $nestedClass = $this->unions->laravelDtoClass($property);
        $itemClass = $this->unions->laravelDtoItemClass($property);

        if ($nestedClass !== null) {
            $prefix = $this->laravelPathSegment($property['openApiName']);
        } elseif ($itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass)) {
            $prefix = $this->laravelPathSegment($property['openApiName']) . '.*';
            $nestedClass = $itemClass;
        } else {
            return [];
        }

        if (in_array($nestedClass, $visitedClasses, true)) {
            // A cycle cannot be expressed as a finite rule map; the nested class validates itself
            // when the application composes its rules().
            return [];
        }
        if ($this->laravelNestedRuleDepth === 0) {
            $this->laravelNestedRuleBudget = self::LARAVEL_NESTED_RULE_LIMIT;
        }
        $visitedClasses[] = $nestedClass;
        $this->laravelNestedRuleDepth++;
        try {
            return $this->laravelNestedRulesBelow(
                property: $property,
                nestedClass: $nestedClass,
                prefix: $prefix,
                visitedClasses: $visitedClasses,
            );
        } finally {
            $this->laravelNestedRuleDepth--;
        }
    }

    /**
     * @param SchemaProperty $property
     * @param array<int, string> $visitedClasses
     * @return array<string, array<int, string>>
     */
    private function laravelNestedRulesBelow(array $property, string $nestedClass, string $prefix, array $visitedClasses): array
    {
        $rules = [];
        foreach ($this->types->getSchemaProperties($nestedClass) as $nestedProperty) {
            if (--$this->laravelNestedRuleBudget < 0) {
                throw new RuntimeException(sprintf(
                    'Laravel rules for property "%s" expand to more than %d nested paths: the nested DTOs reach one another along too many paths to inline. Use --mode=runtime or symfony for this document, or flatten the schema chain.',
                    $property['openApiName'],
                    self::LARAVEL_NESTED_RULE_LIMIT,
                ));
            }
            $path = $prefix . '.' . $this->laravelPathSegment($nestedProperty['openApiName']);
            // A nested property is never the class's own: its pattern is the interpreter's.
            $nestedRules = $this->laravelRulesForProperty($nestedProperty, false);

            // A nested property's PRESENCE is not expressible as a rule, so the interpreter owns it.
            // Both candidates were measured and both were wrong:
            //   - `present`/`required` fire even when the parent is null, so `{"child": null}` was
            //     rejected for a missing `child.id` that cannot exist;
            //   - `required_with:child` / `present_with:child` fire whenever the parent KEY is there,
            //     null included, so the same payload still failed — and `required_with` additionally
            //     rejects a legal null value, being "present and not empty".
            // The remaining rules are safe to keep: Laravel skips a non-implicit rule (`integer`,
            // `string`, `regex`, …) for an attribute that is not present.
            $nestedRules = array_values(array_filter(
                array: $nestedRules,
                callback: static fn(string $rule): bool => $rule !== "'present'" && $rule !== "'sometimes'",
            ));

            if ($nestedRules !== []) {
                $rules[$path] = $nestedRules;
            }
            foreach ($this->laravelItemRulesForProperty($nestedProperty) as $itemPath => $itemRules) {
                $rules[$prefix . '.' . $itemPath] = $itemRules;
            }
            foreach ($this->laravelNestedRules($nestedProperty, $visitedClasses) as $deepPath => $deepRules) {
                $rules[$prefix . '.' . $deepPath] = $deepRules;
            }
        }

        return $rules;
    }

    /**
     * An ITEM's rules: its schema's, and `nullable` first when that schema admits null. At the
     * property level presence decides that; an item has no presence, so `[null, "a"]` against
     * `type: [string, null]` failed the item's `string` rule.
     *
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    private function laravelItemRules(array $schema): array
    {
        $rules = $this->laravelRulesForSchema($schema);

        return $rules !== [] && $this->schemaClassifier->declaresNull($schema) ? ["'nullable'", ...$rules] : $rules;
    }

    /**
     * Rules for a subschema, without the presence/nullability half. Shared by the property level and
     * the `items` / map-value level, where presence is meaningless.
     *
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    private function laravelRulesForSchema(array $schema, string $phpType = ''): array
    {
        return $this->laravelSchemaRuleSpec($schema, $phpType)['rules'];
    }

    /**
     * Rules for a subschema plus the keywords they enforce. Shared by the property level and the
     * `items` / map-value level, where presence is meaningless.
     *
     * `pattern` becomes a `regex:` rule only on a property of the class itself (`$patternAsRule`).
     * Anywhere below — a list member, a map value, a nested object's property — the rule sits on a
     * wildcard path (`f.*`, `f.*.name`) or on one a wildcard path shares (a nested class is folded
     * once for every path that reaches it), and Laravel applies a wildcard rule to every member with
     * no way for one member to stop the others. A pattern the regex engine gives up on then burned
     * the whole backtrack limit once per member: ten thousand items held a worker for twenty
     * seconds, refused in the end but at that price. Left unconsumed, the keyword reaches the
     * interpreter, whose walk ends at the first engine failure.
     *
     * @param array<string, mixed> $schema
     * @return array{rules: array<int, string>, consumed: array<int, string>}
     */
    public function laravelSchemaRuleSpec(array $schema, string $phpType = '', bool $patternAsRule = false): array
    {
        // `email`, `regex:` and `multiple_of:` refuse a value of any other type, where the keyword says
        // nothing about it: `{"format": "email"}` must pass `12`. Only what `type` pins becomes a rule;
        // the rest is left unconsumed, so the interpreter applies it to its own type.
        $schema = $this->parts->withoutKeywordsTheTypeDoesNotPin(schema: $schema, phpType: $phpType);
        $rules = [];
        $consumed = [];
        $type = $schema['type'] ?? null;
        $type = is_array($type) ? $this->laravelSoleNonNullType($type) : $type;

        // A generated backed enum or a DateTimeImmutable is already the type; `string` on top of it
        // would fail against the hydrated object exactly as it did in Symfony mode (see G1).
        $isObjectValued = str_contains($phpType, 'DateTimeImmutable') || $this->laravelLooksLikeClassType($phpType);

        $typeRule = match ($type) {
            'string' => $isObjectValued ? null : "'string'",
            'integer' => "'integer'",
            // Lenient on every target, never Laravel 12.21's `:strict`: a form field sends `"1"` and `"5"`,
            // and a class another document `--ref`s may arrive as JSON in one document and as a form in
            // the other. `withValidator()` reads the JSON types from the raw body, per request.
            'number' => "'numeric'",
            'boolean' => "'boolean'",
            // `list` alone: it is `is_array() && array_is_list()`, so `array` beside it only doubled
            // the message for a scalar — "must be an array" and "must be a list" for one mistake. A
            // JSON object is `array` only — the object-vs-list distinction is the interpreter's job.
            'array' => "'list'",
            'object' => "'array'",
            // A `$ref` to a generated DTO carries no `type` of its own, and without one `"x"` passed
            // `rules()` and then broke `fromValidated()` with a TypeError — a 500 for a bad request.
            // An enum or a date is a scalar on the wire and is left alone.
            // A union interface with a scalar branch too: the union accepts the scalar, the property is
            // typed as the interface, and a scalar let through broke `fromValidated()`. A union of
            // objects alone refuses a scalar itself, and the rule beside it said so a second time.
            null => $this->laravelIsNestedDtoType($phpType) && !$this->laravelIsUnionOfObjects($phpType) ? "'array'" : null,
            default => null,
        };
        if ($typeRule !== null) {
            $rules[] = $typeRule;
            $consumed[] = 'type';
        }

        // Only on a string: every rule `laravelFormatRule()` returns refuses any other value, while a
        // `format` ignores one (JSON Schema 2020-12 §7.1) — `{type: integer, format: uuid}` refused
        // `5`. Elsewhere the interpreter takes the keyword and reads it for strings alone.
        if (array_key_exists('format', $schema) && is_string($schema['format']) && $type === 'string') {
            $formatRule = $this->laravelFormatRule($schema['format']);
            if ($formatRule !== null) {
                $rules[] = $formatRule;
                $consumed[] = 'format';
                // Every rule `laravelFormatRule()` returns refuses a non-string, so `type: string` is
                // enforced even where the `string` rule itself was suppressed — which is the case for
                // a DateTimeImmutable property, whose date-time rule would otherwise be reported
                // ALONGSIDE the interpreter's own "must be of type string" — see the "date-time + not"
                // case in `LaravelRulesEnforcementTest::overlapProvider()`.
                if ($typeRule === null) {
                    $consumed[] = 'type';
                }
            }
        }

        // `min:`/`max:` mean length, value or count depending on the type rule beside them. Without a
        // pinned scalar type the rule is ambiguous, so it is not emitted at all.
        $boundsSubject = match ($type) {
            'string' => 'length',
            'integer', 'number' => 'value',
            'array', 'object' => 'count',
            default => null,
        };
        if ($boundsSubject === 'length') {
            $bounds = $this->laravelBoundSpec($schema, 'minLength', 'maxLength');
            $rules = [...$rules, ...$bounds['rules']];
            $consumed = [...$consumed, ...$bounds['consumed']];
        } elseif ($boundsSubject === 'value') {
            $bounds = $this->laravelBoundSpec($schema, 'minimum', 'maximum');
            $rules = [...$rules, ...$bounds['rules']];
            $consumed = [...$consumed, ...$bounds['consumed']];
        } elseif ($boundsSubject === 'count') {
            foreach ([['minItems', 'maxItems'], ['minProperties', 'maxProperties']] as [$minKey, $maxKey]) {
                $bounds = $this->laravelBoundSpec($schema, $minKey, $maxKey);
                $rules = [...$rules, ...$bounds['rules']];
                $consumed = [...$consumed, ...$bounds['consumed']];
            }
        }

        if ($patternAsRule && array_key_exists('pattern', $schema) && is_string($schema['pattern']) && $this->interpreter->patternCompiles($schema['pattern'])) {
            // Array form + explicit delimiters: a pattern containing `|` must not split the list.
            $rules[] = $this->emission->phpStringLiteral('regex:' . DtoSchemaKeywords::delimitPattern($schema['pattern']));
            $consumed[] = 'pattern';
        }

        if (array_key_exists('multipleOf', $schema) && (is_int($schema['multipleOf']) || is_float($schema['multipleOf']))) {
            // A JSON number past the float range (`1e400`) decodes to INF, `numeric` takes it, and
            // `multiple_of` then throws `MathException` — a 500 for any client that sends one. The guard
            // refuses it first, and `bail` keeps `multiple_of` from ever seeing it (or anything a rule
            // before it already refused).
            $rules[] = "'bail'";
            $rules[] = "static function (string \$attribute, mixed \$value, \\Closure \$fail): void { if (is_float(\$value) && !is_finite(\$value)) { \$fail('validation.numeric')->translate(); } }";
            $rules[] = sprintf("'multiple_of:%s'", $this->laravelNumberLiteral($schema['multipleOf']));
            $consumed[] = 'multipleOf';
        }

        // const and inline enum need JSON equality; Rule::in coerces scalars and loses structures.

        return ['rules' => $rules, 'consumed' => $consumed];
    }

    /**
     * Whether `field.*` reaches exactly the members `$keyword` (`items` / `additionalProperties`) judges.
     * It reaches EVERY member, so it does not where the schema names some of them itself: `items`
     * beside `prefixItems` judges only the positions past the tuple, and `additionalProperties` beside
     * `properties` / `patternProperties` only the keys they leave over. Emitted there, a rule refused
     * `[-75, "a"]` of `prefixItems: [{type: integer}], items: {type: string}` at position 0, and
     * `{"ibis": true}` of `{ibis: boolean}` beside `additionalProperties: {type: integer}`. The
     * interpreter, which tells the members apart, keeps that keyword whole instead.
     *
     * @param array<string, mixed> $schema
     */
    public function laravelWildcardReaches(array $schema, string $keyword): bool
    {
        if (!is_array($schema[$keyword] ?? null)) {
            return false;
        }
        if ($keyword === 'items') {
            return !$this->details->hasPrefixItems($schema);
        }
        foreach (['properties', 'patternProperties'] as $keysKeyword) {
            if (is_array($schema[$keysKeyword] ?? null) && $schema[$keysKeyword] !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rules for the members of a list or the values of a map, keyed by the wildcard path Laravel
     * expects (`tags.*`). A DTO-valued item is validated by ITS OWN `rules()`, so nothing is emitted
     * for it here — the application composes the two, which is also how Laravel's own nested
     * validation works.
     *
     * @param SchemaProperty $property
     * @return array<string, array<int, string>>
     */
    public function laravelItemRulesForProperty(array $property): array
    {
        // A `mixed` value may be a list or an object, and `field.*` reaches the members of both: an
        // untyped `items` refused the values of an object it says nothing about, an untyped
        // `additionalProperties` the members of a list and the keys `properties` declares. Each keyword
        // ignores the other shape, which only the interpreter can tell apart.
        if ($property['type'] === 'mixed') {
            return [];
        }

        $constraints = $this->laravelConstraintsFor($property);
        $itemSchema = null;

        if ($this->laravelWildcardReaches($constraints, 'items')) {
            $itemSchema = $constraints['items'];
        } elseif ($this->laravelWildcardReaches($constraints, 'additionalProperties')) {
            $itemSchema = $constraints['additionalProperties'];
        }

        $itemClass = $this->unions->laravelDtoItemClass($property);

        // A DTO-valued item is expanded by `laravelNestedRules()` into dotted paths instead. `distinct`
        // over object items is not expressible either — Laravel compares scalars — so it is reported.
        // `distinct` compares scalars, so uniqueItems over object items belongs to the interpreter
        // (`laravelUnconsumedKeywords()` picks it up, through `laravelInterpreterSchemaFor()`).
        if ($itemClass !== null) {
            if ($this->unions->laravelIsEnumClass($itemClass)) {
                if (!$this->laravelItemEnumIsRuleChecked($property)) {
                    return [];
                }

                // The same rule a scalar enum property gets. Left to the interpreter, the members were
                // compared strictly, so `?levels[]=2` — a query value is always a string — was refused
                // by an int-backed enum that lists 2.
                $enumRule = sprintf('\Illuminate\Validation\Rule::enum(\%s::class)', $this->laravelEnumFqcn($itemClass));

                $itemRules = $this->laravelEnumIsIntBacked($itemClass) ? ["'integer'", $enumRule] : [$enumRule];
                // A scalar keyword beside the members (`minLength`, `minimum`, `pattern`) is the item's
                // rule as well: the interpreter is told the item rules cover it, so left out here it was
                // checked nowhere and `["a"]` passed `minLength: 2`. The type rule is the enum's own.
                if (is_array($itemSchema)) {
                    foreach ($this->laravelRulesForSchema($itemSchema) as $keywordRule) {
                        if (!in_array($keywordRule, ["'string'", "'integer'", "'numeric'", "'boolean'"], true)) {
                            $itemRules[] = $keywordRule;
                        }
                    }
                }

                return [
                    $this->laravelPathSegment($property['openApiName']) . '.*' => $this->laravelItemsNullable($property)
                        ? ["'nullable'", ...$itemRules]
                        : $itemRules,
                ];
            }

            // The item ITSELF must be an object. With no rule on `f.*` a string or a null item reached
            // `fromValidated()` — which skipped it, so `["x"]` hydrated to `[]` without a word.
            return [
                $this->laravelPathSegment($property['openApiName']) . '.*' => $this->laravelItemsNullable($property)
                    ? ["'nullable'", "'array'"]
                    : ["'array'"],
            ];
        }

        $rules = is_array($itemSchema) ? $this->laravelItemRules($itemSchema) : [];

        // `uniqueItems` is NOT emitted as `distinct`, and that is measured rather than assumed. The rule
        // works — but it reports per offending ELEMENT, so one duplicated pair produced TWO
        // `validation.distinct` messages where every other mode reports the array's single violation
        // once. The keyword stays with the interpreter, which already owned it for object items because
        // `distinct` cannot compare those: one owner, one message, the same sentence in all five modes.
        //
        // The cost is the native translatable string for the scalar case, and it is the right trade here:
        // a rule that is right about WHETHER and wrong about HOW MANY breaks the invariant every
        // `InterpreterMessageParityTest` case exists to protect.

        $itemPath = $this->laravelPathSegment($property['openApiName']) . '.*';
        $paths = $rules === [] ? [] : [$itemPath => $rules];

        // The item's own PROPERTIES, where it is an object no class was generated for: `items: {allOf:
        // [{type: object, properties: …}], nullable: true}` folds into such an object. The prune counts
        // them as covered by a rule, so without these `[{"walrus": 5}]` passed both halves.
        if (is_array($itemSchema) && $this->laravelWildcardReaches($constraints, 'items')) {
            foreach ($this->laravelObjectPropertyRules($itemSchema, $itemPath, 2) as $propertyPath => $propertyRules) {
                $paths[$propertyPath] = $propertyRules;
            }
        }

        // And a container INSIDE the container. Laravel's dotted paths go as deep as the schema does;
        // stopping at one `.*` said `matrix.*` is an array and then checked its members with nothing —
        // while `laravelUnconsumedKeywords()` was already pruning those keywords from the interpreter
        // on the grounds that a rule covered them. Two halves that disagreed; the rules were the half
        // that was missing.
        foreach ($this->laravelDeepItemRules($itemSchema, $itemPath) as $deepPath => $deepRules) {
            $paths[$deepPath] = $deepRules;
        }

        return $paths;
    }

    /**
     * The `x.*.*` rules and deeper: one entry per container level the schema declares.
     *
     * @param array<string, mixed>|null $schema the container whose items these are
     * @return array<string, array<int, string>>
     */
    private function laravelDeepItemRules(?array $schema, string $pathPrefix, int $hop = 2): array
    {
        // `$hop` is the hop the path about to be built would occupy, counted the way
        // `LARAVEL_MAX_DOTTED_RULE_HOP` counts — the caller starts at 2 because it has already emitted
        // `field.*` itself.
        if ($schema === null || $hop > self::LARAVEL_MAX_DOTTED_RULE_HOP) {
            return [];
        }

        $nested = match (true) {
            $this->laravelWildcardReaches($schema, 'items') => $schema['items'],
            $this->laravelWildcardReaches($schema, 'additionalProperties') => $schema['additionalProperties'],
            default => null,
        };
        if ($nested === null) {
            return [];
        }

        $path = $pathPrefix . '.*';
        $rules = $this->laravelItemRules($nested);
        $paths = $rules === [] ? [] : [$path => $rules];

        // The item's own PROPERTIES, where it is an object no class was generated for — a `$ref` two
        // containers deep, inlined into the constraints by
        // `NestedContainerValidation::inlineNestedContainerValidation()`. Without these the prune took
        // `properties` away from the interpreter (a rule covers them) while no rule reached them, so
        // `tagRows.*.*.id` below its `minimum` was accepted by both halves.
        //
        // `present`/`sometimes` are dropped for the same reason `laravelNestedRules()` drops them: a
        // nested property's PRESENCE is not expressible as a rule — both candidates fire when the
        // parent is absent or null — so `required` stays with the interpreter.
        foreach ($this->laravelObjectPropertyRules($nested, $path, $hop + 1) as $propertyPath => $propertyRules) {
            $paths[$propertyPath] = $propertyRules;
        }

        foreach ($this->laravelDeepItemRules($nested, $path, $hop + 1) as $deepPath => $deepRules) {
            $paths[$deepPath] = $deepRules;
        }

        return $paths;
    }

    /**
     * The rules of an object's own properties under `$path`, and of the containers below them, for an
     * object no class was generated for.
     *
     * @param array<array-key, mixed> $object
     * @param int $hop the hop of the containers below these properties
     * @return array<string, array<int, string>>
     */
    private function laravelObjectPropertyRules(array $object, string $path, int $hop): array
    {
        $paths = [];
        $properties = $object['properties'] ?? null;
        foreach (is_array($properties) ? $properties : [] as $propertyName => $propertySchema) {
            // A name that reads as an integer (`7`) is an int key of the map.
            $propertyName = (string)$propertyName;
            if (!is_array($propertySchema)) {
                continue;
            }

            // `nullable` the way an item gets it: a dotted path has no presence to decide that, so
            // `[{"colour": null}]` against `colour: {type: string, nullable: true}` failed `string`.
            $propertyPath = $path . '.' . $propertyName;
            $propertyRules = array_values(array_filter(
                array: $this->laravelItemRules($propertySchema),
                callback: static fn(string $rule): bool => $rule !== "'present'" && $rule !== "'sometimes'",
            ));
            if ($propertyRules !== []) {
                $paths[$propertyPath] = $propertyRules;
            }

            foreach ($this->laravelDeepItemRules($propertySchema, $propertyPath, $hop) as $p => $r) {
                $paths[$p] = $r;
            }
        }

        return $paths;
    }

    /**
     * `min:`/`max:` for a bound Laravel can express, and the keywords those rules consume.
     *
     * Inclusive bounds only: `min:` has no exclusive spelling, so an `exclusiveMinimum` stays with the
     * interpreter. The 3.0 `minimum: 3, exclusiveMinimum: true` reaches here already written as
     * `exclusiveMinimum: 3` (`SchemaNormalizer`), so it is never mistaken for an inclusive `minimum`.
     *
     * @param array<string, mixed> $schema
     * @return array{rules: array<int, string>, consumed: array<int, string>}
     */
    private function laravelBoundSpec(array $schema, string $minKey, string $maxKey): array
    {
        $rules = [];
        $consumed = [];
        // Laravel casts numeric values to strings before comparing their size. PHP's precision
        // setting rounds floats there, so numeric bounds on non-integer values stay in the callback.
        $type = $schema['type'] ?? null;
        $type = is_array($type) ? $this->laravelSoleNonNullType($type) : $type;
        if ($minKey === 'minimum' && $type !== 'integer') {
            return ['rules' => [], 'consumed' => []];
        }

        $min = $schema[$minKey] ?? null;
        $max = $schema[$maxKey] ?? null;

        if (is_int($min) || is_float($min)) {
            $rules[] = sprintf("'min:%s'", $this->laravelNumberLiteral($min));
            $consumed[] = $minKey;
        }
        if (is_int($max) || is_float($max)) {
            $rules[] = sprintf("'max:%s'", $this->laravelNumberLiteral($max));
            $consumed[] = $maxKey;
        }

        return ['rules' => $rules, 'consumed' => $consumed];
    }

    /**
     * The rule of a `format: date-time` string: the emitted interpreter's own reader — the RFC 3339 shape
     * (`RFC3339_DATE_TIME_PATTERN`), then a warning-free parse by one of the four shared patterns — so a
     * plain property, a nullable one and a list item are judged as a union of the same value is.
     *
     * Not `date_format:`. Laravel's rule does not merely parse: it formats the parsed value back and
     * compares the STRING, so it refused every RFC 3339 spelling no format writes back as it came — a
     * lowercase `z`, the unknown local offset `-00:00` (§4.3), and a fraction of one, two, four or five
     * digits (`.u` writes six, `.v` three) — while the interpreter took all three inside a union. It also
     * formatted `+25:00` back unchanged and needed a `not_regex` beside it; the shape refuses that offset.
     * The error stays `validation.date_format` with the format its message used to name, and like every
     * rule `laravelFormatRule()` returns it refuses a non-string.
     *
     * A fraction past the six digits PHP's `u` reads is cut to six before the patterns are tried, as the
     * interpreter and the hydrator's `new DateTimeImmutable()` cut it: RFC 3339 sets no limit, and
     * `.1234567Z` was refused.
     */
    private function laravelDateTimeRule(): string
    {
        $rule = <<<'PHP'
            static function (string $attribute, mixed $value, \Closure $fail): void { if (is_string($value) && preg_match(%s, $value) === 1) { $value = (string)preg_replace('/(\.\d{6})\d+/', '$1', $value); foreach (['Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s.up', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) { if (\DateTimeImmutable::createFromFormat($format, $value) !== false && \DateTimeImmutable::getLastErrors() === false) { return; } } } $fail('validation.date_format')->translate(['format' => 'Y-m-d\TH:i:sP']); }
            PHP;

        return sprintf($rule, $this->emission->phpStringLiteral(SchemaInterpreterRenderer::RFC3339_DATE_TIME_PATTERN));
    }

    /**
     * The rule of a `format: date` string: its digits, then the day read in UTC, as
     * `DtoSchemaKeywords::isValidDateFormat()` reads it. Not `date_format:Y-m-d`: Laravel parses that
     * in the process zone, and a day the zone skipped as a whole (`2011-12-30` in Pacific/Apia) rolled
     * into the next and was refused there alone. A calendar day has no zone. The error stays
     * `validation.date_format`, and like every rule `laravelFormatRule()` returns it refuses a non-string.
     */
    private function laravelDateRule(): string
    {
        return <<<'PHP'
            static function (string $attribute, mixed $value, \Closure $fail): void { if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) { $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC')); if ($date !== false && $date->format('Y-m-d') === $value) { return; } } $fail('validation.date_format')->translate(['format' => 'Y-m-d']); }
            PHP;
    }

    /**
     * Formats Laravel has a rule for. Everything else (`hostname`, `byte`, `duration`,
     * `json-pointer`, `uri-template`, `idn-*`, `regex`) is an interpreter job — see M2.
     */
    private function laravelFormatRule(string $format): ?string
    {
        return match ($format) {
            'email', 'idn-email' => "'email'",
            'uuid' => "'uuid'",
            // `uri` is the interpreter's: Laravel's `url` knows web schemes only, and refused `urn:…`. So is
            // `url`, which reads as `uri` in every mode (5.3.5).
            'ipv4' => "'ipv4'",
            'ipv6' => "'ipv6'",
            'date' => $this->laravelDateRule(),
            'date-time', 'datetime' => $this->laravelDateTimeRule(),
            default => null,
        };
    }

    private function laravelNumberLiteral(int|float $value): string
    {
        if (is_int($value)) {
            return (string)$value;
        }

        $rendered = json_encode($value);

        return is_string($rendered) ? $rendered : (string)$value;
    }

    /**
     * @param array<int, mixed> $types
     */
    private function laravelSoleNonNullType(array $types): ?string
    {
        $nonNull = [];
        foreach ($types as $type) {
            if (is_string($type) && $type !== 'null') {
                $nonNull[] = $type;
            }
        }

        // `type: [string, integer]` pins nothing, so no type rule and no bounds: `min:` would silently
        // change meaning between the two branches.
        return count($nonNull) === 1 ? $nonNull[0] : null;
    }

    /**
     * @param array<int, string> $rules
     */
    public function laravelRulesLiteral(array $rules): string
    {
        return $rules === [] ? '[]' : 'self::withOpenApiBlankStrings([' . implode(', ', $rules) . '])';
    }

    /**
     * Whether a generated enum is int-backed. `Rule::enum()` alone asks `tryFrom()`, which PHP feeds a
     * float by truncating it: `1.5` passed as the case 1 and was hydrated as 1. `integer` beside it
     * accepts `1.0` — the integer 1 in JSON — and refuses a real fraction.
     */
    private function laravelEnumIsIntBacked(string $enumClass): bool
    {
        return ($this->view->enumSchemas()[PhpEmission::shortClassName($enumClass)]['type'] ?? null) === 'int';
    }

    /**
     * @param SchemaProperty $property
     */
    public function laravelEnumClass(array $property): ?string
    {
        $base = $this->unions->laravelBaseTypeName($property['type']);

        return $base !== null && $this->unions->laravelIsEnumClass($base) ? $base : null;
    }

    /**
     * Whether the container's items admit null: `array<?X>` or `array<string, ?X>`.
     *
     * @param SchemaProperty $property
     */
    public function laravelItemsNullable(array $property): bool
    {
        return preg_match('/^\??array<(?:[A-Za-z_][A-Za-z0-9_]*,\s*)?\?/', $property['type']) === 1;
    }

    /**
     * A property name as ONE segment of a Laravel path. Laravel reads every `.` of a rule key as a step
     * into a nested array, and `\.` as a literal dot — so `invoice.note` validates the key the client
     * sent rather than `{"invoice": {"note": …}}`.
     */
    public function laravelPathSegment(string $openApiName): string
    {
        return str_replace('.', '\.', $openApiName);
    }

    private function laravelEnumFqcn(string $enumClass): string
    {
        $short = PhpEmission::shortClassName($enumClass);
        $namespace = $this->view->enumNamespaces()[$short] ?? $this->view->baseNamespace();

        return ltrim($namespace . '\\' . $short, '\\');
    }

    private function laravelIsNestedDtoType(string $phpType): bool
    {
        $base = $this->unions->laravelBaseTypeName($phpType);

        return $base !== null && array_key_exists($base, $this->view->dtoSchemas()) && !$this->unions->laravelIsEnumClass($base);
    }

    /**
     * A `oneOf`/`anyOf` component whose branches are all objects (or the null schema): the union's own
     * check already refuses a scalar.
     */
    private function laravelIsUnionOfObjects(string $phpType): bool
    {
        $schema = $this->view->dtoSchemas()[$this->unions->laravelBaseTypeName($phpType) ?? ''] ?? [];
        $branches = $schema['oneOf'] ?? $schema['anyOf'] ?? null;
        if (!is_array($branches) || $branches === [] || array_key_exists('properties', $schema)) {
            return false;
        }
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return false;
            }
            $ref = $branch['$ref'] ?? null;
            $type = $branch['type'] ?? null;
            $isObject = is_string($ref)
                ? $this->laravelIsNestedDtoType(PhpEmission::shortClassName($this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: null)))
                : $type === 'object' || in_array($type, ['null', ['null']], true);
            if (!$isObject) {
                return false;
            }
        }

        return true;
    }

    private function laravelLooksLikeClassType(string $phpType): bool
    {
        $base = $this->unions->laravelBaseTypeName($phpType);

        return $base !== null
            && (array_key_exists($base, $this->view->dtoSchemas()) || $this->unions->laravelIsEnumClass($base));
    }

    /**
     * An uploaded file: `format: binary` resolves to `UploadedFile`, and the resolved TYPE is what has
     * to be consulted — the format keyword itself is pruned from the constraints precisely because the
     * type already carries it.
     *
     * @param SchemaProperty $property
     */
    public function laravelIsUploadedFileProperty(array $property): bool
    {
        return PhpEmission::shortClassName(ltrim($property['type'], '?')) === 'UploadedFile';
    }

    /**
     * The allOf pattern: an object base with a discriminator whose variants `allOf` it. Generated as a
     * class of its own it was a type no variant belonged to — a property typed with it could not hold
     * a variant, and a body bound to it lost every field a variant adds. It is the interface the
     * variants implement instead, as in Symfony mode, and hydration picks the variant by the
     * discriminator. laravel-data makes it the abstract morph base its variants extend, as it does for a
     * `oneOf` — kept a plain class there, a property typed with it hydrated the base and dropped every
     * field a variant adds.
     */
    public function laravelIsAllOfDiscriminatorBase(string $className): bool
    {
        return in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)
            && $this->parts->isAllOfDiscriminatorBase($className);
    }

    /**
     * Where the VALUE schema of a container belongs: `additionalProperties` for a map, `items` for a
     * list. The emitted walk reads the two through different branches.
     *
     * @param SchemaProperty $property
     */
    public function laravelContainerValueKey(array $property): string
    {
        return ($property['isMap'] ?? null) === true ? 'additionalProperties' : 'items';
    }

    /**
     * Whether the items of an enum-valued container are checked by `Rule::enum()` on `field.*`. A
     * nullable INLINE enum stays with the interpreter, as it does for a property: its member list
     * decides whether null is one of them, which `nullable` + `Rule::enum()` cannot say.
     *
     * @param SchemaProperty $property
     */
    public function laravelItemEnumIsRuleChecked(array $property): bool
    {
        if (!$this->laravelItemsNullable($property)) {
            return true;
        }

        $items = $this->laravelConstraintsFor($property)[$this->laravelContainerValueKey($property)] ?? null;

        return !is_array($items) || !array_key_exists('enum', $items);
    }

    /**
     * Every path whose schema is `type: object` — a map, a free-form object or a nested DTO — including
     * the ones inside nested DTOs and array items (`author.meta`, `rows.*`, `rows.*.meta`).
     *
     * Read from the SCHEMA, not from the emitted rules: a nested DTO has no `array` rule at all (the PHP
     * type already says it), so a rule-driven version of this missed exactly the DTO-shaped objects —
     * where `[1,2]` used to hydrate an object with every key absent.
     *
     * Laravel has no rule that can tell a JSON object from a JSON array (both decode to a PHP array), so
     * these paths are checked against the raw body, from `withValidator()`.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $visitedClasses guards a self-referential schema
     * @return array<int, string>
     */
    public function laravelObjectShapePaths(array $property, string $prefix, array $visitedClasses = [], bool $recurse = true): array
    {
        $segment = $this->laravelPathSegment($property['openApiName']);
        $path = $prefix === '' ? $segment : $prefix . '.' . $segment;
        $constraints = $this->laravelConstraintsFor($property);
        $nestedClass = $this->unions->laravelDtoClass($property);
        $itemClass = $this->unions->laravelDtoItemClass($property);
        $itemDtoClass = $itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass) ? $itemClass : null;

        $paths = [];
        // `Shade|string` too: an array there can only be the class, so a JSON list is refused as one —
        // not beside an `array` member, where the list is the other member.
        if (
            $nestedClass !== null
            || $this->laravelSchemaIsObject($constraints)
            || ($this->parts->unionClassBesideScalars($property['type']) !== null && !$this->parts->unionHasArrayMember($property['type']))
            || $this->laravelUnionAdmitsObjectButNoArray($constraints)
        ) {
            $paths[] = $path;
        }

        // A list of objects, and a map whose VALUES are objects, share the wildcard path.
        $items = is_array($constraints['items'] ?? null) ? $constraints['items'] : null;
        $values = is_array($constraints['additionalProperties'] ?? null) ? $constraints['additionalProperties'] : null;
        // An item or value union of an object and a scalar too, as on the property: decoded, `[2]`
        // satisfied the object member.
        $isObject = fn(?array $schema): bool => $schema !== null
            && ($this->laravelSchemaIsObject($schema) || $this->laravelUnionAdmitsObjectButNoArray($schema));
        if (
            $itemDtoClass !== null
            || ($property['type'] !== 'mixed' && ($isObject($items) || $isObject($values)))
        ) {
            $paths[] = $path . '.*';
        }
        // Further down — `items.items`, `additionalProperties.items`, an inline item's own properties —
        // from the inlined schema: no class names those levels. `[[[1]]]` was taken as the object two
        // lists down and written back as `[[{"0":1}]]`.
        if ($property['type'] !== 'mixed') {
            foreach ([$items, $values] as $childSchema) {
                if ($childSchema === null) {
                    continue;
                }
                $nestedPaths = $this->laravelNestedObjectShapePaths(
                    schema: $childSchema,
                    path: $path . '.*',
                    // A class one level down is walked below, with its unions and member guards.
                    walkProperties: $itemDtoClass === null,
                    depth: 1,
                );
                foreach ($nestedPaths as $nestedPath) {
                    $paths[] = $nestedPath;
                }
            }
        }

        // Each member of a discriminated union, at the union's own path: `{"kind": "cat", "bag": [2]}`
        // reached a cat's `type: object` property unasked. A member's paths sit behind a segment that
        // names its tag (`pet.{kind=cat}.bag`), which the raw check walks past only when the body's
        // tag selects that member: two members may spell one name as an object and as a list, and a
        // dog's list `bag` was refused as the cat's object.
        $discriminated = $recurse ? $this->laravelDiscriminatedMembers($property, $nestedClass) : null;
        foreach ($discriminated['members'] ?? [] as $tagValue => $memberClass) {
            if (in_array($memberClass, $visitedClasses, true)) {
                continue;
            }
            $memberPath = $path . '.' . $this->laravelMemberGuardSegment(
                propertyName: $discriminated['propertyName'] ?? '',
                tagValue: (string)$tagValue,
            );
            foreach ($this->types->getSchemaProperties($memberClass) as $childProperty) {
                foreach ($this->laravelObjectShapePaths($childProperty, $memberPath, [...$visitedClasses, $memberClass]) as $childPath) {
                    $paths[] = $childPath;
                }
            }
        }

        $recurseClass = $nestedClass ?? $itemDtoClass;
        if (!$recurse || $recurseClass === null || in_array($recurseClass, $visitedClasses, true)) {
            return array_values(array_unique($paths));
        }

        $visitedClasses[] = $recurseClass;
        $childPrefix = $nestedClass !== null ? $path : $path . '.*';
        foreach ($this->types->getSchemaProperties($recurseClass) as $childProperty) {
            foreach ($this->laravelObjectShapePaths($childProperty, $childPrefix, $visitedClasses) as $childPath) {
                $paths[] = $childPath;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * The `type: object` paths BELOW one container value whose schema is `$schema`, at `$path`: its
     * items, its map values and — where `$walkProperties` — its own properties, at any depth.
     *
     * @param array<array-key, mixed> $schema
     * @return list<string>
     */
    private function laravelNestedObjectShapePaths(array $schema, string $path, bool $walkProperties, int $depth): array
    {
        if ($depth > self::LARAVEL_SHAPE_PATH_DEPTH) {
            return [];
        }

        $children = [];
        foreach (['items', 'additionalProperties'] as $keyword) {
            $childSchema = $schema[$keyword] ?? null;
            if (is_array($childSchema) && $childSchema !== []) {
                $children[] = ['path' => $path . '.*', 'schema' => $childSchema];
            }
        }
        $properties = $schema['properties'] ?? null;
        $composed = array_intersect(['allOf', 'anyOf', 'oneOf'], array_keys($schema)) !== [];
        if ($walkProperties && !$composed && is_array($properties)) {
            foreach ($properties as $name => $childSchema) {
                if (is_array($childSchema) && $childSchema !== []) {
                    $children[] = ['path' => $path . '.' . $this->laravelPathSegment((string)$name), 'schema' => $childSchema];
                }
            }
        }

        $paths = [];
        foreach ($children as $child) {
            if ($this->laravelSchemaIsObject($child['schema']) || $this->laravelUnionAdmitsObjectButNoArray($child['schema'])) {
                $paths[] = $child['path'];
            }
            $nestedPaths = $this->laravelNestedObjectShapePaths(
                schema: $child['schema'],
                path: $child['path'],
                walkProperties: true,
                depth: $depth + 1,
            );
            foreach ($nestedPaths as $nestedPath) {
                $paths[] = $nestedPath;
            }
        }

        return $paths;
    }

    /**
     * The paths of free-form values below a property: an untyped property, the members of a `type:
     * object` that names none (`{type: object}`, `additionalProperties: true`), the items of a `type:
     * array` that names none — in nested classes and further containers too. No rule reaches inside
     * them, and the decoded body has lost which of their arrays were JSON objects: `withValidator()`
     * puts those back from the raw body.
     *
     * @param SchemaProperty $property
     * @param list<string> $visitedClasses guards a self-referential schema
     * @return list<string>
     */
    public function laravelFreeFormPaths(array $property, string $prefix, array $visitedClasses, int $depth): array
    {
        $segment = $this->laravelPathSegment($property['openApiName']);
        $path = $prefix === '' ? $segment : $prefix . '.' . $segment;
        $constraints = $this->laravelConstraintsFor($property);
        if (ltrim($property['type'], '?') === 'mixed') {
            return $this->laravelSchemaIsUntyped($constraints) ? [$path] : [];
        }

        $nestedClass = $this->unions->laravelDtoClass($property);
        $itemClass = $this->unions->laravelDtoItemClass($property);
        $recurseClass = $nestedClass ?? ($itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass) ? $itemClass : null);
        if ($recurseClass === null) {
            return ($property['isShapeUnion'] ?? false) === true ? [] : $this->laravelFreeFormSchemaPaths($constraints, $path, 0);
        }
        if (in_array($recurseClass, $visitedClasses, true) || $depth > self::LARAVEL_SHAPE_PATH_DEPTH) {
            return [];
        }

        $paths = [];
        foreach ($this->types->getSchemaProperties($recurseClass) as $childProperty) {
            $childPaths = $this->laravelFreeFormPaths(
                property: $childProperty,
                prefix: $nestedClass !== null ? $path : $path . '.*',
                visitedClasses: [...$visitedClasses, $recurseClass],
                depth: $depth + 1,
            );
            foreach ($childPaths as $childPath) {
                $paths[] = $childPath;
            }
        }

        return $paths;
    }

    /**
     * `laravelFreeFormPaths()` below a schema no class stands for. A `[]` subschema is where a
     * self-reference was cut off, not a free-form value, and stops the walk.
     *
     * @return list<string>
     */
    private function laravelFreeFormSchemaPaths(mixed $schema, string $path, int $depth): array
    {
        if ($schema === true) {
            return [$path];
        }
        if (!is_array($schema) || $schema === [] || $depth > self::LARAVEL_SHAPE_PATH_DEPTH) {
            return [];
        }
        if ($this->laravelSchemaIsUntyped($schema)) {
            return $depth > 0 ? [$path] : [];
        }
        $type = $schema['type'] ?? null;
        $types = array_values(array_diff(is_array($type) ? $type : [$type], ['null']));
        $structural = array_intersect(['allOf', 'anyOf', 'oneOf', 'not', 'enum', 'const', '$ref', 'x-openapi-recurse'], array_keys($schema));
        if ($structural !== [] || count($types) !== 1) {
            return [];
        }

        $paths = [];
        if ($types[0] === 'object') {
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ($properties as $name => $propertySchema) {
                foreach ($this->laravelFreeFormSchemaPaths($propertySchema, $path . '.' . $this->laravelPathSegment((string)$name), $depth + 1) as $childPath) {
                    $paths[] = $childPath;
                }
            }
            $values = $schema['additionalProperties'] ?? null;
            $describesValues = array_intersect(['patternProperties', 'unevaluatedProperties'], array_keys($schema)) !== [];
            if ($properties === [] && !$describesValues && ($values === null || $values === true)) {
                $paths[] = $path . '.*';
            } elseif (is_array($values)) {
                foreach ($this->laravelFreeFormSchemaPaths($values, $path . '.*', $depth + 1) as $childPath) {
                    $paths[] = $childPath;
                }
            }
        } elseif ($types[0] === 'array') {
            $items = $schema['items'] ?? null;
            $describesItems = array_intersect(['prefixItems', 'unevaluatedItems'], array_keys($schema)) !== [];
            $paths = match (true) {
                $describesItems => [],
                $items === null || $items === true => [$path . '.*'],
                default => $this->laravelFreeFormSchemaPaths($items, $path . '.*', $depth + 1),
            };
        }

        return $paths;
    }

    /**
     * Whether a schema says nothing about the value's type or shape: `{}`, or annotations alone.
     *
     * @param array<array-key, mixed> $schema
     */
    private function laravelSchemaIsUntyped(array $schema): bool
    {
        $shaping = ['type', 'allOf', 'anyOf', 'oneOf', 'not', 'enum', 'const', '$ref', 'x-openapi-recurse', 'properties', 'items', 'additionalProperties', 'patternProperties', 'prefixItems', 'if'];

        return array_intersect($shaping, array_keys($schema)) === [];
    }

    /**
     * The members of a discriminated union a property holds as one value — written inline on the
     * property, or a union component it references — keyed by the tag value that selects each, with
     * the name of the tag property.
     *
     * @param SchemaProperty $property
     * @return array{propertyName: string, members: array<array-key, string>}|null
     */
    private function laravelDiscriminatedMembers(array $property, ?string $nestedClass): ?array
    {
        // The map beside a union laravel mode did not dispatch — laravel-data keeps the `oneOf` too.
        $constraints = $this->laravelConstraintsFor($property);
        $mapping = $constraints['x-discriminator-map'] ?? null;
        $propertyName = $constraints['x-discriminator-property'] ?? null;
        if ($mapping === null && $nestedClass !== null) {
            $definition = $this->view->dtoSchemas()[$nestedClass] ?? [];
            $isUnion = array_key_exists('oneOf', $definition) || array_key_exists('anyOf', $definition);
            $mapping = $isUnion ? ($this->view->discriminatorSchemas()[$nestedClass]['mapping'] ?? null) : null;
            $propertyName = $isUnion ? ($this->view->discriminatorSchemas()[$nestedClass]['propertyName'] ?? null) : null;
        }
        if (!is_string($propertyName) || !is_array($mapping)) {
            return null;
        }
        $members = [];
        foreach ($mapping as $tagValue => $class) {
            $short = PhpEmission::shortClassName((string)$class);
            if (array_key_exists($short, $this->view->dtoSchemas())) {
                // A numeric tag ("1") turns into an int key here, which the guard casts back.
                $members[$tagValue] = $short;
            }
        }

        return $members === [] ? null : ['propertyName' => $propertyName, 'members' => $members];
    }

    /**
     * The path segment that stands for "the member this tag value selects": `{kind=cat}`. It names
     * no property, so the raw check reads it as a condition on the node it reached, and adds nothing
     * to the path an error is reported under. A dot in the name or the value is escaped as one in a
     * property name is.
     */
    private function laravelMemberGuardSegment(string $propertyName, string $tagValue): string
    {
        return '{' . $this->laravelPathSegment($propertyName) . '=' . $this->laravelPathSegment($tagValue) . '}';
    }

    /**
     * Whether a raw-check path walks through a member guard (`laravelMemberGuardSegment()`), so the
     * walker that reads it has to know the segment.
     */
    private function laravelPathHasMemberGuard(string $path): bool
    {
        return preg_match('/(?:^|(?<!\\\)\.)\{[^=]*=.*\}(?:(?<!\\\)\.|$)/', $path) === 1;
    }

    /**
     * Whether a subschema describes an object and NOTHING else. A union that also allows an array is
     * ambiguous by design, so it is left to the interpreter rather than refused here. A `oneOf` /
     * `anyOf` whose every member is an object (or `null`) is one: `anyOf: [{type: object}]` refuses
     * `[1,2]` exactly as `type: object` does. So is an `allOf` with one part that is: every part has to
     * hold, and `allOf: [{type: object}]` in a list item or beside `null` in an `anyOf` took `[1,2]`.
     *
     * @param array<array-key, mixed> $schema
     */
    private function laravelSchemaIsObject(array $schema): bool
    {
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            return array_values(array_filter(
                array: $type,
                callback: static fn(mixed $member): bool => $member !== 'null',
            )) === ['object'];
        }
        if ($type !== null) {
            return $type === 'object';
        }

        $parts = $schema['allOf'] ?? null;
        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_array($part) && $this->laravelSchemaIsObject($part)) {
                return true;
            }
        }

        foreach (['oneOf', 'anyOf'] as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (!is_array($members) || $members === []) {
                continue;
            }
            $objectMembers = 0;
            foreach ($members as $member) {
                if (!is_array($member)) {
                    return false;
                }
                if (($member['type'] ?? null) === 'null') {
                    continue;
                }
                if (!$this->laravelSchemaIsObject($member)) {
                    return false;
                }
                $objectMembers++;
            }

            return $objectMembers > 0;
        }

        return false;
    }

    /**
     * Whether a `oneOf` / `anyOf` has an object member and no member a JSON array could match:
     * `anyOf: [{type: object}, {type: string}]`. Decoded, `[2]` satisfied the object member there, so
     * the raw body is asked instead, as for a plain `type: object`. A member's type is read through
     * its nested `allOf` / `anyOf` / `oneOf` too: `anyOf: [{anyOf: [{type: object}, {type: integer}]}]`
     * refuses `[2]` as the flat spelling does. A member whose type cannot be told admits an array, and
     * so does one that names `array`: such a union stays the interpreter's.
     *
     * @param array<array-key, mixed> $schema
     */
    public function laravelUnionAdmitsObjectButNoArray(array $schema): bool
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (!is_array($members) || $members === []) {
                continue;
            }
            $hasObjectMember = false;
            foreach ($members as $member) {
                if (!is_array($member)) {
                    return false;
                }
                if ($this->laravelSchemaIsObject($member)) {
                    $hasObjectMember = true;

                    continue;
                }
                $types = $this->parts->admittedJsonTypes($member);
                if ($types === null || in_array('array', $types, true)) {
                    return false;
                }
                if (in_array('object', $types, true)) {
                    $hasObjectMember = true;
                }
            }

            return $hasObjectMember;
        }

        return false;
    }

    /**
     * Every path whose schema is `integer`, `number` or `boolean` — at the property, inside nested DTOs and
     * in container items (`score`, `author.age`, `scores.*`) — with that type.
     *
     * Laravel's own rules for those types are lenient: `integer` passes `"5"`, `boolean` passes `0`, `1`,
     * `"0"` and `"1"`. Over a query string that is right, everything there is a string; over a JSON body it
     * accepts a value the schema refuses and every other mode rejects. The strict rule variants are no
     * answer: they arrived in Laravel 12.22, above this mode's floor, and `integer:strict` also refuses
     * `42.0`, which JSON Schema counts as an integer. So these paths are checked against the raw body
     * instead, where a string is still a string, from `withValidator()`.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $visitedClasses guards a self-referential schema
     * @return array<string, string>
     */
    public function laravelScalarTypePaths(array $property, string $prefix, array $visitedClasses = [], bool $recurse = true): array
    {
        $segment = $this->laravelPathSegment($property['openApiName']);
        $path = $prefix === '' ? $segment : $prefix . '.' . $segment;
        // No `field.*` below a `mixed` value — see `laravelItemRulesForProperty()`.
        $paths = $property['type'] === 'mixed'
            ? []
            : $this->laravelScalarTypePathsIn($this->laravelConstraintsFor($property), $path, 1);

        $nestedClass = $this->unions->laravelDtoClass($property);
        $itemClass = $this->unions->laravelDtoItemClass($property);

        // An int-backed enum is an integer on the wire, and `Rule::enum()` lets `"2"` through as 2.
        $enumClass = $this->laravelEnumClass($property);
        if ($enumClass !== null && $this->laravelIsIntBackedEnum($enumClass)) {
            $paths[$path] = 'integer';
        } elseif ($itemClass !== null && $this->unions->laravelIsEnumClass($itemClass) && $this->laravelIsIntBackedEnum($itemClass)) {
            $paths[$path . '.*'] = 'integer';
        }
        $recurseClass = $nestedClass ?? ($itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass) ? $itemClass : null);
        if (!$recurse || $recurseClass === null || in_array($recurseClass, $visitedClasses, true)) {
            return $paths;
        }

        $visitedClasses[] = $recurseClass;
        $childPrefix = $nestedClass !== null ? $path : $path . '.*';
        foreach ($this->types->getSchemaProperties($recurseClass) as $childProperty) {
            foreach ($this->laravelScalarTypePaths($childProperty, $childPrefix, $visitedClasses) as $childPath => $childType) {
                $paths[$childPath] = $childType;
            }
        }

        return $paths;
    }

    public function laravelIsIntBackedEnum(?string $className): bool
    {
        return $className !== null && $this->unions->laravelIsEnumClass($className) && $this->view->enumSchemas()[$className]['type'] === 'int';
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, string>
     */
    private function laravelScalarTypePathsIn(array $schema, string $path, int $hop): array
    {
        $type = $schema['type'] ?? null;
        $type = is_array($type) ? $this->laravelSoleNonNullType($type) : $type;
        if (in_array($type, ['integer', 'number', 'boolean'], true)) {
            return [$path => $type];
        }

        // As deep as the dotted rules go, and no deeper: past that hop nothing is validated by a rule.
        $paths = [];
        if ($hop < self::LARAVEL_MAX_DOTTED_RULE_HOP) {
            foreach (['items', 'additionalProperties'] as $key) {
                if ($this->laravelWildcardReaches($schema, $key)) {
                    $paths = [...$paths, ...$this->laravelScalarTypePathsIn($schema[$key], $path . '.*', $hop + 1)];
                }
            }
        }

        return $paths;
    }

    /**
     * Whether a nested DTO adds its own rules and wire-shape paths, through
     * `openApiNestedValidation()`, instead of having them written out under the property's path.
     *
     * Written out per path, a class two properties reach was written twice, and so was everything below
     * it: twenty schemas each naming the two before them grew like Fibonacci, into a 15 MB class and an
     * out-of-memory fatal. Asked of the nested class, each class is written once. A class this mode emits
     * as an INTERFACE — a union, an allOf discriminator base — cannot carry the method, and is still
     * written out.
     */
    private function laravelComposesNested(string $className): bool
    {
        $schema = $this->view->dtoSchemas()[$className] ?? null;

        return is_array($schema)
            && !array_key_exists('oneOf', $schema)
            && !array_key_exists('anyOf', $schema)
            && !$this->laravelIsAllOfDiscriminatorBase($className);
    }

    /**
     * The nested class a property hands its validation to, and the path below the property it applies
     * at: the property itself for a nested DTO, `<property>.*` for a list or map of them.
     *
     * A union of generated classes hands its validation to no one member: the constructor builds the
     * member the value matches, and the interpreter checks it against every member. Below the root
     * laravel-data added the FIRST member's rules there until 2.15.154, and a valid later member was
     * refused for them.
     *
     * @param SchemaProperty $property
     * @return array{class: string, suffix: string}|null
     */
    public function laravelComposedChild(array $property): ?array
    {
        $segment = $this->laravelPathSegment($property['openApiName']);
        $nestedClass = $this->unions->laravelDtoClass($property);
        $itemClass = $this->unions->laravelDtoItemClass($property);
        if ($nestedClass !== null) {
            $child = ['class' => $nestedClass, 'suffix' => $segment];
        } elseif ($itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass)) {
            $child = ['class' => $itemClass, 'suffix' => $segment . '.*'];
        } else {
            return null;
        }

        return $this->laravelComposesNested($child['class']) ? $child : null;
    }

    /**
     * The classes that carry `openApiNestedValidation()`: every class a property could hand its
     * validation to, whether or not a property of THIS document does.
     *
     * A class is read by documents other than its own — a `--ref`ed component file is written by every
     * run that references it, and by its own — so which classes some property composes is not knowable
     * from one run. Emitted only for this document's targets, the method came and went with whichever
     * run wrote the shared file last, and a class of the other document called it: "Call to undefined
     * method …::openApiNestedValidation()".
     *
     * @return array<string, true>
     */
    private function laravelComposedTargets(): array
    {
        if ($this->laravelComposedTargetCache !== null) {
            return $this->laravelComposedTargetCache;
        }

        $targets = [];
        foreach (array_keys($this->view->dtoSchemas()) as $className) {
            if ($this->laravelComposesNested($className)) {
                $targets[$className] = true;
            }
        }

        return $this->laravelComposedTargetCache = $targets;
    }

    /**
     * What `openApiNestedValidation()` of a class writes: each property's rules with presence left out —
     * no rule can say "required only if the parent has a value", the interpreter owns it — its item
     * rules, its object and scalar paths, and the nested classes asked for the rest. A nested class that
     * cannot be asked is written out here, as before.
     *
     * @return array{rules: list<array{suffix: string, rules: string}>, objectPaths: list<string>, scalarPaths: array<string, string>, freeFormPaths: list<string>, children: list<array{class: string, suffix: string}>}
     */
    public function laravelNestedValidationPlan(string $className): array
    {
        if (array_key_exists($className, $this->laravelNestedPlanCache)) {
            return $this->laravelNestedPlanCache[$className];
        }

        return $this->laravelNestedPlanCache[$className] = $this->laravelNestedValidationPlanBuilt($className);
    }

    /**
     * @return array{rules: list<array{suffix: string, rules: string}>, objectPaths: list<string>, scalarPaths: array<string, string>, freeFormPaths: list<string>, children: list<array{class: string, suffix: string}>}
     */
    private function laravelNestedValidationPlanBuilt(string $className): array
    {
        $rules = [];
        $objectPaths = [];
        $scalarPaths = [];
        $freeFormPaths = [];
        $children = [];
        foreach ($this->types->getSchemaProperties($className) as $property) {
            $segment = $this->laravelPathSegment($property['openApiName']);
            $ownRules = array_values(array_filter(
                // Written into a parent's rules under the parent's path, so never the parent's own.
                array: $this->laravelRulesForProperty($property, false),
                callback: static fn(string $rule): bool => $rule !== "'present'" && $rule !== "'sometimes'",
            ));
            if ($ownRules !== []) {
                $rules[] = ['suffix' => $segment, 'rules' => $this->laravelRulesLiteral($ownRules)];
            }
            foreach ($this->laravelItemRulesForProperty($property) as $itemPath => $itemRules) {
                $rules[] = ['suffix' => $itemPath, 'rules' => $this->laravelRulesLiteral($itemRules)];
            }

            $child = $this->laravelComposedChild($property);
            if ($child !== null) {
                $children[] = $child;
            } else {
                foreach ($this->laravelNestedRules($property, [$className]) as $nestedPath => $nestedRules) {
                    $rules[] = ['suffix' => $nestedPath, 'rules' => $this->laravelRulesLiteral($nestedRules)];
                }
            }
            foreach ($this->laravelObjectShapePaths($property, '', [$className], recurse: $child === null) as $objectPath) {
                $objectPaths[] = $objectPath;
            }
            foreach ($this->laravelScalarTypePaths($property, '', [$className], recurse: $child === null) as $scalarPath => $scalarType) {
                $scalarPaths[$scalarPath] = $scalarType;
            }
            foreach ($this->laravelFreeFormPaths(property: $property, prefix: '', visitedClasses: [$className], depth: 0) as $freeFormPath) {
                $freeFormPaths[] = $freeFormPath;
            }
        }

        return [
            'rules' => $rules,
            'objectPaths' => array_values(array_unique($objectPaths)),
            'scalarPaths' => $scalarPaths,
            'freeFormPaths' => array_values(array_unique($freeFormPaths)),
            'children' => $children,
        ];
    }

    /**
     * Whether anything below a class contributes a path of the given kind (`objectPaths` or
     * `scalarPaths`; `escapedDots` and `memberGuards` for a path the walker must split or read with
     * care), so a parent emits the check only where there is something to check.
     *
     * @param array<int, string> $visited
     */
    private function laravelNestedHasPaths(string $className, string $kind, array $visited = []): bool
    {
        $cutShort = false;

        return $this->laravelNestedHasPathsBelow(className: $className, kind: $kind, visited: $visited, cutShort: $cutShort);
    }

    /**
     * An answer that stopped at a class among `$visited` holds only for that `$visited`: cached, it
     * told another parent — one the cycle does not pass through — that nothing below had a path,
     * and that parent dropped the checks. Only an answer the cycle did not touch is cached.
     *
     * @param array<int, string> $visited
     */
    private function laravelNestedHasPathsBelow(string $className, string $kind, array $visited, bool &$cutShort): bool
    {
        $key = $kind . ':' . $className;
        if (array_key_exists($key, $this->laravelNestedPathsCache)) {
            return $this->laravelNestedPathsCache[$key];
        }
        if (in_array($className, $visited, true)) {
            $cutShort = true;

            return false;
        }

        $plan = $this->laravelNestedValidationPlan($className);
        $has = match ($kind) {
            'escapedDots' => array_filter([...$plan['objectPaths'], ...array_keys($plan['scalarPaths'])], static fn(string $path): bool => str_contains($path, '\.')) !== [],
            'memberGuards' => array_filter($plan['objectPaths'], $this->laravelPathHasMemberGuard(...)) !== [],
            default => $plan[$kind] !== [],
        };
        $childCutShort = false;
        foreach ($plan['children'] as $child) {
            if ($has) {
                break;
            }
            $has = $this->laravelNestedHasPathsBelow(
                className: $child['class'],
                kind: $kind,
                visited: [...$visited, $className],
                cutShort: $childCutShort,
            );
        }
        if ($childCutShort && !$has) {
            $cutShort = true;

            return false;
        }

        return $this->laravelNestedPathsCache[$key] = $has;
    }

    /**
     * Stops a class whose property tree, path by path, is larger than {@see LARAVEL_PATH_TREE_LIMIT}: the
     * walkers that inline it into rules and paths would run for hours.
     */
    public function assertLaravelPathTreeFits(string $className): void
    {
        $budget = self::LARAVEL_PATH_TREE_LIMIT;
        if (array_key_exists($className, $this->laravelPathTreesFitting)) {
            return;
        }
        if ($this->laravelPathTreeFits(className: $className, visitedClasses: [$className], depth: 0, budget: $budget)) {
            $this->laravelPathTreesFitting[$className] = true;

            return;
        }

        throw new RuntimeException(sprintf(
            'Laravel rules for %s would walk more than %d nested property paths: its nested DTOs reach one another along too many paths to inline. Use --mode=runtime or symfony for this document, or flatten the schema chain.',
            $className,
            self::LARAVEL_PATH_TREE_LIMIT,
        ));
    }

    /**
     * @param list<string> $visitedClasses
     */
    private function laravelPathTreeFits(string $className, array $visitedClasses, int $depth, int &$budget): bool
    {
        $reached = [];
        foreach ($this->types->getSchemaProperties($className) as $property) {
            $nestedClass = $this->unions->laravelDtoClass($property);
            $itemClass = $this->unions->laravelDtoItemClass($property);
            $reached[] = $nestedClass ?? ($itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass) ? $itemClass : null);
        }
        // The class's own map values are walked as its properties are: `additionalProperties` naming the next
        // class beside a property naming it made 2^N paths no property counted (5.3.14).
        foreach ($this->laravelMapValueClasses($className) as $mapValueClass) {
            $reached[] = $mapValueClass;
        }
        foreach ($reached as $recurseClass) {
            if (--$budget < 0) {
                return false;
            }
            if ($recurseClass === null || in_array($recurseClass, $visitedClasses, true) || $depth > self::LARAVEL_SHAPE_PATH_DEPTH) {
                continue;
            }
            if (!$this->laravelPathTreeFits(className: $recurseClass, visitedClasses: [...$visitedClasses, $recurseClass], depth: $depth + 1, budget: $budget)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The classes a class's own `additionalProperties`, `unevaluatedProperties` and `patternProperties` values name.
     *
     * @return list<string>
     */
    private function laravelMapValueClasses(string $className): array
    {
        $schema = $this->view->dtoSchemas()[$className] ?? null;
        if (!is_array($schema)) {
            return [];
        }
        $values = [$schema['additionalProperties'] ?? null, $schema['unevaluatedProperties'] ?? null];
        if (is_array($schema['patternProperties'] ?? null)) {
            $values = [...$values, ...array_values($schema['patternProperties'])];
        }
        $classes = [];
        foreach ($values as $value) {
            $ref = is_array($value) ? $value['$ref'] ?? null : null;
            if (!is_string($ref) || !str_starts_with($ref, '#/components/schemas/')) {
                continue;
            }
            $class = $this->registry->schemaRefToClassName($ref);
            if (array_key_exists($class, $this->view->dtoSchemas()) && !$this->unions->laravelIsEnumClass($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * The class schema a bare `{$ref: …}` (or its recursion marker) names, or null for anything else — an enum, a schema with keywords
     * beside the reference other than `type: object`. Whether a class is written for it is the caller's to ask.
     *
     * @param array<array-key, mixed> $schema
     */
    public function laravelReferencedClass(array $schema): ?string
    {
        $ref = $schema['$ref'] ?? null;
        // A recursive reference is folded into the marker naming its class (`LaravelValidationRules`).
        $recursion = $schema['x-openapi-recurse'] ?? null;
        // `type: object` beside it says nothing the class does not.
        $besides = array_diff_key($schema, ['$ref' => true, 'x-openapi-recurse' => true]);
        if ($besides !== [] && $besides !== ['type' => 'object'] || is_string($ref) === is_string($recursion)) {
            return null;
        }
        $class = is_string($ref) ? $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->view->constraintSourceFile()) : $recursion;
        $definition = $this->view->dtoSchemas()[$class] ?? null;

        // An object class only: a list component (`Tree: {type: array, items: {$ref: Tree}}`) has a name and a
        // recursion marker but no class.
        $isObjectClass = is_array($definition)
            && !$this->unions->laravelIsEnumClass($class)
            && in_array('object', SchemaKinds::admitted($definition), true)
            && !in_array('array', (array)($definition['type'] ?? []), true);

        return $isObjectClass ? $class : null;
    }

    /**
     * A class reference for emitted code: fully qualified, which the import pass turns into a `use`.
     */
    public function laravelDtoClassRef(string $className): string
    {
        $short = PhpEmission::shortClassName($className);

        return '\\' . ltrim(($this->view->schemaNamespaces()[$short] ?? $this->view->baseNamespace()) . '\\' . $short, '\\');
    }

    /**
     * The template variables of nested composition: the calls `openApiNestedParts()` makes, this class's
     * own `openApiNestedValidation()` when another class holds it, and where the wire-shape checks read
     * their paths from — this class's constant, the nested classes' answers, or both.
     *
     * @param list<array{class: string, suffix: string}> $nestedChildren
     * @param list<string> $objectPaths this class's own object paths
     * @param array<string, string> $scalarPaths this class's own scalar paths
     * @param bool $checksScalarPaths whether the class checks scalar paths at all; a parameter class
     *   does not — a query string has no JSON types
     * @return array{
     *   nestedChildren: list<array{ref: string, suffix: string}>,
     *   nestedValidation: array<string, mixed>|null,
     *   checksObjectPaths: bool,
     *   checksScalarPaths: bool,
     *   objectPathsExpression: string,
     *   scalarPathsExpression: string,
     *   nestedPathsEscapeDots: bool,
     *   rawPathsSelectMembers: bool,
     *   selfReachable: bool,
     *   reachesRecursion: bool,
     * }
     */
    public function laravelNestedTemplateVars(
        string $className,
        array $nestedChildren,
        array $objectPaths,
        array $scalarPaths,
        bool $checksScalarPaths,
    ): array {
        $childObjectPaths = false;
        $childScalarPaths = false;
        $childEscapedDots = false;
        $childMemberGuards = false;
        foreach ($nestedChildren as $child) {
            $childObjectPaths = $childObjectPaths || $this->laravelNestedHasPaths($child['class'], 'objectPaths', [$className]);
            $childScalarPaths = $childScalarPaths || ($checksScalarPaths && $this->laravelNestedHasPaths($child['class'], 'scalarPaths', [$className]));
            $childEscapedDots = $childEscapedDots || $this->laravelNestedHasPaths($child['class'], 'escapedDots', [$className]);
            $childMemberGuards = $childMemberGuards || $this->laravelNestedHasPaths($child['class'], 'memberGuards', [$className]);
        }

        $nestedValidation = null;
        if (array_key_exists($className, $this->laravelComposedTargets())) {
            $plan = $this->laravelNestedValidationPlan($className);
            $nestedValidation = [
                'rules' => $plan['rules'],
                'objectPaths' => $plan['objectPaths'],
                'scalarPaths' => $plan['scalarPaths'],
                'freeFormPaths' => $plan['freeFormPaths'],
                'children' => array_map(
                    callback: fn(array $child): array => ['ref' => $this->laravelDtoClassRef($child['class']), 'suffix' => $child['suffix']],
                    array: $plan['children'],
                ),
            ];
        }

        $paths = static fn(string $own, bool $hasOwn, bool $hasNested, string $kind): string => match (true) {
            // A scalar path keys its type, and one that reads as an integer is an int key a spread renumbers.
            $hasOwn && $hasNested && $kind === 'scalarPaths' => sprintf("array_replace(%s, self::openApiNestedParts()['%s'])", $own, $kind),
            $hasOwn && $hasNested => sprintf("[...%s, ...self::openApiNestedParts()['%s']]", $own, $kind),
            $hasNested => sprintf("self::openApiNestedParts()['%s']", $kind),
            default => $own,
        };

        return [
            'nestedChildren' => array_map(
                callback: fn(array $child): array => ['ref' => $this->laravelDtoClassRef($child['class']), 'suffix' => $child['suffix']],
                array: $nestedChildren,
            ),
            'nestedValidation' => $nestedValidation,
            'checksObjectPaths' => $objectPaths !== [] || $childObjectPaths,
            'checksScalarPaths' => $scalarPaths !== [] || $childScalarPaths,
            'objectPathsExpression' => $paths('self::OPENAPI_OBJECT_PATHS', $objectPaths !== [], $childObjectPaths, 'objectPaths'),
            'scalarPathsExpression' => $paths('self::OPENAPI_SCALAR_PATHS', $scalarPaths !== [], $childScalarPaths, 'scalarPaths'),
            'nestedPathsEscapeDots' => $childEscapedDots,
            // A member guard below, or in this class's own paths: the walker has to read `{kind=cat}`.
            'rawPathsSelectMembers' => $childMemberGuards || array_filter($objectPaths, $this->laravelPathHasMemberGuard(...)) !== [],
            'selfReachable' => $this->laravelReachesItself(
                className: $className,
                children: array_column($nestedChildren, 'class'),
            ),
            'reachesRecursion' => $this->laravelReachesRecursion(
                className: $className,
                children: array_column($nestedChildren, 'class'),
            ),
        ];
    }

    /**
     * Whether a class, or one anywhere below it, holds itself. Such a subtree meets a cycle guard in
     * `openApiNestedValidation()`, and the wire-shape paths below that point are found by following the
     * payload (`openApiRecursivePaths()`), which needs the re-entry points passed up to this class.
     *
     * @param list<string> $children the classes directly below
     */
    private function laravelReachesRecursion(string $className, array $children): bool
    {
        if ($this->laravelReachesItself(className: $className, children: $children)) {
            return true;
        }

        $pending = $children;
        $seen = [];
        while ($pending !== []) {
            $next = array_shift($pending);
            if (array_key_exists($next, $seen) || !array_key_exists($next, $this->laravelComposedTargets())) {
                continue;
            }
            $seen[$next] = true;
            $grandChildren = array_column($this->laravelNestedValidationPlan($next)['children'], 'class');
            if ($this->laravelPlanReachesItself($next)) {
                return true;
            }
            array_push($pending, ...$grandChildren);
        }

        return false;
    }

    /**
     * `laravelReachesItself()` of a class below its nested-validation children, once per class and run: asked
     * of every class below every class, a chain of N inline objects walked its tail N^2 times (5.4.0).
     */
    private function laravelPlanReachesItself(string $className): bool
    {
        return $this->laravelPlanReachesItselfCache[$className] ??= $this->laravelReachesItself(
            className: $className,
            children: array_column($this->laravelNestedValidationPlan($className)['children'], 'class'),
        );
    }

    /**
     * Whether a class holds itself somewhere below — a tree. Only such a class meets its own cycle guard
     * in `openApiNestedValidation()`, so only it needs the rule that checks the levels below as the data
     * reaches them, and the rule sets joined by path that carry it.
     *
     * @param list<string> $children the classes directly below
     */
    private function laravelReachesItself(string $className, array $children): bool
    {
        $pending = $children;
        $seen = [];
        while ($pending !== []) {
            $next = array_shift($pending);
            if ($next === $className) {
                return true;
            }
            if (array_key_exists($next, $seen) || !array_key_exists($next, $this->laravelComposedTargets())) {
                continue;
            }
            $seen[$next] = true;
            foreach ($this->laravelNestedValidationPlan($next)['children'] as $child) {
                $pending[] = $child['class'];
            }
        }

        return false;
    }
}
