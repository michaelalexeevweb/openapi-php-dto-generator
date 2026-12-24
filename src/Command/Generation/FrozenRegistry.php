<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * What rendering reads of the registry, as it stood when every class was analysed
 * ({@see GenerationRun::completeRegistry()}): the arrays themselves, handed out as they were then. PHP copies an
 * array only when it is written, and the registry takes no write once complete (`GenerationRun` throws), so the
 * snapshot costs no copy; {@see SchemaRegistryView} reads it from then on instead of the live run.
 *
 * @internal
 */
final readonly class FrozenRegistry
{
    public function __construct(
        /** @var array<string, array<mixed>> */
        public array $dtoSchemas,
        /** @var array<string, array<string, array<string, array<int, string>>>> */
        public array $inlineUnionBranchClasses,
        /** @var array<string, array{type: string, values: array<int, string|int>, caseNames: array<int, string>, descriptions: array<int, ?string>}> */
        public array $enumSchemas,
        /** @var array<string, array{propertyName: string, mapping: array<array-key, string>}> */
        public array $discriminatorSchemas,
        /** @var array<string, array<int, string>> */
        public array $unionInterfacesByClass,
        /** @var array<string, true> */
        public array $parentClasses,
        /** @var array<string, string> */
        public array $schemaNamespaces,
        /** @var array<string, string> */
        public array $enumNamespaces,
        /** @var array<string, string> */
        public array $endpointByClass,
        /** @var array<string, string> */
        public array $parameterSummaryByClass,
        /** @var array<string, true> */
        public array $deprecatedByClass,
        /** @var array<string, string> */
        public array $relatedByClass,
        /** @var array<string, true> */
        public array $requestPayloadClasses,
        /** @var array<string, true> */
        public array $parameterPayloadClasses,
        /** @var array<string, list<string>> */
        public array $requestBodyMediaTypes,
        public string $baseNamespace,
        public ?string $rootSpecFile,
        /** @var array<string, array<mixed>> */
        public array $preparedDocuments,
        /** @var array<string, array<string, mixed>> */
        public array $rawSchemasByClass,
        /** @var array<string, string> */
        public array $componentNames,
        /** @var array<string, string|null> */
        public array $schemaSourceFiles,
        /** @var array<string, string|null> */
        public array $enumSourceFiles,
    ) {
    }
}
