<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaBranches;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaNames;
use OpenapiPhpDtoGenerator\Schema\MediaTypeNames;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use RuntimeException;

/**
 * The schemas a document's operations carry: path items (callbacks and `$ref`s included), inline
 * request bodies and responses, and each operation's parameters gathered into a class, with the
 * endpoint, parameter summary and deprecation each such class is documented with.
 *
 * Made per run with the run's config, state and document loader (`DtoGenerator::beginRun()`);
 * what it learns about an operation is kept in the run (`endpointByClass`, `requestPayloadClasses`, …).
 *
 * @internal
 */
final class OperationSchemas
{
    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly DocumentLoader $documents,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * Path Item Objects to walk: `paths` plus, since OAS 3.1, `webhooks`. A webhook entry is an
     * incoming request our own endpoint receives, so its body/parameters deserve DTOs exactly like
     * a path operation's. The key is a name, not a URL — it is used verbatim for class naming.
     *
     * @param array<mixed> $openApi
     * @return array<string, array<mixed>>
     */
    public function collectPathItems(array $openApi): array
    {
        $items = [];

        foreach (['paths', 'webhooks'] as $section) {
            $group = $openApi[$section] ?? [];
            $this->documents->assertDocumentNodeIsAnObject($group, $section);
            if (!is_array($group)) {
                continue;
            }

            foreach ($group as $key => $pathItem) {
                if (!is_string($key) || !is_array($pathItem)) {
                    continue;
                }

                $pathItem = $this->resolvePathItemRef($pathItem, $key, $openApi);
                // A webhook named like an existing path would otherwise overwrite it.
                $items[$section === 'webhooks' ? 'webhook:' . $key : $key] = $pathItem;
            }
        }

        foreach ($items as $key => $pathItem) {
            $items[$key] = $this->foldAdditionalOperations($pathItem);
        }

        foreach ($items as $pathItem) {
            foreach ($this->collectCallbackPathItems($pathItem, $openApi) as $callbackKey => $callbackPathItem) {
                // Two operations may declare the same callback name with different payloads.
                $uniqueKey = $callbackKey;
                $counter = 2;
                while (array_key_exists($uniqueKey, $items)) {
                    $uniqueKey = $callbackKey . $counter;
                    $counter++;
                }
                $items[$uniqueKey] = $callbackPathItem;
            }
        }

        return $items;
    }

    /**
     * Path Item Objects nested under an operation's `callbacks`. The map key there is a runtime
     * expression (`{$request.body#/callbackUrl}`), useless for naming, so the callback name is used
     * instead — the payload is what matters here, not the URL it will be delivered to.
     *
     * A callback may be written as a Reference Object — `{$ref: '#/components/callbacks/Shared'}` —
     * and that spelling produced nothing at all: the payload class was never emitted, while the same
     * callback written inline was. Support existed for one half of a two-way choice, silently.
     *
     * @param array<mixed> $pathItem
     * @param array<mixed> $openApi
     * @return array<string, array<mixed>>
     */
    private function collectCallbackPathItems(array $pathItem, array $openApi): array
    {
        $collected = [];

        foreach ($pathItem as $method => $operation) {
            if (!is_string($method) || !self::isHttpMethod($method) || !is_array($operation)) {
                continue;
            }

            $callbacks = $operation['callbacks'] ?? null;
            if (!is_array($callbacks)) {
                continue;
            }

            foreach ($callbacks as $callbackName => $callback) {
                if (!is_string($callbackName)) {
                    continue;
                }

                // Passes an inline callback through untouched and follows a reference (including a
                // short chain of them) into `components.callbacks`.
                $callback = $this->resolveComponentRef($callback, 'callbacks', $openApi);
                if (!is_array($callback)) {
                    continue;
                }

                foreach ($callback as $expression => $callbackPathItem) {
                    if (!is_string($expression) || !is_array($callbackPathItem)) {
                        continue;
                    }
                    $collected['callback:' . $callbackName] = $callbackPathItem;
                }
            }
        }

        return $collected;
    }

    /**
     * Resolves a `$ref` to a reusable component of the given section (`requestBodies`,
     * `responses`, …) so a referenced body/response contributes its schema like an inline one.
     * Non-references pass through; unresolvable references yield null and are skipped by callers.
     *
     * @param array<mixed> $openApi
     * @return array<mixed>|null
     */
    public function resolveComponentRef(mixed $node, string $section, array $openApi): ?array
    {
        if (!is_array($node)) {
            return null;
        }

        $ref = $node['$ref'] ?? null;
        if (!is_string($ref)) {
            return $node;
        }

        $prefix = '#/components/' . $section . '/';
        if (!str_starts_with($ref, $prefix)) {
            return null;
        }

        $component = $openApi['components'][$section][substr($ref, strlen($prefix))] ?? null;

        // A component may itself be a reference; follow a short chain, guarding against cycles.
        $guard = 0;
        while (is_array($component) && is_string($component['$ref'] ?? null) && $guard++ < 10) {
            $nestedRef = $component['$ref'];
            if (!str_starts_with($nestedRef, $prefix)) {
                return null;
            }
            $component = $openApi['components'][$section][substr($nestedRef, strlen($prefix))] ?? null;
        }

        return is_array($component) ? $component : null;
    }

    public static function isHttpMethod(string $method): bool
    {
        // QUERY (and other custom methods) reach a Path Item through OAS 3.2 additionalOperations,
        // which is folded in before the walkers run — so accept any method token, not just the
        // eight with a fixed field. Non-method keys of a Path Item are excluded explicitly.
        if (in_array($method, ['parameters', 'servers', 'summary', 'description', '$ref', 'additionalOperations'], true)) {
            return false;
        }

        return preg_match('/^[a-zA-Z][a-zA-Z0-9-]*$/', $method) === 1;
    }

    /**
     * OAS 3.2 `additionalOperations` holds operations for methods that have no fixed field (QUERY
     * and friends). They are operations like any other, so they are folded into the Path Item under
     * their method name — lowercased, since every walker matches methods case-insensitively.
     *
     * @param array<mixed> $pathItem
     * @return array<mixed>
     */
    private function foldAdditionalOperations(array $pathItem): array
    {
        $additional = $pathItem['additionalOperations'] ?? null;
        $pathItem = array_diff_key($pathItem, ['additionalOperations' => true]);

        if (!is_array($additional)) {
            return $pathItem;
        }

        foreach ($additional as $method => $operation) {
            if (!is_string($method) || $method === '' || !is_array($operation)) {
                continue;
            }
            // The spec forbids re-declaring a fixed-field method here; if one shows up anyway the
            // fixed field wins rather than being silently overwritten.
            $normalizedMethod = strtolower($method);
            if (!array_key_exists($normalizedMethod, $pathItem)) {
                $pathItem[$normalizedMethod] = $operation;
            }
        }

        return $pathItem;
    }

    /**
     * A Path Item written as a reference, resolved into the item it points at.
     *
     * The Path Item Object carries a `$ref` field of its own, and 3.1 adds `components.pathItems` as
     * the place such a reference usually points. Neither was read: `/viaref: {$ref: …}` produced no
     * classes and no message, so a document that factors a shared path out into a component simply
     * had part of itself ignored.
     *
     * Two pointer shapes, both local:
     *   `#/components/pathItems/Name` — the 3.1 home for shared path items;
     *   `#/paths/~1a~1{id}`          — a pointer at another path, escaped per RFC 6901.
     *
     * Keys the referencing item declares ITSELF win over the ones it inherits. The specification
     * calls that case undefined for 3.0 and asks for siblings to be ignored in 3.1; overlaying is the
     * reading that cannot silently lose an operation someone wrote down.
     *
     * An unresolvable pointer stops generation, for the same reason a broken schema `$ref` has since
     * 2.15.30: the alternative is emitting a document whose parts are missing without saying so.
     *
     * @param array<mixed> $pathItem
     * @param array<mixed> $openApi
     * @return array<mixed>
     */
    private function resolvePathItemRef(array $pathItem, string $key, array $openApi): array
    {
        $ref = $pathItem['$ref'] ?? null;
        if (!is_string($ref)) {
            return $pathItem;
        }

        // An external pointer is VALID OpenAPI that this generator does not implement, which is a
        // different thing from a pointer that leads nowhere. Saying so plainly beats one message for
        // two situations a reader would fix differently.
        if (!str_starts_with($ref, '#/')) {
            throw new RuntimeException(sprintf(
                'Path item reference "%s" on "%s" points outside this document. External path item '
                . 'references are not supported; move the path item into #/components/pathItems, or '
                . 'inline it.',
                $ref,
                $key,
            ));
        }

        $target = $this->resolveLocalPathItemPointer($ref, $openApi);
        if ($target === null) {
            throw new RuntimeException(sprintf(
                'Unresolvable path item reference "%s" on "%s": nothing at that pointer. Supported '
                . 'targets are #/components/pathItems/<name> and #/paths/<escaped path>.',
                $ref,
                $key,
            ));
        }

        $pathItem = array_diff_key($pathItem, ['$ref' => true]);

        return $pathItem + $target;
    }

    /**
     * @param array<mixed> $openApi
     * @return array<mixed>|null
     */
    private function resolveLocalPathItemPointer(string $ref, array $openApi): ?array
    {
        foreach (['#/components/pathItems/' => ['components', 'pathItems'], '#/paths/' => ['paths']] as $prefix => $segments) {
            if (!str_starts_with($ref, $prefix)) {
                continue;
            }

            // RFC 6901: `~1` is a slash and `~0` a tilde, in that order — the reverse un-escapes
            // `~01` into `~1` instead of leaving it alone.
            $name = str_replace(['~1', '~0'], ['/', '~'], substr($ref, strlen($prefix)));

            $node = $openApi;
            foreach ([...$segments, $name] as $segment) {
                $node = is_array($node) ? ($node[$segment] ?? null) : null;
            }

            return is_array($node) ? $node : null;
        }

        return null;
    }

    /**
     * @param array<mixed> $openApi
     * @return array<string, mixed>
     */
    public function extractParameterSchemas(array $openApi): array
    {
        $paths = $this->collectPathItems($openApi);

        $parameterSchemas = [];
        $parameterOwners = [];

        foreach ($paths as $path => $pathItem) {
            // Declared once for the whole path and applying to every operation on it — the ordinary
            // way to write `/items/{id}` rather than repeating `id` under get, put and delete.
            $pathLevelParameters = $this->resolveParameters(
                parameters: is_array($pathItem['parameters'] ?? null) ? $pathItem['parameters'] : [],
                openApi: $openApi,
            );

            foreach ($pathItem as $method => $operation) {
                if (!is_string($method) || !self::isHttpMethod($method) || !is_array($operation)) {
                    continue;
                }

                $operationParameters = $this->resolveParameters(
                    parameters: is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [],
                    openApi: $openApi,
                );

                $resolvedParameters = $this->mergePathItemParameters(
                    pathLevel: $pathLevelParameters,
                    operationLevel: $operationParameters,
                );
                $this->warnAboutPathParameterMismatches($path, $resolvedParameters);
                $pathAndQueryParameters = $this->filterPathAndQueryParameters($resolvedParameters);
                $ownerKey = strtoupper($method) . ' ' . $path;

                // Symfony binds route, header and cookie values as controller arguments of their own,
                // so they are no part of the query DTO — but an inline `enum` on one still deserves
                // its class: a route argument typed with it is resolved and checked by Symfony itself.
                // With `<Op>PathParams` on, a path parameter's enum is that class's own, of the same name.
                $symfonyPathParams = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY && $this->config->symfonyPathParams;
                if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY) {
                    foreach ($resolvedParameters as $parameter) {
                        $location = $parameter['in'] ?? null;
                        $parameterName = $parameter['name'] ?? null;
                        $schema = $parameter['schema'] ?? null;
                        if (
                            !in_array($location, $symfonyPathParams ? ['header', 'cookie'] : ['path', 'header', 'cookie'], true)
                            || !is_string($parameterName)
                            || !is_array($schema)
                            || !is_array($schema['enum'] ?? null)
                            || array_key_exists('$ref', $schema)
                        ) {
                            continue;
                        }
                        $enumName = $this->uniqueEndpointSchemaName(
                            path: $this->pathItemNamingKey($path),
                            tail: ucfirst(strtolower($method)) . ucfirst($location) . 'Params' . self::pascalizeSegment($parameterName),
                            ownerKey: $ownerKey,
                            owners: $parameterOwners,
                        );
                        $parameterSchemas[$enumName] = $schema;
                        $parameterOwners[$enumName] = $ownerKey;
                    }
                }

                $pathParameters = $symfonyPathParams
                    ? array_values(array_filter(
                        array: $resolvedParameters,
                        callback: static fn(array $parameter): bool => ($parameter['in'] ?? null) === 'path',
                    ))
                    : [];
                if ($pathParameters !== []) {
                    $pathSchemaName = $this->uniqueEndpointSchemaName(
                        path: $this->pathItemNamingKey($path),
                        tail: ucfirst(strtolower($method)) . 'PathParams',
                        ownerKey: $ownerKey,
                        owners: $parameterOwners,
                    );
                    $parameterSchemas[$pathSchemaName] = $this->markSchemaDeprecatedByOperation(
                        schema: $this->buildParameterSchema($pathParameters),
                        operation: $operation,
                    );
                    $parameterOwners[$pathSchemaName] = $ownerKey;
                    $this->run->recordEndpoint(className: SchemaNames::schemaClassName($pathSchemaName), endpoint: $ownerKey);
                    $this->run->markRequestPayload(className: SchemaNames::schemaClassName($pathSchemaName));
                    $this->run->markParameterPayload(className: SchemaNames::schemaClassName($pathSchemaName));
                }

                if ($pathAndQueryParameters === []) {
                    continue;
                }

                $schemaName = $this->uniqueEndpointSchemaName(
                    path: $this->pathItemNamingKey($path),
                    tail: ucfirst(strtolower($method)) . 'QueryParams',
                    ownerKey: $ownerKey,
                    owners: $parameterOwners,
                );
                $parameterSchemas[$schemaName] = $this->markSchemaDeprecatedByOperation(
                    schema: $this->buildParameterSchema($pathAndQueryParameters),
                    operation: $operation,
                );
                $parameterOwners[$schemaName] = $ownerKey;
                $this->run->recordEndpoint(className: SchemaNames::schemaClassName($schemaName), endpoint: $ownerKey);
                $this->run->recordParameterSummary(className: SchemaNames::schemaClassName($schemaName), summary: $this->parameterSummary(
                    ownerKey: $ownerKey,
                    heldParameters: $pathAndQueryParameters,
                    allParameters: $resolvedParameters,
                ));
                $this->run->markRequestPayload(className: SchemaNames::schemaClassName($schemaName));
                $this->run->markParameterPayload(className: SchemaNames::schemaClassName($schemaName));
            }
        }

        return $parameterSchemas;
    }

    /**
     * The docblock line naming the parameter locations an `<Operation>QueryParams` class holds — only
     * the ones the operation has. Symfony mode holds the query alone: its other locations reach the
     * controller apart from the class, and the line says so.
     *
     * @param array<mixed> $heldParameters
     * @param array<mixed> $allParameters
     */
    private function parameterSummary(string $ownerKey, array $heldParameters, array $allParameters): string
    {
        $held = $this->parameterLocationLabels($heldParameters);
        $operation = '`' . $ownerKey . '`';
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY) {
            return sprintf('All parameters of %s: %s.', $operation, $this->joinLabels($held));
        }
        $elsewhere = array_values(array_diff($this->parameterLocationLabels($allParameters), $held));
        if ($elsewhere === []) {
            return sprintf('The query parameters of %s.', $operation);
        }

        return sprintf('The query parameters of %s; its %s parameters are bound apart from this class.', $operation, $this->joinLabels($elsewhere));
    }

    /**
     * @param list<string> $labels
     */
    private function joinLabels(array $labels): string
    {
        $last = array_pop($labels);

        return $labels === [] ? (string)$last : implode(', ', $labels) . ' and ' . $last;
    }

    /**
     * The locations the parameters sit in, in a fixed order, each once.
     *
     * @param array<mixed> $parameters
     * @return list<string>
     */
    private function parameterLocationLabels(array $parameters): array
    {
        $present = [];
        foreach ($parameters as $parameter) {
            $location = is_array($parameter) ? $parameter['in'] ?? null : null;
            if (is_string($location)) {
                $present[$location] = true;
            }
        }
        $labels = [];
        foreach (['path' => 'path', 'query' => 'query', 'querystring' => 'query string', 'header' => 'header', 'cookie' => 'cookie'] as $location => $label) {
            if (array_key_exists($location, $present)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param array<mixed> $pathParameters
     * @return array<string, mixed>
     */
    private function buildParameterSchema(array $pathParameters): array
    {
        $properties = [];
        $required = [];

        foreach ($pathParameters as $parameter) {
            if (!is_array($parameter)) {
                continue;
            }

            $name = $parameter['name'] ?? null;
            $schema = $parameter['schema'] ?? null;

            // A parameter may serialize a complex value via `content` (e.g.
            // content: {application/json: {schema}}) instead of a plain `schema`. Extract the
            // (single) media type's schema; JSON media types are decoded at deserialization.
            $contentJson = false;
            $contentMediaType = null;
            if (!is_array($schema) && is_array($parameter['content'] ?? null)) {
                foreach ($parameter['content'] as $mediaType => $mediaTypeObject) {
                    if (is_array($mediaTypeObject) && is_array($mediaTypeObject['schema'] ?? null)) {
                        $schema = $mediaTypeObject['schema'];
                        $contentMediaType = is_string($mediaType) ? $mediaType : null;
                        $contentJson = $contentMediaType !== null && self::isJsonMediaTypeName($contentMediaType);
                        break;
                    }
                }
            }

            if (!is_string($name) || !is_array($schema)) {
                continue;
            }

            // `deprecated`, `description` and `example` live on the Parameter Object, not on its
            // schema; carry them over (without overwriting the schema's own) so the generated DTO
            // documents a parameter the same way it documents a body property.
            foreach (['deprecated', 'description', 'example'] as $annotation) {
                if (!array_key_exists($annotation, $schema) && array_key_exists($annotation, $parameter)) {
                    $schema[$annotation] = $parameter[$annotation];
                }
            }

            $paramIn = $parameter['in'] ?? null;
            if ($paramIn === 'querystring') {
                // OAS 3.2: the value is the entire query string, always described through
                // `content`. The deserializer reads the raw string and decodes it per media type.
                $schema['x-parameter-in'] = 'querystring';
                $schema['x-parameter-style'] = $contentJson ? 'json' : 'querystring';
                $schema['x-parameter-explode'] = false;
                $this->warnAboutUndecodableParameterContent($name, $contentMediaType, true);
            } elseif (in_array($paramIn, ['path', 'query', 'header', 'cookie'], true)) {
                $this->warnAboutUndecodableParameterContent($name, $contentMediaType, false);
                $schema['x-parameter-in'] = $paramIn;
                if ($contentJson) {
                    // A content:application/json parameter arrives as a JSON string; the
                    // deserializer json_decodes it before casting. Reuse the style channel with
                    // a 'json' sentinel (not a real OpenAPI style) to carry that signal.
                    $schema['x-parameter-style'] = 'json';
                    $schema['x-parameter-explode'] = false;
                } else {
                    $schema['x-parameter-style'] = $this->resolveParameterStyle($parameter, $paramIn);
                    $schema['x-parameter-explode'] = $this->resolveParameterExplode(
                        parameter: $parameter,
                        style: $schema['x-parameter-style'],
                    );
                }
                $schema['x-parameter-allow-reserved'] = self::toBoolean($parameter['allowReserved'] ?? false);
                // Tri-state on purpose: only an explicit `allowEmptyValue` reaches the DTO, so the
                // deserializer can tell "spec forbids an empty value" from "spec says nothing".
                if (array_key_exists('allowEmptyValue', $parameter)) {
                    $schema['x-parameter-allow-empty-value'] = self::toBoolean($parameter['allowEmptyValue']);
                }
            }

            // "A unique parameter is defined by a combination of a name and location", so `id` in the
            // path and `id` in the query are two parameters — but they cannot both be `$id`. Keyed by
            // the name alone, the second silently overwrote the first and one of them vanished from
            // the class. The later one takes a key suffixed with its location instead, carrying the
            // real wire name in `x-parameter-name` for the alias and the request lookup to use. The
            // FIRST one keeps the plain key, so nothing moves for the documents where the question
            // never arises.
            $propertyKey = $name;
            if (array_key_exists($propertyKey, $properties)) {
                $suffix = is_string($paramIn) ? ucfirst($paramIn) : 'Duplicate';
                $propertyKey = $name . $suffix;
                $counter = 2;
                while (array_key_exists($propertyKey, $properties)) {
                    $propertyKey = $name . $suffix . $counter;
                    $counter++;
                }

                $schema['x-parameter-name'] = $name;
            }

            $properties[$propertyKey] = $schema;

            $isPathParam = $paramIn === 'path';
            $isRequired = self::toBoolean($parameter['required'] ?? false);

            // OpenAPI path parameters are always required even in malformed specs.
            if ($isPathParam || $isRequired) {
                $required[] = $propertyKey;
            }
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_values(array_unique($required)),
        ];
    }

    public static function toBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }

    /**
     * Resolves the OpenAPI `explode` flag. The spec default is `true` only when the
     * style is `form` or OAS 3.2's `cookie`, and `false` for every other style.
     *
     * @param array<string, mixed> $parameter
     */
    private function resolveParameterExplode(array $parameter, string $style): bool
    {
        if ($style === 'deepObject') {
            // Per RFC6570, deepObject is always exploded (nested brackets like filter[name]=value).
            // OpenAPI spec allows explicit explode: false for deepObject, but it's ignored in practice.
            // deepObject cannot be non-exploded per the spec.
            return true;
        }

        if (array_key_exists('explode', $parameter)) {
            return self::toBoolean($parameter['explode']);
        }

        return $style === 'form' || $style === 'cookie';
    }

    /**
     * Resolves the OpenAPI serialization `style` for a parameter, applying the
     * spec defaults when absent: `form` for query/cookie, `simple` for path/header.
     *
     * @param array<string, mixed> $parameter
     */
    private function resolveParameterStyle(array $parameter, string $paramIn): string
    {
        $style = $parameter['style'] ?? null;
        if (is_string($style) && $style !== '') {
            return $style;
        }

        return in_array($paramIn, ['query', 'cookie'], true) ? 'form' : 'simple';
    }

    private function warnAboutUndecodableParameterContent(
        string $name,
        ?string $mediaType,
        bool $isQueryString,
    ): void {
        if ($mediaType === null || self::isJsonMediaTypeName($mediaType)) {
            return;
        }

        $normalized = strtolower(trim(explode(';', $mediaType)[0]));
        if ($isQueryString && $normalized === 'application/x-www-form-urlencoded') {
            return;
        }

        $warning = sprintf(
            'Parameter "%s" describes its value with media type "%s", which the runtime cannot '
                . 'decode. Its class is generated, but the deserializer sees the raw string and no '
                . 'value will fill it. Only JSON media types are decoded for a parameter%s.',
            $name,
            $mediaType,
            $isQueryString ? ', plus application/x-www-form-urlencoded for `in: querystring`' : '',
        );

        $this->run->warnOnce($warning);
    }

    /**
     * Whether a media type carries JSON (application/json or any structured +json suffix),
     * so a content-typed parameter's string value should be JSON-decoded before validation.
     */
    public static function isJsonMediaTypeName(string $mediaType): bool
    {
        $normalized = strtolower(trim(explode(';', $mediaType)[0]));

        return $normalized === 'application/json' || str_ends_with($normalized, '+json');
    }

    /**
     * Carries an operation's `deprecated` down onto the schema its body, parameters or response
     * produce, so the emitted class says so too.
     *
     * The keyword was honoured on a PROPERTY and dropped everywhere else: an endpoint marked
     * deprecated generated classes that looked exactly like a current endpoint's. A schema that
     * already declares the keyword itself is left alone — it cannot become less deprecated by
     * belonging to a live operation.
     *
     * @param array<string, mixed> $schema
     * @param array<mixed> $operation
     * @return array<string, mixed>
     */
    private function markSchemaDeprecatedByOperation(array $schema, array $operation): array
    {
        if (($operation['deprecated'] ?? false) === true) {
            $schema['deprecated'] = true;
        }

        return $schema;
    }

    public static function pascalizeSegment(string $segment): string
    {
        $splitResult = preg_split('/[\/\-_]+/', $segment);
        $parts = $splitResult !== false ? $splitResult : [];

        $pascalized = '';
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            $pascalized .= ucfirst($part);
        }

        return $pascalized;
    }

    /**
     * Naming input for a Path Item key: a `webhook:`/`callback:` marker becomes a path segment so
     * the class name reads `WebhookNewPetPostRequest` / `CallbackOnDataPostRequest` instead of
     * colliding with a same-named path.
     */
    private function pathItemNamingKey(string $key): string
    {
        foreach (['webhook:', 'callback:'] as $marker) {
            if (str_starts_with($key, $marker)) {
                return rtrim($marker, ':') . '/' . substr($key, strlen($marker));
            }
        }

        return $key;
    }

    /**
     * Builds a collision-free schema name for an endpoint-derived DTO
     * (inline request/response bodies and path/query parameter DTOs).
     *
     * The base name strips path parameters, so distinct endpoints differing only
     * by a path parameter (e.g. `/x/{a}` and `/x`) would otherwise collapse to the
     * same name and silently overwrite each other. When a different endpoint wants
     * an already-owned name, the path-parameter names are injected as a
     * `By<Param...>` segment; a numeric suffix is appended only as a last resort.
     *
     * The same endpoint reclaiming its own name (e.g. several media types under one
     * response) keeps the plain name — that is an intentional single DTO, not a
     * collision.
     *
     * @param array<string, string> $owners map of already-assigned name => owner key
     */
    private function uniqueEndpointSchemaName(string $path, string $tail, string $ownerKey, array $owners): string
    {
        $base = self::normalizePathForSchemaName($path);
        $name = $base . $tail;

        if (($owners[$name] ?? $ownerKey) === $ownerKey) {
            return $name;
        }

        $paramSuffix = '';
        foreach ($this->pathParameterNames($path) as $parameterName) {
            $paramSuffix .= self::pascalizeSegment($parameterName);
        }

        $prefix = $base . ($paramSuffix !== '' ? 'By' . $paramSuffix : '');
        $candidate = $prefix . $tail;
        $counter = 2;
        while (array_key_exists($candidate, $owners) && $owners[$candidate] !== $ownerKey) {
            $candidate = $prefix . $tail . $counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * Extracts the `{placeholder}` parameter names from a path, in order.
     *
     * @return array<int, string>
     */
    private function pathParameterNames(string $path): array
    {
        preg_match_all('/\{([^}]+)\}/', $path, $matches);

        return $matches[1];
    }

    public static function normalizePathForSchemaName(string $path): string
    {
        $pathPart = trim($path, '/');
        $splitResult = preg_split('/[\/\-_]+/', $pathPart);
        $segments = $splitResult !== false ? $splitResult : [];

        $normalizedPath = '';
        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            // Skip path parameter placeholders like {id}, {userId}, etc.
            if (preg_match('/^\{[^}]+\}$/', $segment) === 1) {
                continue;
            }

            $normalizedPath .= ucfirst($segment);
        }

        return $normalizedPath;
    }

    /**
     * @param array<mixed> $parameters
     * @return array<mixed>
     */
    private function filterPathAndQueryParameters(array $parameters): array
    {
        $filtered = [];

        foreach ($parameters as $parameter) {
            if (!is_array($parameter)) {
                continue;
            }

            $paramIn = $parameter['in'] ?? null;
            // Symfony binds a DTO from the query string alone (`#[MapQueryString]`); route, header
            // and cookie values reach the controller as arguments of their own. A path parameter in
            // that DTO made it unbindable: the query never carries it, so a required one failed
            // every request.
            $locations = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY
                ? ['query']
                : ['path', 'query', 'header', 'cookie', 'querystring'];
            if (in_array($paramIn, $locations, true)) {
                $filtered[] = $parameter;
            }
        }

        return $filtered;
    }

    /**
     * Reports a path template and its `in: path` parameters disagreeing, and a path parameter that
     * says it is optional.
     *
     * None of this changes what is emitted, and that is on purpose. A path parameter is required by
     * the specification whether or not the document remembers to say so, and emitting a nullable one
     * from a careless `required: false` would make the DTO lie in the other direction. What was
     * missing is the sentence.
     *
     * The shape that prompted it:
     *
     *     /warehouse/{shelfId}/{?cursor}
     *       - { in: path, name: cursor, required: false }
     *
     * `{?cursor}` is not OpenAPI path templating — that spelling is RFC 6570 query expansion, which
     * `paths` does not use — so the placeholder is literally named `?cursor` and no router will ever
     * fill it. Meanwhile `cursor` was emitted as a REQUIRED path property, so every request to that
     * endpoint would fail on a parameter that cannot arrive. Generation said nothing; the failure
     * waited for the first call.
     *
     * Three separate sentences, because the fixes differ: a placeholder nobody declared, a parameter
     * that is in no placeholder, and a path parameter marked optional.
     *
     * @param array<int, array<string, mixed>> $parameters
     */
    private function warnAboutPathParameterMismatches(string $path, array $parameters): void
    {
        $declared = [];
        foreach ($parameters as $parameter) {
            if (($parameter['in'] ?? null) !== 'path') {
                continue;
            }

            $name = $parameter['name'] ?? null;
            if (!is_string($name)) {
                continue;
            }

            $declared[$name] = true;

            if (($parameter['required'] ?? null) !== true) {
                $this->run->warnOnce(sprintf(
                    'Path parameter "%s" on "%s" is not marked `required: true`. A path parameter is '
                    . 'always required, so the generated property is mandatory regardless — the '
                    . 'document and the code disagree only on paper.',
                    $name,
                    $path,
                ));
            }
        }

        $placeholders = $this->pathParameterNames($path);
        foreach ($placeholders as $placeholder) {
            if (array_key_exists($placeholder, $declared)) {
                continue;
            }

            $this->run->warnOnce(sprintf(
                'The path "%s" contains the placeholder {%s}, which no `in: path` parameter declares. '
                . 'OpenAPI path templating is {name} — a spelling such as {?name} is RFC 6570 query '
                . 'expansion and is not read here, so nothing will ever fill it.',
                $path,
                $placeholder,
            ));
        }

        foreach (array_keys($declared) as $name) {
            if (in_array($name, $placeholders, true)) {
                continue;
            }

            $this->run->warnOnce(sprintf(
                'Parameter "%s" on "%s" is declared `in: path`, but the path template has no {%s}. '
                . 'It is emitted as a required property that no request can supply.',
                $name,
                $path,
                $name,
            ));
        }
    }

    /**
     * Path Item parameters plus the operation's own, the operation winning on a clash.
     *
     * OpenAPI: a Path Item may declare `parameters` that apply to EVERY operation on that path, and
     * an operation may override one of them by matching name AND location. It is how `/items/{id}` is
     * normally written — `id` once, not once per method. The generator read the operation's list
     * alone, so a path-level parameter never reached the emitted class: `/items/{id}` with `id`
     * declared on the path produced a class without `id`, and the application had no way to read the
     * path parameter at all. Silently — the property was simply absent.
     *
     * A path-level parameter that the operation overrides keeps its POSITION and takes the
     * operation's definition, so the argument order does not depend on which methods happen to
     * override what. The identity is (name, in) exactly as the specification defines it: two
     * parameters may share a name if they sit in different places.
     *
     * @param array<int, array<string, mixed>> $pathLevel
     * @param array<int, array<string, mixed>> $operationLevel
     * @return array<int, array<string, mixed>>
     */
    private function mergePathItemParameters(array $pathLevel, array $operationLevel): array
    {
        $merged = [];
        foreach ($pathLevel as $parameter) {
            $merged[$this->parameterIdentity($parameter)] = $parameter;
        }

        foreach ($operationLevel as $parameter) {
            // Assigning to an existing key replaces the value and keeps the slot, which is what makes
            // an override sit where the path declared it.
            $merged[$this->parameterIdentity($parameter)] = $parameter;
        }

        return array_values($merged);
    }

    /**
     * The (name, in) pair the specification uses to tell two parameters apart, as one string.
     *
     * A parameter missing either half cannot collide with anything, so it gets a key of its own
     * rather than being merged into the group of all such parameters.
     *
     * @param array<string, mixed> $parameter
     */
    private function parameterIdentity(array $parameter): string
    {
        $name = $parameter['name'] ?? null;
        $in = $parameter['in'] ?? null;
        if (!is_string($name) || !is_string($in)) {
            return 'anonymous:' . spl_object_id((object)$parameter);
        }

        return $in . ':' . $name;
    }

    /**
     * @param array<mixed> $parameters
     * @param array<mixed> $openApi
     * @return array<mixed>
     */
    private function resolveParameters(array $parameters, array $openApi): array
    {
        $resolved = [];

        foreach ($parameters as $parameter) {
            if (!is_array($parameter)) {
                continue;
            }

            // If parameter is a reference, resolve it
            if (array_key_exists('$ref', $parameter) && is_string($parameter['$ref'])) {
                $resolvedParam = $this->resolveParameterRef($parameter['$ref'], $openApi);
                if ($resolvedParam !== null) {
                    $resolved[] = $resolvedParam;
                }
                continue;
            }

            $resolved[] = $parameter;
        }

        return $resolved;
    }

    /**
     * @param array<mixed> $openApi
     * @return array<string, mixed>|null
     */
    private function resolveParameterRef(string $ref, array $openApi): ?array
    {
        $prefix = '#/components/parameters/';
        if (!str_starts_with($ref, $prefix)) {
            return null;
        }

        $parameterName = substr($ref, strlen($prefix));
        $componentsParameters = $openApi['components']['parameters'] ?? [];

        if (!is_array($componentsParameters) || !array_key_exists($parameterName, $componentsParameters)) {
            return null;
        }

        $parameter = $componentsParameters[$parameterName];

        return is_array($parameter) ? $parameter : null;
    }

    /**
     * @param array<mixed> $openApi
     * @return array<string, mixed>
     */
    public function extractInlineResponseSchemas(array $openApi): array
    {
        $paths = $this->collectPathItems($openApi);

        $inlineSchemas = [];
        $inlineOwners = [];

        foreach ($paths as $path => $pathItem) {
            foreach ($pathItem as $method => $operation) {
                if (!is_string($method) || !self::isHttpMethod($method) || !is_array($operation)) {
                    continue;
                }

                $responses = $operation['responses'] ?? [];
                if (!is_array($responses)) {
                    continue;
                }

                foreach ($responses as $statusCode => $response) {
                    $response = $this->resolveComponentRef($response, 'responses', $openApi);
                    if (!is_array($response)) {
                        continue;
                    }

                    $content = $response['content'] ?? [];
                    if (!is_array($content)) {
                        continue;
                    }

                    $mediaTypeSuffixes = $this->mediaTypeNameSuffixes($content, $openApi);

                    foreach ($content as $mediaType => $mediaTypeObject) {
                        $mediaTypeObject = $this->resolveComponentRef($mediaTypeObject, 'mediaTypes', $openApi);
                        if (!is_array($mediaTypeObject)) {
                            continue;
                        }

                        $schema = $mediaTypeObject['schema'] ?? null;
                        if (!is_array($schema) || array_key_exists('$ref', $schema)) {
                            continue;
                        }

                        if (($schema['type'] ?? null) !== 'object') {
                            continue;
                        }

                        $ownerKey = strtoupper($method) . ' ' . $path;
                        $schemaName = $this->uniqueEndpointSchemaName(
                            path: $this->pathItemNamingKey($path),
                            tail: $this->responseNameTail((string)$statusCode)
                                . (is_string($mediaType) ? ($mediaTypeSuffixes[$mediaType] ?? '') : ''),
                            ownerKey: $ownerKey,
                            owners: $inlineOwners,
                        );
                        $inlineSchemas[$schemaName] = $this->markSchemaDeprecatedByOperation($schema, $operation);
                        $inlineOwners[$schemaName] = $ownerKey;
                        $this->run->recordEndpoint(className: SchemaNames::schemaClassName($schemaName), endpoint: $ownerKey);
                    }
                }
            }
        }

        return $inlineSchemas;
    }

    /**
     * The name part a response status contributes: `200` stays `200`, `default` becomes `Default`.
     *
     * `normalizeClassName()` lowercases each segment and capitalises its first letter, and it finds
     * segment boundaries at non-alphanumerics or a lower-to-upper camel step. `Jobsdefault` has
     * neither, so the word sat there in lowercase while every numeric sibling read as `Jobs200`. The
     * underscore is not part of any emitted name — it exists only to give the normaliser the boundary
     * it needs, and it is gone by the time a class name is built.
     *
     * Applied ONLY to a purely alphabetic status, which in OpenAPI means `default` and nothing else.
     * A wildcard range like `4XX` is deliberately untouched: it has a digit, so the normaliser already
     * splits it, and adding a boundary would rewrite `Jobs4Xx` into `Jobs4xx` — a rename for no gain.
     */
    private function responseNameTail(string $statusCode): string
    {
        return ctype_alpha($statusCode) ? '_' . $statusCode : $statusCode;
    }

    /**
     * Name suffixes for the media types of ONE `content` map — empty for the one that keeps the
     * plain name, distinct for the rest.
     *
     * `content` is a MAP keyed by media type, so an operation may legitimately describe several
     * representations of the same payload: `application/json` beside `application/xml`, a form
     * fallback beside JSON, `text/csv` beside JSON on a response. The name was derived from the
     * operation alone, so every one of them resolved to the SAME class name and each overwrote the
     * last — the document's final media type won and the others vanished with no warning. A client
     * posting JSON to an operation that also declared a form got `Required parameter "f" not found`,
     * because the emitted class described the form.
     *
     * Only media types carrying an INLINE object schema are numbered here. One pointing at a
     * component declares no new class (the component has its own) and one that is not an object
     * produces none either, so neither can collide.
     *
     * JSON keeps the plain name. That is deliberate and it is the whole reason this is not a renaming
     * release: the overwhelming majority of documents describe one JSON body per operation, those
     * names are already generated, imported and committed in consumers, and they do not move. A
     * document with no JSON media type at all gives the plain name to its FIRST inline schema, which
     * is likewise the name it has today.
     *
     * @param array<mixed> $content
     * @param array<mixed> $openApi
     * @return array<string, string>
     */
    private function mediaTypeNameSuffixes(array $content, array $openApi): array
    {
        $candidates = [];
        foreach ($content as $mediaType => $mediaTypeObject) {
            if (!is_string($mediaType)) {
                continue;
            }

            $mediaTypeObject = $this->resolveComponentRef($mediaTypeObject, 'mediaTypes', $openApi);
            if (!is_array($mediaTypeObject)) {
                continue;
            }

            $schema = $mediaTypeObject['schema'] ?? null;
            if (
                !is_array($schema)
                || array_key_exists('$ref', $schema)
                || ($schema['type'] ?? null) !== 'object'
            ) {
                continue;
            }

            $candidates[] = $mediaType;
        }

        if (count($candidates) < 2) {
            return $candidates === [] ? [] : [$candidates[0] => ''];
        }

        $primary = null;
        foreach ($candidates as $mediaType) {
            if (self::isJsonMediaTypeName($mediaType)) {
                $primary = $mediaType;
                break;
            }
        }
        $primary ??= $candidates[0];

        $suffixes = [];
        $taken = [];
        foreach ($candidates as $mediaType) {
            if ($mediaType === $primary) {
                $suffixes[$mediaType] = '';
                continue;
            }

            $suffix = $this->mediaTypeNameSuffix($mediaType);
            $candidate = $suffix;
            $counter = 2;
            while (array_key_exists($candidate, $taken)) {
                $candidate = $suffix . $counter;
                $counter++;
            }

            $taken[$candidate] = true;
            $suffixes[$mediaType] = $candidate;
        }

        return $suffixes;
    }

    /**
     * A readable class-name suffix for a media type: `application/xml` -> `Xml`.
     *
     * Derived from the SUBTYPE, because the type half is `application` almost everywhere and would
     * say nothing. The three shorthands are the media types whose literal subtype makes an unusable
     * identifier — `XWwwFormUrlencoded` for a form is noise, not information.
     */
    private function mediaTypeNameSuffix(string $mediaType): string
    {
        $type = strtolower(trim(explode(';', $mediaType)[0]));

        $shorthands = [
            'application/x-www-form-urlencoded' => 'Form',
            'multipart/form-data' => 'Multipart',
            'application/octet-stream' => 'Binary',
            '*/*' => 'Any',
        ];
        if (array_key_exists($type, $shorthands)) {
            return $shorthands[$type];
        }

        $slash = strpos($type, '/');
        $subtype = $slash === false ? $type : substr($type, $slash + 1);
        // A vendor tree says who owns the type, not what it is.
        $subtype = preg_replace('/^vnd\./', '', $subtype) ?? $subtype;

        $segments = preg_split('/[^a-z0-9]+/', $subtype);
        $name = '';
        foreach ($segments === false ? [] : $segments as $segment) {
            if ($segment !== '') {
                $name .= ucfirst($segment);
            }
        }

        return $name !== '' ? $name : 'Alt';
    }

    /**
     * @param array<mixed> $openApi
     * @return array<string, mixed>
     */
    public function extractInlineRequestSchemas(array $openApi): array
    {
        $paths = $this->collectPathItems($openApi);

        $inlineSchemas = [];
        $inlineOwners = [];
        $this->run->useRequestBodyComponents(components: $this->documents->extractSchemas($openApi));

        foreach ($paths as $path => $pathItem) {
            foreach ($pathItem as $method => $operation) {
                if (!is_string($method) || !self::isHttpMethod($method) || !is_array($operation)) {
                    continue;
                }

                $requestBody = $this->operationRequestBody($operation, $openApi);
                if ($requestBody === null) {
                    continue;
                }
                ['body' => $body, 'sourceFile' => $bodySourceFile, 'attributionOnly' => $attributionOnly] = $requestBody;

                $content = $body['content'] ?? [];
                if (!is_array($content)) {
                    continue;
                }

                $mediaTypeSuffixes = $attributionOnly ? [] : $this->mediaTypeNameSuffixes($content, $openApi);

                foreach ($content as $mediaType => $mediaTypeObject) {
                    $this->collectRequestBodyMediaType(
                        path: $path,
                        method: $method,
                        operation: $operation,
                        mediaType: $mediaType,
                        mediaTypeObject: $mediaTypeObject,
                        bodySourceFile: $bodySourceFile,
                        attributionOnly: $attributionOnly,
                        mediaTypeSuffixes: $mediaTypeSuffixes,
                        openApi: $openApi,
                        inlineSchemas: $inlineSchemas,
                        inlineOwners: $inlineOwners,
                    );
                }
            }
        }

        return $inlineSchemas;
    }

    /**
     * The request body an operation declares, null when it has none that resolves.
     *
     * A body reached through a `requestBodies` component spelled any other way than
     * `#/components/requestBodies/X` — by the document's own file name, or in another
     * file — generated nothing and recorded nothing, so a form it declares was refused
     * by the class a JSON body names. It is now resolved too, but only attributed: the
     * classes it may arrive as are generated from their own declarations.
     *
     * @param array<mixed> $operation
     * @param array<mixed> $openApi
     * @return array{body: array<mixed>, sourceFile: string|null, attributionOnly: bool}|null
     */
    private function operationRequestBody(array $operation, array $openApi): ?array
    {
        $requestBody = $this->resolveComponentRef($operation['requestBody'] ?? null, 'requestBodies', $openApi);
        $bodySourceFile = $this->run->rootSpecFile();
        $attributionOnly = false;
        if (!is_array($requestBody)) {
            $reached = $this->documents->resolveComponentAcrossFiles(
                node: $operation['requestBody'] ?? null,
                section: 'requestBodies',
                openApi: $openApi,
                sourceFile: $this->run->rootSpecFile(),
            );
            if ($reached === null) {
                return null;
            }
            [$requestBody, $bodySourceFile] = $reached;
            $attributionOnly = true;
        }

        return ['body' => $requestBody, 'sourceFile' => $bodySourceFile, 'attributionOnly' => $attributionOnly];
    }

    /**
     * One media type of an operation's request body: the class it declares in place, if any, and what
     * the body arrives as.
     *
     * @param array<mixed> $operation
     * @param array<string, string> $mediaTypeSuffixes
     * @param array<mixed> $openApi
     * @param array<string, mixed> $inlineSchemas
     * @param array<string, string> $inlineOwners map of already-assigned name => owner key
     */
    private function collectRequestBodyMediaType(
        string $path,
        string $method,
        array $operation,
        mixed $mediaType,
        mixed $mediaTypeObject,
        ?string $bodySourceFile,
        bool $attributionOnly,
        array $mediaTypeSuffixes,
        array $openApi,
        array &$inlineSchemas,
        array &$inlineOwners,
    ): void {
        $resolved = $this->resolveBodyMediaType(
            mediaTypeObject: $mediaTypeObject,
            bodySourceFile: $bodySourceFile,
            attributionOnly: $attributionOnly,
            openApi: $openApi,
        );
        if ($resolved === null) {
            return;
        }
        ['mediaType' => $mediaTypeObject, 'sourceFile' => $schemaSourceFile, 'attributionOnly' => $mediaTypeAttributionOnly] = $resolved;

        $schema = self::bodySchemaOf($mediaTypeObject, $mediaType);
        if (!is_array($schema)) {
            return;
        }

        if ($mediaTypeAttributionOnly) {
            $this->attributeReachedRequestBody(
                schema: $schema,
                mediaType: $mediaType,
                sourceFile: $schemaSourceFile,
                operation: strtoupper($method) . ' ' . $path,
            );

            return;
        }

        // A body that points at a named component declares no NEW class — the component
        // already has one — but it is still a request payload, and that is what decides
        // whether the class gets a FormRequest. A LOCAL pointer here; one into another file
        // names a class whose place is known only later (`attributeReferencedRequestBodies()`).
        $bodyRef = $schema['$ref'] ?? null;
        if (is_string($bodyRef)) {
            $referencedSchema = SchemaNames::externalPointerSchemaName($bodyRef);
            if ($referencedSchema !== null) {
                $this->run->markRequestPayload(className: SchemaNames::schemaClassName($referencedSchema));
            }
        }

        // The class such a body arrives as is not the name it spells: an alias component
        // is redirected to what it names, a single-reference `allOf` gets no class at
        // all. Recording its media type under the spelled name put a form type on a class
        // nobody generates and left the real one marked JSON-only — so it waits until
        // the aliases are known.
        // An inline union of references is the exception: it names no class, yet it is the
        // class the body arrives as — an interface of its members, as the same union written
        // as a component is. Left out, nothing was generated for the operation at all, and
        // no mode had an entry point for the body. Its media type still goes to the members,
        // which are what a payload is built as.
        $isInlineUnion = !is_string($bodyRef) && $this->isInlineUnionOfReferences($schema);
        if (!$isInlineUnion && (is_string($bodyRef) || ($schema['type'] ?? null) !== 'object')) {
            $this->run->recordValueRequestBody(body: ['operation' => strtoupper($method) . ' ' . $path, 'schema' => $schema]);
        }
        if (is_string($bodyRef) || ($schema['type'] ?? null) !== 'object') {
            if (!is_string($bodyRef) && !$isInlineUnion) {
                $this->registerInlineListItems(
                    schema: $schema,
                    path: $path,
                    method: $method,
                    mediaType: $mediaType,
                    operation: $operation,
                    inlineSchemas: $inlineSchemas,
                    inlineOwners: $inlineOwners,
                );
            }
            if (is_string($mediaType) && $mediaType !== '') {
                $this->run->recordReferencedRequestBody(
                    body: [
                        'schema' => $schema,
                        'mediaType' => $mediaType,
                        'sourceFile' => $this->run->rootSpecFile(),
                        'operation' => strtoupper($method) . ' ' . $path,
                        'document' => $this->run->rootSpecFile(),
                        'namesPayload' => true,
                    ],
                );
            }
            if (!$isInlineUnion) {
                return;
            }
        }

        $schema = $this->applyEncodingToBodySchema($schema, $mediaTypeObject['encoding'] ?? null);
        $schema = $this->markSchemaDeprecatedByOperation($schema, $operation);

        $ownerKey = strtoupper($method) . ' ' . $path;
        $schemaName = $this->uniqueEndpointSchemaName(
            path: $this->pathItemNamingKey($path),
            tail: ucfirst(strtolower($method)) . 'Request'
                . (is_string($mediaType) ? ($mediaTypeSuffixes[$mediaType] ?? '') : ''),
            ownerKey: $ownerKey,
            owners: $inlineOwners,
        );
        $inlineSchemas[$schemaName] = $schema;
        $inlineOwners[$schemaName] = $ownerKey;
        $this->run->recordEndpoint(className: SchemaNames::schemaClassName($schemaName), endpoint: $ownerKey);
        $this->run->markRequestPayload(className: SchemaNames::schemaClassName($schemaName));
        if (!$isInlineUnion) {
            $this->recordRequestBodyMediaType(className: SchemaNames::schemaClassName($schemaName), mediaType: $mediaType);
        }
    }

    /**
     * The Media Type Object behind an entry of a body's `content`, null when it resolves to none.
     *
     * @param array<mixed> $openApi
     * @return array{mediaType: array<mixed>, sourceFile: string|null, attributionOnly: bool}|null
     */
    private function resolveBodyMediaType(mixed $mediaTypeObject, ?string $bodySourceFile, bool $attributionOnly, array $openApi): ?array
    {
        $schemaSourceFile = $bodySourceFile;
        $mediaTypeAttributionOnly = false;
        $resolvedMediaType = $attributionOnly ? null : $this->resolveComponentRef($mediaTypeObject, 'mediaTypes', $openApi);
        if (!is_array($resolvedMediaType)) {
            $reached = $this->documents->resolveComponentAcrossFiles(
                node: $mediaTypeObject,
                section: 'mediaTypes',
                openApi: $openApi,
                sourceFile: $bodySourceFile,
            );
            if ($reached === null) {
                return null;
            }
            [$resolvedMediaType, $schemaSourceFile] = $reached;
            // Reached only here: by a body of another spelling, or by a `mediaTypes`
            // reference of one — either way, the walk below never saw it.
            $mediaTypeAttributionOnly = true;
        }

        return ['mediaType' => $resolvedMediaType, 'sourceFile' => $schemaSourceFile, 'attributionOnly' => $mediaTypeAttributionOnly];
    }

    /**
     * A body the walk reached only by a reference of another spelling: attributed, never generated.
     *
     * @param array<array-key, mixed> $schema
     */
    private function attributeReachedRequestBody(array $schema, mixed $mediaType, ?string $sourceFile, string $operation): void
    {
        // An inline object here would be a class of its own that this walk never
        // generated, so nothing arrives as it; everything else names classes.
        if (
            (is_string($schema['$ref'] ?? null) || ($schema['type'] ?? null) !== 'object')
            && is_string($mediaType)
            && $mediaType !== ''
        ) {
            $this->run->recordReferencedRequestBody(
                body: [
                    'schema' => $schema,
                    'mediaType' => $mediaType,
                    'sourceFile' => $sourceFile,
                    'operation' => $operation,
                    'document' => $this->run->rootSpecFile(),
                    'namesPayload' => false,
                ],
            );
        }
    }

    /**
     * A list of objects written in place — `items: {type: object, …}`, or the
     * `itemSchema` of a line-delimited body — names no class, and was given none:
     * nothing could read such a body item by item. Its items get one now, named
     * after the operation, the way an inline object body is.
     *
     * @param array<array-key, mixed> $schema
     * @param array<mixed> $operation
     * @param array<string, mixed> $inlineSchemas
     * @param array<string, string> $inlineOwners map of already-assigned name => owner key
     */
    private function registerInlineListItems(
        array $schema,
        string $path,
        string $method,
        mixed $mediaType,
        array $operation,
        array &$inlineSchemas,
        array &$inlineOwners,
    ): void {
        $items = ($schema['type'] ?? null) === 'array' ? ($schema['items'] ?? null) : null;
        if (is_array($items) && !array_key_exists('$ref', $items) && ($items['type'] ?? null) === 'object') {
            $ownerKey = strtoupper($method) . ' ' . $path;
            $itemName = $this->uniqueEndpointSchemaName(
                path: $this->pathItemNamingKey($path),
                tail: ucfirst(strtolower($method)) . 'Request'
                    . self::itemClassTail($mediaType),
                ownerKey: $ownerKey,
                owners: $inlineOwners,
            );
            if (array_key_exists($itemName, $inlineSchemas) && is_string($mediaType)) {
                $itemName .= $this->mediaTypeNameSuffix($mediaType);
            }
            $inlineSchemas[$itemName] = $this->markSchemaDeprecatedByOperation($items, $operation);
            $inlineOwners[$itemName] = $ownerKey;
            $this->run->recordEndpoint(className: SchemaNames::schemaClassName($itemName), endpoint: $ownerKey);
        }
    }

    /**
     * The schema a request body's media type is read by. A stream of JSON values — JSON lines
     * (`application/x-ndjson`, `application/jsonl`) or a JSON text sequence (`application/json-seq`) —
     * describes ONE value with OpenAPI 3.2's `itemSchema`; the body as a whole is then a list of such
     * values, and is generated as one: the same `{type: array, items: …}` a JSON list body is. A
     * `schema` beside it, or one alone, wins.
     *
     * @param array<array-key, mixed> $mediaTypeObject
     * @return array<array-key, mixed>|null
     */
    public static function bodySchemaOf(array $mediaTypeObject, mixed $mediaType): ?array
    {
        $schema = $mediaTypeObject['schema'] ?? null;
        if (is_array($schema)) {
            return $schema;
        }
        $itemSchema = $mediaTypeObject['itemSchema'] ?? null;
        if (is_array($itemSchema) && is_string($mediaType) && MediaTypeNames::isJsonStream($mediaType)) {
            return ['type' => 'array', 'items' => $itemSchema];
        }

        return null;
    }

    /**
     * The end of the class name an item written in place gets: `Line` for JSON lines, `Record` for a
     * JSON text sequence, `Item` for a JSON list.
     */
    private static function itemClassTail(mixed $mediaType): string
    {
        if (!is_string($mediaType)) {
            return 'Item';
        }

        return match (true) {
            MediaTypeNames::isJsonLines($mediaType) => 'Line',
            MediaTypeNames::isJsonSequence($mediaType) => 'Record',
            default => 'Item',
        };
    }

    public function recordRequestBodyMediaType(string $className, mixed $mediaType): void
    {
        if (!is_string($mediaType) || $mediaType === '') {
            return;
        }

        $known = $this->run->requestBodyMediaTypes()[$className] ?? [];
        if (!in_array($mediaType, $known, true)) {
            $known[] = $mediaType;
        }
        $this->run->recordRequestBodyMediaTypes(className: $className, mediaTypes: $known);
    }

    /**
     * Folds an Encoding Object into the body schema's properties.
     *
     * A part declared `contentType: application/json` arrives as a JSON string, so it is marked
     * with the same `json` serialization sentinel a `content:` parameter uses — the deserializer
     * decodes it before casting. `style`/`explode` on a form-urlencoded part describe how an array
     * or object part is flattened into the field, i.e. exactly what the parameter style machinery
     * already resolves. Per-part `headers` are transport metadata and carry no payload shape.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function applyEncodingToBodySchema(array $schema, mixed $encoding): array
    {
        if (!is_array($encoding) || $encoding === [] || !is_array($schema['properties'] ?? null)) {
            return $schema;
        }

        foreach ($encoding as $propertyName => $partEncoding) {
            if (!is_string($propertyName) || !is_array($partEncoding)) {
                continue;
            }
            if (!array_key_exists($propertyName, $schema['properties']) || !is_array($schema['properties'][$propertyName])) {
                continue;
            }

            $contentType = $partEncoding['contentType'] ?? null;
            if (is_string($contentType) && self::isJsonMediaTypeName($contentType)) {
                $schema['properties'][$propertyName]['x-parameter-style'] = 'json';
                $schema['properties'][$propertyName]['x-parameter-explode'] = false;
                continue;
            }

            $style = $partEncoding['style'] ?? null;
            if (!is_string($style) || $style === '') {
                continue;
            }

            $schema['properties'][$propertyName]['x-parameter-style'] = $style;
            $schema['properties'][$propertyName]['x-parameter-explode'] = is_bool($partEncoding['explode'] ?? null)
                ? $partEncoding['explode']
                : $style === 'form';
        }

        return $schema;
    }

    /**
     * An inline `oneOf` / `anyOf` of two or more references with no discriminator, beside nothing but
     * annotations: the shape a component union of classes has, written in the body instead.
     *
     * @param array<array-key, mixed> $schema
     */
    private function isInlineUnionOfReferences(array $schema): bool
    {
        $keywords = array_values(array_intersect(array_keys($schema), ['oneOf', 'anyOf']));
        if (count($keywords) !== 1) {
            return false;
        }
        $branches = $schema[$keywords[0]];
        if (!is_array($branches) || !array_is_list($branches) || count($branches) < 2) {
            return false;
        }
        foreach ($branches as $branch) {
            if (!SchemaBranches::isAnnotatedReference($this->schemaClassifier, $branch)) {
                return false;
            }
        }
        foreach (array_keys($schema) as $keyword) {
            if (
                $keyword !== $keywords[0]
                && !in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                && !in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                && !str_starts_with((string)$keyword, 'x-')
            ) {
                return false;
            }
        }

        return true;
    }
}
