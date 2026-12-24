<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use Closure;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;

/**
 * The validation of a container below a property, inlined where no class is materialized to check it:
 * a list item or map value that names a `$ref` gets the referenced schema (an object, a scalar alias,
 * an array alias), a discriminated union a tag dispatch, within a budget that stops a recursive
 * document. Symfony may ask for union components to be inlined too (`withUnionComponentsInlined()`).
 *
 * Made per run with the run's config, state and registry services (`DtoGenerator::beginRun()`).
 *
 * @internal
 */
final class NestedContainerValidation
{
    /**
     * The hop ceiling for `$ref` inlining below materialization — the BLOWUP guard, not the cycle one.
     *
     * A cycle is stopped by `REF_REPEAT_LIMIT`; this is what stops the other shape, an ACYCLIC schema
     * that branches, where nothing ever repeats and there is no cycle to catch.
     * Measured on a DAG of three distinct components per level, each referring to all three of the
     * next: the emitted constraints grow about 2.9x PER LEVEL — 70 KB at depth five, 194 KB at six,
     * 568 KB and 68 MB at seven. Five hops is where that curve is still cheap (36 KB for the same
     * depth-seven document) and deeper than any chain measured in a real one.
     *
     * On a linear chain the cost is linear instead — the whole demo corpus moves by a few hundred
     * bytes across every value from two to twenty — so this ceiling is about the branching case only.
     */
    private const int REF_INLINE_BUDGET = 5;

    /**
     * How often ONE `$ref` may repeat on a single path — the CYCLE guard.
     *
     * Two, so a self-referential component is unrolled to the same depth the hop budget of 2.15.6-8
     * gave it: the block-wise diff of the golden corpus shows `TreeNode` byte-identical in four modes
     * and GAINING a level in the fifth. One would have cost the recursive forms a level of checking,
     * which is a regression paid for nothing — the chain case this release fixes is about refs that
     * DON'T repeat.
     *
     * A CLASS that reaches itself never gets here any more: every mode folds it — written once and pointed
     * at (yii3 5.3.5, symfony 5.3.8, the Laravel modes 5.3.5, runtime 5.3.12 by `x-php-schema-of`). What is
     * still unrolled to this bound is a schema no class is written for, which has no fold to point at from
     * its first level: a list, map or value alias that holds itself (written out in place, then its marker
     * where the mode keeps a fold), and in runtime a union component or a discriminated base, which carry
     * no wire schema of their own to name.
     */
    private const int REF_REPEAT_LIMIT = 2;

    /**
     * How often one walk — with every walk the same constraint extraction sets off — may inline a `$ref` it
     * already inlined somewhere: the cycle guard's own blowup guard (5.3.5).
     *
     * `REF_REPEAT_LIMIT` counts per path, and every walk an extraction starts begins a fresh path. A
     * component naming its own class in several branches was unrolled twice down each of them, the
     * extraction walked each copy again, and its constraints came to hundreds of megabytes — symfony
     * wrote a 317 MB class. The recursive forms of the golden corpus repeat a handful of times; past this
     * many, a reference met again stays the reference, as one past `REF_REPEAT_LIMIT` does.
     *
     * Only a reference whose class reaches itself is counted: an acyclic one repeats as often as the
     * document writes it, and `REF_INLINE_BUDGET` already bounds how deep it goes.
     */
    private const int REPEATED_INLININGS_PER_EXTRACTION = 128;

    /** How deep the current walk is: the outermost one outside any extraction starts a fresh count. */
    private int $walkDepth = 0;

    /**
     * The references inlined since the count started, see `REPEATED_INLININGS_PER_EXTRACTION`.
     *
     * @var array<string, true>
     */
    private array $inlinedSoFar = [];

    /** The inlinings of a reference already in `$inlinedSoFar`. */
    private int $repeatedInlinings = 0;

    /**
     * What a schema holding a reference to a class that reaches itself becomes instead of an unrolled copy,
     * while a mode that can point back into a stored schema says so (`withRecursionMarker()`): null, unrolled
     * as before.
     *
     * @var (Closure(string, array<string, mixed>): ?array<string, mixed>)|null
     */
    private ?Closure $recursionMarker = null;

    /**
     * The marker a mode gives for the whole run (`standRecursionMarker()`), where `withRecursionMarker()` is
     * not in force: a property's constraints are extracted before its class renders, and unrolled there the
     * levels past the unrolling judged nothing (5.3.5).
     *
     * @var (Closure(string, array<string, mixed>): ?array<string, mixed>)|null
     */
    private ?Closure $standingRecursionMarker = null;

    /**
     * The references a walk under {@see withCeilingReportsHeld()} stopped at the inline ceiling, unreported;
     * null when reports are made.
     *
     * @var list<string>|null
     */
    private ?array $heldCeilingReports = null;

    /**
     * yii3: the fold of the class a reference names, where the class's own file holds it
     * (`ConstraintExtractor::holdsItsOwnFold()`), null where it does not; set once for the run, null in every
     * other mode.
     *
     * @var (Closure(string): ?array<string, mixed>)|null
     */
    private ?Closure $heldFoldTest = null;

    /**
     * Whether a class's schema reaches the class again through its references, by class name.
     *
     * @var array<string, bool>
     */
    private array $classReachesItself = [];

    /**
     * Applicators holding ONE subschema, walked so a `$ref` inside them is inlined.
     *
     * Each of these describes a value nothing materializes for — no property to type, no class to
     * write — so a reference under them was left for the scrubber, and dropping it dropped the whole
     * keyword: a subschema that extracts to `[]` matches everything. `contains`, `unevaluatedItems`
     * and `prefixItems` were added in 2.15.14, `not` in 2.15.16 once it was measured that inlining a
     * RESOLVED reference cannot turn into a false rejection, and the conditional trio plus
     * `propertyNames` in the same release after the sweep found them losing references too.
     */
    private const array SINGLE_SUBSCHEMA_APPLICATORS = [
        'contains',
        'unevaluatedItems',
        'not',
        'if',
        'then',
        'else',
        'propertyNames',
    ];

    /**
     * Whether a union component below the materialization boundary is inlined in Symfony mode too.
     * That serializer builds the variant objects of a typed container through the discriminator map,
     * so by default the reference is left for the class; a container a property holds as the decoded
     * `array` gets no variant built, and only its schema can judge it.
     */
    private bool $constraintInlinesUnionComponents = false;

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly DocumentLoader $documents,
        private readonly EnumRegistry $enums,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly InheritanceModel $inheritance,
        private readonly UnionModel $unions,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * Runs `$extraction` with the union components below the materialization boundary inlined in Symfony
     * mode too (`constraintInlinesUnionComponents`), for a container a property holds as the decoded
     * `array`, which no variant is built from.
     *
     * @template T
     * @param callable(): T $extraction
     * @return T
     */
    public function withUnionComponentsInlined(callable $extraction): mixed
    {
        $inlinesBefore = $this->constraintInlinesUnionComponents;
        $this->constraintInlinesUnionComponents = true;
        try {
            return $extraction();
        } finally {
            $this->constraintInlinesUnionComponents = $inlinesBefore;
        }
    }

    /**
     * @param Closure(string, array<string, mixed>): ?array<string, mixed> $marker the reference and the schema holding it
     */
    public function standRecursionMarker(Closure $marker): void
    {
        $this->standingRecursionMarker = $marker;
    }

    /**
     * yii3: a reference to a class whose own file holds its fold is left as the reference wherever nothing
     * materializes, and the extraction points it at that fold (`ConstraintExtractor::unjudgedReference()`).
     * Written out instead, every fold held the whole tree below it once more: an ancestor repeated all its
     * descendants, and a deep document came to a third more bytes than 5.3.15 (5.4.0).
     *
     * @param Closure(string): ?array<string, mixed> $test the fold of such a class a reference names, null for any other
     */
    public function standHeldFoldTest(Closure $test): void
    {
        $this->heldFoldTest = $test;
    }

    /**
     * Whether the reference a schema makes is left for the fold its class holds (`standHeldFoldTest()`): only where
     * that fold judges exactly what the target written out would. Not where the schema says more than the reference
     * and what annotates it, and not where something reads what the target evaluates (`$standsAlone`): `unevaluated*`
     * beside it, or an `additionalProperties` of a sibling `allOf` member, which an `allOf` reads over the keys of
     * every member (`ConstraintExtractor::withAdditionalPropertiesReadAsMerged()`). Beside sibling members
     * (`$besideSiblings`) the target's own `additionalProperties` is read so too. Pointed at the fold there,
     * `allOf: [{$ref: Closed}, {properties: {z}}]` refused `z` (5.4.0).
     *
     * @param array<string, mixed> $schema
     */
    private function heldFoldStandsFor(string $ref, array $schema, bool $standsAlone, bool $besideSiblings): bool
    {
        if (!$standsAlone || $this->heldFoldTest === null || !self::saysNothingBesideItsReference($schema)) {
            return false;
        }
        $fold = ($this->heldFoldTest)($ref);

        return $fold !== null && !($besideSiblings && array_key_exists('additionalProperties', $fold));
    }

    /**
     * Whether an `allOf` member stands alone in the sense of `heldFoldStandsFor()`: no other member declares an
     * `additionalProperties`, which the `allOf` would read over this member's keys too — itself, or through the
     * `$ref` it is, which the walk writes out (`{allOf: [{$ref: Roomy}, {$ref: Strings}]}`). A reference whose
     * target is not found here is taken to declare one.
     *
     * @param array<mixed> $allOf
     */
    public function noOtherMemberClosesTheObject(array $allOf, int|string $member): bool
    {
        foreach ($allOf as $index => $fragment) {
            if ($index === $member || !is_array($fragment)) {
                continue;
            }
            $ref = $fragment['$ref'] ?? null;
            $className = is_string($ref) ? $this->nestedRefClassName($ref, $this->run->extraction->constraintSourceFile) : null;
            $target = $className !== null ? $this->run->dtoSchemas()[$className] ?? null : null;
            if (
                array_key_exists('additionalProperties', $fragment)
                || (is_string($ref) && (!is_array($target) || array_key_exists('additionalProperties', $target)))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a class that reaches itself, named by an `allOf` member beside others, is written out once there rather
     * than re-entered through its fold: where the `allOf` reads an `additionalProperties` over the keys of every
     * member — the class's own, or a sibling's (`$standsAlone` false) — as the class it builds reads it
     * (`ConstraintExtractor::withAdditionalPropertiesReadAsMerged()`). A fold is read over its own keys, so
     * `allOf: [{$ref: Loop}, {properties: {z}}]`, `Loop` closed, refused `z` below a container and took it where
     * the class was built (5.4.0). Its own references to itself are the fold again.
     *
     * @param array<string, int> $seenRefs
     */
    private function unrolledOnceBesideSiblings(string $ref, array $seenRefs, bool $standsAlone, bool $besideSiblings): bool
    {
        if (!$besideSiblings || ($seenRefs[$ref] ?? 0) > 0) {
            return false;
        }
        $definition = $this->nestedObjectRefDefinition($ref, $this->run->extraction->constraintSourceFile);

        return $definition !== null && (!$standsAlone || array_key_exists('additionalProperties', $definition));
    }

    /**
     * Whether a reference to an alias that holds itself — a union of maps and lists of itself, no class written
     * for it — stays the reference, for the extraction to point at its fold (`ConstraintExtractor::unjudgedReference()`):
     * every mode that keeps one (not runtime, whose wire schema holds the alias once already), and only a bare
     * reference, beside which nothing reads what the alias evaluates. Written out twice on every path instead, each
     * copy holding every branch of the next, a value alias of five recursive branches wrote a 7.9 MB symfony class
     * and a 237 KB laravel one (5.4.0); pointed at, it is written once.
     *
     * @param array<string, mixed> $schema
     */
    private function aliasLeftToItsFold(string $ref, array $schema): bool
    {
        return $this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
            && array_key_exists('$ref', $schema)
            && self::saysNothingBesideItsReference($schema)
            && $this->registry->scalarAliasDefinition($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile()) !== null
            && $this->refReachesItself($ref);
    }

    /**
     * Whether a schema holds nothing but what annotates it beside its `$ref`.
     *
     * @param array<string, mixed> $schema
     */
    private static function saysNothingBesideItsReference(array $schema): bool
    {
        foreach (array_keys($schema) as $keyword) {
            if (
                $keyword !== '$ref'
                && !in_array($keyword, ['nullable', 'x-opg-nullable', ConstraintExtractor::UNJUDGED_REFERENCE], true)
                && !in_array($keyword, ConstraintExtractor::ANNOTATION_ONLY_KEYWORDS, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Runs `$walk` with its inline-ceiling reports held instead of made, and hands them back: for a walk part of
     * whose result is not read, which reports only what the part read still meets.
     *
     * @template T
     * @param callable(): T $walk
     * @return array{result: T, held: list<string>}
     */
    public function withCeilingReportsHeld(callable $walk): array
    {
        $before = $this->heldCeilingReports;
        $this->heldCeilingReports = [];
        try {
            $result = $walk();
            $held = $this->heldCeilingReports;
        } finally {
            $this->heldCeilingReports = $before;
        }

        return ['result' => $result, 'held' => $held];
    }

    /**
     * Runs `$walk` with every schema holding a reference to a class that reaches itself, below the
     * materialization boundary, replaced by what `$marker` returns for it (5.3.5). The Laravel modes store such a class
     * once and point at it (`x-openapi-recurse`): unrolled instead, a schema naming its own class in a
     * few branches came to tens of megabytes and judged the levels past the unrolling by nothing.
     *
     * @template T
     * @param callable(): T $walk
     * @return T
     */
    public function withRecursionMarker(Closure $marker, callable $walk): mixed
    {
        $before = $this->recursionMarker;
        $this->recursionMarker = $marker;

        try {
            return $walk();
        } finally {
            $this->recursionMarker = $before;
        }
    }

    /**
     * A walk that leaves the inlining count as it found it: a question asked in passing — which classes a class
     * reaches — extracts properties on its way, and counted towards the extraction it interrupted, it changed
     * what that extraction inlined, depending on which class first asked (5.3.9).
     *
     * @template T
     * @param callable(): T $walk
     * @return T
     */
    public function withInliningCountKept(callable $walk): mixed
    {
        $inlinedBefore = $this->inlinedSoFar;
        $repeatedBefore = $this->repeatedInlinings;

        try {
            return $walk();
        } finally {
            $this->inlinedSoFar = $inlinedBefore;
            $this->repeatedInlinings = $repeatedBefore;
        }
    }

    /**
     * A fresh count of repeated inlinings for an extraction that starts outside any other (5.3.5): the walks
     * run inside it, where the count is never fresh, and it ran on across every class of the document — a
     * large one hit the bound on a class that did not come near it, and judged a branch by its class alone.
     */
    public function beginExtraction(): void
    {
        $this->inlinedSoFar = [];
        $this->repeatedInlinings = 0;
    }

    /**
     * The marker the mode in charge gives a reference to a class that reaches itself (`withRecursionMarker()`),
     * or null when none is in charge — the reference is then judged by its type alone.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    public function recursionMarked(string $ref, array $schema): ?array
    {
        $marker = $this->recursionMarker ?? $this->standingRecursionMarker;
        if ($marker === null || !$this->refReachesItself($ref)) {
            return null;
        }

        return $marker($ref, $schema);
    }

    /**
     * Everything at depth two or deeper inside a container, made validatable.
     *
     * At depth ONE the generator materializes: `items: {$ref: StrEnum}` becomes a PHP enum and
     * `items: {enum: [...]}` becomes a synthesized one, so the value's own type is the check and the
     * constraints deliberately carry no `enum` (see `extractValidationConstraints()`).
     *
     * Below that it materializes nothing — `resolveNestedContainerDocType()` declares `mixed` for
     * exactly that reason — and the same two spellings were then checked by NOTHING: a `$ref` is not
     * a constraint keyword, so `scrubUnvalidatableSubschemas()` dropped the whole subschema, and an
     * unmarked `enum` was filtered out of it. `array<array<StrEnum>>` holding the string `"zzz"`, or
     * an integer, came back from `validate()` with no problems at all.
     *
     * So at depth two and below: a `$ref` is inlined even when it names a backed-enum schema (there is
     * no class here to carry the check), and every `enum` is marked for inline validation.
     *
     * @param array<string, mixed> $schema
     * @param int $depth how many containers were entered to reach this schema
     * @param bool $belowMaterialization whether no class is generated for anything from here down
     * @param int $refInlineBudget how many more `$ref`s may be inlined on this path — see below
     * @param array<string, int> $seenRefs how often each `$ref` is already inlined on THIS path
     * @param bool $memberOfAnAllOf whether this schema is a member of an `allOf`: the value it judges is the
     *                              object the `allOf` builds, not a class of its own
     * @param bool $standsAlone whether nothing beside this schema reads what it evaluates — where a reference to a
     *                          class holding its fold may point at that fold (`heldFoldStandsFor()`)
     * @param bool $besideSiblings whether this schema is an `allOf` member beside others
     * @return array<string, mixed>
     */
    public function inlineNestedContainerValidation(
        array $schema,
        int $depth = 0,
        bool $belowMaterialization = false,
        int $refInlineBudget = self::REF_INLINE_BUDGET,
        array $seenRefs = [],
        bool $memberOfAnAllOf = false,
        bool $standsAlone = true,
        bool $besideSiblings = false,
    ): array {
        // A fresh count per outermost walk outside an extraction: the extraction walks once per branch it
        // spells out, and each of those walks counts towards the one property it is extracting.
        if ($this->walkDepth === 0 && $this->run->extraction->extractionsUnderway === 0) {
            $this->inlinedSoFar = [];
            $this->repeatedInlinings = 0;
        }
        $this->walkDepth++;

        try {
            return $this->inlinedOnPath(
                schema: $schema,
                depth: $depth,
                belowMaterialization: $belowMaterialization,
                refInlineBudget: $refInlineBudget,
                seenRefs: $seenRefs,
                memberOfAnAllOf: $memberOfAnAllOf,
                standsAlone: $standsAlone,
                besideSiblings: $besideSiblings,
            );
        } finally {
            $this->walkDepth--;
        }
    }

    /**
     * {@see inlineNestedContainerValidation()} on one path of the walk.
     *
     * @param array<string, mixed> $schema
     * @param array<string, int> $seenRefs
     * @return array<string, mixed>
     */
    private function inlinedOnPath(
        array $schema,
        int $depth,
        bool $belowMaterialization,
        int $refInlineBudget,
        array $seenRefs,
        bool $memberOfAnAllOf,
        bool $standsAlone,
        bool $besideSiblings,
    ): array {
        // Two containers down, nothing is materialized any more — and that stays true for everything
        // INSIDE what gets inlined here, however many `properties` hops away it is. A depth counter
        // alone said otherwise: a property of an inlined object read as depth 0, so its own `$ref`
        // was left for the scrubber to drop and the values under it went unchecked again.
        $belowMaterialization = $belowMaterialization || $depth >= 2;

        // A nullable reference spelled as the wrapper — `{allOf: [{$ref: X}], nullable: true, A}`, how
        // laravel-data holds a nullable reference item (`laravelDataHeldNullableReferenceItem()`) — is
        // inlined as the bare reference it is wherever its member would be: the target's keywords beside
        // the `nullable`, which relaxes them. Inlined inside the wrapper, the `nullable` stood one level
        // above the `type: object` it relaxes, and the member refused the null.
        $bared = $belowMaterialization || $depth >= 1 ? $this->nullableWrappedReferenceBared($schema) : null;
        if ($bared !== null) {
            $schema = $bared;
            $belowMaterialization = true;
        }

        // A `$ref` is an in-place applicator like an `allOf` branch: what its target evaluates counts for
        // an `unevaluated*` written beside it. The reference itself is the PHP type — a class or a list
        // — and no constraint, so the extraction dropped it and the keyword beside it saw none of the
        // target's keys: `{$ref: Pair, prefixItems: [{…}], unevaluatedItems: false}` refused the second
        // item Pair evaluates. Beside such a keyword the target is carried as one more `allOf` branch,
        // inlined as a schema nothing materializes, on this path's budget and cycle count.
        $ref = $schema['$ref'] ?? null;
        if (
            is_string($ref)
            && (array_key_exists('unevaluatedProperties', $schema) || array_key_exists('unevaluatedItems', $schema))
            && $refInlineBudget > 0
            && ($seenRefs[$ref] ?? 0) < self::REF_REPEAT_LIMIT
        ) {
            $target = $this->inlineNestedContainerValidation(
                schema: ['$ref' => $ref],
                depth: $depth,
                belowMaterialization: true,
                refInlineBudget: $refInlineBudget,
                seenRefs: $seenRefs,
                standsAlone: false,
            );
            // A class that reaches itself stays the reference where the mode folds it, and is carried all the
            // same where nothing materializes: the extraction makes it the fold's marker
            // (`ConstraintExtractor::unjudgedReference()`), which is re-entered and evaluates the class's keys.
            // Left out, `Fern: {properties: {next: {$ref: Fern, unevaluatedProperties: false}}}` read in Fern's
            // fold as the keyword alone, and symfony and yii3 refused every key of `next` (5.3.12).
            $foldedInPlace = $belowMaterialization
                && array_key_exists(ConstraintExtractor::UNJUDGED_REFERENCE, $target)
                && $this->refReachesItself($ref);
            if (!array_key_exists('$ref', $target) || $foldedInPlace) {
                $schema['allOf'] = [...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []), $target];
            }
        }

        // A `$ref` to a `type: array` component is inlined at EVERY level, materialized or not: such a
        // reference is typed as the aliased list and never becomes a class, so no class validates it
        // either. Left as a bare `$ref` it was scrubbed, and the property, list item or map value lost
        // its `type`, `items` and bounds in every mode — Laravel emitted no `array`/`list` rule at all.
        // Counted in `$seenRefs`, so an alias whose items lead back to it stops at `REF_REPEAT_LIMIT`.
        $ref = $this->shapes->referenceOrSingleRefAllOf($schema);
        if ($ref !== null && ($seenRefs[$ref] ?? 0) < self::REF_REPEAT_LIMIT && !$this->aliasLeftToItsFold(ref: $ref, schema: $schema)) {
            $inlined = $this->inlineArrayAliasForConstraints($schema);
            if ($inlined !== $schema) {
                $seenRefs[$ref] = ($seenRefs[$ref] ?? 0) + 1;
                $schema = $inlined;
            }
        }

        if ($belowMaterialization) {
            $inlined = $this->referenceInlinedOnPath(
                schema: $schema,
                depth: $depth,
                refInlineBudget: $refInlineBudget,
                seenRefs: $seenRefs,
                standsAlone: $standsAlone,
                besideSiblings: $besideSiblings,
            );
            if ($inlined['settled']) {
                return $inlined['schema'];
            }
            $schema = $inlined['schema'];
            $refInlineBudget = $inlined['refInlineBudget'];
            $seenRefs = $inlined['seenRefs'];

            if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
                $schema['x-php-inline-enum'] = true;
            }
        }

        $schema = $this->containerSubschemasInlined(
            schema: $schema,
            depth: $depth,
            belowMaterialization: $belowMaterialization,
            refInlineBudget: $refInlineBudget,
            seenRefs: $seenRefs,
        );
        $schema = $this->compositionBranchesInlined(
            schema: $schema,
            depth: $depth,
            belowMaterialization: $belowMaterialization,
            refInlineBudget: $refInlineBudget,
            seenRefs: $seenRefs,
            memberOfAnAllOf: $memberOfAnAllOf,
        );
        $schema = $this->applicatorSubschemasInlined(
            schema: $schema,
            depth: $depth,
            refInlineBudget: $refInlineBudget,
            seenRefs: $seenRefs,
        );
        $schema = $this->propertySchemasInlined(
            schema: $schema,
            belowMaterialization: $belowMaterialization,
            refInlineBudget: $refInlineBudget,
            seenRefs: $seenRefs,
        );

        return $this->inheritance->scalarAllOfFlattened($schema);
    }

    /**
     * The `$ref` of a schema nothing materializes, inlined as far as this path's bounds allow. `settled`
     * says the schema is this path's whole result — a recursion marker, or what a walk in the target's own
     * document returned — and nothing more is walked below it here.
     *
     * @param array<string, mixed> $schema
     * @param array<string, int> $seenRefs
     * @return array{schema: array<string, mixed>, refInlineBudget: int, seenRefs: array<string, int>, settled: bool}
     */
    private function referenceInlinedOnPath(
        array $schema,
        int $depth,
        int $refInlineBudget,
        array $seenRefs,
        bool $standsAlone,
        bool $besideSiblings,
    ): array {
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref) && $refInlineBudget <= 0) {
            $this->reportInlineCeilingReached($ref);
        }

        if (is_string($ref) && ($this->recursionMarker ?? $this->standingRecursionMarker) !== null && $this->refReachesItself($ref)) {
            $marked = $this->recursionMarked(ref: $ref, schema: $schema);
            if ($marked !== null) {
                return ['schema' => $marked, 'refInlineBudget' => $refInlineBudget, 'seenRefs' => $seenRefs, 'settled' => true];
            }
        }
        $inlinedBefore = is_string($ref) && array_key_exists($ref, $this->inlinedSoFar) && $this->refReachesItself($ref);
        // yii3 re-enters a class that reaches itself through its fold
        // (`ConstraintExtractor::recursiveReferenceMarker()`, 5.3.5): nothing is unrolled there. Symfony,
        // since its folds (5.3.8), writes such a class out once on a path and re-enters it from there on:
        // unrolled to the bound, every branch of every level held the next, and one schema came to tens of
        // megabytes. Once is what a keyword beside the reference needs — `unevaluatedProperties` reads the
        // names the class evaluates.
        $foldsCycles = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_YII3, GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY], true);
        $withinBounds = !($foldsCycles && is_string($ref) && $this->refReachesItself($ref) && !$this->unrolledOnceBesideSiblings(
            ref: $ref,
            seenRefs: $seenRefs,
            standsAlone: $standsAlone,
            besideSiblings: $besideSiblings,
        ))
            && !(is_string($ref) && $this->heldFoldStandsFor(ref: $ref, schema: $schema, standsAlone: $standsAlone, besideSiblings: $besideSiblings))
            && $refInlineBudget > 0
            && (is_string($ref) ? $seenRefs[$ref] ?? 0 : 0) < self::REF_REPEAT_LIMIT
            && (!$inlinedBefore || $this->repeatedInlinings < self::REPEATED_INLININGS_PER_EXTRACTION);
        // A reference a bound stops is left as the reference, and marked so: the extraction then keeps
        // the type its target declares (`ConstraintExtractor::unjudgedReferenceType()`), not nothing.
        if (is_string($ref) && !$withinBounds) {
            $schema[ConstraintExtractor::UNJUDGED_REFERENCE] = true;
        }
        if (is_string($ref) && $withinBounds) {
            $definition = $this->nestedScalarRefDefinition($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile())
                ?? $this->nestedObjectRefDefinition($ref, $this->run->extraction->constraintSourceFile);
            if ($definition !== null) {
                return $this->definitionInlinedOnPath(
                    schema: $schema,
                    ref: $ref,
                    definition: $definition,
                    depth: $depth,
                    refInlineBudget: $refInlineBudget,
                    seenRefs: $seenRefs,
                    inlinedBefore: $inlinedBefore,
                );
            }
        }

        return ['schema' => $schema, 'refInlineBudget' => $refInlineBudget, 'seenRefs' => $seenRefs, 'settled' => false];
    }

    /**
     * A resolved `$ref` replaced by its target's definition, counted against both of the path's bounds.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $definition
     * @param array<string, int> $seenRefs
     * @param bool $inlinedBefore whether this extraction already inlined the reference, which reaches itself
     * @return array{schema: array<string, mixed>, refInlineBudget: int, seenRefs: array<string, int>, settled: bool}
     */
    private function definitionInlinedOnPath(
        array $schema,
        string $ref,
        array $definition,
        int $depth,
        int $refInlineBudget,
        array $seenRefs,
        bool $inlinedBefore,
    ): array {
        // TWO guards, because there are two ways this runs away, and neither one catches
        // the other's shape.
        //
        // `$seenRefs` stops a CYCLE: a component that refers to itself, however many hops
        // around, is unrolled `REF_REPEAT_LIMIT` times and no more. It counts per PATH —
        // the array is copied into every branch below, so two siblings never see each
        // other's marks — and it is what lets a plain chain be inlined for as long as it
        // keeps naming something NEW.
        //
        // A per-path set was tried in 2.15.5 and exhausted memory, which is why 2.15.6
        // fell back to inlining a single level. The reason it failed then is gone now:
        // `extractValidationConstraints()` re-enters itself for every `oneOf` branch, for
        // `not`, and once more from the scrubber, and back then the inlining ran on every
        // entry with a FRESH set, so a self-referential component peeled off one more
        // level per pass. Since 2.15.6 it runs once, in the outermost extraction, and
        // walks the whole tree itself, so the set is no longer refilled behind its own
        // back. Measured on the recursive corpus forms: 12 MB and 0.04s, the same numbers
        // a plain hop budget gave.
        //
        // `$refInlineBudget` stops the other shape — see `REF_INLINE_BUDGET`. Nothing
        // repeats on an acyclic branching path, so the set never fires there, and the
        // constraints grow exponentially with depth if nothing else says stop.
        //
        // What this replaced: one hop and no more, which was enough wherever the chain
        // MATERIALIZES (`items: {$ref: B}` becomes a DTO and that DTO applies the same
        // rule to C) and one hop short wherever it does not. Under a union branch below a
        // container nothing materializes, so A -> B -> C -> D was checked at B, at C from
        // 2.15.8, and never at D. Now it is checked as deep as the document is named.
        $seenRefs[$ref] = ($seenRefs[$ref] ?? 0) + 1;
        if ($inlinedBefore) {
            $this->repeatedInlinings++;
        }
        $this->inlinedSoFar[$ref] = true;
        $refInlineBudget--;
        $schema = array_diff_key($schema, ['$ref' => true]);
        $schema += $definition;
        // Symfony checks an inlined member of a discriminated union by the tag, which names
        // the member by its class: the branch keeps that name, as the extraction reads it.
        if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY) {
            $schema['x-php-inlined-member'] = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
        }

        // What was just inlined is written in ITS document: a relative `$ref` inside
        // `rows.yml#/…/Cell` is relative to `rows.yml`, not to the file that referred to
        // it. Walked in the referrer's context, `enums.yml` next to `rows.yml` was looked
        // up next to the referrer instead — "Referenced OpenAPI file not found".
        $className = $this->nestedRefClassName($ref, $this->run->extraction->constraintSourceFile);
        $definitionSource = $className === null ? null : $this->shapes->getSchemaSourceFile($className);
        if ($definitionSource !== null && $definitionSource !== $this->run->extraction->constraintSourceFile) {
            $sourceFileBefore = $this->run->extraction->constraintSourceFile;
            $this->run->extraction->constraintSourceFile = $definitionSource;
            try {
                $walked = $this->inlineNestedContainerValidation(
                    schema: $schema,
                    depth: $depth,
                    belowMaterialization: true,
                    refInlineBudget: $refInlineBudget,
                    seenRefs: $seenRefs,
                );
                return ['schema' => $walked, 'refInlineBudget' => $refInlineBudget, 'seenRefs' => $seenRefs, 'settled' => true];
            } finally {
                $this->run->extraction->constraintSourceFile = $sourceFileBefore;
            }
        }
        // A component that is itself the nullable wrapper (`Teala: {allOf: [{$ref: X}], nullable:
        // true}`) is inlined as the bare reference it is, as above. (Written in another document,
        // the call above read it so already.)
        $bared = $this->nullableWrappedReferenceBared($schema);
        if ($bared !== null) {
            $walked = $this->inlineNestedContainerValidation(
                schema: $bared,
                depth: $depth,
                belowMaterialization: true,
                refInlineBudget: $refInlineBudget,
                seenRefs: $seenRefs,
            );

            return ['schema' => $walked, 'refInlineBudget' => $refInlineBudget, 'seenRefs' => $seenRefs, 'settled' => true];
        }

        return ['schema' => $schema, 'refInlineBudget' => $refInlineBudget, 'seenRefs' => $seenRefs, 'settled' => false];
    }

    /**
     * The subschemas one container down — `items`, `additionalProperties` — inlined.
     *
     * @param array<string, mixed> $schema
     * @param array<string, int> $seenRefs
     * @return array<string, mixed>
     */
    private function containerSubschemasInlined(array $schema, int $depth, bool $belowMaterialization, int $refInlineBudget, array $seenRefs): array
    {
        foreach (['items', 'additionalProperties'] as $containerKey) {
            if (is_array($schema[$containerKey] ?? null)) {
                $schema[$containerKey] = $this->inlineNestedContainerValidation(
                    schema: $schema[$containerKey],
                    depth: $depth + 1,
                    // A tuple is typed a bare list: `items` beside `prefixItems` is the tail, and no
                    // item class is written for it — the `$ref` there named a class nothing hydrates.
                    belowMaterialization: $belowMaterialization || ($containerKey === 'items' && array_key_exists('prefixItems', $schema)),
                    refInlineBudget: $refInlineBudget,
                    seenRefs: $seenRefs,
                );
            }
        }

        return $schema;
    }

    /**
     * The branches of `oneOf`, `anyOf` and `allOf` inlined, wherever no class carries their check.
     *
     * @param array<string, mixed> $schema
     * @param array<string, int> $seenRefs
     * @return array<string, mixed>
     */
    private function compositionBranchesInlined(
        array $schema,
        int $depth,
        bool $belowMaterialization,
        int $refInlineBudget,
        array $seenRefs,
        bool $memberOfAnAllOf,
    ): array {
        // A BRANCH of an inline `oneOf`/`anyOf`, once there is a container above it.
        //
        // On a PROPERTY such a union becomes a PHP union type — `Circle|Square` — so the value is a
        // generated DTO and validates itself; nothing to do. Under a container the property type
        // collapses to `array` and the branch type is gone with it, so a `$ref` there materializes
        // NOTHING. It also never reached the inlining above, which only walks containers and
        // properties, so the branch stayed a bare `$ref`, `extractValidationConstraints()` returned
        // `[]` for it, and — because one empty branch makes a union unenforceable — the WHOLE
        // subschema was dropped. Measured: a map of `oneOf[$ref Leaf | map of $ref Leaf]` emitted
        // `['type' => 'object']` and nothing below it was checked by anything.
        //
        // `allOf` is walked too, and only for the same reason. Until 2.15.11 it was skipped outright,
        // on the rule that a single-`$ref` `allOf` is how this generator spells inheritance and that
        // ref DOES get a class. Measured, that rule holds on a PROPERTY (`f: {allOf: [$ref M]}` is
        // hydrated as `M` and `M` checks itself) and inside a MAP, and fails under `items`: there the
        // property collapses to a bare `array`, no class is written for the item, and the emitted
        // constraints were `['type' => 'array']` and nothing else — `required`, bounds and every level
        // below them silently gone. The guard is `$belowMaterialization`, which is false on a property,
        // so inheritance is untouched; a branch is walked only where nothing materializes to carry it.
        //
        // An `unevaluated*` in the tree is the other reason: it reads what every branch EVALUATED, and
        // a `$ref` branch left for the class it names is a branch it cannot read — `allOf: [{$ref: A}],
        // unevaluatedProperties: false` refused the keys A declares.
        // A discriminated union with a scalar member is a value even on a property — no class of the union
        // holds the tag to the mapping there, so the dispatch does.
        if ($depth >= 1 || $belowMaterialization || self::isDiscriminatedValueUnion($schema)) {
            $schema = $this->discriminatedUnionAsTagDispatch($schema);
        }
        $evaluatesInPlace = $this->inPlaceTreeUses(schema: $schema, keyword: 'unevaluatedProperties')
            || $this->inPlaceTreeUses(schema: $schema, keyword: 'unevaluatedItems');
        // A union beside an `allOf` is no PHP union type: the property is ONE class (the `allOf`), and the
        // union an assertion on that object (`SchemaNormalizer` rule 10 writes it there). A `$ref` branch
        // left as "is that class" refused the very object the class hydrated — `{allOf: [{$ref: One}],
        // oneOf: [{$ref: Two}, …]}` refused `{"a": 1, "x": 1}` as "must be Two".
        // A discriminated union picks its branch by the tag, not by the branch's keys: spelled out, its
        // members overlapped and "matched more than one branch".
        // So is a union INSIDE an `allOf` member: `{allOf: [{oneOf: [{$ref: One}, …]}, {anyOf: […]}]}` builds
        // one class of its own, and "is One" refused every object it built.
        $unionJudgesItsObject = ($memberOfAnAllOf || (is_array($schema['allOf'] ?? null) && $schema['allOf'] !== []))
            && !array_key_exists('discriminator', $schema);
        foreach (['oneOf', 'anyOf', 'allOf'] as $unionKey) {
            if (!is_array($schema[$unionKey] ?? null)) {
                continue;
            }

            foreach ($schema[$unionKey] as $index => $branch) {
                if (is_array($branch)) {
                    $inlinedBranch = $this->inlineNestedContainerValidation(
                        schema: $branch,
                        depth: $depth,
                        belowMaterialization: $belowMaterialization
                            || $depth >= 1
                            || $evaluatesInPlace
                            || ($unionKey !== 'allOf' && $unionJudgesItsObject)
                            || ($unionKey !== 'allOf' && $this->isContainerBranch($branch))
                            || ($unionKey !== 'allOf' && $this->laravelValidatesInlineBranch($branch)),
                        refInlineBudget: $refInlineBudget,
                        seenRefs: $seenRefs,
                        memberOfAnAllOf: $unionKey === 'allOf',
                        // Under `unevaluated*` no branch stands alone: it reads what each one evaluates.
                        standsAlone: !$evaluatesInPlace && ($unionKey !== 'allOf' || $this->noOtherMemberClosesTheObject(allOf: $schema['allOf'], member: $index)),
                        besideSiblings: $unionKey === 'allOf' && count($schema['allOf']) > 1,
                    );
                    $schema[$unionKey][$index] = $unionKey === 'allOf' ? $inlinedBranch : $this->withHydrationTagKept(written: $branch, dispatched: $inlinedBranch);
                }
            }
        }

        return $schema;
    }

    /**
     * The tag dispatch of a discriminated union BRANCH of another union with the discriminator kept beside
     * it for laravel's hydrator (`x-discriminator-property`, `x-discriminator-map`):
     * `either: {oneOf: [$ref Pet, {type: integer}]}`, Pet inlined since a member is mapped by another union too. The property is typed by the members (`Cat|Dog|int`); without the tag laravel built the
     * first member whose schema took the value — `{"kind": "dog", "bark": 1}` a Cat, `bark` lost.
     *
     * laravel-data reads them too: beside a value (`PetOrText: oneOf: [$ref Kitten, $ref Hound, {type: string}]`)
     * or a map (`anyOf: [{oneOf: [$ref Kitten, $ref Hound], discriminator: …}, {additionalProperties: …}]`) no union
     * machinery of its own builds such a property, and its constructor tried the members by their schemas instead:
     * `{"kind": "Kitten", "meow": "x"}`, the map's, was built as the Hound that took it, `meow` lost.
     *
     * @param array<string, mixed> $written
     * @param array<string, mixed> $dispatched
     * @return array<string, mixed>
     */
    private function withHydrationTagKept(array $written, array $dispatched): array
    {
        $tag = $written['discriminator']['propertyName'] ?? null;
        $mapping = $written['discriminator']['mapping'] ?? null;
        // No mapping is the implicit one: each member named by its component, as the union itself reads it.
        if ($mapping === null && is_string($tag)) {
            $mapping = $this->shapes->implicitDiscriminatorMapping($written);
        }
        $readByMode = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL
            || $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA;
        if (!$readByMode || !is_string($tag) || !is_array($mapping) || $mapping === [] || array_key_exists('discriminator', $dispatched) || !is_array($dispatched['allOf'] ?? null)) {
            return $dispatched;
        }
        $classMap = [];
        foreach ($mapping as $value => $ref) {
            $class = is_string($ref) ? $this->nestedRefClassName($ref, $this->run->extraction->constraintSourceFile) : null;
            if ($class === null || !array_key_exists($class, $this->run->dtoSchemas())) {
                return $dispatched;
            }
            $classMap[(string)$value] = $class;
        }

        return [...$dispatched, 'x-discriminator-property' => $tag, 'x-discriminator-map' => $classMap];
    }

    /**
     * The subschemas of the applicators that materialize nothing — one, a map of them, or `prefixItems` —
     * inlined.
     *
     * @param array<string, mixed> $schema
     * @param array<string, int> $seenRefs
     * @return array<string, mixed>
     */
    private function applicatorSubschemasInlined(array $schema, int $depth, int $refInlineBudget, array $seenRefs): array
    {
        // An APPLICATOR whose subschema is a `$ref`, at ANY level.
        //
        // `contains`, `prefixItems` and `unevaluatedItems` each describe a value nothing materializes
        // for: there is no property to type and no class to write, so a `$ref` under them is left for
        // `scrubUnvalidatableSubschemas()` to drop — and dropping it drops the whole keyword, because a
        // subschema that extracts to `[]` is a subschema that matches everything. Measured on one
        // component and one payload: with the schema written INLINE the violating payload is refused,
        // written as a `$ref` it is accepted, in silence. That is the 2.15.6 union-branch bug and the
        // 2.15.11 `allOf` bug in a third spelling.
        //
        // `belowMaterialization: true` unconditionally, and that is the whole point: unlike `allOf`,
        // these keywords never materialize anything, not even on a property, so there is no level at
        // which the inlining would be redundant.
        //
        // `not` was held back until 2.15.16 for a reason worth keeping: an empty subschema matches
        // EVERYTHING, so a dropped `not` accepts what it should reject, while a WRONGLY inlined one
        // would reject what it should accept — and that costs valid requests rather than silent passes.
        // Measured before it was added: `not: {$ref Forbidden}` accepted the very payload the reference
        // forbids, on a property and under a container alike, while the same subschema written inline
        // refused it — and the VALID payload was accepted in all four, which is what says inlining the
        // reference cannot turn into a false rejection here. The empty-subschema danger is unchanged:
        // an unresolvable `$ref` is left alone and dropped exactly as before, because the inlining only
        // ever replaces a reference it could resolve.
        foreach (self::SINGLE_SUBSCHEMA_APPLICATORS as $applicatorKey) {
            if (is_array($schema[$applicatorKey] ?? null)) {
                $schema[$applicatorKey] = $this->inlineNestedContainerValidation(
                    schema: $schema[$applicatorKey],
                    depth: $depth,
                    belowMaterialization: true,
                    refInlineBudget: $refInlineBudget,
                    seenRefs: $seenRefs,
                );
            }
        }

        // The applicators that hold a MAP of subschemas rather than one. Same loss, same fix: a `$ref`
        // under `dependentSchemas` or `patternProperties` extracted to `[]` and took its entry with it.
        foreach (['dependentSchemas', 'patternProperties'] as $mapApplicatorKey) {
            if (!is_array($schema[$mapApplicatorKey] ?? null)) {
                continue;
            }

            foreach ($schema[$mapApplicatorKey] as $entryKey => $entrySchema) {
                if (is_array($entrySchema)) {
                    $schema[$mapApplicatorKey][$entryKey] = $this->inlineNestedContainerValidation(
                        schema: $entrySchema,
                        depth: $depth,
                        belowMaterialization: true,
                        refInlineBudget: $refInlineBudget,
                        seenRefs: $seenRefs,
                    );
                }
            }
        }

        if (is_array($schema['prefixItems'] ?? null)) {
            foreach ($schema['prefixItems'] as $index => $positionSchema) {
                if (is_array($positionSchema)) {
                    $schema['prefixItems'][$index] = $this->inlineNestedContainerValidation(
                        schema: $positionSchema,
                        depth: $depth,
                        belowMaterialization: true,
                        refInlineBudget: $refInlineBudget,
                        seenRefs: $seenRefs,
                    );
                }
            }
        }

        return $schema;
    }

    /**
     * The schemas of `properties` inlined, each as a value of its own.
     *
     * @param array<string, mixed> $schema
     * @param array<string, int> $seenRefs
     * @return array<string, mixed>
     */
    private function propertySchemasInlined(array $schema, bool $belowMaterialization, int $refInlineBudget, array $seenRefs): array
    {
        // A PROPERTY restarts the container count — it is a value of its own, and where an item DID
        // become a DTO that class runs this for itself. What it does not restart is
        // `$belowMaterialization`: below the first level of items there is no class to run it. Nor
        // below a property typed `mixed`: a `$ref` under an untyped schema names a class nothing
        // hydrates, and left for the scrubber it took its subschema with it.
        if (is_array($schema['properties'] ?? null)) {
            foreach ($schema['properties'] as $name => $propertySchema) {
                if (is_array($propertySchema)) {
                    $schema['properties'][$name] = $this->inlineNestedContainerValidation(
                        schema: $propertySchema,
                        depth: 0,
                        belowMaterialization: $belowMaterialization || $this->unions->staysUnmaterialized($propertySchema),
                        refInlineBudget: $refInlineBudget,
                        seenRefs: $seenRefs,
                    );
                }
            }
        }

        return $schema;
    }

    /**
     * Whether an INLINE `oneOf`/`anyOf` branch is checked from its spelled-out schema rather than by the
     * class it becomes. Laravel validates the raw payload before anything is hydrated, and it never runs
     * a union member's own rules, so the branch class checks nothing: an inline `{type: object,
     * properties: {hue: {enum: [amber]}}}` moved its enum into the PHP enum type, the map kept `type:
     * string`, and `{"hue": "teal"}` reached the enum cast — a 500. A `$ref` branch is spelled out by
     * `unionRefTarget()` already.
     *
     * @param array<string, mixed> $branch
     */
    private function laravelValidatesInlineBranch(array $branch): bool
    {
        return in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)
            && $this->shapes->referenceOrSingleRefAllOf($branch) === null;
    }

    /**
     * Whether a `oneOf`/`anyOf` branch is a LIST or a MAP — inline or behind a `$ref` to an array alias
     * or a map component. A union holding one is typed a bare `array` (`?array` beside a null branch)
     * in every mode, so nothing hydrates its items or values: `oneOf: [{type: array, items: {$ref:
     * Cell}}, {type: null}]` left `items` for the class that is never built, and `[{}]` passed where
     * the same list without the null branch was refused.
     *
     * @param array<string, mixed> $branch
     */
    public function isContainerBranch(array $branch): bool
    {
        $ref = $this->shapes->referenceOrSingleRefAllOf($branch);
        if ($ref !== null) {
            return $this->registry->arrayAliasDefinition($ref) !== null || $this->shapes->mapComponentDefinition($ref) !== null;
        }
        $type = $branch['type'] ?? null;
        if ($type === 'array' || $type === ['array'] || array_key_exists('items', $branch)) {
            return true;
        }

        return !array_key_exists('properties', $branch)
            && (is_array($branch['additionalProperties'] ?? null) || is_array($branch['patternProperties'] ?? null));
    }

    /**
     * Whether `$keyword` appears in the schema or in any subschema that applies to the SAME value — the
     * in-place applicators — rather than to one of its members.
     */
    public function inPlaceTreeUses(mixed $schema, string $keyword, int $depth = 0): bool
    {
        if (!is_array($schema) || $depth > 32) {
            return false;
        }
        if (array_key_exists($keyword, $schema)) {
            return true;
        }
        $subschemas = [];
        foreach (['allOf', 'anyOf', 'oneOf', 'dependentSchemas'] as $listKeyword) {
            foreach (is_array($schema[$listKeyword] ?? null) ? $schema[$listKeyword] : [] as $branch) {
                $subschemas[] = $branch;
            }
        }
        foreach (['if', 'then', 'else'] as $conditionalKeyword) {
            $subschemas[] = $schema[$conditionalKeyword] ?? null;
        }
        foreach ($subschemas as $subschema) {
            if ($this->inPlaceTreeUses(schema: $subschema, keyword: $keyword, depth: $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A discriminated `oneOf` / `anyOf` of `$ref`s held as the decoded value — a list item, a map
     * value, anything below where a class is built — as the dispatch its tag makes: the tag one of
     * the mapped values, and the member it names checked by an `if` / `then` on it.
     *
     * Left a `oneOf` of the members' schemas, a value both members accept apart from the tag
     * (`{"kind": "mail", "stamp": "s"}` beside a `Crate` that requires only `kind`) matched twice and
     * was refused in every mode, and one of the other member (`{"kind": "crate", "slats": "x"}`)
     * passed as a `Mail`: the tag was read only once exactly one branch had matched. A value without
     * the tag is refused at the tag, as the runtime and a root laravel-data union refuse it: until
     * 2.15.164 it was judged by the union as written, passed when one member took it, and the
     * hydration — which dispatches by the tag alone — then had no class to build. Anything else —
     * a member written inline, a mapping naming a schema the union does not list — comes back as it
     * was.
     *
     * Beside a scalar member, symfony builds the property as the first class the serializer can make of the
     * object, whatever its tag says: `{"kind": "Kitten", "meow": "soft"}` failed Kitten, became a Hound tagged
     * Kitten, and passed Kitten's schema read off that Hound. There each tag's `then` also asks for its class
     * (`$classOfTheTag`): a built object of another class is refused; a decoded object is judged as before.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function discriminatedUnionAsTagDispatch(array $schema, bool $classOfTheTag = false): array
    {
        $tag = $schema['discriminator']['propertyName'] ?? null;
        $keywords = array_values(array_intersect(['oneOf', 'anyOf'], array_keys($schema)));
        if (!is_string($tag) || count($keywords) !== 1 || !is_array($schema[$keywords[0]]) || array_key_exists('$ref', $schema)) {
            return $schema;
        }
        $refs = [];
        $valueMembers = [];
        $nullable = $this->schemaClassifier->honoursNullable($schema);
        foreach ($schema[$keywords[0]] as $member) {
            if (is_array($member) && array_keys($member) === ['type'] && $member['type'] === 'null') {
                $nullable = true;
                $valueMembers[] = $member;

                continue;
            }
            if (SchemaBranches::isAnnotatedReference($this->schemaClassifier, $member)) {
                $refs[] = $member['$ref'];

                continue;
            }
            if (!self::admitsNoObject($member)) {
                return $schema;
            }
            $valueMembers[] = $member;
        }
        // A scalar member beside the classes (`oneOf: [$ref: Cat, {type: string}]`): the union is a value, and
        // the tag dispatch is its object member — the scalars stay members of their own, which no object meets.
        // Left as written, an object's tag was held to nothing (`{"t": "Dog"}` passed as a Cat), while the same
        // union with a `null` member beside, a class, refused it.
        $scalarMembers = array_values(array_filter($valueMembers, static fn(array $member): bool => $member !== ['type' => 'null']));
        if ($scalarMembers !== [] && $refs !== []) {
            $objects = $this->discriminatedUnionAsTagDispatch(
                schema: [
                    $keywords[0] => array_map(static fn(string $ref): array => ['$ref' => $ref], $refs),
                    'discriminator' => $schema['discriminator'],
                ],
                classOfTheTag: $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY,
            );
            if (array_key_exists('discriminator', $objects)) {
                return $schema;
            }
            // laravel's hydrator builds the member the tag names off these markers; without them it built the
            // first class whose schema took the object — `{"kind": "dog", "bark": 1}` a Kitten, `bark` lost.
            // Only where the map names every class: a class it leaves out is built by the members' own match.
            $mapped = $schema['discriminator']['mapping'] ?? null;
            if (!is_array($mapped) || array_diff($refs, $mapped) === []) {
                $objects = $this->withHydrationTagKept(
                    written: ['discriminator' => $schema['discriminator'], $keywords[0] => array_map(static fn(string $ref): array => ['$ref' => $ref], $refs)],
                    dispatched: $objects,
                );
            }
            $rest = [];
            foreach ($schema as $keyword => $value) {
                if ($keyword !== $keywords[0] && $keyword !== 'discriminator') {
                    $rest[$keyword] = $value;
                }
            }

            return [...$rest, $keywords[0] => [$objects, ...$valueMembers]];
        }
        if ($scalarMembers !== []) {
            return $schema;
        }
        $mapping = $schema['discriminator']['mapping'] ?? null;
        $mapping = is_array($mapping) && $mapping !== [] ? $mapping : $this->shapes->implicitDiscriminatorMapping(['oneOf' => array_map(static fn(string $ref): array => ['$ref' => $ref], $refs)]);
        if ($mapping === []) {
            return $schema;
        }
        // An object must carry the tag, one of the mapped values — the discriminator is what picks the
        // class that gets built, so a value without it is refused at the tag even where a member does
        // not require it: the hydration has nothing to dispatch on. Asked of an object only: what else
        // the value may be is the `type` below — a `nullable` written beside the whole (a container's
        // null item) must not meet the tag. The `then` names `object` again: where a decoded list cannot be
        // told from a map keyed 0, 1, … (yii3, symfony) the `if` takes a list for an object, and a `required`
        // with no `type: object` beside it lets a list through — `anyOf: [$ref Shape, $ref Plain]` took `[1, 2]`.
        $allOf = [
            ...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []),
            [
                'if' => ['type' => 'object'],
                'then' => [
                    'type' => 'object',
                    'required' => [$tag],
                    'properties' => [$tag => ['enum' => array_map('strval', array_keys($mapping)), 'x-php-inline-enum' => true]],
                ],
            ],
        ];
        foreach ($mapping as $value => $ref) {
            if (!is_string($ref) || !in_array($ref, $refs, true)) {
                return $schema;
            }
            $allOf[] = [
                'if' => ['type' => 'object', 'required' => [$tag], 'properties' => [$tag => ['const' => (string)$value]]],
                // A union branch naming a class is "is that class" to symfony (`x-php-instanceof`).
                'then' => $classOfTheTag ? ['$ref' => $ref, 'anyOf' => [['x-php-instanceof' => $this->qualifiedClassOf($ref)]]] : ['$ref' => $ref],
            ];
        }
        $dispatched = [];
        foreach ($schema as $keyword => $value) {
            if (!in_array($keyword, [$keywords[0], 'discriminator', 'nullable', 'allOf'], true)) {
                $dispatched[$keyword] = $value;
            }
        }
        if (!array_key_exists('type', $dispatched)) {
            $dispatched['type'] = $nullable ? ['object', 'null'] : 'object';
        }

        return [...$dispatched, 'allOf' => $allOf];
    }

    /**
     * The class a `$ref` names, with its namespace, as a union branch spells it (`x-php-instanceof`).
     */
    private function qualifiedClassOf(string $ref): string
    {
        $className = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());

        return ltrim(($this->run->schemaNamespaces()[$className] ?? $this->run->baseNamespace()) . '\\' . $className, '\\');
    }

    /**
     * Whether a discriminated `oneOf` / `anyOf` lists a scalar member beside its classes — a value, which
     * {@see discriminatedUnionAsTagDispatch()} reads as its tag dispatch beside the scalars.
     *
     * @param array<string, mixed> $schema
     */
    public static function isDiscriminatedValueUnion(array $schema): bool
    {
        if (!is_array($schema['discriminator'] ?? null)) {
            return false;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $member) {
                if (self::admitsNoObject($member) && $member !== ['type' => 'null']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a union member is a value no object meets: a `type` naming no `object`, nothing that could
     * widen it (no `$ref`, no composition).
     */
    public static function admitsNoObject(mixed $member): bool
    {
        if (!is_array($member) || !array_key_exists('type', $member)) {
            return false;
        }
        foreach (['$ref', 'oneOf', 'anyOf', 'allOf', 'not', 'if'] as $widening) {
            if (array_key_exists($widening, $member)) {
                return false;
            }
        }
        $types = is_array($member['type']) ? $member['type'] : [$member['type']];

        return $types !== [] && !in_array('object', $types, true);
    }

    /**
     * The class a nested `$ref` names, without registering anything: a local pointer by its schema
     * name, a pointer into another document resolved against `$currentSourceFile`. Null for anything
     * that does not name a component schema.
     *
     * Only local pointers were understood here, so a `$ref: 'rows.yml#/components/schemas/Cell'` below
     * a map of maps typed its values `mixed` and checked nothing in them, where the same component
     * declared locally gave `array<string, array<string, Cell>>` and validated every cell.
     */
    public function nestedRefClassName(string $ref, ?string $currentSourceFile): ?string
    {
        $prefix = '#/components/schemas/';
        if (str_starts_with($ref, $prefix)) {
            return SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($ref));
        }

        $resolved = $this->documents->resolveExternalSchemaPointer($ref, $currentSourceFile ?? $this->run->rootSpecFile());
        $schemaName = $resolved === null ? null : SchemaNames::externalPointerSchemaName($resolved[1]);

        return $schemaName === null ? null : SchemaNames::schemaClassName($schemaName);
    }

    /**
     * The definition behind a `$ref` to an OBJECT-shaped component, for a position where no class is
     * generated for it.
     *
     * At the first level of items that ref becomes a DTO and the DTO checks itself. Below it nothing
     * does: `array<array<Tag>>` accepted an item with `id` missing, with `id` below its `minimum`, and
     * even a bare string where the object belonged — every one of them silently, because `$ref` is not
     * a constraint keyword and `scrubUnvalidatableSubschemas()` dropped the whole subschema.
     *
     * Inlining the component's own `properties`/`required` — or the `allOf`/`oneOf`/`anyOf` that carry
     * them — puts those checks back. The VALUE is still
     * not hydrated — it stays the `stdClass` `json_decode()` produced, which is why the declared type
     * remains `array<array<mixed>>`.
     *
     * A free-form object is skipped: it declares nothing to check, and inlining `{type: object}` would
     * only add a type assertion the container already makes.
     *
     * @return array<string, mixed>|null
     */
    public function nestedObjectRefDefinition(string $ref, ?string $currentSourceFile = null): ?array
    {
        $className = $this->nestedRefClassName($ref, $currentSourceFile);
        if ($className === null) {
            return null;
        }

        $definition = $this->run->dtoSchemas()[$className] ?? null;
        if (!is_array($definition) || $this->enums->isEnumSchema($definition)) {
            return null;
        }

        $hasProperties = is_array($definition['properties'] ?? null) && $definition['properties'] !== [];
        $hasRequired = is_array($definition['required'] ?? null) && $definition['required'] !== [];
        // A composed component declares its fields in its branches: an `allOf` child, a `oneOf` of
        // variants. It has neither keyword at the top, so it was skipped as free-form and a list of lists
        // of them checked nothing below the inner list. Its branches are walked once it is inlined.
        //
        // Not a union in Symfony mode by default: where its serializer builds the variant objects —
        // through the discriminator map — an inlined branch matched against such an object reads its
        // private state as missing, so a valid payload was refused. Below a container held as the
        // decoded array nothing is built, and there the Symfony emitter asks for the union written
        // out (`constraintInlinesUnionComponents`, see `symfonyContainerHoldsUndiscriminatedUnion()`).
        $compositionKeys = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY && !$this->constraintInlinesUnionComponents
            ? ['allOf']
            : ['allOf', 'oneOf', 'anyOf'];
        $isComposed = false;
        foreach ($compositionKeys as $compositionKey) {
            $isComposed = $isComposed || (is_array($definition[$compositionKey] ?? null) && $definition[$compositionKey] !== []);
        }

        return $hasProperties || $hasRequired || $isComposed ? $definition : null;
    }

    /**
     * The definition behind a `$ref` used at depth two or deeper: any scalar-typed schema, an enum
     * included.
     *
     * `scalarAliasDefinition()` refuses a backed-enum schema because at depth one that ref DOES get a
     * class. Here it does not, so refusing would leave the values unchecked.
     *
     * @return array<string, mixed>|null
     */
    public function nestedScalarRefDefinition(string $ref, ?string $currentSourceFile): ?array
    {
        $alias = $this->registry->scalarAliasDefinition($ref, $currentSourceFile);
        if ($alias !== null) {
            return $alias;
        }

        $pointed = $this->unions->schemaInsideComponent($ref);
        if ($pointed !== null) {
            return $pointed;
        }

        // An enum component in ANOTHER document counts too: only local pointers were looked up here, so
        // `unit: {$ref: '../d/units.yml#/components/schemas/Unit'}` inside a value two maps down was
        // dropped from the inlined constraints and a unit outside the enum was accepted.
        $className = $this->nestedRefClassName($ref, $currentSourceFile);
        if ($className === null) {
            return null;
        }

        $definition = $this->run->dtoSchemas()[$className] ?? null;
        if (
            is_array($definition)
            && $this->enums->isEnumSchema($definition)
            && in_array($definition['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
        ) {
            return $definition;
        }

        // A named enum COMPONENT is registered as an enum rather than a schema, and its members live
        // under `values`. Spelled back into `enum` here, which is the keyword a constraint carries.
        $enum = $this->run->enumSchemas()[$className] ?? null;
        if (
            $enum !== null
            && $enum['values'] !== []
            && in_array($enum['type'], ['string', 'int', 'integer', 'number', 'boolean'], true)
        ) {
            // A registered enum carries its PHP backing type: `int`, not the schema's `integer`. Only
            // `string` was recognised, so an integer enum two containers down was validated by nothing.
            $inlined = ['type' => $enum['type'] === 'int' ? 'integer' : $enum['type'], 'enum' => $enum['values']];
            // The registered enum keeps its members, not its null: a nullable enum named where nothing
            // materializes (a `prefixItems` slot) refused the `null` it admits, in every mode.
            $raw = $this->run->rawSchemasByClass()[$className] ?? null;
            if (is_array($raw) && $this->schemaClassifier->declaresNull($raw)) {
                $inlined['nullable'] = true;
                $inlined['enum'][] = null;
            }

            return $inlined;
        }

        return null;
    }

    /**
     * Reports a `$ref` chain cut off by `REF_INLINE_BUDGET`, so the silence has a voice.
     *
     * Everything below the ceiling is accepted unchecked. That is a deliberate trade — the alternative
     * is an emitted file that grows ~2.9x per level on a branching document — but a consumer whose
     * document is that deep has no way to notice: the generated code simply does not mention those
     * levels, and a payload violating them passes.
     *
     * Only the CEILING is reported. The other stop, `REF_REPEAT_LIMIT` on a self-referential component,
     * is not a truncation a consumer can act on — a recursive schema has no finite inline form, and
     * warning about it would fire on every recursive document. Measured before this was written: across
     * the whole corpus and test suite the ceiling is reached ZERO times and the cycle guard 107, which
     * is the difference between a warning that means something and noise.
     */
    private function reportInlineCeilingReached(string $ref): void
    {
        if ($this->heldCeilingReports !== null) {
            $this->heldCeilingReports[] = $ref;

            return;
        }
        // yii3 and Symfony point a reference the ceiling stops at its class's fold, when it names a class
        // (`ConstraintExtractor::unjudgedReference()`): every rule below it is still checked, so there is no
        // silence to voice. yii3 alone warned on a response whose union branch reached a class six hops down,
        // which the other modes judged without a word — and so did yii3 (5.4.0).
        if (
            in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_YII3, GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY], true)
            && array_key_exists($this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile()), $this->run->dtoSchemas())
        ) {
            return;
        }
        $definition = $this->nestedScalarRefDefinition($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile())
            ?? $this->nestedObjectRefDefinition($ref, $this->run->extraction->constraintSourceFile);
        if ($definition === null) {
            return;
        }

        $warning = sprintf(
            'A `$ref` chain reached the %d-hop inline limit at "%s". Nothing materializes into a class '
            . 'on this path — it runs under a union branch or below the second container — so the rules '
            . 'of that component and of everything under it are NOT in the generated checks, and a '
            . 'payload violating them is accepted. Shorten the chain, or lift the deep part to a '
            . 'property of its own, where a class is generated and checks itself.',
            self::REF_INLINE_BUDGET,
            $ref,
        );

        $this->run->warnOnce($warning);
    }

    /**
     * A `$ref` to a `type: array` component, replaced by that component — for the CONSTRAINTS only.
     *
     * `resolveArrayAliasRefType()` types such a reference as the aliased list, but the constraints were
     * still read from the bare `$ref`, which carries none. Laravel and laravel-data then emitted no
     * `array`/`list` rule and no item rules: `{"f": "x"}` passed validation and hydration died on
     * `array_map()`, and Symfony mode accepted a list of the wrong scalars.
     *
     * The type and the item class names keep coming from the alias itself, so a document that relied
     * on them generates the same classes as before. Sibling keywords win over the referenced schema,
     * as in `inlineFreeFormObjectRef()`. `allOf: [{$ref: Alias}]` is the same reference, spelled longer.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function inlineArrayAliasForConstraints(array $schema): array
    {
        $ref = $this->shapes->referenceOrSingleRefAllOf($schema);
        $definition = $ref === null ? null : ($this->registry->arrayAliasDefinition($ref) ?? $this->shapes->mapComponentDefinition($ref));
        if ($definition === null && $ref !== null) {
            // An alias of a value — `{type: integer}`, `{prefixItems: […]}`, `{$ref: Pair, maxItems: 2}` —
            // is no class, so no class checks it: its keywords are carried here, the whole alias chain
            // with them. One level was, and the bound kept while the tuple behind it was dropped; and as
            // a list's `items`, an `int` alias left the item type to the serializer, which Symfony 7
            // does not check inside a collection: `["a"]` passed for a list of `$ref: Num`. A keyword the
            // PHP type already enforces is pruned later, as for any inline schema.
            $sourceFile = $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile();
            $alias = $this->registry->scalarAliasDefinition($ref, $sourceFile);
            if ($alias !== null) {
                if (array_key_exists('$ref', $schema)) {
                    $schema = array_diff_key($schema, ['$ref' => true]);
                } else {
                    $schema = array_diff_key($schema, ['allOf' => true]);
                }

                return $this->unions->besideReferencedSchema(
                    own: $schema,
                    target: $this->unions->aliasChainInlined(definition: $alias, sourceFile: $sourceFile, depth: 0),
                );
            }
        }
        if ($definition === null) {
            return $schema;
        }

        if (array_key_exists('$ref', $schema)) {
            $schema = array_diff_key($schema, ['$ref' => true]);
        } else {
            $schema = array_diff_key($schema, ['allOf' => true]);
        }

        // Its items read as the type reads them: `anyOf: [{$ref: Shape}, {type: null}]` is the nullable
        // reference — see `resolveArrayAliasRefType()`.
        return $schema + $this->shapes->canonicalNullableRefContainers($definition);
    }

    /**
     * `{allOf: [{$ref: X}], nullable: true, A}` — the wrapper of a bare reference with a `nullable` the
     * classifier honours beside it — as `{$ref: X, nullable: true, A}`; null for anything else.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    private function nullableWrappedReferenceBared(array $schema): ?array
    {
        $ref = $this->schemaClassifier->wrappedReference($schema);
        if ($ref === null || $schema['allOf'] !== [['$ref' => $ref]] || !$this->schemaClassifier->honoursNullable($schema)) {
            return null;
        }
        $bare = ['$ref' => $ref];
        foreach ($schema as $keyword => $value) {
            if ($keyword !== 'allOf') {
                $bare[$keyword] = $value;
            }
        }

        return $bare;
    }

    /** Whether the class a `$ref` names reaches itself again through the references in its schema. */
    public function refReachesItself(string $ref): bool
    {
        $className = $this->nestedRefClassName($ref, $this->run->extraction->constraintSourceFile);

        return $className !== null && $this->classReachesItself($className);
    }

    /** Whether the references under a class's schema lead back to it, however many hops away. */
    public function classReachesItself(string $className): bool
    {
        if (!array_key_exists($className, $this->classReachesItself)) {
            $this->classReachesItself[$className] = in_array($className, $this->classesReachedFrom($className), true);
        }

        return $this->classReachesItself[$className];
    }

    /**
     * Every class the references under a class's schema lead to, however many hops away.
     *
     * @return list<string>
     */
    private function classesReachedFrom(string $className): array
    {
        $reached = [];
        $pending = [$className];
        while ($pending !== []) {
            $current = array_pop($pending);
            $definition = $this->run->dtoSchemas()[$current] ?? null;
            if (!is_array($definition)) {
                continue;
            }
            $sourceFile = $this->shapes->getSchemaSourceFile($current) ?? $this->run->rootSpecFile();
            foreach (self::refsUnder($definition) as $innerRef) {
                $next = $this->nestedRefClassName($innerRef, $sourceFile);
                if ($next !== null && !array_key_exists($next, $reached)) {
                    $reached[$next] = true;
                    $pending[] = $next;
                }
            }
        }

        return array_keys($reached);
    }

    /**
     * @return list<string>
     */
    private static function refsUnder(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        $refs = is_string($node['$ref'] ?? null) ? [$node['$ref']] : [];
        foreach ($node as $value) {
            if (is_array($value)) {
                $refs = [...$refs, ...self::refsUnder($value)];
            }
        }

        return $refs;
    }
}
