<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaKinds;
use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;
use RuntimeException;

/**
 * Which class extends which and which union interfaces it implements: discriminator bases and their
 * members, `allOf` parents (pending discriminators resolved), the union types a class is a member of,
 * and how an `allOf` is merged — property schemas flattened, a branch that becomes a class of its own,
 * scalar fragments folded into one.
 *
 * Made per run with the run's config, state and registry services (`DtoGenerator::beginRun()`);
 * what it detects is kept in the run (`parentClasses`, `unionInterfacesByClass`, …).
 *
 * @internal
 */
final class InheritanceModel
{
    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly SchemaPlacement $placement,
        private readonly EnumRegistry $enums,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly SchemaClassifier $schemaClassifier,
        private readonly DocumentLoader $documents,
    ) {
    }

    /**
     * {@see sharedClassOpenByItsOwnDocument()} by class.
     *
     * @var array<string, bool>
     */
    private array $openByOwnDocument = [];

    /**
     * Whether a component is emitted as a union interface — a union that is neither a value alias nor
     * a discriminator base (that one is an abstract class).
     */
    public function rendersAsUnionInterface(string $className): bool
    {
        $schema = $this->run->dtoSchemas()[$className] ?? null;

        return is_array($schema)
            && $this->shapes->rendersAsUnion($schema)
            && !$this->registry->isScalarAliasSchema($schema)
            && !array_key_exists($className, $this->run->discriminatorSchemas());
    }

    /**
     * Find the discriminator base class among a variant's allOf $refs.
     *
     * Returns the referenced class that declares a discriminator whose mapping lists
     * $variantClass as a target, so the variant can `extends` it. Returns null when no such
     * ref exists, or when more than one qualifies (ambiguous — fall back to the ref-count rule).
     *
     * @param array<int, string> $refClassNames
     */
    public function findDiscriminatorBaseAmongRefs(string $variantClass, array $refClassNames): ?string
    {
        $matches = [];
        foreach ($refClassNames as $refClassName) {
            $meta = $this->run->discriminatorSchemas()[$refClassName] ?? null;
            if ($meta === null) {
                continue;
            }

            if (in_array($variantClass, $meta['mapping'], true)) {
                $matches[$refClassName] = true;
            }
        }

        return count($matches) === 1 ? array_key_first($matches) : null;
    }

    /**
     * The parent of an `allOf` with exactly one `$ref` — the historical inheritance rule — unless that
     * `$ref` names a union INTERFACE or an enum: a class cannot extend either, and `final class Sepia
     * extends Plum` was a fatal at load. Such a member is merged instead (it declares no property), and its union is
     * normally lifted beside the `allOf` before this runs (`hoistUnionMembersOfComponentAllOf()`).
     *
     * @param array<int, string> $refClassNames
     */
    public function singleRefParent(array $refClassNames): ?string
    {
        // Nor can it extend a value — an enum, a scalar component — no class is written for: `allOf: [$ref Hue,
        // {type: integer}]` names a value, merged like any other.
        if (
            count($refClassNames) !== 1
            || $this->rendersAsUnionInterface($refClassNames[0])
            || array_key_exists($refClassNames[0], $this->run->enumSchemas())
            || !$this->registry->writesAClass($refClassNames[0])
            || $this->isClosedSharedParent($refClassNames[0])
        ) {
            return null;
        }

        return $refClassNames[0];
    }

    /**
     * Runtime mode writes a class `final` unless a class extends it. A class of another document written
     * where that document's own run writes it too (`--ref`, the `common` convention) is one file for every
     * document, so whether it is open is that document's own answer: open when its own document extends it
     * (an `allOf` there names it) or it is a discriminator base, `final` otherwise — and then a class of
     * ANOTHER document that names it in an `allOf` merges it instead of extending it. Decided by the run
     * at hand, it came out open in the run of a document that reached such a subclass and `final` in the
     * run of one that did not, and a mask run over both refused the shared file as written differently
     * (5.4.0).
     */
    public function sharedClassOpenByItsOwnDocument(string $className): bool
    {
        if (array_key_exists($className, $this->openByOwnDocument)) {
            return $this->openByOwnDocument[$className];
        }
        $sourceFile = $this->shapes->getSchemaSourceFile($className);
        $open = array_key_exists($className, $this->run->discriminatorSchemas());
        if (!$open && $sourceFile !== null) {
            foreach ($this->documents->externalSchemasOf($sourceFile) as $schema) {
                if ($this->namesAsAllOfParent(node: $schema, file: $sourceFile, className: $className, component: true, depth: 0)) {
                    $open = true;

                    break;
                }
            }
        }

        return $this->openByOwnDocument[$className] = $open;
    }

    /** A runtime class shared with other documents' runs that its own document does not extend. */
    private function isClosedSharedParent(string $className): bool
    {
        return $this->isSharedRuntimeClass($className) && !$this->sharedClassOpenByItsOwnDocument($className);
    }

    private function isSharedRuntimeClass(string $className): bool
    {
        return $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME && $this->placement->isGeneratedIntoASharedPlace($className);
    }

    /**
     * Whether a schema of `$file`, or one below it that is a class of its own, names `$className` in an
     * `allOf` — a component always, an inline schema when the `allOf` builds an object (another member, or
     * `properties` beside it), as the document's own run registers the classes that extend it.
     */
    private function namesAsAllOfParent(mixed $node, string $file, string $className, bool $component, int $depth): bool
    {
        if (!is_array($node) || $depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return false;
        }
        $allOf = $node['allOf'] ?? null;
        if (is_array($allOf) && ($component || count($allOf) > 1 || array_key_exists('properties', $node))) {
            foreach ($allOf as $member) {
                $ref = is_array($member) ? $member['$ref'] ?? null : null;
                if (is_string($ref) && $this->referenceNamesClassOf(ref: $ref, file: $file, className: $className)) {
                    return true;
                }
            }
        }
        foreach ($node as $key => $value) {
            if (
                is_array($value)
                && !in_array($key, SchemaNormalizer::DATA_VALUED_KEYWORDS, true)
                && !(is_string($key) && str_starts_with($key, 'x-'))
                && $this->namesAsAllOfParent(node: $value, file: $file, className: $className, component: false, depth: $depth + 1)
            ) {
                return true;
            }
        }

        return false;
    }

    /** Whether a `$ref` written in `$file` names the component of that file `$className` is generated from. */
    private function referenceNamesClassOf(string $ref, string $file, string $className): bool
    {
        $hash = strpos($ref, '#');
        $pointer = $hash === false ? '' : substr($ref, $hash);
        if (!str_starts_with($pointer, '#/components/schemas/') || SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($pointer)) !== $className) {
            return false;
        }
        if ($hash === 0) {
            return true;
        }
        try {
            $resolved = $this->documents->resolveExternalSchemaPointer(ref: $ref, currentSourceFile: $file);
        } catch (RuntimeException) {
            return false;
        }

        return $resolved !== null && $resolved[0] === $file;
    }

    /**
     * Whether a union member is a class of another document written where that document's own run
     * writes it too (a `--ref` placement, the `common` convention). That run knows nothing of the union,
     * so the member may not name it — no `extends`, no `implements` — or the two runs write two classes
     * into one file, and whichever wins breaks the other's holders.
     */
    public function memberIsWrittenByItsOwnDocument(string $memberClass, string $baseClass): bool
    {
        return $this->shapes->getSchemaSourceFile($memberClass) !== $this->shapes->getSchemaSourceFile($baseClass)
            && $this->placement->isGeneratedIntoASharedPlace($memberClass);
    }

    /**
     * Whether a mapping target of a `oneOf` / `anyOf` discriminator base is emitted `extends` that base.
     *
     * Runtime keeps a member out when linking it would change the parent it has on its own:
     * - its `allOf` parent is not the base's own parent ({@see unionBaseParent()}), so extending the base
     *   would drop it;
     * - it is a class of another document written where that document's own run writes it too (a
     *   `--ref` placement): that run knows nothing of this union, and the two runs must agree on it.
     * Such a member keeps its parent; a property typed with the base is spelled as the union of its
     * members and dispatched by the tag ({@see inlineSharedMemberUnionRef()}), as for a member two
     * unions share.
     */
    public function memberExtendsUnionBase(string $memberClass, string $baseClass): bool
    {
        if ($this->discriminatorBaseForMember($memberClass) !== $baseClass || !$this->isOneOfDiscriminatorBase($baseClass)) {
            return false;
        }
        if ($this->memberIsWrittenByItsOwnDocument($memberClass, $baseClass)) {
            return false;
        }
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
            return true;
        }
        $ownParent = $this->ownAllOfParent($memberClass);

        return $ownParent === null || $ownParent === $this->unionBaseParent($baseClass);
    }

    /**
     * Runtime: the parent class of a `oneOf` / `anyOf` discriminator base — the `allOf` parent every one
     * of its members names, so `Tile <- AnyTile <- StarTile` keeps each member an instance of both.
     *
     * The members extend the abstract base, and a class has one parent: an `allOf: [$ref Tile, …]` member
     * was emitted `extends AnyTile`, its `Tile` dropped, and code that typed with `Tile` broke at load.
     * Null when the members name no common parent (each keeps its own then, and is no member class of
     * the base — {@see memberExtendsUnionBase()}), or in a flattened mode, where no parent is kept.
     */
    public function unionBaseParent(string $baseClass): ?string
    {
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME || !$this->isOneOfDiscriminatorBase($baseClass)) {
            return null;
        }
        $parents = [];
        foreach ($this->run->discriminatorSchemas()[$baseClass]['mapping'] as $memberClass) {
            $parents[(string)$this->ownAllOfParent($memberClass)] = true;
        }
        $parent = count($parents) === 1 ? array_key_first($parents) : '';
        // A parent that is a discriminator base itself declares a discriminator of its own, which the
        // base's would shadow for every member: the members keep that parent instead.
        if ($parent === '' || !array_key_exists($parent, $this->run->dtoSchemas()) || array_key_exists($parent, $this->run->discriminatorSchemas())) {
            return null;
        }
        // The base may not sit above its own parent: `AnyTile extends Tile extends AnyTile` is a cycle.
        $ancestor = $parent;
        for ($guard = 0; $ancestor !== null && $guard < 32; $guard++) {
            if ($ancestor === $baseClass) {
                return null;
            }
            $ancestor = $this->ownAllOfParent($ancestor);
        }

        return $parent;
    }

    /**
     * The class a schema's `allOf` would make its parent on its own — the rule `analyzeSchema()`
     * applies before a discriminated union claims the member: the discriminator base among the refs,
     * else the single ref. Null for a schema without `allOf`, or one whose refs are merged.
     */
    private function ownAllOfParent(string $className): ?string
    {
        $schema = $this->run->dtoSchemas()[$className] ?? null;
        if (!is_array($schema) || !is_array($schema['allOf'] ?? null)) {
            return null;
        }
        $refClassNames = [];
        foreach ($schema['allOf'] as $allOfItem) {
            if (is_array($allOfItem) && is_string($allOfItem['$ref'] ?? null)) {
                $refClassNames[] = $this->registry->schemaRefToClassName(
                    ref: $allOfItem['$ref'],
                    currentSourceFile: $this->shapes->getSchemaSourceFile($className),
                );
            }
        }

        return $this->findDiscriminatorBaseAmongRefs($className, $refClassNames) ?? $this->singleRefParent($refClassNames);
    }

    /**
     * True when a schema is a discriminator base expressed with `oneOf`/`anyOf` (the composition
     * pattern). Such a base has no shared properties to inherit, so it is emitted as an abstract
     * class carrying the discriminator methods, and its members `extends` it. (The allOf pattern,
     * by contrast, makes the base a concrete class the variants already extend.)
     */
    public function isOneOfDiscriminatorBase(string $className): bool
    {
        if (!array_key_exists($className, $this->run->discriminatorSchemas())) {
            return false;
        }

        $schema = $this->run->dtoSchemas()[$className] ?? null;

        return is_array($schema)
            && (
                (array_key_exists('oneOf', $schema) && is_array($schema['oneOf']))
                || (array_key_exists('anyOf', $schema) && is_array($schema['anyOf']))
            );
    }

    /**
     * Find the discriminator base a schema is a mapping target of, regardless of how it composes.
     * Used to link oneOf/anyOf-discriminator members (plain objects that carry no allOf $ref back
     * to the base) to their abstract base via `extends`. Returns null when the class is not a
     * mapping target, or is a target of more than one base (ambiguous).
     */
    public function discriminatorBaseForMember(string $memberClass): ?string
    {
        $matches = [];
        foreach ($this->run->discriminatorSchemas() as $baseClass => $meta) {
            if ($baseClass === $memberClass) {
                continue;
            }
            if (in_array($memberClass, $meta['mapping'], true) && !$this->extendsOnItsOwn($baseClass, $memberClass)) {
                $matches[$baseClass] = true;
            }
        }

        return count($matches) === 1 ? array_key_first($matches) : null;
    }

    /**
     * Whether `$className`'s own `allOf` makes `$ancestor` its parent, or a parent of its parent: a base that
     * extends its mapping target cannot have that target extend it — `Kestrel extends Perch extends Kestrel`
     * was a cycle no class of it loaded (5.4.0). The target is then no member written below the base.
     */
    private function extendsOnItsOwn(string $className, string $ancestor): bool
    {
        $parent = $this->ownAllOfParent($className);
        for ($guard = 0; $parent !== null && $guard < 32; $guard++) {
            if ($parent === $ancestor) {
                return true;
            }
            $parent = $this->ownAllOfParent($parent);
        }

        return false;
    }

    /**
     * The type an inline union branch synthesizes under the name it is handed — `'enum'` for a backed
     * enum, `'class'` for an object with keys of its own — or null when it names none. A plain `$ref`
     * names its own type, and a map or a scalar is typed by PHP's own types; a `$ref` with keywords
     * beside it (written as an `allOf` by `objectReferenceWithItsSiblings()`, or shared with an
     * `unevaluatedProperties`) and an `allOf` around one object are classes of their own, merged
     * under the property's name like the bare object spelling.
     *
     * @param array<mixed> $branch
     * @return 'enum'|'class'|null
     */
    public function unionBranchTypeOfItsOwn(array $branch, string $ownerClassName, int $depth = 0): ?string
    {
        /** @var array<string, mixed> $branch */
        if (array_key_exists('$ref', $branch)) {
            return $this->referencedObjectSharedWithSiblings($branch, $ownerClassName) !== null ? 'class' : null;
        }
        if (is_array($branch['allOf'] ?? null)) {
            if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
                return null;
            }
            // `allOf: [{type: integer, enum: [3, 4]}]` merges into the enum it wraps, and
            // `resolvePropertyType()` registers that enum under the name it is handed — so it is named
            // apart like the bare spelling, or it took the property's name beside another enum branch
            // and generation stopped on the collision.
            $merged = $this->normalizeAllOfPropertySchema($branch);
            if ($merged !== null) {
                return array_key_exists('allOf', $merged) ? null : $this->unionBranchTypeOfItsOwn($merged, $ownerClassName, $depth + 1);
            }

            return $this->allOfBranchMergesIntoAClass($branch) ? 'class' : null;
        }
        if ($this->isEnumBranch($branch)) {
            return 'enum';
        }

        return $this->shapes->soleTypeBesidesNull($branch['type'] ?? null) === 'object'
            && !$this->shapes->isMapLikeObjectSchema($branch)
            && !$this->shapes->isPatternPropertiesOnlyObjectSchema($branch)
            ? 'class'
            : null;
    }

    /**
     * Whether an inline union branch becomes a backed enum of its own.
     *
     * @param array<mixed> $branch
     */
    private function isEnumBranch(array $branch): bool
    {
        /** @var array<string, mixed> $branch */
        return !array_key_exists('$ref', $branch)
            && is_array($branch['enum'] ?? null)
            && $branch['enum'] !== []
            && $this->enums->canGenerateBackedEnumFromSchema($branch);
    }

    /**
     * Whether `resolvePropertyType()` merges an `allOf` it cannot flatten into a class registered under
     * the property's name — the same steps it takes: not one `$ref` (typed as the target), not one union
     * (typed as the union), and describing an object.
     *
     * @param array<string, mixed> $branch
     */
    private function allOfBranchMergesIntoAClass(array $branch): bool
    {
        $members = array_values(array_filter(
            array: is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [],
            callback: static fn(mixed $member): bool => is_array($member),
        ));
        if ($members === []) {
            return false;
        }
        if (count($members) === 1 && (array_key_exists('$ref', $members[0]) || array_key_exists('oneOf', $members[0]) || array_key_exists('anyOf', $members[0]))) {
            return false;
        }

        return $this->registry->shapesAnObject($branch);
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>|null
     */
    public function normalizeAllOfPropertySchema(array $propertySchema): ?array
    {
        $allOf = $propertySchema['allOf'] ?? null;
        if (!is_array($allOf) || $allOf === []) {
            return null;
        }

        // A part that is an `allOf` of its own — a scalar alias written `{allOf: [{type: string}]}`,
        // inlined beside `{format: date}` — is its parts: `allOf` nests associatively. Kept whole, the
        // part was no flat fragment and the date lost its type (`mixed` in symfony).
        $allOf = $this->nestedAllOfPartsFlattened(parts: $allOf, depth: 0);

        // `unevaluatedProperties` reads what each branch evaluated ON ITS OWN, so the branches cannot be
        // poured into the one class schema the object path registers: last-wins turned
        // `{unevaluatedProperties: false, allOf: [{unevaluatedProperties: true}]}` into one `false` and
        // the class refused the keys the branch had let through. An array merges into nothing but its
        // PHP type — its constraints keep the `allOf` — so `unevaluatedItems` needs no such care.
        foreach ([$propertySchema, ...$allOf] as $part) {
            if (is_array($part) && array_key_exists('unevaluatedProperties', $part)) {
                return null;
            }
        }

        $resolved = [];
        foreach ($allOf as $item) {
            if (!is_array($item) || !$this->canFlattenAllOfPropertyItem($item)) {
                return null;
            }

            // last-wins: each next allOf part overwrites previous keys
            $resolved = array_replace_recursive($resolved, $item);
        }

        $topLevel = $propertySchema;
        $topLevel = array_diff_key($topLevel, ['allOf' => true]);
        $resolved = array_replace_recursive($resolved, $topLevel);

        // Only a merge that ends up describing a concrete value is usable here: a branch set of
        // pure constraints (`allOf: [{minLength: 3}]`) says nothing about the PHP type, so leave
        // such a schema to the regular object path instead of inventing a scalar.
        $describesValue = array_key_exists('type', $resolved)
            || array_key_exists('enum', $resolved)
            || array_key_exists('format', $resolved);

        return ($resolved !== [] && $describesValue) ? $resolved : null;
    }

    /**
     * @param array<string, mixed> $item
     */
    public function canFlattenAllOfPropertyItem(array $item): bool
    {
        // Composition or an inline object means the branch is a schema in its own right — those
        // keep the class-synthesis path. Everything else (a type, an enum, or plain constraint
        // keywords such as `minLength` split into their own branch) merges into one property.
        // A recursion marker is the class's schema, not a fragment (5.3.5): merged, it read as an annotation
        // and `allOf: [Self, Self]` checked nothing.
        return !array_key_exists('$ref', $item)
            && !array_key_exists('x-openapi-recurse', $item)
            && !array_key_exists('properties', $item)
            && !array_key_exists('allOf', $item)
            && !array_key_exists('oneOf', $item)
            && !array_key_exists('anyOf', $item);
    }

    /**
     * The parts of an `allOf` with every part that is a bare `allOf` of its own — nothing beside it but
     * keywords that merge as fragments — replaced by its parts and its siblings.
     *
     * @param array<mixed> $parts
     * @return array<mixed>
     */
    private function nestedAllOfPartsFlattened(array $parts, int $depth): array
    {
        if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return $parts;
        }
        $flattened = [];
        foreach ($parts as $part) {
            $nested = is_array($part) ? $part['allOf'] ?? null : null;
            if (!is_array($part) || !is_array($nested) || !array_is_list($nested) || $nested === []) {
                $flattened[] = $part;

                continue;
            }
            $beside = [];
            foreach ($part as $keyword => $value) {
                if ($keyword !== 'allOf') {
                    $beside[$keyword] = $value;
                }
            }
            // `{allOf: [{$ref: X}], nullable: true}` is "X, or null" (the 3.0 idiom, README.validation): its
            // `nullable` scopes the wrapper, not a fragment beside X. Poured into the outer `allOf`, it became
            // "X and anything", and the null both members admit was refused.
            if (!$this->canFlattenAllOfPropertyItem($beside) || array_key_exists('nullable', $beside) || array_key_exists(SchemaNormalizer::HONOURED_NULLABLE, $beside)) {
                $flattened[] = $part;

                continue;
            }
            foreach ($this->nestedAllOfPartsFlattened(parts: $nested, depth: $depth + 1) as $nestedPart) {
                $flattened[] = $nestedPart;
            }
            if ($beside !== []) {
                $flattened[] = $beside;
            }
        }

        return $flattened;
    }

    /**
     * The schema of one object a `$ref` to an object class and an `unevaluatedProperties` beside it
     * describe together, written as the `allOf` this generator already merges — or null when the
     * reference stands alone, names no object class, or nothing beside it reads its keys.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>|null
     */
    public function referencedObjectSharedWithSiblings(array $propertySchema, string $ownerClassName): ?array
    {
        $ref = $propertySchema['$ref'] ?? null;
        if (!is_string($ref) || !array_key_exists('unevaluatedProperties', $propertySchema) || array_key_exists('allOf', $propertySchema)) {
            return null;
        }

        $refClassName = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName));
        $definition = $this->run->dtoSchemas()[$refClassName] ?? null;
        if (
            !is_array($definition)
            || !$this->registry->isObjectDtoComponent($refClassName)
            || array_key_exists('oneOf', $definition)
            || array_key_exists('anyOf', $definition)
        ) {
            return null;
        }

        $shared = [];
        foreach ($propertySchema as $keyword => $value) {
            if ($keyword !== '$ref') {
                $shared[$keyword] = $value;
            }
        }
        // The target's schema itself rather than its reference: one `$ref` branch is how this generator
        // spells inheritance, and the property's class has no business extending the component.
        $shared['allOf'] = [$definition];

        return $shared;
    }

    /**
     * A scalar written as an `allOf` of plain fragments is checked as the flat scalar it spells, in
     * every mode: `{allOf: [{type: integer}, {maximum: 15}]}` is `{type: integer, maximum: 15}`. Left
     * split, a split alias inlined as one member of a wider `allOf` (`{allOf: [{allOf: [{type: number},
     * {maximum: 0}]}, {minimum: -5}]}`) was dropped from the symfony and yii3 table as if a nested DTO
     * checked it. Only a merge that ends a scalar: an object's `allOf` keeps its shape.
     *
     * A node's own 3.0 `nullable` beside a split `allOf` is not merged in: it relaxes the node's own
     * `type`, and each fragment's `type` still refuses `null` (README.validation: folding must not spread
     * `nullable` into another branch). A `nullable` beside a REFERENCE to a split scalar alias does
     * relax it: `aliasChainInlined()` inlines the alias as the flat scalar first.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function scalarAllOfFlattened(array $schema): array
    {
        $merged = $this->allOfFragmentsMerged(schema: $schema, depth: 0);
        $type = $merged['type'] ?? null;
        if ($merged !== null && in_array($type, ['string', 'integer', 'number', 'boolean'], true)) {
            return $this->withInlineEnumMarked($merged);
        }

        return $schema;
    }

    /**
     * An `allOf` of plain value fragments merged into the one flat schema it spells: `{allOf: [{type:
     * integer}, {maximum: 15}]}` is `{type: integer, maximum: 15}`. A
     * fragment that is an `allOf` of its own is its fragments — `allOf` nests associatively — so a split
     * alias inlined as one member of a wider `allOf` merges too. A `nullable` — the node's own or a
     * branch's — is never merged: it would grant null to fragments whose `type` refuses it. `null` when
     * the `allOf` does not merge:
     * a keyword two fragments give different values, an applicator, a 3.0 boolean exclusive bound apart
     * from the bound it qualifies.
     *
     * @param array<mixed> $schema
     * @return array<string, mixed>|null
     */
    public function allOfFragmentsMerged(array $schema, int $depth): ?array
    {
        $branches = $schema['allOf'] ?? null;
        if (!is_array($branches) || $branches === [] || $depth >= 8) {
            return null;
        }
        $merged = [];
        foreach ($schema as $key => $value) {
            if ($key !== 'allOf') {
                $merged[(string)$key] = $value;
            }
        }
        // The node's own 3.0 `nullable` relaxes its own `type`, not the fragments': merged in, it would
        // admit the `null` each fragment's `type` refuses (README.validation, `allOf` keeps each branch).
        if (array_key_exists('nullable', $merged)) {
            return null;
        }
        foreach ($branches as $branch) {
            if (!is_array($branch) || array_key_exists('nullable', $branch)) {
                return null;
            }
            if (array_key_exists('allOf', $branch)) {
                $branch = $this->allOfFragmentsMerged(schema: $branch, depth: $depth + 1);
                if ($branch === null || array_key_exists('nullable', $branch)) {
                    return null;
                }
            }
            foreach ($branch as $key => $value) {
                // An annotation asserts nothing; a generator marker (`x-php-…`, `x-discriminator-…`) does,
                // except the inline-enum one, which the merged `enum` earns again.
                $annotation = in_array($key, ['description', 'title', 'example', 'examples', '$comment', 'x-php-inline-enum'], true)
                    || (str_starts_with((string)$key, 'x-') && !str_starts_with((string)$key, 'x-php-') && !str_starts_with((string)$key, 'x-discriminator') && $key !== 'x-openapi-recurse');
                if ($annotation) {
                    continue;
                }
                // Applicators can interact with siblings (if/then, contains/minContains, items).
                // Only independent value assertions can move out of their branch.
                if (
                    !in_array(
                        needle: $key,
                        haystack: [
                            'type', 'enum', 'const', 'minLength', 'maxLength', 'pattern', 'format',
                            'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
                            'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties',
                        ],
                        strict: true,
                    )
                ) {
                    return null;
                }
                if (array_key_exists($key, $merged) && $merged[$key] !== $value) {
                    return null;
                }
                $merged[$key] = $value;
            }
        }

        return $merged;
    }

    /**
     * The `enum` of a merged split-scalar fragment was checked where it stood; merged up, it would read
     * as the property's backed enum, which a split scalar's PHP type is not.
     *
     * @param array<string, mixed> $merged
     * @return array<string, mixed>
     */
    private function withInlineEnumMarked(array $merged): array
    {
        return is_array($merged['enum'] ?? null) && $merged['enum'] !== [] ? [...$merged, 'x-php-inline-enum' => true] : $merged;
    }

    public function detectParentClasses(): void
    {
        foreach ($this->run->dtoSchemas() as $className => $schemaDefinition) {
            // A oneOf/anyOf discriminator base is an abstract parent its members extend.
            if ($this->isOneOfDiscriminatorBase($className)) {
                $this->run->markParentClass(className: $className);
            }

            if (!array_key_exists('allOf', $schemaDefinition) || !is_array($schemaDefinition['allOf'])) {
                continue;
            }

            foreach ($schemaDefinition['allOf'] as $allOfItem) {
                if (!is_array($allOfItem) || !array_key_exists('$ref', $allOfItem) || !is_string($allOfItem['$ref'])) {
                    continue;
                }

                $parentClass = $this->registry->schemaRefToClassName(
                    ref: $allOfItem['$ref'],
                    currentSourceFile: $this->shapes->getSchemaSourceFile($className),
                );
                // An interface is never extended — see `singleRefParent()`. A class shared with other
                // documents' runs is open by its own document's answer, below.
                if ($this->rendersAsUnionInterface($parentClass) || $this->isSharedRuntimeClass($parentClass)) {
                    continue;
                }
                $this->run->markParentClass(className: $parentClass);
            }
        }
        foreach (array_keys($this->run->dtoSchemas()) as $className) {
            if ($this->isSharedRuntimeClass($className) && !$this->rendersAsUnionInterface($className) && $this->sharedClassOpenByItsOwnDocument($className)) {
                $this->run->markParentClass(className: $className);
            }
        }
    }

    public function detectUnionInterfaces(): void
    {
        // Worklist to a fixpoint: collectUnionTypes may register new nested-union schemas
        // (inline oneOf/anyOf branches), which must in turn have their own members linked.
        // A plain foreach over dtoSchemas would not revisit schemas added mid-iteration.
        $processed = [];

        while (true) {
            $unprocessed = array_diff(array_keys($this->run->dtoSchemas()), array_keys($processed));
            if ($unprocessed === []) {
                $this->assertUnionMembersImplementInterfaces();

                return;
            }

            foreach ($unprocessed as $schemaName) {
                $processed[$schemaName] = true;
                $schemaDefinition = $this->run->dtoSchemas()[$schemaName];
                // A union that is an alias of a value gets no file, so nothing may implement it — a list alias
                // (`{type: array, oneOf: […]}`) included: its object branches implemented an interface never
                // written, and loading one was a fatal error.
                if (
                    !$this->shapes->rendersAsUnion($schemaDefinition)
                    || $this->registry->isScalarAliasSchema($schemaDefinition)
                    || $this->registry->isArrayAliasComponent($schemaDefinition)
                ) {
                    continue;
                }

                // A oneOf/anyOf schema with a discriminator is an abstract base, not a marker
                // interface: its members extend it (see analyzeSchema), so skip interface linking.
                if (array_key_exists($schemaName, $this->run->discriminatorSchemas())) {
                    continue;
                }

                // The registry is keyed by class name already: normalized again, `PitemFItem` (an item class,
                // `Item` appended to a one-letter property's name) became `PitemFitem`, which its members then
                // implemented — a name no interface carries, and generation stopped.
                $className = $schemaName;

                // Members of the keyword the interface is written from, and of no other: a `oneOf` of values
                // beside an `anyOf` of classes (`{oneOf: [{type: array}], anyOf: [$ref Cat]}`) is a class,
                // and `Cat implements Odd` was a fatal error when Cat loaded (5.4.0).
                $keyword = SchemaShapes::interfaceUnionKeyword($schemaDefinition);
                foreach (
                    $this->collectUnionTypes(
                        ownerClassName: $className,
                        variants: $keyword === null ? [] : $schemaDefinition[$keyword],
                        keyword: $keyword ?? 'oneOf',
                        owner: $schemaDefinition,
                    ) as $unionClass
                ) {
                    $this->run->addUnionInterface(unionClass: $unionClass, className: $className);
                }
            }
        }
    }

    /**
     * @param array<array-key, mixed> $owner the union's own schema: what it says beside the branches narrows them
     * @return array<int, string>
     */
    public function collectUnionTypes(string $ownerClassName, mixed $variants, string $keyword, array $owner = []): array
    {
        if (!is_array($variants)) {
            return [];
        }

        $result = [];
        $ownerKinds = SchemaKinds::admitted(schema: array_diff_key($owner, ['oneOf' => true, 'anyOf' => true]), convention: false);

        foreach (array_values($variants) as $index => $variant) {
            if (!is_array($variant)) {
                continue;
            }
            // An inline branch that holds no object where it stands — no value at all, or none beside the
            // union's own `type: object` — is no member class: built, it stood for no value and was taken
            // for the class of another branch.
            if (
                !array_key_exists('$ref', $variant)
                && !in_array('object', SchemaKinds::intersect($ownerKinds, SchemaKinds::admitted(schema: $variant, target: $this->registry->kindTargetClosure(), convention: false)), true)
            ) {
                continue;
            }

            if (array_key_exists('$ref', $variant) && is_string($variant['$ref'])) {
                $result[] = $this->registry->schemaRefToClassName(
                    ref: $variant['$ref'],
                    currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
                );
                continue;
            }

            // A nested union that is no union of its own — one object `$ref`, nullable or not:
            // `oneOf: [{anyOf: [$ref Amber]}, $ref Scarlet]` — gets no interface file (it is an alias of
            // that object), so registered as one its member implemented nothing: Amber was not an
            // Olive, the runtime never built it, and the docblock named a class that does not exist.
            // Its `$ref`s are members of THIS union, as a bare `$ref` branch is.
            $nestedReferences = $this->nestedAliasUnionReferences($variant);
            if ($nestedReferences !== null) {
                foreach ($nestedReferences as $nestedReference) {
                    $result[] = $this->registry->schemaRefToClassName(
                        ref: $nestedReference,
                        currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
                    );
                }
                continue;
            }

            // A branch that is itself a nested union (inline oneOf/anyOf) must become its own
            // union interface; otherwise its members are silently dropped from this union.
            // Register it as a member — detectUnionInterfaces' worklist then links the nested
            // union's own members, and the nested interface extends this owner (see the interface
            // branch in renderDtoClass).
            if (
                (array_key_exists('oneOf', $variant) && is_array($variant['oneOf']))
                || (array_key_exists('anyOf', $variant) && is_array($variant['anyOf']))
            ) {
                $nestedUnionName = self::inlineUnionMemberClassName(ownerClassName: $ownerClassName, keyword: $keyword, index: $index);
                $this->registry->registerSchema(
                    className: $nestedUnionName,
                    schemaDefinition: $variant,
                    sourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
                );
                $this->run->placeBelow($nestedUnionName, $ownerClassName);
                $result[] = $nestedUnionName;
                continue;
            }

            // An object the branch spells by an `allOf` — `{$ref: Teal, required: [zebu]}` arrives
            // written as one — is a member class too. Skipped, the member was missing from the union
            // and every payload was refused as "Unsupported type".
            if (!$this->isObjectUnionMemberOfItsOwn($variant, $ownerClassName)) {
                continue;
            }

            $variantClassName = self::inlineUnionMemberClassName(ownerClassName: $ownerClassName, keyword: $keyword, index: $index);
            $this->registry->registerSchema(
                className: $variantClassName,
                schemaDefinition: $variant,
                sourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
            );
            $this->run->placeBelow($variantClassName, $ownerClassName);
            $result[] = $variantClassName;
        }

        return $result;
    }

    /**
     * The implicit mapping of an object base whose discriminator names no variant: OAS makes each schema
     * that `allOf`s the base a variant, selected by its own schema name. Runs once every schema is
     * registered, before anything asks which class extends which.
     */
    public function resolvePendingAllOfDiscriminators(): void
    {
        foreach ($this->run->pendingAllOfDiscriminators() as $baseClass => $propertyName) {
            $mapping = [];
            foreach ($this->run->dtoSchemas() as $candidate => $definition) {
                foreach (is_array($definition['allOf'] ?? null) ? $definition['allOf'] : [] as $branch) {
                    if (!is_array($branch) || !is_string($branch['$ref'] ?? null)) {
                        continue;
                    }
                    $parent = $this->registry->schemaRefToClassName(
                        ref: $branch['$ref'],
                        currentSourceFile: $this->shapes->getSchemaSourceFile($candidate),
                    );
                    if ($parent === $baseClass) {
                        $mapping[$this->run->componentNames()[$candidate] ?? $candidate] = $candidate;
                        break;
                    }
                }
            }

            if ($mapping === []) {
                throw new RuntimeException(sprintf('Discriminator mapping must be a non-empty map in %s.', $baseClass));
            }

            $this->run->registerDiscriminator(className: $baseClass, discriminator: ['propertyName' => $propertyName, 'mapping' => $mapping]);
        }
        $this->run->clearPendingAllOfDiscriminators();
    }

    /**
     * A `discriminator.propertyName` that no member declares is still required on input — the
     * discriminator chooses the member by it — and was dropped on output: the member had no field to
     * keep the value in, so `toArray()` lost what the payload carried, and the payload did not
     * round-trip. Each such discriminator is reported once, with the JSON pointer of its
     * `propertyName`; in the modes whose serializer does not write the discriminator back itself, the
     * property is declared (`{type: string}`, optional) on the class that lacks it — the members of a
     * union, the base of an `allOf` hierarchy — so the value sent is the value written. Symfony's
     * `DiscriminatorMap` and laravel-data's morph base already write it.
     */
    public function declareUndeclaredDiscriminatorProperties(): void
    {
        $declaresIt = !in_array(
            needle: $this->config->mode,
            haystack: [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA],
            strict: true,
        );
        foreach ($this->run->discriminatorSchemas() as $baseClass => $discriminator) {
            $propertyName = $discriminator['propertyName'];
            $baseSchema = $this->run->dtoSchemas()[$baseClass] ?? null;
            if (!is_array($baseSchema)) {
                continue;
            }
            $holders = $this->shapes->rendersAsUnion($baseSchema)
                ? array_values(array_unique(array_values($discriminator['mapping'])))
                : [$baseClass];
            $lacking = [];
            foreach ($holders as $holder) {
                if (array_key_exists($holder, $this->run->dtoSchemas()) && !$this->schemaDeclaresProperty(className: $holder, propertyName: $propertyName, depth: 0)) {
                    $lacking[] = $holder;
                }
            }
            if ($lacking === []) {
                continue;
            }
            $this->run->warnOnce(sprintf(
                '"propertyName" at %s#/components/schemas/%s/discriminator/propertyName is "%s", which is not declared by %s; '
                . 'it is required on input and written back on output — declare it.',
                $this->shapes->getSchemaSourceFile($baseClass) ?? '',
                strtr($this->run->componentNames()[$baseClass] ?? $baseClass, ['~' => '~0', '/' => '~1']),
                $propertyName,
                implode(', ', $lacking),
            ));
            if (!$declaresIt) {
                continue;
            }
            foreach ($lacking as $holder) {
                $schema = $this->run->dtoSchemas()[$holder];
                $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
                $properties[$propertyName] = ['type' => 'string'];
                $schema['properties'] = $properties;
                $this->run->replaceDtoSchema(className: $holder, schema: $schema);
            }
        }
    }

    /**
     * Whether a class's schema declares a property: among its own `properties` or in an `allOf` part,
     * inline or a referenced class.
     */
    private function schemaDeclaresProperty(string $className, string $propertyName, int $depth): bool
    {
        $schema = $this->run->dtoSchemas()[$className] ?? null;
        if (!is_array($schema) || $depth > 32) {
            return false;
        }

        return $this->partDeclaresProperty(part: $schema, className: $className, propertyName: $propertyName, depth: $depth);
    }

    /**
     * @param array<array-key, mixed> $part
     */
    private function partDeclaresProperty(array $part, string $className, string $propertyName, int $depth): bool
    {
        if (is_array($part['properties'] ?? null) && array_key_exists($propertyName, $part['properties'])) {
            return true;
        }
        foreach (is_array($part['allOf'] ?? null) ? $part['allOf'] : [] as $member) {
            if (!is_array($member)) {
                continue;
            }
            if (is_string($member['$ref'] ?? null)) {
                $referenced = $this->registry->schemaRefToClassName(ref: $member['$ref'], currentSourceFile: $this->shapes->getSchemaSourceFile($className));
                if ($this->schemaDeclaresProperty(className: $referenced, propertyName: $propertyName, depth: $depth + 1)) {
                    return true;
                }

                continue;
            }
            if ($this->partDeclaresProperty(part: $member, className: $className, propertyName: $propertyName, depth: $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every `implements` the members will be emitted with names a union INTERFACE.
     *
     * A member that implements a class is not a validation gap but a file PHP refuses to link: `X cannot
     * implement Y - it is not an interface` is a fatal error at class load, which no `catch` in the
     * application sees and which takes the request down with it. rendersAsUnion() is what keeps that
     * from happening; this is the net under it, so a shape it does not foresee stops generation with a
     * sentence instead of writing classes that cannot load.
     */
    private function assertUnionMembersImplementInterfaces(): void
    {
        foreach ($this->run->unionInterfacesByClass() as $memberClass => $interfaces) {
            foreach ($interfaces as $interface) {
                $schema = $this->run->dtoSchemas()[$interface] ?? null;
                if (is_array($schema) && $this->shapes->rendersAsUnion($schema) && !array_key_exists($interface, $this->run->discriminatorSchemas())) {
                    continue;
                }

                throw new RuntimeException(sprintf(
                    'Union member %s would implement %s, which is not generated as an interface: the classes '
                    . 'could not be loaded. Give the union a schema of its own and reference it.',
                    $memberClass,
                    $interface,
                ));
            }
        }
    }

    /**
     * The class `collectUnionTypes()` registers an inline branch of a union under — an object, an
     * `allOf` object or a nested union: the owner's name, `OneOf` / `AnyOf`, and the branch's 1-based
     * position (`RedAnyOf2`) — normalized as a component name is, since the members are named by a
     * `$ref` to it: `S` + `OneOf1` is `SoneOf1`, the class such a reference names.
     */
    public static function inlineUnionMemberClassName(string $ownerClassName, string $keyword, int $index): string
    {
        return SchemaNames::normalizeClassName($ownerClassName . ($keyword === 'oneOf' ? 'OneOf' : 'AnyOf') . ($index + 1));
    }

    /**
     * Whether a union branch is an object `collectUnionTypes()` makes a member class of its own: an
     * inline object, or one an `allOf` (a `$ref` with siblings is written as one) merges into a class.
     *
     * @param array<mixed> $variant
     */
    public function isObjectUnionMemberOfItsOwn(array $variant, string $ownerClassName): bool
    {
        /** @var array<string, mixed> $variant */
        return $this->shapes->isInlineObjectVariant($variant) || $this->unionBranchTypeOfItsOwn($variant, $ownerClassName) === 'class';
    }

    /**
     * The `$ref`s of a nested union branch that renders no interface of its own — a union that is an
     * alias (`isScalarAliasSchema()`: one object member beside `null` at most) — or null for any other
     * branch, which keeps its own interface. An inline object member is left to that path.
     *
     * @param array<mixed> $variant
     * @return list<string>|null
     */
    private function nestedAliasUnionReferences(array $variant): ?array
    {
        $branches = $this->shapes->bareUnionBranches($variant);
        if ($branches === null || !$this->registry->isScalarAliasSchema($variant)) {
            return null;
        }
        $references = [];
        foreach ($branches as $branch) {
            if (!is_array($branch) || SchemaBranches::isNullUnionBranch($this->schemaClassifier, $branch)) {
                continue;
            }
            $ref = $branch['$ref'] ?? null;
            if (!is_string($ref) || !$this->registry->shapesAnObject($branch)) {
                return null;
            }
            $references[] = $ref;
        }

        return $references === [] ? null : $references;
    }

    /**
     * What a branch that is itself an inline `oneOf`/`anyOf` synthesizes under the name it is handed:
     * the nested union passes that name on to its own inline enum or class, so the branch is named apart
     * like one that is that enum or class. A sibling object took the property's name too, and generation
     * stopped on the collision.
     *
     * @param array<string, mixed> $branch
     * @return 'enum'|'class'|null
     */
    public function nestedUnionTypeOfItsOwn(array $branch, string $ownerClassName, int $depth): ?string
    {
        $members = is_array($branch['oneOf'] ?? null) ? $branch['oneOf'] : ($branch['anyOf'] ?? null);
        if (!is_array($members) || $depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return null;
        }

        $kinds = [];
        foreach ($members as $member) {
            if (is_array($member)) {
                $kinds[] = $this->unionBranchTypeOfItsOwn($member, $ownerClassName, $depth + 1)
                    ?? $this->nestedUnionTypeOfItsOwn($member, $ownerClassName, $depth + 1);
            }
        }
        if (in_array('class', $kinds, true)) {
            return 'class';
        }

        return in_array('enum', $kinds, true) ? 'enum' : null;
    }
}
