<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * What rendering reads of a run, and nothing it could write: every registered class with its schema,
 * placement and relations, the request attribution, and the facts of the document being rendered.
 *
 * The mode emitters and the `Emit/` services take this instead of {@see GenerationRun}, so a class
 * rendered cannot register another or change what the registry holds — the registry is complete before
 * the first class renders (`GenerationRun::completeRegistry()`), and rendering only reads it. Until then it
 * reads the run live: a service that also renders during analysis (an enum's namespace, a class name folded)
 * sees the registry as it is then. From then on it reads the {@see FrozenRegistry} taken at completion, and
 * the run refuses any write that would change the registry (5.4.0).
 *
 * @internal
 */
final readonly class SchemaRegistryView
{
    public function __construct(
        private GenerationRun $run,
    ) {
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function dtoSchemas(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->dtoSchemas : $this->run->dtoSchemas();
    }

    /**
     * The union branches judged by their class's fold, see {@see GenerationRun::inlineUnionBranchClasses()}.
     *
     * @return array<string, array<string, array<string, array<int, string>>>>
     */
    public function inlineUnionBranchClasses(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->inlineUnionBranchClasses : $this->run->inlineUnionBranchClasses();
    }

    /**
     * @return array<string, array{type: string, values: array<int, string|int>, caseNames: array<int, string>, descriptions: array<int, ?string>}>
     */
    public function enumSchemas(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->enumSchemas : $this->run->enumSchemas();
    }

    /**
     * @return array<string, array{propertyName: string, mapping: array<array-key, string>}>
     */
    public function discriminatorSchemas(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->discriminatorSchemas : $this->run->discriminatorSchemas();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function unionInterfacesByClass(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->unionInterfacesByClass : $this->run->unionInterfacesByClass();
    }

    /**
     * @return array<string, true>
     */
    public function parentClasses(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->parentClasses : $this->run->parentClasses();
    }

    /**
     * @return array<string, string>
     */
    public function schemaNamespaces(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->schemaNamespaces : $this->run->schemaNamespaces();
    }

    /**
     * @return array<string, string>
     */
    public function enumNamespaces(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->enumNamespaces : $this->run->enumNamespaces();
    }

    /**
     * @return array<string, string>
     */
    public function endpointByClass(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->endpointByClass : $this->run->endpointByClass();
    }

    /**
     * @return array<string, string>
     */
    public function parameterSummaryByClass(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->parameterSummaryByClass : $this->run->parameterSummaryByClass();
    }

    /**
     * @return array<string, true>
     */
    public function deprecatedByClass(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->deprecatedByClass : $this->run->deprecatedByClass();
    }

    /**
     * @return array<string, string>
     */
    public function relatedByClass(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->relatedByClass : $this->run->relatedByClass();
    }

    /**
     * @return array<string, true>
     */
    public function requestPayloadClasses(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->requestPayloadClasses : $this->run->requestPayloadClasses();
    }

    /**
     * @return array<string, true>
     */
    public function parameterPayloadClasses(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->parameterPayloadClasses : $this->run->parameterPayloadClasses();
    }

    /**
     * @return array<string, list<string>>
     */
    public function requestBodyMediaTypes(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->requestBodyMediaTypes : $this->run->requestBodyMediaTypes();
    }

    public function baseNamespace(): string
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->baseNamespace : $this->run->baseNamespace();
    }

    public function rootSpecFile(): ?string
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->rootSpecFile : $this->run->rootSpecFile();
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function preparedDocuments(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->preparedDocuments : $this->run->preparedDocuments();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function rawSchemasByClass(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->rawSchemasByClass : $this->run->rawSchemasByClass();
    }

    /**
     * @return array<string, string>
     */
    public function componentNames(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->componentNames : $this->run->componentNames();
    }

    /**
     * @return array<string, string|null>
     */
    public function schemaSourceFiles(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->schemaSourceFiles : $this->run->schemaSourceFiles();
    }

    /**
     * @return array<string, string|null>
     */
    public function enumSourceFiles(): array
    {
        $frozen = $this->run->frozenRegistry();

        return $frozen !== null ? $frozen->enumSourceFiles : $this->run->enumSourceFiles();
    }

    /** The document a `$ref` read right now resolves against; null for the root document. */
    public function constraintSourceFile(): ?string
    {
        return $this->run->extraction->constraintSourceFile;
    }

    /** Where the constraint extraction under way stands: the walk's cursor, which rendering moves too — not the registry. */
    public function extraction(): ExtractionState
    {
        return $this->run->extraction;
    }
}
