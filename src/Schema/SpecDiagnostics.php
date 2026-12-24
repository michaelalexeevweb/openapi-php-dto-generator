<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use stdClass;

/**
 * What a document says that the generator cannot read as written, found on the document AS WRITTEN so
 * every message names a JSON pointer its author can find (`<file>#/components/schemas/Widget/default`).
 *
 * Two kinds:
 *
 * - an ERROR is a value of the wrong type (`maximum: "large"`, `default: "abc"` on an integer, an
 *   `enum` member of another type, a `pattern` no regex engine compiles) or a schema that contradicts
 *   itself (`minimum` above `maximum`, a `default` its own keywords refuse, an empty `enum`, …).
 *   Generation stops: no value is coerced into another type, and a contradiction has no reading;
 * - a WARNING is a spelling the generator reads, ignores or converts while the document is still
 *   usable: a number written as a string (`minimum: "5"` — the ONE conversion), a keyword of the other
 *   OpenAPI version, a format nothing checks, a parameter or a body no mode reads — and an `example` or
 *   `examples` member the schema contradicts: it is only documentation (a docblock quotes it as
 *   written), so it changes no behaviour, unlike a `default` or a `const` — and a loose spelling 5.3
 *   generated whose reading is plain: a blank (`null`) keyword read as absent, `description: 404` as the
 *   string, `readOnly: 'true'` as the boolean, YAML's `type: null` as `"null"` ({@see inspect()}, applied
 *   by {@see repaired()}).
 *
 * Pure: a document in, findings out, in document order and each once.
 *
 * @internal
 */
final class SpecDiagnostics
{
    public const string ERROR = 'error';

    public const string WARNING = 'warning';

    /** Data values that only document: one that contradicts its schema is a warning, not an error. */
    private const array DOCUMENTATION_VALUES = ['example', 'examples'];

    /** The fixed fields of the OpenAPI Object: a pointer into one names no schema unless it passes a `schema`. */
    private const array OPENAPI_FIELDS = ['openapi', 'info', 'jsonSchemaDialect', 'servers', 'paths', 'webhooks', 'components', 'security', 'tags', 'externalDocs', '$self'];

    /** Count keywords: a non-negative whole number each. */
    private const array COUNT_KEYWORDS = [
        'minLength', 'maxLength', 'minItems', 'maxItems', 'minProperties', 'maxProperties', 'minContains', 'maxContains',
    ];

    /** The pairs no value satisfies once the lower limit exceeds the upper one. */
    private const array COUNT_RANGES = [
        'minLength' => 'maxLength',
        'minItems' => 'maxItems',
        'minProperties' => 'maxProperties',
        'minContains' => 'maxContains',
    ];

    /** The JSON types a `type` can name. */
    private const array JSON_TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'];

    /** The keywords a value is judged by ({@see valueErrors()}): one schema's own, none of its subschemas. */
    private const array LEAF_KEYWORDS = [
        'type', 'enum', 'const', 'format', 'pattern', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum',
        'multipleOf', 'minLength', 'maxLength', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties',
    ];

    /** Keywords 3.0 does not define; a 3.0 document using one is read as 3.1 reads it. */
    private const array KEYWORDS_31 = ['const', 'prefixItems', 'if', 'then', 'else', '$defs', 'examples', 'unevaluatedProperties', 'unevaluatedItems'];

    /** What may stand beside a 3.0 `$ref` without asserting anything (or is honoured there, `nullable`). */
    private const array REFERENCE_ANNOTATIONS = [
        '$ref', 'description', 'title', 'deprecated', 'default', 'example', 'examples', '$comment', 'externalDocs',
        'readOnly', 'writeOnly', 'xml', 'nullable', 'discriminator', 'summary',
    ];

    /** The formats some mode checks or types by; any other is checked nowhere. */
    private const array KNOWN_FORMATS = [
        'date', 'date-time', 'datetime', 'time', 'duration', 'email', 'idn-email', 'hostname', 'idn-hostname', 'ipv4',
        'ipv6', 'uri', 'url', 'uri-reference', 'iri', 'iri-reference', 'uri-template', 'uuid', 'json-pointer',
        'relative-json-pointer', 'regex', 'byte', 'binary', 'password', 'int32', 'int64', 'uint32', 'uint64', 'float',
        'double',
    ];

    /** Single subschemas. */
    private const array SUBSCHEMA_KEYWORDS = [
        'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'additionalItems', 'not', 'if', 'then',
        'else', 'contains', 'propertyNames', 'contentSchema',
    ];

    /** Maps of named subschemas. */
    private const array SUBSCHEMA_MAPS = ['properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions'];

    /** Lists of subschemas. */
    private const array SUBSCHEMA_LISTS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /** The sections of the Components Object that hold no schemas (a `schema` below them may). */
    private const array COMPONENT_SECTIONS = [
        'responses', 'parameters', 'examples', 'requestBodies', 'headers', 'securitySchemes', 'links', 'callbacks', 'pathItems', 'mediaTypes',
    ];

    private const array OPERATIONS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace', 'query'];

    private const array PARAMETER_LOCATIONS = ['path', 'query', 'querystring', 'header', 'cookie'];

    /** @var array<string, array{severity: string, message: string}> */
    private array $findings = [];

    /**
     * The readings of the loose spellings warned about ({@see repaired()}): a pointer into the document as
     * written, and the value read there instead — or none, the keyword read as absent.
     *
     * @var array<string, array{pointer: string, remove: bool, value: mixed}>
     */
    private array $repairs = [];

    private bool $openApi30 = false;

    private bool $openApi31 = false;

    private ?DtoValidator $validator = null;

    /** @var array<array-key, mixed> The document's `components.schemas`, to read a union's `$ref` branches. */
    private array $componentSchemas = [];

    /** @var array<array-key, mixed> The document as written, to resolve a local `$ref` against. */
    private array $root = [];

    /** Whether the document is an OpenAPI document rather than a bare schema or a file of `$defs`. */
    private bool $isOpenApiDocument = false;

    private function __construct(
        private readonly string $file,
        private readonly bool $allowBacktrackingPatterns,
    ) {
    }

    /**
     * The findings for one document, in document order, each once. `$file` prefixes every pointer
     * (`''` for a document handed over as an array); a document without its own `openapi` field is read
     * as `$assumedVersion` says (the root document's, for a referenced file). A `pattern` that backtracks
     * catastrophically is an error unless `$allowBacktrackingPatterns` (`--allow-backtracking-patterns`).
     *
     * @param array<array-key, mixed> $document
     * @return list<array{severity: string, message: string}>
     */
    public static function of(array $document, string $file = '', ?string $assumedVersion = null, bool $allowBacktrackingPatterns = false): array
    {
        return self::inspect(document: $document, file: $file, assumedVersion: $assumedVersion, allowBacktrackingPatterns: $allowBacktrackingPatterns)['findings'];
    }

    /**
     * {@see of()}, plus how to read the loose spellings it warned about — a blank (`null`) annotation or
     * shaping keyword read as absent, `description: 404` as the string, `readOnly: 'true'` as the boolean,
     * YAML's unquoted `type: null` as `"null"`, … — for {@see repaired()} to apply.
     *
     * @param array<array-key, mixed> $document
     * @return array{findings: list<array{severity: string, message: string}>, repairs: list<array{pointer: string, remove: bool, value: mixed}>}
     */
    public static function inspect(array $document, string $file = '', ?string $assumedVersion = null, bool $allowBacktrackingPatterns = false): array
    {
        $diagnostics = new self(file: $file, allowBacktrackingPatterns: $allowBacktrackingPatterns);
        $version = $document['openapi'] ?? null;
        $version = is_string($version) ? $version : ($assumedVersion ?? '');
        $diagnostics->openApi30 = str_starts_with($version, '3.0');
        $diagnostics->openApi31 = str_starts_with($version, '3.1') || str_starts_with($version, '3.2');
        $diagnostics->document(document: $document);

        return ['findings' => array_values($diagnostics->findings), 'repairs' => array_values($diagnostics->repairs)];
    }

    /**
     * The document with the readings of {@see inspect()} applied, so nothing after the diagnostics meets a
     * spelling it was warned about.
     *
     * @param array<array-key, mixed> $document
     * @param list<array{pointer: string, remove: bool, value: mixed}> $repairs
     * @return array<array-key, mixed>
     */
    public static function repaired(array $document, array $repairs): array
    {
        foreach ($repairs as $repair) {
            $segments = array_map(
                static fn(string $segment): string => strtr($segment, ['~1' => '/', '~0' => '~']),
                array_slice(explode('/', $repair['pointer']), 1),
            );
            $document = self::withRepair(node: $document, segments: $segments, remove: $repair['remove'], value: $repair['value']);
        }

        return $document;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<string> $segments
     * @return array<array-key, mixed>
     */
    private static function withRepair(array $node, array $segments, bool $remove, mixed $value): array
    {
        $key = $segments[0] ?? null;
        if ($key === null || !array_key_exists($key, $node)) {
            return $node;
        }
        $rest = array_slice($segments, 1);
        if ($rest !== []) {
            $child = $node[$key];
            if (is_array($child)) {
                $node[$key] = self::withRepair(node: $child, segments: $rest, remove: $remove, value: $value);
            }

            return $node;
        }
        if (!$remove) {
            $node[$key] = $value;

            return $node;
        }
        $kept = [];
        foreach ($node as $name => $member) {
            if ((string)$name !== $key) {
                $kept[$name] = $member;
            }
        }

        return $kept;
    }

    /**
     * @param array<array-key, mixed> $document
     */
    private function document(array $document): void
    {
        $isOpenApi = array_key_exists('openapi', $document) || array_key_exists('paths', $document)
            || array_key_exists('components', $document) || array_key_exists('webhooks', $document);
        $this->root = $document;
        $this->isOpenApiDocument = $isOpenApi;
        if (!$isOpenApi) {
            // A referenced file may be a bare schema, or a JSON Schema document of `$defs`.
            $this->schema(node: $document, pointer: '#');

            return;
        }
        foreach ($this->entries($document['paths'] ?? null) as $path => $item) {
            $this->pathItem(node: $item, pointer: '#/paths/' . self::escaped($path));
        }
        foreach ($this->entries($document['webhooks'] ?? null) as $name => $item) {
            $this->pathItem(node: $item, pointer: '#/webhooks/' . self::escaped($name));
        }
        $components = is_array($document['components'] ?? null) ? $document['components'] : [];
        $this->componentSchemas = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
        $sections = [
            'schemas' => $this->schema(...),
            'parameters' => $this->parameter(...),
            'requestBodies' => $this->requestBody(...),
            'responses' => $this->response(...),
            'headers' => $this->header(...),
            'pathItems' => $this->pathItem(...),
            'callbacks' => $this->callback(...),
        ];
        foreach ($sections as $section => $visit) {
            foreach ($this->entries($components[$section] ?? null) as $name => $node) {
                $visit($node, '#/components/' . $section . '/' . self::escaped($name));
            }
        }
        foreach (['$defs', 'definitions'] as $keyword) {
            foreach ($this->entries($document[$keyword] ?? null) as $name => $node) {
                $this->schema(node: $node, pointer: '#/' . $keyword . '/' . self::escaped($name));
            }
        }
    }

    private function pathItem(mixed $node, string $pointer): void
    {
        // A Path Item reference is resolved, and its pointer judged, with the messages of path items; only
        // one that is no string at all is judged here — `$ref: 123` dropped the path without a word.
        if (is_array($node) && array_key_exists('$ref', $node) && (!is_string($node['$ref']) || trim($node['$ref']) === '')) {
            $this->error(sprintf('"$ref" at %s is %s; it must be a non-empty reference string.', $this->at($pointer . '/$ref'), self::shown($node['$ref'])));

            return;
        }
        if (!is_array($node) || array_key_exists('$ref', $node)) {
            return;
        }
        $this->parameters(node: $node['parameters'] ?? null, pointer: $pointer . '/parameters');
        foreach (self::OPERATIONS as $method) {
            $operation = $node[$method] ?? null;
            if (!is_array($operation)) {
                continue;
            }
            $at = $pointer . '/' . $method;
            $this->parameters(node: $operation['parameters'] ?? null, pointer: $at . '/parameters');
            $this->requestBody(node: $operation['requestBody'] ?? null, pointer: $at . '/requestBody');
            foreach ($this->entries($operation['responses'] ?? null) as $status => $response) {
                $this->response(node: $response, pointer: $at . '/responses/' . self::escaped($status));
            }
            foreach ($this->entries($operation['callbacks'] ?? null) as $name => $callback) {
                $this->callback(node: $callback, pointer: $at . '/callbacks/' . self::escaped($name));
            }
        }
    }

    private function callback(mixed $node, string $pointer): void
    {
        if (!is_array($node) || array_key_exists('$ref', $node)) {
            return;
        }
        foreach ($node as $expression => $item) {
            $this->pathItem(node: $item, pointer: $pointer . '/' . self::escaped($expression));
        }
    }

    private function parameters(mixed $node, string $pointer): void
    {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $index => $parameter) {
            $this->parameter(node: $parameter, pointer: $pointer . '/' . $index);
        }
    }

    private function parameter(mixed $node, string $pointer): void
    {
        if (!is_array($node) || $this->isReferenceObject(node: $node, pointer: $pointer)) {
            return;
        }
        $name = is_scalar($node['name'] ?? null) ? (string)$node['name'] : '';
        $in = $node['in'] ?? null;
        if (!in_array($in, self::PARAMETER_LOCATIONS, true)) {
            $this->warn(sprintf(
                '"in" at %s is %s, which is no OpenAPI 3 parameter location (%s); parameter "%s" is skipped.',
                $this->at($pointer . '/in'),
                self::shown($in),
                implode(', ', self::PARAMETER_LOCATIONS),
                $name,
            ));
        }
        $schema = $node['schema'] ?? null;
        $content = $node['content'] ?? null;
        if (!is_array($schema) && !is_array($content)) {
            $this->warn(sprintf('Parameter "%s" at %s has neither "schema" nor "content"; it is skipped.', $name, $this->at($pointer)));
        }
        if (is_array($schema)) {
            $this->schema(node: $schema, pointer: $pointer . '/schema');
            // A parameter's `example` documents its schema's value; the generator carries it over.
            if (array_key_exists('example', $node) && !array_key_exists('$ref', $schema)) {
                $this->value(keyword: 'example', value: $node['example'], schema: $schema, pointer: $pointer . '/example');
            }
        }
        foreach ($this->entries($content) as $mediaType => $media) {
            $this->mediaType(node: $media, pointer: $pointer . '/content/' . self::escaped($mediaType));
        }
    }

    private function requestBody(mixed $node, string $pointer): void
    {
        if (!is_array($node) || $this->isReferenceObject(node: $node, pointer: $pointer)) {
            return;
        }
        $content = $this->entries($node['content'] ?? null);
        $read = false;
        foreach ($content as $mediaType => $media) {
            $normalized = strtolower(trim(explode(';', (string)$mediaType)[0]));
            if (
                $normalized === 'application/json' || str_ends_with($normalized, '+json') || str_contains($normalized, '*')
                || in_array($normalized, ['application/x-www-form-urlencoded', 'multipart/form-data'], true)
                // A stream of JSON values, each described by `itemSchema`: read one value at a time.
                || (MediaTypeNames::isJsonStream((string)$mediaType) && is_array($media) && is_array($media['itemSchema'] ?? null))
            ) {
                $read = true;
            }
        }
        if ($content !== [] && !$read && !self::allPlainText($content)) {
            $this->warn(sprintf(
                'Request body at %s has only %s; the generated code reads JSON and form bodies, so this body stays empty.',
                $this->at($pointer . '/content'),
                implode(', ', array_map(strval(...), array_keys($content))),
            ));
        }
        foreach ($content as $mediaType => $media) {
            $this->mediaType(node: $media, pointer: $pointer . '/content/' . self::escaped($mediaType));
        }
    }

    /**
     * Whether every media type of a body describes plain text: a `type: string` schema (binary
     * included) or none. Such a body is read whole by the application — there is nothing a DTO would
     * hold, so nothing is lost by not reading it.
     *
     * @param array<array-key, mixed> $content
     */
    private static function allPlainText(array $content): bool
    {
        foreach ($content as $media) {
            $schema = is_array($media) ? ($media['schema'] ?? null) : null;
            if ($schema === null) {
                continue;
            }
            if (!is_array($schema) || ($schema['type'] ?? null) !== 'string' || array_key_exists('$ref', $schema)) {
                return false;
            }
        }

        return true;
    }

    private function response(mixed $node, string $pointer): void
    {
        if (!is_array($node) || $this->isReferenceObject(node: $node, pointer: $pointer)) {
            return;
        }
        foreach ($this->entries($node['headers'] ?? null) as $name => $header) {
            $this->header(node: $header, pointer: $pointer . '/headers/' . self::escaped($name));
        }
        foreach ($this->entries($node['content'] ?? null) as $mediaType => $media) {
            $this->mediaType(node: $media, pointer: $pointer . '/content/' . self::escaped($mediaType));
        }
    }

    private function header(mixed $node, string $pointer): void
    {
        if (!is_array($node) || $this->isReferenceObject(node: $node, pointer: $pointer)) {
            return;
        }
        if (is_array($node['schema'] ?? null)) {
            $this->schema(node: $node['schema'], pointer: $pointer . '/schema');
        }
        foreach ($this->entries($node['content'] ?? null) as $mediaType => $media) {
            $this->mediaType(node: $media, pointer: $pointer . '/content/' . self::escaped($mediaType));
        }
    }

    private function mediaType(mixed $node, string $pointer): void
    {
        if (!is_array($node) || $this->isReferenceObject(node: $node, pointer: $pointer)) {
            return;
        }
        if (is_array($node['schema'] ?? null)) {
            $this->schema(node: $node['schema'], pointer: $pointer . '/schema');
        }
        foreach ($this->entries($node['encoding'] ?? null) as $part => $encoding) {
            foreach ($this->entries(is_array($encoding) ? $encoding['headers'] ?? null : null) as $name => $header) {
                $this->header(node: $header, pointer: $pointer . '/encoding/' . self::escaped($part) . '/headers/' . self::escaped($name));
            }
        }
    }

    private function schema(mixed $node, string $pointer): void
    {
        if (!is_array($node)) {
            return;
        }
        $errorsBefore = $this->errorCount();
        $this->versionKeywords(schema: $node, pointer: $pointer);
        $this->numberKeywords(schema: $node, pointer: $pointer);
        $this->keywordKinds(schema: $node, pointer: $pointer);
        $this->structureKinds(schema: $node, pointer: $pointer);
        $this->enumMembers(schema: $node, pointer: $pointer);
        $this->confusablePropertyNames(schema: $node, pointer: $pointer);
        $this->indistinguishableObjectBranches(schema: $node, pointer: $pointer);
        // A value is judged by the keywords only when they are themselves sound, or the message would
        // be about them; its type is judged always.
        $soundKeywords = $this->errorCount() === $errorsBefore;
        foreach (['default', 'const', 'example'] as $keyword) {
            if (array_key_exists($keyword, $node)) {
                $this->value(keyword: $keyword, value: $node[$keyword], schema: $node, pointer: $pointer . '/' . $keyword, judgeKeywords: $soundKeywords);
            }
        }
        $examples = $node['examples'] ?? null;
        if (is_array($examples) && array_is_list($examples)) {
            foreach ($examples as $index => $example) {
                $this->value(keyword: 'examples', value: $example, schema: $node, pointer: $pointer . '/examples/' . $index, judgeKeywords: $soundKeywords);
            }
        }

        foreach (self::SUBSCHEMA_KEYWORDS as $keyword) {
            $this->schema(node: $node[$keyword] ?? null, pointer: $pointer . '/' . $keyword);
        }
        $items = $node['items'] ?? null;
        if (is_array($items) && !($items !== [] && array_is_list($items))) {
            $this->schema(node: $items, pointer: $pointer . '/items');
        }
        foreach (self::SUBSCHEMA_MAPS as $keyword) {
            foreach ($this->entries($node[$keyword] ?? null) as $name => $subschema) {
                $this->schema(node: $subschema, pointer: $pointer . '/' . $keyword . '/' . self::escaped($name));
            }
        }
        foreach (self::SUBSCHEMA_LISTS as $keyword) {
            $members = $node[$keyword] ?? null;
            if (is_array($members) && array_is_list($members)) {
                foreach ($members as $index => $member) {
                    $this->schema(node: $member, pointer: $pointer . '/' . $keyword . '/' . $index);
                }
            }
        }
    }

    /**
     * A union of object branches that no field tells apart: none lists `required` and the union has no
     * `discriminator`, so a value several branches accept is built as one of them by the keys it carries
     * — possibly a branch whose own constraints the value breaks (`anyOf: [{a: string, maxLength: 3},
     * {b: integer}]` takes `{"a": "12345"}` through the second branch). The value is judged by the whole
     * union either way; what is ambiguous is the class it becomes.
     *
     * @param array<array-key, mixed> $schema
     */
    private function indistinguishableObjectBranches(array $schema, string $pointer): void
    {
        if (array_key_exists('discriminator', $schema)) {
            return;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (!is_array($members) || !array_is_list($members)) {
                continue;
            }
            $loose = [];
            foreach ($members as $index => $member) {
                $branch = $this->componentBehind($member);
                if ($branch === null || !is_array($branch['properties'] ?? null) || $branch['properties'] === []) {
                    continue;
                }
                $required = $branch['required'] ?? null;
                if (is_array($required) && $required !== [] || array_key_exists('allOf', $branch)) {
                    continue;
                }
                $loose[] = is_array($member) && is_string($member['$ref'] ?? null) ? basename($member['$ref']) : (string)$index;
            }
            if (count($loose) >= 2) {
                $this->warn(sprintf(
                    '"%s" at %s has object branches no field tells apart (%s): none lists "required" and there is no "discriminator", so a value several branches accept may be built as a branch whose own constraints it breaks. Give each branch "required" fields of its own, or a "discriminator".',
                    $keyword,
                    $this->at($pointer),
                    implode(', ', $loose),
                ));
            }
        }
    }

    /**
     * The schema a union branch stands for: itself, or the component its `$ref` names, followed a few steps.
     *
     * @return array<array-key, mixed>|null
     */
    private function componentBehind(mixed $member): ?array
    {
        for ($step = 0; $step < 8 && is_array($member); $step++) {
            $ref = $member['$ref'] ?? null;
            if (!is_string($ref)) {
                return $member;
            }
            if (!str_starts_with($ref, '#/components/schemas/')) {
                return null;
            }
            $member = $this->componentSchemas[substr($ref, strlen('#/components/schemas/'))] ?? null;
        }

        return null;
    }

    /**
     * What one OpenAPI version defines and the document's other does not; each kind once per document.
     *
     * @param array<array-key, mixed> $schema
     */
    private function versionKeywords(array $schema, string $pointer): void
    {
        $type = $schema['type'] ?? null;
        if ($this->openApi30) {
            foreach (self::KEYWORDS_31 as $keyword) {
                if (array_key_exists($keyword, $schema)) {
                    $this->warnOncePerDocument(
                        key: 'keyword31:' . $keyword,
                        warning: sprintf('"%s" at %s is an OpenAPI 3.1 keyword in a 3.0 document; it is read as 3.1 reads it.', $keyword, $this->at($pointer . '/' . $keyword)),
                    );
                }
            }
            if (is_array($type) || $type === 'null') {
                $this->warnOncePerDocument(
                    key: is_array($type) ? 'typeList' : 'typeNull',
                    warning: sprintf(
                        '"type" at %s is %s, an OpenAPI 3.1 spelling in a 3.0 document; it is read as 3.1 reads it.',
                        $this->at($pointer . '/type'),
                        self::shown($type),
                    ),
                );
            }
            if (array_key_exists('$ref', $schema)) {
                $asserting = [];
                foreach (array_keys($schema) as $keyword) {
                    if (!in_array($keyword, self::REFERENCE_ANNOTATIONS, true) && !str_starts_with((string)$keyword, 'x-')) {
                        $asserting[] = (string)$keyword;
                    }
                }
                if ($asserting !== []) {
                    $this->warn(sprintf(
                        '"$ref" at %s has %s beside it; OpenAPI 3.0 ignores what stands beside a $ref, the generator applies it.',
                        $this->at($pointer . '/$ref'),
                        implode(', ', array_map(static fn(string $keyword): string => '"' . $keyword . '"', $asserting)),
                    ));
                }
            }
            // What else says how the items look — a tuple, the evaluated rest, a composition — is no omission.
            $itemsSaidOtherwise = array_intersect_key($schema, array_flip(['items', 'prefixItems', 'unevaluatedItems', 'allOf', 'anyOf', 'oneOf'])) !== [];
            if ($type === 'array' && !$itemsSaidOtherwise) {
                $this->warn(sprintf('"type" at %s is "array" without "items", which OpenAPI 3.0 requires; any item is accepted.', $this->at($pointer . '/type')));
            }
        }
        if ($this->openApi31 && array_key_exists('nullable', $schema)) {
            $this->warnOncePerDocument(
                key: 'nullable31',
                warning: sprintf('"nullable" at %s is no OpenAPI 3.1 keyword; write "type": [..., "null"].', $this->at($pointer . '/nullable')),
            );
        }
        foreach (['exclusiveMinimum' => 'minimum', 'exclusiveMaximum' => 'maximum'] as $exclusive => $bound) {
            if (!is_bool($schema[$exclusive] ?? null)) {
                continue;
            }
            if ($this->openApi31) {
                $this->warnOncePerDocument(
                    key: 'flag31:' . $exclusive,
                    warning: sprintf(
                        '"%s" at %s is a boolean, the OpenAPI 3.0 spelling, in a 3.1 document; it is read as 3.0 reads it.',
                        $exclusive,
                        $this->at($pointer . '/' . $exclusive),
                    ),
                );
            }
            if ($schema[$exclusive] === true && !array_key_exists($bound, $schema)) {
                $this->warn(sprintf('"%s" at %s is true beside no "%s"; it is ignored.', $exclusive, $this->at($pointer . '/' . $exclusive), $bound));
            }
        }
        $items = $schema['items'] ?? null;
        if (is_array($items) && $items !== [] && array_is_list($items)) {
            $this->warn(sprintf('"items" at %s is a list (the draft-4 tuple form); it is ignored — use "prefixItems".', $this->at($pointer . '/items')));
        }
        $format = $schema['format'] ?? null;
        if (is_string($format) && !in_array($format, self::KNOWN_FORMATS, true)) {
            $this->warnOncePerDocument(
                key: 'format:' . $format,
                warning: sprintf('"format" at %s is "%s", a format no mode checks; any value is accepted.', $this->at($pointer . '/format'), $format),
            );
        }
    }

    /**
     * The numeric keywords: a number each (a numeric string is read as one, with a warning), a count a
     * non-negative whole number, `multipleOf` positive, and no range empty.
     *
     * @param array<array-key, mixed> $schema
     */
    private function numberKeywords(array $schema, string $pointer): void
    {
        $numbers = [];
        foreach (DtoSchemaKeywords::NUMBER_KEYWORDS as $keyword) {
            if (!array_key_exists($keyword, $schema)) {
                continue;
            }
            $value = $schema[$keyword];
            $at = $this->at($pointer . '/' . $keyword);
            if (is_bool($value) && in_array($keyword, ['exclusiveMinimum', 'exclusiveMaximum'], true)) {
                continue;
            }
            $isCount = in_array($keyword, self::COUNT_KEYWORDS, true);
            if ($isCount && (is_int($value) || is_float($value) || is_numeric($value)) && DtoSchemaKeywords::intConstraint(DtoSchemaKeywords::canonicalNumber($value)) === null) {
                // A count is a whole number: `2.5` — or `"2.5"` — is no count, and is not read as one.
                $this->error(sprintf('"%s" at %s is %s, not a whole number.', $keyword, $at, self::shown($value)));

                continue;
            }
            if (is_string($value) && is_numeric($value)) {
                $this->warn(sprintf(
                    '"%s" at %s is the string "%s"; read as the number %s — write it as a number.',
                    $keyword,
                    $at,
                    $value,
                    self::shown(DtoSchemaKeywords::canonicalNumber($value)),
                ));
                $value = DtoSchemaKeywords::canonicalNumber($value);
            }
            if (!is_int($value) && !is_float($value)) {
                $this->error(sprintf('"%s" at %s is %s, not a number.', $keyword, $at, self::shown($value)));

                continue;
            }
            if ($isCount) {
                if ($value < 0) {
                    $this->error(sprintf('"%s" at %s is %s; a count cannot be negative.', $keyword, $at, self::shown($value)));

                    continue;
                }
            }
            if ($keyword === 'multipleOf' && $value <= 0) {
                $this->error(sprintf('"multipleOf" at %s is %s; it must be greater than 0.', $at, self::shown($value)));

                continue;
            }
            $numbers[$keyword] = $value;
        }

        foreach (self::COUNT_RANGES as $lower => $upper) {
            if (array_key_exists($lower, $numbers) && array_key_exists($upper, $numbers) && $numbers[$lower] > $numbers[$upper]) {
                $this->emptyRange(lower: $lower, upper: $upper, numbers: $numbers, pointer: $pointer);
            }
        }
        // The value range, the 3.0 boolean flags read as 3.0 reads them.
        $flags = [];
        foreach (['exclusiveMinimum' => 'minimum', 'exclusiveMaximum' => 'maximum'] as $exclusive => $bound) {
            if (($schema[$exclusive] ?? null) === true && array_key_exists($bound, $numbers)) {
                $flags[$bound] = true;
            }
        }
        $lowers = array_intersect_key($numbers, ['minimum' => true, 'exclusiveMinimum' => true]);
        $uppers = array_intersect_key($numbers, ['maximum' => true, 'exclusiveMaximum' => true]);
        foreach ($lowers as $lower => $low) {
            foreach ($uppers as $upper => $high) {
                // A bound is open when it is an `exclusive*` one, or a 3.0 flag makes it so.
                $open = $lower === 'exclusiveMinimum' || $upper === 'exclusiveMaximum'
                    || array_key_exists($lower, $flags) || array_key_exists($upper, $flags);
                if ($low > $high || ($open && $low >= $high)) {
                    $this->emptyRange(lower: $lower, upper: $upper, numbers: $numbers, pointer: $pointer);
                }
            }
        }
    }

    /**
     * @param array<string, int|float> $numbers
     */
    private function emptyRange(string $lower, string $upper, array $numbers, string $pointer): void
    {
        $this->error(sprintf(
            '"%s" %s at %s is not below "%s" %s; no value is valid.',
            $lower,
            self::shown($numbers[$lower]),
            $this->at($pointer),
            $upper,
            self::shown($numbers[$upper]),
        ));
    }

    /**
     * Keywords of a fixed kind written as another kind, and the contradictions that are no number.
     *
     * @param array<array-key, mixed> $schema
     */
    private function keywordKinds(array $schema, string $pointer): void
    {
        if (array_key_exists('pattern', $schema)) {
            $pattern = $schema['pattern'];
            if (!is_string($pattern)) {
                $this->error(sprintf('"pattern" at %s is %s, not a string.', $this->at($pointer . '/pattern'), self::shown($pattern)));
            } else {
                $this->regex(pattern: $pattern, keyword: 'pattern', pointer: $pointer . '/pattern');
            }
        }
        foreach ($this->entries($schema['patternProperties'] ?? null) as $pattern => $subschema) {
            $this->regex(pattern: (string)$pattern, keyword: 'patternProperties', pointer: $pointer . '/patternProperties/' . self::escaped($pattern));
        }
        if (array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== null && !is_bool($schema['additionalProperties']) && !is_array($schema['additionalProperties'])) {
            $this->error(sprintf(
                '"additionalProperties" at %s is %s; it must be a boolean or a schema.',
                $this->at($pointer . '/additionalProperties'),
                self::shown($schema['additionalProperties']),
            ));
        }
        if (array_key_exists('uniqueItems', $schema) && !is_bool($schema['uniqueItems'])) {
            $this->error(sprintf('"uniqueItems" at %s is %s, not a boolean.', $this->at($pointer . '/uniqueItems'), self::shown($schema['uniqueItems'])));
        }
        if (self::flag(schema: $schema, keyword: 'readOnly') && self::flag(schema: $schema, keyword: 'writeOnly')) {
            $this->error(sprintf('"readOnly" and "writeOnly" at %s are both true; the property could be neither sent nor received.', $this->at($pointer)));
        }
    }

    /**
     * The keywords that shape a schema, each of the kind JSON Schema gives it: a `$ref` a string, a subschema
     * a boolean or an object, a list of them a list, a map of them a map, `required` a list of names, `type`
     * the JSON types, a `discriminator` an object naming its property. A value of another kind was read past —
     * `oneOf: "x"` generated an unchecked property, `required: "a"` required nothing — or ended the run in a
     * `TypeError` (`$ref: 123`, `allOf: [1]`).
     *
     * @param array<array-key, mixed> $schema
     */
    private function structureKinds(array $schema, string $pointer): void
    {
        if (array_key_exists('$ref', $schema)) {
            $this->reference(ref: $schema['$ref'], pointer: $pointer . '/$ref', namesASchema: true);
        }
        foreach ([...self::SUBSCHEMA_KEYWORDS, 'items', ...self::SUBSCHEMA_MAPS, ...self::SUBSCHEMA_LISTS] as $keyword) {
            if (array_key_exists($keyword, $schema) && $schema[$keyword] === null) {
                $this->blank(keyword: $keyword, pointer: $pointer);
            }
        }
        foreach (self::SUBSCHEMA_KEYWORDS as $keyword) {
            if ($keyword !== 'additionalProperties' && array_key_exists($keyword, $schema) && $schema[$keyword] !== null && !self::isSchemaNode($schema[$keyword])) {
                $this->error(sprintf('"%s" at %s is %s; it must be a boolean or a schema.', $keyword, $this->at($pointer . '/' . $keyword), self::shown($schema[$keyword])));
            }
        }
        if (array_key_exists('items', $schema) && $schema['items'] !== null && !self::isSchemaNode($schema['items']) && !self::isSchemaList($schema['items'])) {
            $this->error(sprintf('"items" at %s is %s; it must be a boolean or a schema.', $this->at($pointer . '/items'), self::shown($schema['items'])));
        }
        foreach (self::SUBSCHEMA_MAPS as $keyword) {
            if (!array_key_exists($keyword, $schema) || $schema[$keyword] === null) {
                continue;
            }
            $map = $schema[$keyword];
            if (!is_array($map)) {
                $this->error(sprintf(
                    '"%s" at %s: the document declares `%s` as %s; it must be a map of schemas.',
                    $keyword,
                    $this->at($pointer . '/' . $keyword),
                    self::dotted($pointer . '/' . $keyword),
                    get_debug_type($map),
                ));

                continue;
            }
            foreach ($map as $name => $subschema) {
                if ($keyword === 'properties' && $subschema === null) {
                    // `a:` with nothing after it: the property is declared and says nothing of its value.
                    $here = $pointer . '/properties/' . self::escaped($name);
                    $this->warn(sprintf('"properties" at %s is blank; read as `{}`, a property of any value. Write `{}` to say so.', $this->at($here)));
                    $this->readAs(pointer: $here, value: []);

                    continue;
                }
                if (!self::isSchemaNode($subschema)) {
                    $this->error(sprintf(
                        '"%s" at %s is %s; it must be a boolean or a schema.',
                        $keyword,
                        $this->at($pointer . '/' . $keyword . '/' . self::escaped($name)),
                        self::shown($subschema),
                    ));
                }
            }
        }
        foreach (self::SUBSCHEMA_LISTS as $keyword) {
            if (array_key_exists($keyword, $schema) && $schema[$keyword] !== null && !self::isSchemaList($schema[$keyword])) {
                $this->error(sprintf('"%s" at %s is %s; it must be a list of schemas.', $keyword, $this->at($pointer . '/' . $keyword), self::shown($schema[$keyword])));
            }
        }
        $this->requiredKind(schema: $schema, pointer: $pointer);
        if (array_key_exists('type', $schema)) {
            $type = $schema['type'];
            if ($type === []) {
                // Not "type array": the list names no type at all, and JSON Schema asks for at least one.
                $this->error(sprintf(
                    '"type" at %s is an empty list of types; JSON Schema asks for at least one. Name the types, or drop "type" to allow any.',
                    $this->at($pointer . '/type'),
                ));
            }
            $names = is_array($type) && array_is_list($type) && $type !== [] ? $type : [$type];
            if (in_array(null, $names, true)) {
                // YAML reads an unquoted `type: null` (or `[string, null]`) as no value at all.
                $this->warn(sprintf('"type" at %s is the YAML null, not the string "null"; read as the type "null". Quote it: `type: \'null\'`.', $this->at($pointer . '/type')));
                $read = array_map(static fn(mixed $name): mixed => $name ?? 'null', $names);
                $this->readAs(pointer: $pointer . '/type', value: is_array($type) ? $read : 'null');
                $names = $read;
            }
            foreach ($type === [] ? [] : $names as $name) {
                if (!is_string($name) || !in_array($name, self::JSON_TYPES, true)) {
                    $this->error(sprintf(
                        '"type" at %s: the schema declares type %s, which is not a JSON Schema type. Allowed: %s.',
                        $this->at($pointer . '/type'),
                        is_string($name) ? '"' . $name . '"' : self::shown($name) . ', ' . self::kindOf($name),
                        implode(', ', self::JSON_TYPES),
                    ));

                    break;
                }
            }
        }
        $this->discriminatorKind(schema: $schema, pointer: $pointer);
        $this->annotationKinds(schema: $schema, pointer: $pointer);
        if (array_key_exists('dependentRequired', $schema)) {
            $dependent = $schema['dependentRequired'];
            $sound = is_array($dependent);
            foreach (is_array($dependent) ? $dependent : [] as $names) {
                $sound = $sound && self::isNameList($names);
            }
            if (!$sound) {
                $this->error(sprintf('"dependentRequired" at %s is %s; it must map names to lists of names.', $this->at($pointer . '/dependentRequired'), self::shown($dependent)));
            }
        }
    }

    /**
     * The annotations and flags, each of the kind JSON Schema gives it. An annotation only documents, so
     * one of another kind does not stop generation: a blank one (YAML's `description:`, JSON's `null`) is
     * read as absent, a number or a boolean `title` / `description` (`description: 404`, `title: 2.0`, a
     * YAML date) as the string, and a `deprecated` that is no boolean as absent — each with a warning, as
     * 5.3 generated them. A blank `format` is no format. `nullable`, `readOnly`, `writeOnly` change what is
     * generated: the strings `'true'` and `'false'` are read as the boolean they spell, with a warning;
     * any other value stays an error, having no reading.
     *
     * @param array<array-key, mixed> $schema
     */
    private function annotationKinds(array $schema, string $pointer): void
    {
        foreach (['format', 'title', 'description'] as $keyword) {
            if (!array_key_exists($keyword, $schema) || is_string($schema[$keyword])) {
                continue;
            }
            $value = $schema[$keyword];
            $here = $pointer . '/' . $keyword;
            if ($value === null) {
                $this->blank(keyword: $keyword, pointer: $pointer);
            } elseif ($keyword !== 'format' && is_scalar($value)) {
                $this->warn(sprintf('"%s" at %s is %s, not a string; read as the string "%s". Quote it.', $keyword, $this->at($here), self::shown($value), self::shown($value)));
                $this->readAs(pointer: $here, value: self::shown($value));
            } elseif ($keyword !== 'format') {
                $this->warn(sprintf('"%s" at %s is %s, not a string; ignored.', $keyword, $this->at($here), self::shown($value)));
                $this->readAsAbsent(pointer: $here);
            } else {
                $this->error(sprintf('"%s" at %s is %s, not a string.', $keyword, $this->at($here), self::shown($value)));
            }
        }
        foreach (['nullable', 'readOnly', 'writeOnly', 'deprecated'] as $keyword) {
            if (!array_key_exists($keyword, $schema) || is_bool($schema[$keyword])) {
                continue;
            }
            $value = $schema[$keyword];
            $here = $pointer . '/' . $keyword;
            if ($value === 'true' || $value === 'false') {
                $this->warn(sprintf('"%s" at %s is the string %s, not a boolean; read as %s. Write it unquoted.', $keyword, $this->at($here), self::shown($value), $value));
                $this->readAs(pointer: $here, value: $value === 'true');
            } elseif ($keyword === 'deprecated') {
                $this->warn(sprintf('"deprecated" at %s is %s, not a boolean; ignored.', $this->at($here), self::shown($value)));
                $this->readAsAbsent(pointer: $here);
            } else {
                $this->error(sprintf('"%s" at %s is %s, not a boolean.', $keyword, $this->at($here), self::shown($value)));
            }
        }
    }

    /** A keyword written with no value (YAML `items:`, JSON `null`): read as absent, as it always was. */
    private function blank(string $keyword, string $pointer): void
    {
        $this->warn(sprintf('"%s" at %s is blank; read as absent. Remove it, or give it a value.', $keyword, $this->at($pointer . '/' . $keyword)));
        $this->readAsAbsent(pointer: $pointer . '/' . $keyword);
    }

    private function readAs(string $pointer, mixed $value): void
    {
        $this->repairs[$pointer] = ['pointer' => $pointer, 'remove' => false, 'value' => $value];
    }

    private function readAsAbsent(string $pointer): void
    {
        $this->repairs[$pointer] = ['pointer' => $pointer, 'remove' => true, 'value' => null];
    }

    /**
     * A flag as {@see annotationKinds()} reads it: `true`, or the string `'true'`.
     *
     * @param array<array-key, mixed> $schema
     */
    private static function flag(array $schema, string $keyword): bool
    {
        return in_array($schema[$keyword] ?? null, [true, 'true'], true);
    }

    /**
     * Whether `$node` is a Reference Object — a `$ref` instead of the object — whose `$ref` is then a non-empty
     * string: `parameters: [{$ref: 123}]` was read past, and the operation generated without the parameter.
     *
     * @param array<array-key, mixed> $node
     */
    private function isReferenceObject(array $node, string $pointer): bool
    {
        if (!array_key_exists('$ref', $node)) {
            return false;
        }
        $this->reference(ref: $node['$ref'], pointer: $pointer . '/$ref', namesASchema: false);

        return true;
    }

    /**
     * A `$ref`: a non-empty string that names a node of its kind — a schema's a schema, a Reference Object's a
     * component or a node of a path. A pointer into this document must reach a node,
     * spelled as written — `#/components/schemas/Gear%20` and `…/Gear/` were read as `Gear` — and a node that is
     * a schema: `#/info` or `#/paths` became a class of the document's metadata, and `#` a schema that took
     * anything. A reference into another document needs a file to be resolved against; a document handed over
     * as an array has none, and such a reference was typed `mixed` and checked by nothing.
     */
    private function reference(mixed $ref, string $pointer, bool $namesASchema): void
    {
        $at = $this->at($pointer);
        if (!is_string($ref) || trim($ref) === '') {
            $this->error(sprintf('"$ref" at %s is %s; it must be a non-empty reference string.', $at, self::shown($ref)));

            return;
        }
        [$filePart, $fragment] = explode('#', $ref, 2) + [1 => null];
        if ($filePart !== '') {
            if ($this->file === '') {
                $this->error(sprintf(
                    '"$ref" at %s names another document (%s), but this one was given in memory, with no file to resolve it against; generate from the file, or inline the schema.',
                    $at,
                    self::shown($ref),
                ));
            }

            return;
        }
        // A plain-name fragment (`#leaf`, an `$anchor`) is no pointer: left to the reader of references.
        if ($fragment === null || ($fragment !== '' && !str_starts_with($fragment, '/'))) {
            return;
        }
        if ($fragment === '') {
            if ($this->isOpenApiDocument) {
                $this->error(sprintf('"$ref" at %s is "#", the whole OpenAPI document, not a schema.', $at));
            }

            return;
        }
        $segments = self::pointerSegments($fragment);
        if (!$this->resolves($segments)) {
            $trimmed = trim($ref);
            if ($trimmed !== $ref && str_starts_with($trimmed, '#/') && $this->resolves(self::pointerSegments(substr($trimmed, 1)))) {
                // 5.3 read `#/components/schemas/Gear ` as `Gear`: kept, with the typo named.
                $this->warn(sprintf('"$ref" at %s is %s, with white space around it; read as %s.', $at, self::shown($ref), self::shown($trimmed)));
                $this->readAs(pointer: $pointer, value: $trimmed);
                $this->reference(ref: $trimmed, pointer: $pointer, namesASchema: $namesASchema);

                return;
            }
            $this->error(sprintf('Unresolvable reference %s at %s: nothing in this document is at that pointer.', self::shown($ref), $at));

            return;
        }
        if ($this->isOpenApiDocument && !$namesASchema && !self::namesAComponentOrPathNode($segments)) {
            $this->error(sprintf('"$ref" at %s is %s, which is no component of this document.', $at, self::shown($ref)));

            return;
        }
        if ($this->isOpenApiDocument && $namesASchema && !self::namesASchema($segments)) {
            $this->error(sprintf('"$ref" at %s is %s, which is no schema of this document.', $at, self::shown($ref)));
        }
    }

    /**
     * @return list<string>
     */
    private static function pointerSegments(string $fragment): array
    {
        return array_map(
            static fn(string $segment): string => strtr(rawurldecode($segment), ['~1' => '/', '~0' => '~']),
            array_slice(explode('/', $fragment), 1),
        );
    }

    /**
     * @param list<string> $segments
     */
    private function resolves(array $segments): bool
    {
        $node = $this->root;
        foreach ($segments as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return false;
            }
            $node = $node[$segment];
        }

        return true;
    }

    /**
     * Whether a pointer into an OpenAPI document ends at a named component (`#/components/parameters/Page`), a
     * node below a path or a webhook, or anything under an extension.
     *
     * @param list<string> $segments
     */
    private static function namesAComponentOrPathNode(array $segments): bool
    {
        $first = $segments[0] ?? '';

        return match (true) {
            str_starts_with($first, 'x-') => count($segments) >= 2,
            $first === 'components' => count($segments) >= 3,
            in_array($first, ['paths', 'webhooks'], true) => count($segments) >= 3,
            default => !in_array($first, self::OPENAPI_FIELDS, true),
        };
    }

    /**
     * Whether a pointer into an OpenAPI document may end at a schema: anywhere, except where OpenAPI puts
     * something else. A component schema or a schema below one; a `schema` / `itemSchema` of a parameter, a
     * header or a media type and what lies below it; anything under an extension (`x-…`) — of the document,
     * of `components` (`#/components/x-schemas/T`), or of any object below — and under a `$defs` /
     * `definitions` or a key the OpenAPI Object does not define. Not a schema: the fixed fields that hold none
     * (`info`, `servers`, `tags`, `security`, …), the `paths` / `webhooks` maps and the path items, operations,
     * parameters, bodies, responses, headers, links, callbacks below them, the `components` sections and
     * their entries — and example data (`#/components/examples/E/value`): a value written to illustrate, not
     * a schema, and read as one it would generate a class of the example.
     *
     * @param list<string> $segments
     */
    public static function namesASchema(array $segments): bool
    {
        $first = $segments[0] ?? '';
        if (str_starts_with($first, 'x-') || in_array($first, ['$defs', 'definitions'], true)) {
            return count($segments) >= 2;
        }
        // A key the OpenAPI Object does not define (`shapes: {Side: …}`) is the document's own place for
        // schemas, read as one as it always was; the fixed fields — `info`, `servers`, `tags`, … — hold none.
        if (!in_array($first, self::OPENAPI_FIELDS, true)) {
            return true;
        }
        if (!in_array($first, ['components', 'paths', 'webhooks'], true)) {
            return false;
        }
        if ($first === 'components') {
            $section = $segments[1] ?? null;
            if ($section === 'schemas') {
                return count($segments) >= 3 && self::isSubschemaPath(array_slice($segments, 3));
            }
            // An extension of `components`, or a section OpenAPI does not define: the document's own schemas.
            if ($section !== null && !in_array($section, self::COMPONENT_SECTIONS, true)) {
                return true;
            }
        }
        foreach ($segments as $index => $segment) {
            if ($index === 0) {
                continue;
            }
            if (in_array($segment, ['example', 'examples'], true)) {
                return false;
            }
            if (in_array($segment, ['schema', 'itemSchema'], true)) {
                return self::isSubschemaPath(array_slice($segments, $index + 1));
            }
            if (str_starts_with($segment, 'x-') && $index + 1 < count($segments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a path below a schema ends at a schema rather than at a keyword's map or list of them.
     *
     * @param list<string> $path
     */
    private static function isSubschemaPath(array $path): bool
    {
        $position = 0;
        $count = count($path);
        while ($position < $count) {
            $keyword = $path[$position];
            $next = $path[$position + 1] ?? null;
            if (in_array($keyword, self::SUBSCHEMA_LISTS, true) || $keyword === 'items' && $next !== null && ctype_digit($next)) {
                if ($next === null || !ctype_digit($next)) {
                    return false;
                }
                $position += 2;

                continue;
            }
            if (in_array($keyword, self::SUBSCHEMA_MAPS, true)) {
                if ($next === null) {
                    return false;
                }
                $position += 2;

                continue;
            }
            if ($keyword !== 'items' && !in_array($keyword, self::SUBSCHEMA_KEYWORDS, true)) {
                // Into data or an extension (`default`, `example`, `x-…`): read as a schema, reserved keywords
                // stripped, as it always was — only a map or a list OF schemas is no schema itself.
                return true;
            }
            ++$position;
        }

        return true;
    }

    /**
     * `required`: a list of property names. `required: true` on a property — the spelling of a parameter, or
     * of Swagger 2 — requires nothing in a schema; it is read past with a warning, as it always was.
     *
     * @param array<array-key, mixed> $schema
     */
    private function requiredKind(array $schema, string $pointer): void
    {
        if (!array_key_exists('required', $schema)) {
            return;
        }
        $required = $schema['required'];
        if ($required === null) {
            $this->blank(keyword: 'required', pointer: $pointer);

            return;
        }
        if (is_bool($required)) {
            $this->warn(sprintf(
                '"required" at %s is %s; a schema lists its required properties by name on the object that holds them — ignored.',
                $this->at($pointer . '/required'),
                self::shown($required),
            ));

            return;
        }
        if (!is_array($required)) {
            $this->error(sprintf(
                '"required" at %s: the schema declares `required` as %s; it must be a list of property names.',
                $this->at($pointer . '/required'),
                get_debug_type($required),
            ));

            return;
        }
        foreach ($required as $name) {
            if (!is_string($name) && !is_int($name)) {
                $this->error(sprintf(
                    '"required" at %s: the schema lists %s in `required`; every entry must name a property.',
                    $this->at($pointer . '/required'),
                    get_debug_type($name),
                ));

                return;
            }
        }
    }

    /**
     * `discriminator`: an object whose `propertyName` is a non-empty string and whose `mapping`, where written,
     * maps tag values to reference strings.
     *
     * @param array<array-key, mixed> $schema
     */
    private function discriminatorKind(array $schema, string $pointer): void
    {
        if (!array_key_exists('discriminator', $schema)) {
            return;
        }
        $discriminator = $schema['discriminator'];
        $at = $this->at($pointer . '/discriminator');
        if ($discriminator === null) {
            $this->blank(keyword: 'discriminator', pointer: $pointer);

            return;
        }
        if (is_string($discriminator)) {
            // Swagger 2 named the property directly; 5.3 read past it, and the union is still tried member by member.
            $this->warn(sprintf(
                '"discriminator" at %s is the string %s, the Swagger 2 spelling; ignored. Write `discriminator: {propertyName: %s}` to dispatch on it.',
                $at,
                self::shown($discriminator),
                $discriminator,
            ));
            $this->readAsAbsent(pointer: $pointer . '/discriminator');

            return;
        }
        if (!is_array($discriminator) || ($discriminator !== [] && array_is_list($discriminator))) {
            $this->error(sprintf('"discriminator" at %s is %s; it must be an object.', $at, self::shown($discriminator)));

            return;
        }
        $propertyName = $discriminator['propertyName'] ?? null;
        if (!is_string($propertyName) || trim($propertyName) === '') {
            $this->error(sprintf('"discriminator" at %s: propertyName must be a non-empty string, not %s.', $at, self::shown($propertyName)));
        }
        if (!array_key_exists('mapping', $discriminator)) {
            return;
        }
        $mapping = $discriminator['mapping'];
        if ($mapping === null) {
            $this->blank(keyword: 'mapping', pointer: $pointer . '/discriminator');

            return;
        }
        $sound = is_array($mapping);
        foreach (is_array($mapping) ? $mapping : [] as $ref) {
            $sound = $sound && is_string($ref) && trim($ref) !== '';
        }
        if (!$sound) {
            $this->error(sprintf('"discriminator" at %s: every mapping value must be a schema $ref string; the mapping is %s.', $at, self::shown($mapping)));

            return;
        }
        // A mapping value is a reference or the bare name of a component schema (OAS 3.1).
        foreach (is_array($mapping) ? $mapping : [] as $value => $ref) {
            if (is_string($ref) && (str_contains($ref, '#') || str_contains($ref, '/'))) {
                $this->reference(ref: $ref, pointer: $pointer . '/discriminator/mapping/' . self::escaped($value), namesASchema: true);
            }
        }
    }

    /** A schema as a value: a boolean, or an object (`{}` decodes to the empty array). */
    private static function isSchemaNode(mixed $node): bool
    {
        return is_bool($node) || (is_array($node) && ($node === [] || !array_is_list($node)));
    }

    /** A list of schemas. */
    private static function isSchemaList(mixed $node): bool
    {
        if (!is_array($node) || !array_is_list($node)) {
            return false;
        }
        foreach ($node as $member) {
            if (!self::isSchemaNode($member)) {
                return false;
            }
        }

        return true;
    }

    /** A list of names. */
    private static function isNameList(mixed $node): bool
    {
        if (!is_array($node) || !array_is_list($node)) {
            return false;
        }
        foreach ($node as $name) {
            // A property named with digits comes back from a parser as an integer.
            if (!is_string($name) && !is_int($name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Two properties whose names read alike — `admin` and `аdmin`, a Cyrillic first letter — are two
     * fields a reader takes for one: a review sees the check on one and the value in the other.
     *
     * @param array<array-key, mixed> $schema
     */
    private function confusablePropertyNames(array $schema, string $pointer): void
    {
        $names = array_map(strval(...), array_keys($this->entries($schema['properties'] ?? null)));
        foreach (ConfusableNames::groups($names) as $group) {
            $letters = implode('; ', array_filter(array_map(ConfusableNames::lookalikeLetters(...), $group)));
            $this->warn(sprintf(
                '"properties" at %s names %s, which read alike%s: two fields a reader cannot tell apart. Rename one.',
                $this->at($pointer . '/properties'),
                implode(' and ', array_map(static fn(string $name): string => '"' . $name . '"', $group)),
                $letters === '' ? '' : ' (' . $letters . ')',
            ));
        }
    }

    private function regex(string $pattern, string $keyword, string $pointer): void
    {
        $reason = null;
        set_error_handler(static function (int $level, string $message) use (&$reason): bool {
            $reason = preg_replace('/^preg_match\(\): /', '', $message);

            return true;
        });
        try {
            $compiled = preg_match(DtoSchemaKeywords::delimitPattern($pattern), '');
        } finally {
            restore_error_handler();
        }
        if ($compiled === false && str_contains((string)$reason, 'lookbehind')) {
            // Valid ECMA-262 that PCRE cannot compile (an unbounded lookbehind): a limit of the engine,
            // not of the document. It matches no value — a failed branch under `anyOf`, `not`, `if`.
            $this->warn(sprintf(
                '"%s" at %s is "%s", which PCRE cannot compile (%s); it matches no value.',
                $keyword,
                $this->at($pointer),
                $pattern,
                $reason,
            ));

            return;
        }
        if ($compiled === false) {
            $this->error(sprintf(
                '"%s" at %s is "%s", which is no valid regular expression (%s).',
                $keyword,
                $this->at($pointer),
                $pattern,
                $reason ?? preg_last_error_msg(),
            ));

            return;
        }
        if (self::backtracksCatastrophically($pattern)) {
            // ReDoS is answered where the pattern is written, not by a step limit on every request: no limit
            // tells a long valid value of an ordinary pattern (40 KB of base64) from a 17-character value
            // built to make a nested repetition try every split (200,000 steps).
            $report = $this->allowBacktrackingPatterns ? $this->warn(...) : $this->error(...);
            $report(sprintf(
                '"%s" at %s is "%s", which backtracks catastrophically on some input (nested repetition such as (a+)+): every request can spend the whole PCRE backtrack limit on it, once per value, before being refused. Rewrite it without nested repetition (an atomic group (?>…) or a possessive quantifier ++ where the pieces cannot overlap)%s.',
                $keyword,
                $this->at($pointer),
                $pattern,
                $this->allowBacktrackingPatterns ? '' : ', or generate with --allow-backtracking-patterns to accept it',
            ));
        }
    }

    /**
     * Whether a compiling pattern is a ReDoS: tried, not parsed. Each probe is one character repeated 64
     * times and a byte the pattern cannot take — alone, after the literal text the pattern starts with,
     * and followed by every literal the pattern names (PCRE refuses at once a subject missing a
     * character the match requires, which hides the blow-up). A pattern that exhausts a tenth of PHP's
     * default backtrack limit on so short a subject is exponential; a linear one needs a few hundred steps.
     */
    private static function backtracksCatastrophically(string $pattern): bool
    {
        $regex = DtoSchemaKeywords::delimitPattern($pattern);
        $prefix = preg_match('~^\^((?:[A-Za-z0-9 _\-@:/]|\\\[.\-/])*)~', $pattern, $start) === 1 ? stripslashes($start[1]) : '';
        preg_match_all('~[A-Za-z0-9 _\-.@:/]~', $pattern, $literals);
        $named = array_values(array_unique($literals[0]));
        $tail = implode('', $named);
        $limit = (string)ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '100000');
        set_error_handler(static fn(): bool => true);
        try {
            foreach (array_unique(['a', 'A', '0', ' ', '-', '_', '.', '@', '/', ...$named]) as $character) {
                foreach ([['', ''], [$prefix, ''], [$prefix, $tail]] as [$before, $after]) {
                    if (
                        preg_match($regex, $before . str_repeat($character, 64) . "\x01" . $after) === false
                        && in_array(preg_last_error(), [PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR], true)
                    ) {
                        return true;
                    }
                }
            }

            return false;
        } finally {
            restore_error_handler();
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    /**
     * `enum`: a non-empty list whose every member has the schema's type.
     *
     * @param array<array-key, mixed> $schema
     */
    private function enumMembers(array $schema, string $pointer): void
    {
        if (!array_key_exists('enum', $schema)) {
            return;
        }
        $enum = $schema['enum'];
        $at = $pointer . '/enum';
        if (!is_array($enum) || ($enum !== [] && !array_is_list($enum))) {
            $this->error(sprintf('"enum" at %s is %s, not a list.', $this->at($at), self::shown($enum)));

            return;
        }
        // A 3.0 `nullable` beside it lists null (the library's reading): only null is valid, not nothing.
        if ($enum === [] && ($schema['nullable'] ?? null) !== true) {
            $this->error(sprintf('"enum" at %s is empty; no value is valid.', $this->at($at)));

            return;
        }
        foreach ($enum as $index => $member) {
            $this->typed(keyword: 'enum', value: $member, schema: $schema, pointer: $at . '/' . $index);
        }
    }

    /**
     * A data value of the schema (`default`, `const`, an example): of the schema's type, and accepted by
     * the schema's own keywords — judged by the runtime validator, the reference reading of them.
     *
     * @param array<array-key, mixed> $schema
     */
    private function value(string $keyword, mixed $value, array $schema, string $pointer, bool $judgeKeywords = true): void
    {
        $typed = $this->typed(keyword: $keyword, value: $value, schema: $schema, pointer: $pointer);
        if (!$typed['ok'] || !$judgeKeywords) {
            return;
        }
        $leaf = $this->leafSchema($schema);
        if ($leaf === []) {
            return;
        }
        $this->validator ??= new DtoValidator();
        $errors = $this->validator->validate('value', $typed['value'], $leaf);
        if ($errors !== []) {
            $this->contradiction(keyword: $keyword, message: sprintf(
                '"%s" at %s is %s, which the schema itself refuses: %s',
                $keyword,
                $this->at($pointer),
                self::shown($value),
                rtrim(implode('; ', $errors), '.'),
            ));
        }
    }

    /**
     * Whether a data value has the schema's type: no `type` (or one naming no JSON type) admits any. A
     * numeric string where only numbers are admitted is read as the number, with a warning.
     *
     * @param array<array-key, mixed> $schema
     * @return array{ok: bool, value: mixed}
     */
    private function typed(string $keyword, mixed $value, array $schema, string $pointer): array
    {
        // `{}` and `{"0": "a"}` read as objects, as the document wrote them (`DocumentValues`).
        $value = DtoSchemaKeywords::schemaValue($value);
        $types = $this->types($schema);
        if ($types === null || self::hasType(value: $value, types: $types)) {
            return ['ok' => true, 'value' => $value];
        }
        if (is_string($value) && is_numeric($value) && !in_array('string', $types, true)) {
            $number = DtoSchemaKeywords::canonicalNumber($value);
            if (self::hasType(value: $number, types: $types)) {
                $this->warn(sprintf(
                    '"%s" at %s is the string "%s"; read as the number %s — write it as a number.',
                    $keyword,
                    $this->at($pointer),
                    $value,
                    self::shown($number),
                ));

                return ['ok' => true, 'value' => $number];
            }
        }
        $this->contradiction(keyword: $keyword, message: sprintf(
            '"%s" at %s is %s, which is not of the schema\'s type %s',
            $keyword,
            $this->at($pointer),
            self::shown($value),
            implode(' or ', $types),
        ));

        return ['ok' => false, 'value' => $value];
    }

    /**
     * A data value its schema contradicts (`$message` without its full stop): an error for a value the
     * generated code acts on (`default`, `const`, an `enum` member), a warning for one that only documents.
     */
    private function contradiction(string $keyword, string $message): void
    {
        if (in_array($keyword, self::DOCUMENTATION_VALUES, true)) {
            $this->warn($message . '; it is only documentation.');

            return;
        }
        $this->error($message . '.');
    }

    /**
     * The JSON types a schema admits, null when it does not say (or names a type JSON does not have).
     *
     * @param array<array-key, mixed> $schema
     * @return list<string>|null
     */
    private function types(array $schema): ?array
    {
        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) && array_is_list($type) && $type !== [] ? $type : null);
        if ($types === null) {
            return null;
        }
        $names = [];
        foreach ($types as $name) {
            if (!is_string($name) || !in_array($name, self::JSON_TYPES, true)) {
                return null;
            }
            $names[] = $name;
        }
        if (($schema['nullable'] ?? null) === true && !in_array('null', $names, true)) {
            $names[] = 'null';
        }

        return $names;
    }

    /**
     * @param list<string> $types
     */
    private static function hasType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $matches = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                'array' => is_array($value) && array_is_list($value),
                default => $value instanceof stdClass || (is_array($value) && ($value === [] || !array_is_list($value))),
            };
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * The schema's own value keywords in their canonical form — no subschema, and a 3.0 `nullable` as
     * the `null` it admits.
     *
     * @param array<array-key, mixed> $schema
     * @return array<string, mixed>
     */
    private function leafSchema(array $schema): array
    {
        $leaf = [];
        foreach (self::LEAF_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                $leaf[$keyword] = $schema[$keyword];
            }
        }
        $types = $this->types($schema);
        if ($types !== null) {
            $leaf['type'] = count($types) === 1 ? $types[0] : $types;
        } else {
            $leaf = DtoSchemaKeywords::withoutKeyword($leaf, 'type');
        }
        if (is_array($leaf['enum'] ?? null)) {
            $members = [];
            foreach ($leaf['enum'] as $member) {
                $members[] = DtoSchemaKeywords::canonicalNumber($member);
            }
            if (($schema['nullable'] ?? null) === true && !in_array(null, $members, true)) {
                $members[] = null;
            }
            $leaf['enum'] = $members;
        }
        if (array_key_exists('const', $leaf) && $types !== null && !in_array('string', $types, true)) {
            $leaf['const'] = DtoSchemaKeywords::canonicalNumber($leaf['const']);
        }
        /** @var array<string, mixed> $canonical */
        $canonical = DtoSchemaKeywords::withCanonicalNumbers($leaf);

        return $canonical;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function entries(mixed $node): array
    {
        return is_array($node) ? $node : [];
    }

    private function at(string $pointer): string
    {
        return $this->file . $pointer;
    }

    /** A component schema's node by the dotted name of its path (`Widget.properties`), any other by its pointer. */
    private static function dotted(string $pointer): string
    {
        $prefix = '#/components/schemas/';

        return str_starts_with($pointer, $prefix) ? str_replace('/', '.', substr($pointer, strlen($prefix))) : $pointer;
    }

    private function errorCount(): int
    {
        return count(array_filter($this->findings, static fn(array $finding): bool => $finding['severity'] === self::ERROR));
    }

    private function error(string $message): void
    {
        $this->findings[self::ERROR . $message] ??= ['severity' => self::ERROR, 'message' => $message];
    }

    private function warn(string $message): void
    {
        $this->findings[self::WARNING . $message] ??= ['severity' => self::WARNING, 'message' => $message];
    }

    private function warnOncePerDocument(string $key, string $warning): void
    {
        if (!array_key_exists('once:' . $key, $this->findings)) {
            $this->findings['once:' . $key] = ['severity' => self::WARNING, 'message' => $warning];
        }
    }

    private static function escaped(int|string $key): string
    {
        return strtr((string)$key, ['~' => '~0', '/' => '~1']);
    }

    /** A value as JSON spells it. */
    /**
     * What a value that is no type name is, in words: `type: [[]]` named "type array" — the PHP type of the
     * member — which read as the JSON Schema type `array` refused while it was in the allowed list.
     */
    private static function kindOf(mixed $value): string
    {
        return match (true) {
            is_array($value) && array_is_list($value) => 'a list',
            is_array($value) => 'an object',
            is_bool($value) => 'a boolean',
            is_int($value), is_float($value) => 'a number',
            default => get_debug_type($value),
        };
    }

    private static function shown(mixed $value): string
    {
        $encoded = json_encode(DtoSchemaKeywords::schemaValue($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($encoded) ? $encoded : get_debug_type($value);
    }
}
