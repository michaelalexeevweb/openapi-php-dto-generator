<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use OpenapiPhpDtoGenerator\Command\Schema\SchemaBranches;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaNames;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistry;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;

/**
 * The request-body attribution of a run: which generated class each operation's request body arrives as,
 * and under which media types (`attributeReferencedRequestBodies()`). Run once by `DtoGenerator::finalizeGeneration()`,
 * after the registry holds every schema and before the classes are expanded and rendered; it records what
 * it finds in the run and warns through it.
 *
 * Made per run in `DtoGenerator::beginRun()`.
 *
 * @internal
 */
final readonly class RequestBodyAttribution
{
    public function __construct(
        private GenerationConfig $config,
        private GenerationRun $run,
        private DocumentLoader $documents,
        private OperationSchemas $operations,
        private SchemaPlacement $placement,
        private SchemaShapes $shapes,
        private SchemaRegistry $registry,
        private SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * Gives each request body that names no class of its own to the class actually generated for it:
     * a `$ref` followed through alias components (a chain of them, one in another file, one that
     * points back), and a single-reference `allOf` / `oneOf` / `anyOf` unwrapped.
     *
     * A body declared under a form or multipart type that cannot be pinned to ONE class — a union of
     * several, a reference that leads nowhere generated — takes the JSON-only mark off every class it
     * may arrive as, and when even those are unknown, off every class of its document: wrongly refusing
     * a request the document allows breaks valid traffic, while a missing mark only keeps the permissive
     * lookup every class had before the mark existed. A JSON body needs no such care: it adds only a JSON
     * type, which cannot make a class look JSON-only that is not.
     *
     * A body naming a union component arrives as one of its members, never as the abstract base or
     * the interface generated for the union itself, which nothing can deserialize — so the members
     * are what its media type is attributed to.
     *
     * A body `$ref` into another file names that class as the operation's payload, as a local one does
     * — when this run owns the class. A class generated into a place several documents share — a
     * `--ref` target, the `common` convention — is written by every run that reaches it, so what it is
     * as a payload (a FormRequest, `#[FromBody]`, the root-array check, the media-type mark) is decided
     * by its OWN document's operations alone, read off that document (`ownRequestBodiesOf()`), in
     * every run: the run of its document and a run that references it write the same file. An operation
     * of this document posting such a class uses it as its own document reads it, and is reported when
     * that document never receives it as a body, or not under this media type.
     */
    public function attributeReferencedRequestBodies(): void
    {
        $sharedDocuments = [];
        foreach (array_keys($this->run->dtoSchemas()) as $className) {
            $sourceFile = $this->run->schemaSourceFiles()[$className] ?? null;
            if ($sourceFile !== null && $this->placement->isGeneratedIntoASharedPlace($className)) {
                $sharedDocuments[$sourceFile] = true;
            }
        }

        $payloads = [];
        foreach (array_keys($this->run->requestPayloadClasses()) as $className) {
            if ($this->requestBodyOwnerDocument($className) === $this->run->rootSpecFile()) {
                $payloads[$className] = true;
            }
        }
        $bodies = $this->run->referencedRequestBodies();
        foreach (array_keys($sharedDocuments) as $document) {
            $own = $this->ownRequestBodiesOf($document);
            foreach ($own['payloads'] as $className) {
                if ($this->requestBodyOwnerDocument($className) === $document) {
                    $payloads[$className] = true;
                }
            }
            $bodies = [...$bodies, ...$own['bodies']];
        }

        $uncertain = [];
        $unmarkedDocuments = [];
        $foreignBodies = [];
        foreach ($bodies as $body) {
            $mediaType = $body['mediaType'];
            $document = $body['document'];
            $wrapped = $this->singleReferenceOfBody($body['schema']);
            $classNames = $wrapped === null
                ? null
                : $this->requestBodyArrivalClasses(ref: $wrapped, sourceFile: $body['sourceFile']);
            if ($classNames !== null) {
                foreach ($classNames as $className) {
                    if ($this->requestBodyOwnerDocument($className) === $document) {
                        $this->operations->recordRequestBodyMediaType(className: $className, mediaType: $mediaType);
                    }
                }
                $directRef = $body['schema']['$ref'] ?? null;
                if ($body['namesPayload'] && is_string($directRef) && !str_starts_with($this->documents->stripDocumentSelfPrefix($directRef), '#')) {
                    $named = $classNames[0];
                    if ($this->requestBodyOwnerDocument($named) === $document) {
                        $payloads[$named] = true;
                    } else {
                        $foreignBodies[] = ['operation' => $body['operation'], 'className' => $named, 'mediaType' => $mediaType];
                    }
                }
                continue;
            }
            if (OperationSchemas::isJsonMediaTypeName($mediaType)) {
                continue;
            }
            foreach ($this->composedReferencesOfBody($body['schema']) as $reference) {
                $candidates = $this->requestBodyArrivalClasses(ref: $reference, sourceFile: $body['sourceFile']);
                if ($candidates === null) {
                    $unmarkedDocuments[(string)$document] = true;

                    break;
                }
                foreach ($candidates as $candidate) {
                    if ($this->requestBodyOwnerDocument($candidate) === $document) {
                        $uncertain[$candidate] = true;
                    }
                }
            }
        }

        $attributed = [];
        foreach ($this->run->requestBodyMediaTypes() as $className => $mediaTypes) {
            $owner = (string)$this->requestBodyOwnerDocument($className);
            if (!array_key_exists($className, $uncertain) && !array_key_exists($owner, $unmarkedDocuments)) {
                $attributed[$className] = $mediaTypes;
            }
        }
        $this->run->attributeRequestBodies(mediaTypes: $attributed, payloadClasses: $payloads);

        foreach ($foreignBodies as $foreign) {
            $this->warnAboutForeignRequestBody(
                operation: $foreign['operation'],
                className: $foreign['className'],
                mediaType: $foreign['mediaType'],
            );
        }
    }

    /**
     * Reports an operation whose body is a class of another document that its own document does not
     * receive as a body under this media type: the class is written as that document reads it, so
     * nothing makes it this operation's payload (no FormRequest, no `#[FromBody]`, no media-type mark).
     */
    private function warnAboutForeignRequestBody(string $operation, string $className, string $mediaType): void
    {
        $mediaTypes = $this->run->requestBodyMediaTypes()[$className] ?? [];
        $isPayload = array_key_exists($className, $this->run->requestPayloadClasses());
        if ($isPayload && ($mediaTypes === [] || in_array($mediaType, $mediaTypes, true))) {
            return;
        }

        $document = basename((string)$this->requestBodyOwnerDocument($className));
        $warning = sprintf(
            'The request body of %s is %s, a class of %s that %s: the class is shared, and is written as its '
                . 'own document reads it, so %s mode treats it as no request payload of %s. Declare the body '
                . 'in %s too, or give the operation a schema of its own.',
            $operation,
            $className,
            $document,
            $isPayload
                ? sprintf('its operations receive as %s only, not as %s', implode(', ', $mediaTypes), $mediaType)
                : 'no operation of that document receives as a body',
            $this->config->mode,
            $operation,
            $document,
        );
        $this->run->warnOnce($warning);
    }

    /**
     * The document whose operations decide what a class is as a request body: its own document when
     * it is generated into a place other runs write too, this run's root document otherwise.
     */
    private function requestBodyOwnerDocument(string $className): ?string
    {
        return $this->placement->isGeneratedIntoASharedPlace($className)
            ? $this->run->schemaSourceFiles()[$className] ?? null
            : $this->run->rootSpecFile();
    }

    /**
     * The request bodies a document's OWN operations receive, read off the document as written — what
     * the run of that document records for them in `extractInlineRequestSchemas()`: each class a body
     * `$ref`s locally as a payload, and each body that names no class of its own with its media type,
     * for `attributeReferencedRequestBodies()` to attribute. An inline object body is a class of that
     * run alone, and is left out.
     *
     * @return array{payloads: list<string>, bodies: list<array{schema: array<mixed>, mediaType: string, sourceFile: string|null, operation: string, document: string|null, namesPayload: bool}>}
     */
    private function ownRequestBodiesOf(string $document): array
    {
        $openApi = $this->run->preparedDocuments()[$document] ?? null;
        if (!is_array($openApi)) {
            return ['payloads' => [], 'bodies' => []];
        }

        $payloads = [];
        $bodies = [];
        foreach ($this->operations->collectPathItems($openApi) as $path => $pathItem) {
            foreach ($pathItem as $method => $operation) {
                if (!is_string($method) || !OperationSchemas::isHttpMethod($method) || !is_array($operation)) {
                    continue;
                }

                $requestBody = $this->operations->resolveComponentRef($operation['requestBody'] ?? null, 'requestBodies', $openApi);
                $bodySourceFile = $document;
                $attributionOnly = false;
                if (!is_array($requestBody)) {
                    $reached = $this->documents->resolveComponentAcrossFiles(
                        node: $operation['requestBody'] ?? null,
                        section: 'requestBodies',
                        openApi: $openApi,
                        sourceFile: $document,
                    );
                    if ($reached === null) {
                        continue;
                    }
                    [$requestBody, $bodySourceFile] = $reached;
                    $attributionOnly = true;
                }
                $content = is_array($requestBody['content'] ?? null) ? $requestBody['content'] : [];

                foreach ($content as $mediaType => $mediaTypeObject) {
                    $schemaSourceFile = $bodySourceFile;
                    $mediaTypeAttributionOnly = $attributionOnly;
                    $resolvedMediaType = $attributionOnly ? null : $this->operations->resolveComponentRef($mediaTypeObject, 'mediaTypes', $openApi);
                    if (!is_array($resolvedMediaType)) {
                        $reached = $this->documents->resolveComponentAcrossFiles(
                            node: $mediaTypeObject,
                            section: 'mediaTypes',
                            openApi: $openApi,
                            sourceFile: $bodySourceFile,
                        );
                        if ($reached === null) {
                            continue;
                        }
                        [$resolvedMediaType, $schemaSourceFile] = $reached;
                        $mediaTypeAttributionOnly = true;
                    }
                    $schema = $resolvedMediaType['schema'] ?? null;
                    if (!is_array($schema) || !is_string($mediaType) || $mediaType === '') {
                        continue;
                    }

                    $bodyRef = $schema['$ref'] ?? null;
                    $localName = is_string($bodyRef) ? SchemaNames::externalPointerSchemaName($bodyRef) : null;
                    if (!$mediaTypeAttributionOnly && $localName !== null) {
                        $payloads[] = SchemaNames::schemaClassName($localName);
                    }
                    if (is_string($bodyRef) || ($schema['type'] ?? null) !== 'object') {
                        $bodies[] = [
                            'schema' => $schema,
                            'mediaType' => $mediaType,
                            'sourceFile' => $schemaSourceFile,
                            'operation' => strtoupper($method) . ' ' . $path,
                            'document' => $document,
                            // Its own run names a payload by a local `$ref` alone, collected above.
                            'namesPayload' => false,
                        ];
                    }
                }
            }
        }

        return ['payloads' => $payloads, 'bodies' => $bodies];
    }

    /**
     * Every generated class a body `$ref` may arrive as: the class it names, and when that class is a
     * union (`oneOf` / `anyOf` with no properties of its own), each class its members name, at any
     * depth. Null when any of them cannot be found.
     *
     * @return list<string>|null
     */
    private function requestBodyArrivalClasses(string $ref, ?string $sourceFile): ?array
    {
        $classNames = [];
        $pending = [[$ref, $sourceFile]];
        while ($pending !== []) {
            [$nextRef, $nextSourceFile] = array_shift($pending);
            $target = $this->requestBodyTarget(ref: $nextRef, sourceFile: $nextSourceFile);
            if ($target === null) {
                return null;
            }
            if (in_array($target['className'], $classNames, true)) {
                continue;
            }
            $classNames[] = $target['className'];

            $definition = $target['definition'];
            if (array_key_exists('properties', $definition) || array_key_exists('allOf', $definition)) {
                continue;
            }
            foreach (['oneOf', 'anyOf'] as $keyword) {
                $members = $definition[$keyword] ?? null;
                if (!is_array($members)) {
                    continue;
                }
                foreach ($members as $member) {
                    $memberRef = is_array($member) ? ($member['$ref'] ?? null) : null;
                    if (is_string($memberRef)) {
                        $pending[] = [$memberRef, $target['sourceFile']];
                    }
                }
            }
        }

        return $classNames;
    }

    /**
     * The one `$ref` a body consists of: plain (whatever stands beside it, the class is still the one
     * it names), or wrapped in a single-member `allOf` / `oneOf` / `anyOf` with nothing but annotations
     * beside the wrapper. Null for any other shape.
     *
     * @param array<mixed> $schema
     */
    private function singleReferenceOfBody(array $schema): ?string
    {
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            return $ref;
        }

        $wrapper = null;
        foreach (array_keys($schema) as $keyword) {
            if (in_array($keyword, ['allOf', 'oneOf', 'anyOf'], true) && $wrapper === null) {
                $wrapper = $keyword;
                continue;
            }
            if (!in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true) && !str_starts_with((string)$keyword, 'x-')) {
                return null;
            }
        }
        $members = $wrapper === null ? null : $schema[$wrapper];
        if (!is_array($members) || count($members) !== 1 || !is_array($members[0] ?? null)) {
            return null;
        }

        return $this->singleReferenceOfBody($members[0]);
    }

    /**
     * Every `$ref` a body may arrive as: its own, and those of its `allOf` / `oneOf` / `anyOf` members
     * at any depth. A reference under a property names a nested value, not the body's class.
     *
     * @param array<mixed> $schema
     * @return list<string>
     */
    private function composedReferencesOfBody(array $schema): array
    {
        $references = [];
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $references[] = $ref;
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (!is_array($members)) {
                continue;
            }
            foreach ($members as $member) {
                if (is_array($member)) {
                    $references = [...$references, ...$this->composedReferencesOfBody($member)];
                }
            }
        }

        return $references;
    }

    /**
     * The generated class a body `$ref` arrives as, followed through every alias that gets no class
     * of its own: a local one (`isAliasComponent()`) and one that only points into another
     * file — with the definition it was generated from and the file that declares it, against which
     * that definition's own `$ref`s resolve. `$sourceFile` is the document the `$ref` is written in.
     * Null when the chain ends anywhere but at a registered component.
     *
     * @return array{className: string, definition: array<mixed>, sourceFile: string|null}|null
     */
    private function requestBodyTarget(string $ref, ?string $sourceFile): ?array
    {
        $prefix = '#/components/schemas/';
        // Bounded: a chain of aliases that loops back on itself names no class.
        for ($hop = 0; $hop < 64; ++$hop) {
            $ref = $this->documents->stripDocumentSelfPrefix($ref);
            if (!str_starts_with($ref, $prefix)) {
                $resolved = $this->documents->resolveExternalSchemaPointer(ref: $ref, currentSourceFile: $sourceFile);
                if ($resolved === null) {
                    return null;
                }
                [$sourceFile, $ref] = $resolved;
            }
            $schemaName = SchemaNames::externalPointerSchemaName($ref);
            if ($schemaName === null) {
                return null;
            }
            $definition = $sourceFile === null || $sourceFile === $this->run->rootSpecFile()
                ? ($this->run->requestBodyComponents()[$schemaName] ?? null)
                : ($this->documents->externalSchemasOf($sourceFile)[$schemaName] ?? null);
            if (!is_array($definition)) {
                return null;
            }

            $className = SchemaNames::schemaClassName($schemaName);
            $next = null;
            if ($this->shapes->isPureExternalSchemaAlias($definition)) {
                $next = $definition['$ref'];
            } elseif ($this->registry->isAliasComponent($definition)) {
                $next = $this->schemaClassifier->aliasTarget($definition);
            }
            if (!is_string($next)) {
                return array_key_exists($className, $this->run->dtoSchemas()) || array_key_exists($className, $this->run->enumSchemas())
                    ? ['className' => $className, 'definition' => $definition, 'sourceFile' => $sourceFile]
                    : null;
            }
            $ref = $next;
        }

        return null;
    }
}
