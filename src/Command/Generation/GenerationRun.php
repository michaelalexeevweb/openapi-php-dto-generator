<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use LogicException;

/**
 * What one generation run shares between its services: the schema registry, the request attribution,
 * the facts of the document being read, and its warnings.
 *
 * A new one is made for every run (`DtoGenerator::initializeGeneration()`), so nothing of one run
 * reaches the next and no reset list has to name every property. The registry is written only through
 * the named methods here (`registerDto()`, `registerEnum()`, `registerDiscriminator()`, …), during
 * analysis; rendering reads it through {@see SchemaRegistryView}, and {@see completeRegistry()} keeps
 * the registry as analysis left it, so a test can prove rendering changed nothing. What is the command's
 * public registry too (`dtoSchemas`, `schemaOutputDirectories`, …) is copied back onto it when a run ends.
 *
 * Not here: the documents read (`DocumentLoader`), what the run plans to write (`DtoGenerator`, then
 * {@see GenerationPlan}), and the caches one emitter or service keeps for itself (on that instance,
 * which is new with every run too). The state several services save and restore around a constraint
 * extraction (`constraintSourceFile`, …) is kept here, public, at the end.
 *
 * @internal
 */
final class GenerationRun
{
    /** @var array<string, array<mixed>> */
    private array $dtoSchemas = [];

    /** @var array<string, array{type: string, values: array<int, string|int>, caseNames: array<int, string>, descriptions: array<int, ?string>}> */
    private array $enumSchemas = [];

    /**
     * Raw, unmodified schema definitions keyed by generated class name, captured for every
     * registered schema (DTOs and enums alike). Lets a property that only carries a $ref recover
     * keywords declared on the referenced schema itself — notably `default`, which lives on the
     * target schema, not on the inline `{$ref: ...}` node.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $rawSchemasByClass = [];

    /** @var array<string, true> */
    private array $parentClasses = [];

    /** @var array<string, array<int, string>> */
    private array $unionInterfacesByClass = [];

    /** @var array<string, array{propertyName: string, mapping: array<array-key, string>}> */
    private array $discriminatorSchemas = [];

    /** @var array<string, string|null> */
    private array $schemaSourceFiles = [];

    /** @var array<string, string> */
    private array $schemaNamespaces = [];

    /** @var array<string, string> */
    private array $schemaOutputDirectories = [];

    /** @var array<string, string|null> */
    private array $enumSourceFiles = [];

    /** @var array<string, string> */
    private array $enumNamespaces = [];

    /** @var array<string, string> */
    private array $enumOutputDirectories = [];

    /**
     * Source endpoint (e.g. "GET /api/orders/shipment-report/{date}") of a DTO derived from an
     * operation — path/query parameters, an inline request body, or an inline response schema —
     * keyed by generated class name. Emitted as a `Route:` doc line so the endpoint a DTO belongs
     * to is discoverable.
     *
     * @var array<string, string>
     */
    private array $endpointByClass = [];

    /**
     * The one docblock line of an `<Operation>QueryParams` class: which of the operation's parameter
     * locations it holds, keyed by generated class name.
     *
     * @var array<string, string>
     */
    private array $parameterSummaryByClass = [];

    /**
     * Classes whose schema — or the operation that produced it — is marked `deprecated`.
     *
     * Read by every renderer when it builds the class docblock, the same way `endpointByClass` is.
     *
     * @var array<string, true>
     */
    private array $deprecatedByClass = [];

    /**
     * Origin of a DTO the generator synthesised itself (an inline nested object/array-item/allOf
     * schema that has no name in the spec), keyed by generated class name and expressed as
     * "OwnerClass.property" (with a "[]" suffix for array-item types). Emitted as a `From:` doc line
     * so the field a nameless DTO was inlined from is discoverable.
     *
     * @var array<string, string>
     */
    private array $relatedByClass = [];

    /**
     * The classes a reference became together with the `unevaluatedProperties` beside it, on the way
     * from a component down to each class the generator named itself: class name => (the reference,
     * see `TypeResolver::sharedObjectReference()` => the class built for it). Such a class holds its
     * target's schema, and with it the property that holds the reference again: read a second time
     * below itself, that is the class already built, not one more.
     *
     * @var array<string, array<string, string>>
     */
    private array $sharedObjectClassesAbove = [];

    private ?string $rootSpecFile = null;

    private string $baseOutputDirectory = '';

    private string $baseNamespace = '';

    /** OAS 3.2 `$self`: the document's own URI, used to recognise self-addressing `$ref`s. */
    private ?string $documentSelfUri = null;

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
    private array $requestPayloadClasses = [];

    /**
     * The media types each class is declared as a REQUEST BODY under, across every operation that
     * names it — an inline body's own type, or each type a body `$ref` to a component appears under.
     * Runtime mode emits them, so the deserializer can tell a JSON-only body from one the document
     * also lets arrive as form fields; see `getRequestBodyMediaTypes()` in the runtime template.
     *
     * @var array<string, list<string>>
     */
    private array $requestBodyMediaTypes = [];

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
    private array $referencedRequestBodies = [];

    /**
     * Request bodies written at an operation that are no inline object and no inline union of references —
     * a `$ref`, a value, a union of a class and a value — by the operation that declares them. A union of
     * a class and a value among them gets no class in any mode, so nothing validates or builds it; see
     * `warnAboutValueUnionBodies()`.
     *
     * @var list<array{operation: string, schema: array<mixed>}>
     */
    private array $valueRequestBodies = [];

    /**
     * The root document's `components.schemas`, as written — what a body's local `$ref` is resolved
     * against when it is attributed. Kept because a root component that only points into another
     * file is never registered under its own name.
     *
     * @var array<mixed>
     */
    private array $requestBodyComponents = [];

    /**
     * The subset of {@see $requestPayloadClasses} built from an operation's PARAMETERS. Their values come
     * from the path, query, headers and cookies — never from the JSON body — so nothing read off the raw
     * body may be checked against them.
     *
     * @var array<string, true>
     */
    private array $parameterPayloadClasses = [];

    /**
     * The PHP type members each branch of an inline union contributed, by owner class and the union's
     * type — see `withUnionBranchMembersGrouped()`.
     *
     * @var array<string, array<int, list<string>>>
     */
    private array $unionMembersByBranch = [];

    /**
     * The `oneOf` / `anyOf` branches of a property written in place as an object the generator wrote a class
     * for: owner class => OpenAPI property name => union keyword => branch index => class. Recorded once every
     * class is analysed; the framework modes write such a branch once per class file (`InlineBranchFolds`).
     *
     * @var array<string, array<string, array<string, array<int, string>>>>
     */
    private array $inlineUnionBranchClasses = [];

    /**
     * The name each component schema has in its document, by class name — what an implicit
     * discriminator value is, while the class name is normalized (`cat_v2` becomes `CatV2`).
     *
     * @var array<string, string>
     */
    private array $componentNames = [];

    /**
     * Object bases with a `discriminator` and no `mapping`, by class name, waiting for their variants:
     * those are the schemas that `allOf` the base, and they are only all known once registration ends.
     *
     * @var array<string, string> class name => discriminator property name
     */
    private array $pendingAllOfDiscriminators = [];

    /**
     * Every document of the run as written — its anchors resolved and its `$defs` folded, its references
     * not yet rewritten — keyed by its file (`''` for an array document). A class's text-or-JSON reading
     * is decided from its own document's operations, and a document reads the same here whichever run
     * reads it, the one it is the root of or one that `--ref`s it; see `textWireComponentClasses()`.
     *
     * @var array<string, array<mixed>>
     */
    private array $preparedDocuments = [];

    /** Set once the registered schemas went through `inlineNullSchemaReferences()`. */
    private bool $referencesNormalized = false;

    /**
     * Set once every class is analysed, before the first is rendered (`finalizeGeneration()`): from
     * then on the registry is complete, and registering a class it does not hold is a bug.
     */
    private bool $registryComplete = false;

    /** The registry as analysis left it, taken by {@see completeRegistry()}. */
    private ?RegistrySnapshot $registryAtCompletion = null;

    /** What rendering reads, frozen by {@see completeRegistry()}. */
    private ?FrozenRegistry $frozenRegistry = null;

    /** The `openapi` version of the root document, for a referenced file that names none. */
    private ?string $rootOpenApiVersion = null;

    /**
     * Where the constraint extraction under way stands: not the registry, the walk's own cursor, which every
     * extraction moves, before and after the registry is complete (`ExtractionState`).
     */
    public readonly ExtractionState $extraction;

    public function __construct()
    {
        $this->extraction = new ExtractionState();
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function dtoSchemas(): array
    {
        return $this->dtoSchemas;
    }

    /**
     * @return array<string, array{type: string, values: array<int, string|int>, caseNames: array<int, string>, descriptions: array<int, ?string>}>
     */
    public function enumSchemas(): array
    {
        return $this->enumSchemas;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function rawSchemasByClass(): array
    {
        return $this->rawSchemasByClass;
    }

    /**
     * @return array<string, true>
     */
    public function parentClasses(): array
    {
        return $this->parentClasses;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function unionInterfacesByClass(): array
    {
        return $this->unionInterfacesByClass;
    }

    /**
     * @return array<string, array{propertyName: string, mapping: array<array-key, string>}>
     */
    public function discriminatorSchemas(): array
    {
        return $this->discriminatorSchemas;
    }

    /**
     * @return array<string, string|null>
     */
    public function schemaSourceFiles(): array
    {
        return $this->schemaSourceFiles;
    }

    /**
     * @return array<string, string>
     */
    public function schemaNamespaces(): array
    {
        return $this->schemaNamespaces;
    }

    /**
     * @return array<string, string>
     */
    public function schemaOutputDirectories(): array
    {
        return $this->schemaOutputDirectories;
    }

    /**
     * @return array<string, string|null>
     */
    public function enumSourceFiles(): array
    {
        return $this->enumSourceFiles;
    }

    /**
     * @return array<string, string>
     */
    public function enumNamespaces(): array
    {
        return $this->enumNamespaces;
    }

    /**
     * @return array<string, string>
     */
    public function enumOutputDirectories(): array
    {
        return $this->enumOutputDirectories;
    }

    /**
     * @return array<string, string>
     */
    public function endpointByClass(): array
    {
        return $this->endpointByClass;
    }

    /**
     * @return array<string, string>
     */
    public function parameterSummaryByClass(): array
    {
        return $this->parameterSummaryByClass;
    }

    /**
     * @return array<string, true>
     */
    public function deprecatedByClass(): array
    {
        return $this->deprecatedByClass;
    }

    /**
     * @return array<string, string>
     */
    public function relatedByClass(): array
    {
        return $this->relatedByClass;
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function sharedObjectClassesAbove(): array
    {
        return $this->sharedObjectClassesAbove;
    }

    public function rootSpecFile(): ?string
    {
        return $this->rootSpecFile;
    }

    public function baseOutputDirectory(): string
    {
        return $this->baseOutputDirectory;
    }

    public function baseNamespace(): string
    {
        return $this->baseNamespace;
    }

    public function documentSelfUri(): ?string
    {
        return $this->documentSelfUri;
    }

    /**
     * @return array<string, true>
     */
    public function requestPayloadClasses(): array
    {
        return $this->requestPayloadClasses;
    }

    /**
     * @return array<string, list<string>>
     */
    public function requestBodyMediaTypes(): array
    {
        return $this->requestBodyMediaTypes;
    }

    /**
     * @return list<array{schema: array<mixed>, mediaType: string, sourceFile: string|null, operation: string, document: string|null, namesPayload: bool}>
     */
    public function referencedRequestBodies(): array
    {
        return $this->referencedRequestBodies;
    }

    /**
     * @return list<array{operation: string, schema: array<mixed>}>
     */
    public function valueRequestBodies(): array
    {
        return $this->valueRequestBodies;
    }

    /**
     * @return array<mixed>
     */
    public function requestBodyComponents(): array
    {
        return $this->requestBodyComponents;
    }

    /**
     * @return array<string, true>
     */
    public function parameterPayloadClasses(): array
    {
        return $this->parameterPayloadClasses;
    }

    /**
     * @return array<string, array<int, list<string>>>
     */
    public function unionMembersByBranch(): array
    {
        return $this->unionMembersByBranch;
    }

    /**
     * @return array<string, array<string, array<string, array<int, string>>>>
     */
    public function inlineUnionBranchClasses(): array
    {
        return $this->inlineUnionBranchClasses;
    }

    /**
     * @param array<string, array<int, string>> $byKeyword union keyword => branch index => class
     */
    public function recordInlineUnionBranchClasses(string $ownerClassName, string $propertyName, array $byKeyword): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->inlineUnionBranchClasses[$ownerClassName][$propertyName] = $byKeyword;
    }

    /**
     * @return array<string, string>
     */
    public function componentNames(): array
    {
        return $this->componentNames;
    }

    /**
     * @return array<string, string>
     */
    public function pendingAllOfDiscriminators(): array
    {
        return $this->pendingAllOfDiscriminators;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function preparedDocuments(): array
    {
        return $this->preparedDocuments;
    }

    public function referencesNormalized(): bool
    {
        return $this->referencesNormalized;
    }

    public function rootOpenApiVersion(): ?string
    {
        return $this->rootOpenApiVersion;
    }

    /** Where the run reads from and writes to; set once, when the run starts. */
    public function startAt(?string $rootSpecFile, string $baseOutputDirectory, string $baseNamespace): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->rootSpecFile = $rootSpecFile;
        $this->baseOutputDirectory = $baseOutputDirectory;
        $this->baseNamespace = $baseNamespace;
    }

    public function useRootOpenApiVersion(?string $version): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->rootOpenApiVersion = $version;
    }

    public function useDocumentSelfUri(?string $uri): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->documentSelfUri = $uri;
    }

    /**
     * @param array<mixed> $document
     */
    public function recordPreparedDocument(string $file, array $document): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->preparedDocuments[$file] = $document;
    }

    /**
     * A new class: its schema and where it is written. {@see SchemaRegistry::registerSchema()} is the one caller.
     *
     * @param array<mixed> $schema
     */
    public function registerDto(string $className, array $schema, ?string $sourceFile, string $namespace, string $outputDirectory): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->dtoSchemas[$className] = $schema;
        $this->schemaSourceFiles[$className] = $sourceFile;
        $this->schemaNamespaces[$className] = $namespace;
        $this->schemaOutputDirectories[$className] = $outputDirectory;
    }

    /**
     * The schema of a class already registered, rewritten by a pass over the registry.
     *
     * @param array<mixed> $schema
     */
    public function replaceDtoSchema(string $className, array $schema): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->dtoSchemas[$className] = $schema;
    }

    /**
     * A new enum class: its cases and where it is written. {@see EnumRegistry} is the one caller.
     *
     * @param array{type: string, values: array<int, string|int>, caseNames: array<int, string>, descriptions: array<int, ?string>} $enum
     */
    public function registerEnum(string $enumName, array $enum, ?string $sourceFile, string $namespace, string $outputDirectory): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->enumSchemas[$enumName] = $enum;
        $this->enumSourceFiles[$enumName] = $sourceFile;
        $this->enumNamespaces[$enumName] = $namespace;
        $this->enumOutputDirectories[$enumName] = $outputDirectory;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function recordRawSchema(string $className, array $schema): void
    {
        // Analysis met again while a class renders records what it recorded then: nothing to write.
        if ($this->registryComplete && array_key_exists($className, $this->rawSchemasByClass) && $this->rawSchemasByClass[$className] === $schema) {
            return;
        }
        $this->assertRegistryOpen(__FUNCTION__);
        $this->rawSchemasByClass[$className] = $schema;
    }

    public function markParentClass(string $className): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->parentClasses[$className] = true;
    }

    public function addUnionInterface(string $unionClass, string $className): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->unionInterfacesByClass[$unionClass][] = $className;
    }

    /**
     * @param array{propertyName: string, mapping: array<array-key, string>} $discriminator
     */
    public function registerDiscriminator(string $className, array $discriminator): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->discriminatorSchemas[$className] = $discriminator;
    }

    /**
     * Forgets the discriminator of a schema that writes no class — a union with a scalar member
     * (`oneOf: [$ref: Cat, {type: string}]`): it is a value, so no member can extend or implement it.
     */
    public function withdrawDiscriminator(string $className): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $kept = [];
        foreach ($this->discriminatorSchemas as $baseClass => $discriminator) {
            if ($baseClass !== $className) {
                $kept[$baseClass] = $discriminator;
            }
        }
        $this->discriminatorSchemas = $kept;
    }

    public function recordComponentName(string $className, string $componentName): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->componentNames[$className] = $componentName;
    }

    public function deferAllOfDiscriminator(string $className, string $propertyName): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->pendingAllOfDiscriminators[$className] = $propertyName;
    }

    public function clearPendingAllOfDiscriminators(): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->pendingAllOfDiscriminators = [];
    }

    public function markDeprecated(string $className): void
    {
        // A schema met again while a class renders marks what analysis marked: nothing to write.
        if ($this->registryComplete && array_key_exists($className, $this->deprecatedByClass)) {
            return;
        }
        $this->assertRegistryOpen(__FUNCTION__);
        $this->deprecatedByClass[$className] = true;
    }

    public function recordEndpoint(string $className, string $endpoint): void
    {
        // Analysis met again while a class renders records what it recorded then: nothing to write.
        if ($this->registryComplete && array_key_exists($className, $this->endpointByClass) && $this->endpointByClass[$className] === $endpoint) {
            return;
        }
        $this->assertRegistryOpen(__FUNCTION__);
        $this->endpointByClass[$className] = $endpoint;
    }

    public function recordParameterSummary(string $className, string $summary): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->parameterSummaryByClass[$className] = $summary;
    }

    public function recordRelated(string $className, string $origin): void
    {
        // Analysis met again while a class renders records what it recorded then: nothing to write.
        if ($this->registryComplete && array_key_exists($className, $this->relatedByClass) && $this->relatedByClass[$className] === $origin) {
            return;
        }
        $this->assertRegistryOpen(__FUNCTION__);
        $this->relatedByClass[$className] = $origin;
    }

    /**
     * @param array<string, string> $classesAbove
     */
    public function recordSharedObjectClasses(string $className, array $classesAbove): void
    {
        // A class rendering resolves again to one analysis already placed: the record it makes is that one.
        if ($this->registryComplete && ($this->sharedObjectClassesAbove[$className] ?? null) === $classesAbove) {
            return;
        }
        $this->assertRegistryOpen(__FUNCTION__);
        $this->sharedObjectClassesAbove[$className] = $classesAbove;
    }

    /**
     * @param array<int, list<string>> $membersByBranch
     */
    public function recordUnionMembersByBranch(string $key, array $membersByBranch): void
    {
        // Analysis met again while a class renders records what it recorded then: nothing to write.
        if ($this->registryComplete && array_key_exists($key, $this->unionMembersByBranch) && $this->unionMembersByBranch[$key] === $membersByBranch) {
            return;
        }
        $this->assertRegistryOpen(__FUNCTION__);
        $this->unionMembersByBranch[$key] = $membersByBranch;
    }

    public function markRequestPayload(string $className): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->requestPayloadClasses[$className] = true;
    }

    public function markParameterPayload(string $className): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->parameterPayloadClasses[$className] = true;
    }

    /**
     * @param list<string> $mediaTypes
     */
    public function recordRequestBodyMediaTypes(string $className, array $mediaTypes): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->requestBodyMediaTypes[$className] = $mediaTypes;
    }

    /**
     * The request bodies once every referenced one is attributed (`DtoGenerator::attributeReferencedRequestBodies()`).
     *
     * @param array<string, list<string>> $mediaTypes
     * @param array<string, true> $payloadClasses
     */
    public function attributeRequestBodies(array $mediaTypes, array $payloadClasses): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->requestBodyMediaTypes = $mediaTypes;
        $this->requestPayloadClasses = $payloadClasses;
    }

    /**
     * @param array{schema: array<mixed>, mediaType: string, sourceFile: string|null, operation: string, document: string|null, namesPayload: bool} $body
     */
    public function recordReferencedRequestBody(array $body): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->referencedRequestBodies[] = $body;
    }

    /**
     * @param array{operation: string, schema: array<mixed>} $body
     */
    public function recordValueRequestBody(array $body): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->valueRequestBodies[] = $body;
    }

    /**
     * @param array<mixed> $components
     */
    public function useRequestBodyComponents(array $components): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->requestBodyComponents = $components;
    }

    public function markReferencesNormalized(): void
    {
        $this->assertRegistryOpen(__FUNCTION__);
        $this->referencesNormalized = true;
    }

    /**
     * Every class is analysed: from now on the registry is complete and rendering only reads it.
     */
    public function completeRegistry(): void
    {
        $this->registryComplete = true;
        $this->registryAtCompletion = $this->registrySnapshot();
        $this->frozenRegistry = new FrozenRegistry(
            dtoSchemas: $this->dtoSchemas,
            inlineUnionBranchClasses: $this->inlineUnionBranchClasses,
            enumSchemas: $this->enumSchemas,
            discriminatorSchemas: $this->discriminatorSchemas,
            unionInterfacesByClass: $this->unionInterfacesByClass,
            parentClasses: $this->parentClasses,
            schemaNamespaces: $this->schemaNamespaces,
            enumNamespaces: $this->enumNamespaces,
            endpointByClass: $this->endpointByClass,
            parameterSummaryByClass: $this->parameterSummaryByClass,
            deprecatedByClass: $this->deprecatedByClass,
            relatedByClass: $this->relatedByClass,
            requestPayloadClasses: $this->requestPayloadClasses,
            parameterPayloadClasses: $this->parameterPayloadClasses,
            requestBodyMediaTypes: $this->requestBodyMediaTypes,
            baseNamespace: $this->baseNamespace,
            rootSpecFile: $this->rootSpecFile,
            preparedDocuments: $this->preparedDocuments,
            rawSchemasByClass: $this->rawSchemasByClass,
            componentNames: $this->componentNames,
            schemaSourceFiles: $this->schemaSourceFiles,
            enumSourceFiles: $this->enumSourceFiles,
        );
    }

    /** What rendering reads of the registry, frozen when it completed; null before {@see completeRegistry()}. */
    public function frozenRegistry(): ?FrozenRegistry
    {
        return $this->frozenRegistry;
    }

    /**
     * Refuses a registry write once the registry is complete: rendering reads the snapshot taken then
     * ({@see SchemaRegistryView}), so a write after it would reach no class, or only those rendered after it.
     *
     * @throws LogicException
     */
    private function assertRegistryOpen(string $write): void
    {
        if ($this->registryComplete) {
            throw new LogicException(sprintf('GenerationRun::%s() after every class was analysed: rendering must only read the registry.', $write));
        }
    }

    /** Whether every class is analysed, see {@see completeRegistry()}. */
    public function registryComplete(): bool
    {
        return $this->registryComplete;
    }

    /** The registry as analysis left it; null before {@see completeRegistry()}. */
    public function registryAtCompletion(): ?RegistrySnapshot
    {
        return $this->registryAtCompletion;
    }

    /** The registry as it is now: every class, its placement, its schema and its relations. */
    public function registrySnapshot(): RegistrySnapshot
    {
        return RegistrySnapshot::of([
            'dtoSchema' => $this->dtoSchemas,
            'enumSchema' => $this->enumSchemas,
            'rawSchema' => $this->rawSchemasByClass,
            'parentClass' => $this->parentClasses,
            'unionInterfaces' => $this->unionInterfacesByClass,
            'discriminator' => $this->discriminatorSchemas,
            'schemaSourceFile' => $this->schemaSourceFiles,
            'schemaNamespace' => $this->schemaNamespaces,
            'schemaOutputDirectory' => $this->schemaOutputDirectories,
            'enumSourceFile' => $this->enumSourceFiles,
            'enumNamespace' => $this->enumNamespaces,
            'enumOutputDirectory' => $this->enumOutputDirectories,
            'endpoint' => $this->endpointByClass,
            'parameterSummary' => $this->parameterSummaryByClass,
            'deprecated' => $this->deprecatedByClass,
            'related' => $this->relatedByClass,
            'componentName' => $this->componentNames,
            'requestPayload' => $this->requestPayloadClasses,
            'parameterPayload' => $this->parameterPayloadClasses,
            'requestBodyMediaTypes' => $this->requestBodyMediaTypes,
            'unionMembersByBranch' => $this->unionMembersByBranch,
            'inlineUnionBranchClasses' => $this->inlineUnionBranchClasses,
            'sharedObjectClassesAbove' => $this->sharedObjectClassesAbove,
        ]);
    }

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
        if ($className === $ownerClassName || !array_key_exists($ownerClassName, $this->sharedObjectClassesAbove)) {
            return;
        }
        // Analysis met again while a class renders places the class where it placed it then: nothing to write.
        if ($this->registryComplete && ($this->sharedObjectClassesAbove[$className] ?? null) === $this->sharedObjectClassesAbove[$ownerClassName]) {
            return;
        }
        $this->assertRegistryOpen(__FUNCTION__);
        $this->sharedObjectClassesAbove[$className] = $this->sharedObjectClassesAbove[$ownerClassName];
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
