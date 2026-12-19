<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use LogicException;

/**
 * Everything one generation run builds up: the schema registry, the document state, the output it
 * queues, its warnings, and the caches the emitters keep for the run.
 *
 * A new one is made for every run (`DtoGenerator::initializeGeneration()`), so nothing of one run
 * reaches the next and no reset list has to name every property. The properties that are public on the
 * command too (`dtoSchemas`, `schemaOutputDirectories`, …) are copied back onto it when a run ends.
 *
 * The caches reset in the middle of a run, after the pre-passes (`resetSymfonyReachabilityCache()`,
 * `resetLaravelRenderState()`), stay where they are for now. The state several services save and
 * restore around a constraint extraction (`constraintSourceFile`, …) is kept here, at the end.
 *
 * @internal
 */
final class GenerationRun
{
    /** @var array<string, array<mixed>> */
    public array $dtoSchemas = [];

    /** @var array<string, array{type: string, values: array<int, string|int>, caseNames: array<int, string>, descriptions: array<int, ?string>}> */
    public array $enumSchemas = [];

    /**
     * Raw, unmodified schema definitions keyed by generated class name, captured for every
     * registered schema (DTOs and enums alike). Lets a property that only carries a $ref recover
     * keywords declared on the referenced schema itself — notably `default`, which lives on the
     * target schema, not on the inline `{$ref: ...}` node.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $rawSchemasByClass = [];

    /** @var array<string, true> */
    public array $parentClasses = [];

    /** @var array<string, array<int, string>> */
    public array $unionInterfacesByClass = [];

    /** @var array<string, array{propertyName: string, mapping: array<array-key, string>}> */
    public array $discriminatorSchemas = [];

    /** @var array<string, string|null> */
    public array $schemaSourceFiles = [];

    /** @var array<string, string> */
    public array $schemaNamespaces = [];

    /** @var array<string, string> */
    public array $schemaOutputDirectories = [];

    /** @var array<string, string|null> */
    public array $enumSourceFiles = [];

    /** @var array<string, string> */
    public array $enumNamespaces = [];

    /** @var array<string, string> */
    public array $enumOutputDirectories = [];

    /**
     * Cache of parsed external documents: canonical file path => [schemaName => schemaDefinition].
     *
     * @var array<string, array<string, mixed>>
     */
    public array $externalDocSchemas = [];

    /**
     * Source endpoint (e.g. "GET /api/orders/shipment-report/{date}") of a DTO derived from an
     * operation — path/query parameters, an inline request body, or an inline response schema —
     * keyed by generated class name. Emitted as a `Route:` doc line so the endpoint a DTO belongs
     * to is discoverable.
     *
     * @var array<string, string>
     */
    public array $endpointByClass = [];

    /**
     * The one docblock line of an `<Operation>QueryParams` class: which of the operation's parameter
     * locations it holds, keyed by generated class name.
     *
     * @var array<string, string>
     */
    public array $parameterSummaryByClass = [];

    /**
     * Classes whose schema — or the operation that produced it — is marked `deprecated`.
     *
     * Read by every renderer when it builds the class docblock, the same way `endpointByClass` is.
     *
     * @var array<string, true>
     */
    public array $deprecatedByClass = [];

    /**
     * Origin of a DTO the generator synthesised itself (an inline nested object/array-item/allOf
     * schema that has no name in the spec), keyed by generated class name and expressed as
     * "OwnerClass.property" (with a "[]" suffix for array-item types). Emitted as a `From:` doc line
     * so the field a nameless DTO was inlined from is discoverable.
     *
     * @var array<string, string>
     */
    public array $relatedByClass = [];

    /**
     * The classes a reference became together with the `unevaluatedProperties` beside it, on the way
     * from a component down to each class the generator named itself: class name => (the reference,
     * see `TypeResolver::sharedObjectReference()` => the class built for it). Such a class holds its
     * target's schema, and with it the property that holds the reference again: read a second time
     * below itself, that is the class already built, not one more.
     *
     * @var array<string, array<string, string>>
     */
    public array $sharedObjectClassesAbove = [];

    public ?string $rootSpecFile = null;

    public string $baseOutputDirectory = '';

    public string $baseNamespace = '';

    /** @var array<string, string> */
    public array $pendingOutputFiles = [];

    /** @var list<string> */
    public array $ownedOutputDirectories = [];

    /**
     * Vendored service files this run no longer writes, removed once the run's output is published.
     *
     * @var list<string>
     */
    public array $staleOutputFiles = [];

    /**
     * The class every queued file declares: output path => fully qualified name. Two documents of one run
     * that declare one class in two files are refused before anything is written.
     *
     * @var array<string, string>
     */
    public array $declaredClassFiles = [];

    /**
     * The classes a mode writes beside a DTO (Laravel's FormRequest): companion => owner, both fully
     * qualified. `--only`/`--exclude` match a companion by its owner's name, and only these.
     *
     * @var array<string, string>
     */
    public array $companionClasses = [];

    /**
     * Every document the run read — the root and each file a `$ref` led to. No output directory the run
     * replaces may hold one, whichever way the output is published.
     *
     * @return list<string>
     */
    public function inputDocuments(): array
    {
        $documents = array_map(strval(...), array_keys($this->externalDocSchemas));
        if ($this->rootSpecFile !== null && $this->rootSpecFile !== '') {
            array_unshift($documents, $this->rootSpecFile);
        }

        return array_values(array_unique($documents));
    }

    /**
     * The classes a property hands its validation to, see `laravelComposedTargets()`; null until asked,
     * reset with every generation.
     *
     * @var array<string, true>|null
     */
    public ?array $laravelComposedTargetCache = null;

    /**
     * The classes a discriminated union can be reached from, see `laravelDataMorphReach()`; null until
     * asked, reset with every generation.
     *
     * @var array<string, true>|null
     */
    public ?array $laravelDataMorphReachCache = null;

    /** @var array<string, bool> */
    public array $laravelNestedPathsCache = [];

    /** @var array<string, array<string, true>> */
    public array $laravelReachableCache = [];

    /**
     * The classes whose values may arrive as text, see `yii3StringWireClasses()`; null until asked,
     * reset with every generation.
     *
     * @var array<string, true>|null
     */
    public ?array $yii3StringWireCache = null;

    /**
     * What `textWireComponentClasses()` answered per document, reset with every generation.
     *
     * @var array<string, array<string, true>>
     */
    public array $textWireComponentCache = [];

    /**
     * The classes each class's payload shape names (through union members), for telling a cyclic edge
     * from a plain one. Reset per run with the other caches.
     *
     * @var array<string, list<string>>
     */
    public array $laravelPayloadEdgesCache = [];

    /** @var array<string, list<string>> lowercased short name => the generated names spelled so */
    public array $foldedClassNames = [];

    public int $foldedClassNameCount = -1;

    /**
     * Local `#/components/schemas/…` references seen while resolving types, keyed by the class name
     * they resolve to. Read once at the end by {@see assertEveryLocalReferenceResolved()}.
     *
     * @var array<string, string>
     */
    public array $localSchemaReferences = [];

    /**
     * References into another document's components seen while resolving types, keyed by the class
     * name they resolve to. Read once at the end by {@see assertEveryLocalReferenceResolved()}: such a
     * class has to be written, not only registered.
     *
     * @var array<string, string>
     */
    public array $externalSchemaReferences = [];

    /** @var array<string, true> canonical external document and schema pointer */
    public array $registeredExternalSchemas = [];

    /** OAS 3.2 `$self`: the document's own URI, used to recognise self-addressing `$ref`s. */
    public ?string $documentSelfUri = null;

    /**
     * Warnings collected during generation and reported by the CLI. Append-only: `warn()`, `warnOnce()`.
     *
     * @var list<string>
     */
    private array $generationWarnings = [];

    /**
     * Classes that describe a REQUEST payload (a request body or the query/path parameters of an
     * operation), as opposed to a response or a plain component. Laravel mode emits a FormRequest for
     * these and for nothing else; they are also what a body-level union is warned about for, and where
     * the root of a payload is read as an object.
     *
     * @var array<string, true>
     */
    public array $requestPayloadClasses = [];

    /**
     * The media types each class is declared as a REQUEST BODY under, across every operation that
     * names it — an inline body's own type, or each type a body `$ref` to a component appears under.
     * Runtime mode emits them, so the deserializer can tell a JSON-only body from one the document
     * also lets arrive as form fields; see `getRequestBodyMediaTypes()` in the runtime template.
     *
     * @var array<string, list<string>>
     */
    public array $requestBodyMediaTypes = [];

    /**
     * Request bodies that name no class of their own — a `$ref`, or any schema that is not an inline
     * `type: object` — with the media type each is declared under. Which class such a body arrives
     * as is only known once aliases are redirected, so they are attributed then; see
     * `attributeReferencedRequestBodies()`. `sourceFile` is the document the body was written in —
     * another file's `requestBodies` component resolves its own `$ref`s against that file. `document` is
     * the one whose operation receives it, `operation` that operation, and `namesPayload` whether its
     * `$ref` names the operation's payload class (a body reached only for its media type does not).
     *
     * @var list<array{schema: array<mixed>, mediaType: string, sourceFile: string|null, operation: string, document: string|null, namesPayload: bool}>
     */
    public array $referencedRequestBodies = [];

    /**
     * Request bodies written at an operation that are no inline object and no inline union of references —
     * a `$ref`, a value, a union of a class and a value — by the operation that declares them. A union of
     * a class and a value among them gets no class in any mode, so nothing validates or builds it; see
     * `warnAboutValueUnionBodies()`.
     *
     * @var list<array{operation: string, schema: array<mixed>}>
     */
    public array $valueRequestBodies = [];

    /**
     * The root document's `components.schemas`, as written — what a body's local `$ref` is resolved
     * against when it is attributed. Kept because a root component that only points into another
     * file is never registered under its own name.
     *
     * @var array<mixed>
     */
    public array $requestBodyComponents = [];

    /**
     * The subset of {@see $requestPayloadClasses} built from an operation's PARAMETERS. Their values come
     * from the path, query, headers and cookies — never from the JSON body — so nothing read off the raw
     * body may be checked against them.
     *
     * @var array<string, true>
     */
    public array $parameterPayloadClasses = [];

    /**
     * The PHP type members each branch of an inline union contributed, by owner class and the union's
     * type — see `withUnionBranchMembersGrouped()`.
     *
     * @var array<string, array<int, list<string>>>
     */
    public array $unionMembersByBranch = [];

    /**
     * The name each component schema has in its document, by class name — what an implicit
     * discriminator value is, while the class name is normalized (`cat_v2` becomes `CatV2`).
     *
     * @var array<string, string>
     */
    public array $componentNames = [];

    /**
     * Object bases with a `discriminator` and no `mapping`, by class name, waiting for their variants:
     * those are the schemas that `allOf` the base, and they are only all known once registration ends.
     *
     * @var array<string, string> class name => discriminator property name
     */
    public array $pendingAllOfDiscriminators = [];

    /**
     * The same external documents whole, for the `requestBodies` and `mediaTypes` components a body
     * may point at in another file; filled beside {@see $externalDocSchemas}, so every file read is
     * still listed there.
     *
     * @var array<string, array<mixed>>
     */
    public array $externalDocuments = [];

    /**
     * Every document of the run as written — its anchors resolved and its `$defs` folded, its references
     * not yet rewritten — keyed by its file (`''` for an array document). A class's text-or-JSON reading
     * is decided from its own document's operations, and a document reads the same here whichever run
     * reads it, the one it is the root of or one that `--ref`s it; see `textWireComponentClasses()`.
     *
     * @var array<string, array<mixed>>
     */
    public array $preparedDocuments = [];

    /**
     * The component each schema `$ref` that addresses a file whole, or a place outside its
     * `components.schemas`, was given: canonical file path => pointer ('' for the whole file) =>
     * component name. See `pointedSchemaComponent()`.
     *
     * @var array<string, array<string, string>>
     */
    public array $pointedSchemaComponents = [];

    /**
     * The schemas `rewriteSchemaPointers()` lifted out of the document it is rewriting, by the
     * pointer they were found at; merged into that document's `components.schemas` when it is done. A
     * null schema: the pointed schema only named the component `name`, and nothing was lifted.
     *
     * @var array<string, array{name: string, schema: mixed}>
     */
    public array $localPointedSchemas = [];

    /**
     * The first spelling seen for each FILE, keyed by device and inode. `realpath()` keeps the case it
     * was given, so on a case-insensitive filesystem `items.json` and `ITEMS.json` — one file — came
     * back as two, and their schemas collided with themselves. A hard link is the same question.
     *
     * @var array<string, string>
     */
    public array $canonicalSourceFiles = [];

    /** Set once the registered schemas went through `SchemaRegistry::hoistUnionMembersOfComponentAllOf()`. */
    public bool $allOfUnionsHoisted = false;

    /** Set once the registered schemas went through `inlineNullSchemaReferences()`. */
    public bool $referencesNormalized = false;

    /**
     * Set once every class is analysed, before the first is rendered (`finalizeGeneration()`): from
     * then on the registry is complete, and registering a class it does not hold is a bug.
     */
    public bool $registryComplete = false;

    /** The `openapi` version of the root document, for a referenced file that names none. */
    public ?string $rootOpenApiVersion = null;

    /**
     * The file whose property constraints are being extracted, so a `$ref` in them resolves against
     * the document that wrote it. Null outside that extraction — the root document.
     */
    public ?string $constraintSourceFile = null;

    /**
     * How many `extractValidationConstraints()` frames are on the stack — see the note there. Zero
     * means the next call is the outermost one and owns the `$ref` inlining.
     */
    public int $constraintExtractionDepth = 0;

    /**
     * The `$ref`s a union branch is spelling out right now (`ConstraintExtractor`): each spell-out
     * inlines afresh, so a component whose own body holds the same branch spelled it out again
     * without end — `child: {oneOf: [{allOf: [{$ref: Tree}, {required: [v]}]}, {type: null}]}`
     * inside `Tree` overflowed the stack (5.3.4).
     *
     * @var array<string, true>
     */
    public array $refsBeingSpelledOut = [];

    /**
     * How many union branches naming a class the current outermost constraint extraction spelled out
     * (5.3.5), see `ConstraintExtractor::SPELLED_OUT_BRANCHES_PER_EXTRACTION`.
     */
    public int $spelledOutBranches = 0;

    /**
     * How many constraint extractions are under way, however nested (5.3.5). Unlike
     * `constraintExtractionDepth`, which a property read mid-extraction restarts at zero to be the root
     * of its own, this is never reset: the budgets of one extraction cover everything it set off.
     */
    public int $extractionsUnderway = 0;

    /**
     * Whether the property whose constraints are being extracted is typed `mixed` — nothing is
     * materialized below it, so the outermost extraction inlines every `$ref` it can resolve there.
     */
    public bool $constraintRootUnmaterialized = false;

    /**
     * Refuses a class the registry does not hold yet once it is complete: a class registered while
     * rendering would be seen by the classes rendered after it and not by those before.
     *
     * @throws LogicException
     */
    public function assertRegistryTakes(string $className): void
    {
        if ($this->registryComplete && !array_key_exists($className, $this->dtoSchemas) && !array_key_exists($className, $this->enumSchemas)) {
            throw new LogicException(sprintf('Class %s was registered after every class was analysed: rendering must only read the registry.', $className));
        }
    }

    /**
     * A class the generator names below `$ownerClassName` stands below every class its owner does —
     * see `$sharedObjectClassesAbove`.
     */
    public function placeBelow(string $className, string $ownerClassName): void
    {
        if ($className !== $ownerClassName && array_key_exists($ownerClassName, $this->sharedObjectClassesAbove)) {
            $this->sharedObjectClassesAbove[$className] = $this->sharedObjectClassesAbove[$ownerClassName];
        }
    }

    /** Reports a warning; nothing that reports one can take back or replace another's. */
    public function warn(string $warning): void
    {
        $this->generationWarnings[] = $warning;
    }

    /** {@see warn()}, unless the run reported the same warning already. */
    public function warnOnce(string $warning): void
    {
        if (!in_array($warning, $this->generationWarnings, true)) {
            $this->generationWarnings[] = $warning;
        }
    }

    /**
     * Every warning reported so far, in the order reported.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->generationWarnings;
    }
}
