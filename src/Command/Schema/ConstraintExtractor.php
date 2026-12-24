<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use LogicException;
use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Command\Mode\ModeEmitter;
use OpenapiPhpDtoGenerator\Schema\ReservedExtensions;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaKinds;
use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;

/**
 * The validation constraints of a property, extracted from its schema for the emitters and the schema
 * interpreter: keywords that validate kept, those nothing can check scrubbed, enums spelled out, union
 * branches that name a `$ref` resolved to what the branch checks (in this mode — the one question the
 * model asks the mode, {@see ModeEmitter}), discriminator dispatch, and nested containers below a
 * property inlined where no class is materialized ({@see NestedContainerValidation}).
 *
 * Made per run with the run's config, state, registry services and mode emitter
 * (`DtoGenerator::beginRun()`). Which file a `$ref` resolves against, and how deep the extraction
 * is, are kept in the run (`constraintSourceFile`, …), since the property model sets them too.
 *
 * @internal
 */
final class ConstraintExtractor
{
    /**
     * The `$ref`s a union branch is spelling out right now (`ConstraintExtractor`): each spell-out
     * inlines afresh, so a component whose own body holds the same branch spelled it out again
     * without end — `child: {oneOf: [{allOf: [{$ref: Tree}, {required: [v]}]}, {type: null}]}`
     * inside `Tree` overflowed the stack (5.3.4).
     *
     * @var array<string, true>
     */
    private array $refsBeingSpelledOut = [];

    /** Marks a `oneOf` branch whose null comes from its `type` list: a match for null, which counts. */
    public const string NULL_IS_TYPED = 'x-null-is-typed';

    /** The `{type: null}` branch a `nullable` beside a `oneOf` stands for: it admits null without counting a match. */
    public const array OR_NULL_BRANCH = ['type' => 'null', 'nullable' => true];

    /**
     * Keywords that assert nothing. A subschema made only of these (or of nothing, `{}`) is the
     * always-true schema — which is not the same thing as a subschema the validator cannot read.
     */
    /** The mark of a reference an unrolling bound left as written, see `unjudgedReferenceType()`. */
    public const string UNJUDGED_REFERENCE = 'x-php-unjudged-ref';

    /**
     * Beside `x-openapi-recurse`: the generated DTO whose own `OPENAPI_RECURSIVE_SCHEMAS` holds the fold the
     * marker names (yii3, 5.4.0), read off that class by the generated trait. Without it, the class walking.
     */
    public const string FOLD_HELD_BY = 'x-openapi-fold-of';

    /**
     * yii3: how large a class's fold is, serialized, before its file holds it for `$ref` union branches to point
     * at (`holdsItsOwnFold()`). A smaller one is written out at the branch, as in 5.3: held by every class, the
     * folds made the yii3 corpus a quarter larger, and pointing at a fold of two properties cost a `oneOf` of two
     * such branches 3% of its validation time. A chain of classes stays linear: written out, a fold grows with the
     * tail below it until it is held.
     */
    private const int FOLD_HELD_FROM_BYTES = 512;

    /** Keywords whose value maps names the document chose to schemas. */
    private const array SCHEMA_NAME_MAPS = ['properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions'];

    /**
     * Marks a node that judges LESS than its schema says: a union dropped for a branch no check can read.
     * Harmless where a looser check only lets more through, it inverts under `not`, `if` and a `oneOf`
     * branch — a branch matching more makes `oneOf` count two — so those drop it in turn (5.3.5). Taken off
     * before an extraction is handed out.
     */
    private const string LOOSENED = 'x-php-loosened';

    public const array ANNOTATION_ONLY_KEYWORDS = [
        'title',
        'description',
        '$comment',
        'examples',
        'example',
        'default',
        'deprecated',
        'readOnly',
        'writeOnly',
        'externalDocs',
        'xml',
        '$id',
        '$anchor',
        '$schema',
    ];

    /**
     * The `$ref` union branches being spelled out right now, innermost last. Spelling one out extracts
     * the schema it names, which may hold the same branch again; a branch already on the stack is left
     * unvalidatable, as it was before it was spelled out at all.
     *
     * @var array<string, true>
     */
    private array $spelledOutUnionRefs = [];

    /**
     * How many union branches naming a class one constraint extraction may spell out (5.3.5). Each is spelled
     * out as the class it names, whose own branches are spelled out in turn: a guard per reference stops a
     * cycle, not the branching — a schema naming its own class in six branches took laravel minutes and
     * gigabytes. Past this many, a branch is left unjudgeable, as the one a cycle reaches is.
     */
    private const int SPELLED_OUT_BRANCHES_PER_EXTRACTION = 16;

    /**
     * The schema of each self-referential class a `x-openapi-recurse` marker points back into, by class
     * (5.3.5, yii3): extracted once per run, see `recursiveReferenceMarker()`. `[]` while
     * the fold is being built, so the marker the fold meets inside itself finds its key.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $recursiveFolds = [];

    /**
     * yii3: whether a class's own file holds its fold, for `$ref` union branches to point at
     * (`x-openapi-fold-of`, 5.4.0), by class — see `holdsItsOwnFold()`.
     *
     * @var array<string, bool>
     */
    private array $foldsHeldByTheirClass = [];

    /** The run's mode, see `useModeEmitter()`. */
    private ?ModeEmitter $modeEmitter = null;

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly EnumRegistry $enums,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly InheritanceModel $inheritance,
        private readonly UnionModel $unions,
        private readonly NestedContainerValidation $nested,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
        if ($config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3) {
            // A reference to a class holding its fold is pointed at there wherever nothing materializes.
            $nested->standHeldFoldTest(function (string $ref): ?array {
                $className = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());

                return $this->holdsItsOwnFold($className) ? $this->recursiveFoldOf($className) : null;
            });
        }
    }

    /**
     * The mode the run renders, asked about a union branch that names a `$ref`. Handed over once, right
     * after the emitter is made: the emitter reads this service, so it cannot be one of its arguments.
     */
    public function useModeEmitter(ModeEmitter $modeEmitter): void
    {
        if ($this->modeEmitter !== null) {
            throw new LogicException('The run already has its mode emitter.');
        }
        $this->modeEmitter = $modeEmitter;
    }

    /**
     * The `anyOf` / `oneOf` written beside the `allOf` a class is built from, as extracted. Such a class
     * is analyzed through its `allOf` (`analyzeSchema()`), so the union beside it is not a union type:
     * it judges the object as a whole, and only a class-level check can carry it.
     *
     * @param array<string, mixed> $extracted
     * @return array<string, mixed>
     */
    public function classLevelUnionsBesideAllOf(string $className, array $extracted): array
    {
        $schema = $this->run->dtoSchemas()[$className] ?? [];
        // Or beside the class's own properties, when the arms only name requirements — see
        // `hasClassLevelUnionArmsOnly()`: that schema is a class too.
        if ((!is_array($schema['allOf'] ?? null) || $schema['allOf'] === []) && !$this->shapes->hasClassLevelUnionArmsOnly($schema)) {
            return [];
        }
        $unions = [];
        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) && is_array($extracted[$keyword] ?? null)) {
                $unions[$keyword] = $this->unions->unionHasReferenceBranch($schema[$keyword])
                    ? $this->classLevelUnionWithReferencesInlined(className: $className, keyword: $keyword, branches: $schema[$keyword])
                    : $extracted[$keyword];
            }
        }

        return $unions;
    }

    /**
     * A class-level union's branches with each `$ref` spelled out. The union judges the class's OWN
     * payload — a raw object no branch class was ever built from — so "is a Cat" can never hold there:
     * Symfony's callback matched no branch and refused every payload, and runtime counted each class
     * branch undecided, so a payload of both branches went through a `oneOf`.
     *
     * @param array<mixed> $branches
     */
    public function classLevelUnionWithReferencesInlined(string $className, string $keyword, array $branches): mixed
    {
        return $this->shapes->withConstraintSourceOf(
            className: $className,
            extraction: fn(): mixed => $this->extractValidationConstraints(
                $this->nested->inlineNestedContainerValidation(schema: [$keyword => $branches], belowMaterialization: true),
            )[$keyword] ?? [],
        );
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @param array<string, true> $unmaterializedProperties for the schema of a whole CLASS: its properties
     *     typed `mixed`, by wire name — a `$ref` union branch under one names a class nothing hydrates
     * @return array<string, mixed>
     */
    public function extractValidationConstraints(array $propertySchema, array $unmaterializedProperties = []): array
    {
        // The inlining runs in the OUTERMOST extraction only, and then walks the whole tree itself.
        //
        // This function re-enters itself a lot — once per `oneOf`/`anyOf` branch, for `not`, and four
        // more times from `scrubUnvalidatableSubschemas()` — and an inlining that ran on every entry
        // peeled one more level off a self-referential component per pass. A recursive report tree
        // exhausted memory before it finished generating. The walk below is recursive on its own, so
        // one pass reaches everything a hundred passes would.
        $outermost = $this->run->extraction->constraintExtractionDepth === 0;
        if ($this->run->extraction->extractionsUnderway === 0) {
            $this->run->extraction->spelledOutBranches = 0;
            $this->nested->beginExtraction();
        }
        $this->run->extraction->constraintExtractionDepth++;
        $this->run->extraction->extractionsUnderway++;

        try {
            $extracted = $this->extractValidationConstraintsFrom(propertySchema: $propertySchema, mayInline: $outermost, unmaterializedProperties: $unmaterializedProperties);
        } finally {
            $this->run->extraction->constraintExtractionDepth--;
            $this->run->extraction->extractionsUnderway--;
        }

        // Only `nullable` judges nothing either: the reference beside it still has its type to give.
        if (
            !$outermost
            && array_diff_key($extracted, ['nullable' => true, 'readOnly' => true, self::UNJUDGED_REFERENCE => true]) === []
            && is_string($propertySchema['$ref'] ?? null)
            && (array_key_exists(self::UNJUDGED_REFERENCE, $propertySchema) || $this->nested->refReachesItself($propertySchema['$ref']))
        ) {
            return [...$this->unjudgedReference($propertySchema), ...array_diff_key($extracted, [self::UNJUDGED_REFERENCE => true])];
        }

        return $outermost ? self::withoutLoosening($extracted) : $extracted;
    }

    /**
     * Whether the node, or an applicator subschema of it in place, lost a check: what `unevaluated*`
     * counts as evaluated is then short.
     *
     * @param array<array-key, mixed> $node
     */
    private static function applicatorsLoosened(array $node): bool
    {
        if (array_key_exists(self::LOOSENED, $node)) {
            return true;
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach (is_array($node[$keyword] ?? null) ? $node[$keyword] : [] as $branch) {
                if (is_array($branch) && self::applicatorsLoosened($branch)) {
                    return true;
                }
            }
        }
        foreach (['if', 'then', 'else'] as $keyword) {
            if (is_array($node[$keyword] ?? null) && self::applicatorsLoosened($node[$keyword])) {
                return true;
            }
        }

        return false;
    }

    private static function holdsLoosening(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (array_key_exists(self::LOOSENED, $node)) {
            return true;
        }
        foreach ($node as $child) {
            if (self::holdsLoosening($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function withoutLoosening(array $node): array
    {
        $result = [];
        foreach ($node as $key => $child) {
            if ($key === self::LOOSENED) {
                continue;
            }
            $result[$key] = is_array($child) ? self::withoutLoosening($child) : $child;
        }

        return $result;
    }

    /**
     * The documented 3.0 deviation — `nullable: true` admits null beside an `enum` or `const` that does
     * not list it — applied below the property too. Only the property level had it, so a list item
     * `{$ref: Kind, nullable: true}` and the union `anyOf: [{$ref: Kind}, {type: null}]` (canonicalized
     * to that) refused the null item in every mode.
     *
     * It runs on the schema as written (with references inlined), before a 3.1 `type: [x, "null"]` is
     * normalized into `nullable`, so that spelling keeps its JSON Schema strictness.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function withNestedNullableEnumRelaxed(array $node, bool $isRoot = false): array
    {
        if (!$isRoot && $this->schemaClassifier->honoursNullable($node)) {
            // `{$ref: Kind, nullable: true}`: the members arrive with the reference, later. Brought in
            // here, beside the `$ref`, they win over the referenced ones when that is inlined.
            $ref = $node['$ref'] ?? null;
            if (is_string($ref) && !array_key_exists('enum', $node) && !array_key_exists('const', $node)) {
                $referenced = $this->nested->nestedScalarRefDefinition($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
                if (is_array($referenced['enum'] ?? null)) {
                    $node['enum'] = $referenced['enum'];
                } elseif (is_array($referenced) && array_key_exists('const', $referenced)) {
                    $node['const'] = $referenced['const'];
                }
            }
            if (is_array($node['enum'] ?? null) && !in_array(null, $node['enum'], true)) {
                $node['enum'] = [...$node['enum'], null];
            }
            if (array_key_exists('const', $node) && $node['const'] !== null) {
                $node['enum'] = [$node['const'], null];
                $node = array_diff_key($node, ['const' => true]);
            }
        }

        foreach (['items', 'additionalProperties', 'contains', 'propertyNames', 'unevaluatedItems', 'unevaluatedProperties'] as $key) {
            if (is_array($node[$key] ?? null)) {
                $node[$key] = $this->withNestedNullableEnumRelaxed($node[$key]);
            }
        }
        foreach (['properties', 'patternProperties'] as $key) {
            if (is_array($node[$key] ?? null)) {
                foreach ($node[$key] as $name => $child) {
                    // A property node is a PROPERTY: its own `nullable` may be a normalized 3.1 type
                    // list, and the property level decides that from the raw keyword. Only its
                    // containers are below it.
                    if (is_array($child)) {
                        $node[$key][$name] = $this->withNestedNullableEnumRelaxed($child, isRoot: true);
                    }
                }
            }
        }

        return $node;
    }

    /**
     * The documented 3.0 deviation (README.validation) applied to extracted constraints that carry
     * `nullable: true`: an `enum` gains the null member, a `const` becomes the enum of it and null.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function withNullAdmittedBesideEnum(array $constraints): array
    {
        if (is_array($constraints['enum'] ?? null) && !in_array(null, $constraints['enum'], true)) {
            $constraints['enum'] = [...$constraints['enum'], null];
        }
        if (array_key_exists('const', $constraints) && $constraints['const'] !== null) {
            $const = $constraints['const'];
            $withoutConst = [];
            foreach ($constraints as $keyword => $value) {
                if ($keyword !== 'const') {
                    $withoutConst[$keyword] = $value;
                }
            }
            $constraints = $withoutConst + ['enum' => [$const, null]];
        }

        return $constraints;
    }

    /**
     * Runtime: a map whose values are `{allOf: [$ref Shape]}`, Shape a union component of classes, is
     * typed `array<string, Shape>` like `additionalProperties: {$ref: Shape}`, and is read as that
     * spelling, whose constraints name the members "is Circle", "is Square". The wrapper was inlined as Shape's schemas
     * instead, which name no class, so `DtoDeserializer` had nothing to build a value from and refused
     * every map as "unknown type". A list keeps the wrapper: its items stay untyped arrays there.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function runtimeUnionMapValueUnwrapped(array $propertySchema): array
    {
        $valueSchema = $propertySchema['additionalProperties'] ?? null;
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME || !is_array($valueSchema) || !$this->unions->isSingleRefAllOf($valueSchema)) {
            return $propertySchema;
        }
        $beside = [];
        foreach ($valueSchema as $keyword => $value) {
            if ($keyword === 'allOf') {
                continue;
            }
            if (!in_array($keyword, [...SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, ...SchemaBranches::NON_ASSERTING_KEYWORDS], true)) {
                return $propertySchema;
            }
            $beside[$keyword] = $value;
        }
        $ref = $this->shapes->referenceOrSingleRefAllOf($valueSchema);
        if ($ref === null || array_key_exists('$ref', $this->runtimeClassUnionSpelledOut(['$ref' => $ref]))) {
            return $propertySchema;
        }

        return ['additionalProperties' => [...$beside, '$ref' => $ref]] + $propertySchema;
    }

    /**
     * Runtime: a `$ref` to a component that is a union of classes and no `discriminator`
     * (`Shade: {oneOf: [$ref Olive, $ref Teal]}`) is checked like the same union written inline — each
     * branch "is that class". The property is typed with the union's interface, which names no members;
     * these branches in the owner's `getConstraints()` are what `DtoDeserializer` builds the payload from,
     * and `oneOf` says a payload two members accept is refused. Applied at every level the extractor
     * reaches, so list items and map values of the union carry them too.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function runtimeClassUnionSpelledOut(array $propertySchema): array
    {
        $ref = $propertySchema['$ref'] ?? null;
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME || !is_string($ref)) {
            return $propertySchema;
        }
        // A union component of another document is the interface its schema is registered as, read by
        // its local pointer (`registeredComponentPointer()`): left as written, the property named the
        // interface alone and `DtoDeserializer` refused every object as "Unsupported type".
        $ref = str_starts_with($ref, '#/components/schemas/') ? $ref : $this->registry->registeredComponentPointer(ref: $ref, sourceFile: $this->run->extraction->constraintSourceFile);
        if ($ref === null || !str_starts_with($ref, '#/components/schemas/')) {
            return $propertySchema;
        }
        $interface = SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($ref));
        $target = $this->run->dtoSchemas()[$interface] ?? null;
        if (!is_array($target) || array_key_exists('discriminator', $target) || !$this->shapes->rendersAsUnion($target)) {
            return $propertySchema;
        }
        $unionKeywords = array_values(array_intersect(['oneOf', 'anyOf'], array_keys($target)));
        if (count($unionKeywords) !== 1 || !is_array($target[$unionKeywords[0]]) || $target[$unionKeywords[0]] === []) {
            return $propertySchema;
        }
        $unionKeyword = $unionKeywords[0];
        // A `required` name an inline branch does not declare has no slot in the class written for it
        // (`collectUnionTypes()` names it `<Union>OneOf<n>`), so it stays beside the member's marker.
        $undeclaredByMember = [];
        // A 3.0 `{$ref: Amber, nullable: true}` member admits null beside Amber, and keeps saying so.
        $nullableMembers = [];
        foreach (array_values(is_array($target[$unionKeyword] ?? null) ? $target[$unionKeyword] : []) as $index => $variant) {
            $names = is_array($variant) && !array_key_exists('$ref', $variant) ? $this->unions->undeclaredRequiredNames($variant) : [];
            if ($names !== []) {
                $undeclaredByMember[InheritanceModel::inlineUnionMemberClassName(ownerClassName: $interface, keyword: $unionKeyword, index: $index)] = $names;
            }
            if (is_array($variant) && is_string($variant['$ref'] ?? null) && $this->schemaClassifier->honoursNullable($variant)) {
                $nullableMembers[] = $this->registry->schemaRefToClassName($variant['$ref'], $this->shapes->getSchemaSourceFile($interface) ?? $this->run->rootSpecFile());
            }
        }
        // The members the interface was given — `$ref` branches and the classes written for inline
        // object branches (`AnimalOneOf3`) alike, in declaration order.
        $branches = [];
        foreach ($this->run->unionInterfacesByClass() as $member => $interfaces) {
            if (in_array($interface, $interfaces, true) && array_key_exists($member, $this->run->dtoSchemas())) {
                $branches[] = ['$ref' => '#/components/schemas/' . $member]
                    + (array_key_exists($member, $undeclaredByMember) ? ['required' => $undeclaredByMember[$member]] : [])
                    + (in_array($member, $nullableMembers, true) ? ['nullable' => true] : []);
            }
        }
        if (count($branches) < 2) {
            return $propertySchema;
        }
        $spelled = [];
        foreach ($propertySchema as $keyword => $value) {
            if ($keyword !== '$ref') {
                $spelled[$keyword] = $value;
            }
        }
        // What the component says beside its union — `type: object`, `properties`, `required` — applies
        // to the same value (JSON Schema), so it goes along: `DtoDeserializer` checks it on the raw
        // value, which still holds the keys no member class declares. Left behind, the component was
        // not spelled out at all, and the interface named no member to build: every payload was
        // refused as "Unsupported type".
        foreach ($target as $keyword => $value) {
            if (
                $keyword === $unionKeyword
                || array_key_exists($keyword, $spelled)
                || in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                || in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                || str_starts_with((string)$keyword, 'x-')
            ) {
                continue;
            }
            $spelled[$keyword] = $value;
        }

        return [...$spelled, $unionKeyword => $branches];
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @param array<string, true> $unmaterializedProperties see `extractValidationConstraints()`
     * @return array<string, mixed>
     */
    private function extractValidationConstraintsFrom(array $propertySchema, bool $mayInline, array $unmaterializedProperties = []): array
    {
        // `enum: []` lists no member, so no value is one: the schema is `false`, whatever stands beside
        // it. Every reader below skips an empty `enum` as "no enum", which made it admit EVERY value.
        // Spelled as `not: true` — the array form of `false` every mode already enforces. The 3.0
        // `nullable: true` keeps its documented meaning (README.validation: it admits null even where
        // the enum does not list it), so beside it the one member left is null.
        if (($propertySchema['enum'] ?? null) === []) {
            return $this->schemaClassifier->honoursNullable($propertySchema) ? ['enum' => [null]] : ['not' => true];
        }

        // A schema no value matches — an `allOf` with a `false` member, a union of `false` alone — is `false`.
        // By its keywords alone, not by a `type` that no `enum` beside it shares: that one each mode's own type
        // check already refuses, and yii3 judges the value it hydrated.
        if ($this->isNeverSubschema(schema: $propertySchema, byKinds: false)) {
            return ['not' => true];
        }

        $propertySchema = $this->schemaReadiedForExtraction($propertySchema, $mayInline, $unmaterializedProperties);
        $constraints = $this->plainKeywordConstraints($propertySchema);
        foreach (['oneOf', 'anyOf'] as $unionKey) {
            $constraints = $this->withUnionConstraints($constraints, $propertySchema, $unionKey);
        }
        $constraints = $this->withAllOfConstraints($constraints, $propertySchema);
        $constraints = $this->withNotConstraint($constraints, $propertySchema);

        // Recursively scrub subschema-bearing keys: a $ref (or any unvalidatable subschema)
        // extracts to [], which the validator can't resolve. Forwarding it verbatim is unsafe
        // — most dangerously `if: {$ref}` would extract to a vacuously-true schema and apply
        // `then` to every value. Drop what becomes empty (same guard as oneOf/anyOf/allOf/not).
        $constraints = $this->scrubUnvalidatableSubschemas(
            constraints: $constraints,
            propertiesBesideReference: $this->hasReferenceBranch($propertySchema),
        );
        // An `if` judged loosely applies `then` where the schema does not: the conditional goes.
        if (self::holdsLoosening($constraints['if'] ?? null)) {
            $constraints = [...array_diff_key($constraints, ['if' => true, 'then' => true, 'else' => true]), self::LOOSENED => true];
        }
        // `unevaluated*` reads what the applicators beside it evaluated: one dropped there evaluated
        // nothing, and the keys it would have taken were refused as unevaluated.
        if (self::applicatorsLoosened($constraints)) {
            $constraints = array_diff_key($constraints, ['unevaluatedProperties' => true, 'unevaluatedItems' => true]);
        }

        if (($propertySchema['readOnly'] ?? false) === true) {
            $constraints['readOnly'] = true;
        }

        $constraints = $this->withTypeListNormalized($constraints, $propertySchema);

        // The union spelling of the same permission, `anyOf: [{$ref: X}, {type: "null"}]`. The property
        // is typed `?X` from it, but the null branch was all the constraints knew of the permission and
        // it extracts to nothing, so an OPTIONAL property refused the null the document allows. A `type`
        // beside the union that leaves null out refuses it whatever the branches say: `{type: string,
        // oneOf: [{type: null}]}` admits nothing, and an `if` of it took `null` as matching (5.3.4).
        $typeAdmitsNull = !array_key_exists('type', $propertySchema) || in_array('null', (array)$propertySchema['type'], true);
        if ($typeAdmitsNull && !array_key_exists('nullable', $constraints) && SchemaBranches::listsANullBranch($this->schemaClassifier, [...(is_array($propertySchema['oneOf'] ?? null) ? $propertySchema['oneOf'] : []), ...(is_array($propertySchema['anyOf'] ?? null) ? $propertySchema['anyOf'] : [])])) {
            $constraints['nullable'] = true;
        }

        return $constraints;
    }

    /**
     * The schema as the extraction reads it: runtime unions spelled out, and — where `$mayInline` —
     * what nothing materializes inlined.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, true> $unmaterializedProperties see `extractValidationConstraints()`
     * @return array<string, mixed>
     */
    private function schemaReadiedForExtraction(array $propertySchema, bool $mayInline, array $unmaterializedProperties): array
    {
        $propertySchema = $this->runtimeClassUnionSpelledOut($propertySchema);
        // A discriminated union one of whose members does not extend it is checked — at every level, a
        // list item and a map value as much as the property — as the same union written inline: the
        // value is typed by its members, and the tag picks the member to build.
        $propertySchema = $this->unions->inlineSharedMemberUnionRef($propertySchema);
        if ($mayInline && !$this->run->extraction->constraintRootUnmaterialized) {
            $propertySchema = $this->runtimeUnionMapValueUnwrapped($propertySchema);
        }
        // Applied HERE rather than where the property schemas are prepared, because that is not the
        // only entrance: Symfony, Laravel and Yii3 modes extract the constraints of a whole CLASS
        // straight from its registered schema, so anything done to the prepared property schema was
        // invisible to four modes out of five. Runtime mode alone saw it, which is exactly how the
        // hole looked when measured.
        if ($mayInline) {
            $propertySchema = $this->withUnmaterializedPropertiesInlined(schema: $propertySchema, unmaterialized: $unmaterializedProperties);
            $propertySchema = $this->nested->inlineNestedContainerValidation(
                schema: $propertySchema,
                belowMaterialization: $this->run->extraction->constraintRootUnmaterialized,
            );
            // On the inlined but not yet normalized schema: `nullable` here is still the KEYWORD, and a
            // 3.1 `type: [x, "null"]` is still a type list, so the two stay apart.
            $propertySchema = $this->withNestedNullableEnumRelaxed($propertySchema, isRoot: true);
        }

        return $propertySchema;
    }

    /**
     * The keywords forwarded as written, with `enum`, `nullable` and `format: binary` settled.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function plainKeywordConstraints(array $propertySchema): array
    {
        $allowedKeys = [
            'type',
            'nullable',
            'minimum',
            'maximum',
            'exclusiveMinimum',
            'exclusiveMaximum',
            'multipleOf',
            'minLength',
            'maxLength',
            'pattern',
            'format',
            'minItems',
            'maxItems',
            'uniqueItems',
            'items',
            'contains',
            'minContains',
            'maxContains',
            'prefixItems',
            'const',
            'if',
            'then',
            'else',
            // Object-level constraints. DtoValidator enforces these against inline
            // objects / map types (additionalProperties: {schema}) that are NOT
            // materialized into a dedicated nested DTO.
            'required',
            'properties',
            'additionalProperties',
            'minProperties',
            'maxProperties',
            'dependentRequired',
            'dependentSchemas',
            'patternProperties',
            'propertyNames',
            // JSON Schema 2019-09/2020-12 (OpenAPI 3.1): enforced against inline composed
            // objects/arrays that are not materialized into a dedicated nested DTO. May be a
            // bool (kept verbatim) or a schema (scrubbed in scrubUnvalidatableSubschemas).
            'unevaluatedProperties',
            'unevaluatedItems',
            // String content assertions (JSON Schema 2019-09/2020-12, OpenAPI 3.1).
            // contentEncoding/contentMediaType are scalars; contentSchema is a subschema
            // (scrubbed in scrubUnvalidatableSubschemas).
            'contentEncoding',
            'contentMediaType',
            'contentSchema',
            // A marker of `recursiveReferenceMarker()`: what it points to is re-entered, and stays so when
            // the extraction runs again over its own output.
            'x-openapi-recurse',
            self::FOLD_HELD_BY,
            // The discriminator `withUnionDiscriminator()` leaves for the hydrator, which builds the member
            // the tag names: run again over its own output — a union inline as a branch of another union —
            // the extraction dropped it, and laravel built the first member whose schema took the value
            // (`{"kind": "dog", "bark": 1}` a Cat without `bark`).
            'x-discriminator-property',
            'x-discriminator-php-property',
            'x-discriminator-map',
            'x-discriminator-branches',
            // The class a tag names, asked of what symfony built beside a scalar member
            // (`NestedContainerValidation::discriminatedUnionAsTagDispatch()`), extracted again with the dispatch.
            'x-php-instanceof',
        ];

        // NOTE: property-level enums are usually materialized to PHP backed enums and therefore
        // don't need an explicit enum validator here. If enum synthesis is not possible
        // (`x-php-inline-enum=true`, e.g. bool/null members), keep enum as an inline constraint.
        // Nullable PHP enum types also need it: permitting null by type does not add an enum member.

        $constraints = [];
        foreach ($allowedKeys as $key) {
            if (!array_key_exists($key, $propertySchema)) {
                continue;
            }

            $constraints[$key] = $propertySchema[$key];
        }

        if (
            (
                ($propertySchema['x-php-inline-enum'] ?? false) === true
                || $this->schemaClassifier->declaresNull($propertySchema)
                || !$this->enums->canGenerateBackedEnumFromSchema($propertySchema)
            )
            && is_array($propertySchema['enum'] ?? null)
            && $propertySchema['enum'] !== []
        ) {
            $constraints['enum'] = $propertySchema['enum'];
        }

        // A DELIBERATE DEVIATION from OpenAPI 3.0.3 (README.validation): `nullable: true` admits null
        // even where an `enum` or `const` beside it does not list it. The 3.0.3 text lets those keywords
        // refuse null, but a document writing `nullable` next to them means "or null" — and 2.15.48
        // read it that way. Only the 3.0 KEYWORD: the 3.1 spelling `type: [x, "null"]` is JSON Schema,
        // where `enum` decides on its own, so the member has to be listed there.
        if ($this->schemaClassifier->honoursNullable($propertySchema)) {
            $constraints = $this->withNullAdmittedBesideEnum($constraints);
        }

        // A `string` + `format: binary` property is materialized as an UploadedFile, not a
        // string. Forwarding `type: string` would make the validator reject the uploaded file
        // ("param must be of type string") at deserialization time; the file is validated by its
        // PHP type instead. Drop the string type/format so no string constraint applies.
        if (($propertySchema['type'] ?? null) === 'string' && ($propertySchema['format'] ?? null) === 'binary') {
            $constraints = array_diff_key($constraints, ['type' => true, 'format' => true]);
        }

        return $constraints;
    }

    /**
     * `$constraints` with the schema's `oneOf` or `anyOf` added: its branches, the null `nullable`
     * beside it admits, and the discriminator.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $propertySchema
     * @param 'oneOf'|'anyOf' $unionKey
     * @return array<string, mixed>
     */
    private function withUnionConstraints(array $constraints, array $propertySchema, string $unionKey): array
    {
        $variants = $propertySchema[$unionKey] ?? null;
        if (!is_array($variants) || $variants === []) {
            return $constraints;
        }

        $extracted = $this->unionBranchesExtracted($variants, $unionKey);
        if ($extracted === null) {
            $constraints[self::LOOSENED] = true;

            return $constraints;
        }
        $branchConstraints = $extracted['branches'];
        if ($branchConstraints === []) {
            return $constraints;
        }

        // `nullable: true` NEXT TO a union says the same thing as spelling a `{type: null}`
        // variant inside it, and only the spelled form reached the emitted interpreter. So a
        // document written the first way had its own `null` refused — "does not match any oneOf
        // branch (expected integer or string, got null)" — in every mode but runtime, which reads
        // the schema directly and always accepted it. Normalising the one spelling into the other
        // is what closes that, and it reuses the branch matching that already worked.
        // In a `oneOf` the appended branch only says "or null" (`nullable`), and never makes null match twice:
        // beside `{not: {type: boolean}}`, which takes null as well, null matched two branches (5.3.4).
        if ($this->schemaClassifier->declaresNull($propertySchema) && !$this->unions->unionBranchesAcceptNull($branchConstraints)) {
            $branchConstraints[] = $unionKey === 'oneOf' ? self::OR_NULL_BRANCH : ['type' => 'null'];
        }

        $constraints[$unionKey] = $branchConstraints;

        return $this->withUnionDiscriminator(
            constraints: $constraints,
            propertySchema: $propertySchema,
            unionKey: $unionKey,
            variants: $variants,
            branchConstraints: $branchConstraints,
            branchMembers: $extracted['members'],
        );
    }

    /**
     * The branches of a union, each extracted; null when one of them cannot be judged.
     *
     * @param array<int|string, mixed> $variants
     * @param 'oneOf'|'anyOf' $unionKey
     * @return array{branches: list<array<string, mixed>|bool>, members: array<int, string>}|null
     */
    private function unionBranchesExtracted(array $variants, string $unionKey): ?array
    {
        // If any variant extracts to [] (e.g. a bare $ref the validator can't resolve),
        // the oneOf/anyOf match count can't be enforced soundly — an empty branch is
        // vacuously satisfied, which would over-count oneOf (false "more than one") and
        // make anyOf always pass. In that case drop the whole keyword.
        $branchConstraints = [];
        // The member each kept branch names, by its position among the kept branches: the inlined
        // branch carries no class of its own, so the discriminator check finds the member by index.
        $branchMembers = [];
        foreach ($variants as $variant) {
            // The 3.0 null branch, `{nullable: true}` and nothing else, is what types the property
            // `?X`. It extracts to the bare permission, which the interpreter drops as asserting
            // nothing — so the branch vanished and the `null` it stands for matched no branch.
            if (is_array($variant) && SchemaBranches::isNullUnionBranch($this->schemaClassifier, $variant)) {
                $branchConstraints[] = ['type' => 'null'];

                continue;
            }
            // The always-true branch COUNTS: in `oneOf` it matches alongside any other branch.
            if ($this->isVacuousSubschema($variant)) {
                $branchConstraints[] = true;

                continue;
            }
            // The never-true branch counts as well, by matching nothing. Skipped with the non-arrays,
            // `anyOf: [false, false]` lost every branch, the keyword went with them, and a schema that
            // admits no value admitted every one.
            // `allOf: [false, {…}]` too: merged with its members, the branch lost the `false` (5.3.4).
            if ($this->isNeverSubschema($variant)) {
                $branchConstraints[] = false;

                continue;
            }
            if (!is_array($variant)) {
                continue;
            }
            $extracted = $this->unionBranchExtracted($variant, $unionKey);
            if ($extracted === null) {
                return null;
            }
            if ($extracted['member'] !== null) {
                $branchMembers[count($branchConstraints)] = $extracted['member'];
            }
            $branchConstraints[] = $extracted['constraints'];
        }

        return ['branches' => $branchConstraints, 'members' => $branchMembers];
    }

    /**
     * One union branch extracted, and the member class it names; null when it cannot be judged.
     *
     * @param array<string, mixed> $variant
     * @param 'oneOf'|'anyOf' $unionKey
     * @return array{constraints: array<string, mixed>, member: string|null}|null
     */
    private function unionBranchExtracted(array $variant, string $unionKey): ?array
    {
        $writtenVariant = $variant;
        $variant = $this->branchWithAllOfReferencesSpelledOut($variant);
        if ($variant === null) {
            return null;
        }

        // A branch's own `enum` is the branch: the generated PHP enum it also becomes types
        // the property, not the branch, so dropped as a property-level enum is, the branch
        // read `{type: string}` and matched every string. Kept as the members it lists.
        //
        // The `$ref` the branch names — bare, beside sibling keywords, or as an `allOf`
        // fragment — is no constraint keyword, so it is taken apart from what stands beside
        // it and judged by `unionRefBranch()`. Extracted together, the reference was lost
        // whenever a sibling extracted to something: `{$ref: Count, maximum: 30}` read
        // `{maximum: 30}` and matched every string beside a `type: string` branch.
        [$branchRef, $besideRef] = $this->splitBranchReference(
            is_array($variant['enum'] ?? null) && $variant['enum'] !== [] ? [...$variant, 'x-php-inline-enum' => true] : $variant,
        );
        // Yii3 too: a union it cannot type is held raw (`string|int|float|bool|array`), and the
        // branch class whose enum types took the members is never built — `{"newt": -10}`
        // passed `enum: [-9]`.
        // An arm of a class-level union (`hasClassLevelUnionArmsOnly()`) in every mode: its
        // `{properties: {kind: {enum: [phone]}}}` types nothing, and with the members dropped the
        // arm extracted to nothing, which took the whole `oneOf` with it.
        // Symfony and the Laravel modes as well: a union beside a classless member is held as the decoded
        // array, and `{"c": {"a": 3}}` matched an object branch whose `a: {enum: [one]}` had gone (5.3.4).
        if ($branchRef === null) {
            $besideRef = $this->unions->withPropertyEnumsSpelledOut($besideRef);
        }
        // The references the branch spelled out stay marked while what they hold is extracted,
        // so the same branch inside it is not spelled out again (`$refsBeingSpelledOut`).
        $extracted = $this->withReferencesBeingSpelledOut(
            refs: $variant === $writtenVariant ? [] : $this->allOfReferenceNames($writtenVariant),
            extraction: fn(): array => $this->extractValidationConstraints(propertySchema: $besideRef),
        );
        if ($branchRef !== null) {
            $extracted = $this->unionRefBranch(
                ref: $branchRef,
                beside: $extracted,
                branch: $variant,
                nothingBuildsIt: self::branchReferenceIsUnjudged($variant),
            );
            // The 3.0 deviation once more, for `{allOf: [{$ref: Kind}], nullable: true}` as a
            // branch: the members arrive with the reference, AFTER the branch's own extraction
            // relaxed what it had, so the null its `nullable` admits was refused by the enum.
            if ($this->schemaClassifier->honoursNullable($variant) && $extracted !== [] && !array_key_exists('allOf', $extracted)) {
                $extracted = $this->withNullAdmittedBesideEnum([...$extracted, 'nullable' => true]);
            }
        }
        // A branch that extracted to the bare `nullable` permission asserts nothing either: it
        // stood for a member the extraction could not read (an annotated reference in an `allOf`
        // once), and kept as a branch it matched every value — `anyOf` accepted anything.
        if ($extracted === [] || array_keys($extracted) === ['nullable']) {
            return null;
        }
        // A `oneOf` branch judged loosely matches more than its schema does, and the count with it.
        if ($unionKey === 'oneOf' && self::holdsLoosening($extracted)) {
            return null;
        }
        $inlinedMember = $variant['x-php-inlined-member'] ?? null;
        $member = null;
        if ($branchRef !== null || is_string($inlinedMember)) {
            $member = $branchRef !== null ? $this->registry->schemaRefToClassName($branchRef, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile()) : $inlinedMember;
        }
        // `type: [string, null]` in a `oneOf` branch is a MATCH for null, not 3.0's "or null" the
        // `nullable` it extracts to reads as: null matching it and another branch matches twice.
        // Kept through a second extraction of what was already extracted (a subschema of `if` is one).
        if (
            $unionKey === 'oneOf'
            && ($extracted['nullable'] ?? false) === true
            && (
                (is_array($variant['type'] ?? null) && in_array('null', $variant['type'], true))
                || ($variant[self::NULL_IS_TYPED] ?? false) === true
                // …and so is a `{type: null}` member of the branch's own `anyOf` / `oneOf` (5.3.4).
                || self::aUnionMemberIsTypedNull($variant)
            )
        ) {
            $extracted[self::NULL_IS_TYPED] = true;
        }

        return ['constraints' => $extracted, 'member' => $member];
    }

    /**
     * `$constraints` with the discriminator of the union under `$unionKey` added.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $propertySchema
     * @param 'oneOf'|'anyOf' $unionKey
     * @param array<int|string, mixed> $variants
     * @param list<array<string, mixed>|bool> $branchConstraints
     * @param array<int, string> $branchMembers the member each branch names, by the branch's position
     * @return array<string, mixed>
     */
    private function withUnionDiscriminator(
        array $constraints,
        array $propertySchema,
        string $unionKey,
        array $variants,
        array $branchConstraints,
        array $branchMembers,
    ): array {
        // The discriminator picks the variant under `anyOf` as much as under `oneOf`: without it an
        // inline `anyOf` was hydrated by nothing in laravel mode — every payload a TypeError.
        if (!is_array($propertySchema['discriminator'] ?? null)) {
            return $constraints;
        }
        $discriminator = $propertySchema['discriminator'];
        $propertyName = $discriminator['propertyName'] ?? null;
        $mapping = $discriminator['mapping'] ?? null;
        // No mapping means the implicit one, each member named by its schema — as the
        // component spelling already reads it. laravel mode hydrates an inline union only
        // through the dispatch below, so without it every payload, valid ones included,
        // reached the constructor as a bare array: a TypeError.
        // The runtime builds by the map as well: with the tag alone it built the first member
        // that took the payload, so `{"kind": "Blue", "wing": "x"}` became a Red under `anyOf`
        // — `wing` an extra key there — and passed.
        // symfony and yii3 judge the members held as the decoded array: without the map the tag routed
        // nothing, and members that overlap apart from the tag refused every object as matching twice.
        $laravelMode = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true);
        if ($mapping === null) {
            $mapping = $this->shapes->implicitDiscriminatorMapping(['oneOf' => $variants]);
        }
        // The runtime deserializer tries every class member of a bare `oneOf` and refuses a
        // second match; a declared discriminator lets the tag choose instead, even with no
        // map to check it against — members that overlap apart from the tag are its point.
        if ($mapping === [] && is_string($propertyName) && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
            $constraints['x-discriminator-property'] = $propertyName;
        }
        if (is_string($propertyName) && is_array($mapping) && $mapping !== []) {
            $classMap = $this->discriminatorClassMap($mapping);
            // laravel-data too: matched branch by branch, members that overlap apart from
            // the tag refused every valid payload as matching twice.
            $dispatched = $laravelMode && $classMap !== []
                ? $this->laravelDiscriminatorDispatch(
                    variants: $variants,
                    branchConstraints: $branchConstraints,
                    propertyName: $propertyName,
                    classMap: $classMap,
                )
                : null;
            // Beside an `allOf` the schema is a CLASS (`rendersAsUnion()`) and the union a check of that
            // object: the dispatch judges it, but the tag names no class to build. Read as one, laravel
            // built the member (`Two`) for a property typed with the class of the `allOf` — a TypeError
            // on every valid payload.
            if ($dispatched !== null && is_array($propertySchema['allOf'] ?? null)) {
                $dispatched = array_diff_key($dispatched, ['x-discriminator-property' => true, 'x-discriminator-map' => true]);
            }
            if ($dispatched !== null) {
                $constraints = [...array_diff_key($constraints, [$unionKey => true]), ...$dispatched];
            } elseif ($classMap !== []) {
                $constraints['x-discriminator-property'] = $propertyName;
                $constraints['x-discriminator-php-property'] = $this->shapes->normalizePropertyName($propertyName);
                $constraints['x-discriminator-map'] = $classMap;
                // symfony and yii3 judge a member held as the decoded array, not as its class:
                // the tag must name the branch that matched, found here by its position.
                if (in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)) {
                    $memberBranches = [];
                    foreach ($classMap as $tag => $mappedClass) {
                        $branchIndex = array_search($mappedClass, $branchMembers, true);
                        if (is_int($branchIndex)) {
                            $memberBranches[$tag] = $branchIndex;
                        }
                    }
                    if ($memberBranches !== []) {
                        $constraints['x-discriminator-branches'] = $memberBranches;
                    }
                }
            }
        }

        return $constraints;
    }

    /**
     * The class each discriminator value names.
     *
     * @param array<mixed> $mapping
     * @return array<string, string>
     */
    private function discriminatorClassMap(array $mapping): array
    {
        $classMap = [];
        foreach ($mapping as $discriminatorValue => $ref) {
            // A numeric key — `{"1": Red}` — is an integer once the document is decoded,
            // and was dropped with the discriminator it belonged to.
            if (!is_string($ref)) {
                continue;
            }
            $mappedClass = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
            if ($mappedClass === 'mixed') {
                continue;
            }
            $classMap[(string)$discriminatorValue] = $mappedClass;
        }

        return $classMap;
    }

    /**
     * `$constraints` with the schema's `allOf` added.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function withAllOfConstraints(array $constraints, array $propertySchema): array
    {
        // allOf: every branch must pass. Branches are usually `$ref`s the validator
        // cannot resolve, so recurse and keep only branches that carry actionable
        // constraints; a fully-unresolvable allOf is dropped entirely (no-op noise).
        $allOf = $propertySchema['allOf'] ?? null;
        if (is_array($allOf) && $allOf !== []) {
            $allOf = self::withAdditionalPropertiesReadAsMerged($allOf);
            $branches = [];
            foreach ($allOf as $branch) {
                // `false` is the subschema nothing satisfies, so an `allOf` holding one can never
                // pass and no sibling branch can rescue it. Skipping it the way a `true` member is
                // skipped turned `allOf: [false, {type: string}]` into a plain `type: string`: the
                // document said no value is valid and the emitted class accepted every string.
                // Kept in the spelling `DtoValidator` already reads — there is nothing to translate.
                if ($branch === false) {
                    $branches = [false];
                    break;
                }
                if (!is_array($branch)) {
                    continue;
                }
                $extracted = $this->extractValidationConstraints($branch);
                // These branches do not own PHP enum types; each membership assertion must survive.
                if (is_array($branch['enum'] ?? null)) {
                    $extracted['enum'] = $branch['enum'];
                }
                // A fragment the class merge kept apart is the interpreter's to judge (`DtoParts::allOfFragmentSplit()`).
                if ($extracted !== [] && ($branch[DtoParts::JUDGED_HERE] ?? false) === true) {
                    $extracted[DtoParts::JUDGED_HERE] = true;
                }
                if ($extracted !== []) {
                    $branches[] = $extracted;
                }
            }
            if ($branches !== []) {
                // Beside a discriminated union's dispatch, which is an `allOf` of its own.
                $constraints['allOf'] = [...(is_array($constraints['allOf'] ?? null) ? $constraints['allOf'] : []), ...$branches];
            }
        }

        return $constraints;
    }

    /**
     * `$constraints` with the schema's `not` added.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function withNotConstraint(array $constraints, array $propertySchema): array
    {
        // not: value must NOT match the subschema. Forwarded only when the recursively
        // extracted subschema has actionable constraints — a `$ref`-only `not` would
        // extract to an empty schema that every value vacuously satisfies, making the
        // validator's "must not match" check fire a false positive on every value.
        $not = $propertySchema['not'] ?? null;
        // `not: true` forbids every value: `true` is the schema everything matches, so "must NOT
        // match it" can never hold. It was dropped, and the property accepted anything. `not: false`
        // is the mirror — nothing matches `false`, so the keyword constrains nothing — and it stays
        // dropped, which is the same answer the empty-extraction guard below gives.
        if ($this->isVacuousSubschema($not)) {
            // `not: {}` is `not: true`: the empty schema matches everything, so nothing passes.
            $constraints['not'] = true;
        } elseif (is_array($not)) {
            // The members stay, as under `if` / `then` / `else`: no PHP enum holds a value a `not` judges (5.3.4).
            $extractedNot = $this->withItemEnumMembers($this->extractValidationConstraints($not), $not);
            // …and so does a `not` over what extracted to nothing, dropped below.
            if (self::holdsLoosening($extractedNot) || $extractedNot === []) {
                $constraints[self::LOOSENED] = true;
            } else {
                $constraints['not'] = $extractedNot;
            }
        }

        return $constraints;
    }

    /**
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function withTypeListNormalized(array $constraints, array $propertySchema): array
    {
        // OpenAPI 3.1: type: [string, null] → normalize to type: string, nullable: true
        if (array_key_exists('type', $constraints) && is_array($constraints['type'])) {
            $nonNullTypes = array_values(
                array: array_filter($constraints['type'], static fn(mixed $t): bool => is_string($t) && $t !== 'null'),
            );
            if (count($nonNullTypes) < count($constraints['type'])) {
                $constraints['nullable'] = true;
            }
            $constraints['type'] = count($nonNullTypes) === 1 ? $nonNullTypes[0] : $nonNullTypes;
            if ($nonNullTypes === [] && in_array('null', $propertySchema['type'], true)) {
                $constraints['type'] = 'null';
            }
        }

        return $constraints;
    }

    /**
     * The class schema with every property `$unmaterialized` names inlined as a schema nothing
     * materializes — its `$ref`s, union branches included, spelled out. Passed to the outermost
     * extraction only, so the class's nested schemas do not read it.
     *
     * @param array<string, mixed> $schema
     * @param array<string, true> $unmaterialized
     * @return array<string, mixed>
     */
    private function withUnmaterializedPropertiesInlined(array $schema, array $unmaterialized): array
    {
        if ($unmaterialized === [] || !is_array($schema['properties'] ?? null)) {
            return $schema;
        }
        $properties = [];
        foreach ($schema['properties'] as $name => $property) {
            $properties[$name] = is_array($property) && array_key_exists((string)$name, $unmaterialized)
                ? $this->nested->inlineNestedContainerValidation(schema: $property, belowMaterialization: true)
                : $property;
        }
        $schema['properties'] = $properties;

        return $schema;
    }

    /**
     * A union branch whose `allOf` names more than one `$ref`, each reference spelled out as the schema
     * it names; null when one cannot be. `splitBranchReference()` takes one reference apart from what
     * stands beside it; with two, the branch went to the plain `allOf` extraction, which reads a bare
     * reference as no constraint and dropped both — `oneOf: [{type: object}, {allOf: [{$ref: Two},
     * {$ref: One}]}]` one object deeper read the second branch as `{}`, so `{}` matched both and was
     * refused, where the same union on a property was judged by the class it builds. A reference that
     * cannot be spelled out makes the branch unjudgeable, as a branch that extracts to nothing does: a
     * weaker branch over-counts `oneOf`.
     *
     * @param array<string, mixed> $branch
     * @return array<string, mixed>|null
     */
    private function branchWithAllOfReferencesSpelledOut(array $branch): ?array
    {
        $allOf = $branch['allOf'] ?? null;
        if (!is_array($allOf) || !array_is_list($allOf)) {
            return $branch;
        }
        $references = array_filter(
            array: $allOf,
            callback: fn(mixed $fragment): bool => SchemaBranches::isAnnotatedReference($this->schemaClassifier, $fragment),
        );
        // Symfony and yii3 judge a union branch's `allOf` where it stands (`filterInterpreterConstraints()`), over
        // what was built: one reference beside other fragments is spelled out too, or the branch read as its
        // other fragments alone — `{allOf: [$ref Two, {properties: {y}}]}` matched `{"z": -1}`, and a `oneOf`
        // beside it refused it as matching twice (5.3.4).
        $judgedInPlace = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)
            && count($allOf) > count($references);
        if (count($references) < 2 && !($judgedInPlace && count($references) === 1)) {
            return $branch;
        }
        // Pointed at a held fold only where the fragments read nothing of one another (`heldFoldStandsFor()`).
        $evaluatesInPlace = array_key_exists('unevaluatedProperties', $branch) || array_key_exists('unevaluatedItems', $branch);
        $fragments = [];
        foreach ($allOf as $index => $fragment) {
            if (!array_key_exists($index, $references) || !is_array($fragment)) {
                $fragments[] = $fragment;

                continue;
            }
            // A reference whose own body holds this branch again stays unspelled: the branch is unjudgeable there.
            $fragmentRef = $fragment['$ref'] ?? null;
            $spelled = is_string($fragmentRef) && array_key_exists($fragmentRef, $this->refsBeingSpelledOut)
                ? $fragment
                : $this->nested->inlineNestedContainerValidation(
                    schema: $fragment,
                    belowMaterialization: true,
                    standsAlone: !$evaluatesInPlace && $this->nested->noOtherMemberClosesTheObject(allOf: $allOf, member: $index),
                    besideSiblings: count($allOf) > 1,
                );
            // A class that reaches itself is its fold where the mode folds (5.3.5): returned unjudgeable, the
            // branch took the union with it, and `allOf: [{$ref: Tree}, {required: [v]}]` checked nothing.
            $marked = array_key_exists('$ref', $spelled) ? $this->unjudgedReference($spelled) : $spelled;
            if (array_key_exists('$ref', $spelled) && !is_string($marked['x-openapi-recurse'] ?? null)) {
                return null;
            }
            $fragments[] = $marked;
        }
        $branch['allOf'] = $fragments;

        return $branch;
    }

    /**
     * The `$ref` a union branch names, and what stands beside it: `{$ref: X, …siblings}` and
     * `{allOf: [{$ref: X}, …fragments], …}` alike. A branch naming no reference, or more than one
     * inside its `allOf`, comes back whole with no reference.
     *
     * @param array<string, mixed> $branch
     * @return array{0: string|null, 1: array<string, mixed>}
     */
    public function splitBranchReference(array $branch): array
    {
        $ref = $branch['$ref'] ?? null;
        if (is_string($ref)) {
            $beside = [];
            foreach ($branch as $keyword => $value) {
                if ($keyword !== '$ref') {
                    $beside[$keyword] = $value;
                }
            }

            return [$ref, $beside];
        }

        $allOf = $branch['allOf'] ?? null;
        if (!is_array($allOf) || !array_is_list($allOf)) {
            return [null, $branch];
        }
        $refFragments = array_filter(
            array: $allOf,
            callback: fn(mixed $fragment): bool => SchemaBranches::isAnnotatedReference($this->schemaClassifier, $fragment),
        );
        if (count($refFragments) !== 1) {
            return [null, $branch];
        }
        $refIndex = array_key_first($refFragments);
        /** @var string $ref */
        $ref = $refFragments[$refIndex]['$ref'];
        $fragments = [];
        foreach ($allOf as $index => $fragment) {
            if ($index !== $refIndex) {
                $fragments[] = $fragment;
            }
        }
        $beside = [];
        foreach ($branch as $keyword => $value) {
            if ($keyword !== 'allOf') {
                $beside[$keyword] = $value;
            } elseif ($fragments !== []) {
                $beside['allOf'] = $fragments;
            }
        }

        return [$ref, $beside];
    }

    /**
     * A union branch naming `$ref`, with the constraints of what stands beside the reference.
     *
     * Both apply (OpenAPI 3.1 reads siblings of a `$ref` as one more `allOf` member). A branch "is that
     * class" is flat, because the interpreters read `x-php-instanceof` only on the branch itself;
     * runtime judges the siblings next to it and Symfony leaves them to the class. A spelled-out target
     * and its siblings become an `allOf`. A target no mode can judge leaves the siblings alone, as
     * before — or nothing, and the union is unvalidatable.
     *
     * @param array<string, mixed> $beside
     * @param array<string, mixed> $branch the branch as written, to tell whether it is a class of its own
     * @param bool $nothingBuildsIt whether the inlining left the reference where no class is built for it
     *                              ({@see branchReferenceIsUnjudged()})
     * @return array<string, mixed>
     */
    private function unionRefBranch(string $ref, array $beside, array $branch, bool $nothingBuildsIt = false): array
    {
        $target = $this->unionRefTarget(ref: $ref, nothingBuildsIt: $nothingBuildsIt);
        if ($target === []) {
            return $beside;
        }
        if ($beside === []) {
            return $target;
        }

        $asserting = [];
        foreach ($beside as $keyword => $value) {
            if (!in_array($keyword, ['nullable', 'readOnly'], true)) {
                $asserting[$keyword] = $value;
            }
        }
        if (array_key_exists('x-php-instanceof', $target)) {
            // `{$ref: X, nullable: true}` is "X or null": the class check stays, and the `nullable`
            // beside it lets the null through. Reduced to the bare `nullable`, the branch admitted any
            // value — a `oneOf` then refused every value of its other branch as matching twice.
            if ($asserting === []) {
                return [...$target, ...$beside];
            }
            // A branch typed by a class of its own — an object reference beside keys that describe more
            // of it — need not extend X, so it is not "is X" either: that class checks itself. Siblings
            // that write no such class (`{type: object, allOf: [{$ref: X}]}`, a `maximum` beside the
            // reference) leave the branch typed `X`: kept alone, they matched every object, and a
            // `oneOf` refused each valid value of its other branch as matching twice.
            if (!$this->unionRefBranchIsAClassOfItsOwn($ref, $branch)) {
                // Both apply: a `type` beside the reference that leaves null out (`{$ref: Olive, type:
                // object}`) refuses the null Olive admits. Merged flat, the target's `nullable` won,
                // and runtime took a null no other mode did.
                $siblingType = $asserting['type'] ?? null;
                if (
                    $siblingType !== null
                    && !$this->schemaClassifier->honoursNullable($beside)
                    && $siblingType !== 'null'
                    && !(is_array($siblingType) && in_array('null', $siblingType, true))
                ) {
                    return [...$beside, ...array_diff_key($target, ['nullable' => true])];
                }

                return [...$beside, ...$target];
            }

            return $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
                ? $this->runtimeSpelledOutClassBranch(ref: $ref, branch: $branch, beside: $beside)
                : $beside;
        }
        if ($asserting === []) {
            return [...$target, ...$beside];
        }
        // `unevaluated*` reads what the applicators beside it evaluate: the target stays one of them. Moved into
        // an `allOf` member of its own, the keyword saw none of the target's keys, and `{allOf: [{$ref: Tree}],
        // unevaluatedProperties: false}` as a union branch refused every key Tree declares (5.4.0).
        if (array_key_exists('unevaluatedProperties', $asserting) || array_key_exists('unevaluatedItems', $asserting)) {
            return [...$beside, 'allOf' => [$target, ...(is_array($beside['allOf'] ?? null) ? $beside['allOf'] : [])]];
        }

        return ['allOf' => [$target, $asserting], ...array_diff_key($beside, $asserting)];
    }

    /**
     * Whether the reference a union branch names — its own, or the one inside its `allOf` — was left by the
     * inlining where it would have written the target out ({@see UNJUDGED_REFERENCE}): no class is built for the
     * branch there.
     *
     * @param array<string, mixed> $branch
     */
    private static function branchReferenceIsUnjudged(array $branch): bool
    {
        if (array_key_exists('$ref', $branch)) {
            return array_key_exists(self::UNJUDGED_REFERENCE, $branch);
        }
        foreach (is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [] as $fragment) {
            if (is_array($fragment) && array_key_exists('$ref', $fragment) && array_key_exists(self::UNJUDGED_REFERENCE, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runtime: a `$ref` branch with keywords beside it that is a class of its own, spelled out in full —
     * the target's checks and the siblings', every enum as its members.
     *
     * `withOwnUnionBranchClassMarked()` replaces the spelling with "is that class" where it can. It
     * cannot beside a member that admits an object — a map, a free-form object, an untyped branch: a
     * payload the class refuses stays the raw array that member holds, and only the spelling still
     * judges it. Spelled by its siblings alone, the branch lost the target's `required`, types and
     * lengths, and a sibling enum had moved into an enum class: `{$ref: Sienna, properties: {raven:
     * {enum: [0]}}}` beside a map of booleans let `{"tern": 5}` and `{"raven": 3}` through as that map.
     *
     * @param array<string, mixed> $branch the branch as written
     * @param array<string, mixed> $beside the siblings as extracted, kept where the target cannot be spelled
     * @return array<string, mixed>
     */
    private function runtimeSpelledOutClassBranch(string $ref, array $branch, array $beside): array
    {
        // A target whose own body holds this branch again is judged there by its class, as an unspellable one is.
        return $this->spellingOutReference(
            ref: $ref,
            spellOut: fn(): array => $this->runtimeClassBranchSpelledOut(ref: $ref, branch: $branch, beside: $beside),
            onCycle: $beside,
        );
    }

    /**
     * Inline `allOf` fragments read as the one object a class merge builds from them, for `additionalProperties`:
     * the last fragment that declares it decides, over every key the fragments declare — as runtime reads the
     * class it builds (5.3.4). Judged fragment by fragment, `{additionalProperties: false, properties: {b}}`
     * refused the `a` its sibling declares, where the union branch it stood in was a class beside the other
     * modes and accepted `{"a": 1}`. A fragment naming a `$ref` leaves the list as written.
     *
     * @param array<mixed> $allOf
     * @return array<mixed>
     */
    private static function withAdditionalPropertiesReadAsMerged(array $allOf): array
    {
        $decider = null;
        $properties = [];
        $patternProperties = [];
        foreach ($allOf as $index => $fragment) {
            if (!is_array($fragment)) {
                continue;
            }
            if (array_key_exists('$ref', $fragment)) {
                return $allOf;
            }
            if (array_key_exists('additionalProperties', $fragment)) {
                $decider = $index;
            }
            foreach (is_array($fragment['properties'] ?? null) ? $fragment['properties'] : [] as $name => $ignored) {
                $properties[$name] = true;
            }
            foreach (is_array($fragment['patternProperties'] ?? null) ? $fragment['patternProperties'] : [] as $pattern => $ignored) {
                $patternProperties[$pattern] = true;
            }
        }
        if ($decider === null || count(array_filter($allOf, is_array(...))) < 2) {
            return $allOf;
        }
        $read = [];
        foreach ($allOf as $index => $fragment) {
            if (!is_array($fragment) || !array_key_exists('additionalProperties', $fragment)) {
                $read[$index] = $fragment;

                continue;
            }
            if ($index !== $decider) {
                $read[$index] = array_diff_key($fragment, ['additionalProperties' => true]);

                continue;
            }
            $own = is_array($fragment['properties'] ?? null) ? $fragment['properties'] : [];
            $ownPatterns = is_array($fragment['patternProperties'] ?? null) ? $fragment['patternProperties'] : [];
            // `+`, not a spread: a property named `1` is an integer key a spread renumbers.
            $fragment['properties'] = $own + $properties;
            if ($patternProperties !== []) {
                $fragment['patternProperties'] = $ownPatterns + $patternProperties;
            }
            $read[$index] = $fragment;
        }

        return $read;
    }

    /**
     * `$extraction()` with every reference in `$refs` marked as being spelled out.
     *
     * @param list<string> $refs
     * @param callable(): array<string, mixed> $extraction
     * @return array<string, mixed>
     */
    private function withReferencesBeingSpelledOut(array $refs, callable $extraction): array
    {
        if ($refs === []) {
            return $extraction();
        }
        $before = $this->refsBeingSpelledOut;
        foreach ($refs as $ref) {
            $this->refsBeingSpelledOut[$ref] = true;
        }

        try {
            return $extraction();
        } finally {
            $this->refsBeingSpelledOut = $before;
        }
    }

    /**
     * The `$ref` each fragment of a branch's `allOf` names.
     *
     * @param array<string, mixed> $branch
     * @return list<string>
     */
    private function allOfReferenceNames(array $branch): array
    {
        $names = [];
        foreach (is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [] as $fragment) {
            if (is_array($fragment) && is_string($fragment['$ref'] ?? null)) {
                $names[] = $fragment['$ref'];
            }
        }

        return $names;
    }

    /**
     * `$spellOut()` with `$ref` marked as being spelled out; `$onCycle` when it already is — the
     * reference re-entered through its own body (`$refsBeingSpelledOut`).
     *
     * @template T
     * @param callable(): T $spellOut
     * @param T $onCycle
     * @return T
     */
    private function spellingOutReference(string $ref, callable $spellOut, mixed $onCycle): mixed
    {
        if (array_key_exists($ref, $this->refsBeingSpelledOut) || $this->run->extraction->spelledOutBranches >= self::SPELLED_OUT_BRANCHES_PER_EXTRACTION) {
            return $onCycle;
        }
        $this->run->extraction->spelledOutBranches++;
        $before = $this->refsBeingSpelledOut;
        $this->refsBeingSpelledOut[$ref] = true;

        try {
            return $spellOut();
        } finally {
            $this->refsBeingSpelledOut = $before;
        }
    }

    /**
     * @param array<string, mixed> $branch the branch as written
     * @param array<string, mixed> $beside the siblings as extracted
     * @return array<string, mixed>
     */
    private function runtimeClassBranchSpelledOut(string $ref, array $branch, array $beside): array
    {
        $inlinedTarget = $this->nested->inlineNestedContainerValidation(schema: ['$ref' => $ref], belowMaterialization: true);
        $target = array_key_exists('$ref', $inlinedTarget) ? [] : $this->extractValidationConstraints(propertySchema: $inlinedTarget);
        // A class that reaches itself, cut short, is the type it declares (5.3.5): extracted to nothing, the
        // branch took the union with it, and the deserializer, told nothing of the `{type: object}` beside it,
        // built the class and refused the payload that member did not fit.
        if ($target === [] && $this->nested->refReachesItself($ref)) {
            $target = $this->unjudgedReferenceType(['$ref' => $ref]);
        }
        if ($target === []) {
            return $beside;
        }
        [, $siblings] = $this->splitBranchReference($branch);
        $asserting = [];
        foreach ($siblings as $keyword => $value) {
            if (!in_array($keyword, ['nullable', 'readOnly'], true)) {
                $asserting[$keyword] = $value;
            }
        }
        $spelledSiblings = $this->extractValidationConstraints(
            propertySchema: $this->nested->inlineNestedContainerValidation(schema: $asserting, belowMaterialization: true),
        );
        $permissions = array_intersect_key($beside, ['nullable' => true]);

        return $spelledSiblings === []
            ? [...$target, ...$permissions]
            : ['allOf' => [$target, $spelledSiblings], ...$permissions];
    }

    /**
     * Whether a union branch naming `$ref` is typed by a class written for the branch itself, rather than
     * by the class the reference names: what `unionBranchTypeOfItsOwn()` decides, with a bare reference
     * resolved against the document whose constraints are being extracted.
     *
     * @param array<string, mixed> $branch
     */
    private function unionRefBranchIsAClassOfItsOwn(string $ref, array $branch): bool
    {
        if (!array_key_exists('$ref', $branch)) {
            return $this->inheritance->unionBranchTypeOfItsOwn($branch, '') === 'class';
        }
        $refClass = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
        $definition = $this->run->dtoSchemas()[$refClass] ?? null;

        // `referencedObjectSharedWithSiblings()`: only an `unevaluatedProperties` beside an object
        // reference merges the two into a class of the branch's own.
        return array_key_exists('unevaluatedProperties', $branch)
            && !array_key_exists('allOf', $branch)
            && is_array($definition)
            && $this->registry->isObjectDtoComponent($refClass)
            && !array_key_exists('oneOf', $definition)
            && !array_key_exists('anyOf', $definition);
    }

    /**
     * What a `$ref` union branch is checked by, in this mode.
     *
     * Laravel and yii3 validate the raw payload, so the branch is spelled out: an enum as its members,
     * an object as its properties. Symfony and runtime hydrate the class the reference names, so the
     * branch is "is that class" — except where no class is hydrated: a free-form object is typed
     * `array`, and is spelled out in every mode. `[]` when nothing can judge it.
     *
     * A target that admits null itself — `nullable: true`, or 3.1's `type: [object, "null"]` — carries
     * that `nullable` onto the branch, as an inline branch does: the class check and the spelled-out
     * object both refused the null the reference allows.
     *
     * @return array<string, mixed>
     */
    private function unionRefTarget(string $ref, bool $nothingBuildsIt = false): array
    {
        $target = $this->unionRefTargetChecks(ref: $ref, nothingBuildsIt: $nothingBuildsIt);
        if ($target === [] || !$this->schemaClassifier->componentAdmitsNull($this->registry->localComponentDefinition($ref) ?? [])) {
            return $target;
        }

        return [...$target, 'nullable' => true];
    }

    /**
     * The checks of `unionRefTarget()`, before the target's own null is carried.
     *
     * @return array<string, mixed>
     */
    private function unionRefTargetChecks(string $ref, bool $nothingBuildsIt = false): array
    {
        // A branch a cycle or the bound stops keeps the type its target declares.
        if (array_key_exists($ref, $this->spelledOutUnionRefs) || $this->run->extraction->spelledOutBranches >= self::SPELLED_OUT_BRANCHES_PER_EXTRACTION) {
            return $this->unjudgedReference(['$ref' => $ref, self::UNJUDGED_REFERENCE => true]);
        }
        $this->run->extraction->spelledOutBranches++;
        $spelledOutBefore = $this->spelledOutUnionRefs;
        $this->spelledOutUnionRefs[$ref] = true;
        try {
            $branchClass = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
            $definition = $this->run->dtoSchemas()[$branchClass] ?? null;
            if (is_array($definition) && $this->shapes->isFreeFormObjectSchema($definition)) {
                return $this->extractValidationConstraints($definition);
            }
            // The qualified name in every mode: Symfony's interpreter resolved a short one against its
            // own namespace, so a member of an external document (`--ref`, another namespace) matched
            // nothing — `{"sable": {"robin": false}}` "does not match any oneOf branch".
            $qualifiedBranchClass = $this->qualifiedClassName($branchClass);
            // Symfony: a class that reaches itself, named where nothing builds it — a union inside an `allOf`
            // member, whose value is the class the `allOf` builds. Any other class is written out there by the
            // inlining; this one is folded instead (5.3.8), and left as "is that class" it matched no built
            // value: `allOf: [{anyOf: [$ref Pebble], minProperties: 1}, $ref Four]` refused every payload
            // (5.3.12). Its fold judges the built object by its payload view, and the decoded array as it is.
            // A union component that reaches itself as well: "is that interface" is as untrue of the built value.
            if ($nothingBuildsIt && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY && $this->nested->refReachesItself($ref)) {
                $marker = $this->recursiveReferenceMarker($ref);
                if ($marker !== []) {
                    return $marker;
                }
            }
            // Laravel and laravel-data spell the branch out for their interpreter; Symfony keeps "is that
            // interface" for a union component and carries its members (the mode's answer, see
            // `ModeEmitter::unionRefBranchChecks()`).
            $modeChecks = $this->modeEmitter()->unionRefBranchChecks(ref: $ref, qualifiedBranchClass: $qualifiedBranchClass, definition: $definition);
            if ($modeChecks !== null) {
                return $modeChecks;
            }
            if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3) {
                // A class that reaches itself is its fold, re-entered: spelled out again at every branch that
                // names it, a schema of six such branches came to 150 MB (5.3.5).
                $marker = $this->nested->refReachesItself($ref) ? $this->recursiveReferenceMarker($ref) : [];
                if ($marker !== []) {
                    return $marker;
                }
                // Any other class is its fold too, held by the class's own file and pointed at from here: spelled
                // out, every class of a chain of `$ref` union branches carried the whole tail below it (5.4.0).
                $marker = $this->foldHeldByItsClass(branchClass: $branchClass, qualifiedBranchClass: $qualifiedBranchClass);
                if ($marker !== []) {
                    return $marker;
                }
                $inlined = $this->nested->inlineNestedContainerValidation(schema: ['$ref' => $ref], belowMaterialization: true);

                return array_key_exists('$ref', $inlined) ? [] : $this->extractValidationConstraints($inlined);
            }
            // Runtime gets the name only of a class that is emitted: a reference to anything else stays
            // as unjudgeable as before.
            $isEmittedClass = array_key_exists($branchClass, $this->run->dtoSchemas()) || array_key_exists($branchClass, $this->run->enumSchemas());
            if ($branchClass === 'mixed' || (!$isEmittedClass && $this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY)) {
                return [];
            }
            // Runtime: a union component of classes is spelled as its members, as the bare `$ref` is
            // (`runtimeClassUnionSpelledOut()`). "Is that interface" named no member to build, and
            // `DtoDeserializer` refused every object as "Unsupported type".
            if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
                $spelled = $this->runtimeClassUnionSpelledOut(['$ref' => $ref]);
                if (!array_key_exists('$ref', $spelled)) {
                    return $this->extractValidationConstraints($spelled);
                }
            }

            // No class is written for a list, a map or a value alias: one that holds itself, left a reference
            // where its unrolling stops, is the type it declares there. "Is that class" named a class that does
            // not exist, and runtime's constraints refused every list three levels down (5.3.12).
            if ($this->nested->inlineArrayAliasForConstraints(['$ref' => $ref]) !== ['$ref' => $ref]) {
                return $this->unjudgedReferenceType(['$ref' => $ref]);
            }

            return ['x-php-instanceof' => $qualifiedBranchClass];
        } finally {
            $this->spelledOutUnionRefs = $spelledOutBefore;
        }
    }

    /**
     * The class a `$ref` met while building a constraint names, in whichever document it points to:
     * resolved against the document of the schema being rendered, the root spec otherwise.
     *
     * The constraint builders that asked "is this a component?" read `#/components/schemas/` only, so
     * a reference into another document was nothing to them — yii3 left a discriminated union of
     * another document undispatched and an enum of another document unchecked below a container.
     */
    public function constraintRefClassName(string $ref): ?string
    {
        return $this->nested->nestedRefClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
    }

    /**
     * {@see nestedScalarRefDefinition()} for a `$ref` met while building a constraint, in whichever
     * document it points to — see {@see constraintRefClassName()}.
     *
     * @return array<string, mixed>|null
     */
    private function constraintRefScalarDefinition(string $ref): ?array
    {
        return $this->nested->nestedScalarRefDefinition($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
    }

    /**
     * Symfony mode: whether a `$ref` two containers deep names a discriminated union component the
     * serializer builds — an interface whose `#[DiscriminatorMap]` names every member, none of them
     * written by another document. See `nestedContainerValueBaseDocType()`.
     */
    public function symfonyBuildsNestedUnionRef(string $ref, ?string $currentSourceFile): bool
    {
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY) {
            return false;
        }
        $className = $this->nested->nestedRefClassName($ref, $currentSourceFile);
        $definition = $className === null ? null : $this->run->dtoSchemas()[$className] ?? null;

        return $className !== null
            && array_key_exists($className, $this->run->discriminatorSchemas())
            && is_array($definition)
            && $this->shapes->rendersAsUnion($definition)
            && !$this->symfonyUnionClassHasMemberWrittenElsewhere($className);
    }

    /**
     * {@see symfonyUnionHasMemberWrittenElsewhere()} for the union's class: a list item or map value
     * typed with it is held as the decoded array too, the class kept beside it for a DTO built by hand.
     */
    public function symfonyUnionClassHasMemberWrittenElsewhere(string $baseClass): bool
    {
        if (!$this->inheritance->isOneOfDiscriminatorBase($baseClass)) {
            return false;
        }
        foreach ($this->run->discriminatorSchemas()[$baseClass]['mapping'] as $memberClass) {
            if ($this->inheritance->memberIsWrittenByItsOwnDocument($memberClass, $baseClass)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function markInlineEnumValidation(array $schema): array
    {
        if (
            is_array($schema['enum'] ?? null)
            && $schema['enum'] !== []
            && !$this->enums->canGenerateBackedEnumFromSchema($schema)
        ) {
            $schema['x-php-inline-enum'] = true;
        }

        if (is_array($schema['items'] ?? null)) {
            $schema['items'] = $this->markInlineEnumValidation($schema['items']);
        }

        return $schema;
    }

    /**
     * An item's enum members, kept in the constraints although the item became a PHP enum.
     *
     * The enum TYPE is the check only where something casts to it, and not every mode does: yii3's
     * hydrator left the items strings, so `["z"]` passed, and Laravel refused it at hydration — a
     * ValueError, a 500 — because no `field.*` rule existed. The members let the interpreter judge an
     * item whatever it holds; a hydrated enum compares by its backing value.
     *
     * @param array<string, mixed> $extracted
     * @param array<string, mixed> $itemSchema
     * @return array<string, mixed>
     */
    private function withItemEnumMembers(array $extracted, array $itemSchema): array
    {
        if (array_key_exists('enum', $extracted)) {
            return $extracted;
        }
        $members = $itemSchema['enum'] ?? null;
        $ref = $itemSchema['$ref'] ?? null;
        // Any document, not only local pointers: an enum of another document as a map value or a list
        // item kept nothing, and yii3 accepted `{"ka": 5}` and `{"ka": null}` against `enum: [-6]`. The
        // members alone: the target's `type` beside them reported a query value that is no member
        // twice, once as the wrong type it stayed uncast.
        if (!is_array($members) && is_string($ref)) {
            $members = $this->constraintRefScalarDefinition($ref)['enum'] ?? null;
        }

        return is_array($members) && $members !== [] ? ['enum' => $members] + $extracted : $extracted;
    }

    /**
     * Whether a member of the schema's own `anyOf` / `oneOf` is `{type: null}` (or lists `null` among its types).
     */
    private static function aUnionMemberIsTypedNull(mixed $schema): bool
    {
        if (!is_array($schema)) {
            return false;
        }
        foreach (['anyOf', 'oneOf'] as $unionKey) {
            foreach (is_array($schema[$unionKey] ?? null) ? $schema[$unionKey] : [] as $member) {
                $type = is_array($member) ? ($member['type'] ?? null) : null;
                if ($type === 'null' || (is_array($type) && in_array('null', $type, true))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether no value matches the schema: `false`, or a `not` of a schema every value matches.
     */
    private function isNeverSubschema(mixed $schema, int $depth = 0, bool $byKinds = true): bool
    {
        if ($schema === false) {
            return true;
        }
        if (!is_array($schema) || $depth > 16) {
            return false;
        }
        if (array_key_exists('not', $schema) && $this->isVacuousSubschema($schema['not'])) {
            return true;
        }
        // An `allOf` with a member no value matches, or a union none of whose members any value matches: merged
        // with the members beside it, `allOf: [false, {…}]` lost its `false` and took what the rest took (5.3.4).
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            if ($this->isNeverSubschema($member, $depth + 1, $byKinds)) {
                return true;
            }
        }
        foreach (['anyOf', 'oneOf'] as $unionKey) {
            $members = $schema[$unionKey] ?? null;
            if (!is_array($members) || $members === []) {
                continue;
            }
            $everyMemberIsNever = true;
            foreach ($members as $member) {
                if (!$this->isNeverSubschema($member, $depth + 1, $byKinds)) {
                    $everyMemberIsNever = false;
                    break;
                }
            }
            if ($everyMemberIsNever) {
                return true;
            }
        }

        // A `type` and an `enum` / `const` that share no kind — `{type: object, allOf: [{enum: [null, 2.5]}]}`
        // — admit no value either: read as a class branch, it hid the `unevaluatedProperties` beside it (5.3.4).
        // Only with no `$ref` in it, whose target this reading cannot see.
        return $byKinds && !str_contains((string)json_encode($schema), '"$ref"') && SchemaKinds::admitted(schema: $schema, convention: false) === [];
    }

    /**
     * `{}`, `true`, or a subschema of annotations only: it matches every value.
     *
     * Such a subschema extracts to `[]` exactly like an unreadable `$ref`, and every guard that drops
     * an empty extraction dropped it too — `not: {}` then refused nothing and `if: {}` never applied its
     * `then`. The two have to be told apart BEFORE the extraction erases the difference.
     */
    private function isVacuousSubschema(mixed $schema): bool
    {
        if ($schema === true) {
            return true;
        }
        if (!is_array($schema)) {
            return false;
        }
        foreach ($schema as $keyword => $value) {
            // An empty `properties` (`{properties: {}}`) asserts nothing either: as a union branch it matches
            // every value, and counted as one it no longer took the whole `oneOf` with it — `{}` for `oneOf:
            // [{properties: {}}, $ref Four]` matched both and was accepted (5.3.4). Entries, even `true` ones,
            // are not nothing: they mark their names evaluated for an `unevaluatedProperties`.
            if ($keyword === 'properties' && $value === []) {
                continue;
            }
            // `not` of a schema nothing matches (`not: false`, `not: {not: {}}`) asserts nothing: dropped as
            // nothing, the `not` ABOVE it vanished with it — `not: {not: {not: false}}` forbade nothing
            // instead of everything (5.3.4).
            if ($keyword === 'not' && $this->isNeverSubschema($value)) {
                continue;
            }
            // `allOf` of schemas that assert nothing: always true. Dropped as unvalidatable instead, `if: {allOf: [true]}`
            // lost its `if` with it (5.3.4). Not an `anyOf` with such a member: true as well, but its other members
            // still evaluate keys an `unevaluatedProperties` reads.
            if ($keyword === 'allOf' && is_array($value) && $value !== [] && array_filter($value, fn(mixed $member): bool => !$this->isVacuousSubschema($member)) === []) {
                continue;
            }
            if (
                !is_string($keyword)
                || (!in_array($keyword, self::ANNOTATION_ONLY_KEYWORDS, true) && !str_starts_with($keyword, 'x-'))
                || $keyword === 'x-openapi-recurse'
                || $keyword === 'x-php-instanceof'
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a schema holds a `$ref`, or an `allOf` branch that is one: its `properties` then narrow
     * the referenced class at the use site rather than describe a class of their own.
     *
     * @param array<string, mixed> $schema
     */
    private function hasReferenceBranch(array $schema): bool
    {
        if (is_string($schema['$ref'] ?? null)) {
            return true;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            if (is_array($branch) && is_string($branch['$ref'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recursively re-extracts subschema-bearing constraint keys so that $ref-only / otherwise
     * unvalidatable subschemas don't survive verbatim into the generated constraints (the
     * validator can't resolve $ref and would either silently skip or — for `if` — falsely match).
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function scrubUnvalidatableSubschemas(array $constraints, bool $propertiesBesideReference = false): array
    {
        // Single-subschema keys: drop the key entirely when it extracts to nothing.
        foreach (['items', 'contains', 'propertyNames', 'if', 'then', 'else', 'contentSchema'] as $key) {
            if (!array_key_exists($key, $constraints) || !is_array($constraints[$key])) {
                continue;
            }
            // The always-true schema is not "nothing": `if: {}` always applies `then`, `contains: {}`
            // still wants one item, `items: {}` evaluates every item for `unevaluatedItems`.
            if ($this->isVacuousSubschema($constraints[$key])) {
                $constraints[$key] = true;

                continue;
            }
            $extracted = $this->extractValidationConstraints($constraints[$key]);
            // No PHP enum holds what these judge — an item is checked by the interpreter, and a condition, a
            // `contains` or a key name types nothing — so the members stay: `else: {enum: [a]}` under an
            // `unevaluatedProperties` was dropped, and every value passed it (5.3.4).
            if ($key !== 'contentSchema') {
                $extracted = $this->withItemEnumMembers($extracted, $constraints[$key]);
            }
            if ($extracted === []) {
                $constraints = array_diff_key($constraints, [$key => true]);
            } else {
                $constraints[$key] = $extracted;
            }
        }

        // additionalProperties / unevaluatedProperties / unevaluatedItems may be a bool
        // (keep verbatim) or a schema (scrub). A schema that scrubs to [] means "allow
        // anything" — a no-op for these keywords — so the key is dropped.
        foreach (['additionalProperties', 'unevaluatedProperties', 'unevaluatedItems'] as $boolOrSchemaKey) {
            if (!array_key_exists($boolOrSchemaKey, $constraints) || !is_array($constraints[$boolOrSchemaKey])) {
                continue;
            }
            // `additionalProperties: {}` evaluates the extra keys, which `unevaluatedProperties` reads.
            if ($this->isVacuousSubschema($constraints[$boolOrSchemaKey])) {
                $constraints[$boolOrSchemaKey] = true;

                continue;
            }
            $extracted = $this->extractValidationConstraints($constraints[$boolOrSchemaKey]);
            // Every value these judge is checked by the interpreter, an `unevaluated*` one too: no PHP enum holds
            // it, so the members stay — `unevaluatedProperties: {enum: [one]}` judged nothing (5.3.4).
            $extracted = $this->withItemEnumMembers($extracted, $constraints[$boolOrSchemaKey]);
            if ($extracted === []) {
                $constraints = array_diff_key($constraints, [$boolOrSchemaKey => true]);
            } else {
                $constraints[$boolOrSchemaKey] = $extracted;
            }
        }

        // Schema-map keys: scrub each value, drop empties; drop the whole key if none remain.
        $judgesOtherKeys = array_key_exists('additionalProperties', $constraints) || array_key_exists('unevaluatedProperties', $constraints);
        foreach (['properties', 'patternProperties', 'dependentSchemas'] as $key) {
            if (!array_key_exists($key, $constraints) || !is_array($constraints[$key])) {
                continue;
            }
            $scrubbed = [];
            foreach ($constraints[$key] as $name => $subSchema) {
                // `false` admits nothing, which makes that entry the entire point of the keyword —
                // `dependentSchemas: {a: false}` says "an object carrying `a` is invalid". Skipped
                // with the unvalidatable subschemas, it said nothing at all. `true` constrains
                // nothing and is dropped like any subschema that scrubs to empty.
                if ($subSchema === false) {
                    $scrubbed[$name] = false;

                    continue;
                }
                // `true` / `{}` checks nothing but still EVALUATES the key: `additionalProperties:
                // false` and `unevaluatedProperties` must not see it as an extra one.
                if ($this->isVacuousSubschema($subSchema)) {
                    $scrubbed[$name] = true;

                    continue;
                }
                if (!is_array($subSchema)) {
                    continue;
                }
                $extracted = $this->extractValidationConstraints($subSchema);
                // A property's enum moved into a PHP enum only where its object became a class that
                // declares it. Beside a reference the object is the referenced class, whose property
                // never heard of the narrowing: `allOf: [$ref: Coral], properties: {bee: {enum: [3]}}`
                // lost its members and accepted any `bee`. A hydrated enum compares by its value.
                if ($propertiesBesideReference && $key === 'properties') {
                    $extracted = $this->withItemEnumMembers($extracted, $subSchema);
                }
                if ($extracted !== []) {
                    $scrubbed[$name] = $extracted;
                } elseif ($key !== 'dependentSchemas' && $judgesOtherKeys) {
                    // A DECLARED key whose schema extracts to nothing — a `$ref` to the class that
                    // checks it — is still declared: dropped, `additionalProperties` judged it as an
                    // extra key, and `{lid: {$ref: Shape}}, additionalProperties: false` refused `lid`.
                    $scrubbed[$name] = true;
                }
            }
            if ($scrubbed === []) {
                $constraints = array_diff_key($constraints, [$key => true]);
            } else {
                $constraints[$key] = $scrubbed;
            }
        }

        // prefixItems is positional — keep an empty slot as [] (a no-op constraint) rather than
        // shifting indices.
        if (array_key_exists('prefixItems', $constraints) && is_array($constraints['prefixItems'])) {
            $scrubbed = [];
            foreach ($constraints['prefixItems'] as $subSchema) {
                // A BOOLEAN member turned into `[]` here, and for `false` that is its exact opposite:
                // `[]` is the empty schema and the empty schema accepts everything, so a document
                // closing a tuple position emitted a class that took anything there. `true` really is
                // the empty schema, so only `false` needs saying — kept in the spelling
                // `DtoValidator::expandBooleanSubschemas()` already reads.
                if (is_bool($subSchema)) {
                    $scrubbed[] = $subSchema === false ? false : [];

                    continue;
                }
                $scrubbed[] = is_array($subSchema) ? $this->extractValidationConstraints($subSchema) : [];
            }
            $constraints['prefixItems'] = $scrubbed;
        }

        return $constraints;
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    public function applyDiscriminatorPropertyEnumIfNeeded(
        string $ownerClassName,
        string $propertyName,
        array $propertySchema,
    ): array {
        $discriminator = $this->run->discriminatorSchemas()[$ownerClassName] ?? null;
        if ($discriminator === null || $discriminator['propertyName'] !== $propertyName) {
            return $propertySchema;
        }

        $propertySchema['type'] = 'string';
        $propertySchema['enum'] = UnionModel::discriminatorValues(
            mapping: $discriminator['mapping'],
            tagEnum: $this->registry->tagEnum(schema: ['properties' => [$propertyName => $propertySchema]], tag: $propertyName),
        );

        return $propertySchema;
    }

    /**
     * `{type: null}`, or the `nullable` one beside a `oneOf` stands for (`OR_NULL_BRANCH`): a branch that is null alone.
     */
    private static function isNullBranchConstraint(mixed $branch): bool
    {
        return is_array($branch) && ($branch['type'] ?? null) === 'null' && array_diff(array_keys($branch), ['type', 'nullable']) === [];
    }

    /**
     * A discriminated `oneOf` property checked the way it is hydrated: by the variant its discriminator
     * names. Matched branch by branch instead, a payload that fit none was reported against EVERY
     * branch — `{"kind": "circle"}` was told it lacks `side` as well as `radius` — and once each error
     * is keyed by its own field, a client highlights fields of a variant it never sent.
     *
     * Null when a branch is not a `$ref` the mapping names: then there is no variant to dispatch to,
     * and the branch-by-branch match stays.
     *
     * @param array<int|string, mixed> $variants
     * @param array<int, mixed> $branchConstraints
     * @param array<array-key, string> $classMap
     * @return array<string, mixed>|null
     */
    public function laravelDiscriminatorDispatch(
        array $variants,
        array $branchConstraints,
        string $propertyName,
        array $classMap,
    ): ?array {
        $branchByClass = [];
        $acceptsNull = false;
        foreach (array_values($variants) as $index => $variant) {
            $branch = $branchConstraints[$index] ?? null;
            if (self::isNullBranchConstraint($branch)) {
                $acceptsNull = true;

                continue;
            }
            $ref = is_array($variant) ? ($variant['$ref'] ?? null) : null;
            $class = is_string($ref) ? $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile()) : 'mixed';
            if (!is_array($branch) || !in_array($class, $classMap, true)) {
                return null;
            }
            $branchByClass[$class] = $branch;
        }
        // `nullable: true` beside the union is appended as one more branch, past the variants.
        foreach ($branchConstraints as $branchConstraint) {
            $acceptsNull = $acceptsNull || self::isNullBranchConstraint($branchConstraint);
        }

        $allOf = [[
            'required' => [$propertyName],
            'properties' => [$propertyName => ['enum' => array_map('strval', array_keys($classMap))]],
        ]];
        foreach ($classMap as $value => $class) {
            $allOf[] = [
                'if' => ['type' => 'object', 'properties' => [$propertyName => ['const' => (string)$value]], 'required' => [$propertyName]],
                'then' => $branchByClass[$class] ?? [],
            ];
        }

        // `type` at the top, where the rule map turns it into `array` — and `nullable` into `nullable`.
        // The discriminator stays for the hydrator, which builds the variant it names.
        $dispatched = [
            'type' => 'object',
            'allOf' => $allOf,
            'x-discriminator-property' => $propertyName,
            'x-discriminator-map' => $classMap,
        ];

        return $acceptsNull ? [...$dispatched, 'nullable' => true] : $dispatched;
    }

    private function modeEmitter(): ModeEmitter
    {
        return $this->modeEmitter ?? throw new LogicException('The run has no mode emitter yet.');
    }

    /**
     * A reference nothing else judges, judged by what its target says: in yii3 the whole target,
     * re-entered through a `x-openapi-recurse` marker; elsewhere the type it declares.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function unjudgedReference(array $schema): array
    {
        $type = $this->unjudgedReferenceType($schema);
        $ref = $schema['$ref'] ?? null;
        // yii3 alone: its fold is marked to judge a built DTO by its payload view as well as the decoded array
        // (`InterpreterConstraintFilter::interpreterRecursiveFold()`). Symfony hydrates more than it marks.
        // A target that declares no `type` — a union component — is folded all the same.
        // The type alone judges less than the class does (`LOOSENED`). Not in the Laravel modes: they pick the
        // member of a union of classes to build by these checks, and the type is what tells the members apart.
        // Nor in runtime, whose body the wire schema judges whole: its checks only pick what to build.
        $picksByChecks = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA, GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME], true);
        $typeAlone = $type === [] || $picksByChecks ? $type : [...$type, self::LOOSENED => true];
        // The Laravel modes point at their own folds while they collect them. Not runtime, whose fold is the
        // class's wire schema and judges a decoded array: the reference left here may be a built DTO's.
        $marked = is_string($ref) && $this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
            ? $this->nested->recursionMarked(ref: $ref, schema: array_diff_key($schema, [self::UNJUDGED_REFERENCE => true]))
            : null;
        if ($marked !== null) {
            return $marked;
        }
        if (!is_string($ref) || !in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_YII3, GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY], true)) {
            return $typeAlone;
        }
        $admitsNull = ($schema['nullable'] ?? false) === true || ($type['nullable'] ?? false) === true;
        // yii3: a class whose own file holds its fold is pointed at there. Folded here instead, the fold came into
        // this class's constants, and with it every fold it stops at in turn: a chain of classes each holding its
        // own fold carried the whole chain in every file (5.4.0).
        $branchClass = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3
            ? $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile())
            : null;
        $marker = $branchClass !== null && $this->holdsItsOwnFold($branchClass)
            ? $this->foldHeldByItsClass(branchClass: $branchClass, qualifiedBranchClass: $this->qualifiedClassName($branchClass))
            : $this->recursiveReferenceMarker($ref);
        if ($marker === []) {
            return $typeAlone;
        }
        // The symfony and yii3 walks read `nullable` beside a `type` only: laid over the fold of a union, which names
        // none (`oneOf: [$ref PetOrText, {type: null}]` where PetOrText reaches itself), null was refused.
        $foldedClass = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
        if ($admitsNull && !array_key_exists('type', $this->run->dtoSchemas()[$foldedClass] ?? [])) {
            return ['anyOf' => [$marker, ['type' => 'null']]];
        }

        return [...$marker, ...($admitsNull ? ['nullable' => true] : [])];
    }

    /** The class a schema name stands for, with the namespace it is generated in. */
    private function qualifiedClassName(string $className): string
    {
        return ltrim(($this->run->schemaNamespaces()[$className] ?? $this->run->enumNamespaces()[$className] ?? $this->run->baseNamespace()) . '\\' . $className, '\\');
    }

    /**
     * `x-openapi-recurse` naming the class a self-referential `$ref` names, its schema folded once for the
     * interpreter to re-enter (5.3.5). Unrolled to a fixed depth instead, the reference past it judged
     * nothing, and a `oneOf` holding it matched one branch too many — or, if the unrolling never stopped,
     * the class came to hundreds of megabytes.
     *
     * The fold is the class read as a root nothing materializes: every value in it is the decoded array.
     *
     * @return array<string, mixed>
     */
    private function recursiveReferenceMarker(string $ref): array
    {
        return $this->recursiveFoldMarker($this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile()));
    }

    /**
     * `x-openapi-recurse` naming a class, its fold made if it is not yet: the class read as a root nothing
     * materializes, for a value that is the decoded array (`recursiveReferenceMarker()`).
     *
     * @return array<string, mixed>
     */
    public function recursiveFoldMarker(string $className): array
    {
        if (!array_key_exists($className, $this->run->dtoSchemas())) {
            return [];
        }
        if (!array_key_exists($className, $this->recursiveFolds)) {
            $this->recursiveFolds[$className] = [];
            $rootUnmaterializedBefore = $this->run->extraction->constraintRootUnmaterialized;
            $extractionDepthBefore = $this->run->extraction->constraintExtractionDepth;
            $refsBeingSpelledOutBefore = $this->refsBeingSpelledOut;
            $spelledOutUnionRefsBefore = $this->spelledOutUnionRefs;
            $this->run->extraction->constraintRootUnmaterialized = true;
            $this->run->extraction->constraintExtractionDepth = 0;
            $this->refsBeingSpelledOut = [];
            $this->spelledOutUnionRefs = [];
            $extraction = fn(): array => $this->shapes->withConstraintSourceOf(
                className: $className,
                // The class's own schema, not the reference: the reference is the marker itself.
                extraction: fn(): array => $this->extractValidationConstraints($this->run->dtoSchemas()[$className]),
            );
            try {
                // yii3: a class's file holds its own fold (`holdsItsOwnFold()`), so the fold is the class's alone —
                // an extraction of its own, with budgets of its own. Made inside another class's extraction, it
                // spent what was left of that one's, and its bytes hung on which document named it first (5.4.0).
                $fold = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3
                    ? $this->asExtractionOfItsOwn($extraction)
                    : $extraction();
            } finally {
                $this->run->extraction->constraintRootUnmaterialized = $rootUnmaterializedBefore;
                $this->run->extraction->constraintExtractionDepth = $extractionDepthBefore;
                $this->refsBeingSpelledOut = $refsBeingSpelledOutBefore;
                $this->spelledOutUnionRefs = $spelledOutUnionRefsBefore;
            }
            $this->recursiveFolds[$className] = $fold;
        }

        return ['x-openapi-recurse' => $className];
    }

    /**
     * An extraction run as if nothing else were under way: fresh budgets, and those of the extraction it
     * interrupts left as they were.
     *
     * @param callable(): array<string, mixed> $extraction
     * @return array<string, mixed>
     */
    private function asExtractionOfItsOwn(callable $extraction): array
    {
        $underwayBefore = $this->run->extraction->extractionsUnderway;
        $spelledOutBefore = $this->run->extraction->spelledOutBranches;
        $this->run->extraction->extractionsUnderway = 0;
        try {
            return $this->nested->withInliningCountKept($extraction);
        } finally {
            $this->run->extraction->extractionsUnderway = $underwayBefore;
            $this->run->extraction->spelledOutBranches = $spelledOutBefore;
        }
    }

    /**
     * yii3: `x-openapi-recurse` naming a class with `x-openapi-fold-of` naming where its fold is stored — the
     * class's own file (5.4.0). The generated trait reads it off that class. `[]` for a class whose file holds
     * no fold of its own (`holdsItsOwnFold()`): the branch is then spelled out as before.
     *
     * @return array<string, mixed>
     */
    private function foldHeldByItsClass(string $branchClass, string $qualifiedBranchClass): array
    {
        if (!$this->holdsItsOwnFold($branchClass)) {
            return [];
        }
        // The walk reads a union branch as written before it enters it — its `type` picks the branches a value
        // can match, a list goes to an array branch rather than to an object one — so the branch keeps what it
        // said written out: the fold's own scalar keywords beside the marker.
        $said = array_filter(
            array: $this->recursiveFolds[$branchClass] ?? [],
            callback: static fn(mixed $value, string|int $keyword): bool => $keyword === 'type' || !is_array($value),
            mode: ARRAY_FILTER_USE_BOTH,
        );

        return [...$this->recursiveFoldMarker($branchClass), self::FOLD_HELD_BY => $qualifiedBranchClass, ...$said];
    }

    /**
     * @param array<mixed> $allOf
     * @param array<string, mixed> $discriminatorSchemas
     * @param string|null $sourceFile the document the `allOf` is written in
     */
    private function namesADiscriminatedBase(array $allOf, array $discriminatorSchemas, ?string $sourceFile): bool
    {
        foreach ($allOf as $member) {
            $ref = is_array($member) ? ($member['$ref'] ?? null) : null;
            if (is_string($ref) && array_key_exists($this->registry->schemaRefToClassName($ref, $sourceFile), $discriminatorSchemas)) {
                return true;
            }
        }

        return false;
    }

    /**
     * yii3: whether the class's own file holds its fold, for `$ref` union branches anywhere that point at it.
     * Decided by the class's own schema alone, never by what names it: a class shared through `--ref` is one
     * file for every document, and held only where the document at hand named it as a branch, its bytes
     * changed with the document — a mask run refused it, and a second run wrote the fold away from under the
     * first document's DTOs (5.4.0).
     *
     * Only a component holds one: what a `$ref` can name. An object written inline inside another is part of
     * that one's fold already, and a fold of its own beside it restated the tail below it in every class of an
     * inline chain. Only a class yii3 writes as a DTO of its own: a union, a discriminated base or one of its
     * `allOf` variants is an interface, or extends one, and an interface holds no constant to read. A class that
     * reaches itself is folded where it is named (`recursiveReferenceMarker()`). And a fold that says its type
     * only through `allOf` or a union of its own would read as saying nothing beside the marker: such a class is
     * spelled out where it is named, as before. So is a small one (`FOLD_HELD_FROM_BYTES`).
     */
    public function holdsItsOwnFold(string $className): bool
    {
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_YII3) {
            return false;
        }
        if (!array_key_exists($className, $this->foldsHeldByTheirClass)) {
            $this->foldsHeldByTheirClass[$className] = $this->foldFitsItsClass($className);
        }

        return $this->foldsHeldByTheirClass[$className];
    }

    private function foldFitsItsClass(string $className): bool
    {
        $definition = $this->run->dtoSchemas()[$className] ?? null;
        if (
            !is_array($definition)
            || !array_key_exists($className, $this->run->componentNames())
            || array_intersect(['oneOf', 'anyOf', 'discriminator'], array_keys($definition)) !== []
            || array_key_exists($className, $this->run->discriminatorSchemas())
            || (is_array($definition['allOf'] ?? null) && $this->namesADiscriminatedBase(
                allOf: $definition['allOf'],
                discriminatorSchemas: $this->run->discriminatorSchemas(),
                sourceFile: $this->shapes->getSchemaSourceFile($className) ?? $this->run->rootSpecFile(),
            ))
            || $this->nested->classReachesItself($className)
            || $this->recursiveFoldMarker($className) === []
        ) {
            return false;
        }
        $fold = $this->recursiveFolds[$className] ?? [];

        return array_key_exists('type', $fold)
            && array_intersect(['allOf', 'oneOf', 'anyOf'], array_keys($fold)) === []
            && strlen(serialize($fold)) >= self::FOLD_HELD_FROM_BYTES;
    }

    /**
     * The folds a class holds for others (`holdsItsOwnFold()`): its own and those it reaches, every marker in
     * them naming the class that stores its fold, so the trait finds it from any class that enters them.
     *
     * @return array<string, mixed>
     */
    public function foldsHeldForOthers(string $className, string $qualifiedClassName): array
    {
        if (!$this->holdsItsOwnFold($className)) {
            return [];
        }
        $this->recursiveFoldMarker($className);

        return array_map(
            static fn(mixed $fold): mixed => self::withMarkersQualified($fold, $qualifiedClassName),
            $this->recursiveFoldsReachedFrom(['x-openapi-recurse' => $className]),
        );
    }

    /**
     * Every `x-openapi-recurse` marker that names no class holding its fold made to name `$qualifiedClassName`
     * — at schema positions only. A value is data, whatever keys it has: `const: {"x-openapi-recurse": "Cat"}`
     * got the class's name written into it, and the body that sent exactly that constant was refused (5.4.0).
     * So is the value of an extension the document wrote (`x-*`, not one the generator reserves).
     */
    private static function withMarkersQualified(mixed $node, string $qualifiedClassName, bool $inNameMap = false): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (!$inNameMap && is_string($node['x-openapi-recurse'] ?? null) && !array_key_exists(self::FOLD_HELD_BY, $node)) {
            $node[self::FOLD_HELD_BY] = $qualifiedClassName;
        }
        foreach ($node as $key => $value) {
            $holds = self::whatTheValueHolds(key: $key, inNameMap: $inNameMap);
            if (is_array($value) && $holds !== null) {
                $node[$key] = self::withMarkersQualified(node: $value, qualifiedClassName: $qualifiedClassName, inNameMap: $holds);
            }
        }

        return $node;
    }

    /**
     * yii3: whether a class's constants hold a marker naming the class that holds its fold
     * (`x-openapi-fold-of`) — read only by a validation trait that knows those markers.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $recursiveSchemas the folds by class
     */
    public static function pointsAtFoldsHeldByClasses(array $constraints, array $recursiveSchemas): bool
    {
        return self::foldHolderNamedIn($constraints) || self::foldHolderNamedIn(node: $recursiveSchemas, inNameMap: true);
    }

    private static function foldHolderNamedIn(mixed $node, bool $inNameMap = false): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (!$inNameMap && is_string($node['x-openapi-recurse'] ?? null) && array_key_exists(self::FOLD_HELD_BY, $node)) {
            return true;
        }
        foreach ($node as $key => $value) {
            $holds = self::whatTheValueHolds(key: $key, inNameMap: $inNameMap);
            if ($holds !== null && self::foldHolderNamedIn(node: $value, inNameMap: $holds)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the value under a key of a schema node is: null for data, true for a map of names to schemas,
     * false for a schema or a list of them. Under a map of names (`$inNameMap`) every value is a schema.
     */
    public static function whatTheValueHolds(int|string $key, bool $inNameMap): ?bool
    {
        if ($inNameMap || is_int($key)) {
            return false;
        }
        // An extension of the document's own is a value; one of the generator's (`x-php-raw-object`) a schema.
        if (in_array($key, SchemaNormalizer::DATA_VALUED_KEYWORDS, true) || (str_starts_with($key, 'x-') && !ReservedExtensions::isReserved($key))) {
            return null;
        }

        return in_array($key, self::SCHEMA_NAME_MAPS, true);
    }

    /**
     * The fold a `x-openapi-recurse` marker naming this class re-enters; empty when the class has none.
     *
     * @return array<string, mixed>
     */
    public function recursiveFoldOf(string $className): array
    {
        return $this->recursiveFolds[$className] ?? [];
    }

    /**
     * The folds `x-openapi-recurse` markers in `$constraints` point to, and those their folds point to in turn.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function recursiveFoldsReachedFrom(array $constraints): array
    {
        $reached = [];
        $pending = self::markersAtSchemaPositions($constraints);
        while ($pending !== []) {
            $className = array_pop($pending);
            $fold = $this->recursiveFolds[$className] ?? [];
            if (array_key_exists($className, $reached) || $fold === []) {
                continue;
            }
            $reached[$className] = $fold;
            $pending = [...$pending, ...self::markersAtSchemaPositions($fold)];
        }
        ksort($reached);

        return $reached;
    }

    /**
     * `recursiveMarkersIn()` at schema positions only: a `const` or an `enum` that holds such a key is data, and
     * it carried a fold into the class that happened to be made in the same run (5.4.0).
     *
     * @return list<string>
     */
    private static function markersAtSchemaPositions(mixed $node, bool $inNameMap = false): array
    {
        if (!is_array($node)) {
            return [];
        }
        $markers = !$inNameMap && is_string($node['x-openapi-recurse'] ?? null) && !array_key_exists(self::FOLD_HELD_BY, $node) ? [$node['x-openapi-recurse']] : [];
        foreach ($node as $key => $value) {
            $holds = self::whatTheValueHolds(key: $key, inNameMap: $inNameMap);
            if (is_array($value) && $holds !== null) {
                $markers = [...$markers, ...self::markersAtSchemaPositions(node: $value, inNameMap: $holds)];
            }
        }

        return $markers;
    }

    /**
     * @return list<string>
     */
    public static function recursiveMarkersIn(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        // A marker naming the class that holds its fold points into that class's file, not this one (5.4.0).
        $markers = is_string($node['x-openapi-recurse'] ?? null) && !array_key_exists(self::FOLD_HELD_BY, $node) ? [$node['x-openapi-recurse']] : [];
        foreach ($node as $value) {
            if (is_array($value)) {
                $markers = [...$markers, ...self::recursiveMarkersIn($value)];
            }
        }

        return $markers;
    }

    /**
     * What is still known of a reference nothing else judges: the `type` its target declares (5.3.5).
     *
     * A reference the extraction leaves unjudged — one a cycle reaches, one past an unrolling bound —
     * extracted to nothing, and nothing matches everything: `x: {anyOf: [{$ref: Probe}, {type: null}]}`
     * inside `Probe` let `x: -1` through, and a `oneOf` holding it saw one branch too many match. Every
     * value the target admits has the type it declares, so the type alone never refuses a valid one.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function unjudgedReferenceType(array $schema): array
    {
        $ref = $schema['$ref'] ?? null;
        if (!is_string($ref) || array_diff(array_keys($schema), ['$ref', 'nullable', 'x-opg-nullable', self::UNJUDGED_REFERENCE, ...self::ANNOTATION_ONLY_KEYWORDS]) !== []) {
            return [];
        }
        $definition = $this->registry->localComponentDefinition($ref);
        $type = is_array($definition) ? $definition['type'] ?? null : null;
        $types = is_string($type) ? [$type] : (is_array($type) ? array_values(array_filter($type, is_string(...))) : []);
        if ($types === []) {
            return [];
        }
        // The null the target admits is the `nullable` the extraction carries, as it does for an inlined one.
        $admitsNull = in_array('null', $types, true) || $this->schemaClassifier->componentAdmitsNull($definition ?? []);
        $types = array_values(array_filter($types, static fn(string $one): bool => $one !== 'null'));
        if ($types === []) {
            return [];
        }

        return ['type' => count($types) === 1 ? $types[0] : $types, ...($admitsNull ? ['nullable' => true] : [])];
    }
}
