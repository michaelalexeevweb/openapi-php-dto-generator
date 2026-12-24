<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use JsonException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaBranches;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaNames;
use OpenapiPhpDtoGenerator\Command\SchemaResourceResolver;
use OpenapiPhpDtoGenerator\Command\YamlParserProbe;
use OpenapiPhpDtoGenerator\Schema\NullStance;
use OpenapiPhpDtoGenerator\Schema\ReservedExtensions;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;
use OpenapiPhpDtoGenerator\Schema\SpecDiagnostics;
use RuntimeException;
use stdClass;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reading the documents of one run: parsing a spec file, the normalized document, the documents a
 * `$ref` leads to and their schemas, `$defs` and nested component subschemas hoisted to components,
 * every schema pointer rewritten to the component it names, and `--ref` placement masks.
 *
 * Made per run with the run's config and state (`DtoGenerator::beginRun()`); what it reads is
 * kept here (`externalDocuments`, `externalDocSchemas`, …) or, for what other services read, in the run
 * (`preparedDocuments`).
 *
 * @internal
 */
final class DocumentLoader
{
    /** The most array nodes a parsed YAML document may hold — see `fitsNodeBudget()`. */
    private const int MAX_DOCUMENT_NODES = 5_000_000;

    /** The node budget of a small YAML document, whatever its size — see `parseSpecFile()`. */
    private const int MIN_DOCUMENT_NODE_BUDGET = 100_000;

    /** How many nodes each byte of YAML text may expand to through aliases — see `parseSpecFile()`. */
    private const int DOCUMENT_NODES_PER_BYTE = 4;

    /** Keywords that stay on a property whose inline discriminated union is hoisted — they describe the property. */
    private const array HOISTED_UNION_ANNOTATIONS = ['description', 'title', 'deprecated', 'readOnly', 'writeOnly', 'example', 'examples'];

    /**
     * A hoisted pointer's name is cut past this length — see `hoistedSchemaName()`.
     */
    private const int HOISTED_NAME_MAX_LENGTH = 64;

    /**
     * Where a schema sits below another, by the keyword that holds it: one schema, a map of them
     * by name, a list of them by index — see `isSchemaPosition()`.
     */
    private const array SCHEMA_VALUED_KEYWORDS = [
        'items', 'additionalItems', 'additionalProperties', 'unevaluatedItems', 'unevaluatedProperties',
        'not', 'if', 'then', 'else', 'contains', 'propertyNames', 'contentSchema',
    ];

    private const array SCHEMA_MAP_KEYWORDS = ['properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions'];

    private const array SCHEMA_LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /**
     * Keywords (and OpenAPI containers) whose value maps NAMES to schemas or objects — see
     * `rewriteDefsRefs()`. `responses` is among them for its `default` response.
     *
     * @var list<string>
     */
    private const array NAME_KEYED_KEYWORDS = ['properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions', 'schemas', 'responses'];

    /** How many `$ref`/applicator hops `shapesAnObject()` follows before it keeps the class. */
    public const int SHAPE_PROBE_DEPTH = 16;

    /**
     * The documents being normalized right now, innermost last: an alias chain is followed into another
     * document through its normalized components, never back into one still being normalized.
     *
     * @var list<string>
     */
    private array $normalizingFiles = [];

    /**
     * The warnings `SpecDiagnostics` gives for the documents prepared so far, as keys (each once), in the
     * order found.
     *
     * @var array<string, true>
     */
    private array $specWarnings = [];

    /**
     * Whether a path lies within a directory, by path => directory: asked for every `$ref` against every
     * `--ref` key and the root tree, each answer a walk of `stat()` calls up the path — 3 300 of them,
     * 15% of a run, for a document of 60 classes. The files do not move during one run, and this loader
     * lives for one.
     *
     * @var array<string, array<string, bool>>
     */
    private array $within = [];

    /** What the run's compositions read, every file together — see `assertCompositionsFitBudget()`. */
    private ?CompositionSize $compositionSizes = null;

    /**
     * The documents whose compositions are being counted right now, by file (`''` for an array), as rewritten:
     * a reference into one of them reads it as it is generated, not as it was parsed.
     *
     * @var array<string, array<array-key, mixed>>
     */
    private array $countedDocuments = [];

    /**
     * Cache of parsed external documents: canonical file path => [schemaName => schemaDefinition].
     *
     * @var array<string, array<string, mixed>>
     */
    private array $externalDocSchemas = [];

    /**
     * The same external documents whole, for the `requestBodies` and `mediaTypes` components a body
     * may point at in another file; filled beside {@see $externalDocSchemas}, so every file read is
     * still listed there.
     *
     * @var array<string, array<mixed>>
     */
    private array $externalDocuments = [];

    /**
     * The component each schema `$ref` that addresses a file whole, or a place outside its
     * `components.schemas`, was given: canonical file path => pointer ('' for the whole file) =>
     * component name. See `pointedSchemaComponent()`.
     *
     * @var array<string, array<string, string>>
     */
    private array $pointedSchemaComponents = [];

    /**
     * The schemas `rewriteSchemaPointers()` lifted out of the document it is rewriting, by the
     * pointer they were found at; merged into that document's `components.schemas` when it is done. A
     * null schema: the pointed schema only named the component `name`, and nothing was lifted.
     *
     * @var array<string, array{name: string, schema: mixed}>
     */
    private array $localPointedSchemas = [];

    /**
     * The file each ROOTED spelling stands for — see `rootedFilePart()` — with the file part as it was
     * written, for a message; `false` for a file that is not there.
     *
     * @var array<string, array{file: string|false, written: string}>
     */
    private array $rootedFileParts = [];

    /**
     * The first spelling seen for each FILE, keyed by device and inode. `realpath()` keeps the case it
     * was given, so on a case-insensitive filesystem `items.json` and `ITEMS.json` — one file — came
     * back as two, and their schemas collided with themselves. A hard link is the same question.
     *
     * @var array<string, string>
     */
    private array $canonicalSourceFiles = [];

    /**
     * Every document the run read — the root and each file a `$ref` led to. No output directory the run
     * replaces may hold one, whichever way the output is published.
     *
     * @return list<string>
     */
    public function inputDocuments(): array
    {
        $documents = array_map(strval(...), array_keys($this->externalDocSchemas));
        if ($this->run->rootSpecFile() !== null && $this->run->rootSpecFile() !== '') {
            array_unshift($documents, $this->run->rootSpecFile());
        }

        return array_values(array_unique($documents));
    }

    /**
     * The schemas of every other document the run read: canonical file path => schema name => schema.
     *
     * @return array<string, array<string, mixed>>
     */
    public function externalDocSchemas(): array
    {
        return $this->externalDocSchemas;
    }

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * A loaded document as generation reads it: `$defs` folded into components, schemas named inside a
     * component hoisted, the canonical spelling (`normalizedDocument()`), and only THEN an inline
     * discriminated union made a component of its own — it has to be found in the canonical spelling, or
     * the same union behind a one-member wrapper (`{allOf: [{anyOf: [<discriminated oneOf>]}]}`) stays
     * inline and loses its discriminator.
     *
     * @param array<array-key, mixed> $document
     * @return array<array-key, mixed>
     */
    public function preparedDocument(array $document, ?string $sourceFile = null): array
    {
        $this->assertValidUtf8(node: $document, pointer: '#', sourceFile: $sourceFile);
        $document = $this->diagnose(document: $document, sourceFile: $sourceFile);
        [$document, $reserved] = ReservedExtensions::stripped($document);
        foreach ($reserved as $keyword => $pointer) {
            $this->specWarnings[sprintf(
                '%s%s: `%s` is a keyword the generator reserves for its own readings; the document\'s was ignored (every place it stands).',
                $sourceFile === null ? '' : basename($sourceFile),
                $pointer,
                $keyword,
            )] = true;
        }
        $canonical = $this->normalizedDocument(document: $this->hoistComponentSubschemas($this->foldJsonSchemaDefs($document)), sourceFile: $sourceFile);

        return $this->hoistInlineDiscriminatedUnions($this->flattenNullableDiscriminatedUnions($canonical));
    }

    /**
     * Every name and string of a document is UTF-8 (5.3.14): the generated code is written through
     * `json_encode()` and `var_export()`, and a `!!binary` value in a name, or a byte string handed to
     * `generateFromArray()`, ended the run in an uncaught `JsonException`.
     */
    private function assertValidUtf8(mixed $node, string $pointer, ?string $sourceFile): void
    {
        if (is_string($node) && !mb_check_encoding($node, 'UTF-8')) {
            throw new RuntimeException(sprintf(
                '%s%s: the value is not valid UTF-8 text (a `!!binary` value?). Nothing was generated.',
                $sourceFile === null ? '' : basename($sourceFile),
                $pointer,
            ));
        }
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            $here = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], mb_scrub((string)$key, 'UTF-8'));
            if (is_string($key) && !mb_check_encoding($key, 'UTF-8')) {
                throw new RuntimeException(sprintf(
                    '%s%s: the name is not valid UTF-8 text (a `!!binary` value?). Nothing was generated.',
                    $sourceFile === null ? '' : basename($sourceFile),
                    $here,
                ));
            }
            $this->assertValidUtf8(node: $value, pointer: $here, sourceFile: $sourceFile);
        }
    }

    /**
     * The warnings `SpecDiagnostics` gives for the documents prepared so far, each once, in the order
     * found; the generator reports them.
     *
     * @return list<string>
     */
    public function specWarnings(): array
    {
        return array_keys($this->specWarnings);
    }

    /**
     * Takes over {@see specWarnings()} from the loader a document was prepared with before the run began.
     *
     * @param list<string> $warnings
     */
    public function keepSpecWarnings(array $warnings): void
    {
        foreach ($warnings as $warning) {
            $this->specWarnings[$warning] = true;
        }
    }

    /**
     * The rooted spellings this loader gave (`rootedFileParts()`), for the run that reads what it prepared.
     *
     * @return array<string, array{file: string|false, written: string}>
     */
    public function rootedFileParts(): array
    {
        return $this->rootedFileParts;
    }

    /**
     * Takes over the rooted spellings of the loader a document was prepared with before the run began: the
     * prepared document holds them — an alias into another document is followed while it is prepared, and
     * the reference behind it comes along rooted.
     *
     * @param array<string, array{file: string|false, written: string}> $rootedFileParts
     */
    public function keepRootedFileParts(array $rootedFileParts): void
    {
        $this->rootedFileParts += $rootedFileParts;
    }

    /**
     * The document as written, judged by `SpecDiagnostics`: its errors stop generation here, all of them
     * in one message, before anything is read; its warnings are kept for the run to report. Returns the
     * document as the warnings read it (`SpecDiagnostics::repaired()`): a blank `description:` gone,
     * `readOnly: 'true'` the boolean, …
     *
     * @param array<array-key, mixed> $document
     * @return array<array-key, mixed>
     */
    private function diagnose(array $document, ?string $sourceFile): array
    {
        $errors = [];
        ['findings' => $findings, 'repairs' => $repairs] = SpecDiagnostics::inspect(
            document: $document,
            file: $sourceFile ?? '',
            assumedVersion: $this->run->rootOpenApiVersion(),
            allowBacktrackingPatterns: $this->config->allowBacktrackingPatterns,
        );
        foreach ($findings as $finding) {
            if ($finding['severity'] === SpecDiagnostics::ERROR) {
                $errors[] = $finding['message'];

                continue;
            }
            $this->specWarnings[$finding['message']] = true;
        }
        if ($errors !== []) {
            throw new RuntimeException(implode("\n", $errors));
        }

        return SpecDiagnostics::repaired(document: $document, repairs: $repairs);
    }

    /**
     * `oneOf: [{oneOf: [$ref Square, $ref Hexagon], discriminator}, {type: null}]` — a discriminated
     * union made nullable by wrapping it — is the union with `null` beside its members, the spelling
     * `oneOf: [$ref Square, $ref Hexagon, {type: null}], discriminator` that every mode dispatches on.
     * Wrapped, the discriminator sat one level down where no mode looked: the property was typed
     * `Square|Hexagon|null`, Symfony and yii3 built the first member for every payload, and laravel
     * could not build it at all.
     *
     * @param array<string, mixed> $openApi
     * @return array<string, mixed>
     */
    private function flattenNullableDiscriminatedUnions(array $openApi): array
    {
        $schemas = $openApi['components']['schemas'] ?? null;
        if (!is_array($schemas)) {
            return $openApi;
        }
        foreach ($schemas as $schemaName => $schema) {
            if (is_array($schema)) {
                $schemas[$schemaName] = $this->withNullableDiscriminatedUnionsFlattened(schema: $schema, components: $openApi['components']['schemas'], depth: 0);
            }
        }
        $openApi['components']['schemas'] = $schemas;

        return $openApi;
    }

    /**
     * @param array<mixed> $schema
     * @param array<mixed> $components
     * @return array<mixed>
     */
    private function withNullableDiscriminatedUnionsFlattened(array $schema, array $components, int $depth): array
    {
        if ($depth >= self::SHAPE_PROBE_DEPTH) {
            return $schema;
        }
        // An inline object is a class wherever it is written — a `oneOf` / `anyOf` / `allOf` branch, a
        // list item, a tuple slot, a map value — and its properties are walked like a component's. The
        // walk followed `properties` alone, so a wrapped union one branch down kept its wrapper and lost
        // its discriminator: symfony built the first member, laravel built every tag as the first one.
        $schema = $this->withInlineSubschemasMapped(
            schema: $schema,
            map: fn(array $subschema, string $segment): array => $this->withNullableDiscriminatedUnionsFlattened(schema: $subschema, components: $components, depth: $depth + 1),
        );
        if (!is_array($schema['properties'] ?? null)) {
            return $schema;
        }
        foreach ($schema['properties'] as $propertyName => $property) {
            if (is_array($property)) {
                $schema['properties'][$propertyName] = $this->withNullableDiscriminatedUnionsFlattened(
                    schema: $this->nullableDiscriminatedUnionFlattened($property, $components),
                    components: $components,
                    depth: $depth + 1,
                );
            }
        }

        return $schema;
    }

    /**
     * @param array<mixed> $property
     * @param array<mixed> $components
     * @return array<mixed>
     */
    private function nullableDiscriminatedUnionFlattened(array $property, array $components): array
    {
        $keywords = array_values(array_intersect(['oneOf', 'anyOf'], array_keys($property)));
        if (count($keywords) !== 1 || array_key_exists('discriminator', $property) || !is_array($property[$keywords[0]])) {
            return $property;
        }
        $union = null;
        $nullBranches = 0;
        foreach ($property[$keywords[0]] as $branch) {
            if (!is_array($branch)) {
                return $property;
            }
            /** @var array<string, mixed> $branch */
            if (array_keys($branch) === ['type'] && SchemaBranches::isNullUnionBranch($this->schemaClassifier, $branch)) {
                ++$nullBranches;

                continue;
            }
            if ($union !== null || !$this->isHoistableDiscriminatedUnion($branch) || $this->discriminatedUnionAdmitsNull($branch, $components)) {
                return $property;
            }
            $union = $branch;
        }
        if ($union === null || $nullBranches === 0) {
            return $property;
        }
        $innerKeyword = array_key_exists('oneOf', $union) ? 'oneOf' : 'anyOf';
        $flattened = [];
        foreach ($property as $keyword => $value) {
            if ($keyword !== $keywords[0]) {
                $flattened[$keyword] = $value;
            }
        }
        foreach ($union as $keyword => $value) {
            if ($keyword !== $innerKeyword && !array_key_exists($keyword, $flattened)) {
                $flattened[$keyword] = $value;
            }
        }
        $flattened[$innerKeyword] = [...$union[$innerKeyword], ['type' => 'null']];

        return $flattened;
    }

    /**
     * Whether a member of a discriminated union admits `null` itself — then `null` beside the union is
     * not the extra value it is otherwise, and the wrapper is left as written.
     *
     * @param array<mixed> $union
     * @param array<mixed> $components
     */
    private function discriminatedUnionAdmitsNull(array $union, array $components): bool
    {
        foreach ($union['oneOf'] ?? $union['anyOf'] ?? [] as $member) {
            $ref = is_array($member) ? ($member['$ref'] ?? null) : null;
            if (!is_string($ref)) {
                continue;
            }
            if (!str_starts_with($ref, '#/components/schemas/')) {
                return true;
            }
            $definition = $components[SchemaNames::componentNameInPointer($ref)] ?? null;
            if (!is_array($definition) || $this->schemaClassifier->componentAdmitsNull($definition)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `oneOf` or `anyOf` of `$ref`s alone, a discriminator naming its property, and nothing else beside
     * them but annotations and what a component union may carry as well: `type: object` (every member
     * is one), and `properties` / `required` of its own. With `type: object` beside it the union stayed
     * inline: symfony built a member by guessing and refused a valid `mail` as the wrong class, and
     * yii3 counted both members as a match. The component spelling checks the rest.
     *
     * @param array<mixed> $property
     */
    private function isHoistableDiscriminatedUnion(array $property): bool
    {
        if (!is_string($property['discriminator']['propertyName'] ?? null)) {
            return false;
        }
        $keywords = array_values(array_intersect(['oneOf', 'anyOf'], array_keys($property)));
        if (count($keywords) !== 1 || !is_array($property[$keywords[0]]) || $property[$keywords[0]] === []) {
            return false;
        }
        foreach ($property[$keywords[0]] as $member) {
            if (!SchemaBranches::isAnnotatedReference($this->schemaClassifier, $member)) {
                return false;
            }
        }

        if (array_key_exists('type', $property) && $property['type'] !== 'object') {
            return false;
        }

        return array_diff(array_keys($property), [$keywords[0], 'discriminator', 'type', 'properties', 'required', ...self::HOISTED_UNION_ANNOTATIONS]) === [];
    }

    /**
     * The schema with each INLINE subschema an object can sit in — a `oneOf` / `anyOf` / `allOf` branch,
     * `items`, a `prefixItems` slot, an `additionalProperties` schema — passed through `$map` with the
     * path segment it sits at (`oneOf0`, `items`, `prefixItems1`, `additionalProperties`). A bare `$ref`
     * is left alone: the component it names is walked as a component. A `$ref` with `properties` beside
     * it is mapped like an inline object — those properties are its own, as they are on a direct property
     * (`{$ref: Base, properties: {…}}`), which the property walk already follows: as a union branch, a
     * list item or a map value it was skipped, and a discriminated union on one of its properties was
     * never hoisted — symfony built its first member.
     *
     * @param array<mixed> $schema
     * @param callable(array<mixed>, string): array<mixed> $map
     * @return array<mixed>
     */
    private function withInlineSubschemasMapped(array $schema, callable $map): array
    {
        $inline = static fn(mixed $subschema): bool => is_array($subschema)
            && (!array_key_exists('$ref', $subschema) || is_array($subschema['properties'] ?? null));
        foreach (['oneOf', 'anyOf', 'allOf', 'prefixItems'] as $listKey) {
            if (!is_array($schema[$listKey] ?? null)) {
                continue;
            }
            $mapped = [];
            foreach ($schema[$listKey] as $index => $subschema) {
                $mapped[$index] = $inline($subschema) ? $map($subschema, $listKey . $index) : $subschema;
            }
            $schema[$listKey] = $mapped;
        }
        foreach (['items', 'additionalProperties'] as $schemaKey) {
            if ($inline($schema[$schemaKey] ?? null)) {
                $schema[$schemaKey] = $map($schema[$schemaKey], $schemaKey);
            }
        }

        return $schema;
    }

    /**
     * A discriminated union written inline on a property — a component's, or an inline object's — in the
     * two modes that need a TYPE to carry the discriminator:
     * made a component of its own — `<Schema><Property>` — and referenced, so it takes exactly the path
     * the component spelling takes.
     *
     * Symfony's serializer reads a discriminator only from `#[DiscriminatorMap]` on the type it builds,
     * and under `#[MapRequestPayload]` (`collect_denormalization_errors`) a `Circle|Oval` property was
     * built as the FIRST member every time, its failures collected rather than thrown: a valid `oval`
     * was a 422. The yii3 hydrator likewise built the first member, so a valid `oval` was refused and
     * `{}` passed. The component spelling worked in both. Only a union of plain references moves: a
     * member written inline, or a `nullable` beside the union, keeps the property as it was.
     *
     * @param array<string, mixed> $openApi
     * @return array<string, mixed>
     */
    private function hoistInlineDiscriminatedUnions(array $openApi): array
    {
        $schemas = $openApi['components']['schemas'] ?? null;
        if (!in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true) || !is_array($schemas)) {
            return $openApi;
        }

        $takenClassNames = [];
        foreach (array_keys($schemas) as $schemaName) {
            $takenClassNames[strtolower(SchemaNames::schemaClassName((string)$schemaName))] = true;
        }
        $hoisted = [];
        // symfony alone reads the tag through a type: its serializer builds a class only through the
        // `#[DiscriminatorMap]` of an interface, so a union of classes beside a value is split wherever
        // it is a type — a component, a property. yii3 picks the member by the tag itself.
        $splitsValueUnions = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY;
        foreach ($schemas as $schemaName => $schema) {
            if (!is_array($schema)) {
                continue;
            }
            $valueUnion = $splitsValueUnions ? $this->discriminatedValueUnionSplit($schema) : null;
            if ($valueUnion !== null) {
                $name = $this->hoistedUnionName(union: $valueUnion, segments: [(string)$schemaName, 'members'], takenClassNames: $takenClassNames, hoisted: $hoisted);
                $schemas[$schemaName] = self::valueUnionBesideHoisted(property: $schema, hoistedRef: '#/components/schemas/' . $name);

                continue;
            }
            $schemas[$schemaName] = $this->withDiscriminatedUnionsHoisted(
                schema: $schema,
                segments: [(string)$schemaName],
                takenClassNames: $takenClassNames,
                hoisted: $hoisted,
                splitsValueUnions: $splitsValueUnions,
            );
        }
        $openApi['components']['schemas'] = $schemas + $hoisted;

        return $openApi;
    }

    /**
     * The walk under one schema: its properties and its composition branches, at any depth — an inline
     * object's property is a class's property as much as a component's is. The schema itself is never replaced: a component that IS a
     * union already has the component spelling, and so does a union that IS a list item or a map value:
     * there the inline spelling is the one each mode already checks item by item. An inline object as
     * the item or the value is walked like any other — its properties are a class's.
     *
     * @param array<mixed> $schema
     * @param list<string> $segments the path so far, spelled into the hoisted name
     * @param array<string, true> $takenClassNames
     * @param array<string, array<mixed>> $hoisted
     * @return array<mixed>
     */
    private function withDiscriminatedUnionsHoisted(array $schema, array $segments, array &$takenClassNames, array &$hoisted, bool $splitsValueUnions): array
    {
        // An inline object written as a `oneOf` / `anyOf` / `allOf` branch, a list item or a map value
        // is a class too, and its properties are that class's: a discriminated union there was left
        // inline, and symfony built its first member while yii3 checked the first member's tag.
        $schema = $this->withInlineSubschemasMapped(
            schema: $schema,
            map: function (array $subschema, string $segment) use ($segments, &$takenClassNames, &$hoisted, $splitsValueUnions): array {
                return $this->withDiscriminatedUnionsHoisted(
                    schema: $subschema,
                    segments: [...$segments, $segment],
                    takenClassNames: $takenClassNames,
                    hoisted: $hoisted,
                    splitsValueUnions: $splitsValueUnions,
                );
            },
        );
        if (!is_array($schema['properties'] ?? null)) {
            return $schema;
        }

        foreach ($schema['properties'] as $propertyName => $property) {
            if (!is_array($property)) {
                continue;
            }
            $propertySegments = [...$segments, (string)$propertyName];
            // `null` beside the members — `oneOf: [$ref Square, $ref Hexagon, {type: null}]`, or 3.0's
            // `nullable: true` — is the hoisted union, made nullable where it is referenced.
            [$withoutNull, $nullable] = $this->discriminatedUnionWithoutNull($property);
            $valueUnion = $splitsValueUnions ? $this->discriminatedValueUnionSplit($property) : null;
            if ($valueUnion !== null) {
                $name = $this->hoistedUnionName(union: $valueUnion, segments: $propertySegments, takenClassNames: $takenClassNames, hoisted: $hoisted);
                $schema['properties'][$propertyName] = self::valueUnionBesideHoisted(property: $property, hoistedRef: '#/components/schemas/' . $name);
                continue;
            }
            if (!$this->isHoistableDiscriminatedUnion($withoutNull)) {
                $schema['properties'][$propertyName] = $this->withDiscriminatedUnionsHoisted(
                    schema: $property,
                    segments: $propertySegments,
                    takenClassNames: $takenClassNames,
                    hoisted: $hoisted,
                    splitsValueUnions: $splitsValueUnions,
                );
                continue;
            }

            $union = [];
            $annotations = [];
            foreach ($withoutNull as $keyword => $value) {
                if (in_array($keyword, self::HOISTED_UNION_ANNOTATIONS, true)) {
                    $annotations[$keyword] = $value;
                } else {
                    $union[$keyword] = $value;
                }
            }
            $name = $this->hoistedUnionName(union: $union, segments: $propertySegments, takenClassNames: $takenClassNames, hoisted: $hoisted);
            $reference = $nullable
                ? ['oneOf' => [['$ref' => '#/components/schemas/' . $name], ['type' => 'null']]]
                : ['$ref' => '#/components/schemas/' . $name];
            $schema['properties'][$propertyName] = $reference + $annotations;
        }

        return $schema;
    }

    /**
     * The component a hoisted union is: the one hoisted already for the same union, or a new one named after
     * its path. The same union hoisted twice would be two interfaces over the same members, and a member of
     * two discriminated unions has no single base to implement: the second one was written with no members
     * at all. One union, one type.
     *
     * @param array<mixed> $union
     * @param list<string> $segments
     * @param array<string, true> $takenClassNames
     * @param array<string, array<mixed>> $hoisted
     */
    private function hoistedUnionName(array $union, array $segments, array &$takenClassNames, array &$hoisted): string
    {
        ksort($union);
        $name = array_search($union, $hoisted, true);
        if (is_string($name)) {
            return $name;
        }
        $name = $this->hoistedSchemaName(
            pointer: '#/components/schemas/' . implode('/', $segments),
            segments: $segments,
            takenClassNames: $takenClassNames,
        );
        $takenClassNames[strtolower(SchemaNames::schemaClassName($name))] = true;
        $hoisted[$name] = $union;

        return $name;
    }

    /**
     * symfony: a discriminated union whose `$ref` members stand beside VALUE members — `oneOf: [$ref Kitten,
     * $ref Hound, {type: string}]`, a `null` among them or not — split in two: the members with the
     * discriminator, hoisted as a union of their own (an interface with `#[DiscriminatorMap]`), and the property
     * a union of that interface and the values, the discriminator gone from it. Typed `Hound|Kitten|string`, the
     * serializer built the first class in name order that took the object whatever its tag said, so
     * `{"kind": "Kitten", "meow": 1}` was a Hound — refused (5.4.0 previews) or passed with `meow` lost (5.3.15).
     * Typed `ProbeA|string`, the tag picks the class. The same check: an object is the interface's (its tag,
     * then the member it names), a value one of the value members, under the same `oneOf` / `anyOf`.
     *
     * Null when the union is not one: no value member, no `$ref` member, a member that is neither (written
     * inline, composed), or a `mapping` naming a schema the union does not list. A `mapping` that names one
     * schema by two tags splits as well: the member writes the tag it holds (`writeOpenApiTag`), not the map's.
     * Otherwise the union to hoist: the `$ref` members and the discriminator — see
     * {@see valueUnionBesideHoisted()} for the property. A component is split the same way: the component is
     * then the union of the interface and the values.
     *
     * @param array<mixed> $property
     * @return array<string, mixed>|null
     */
    private function discriminatedValueUnionSplit(array $property): ?array
    {
        $discriminator = $property['discriminator'] ?? null;
        $keywords = array_values(array_intersect(['oneOf', 'anyOf'], array_keys($property)));
        if (!is_array($discriminator) || !is_string($discriminator['propertyName'] ?? null) || count($keywords) !== 1 || !is_array($property[$keywords[0]])) {
            return null;
        }
        $refs = [];
        $values = 0;
        foreach ($property[$keywords[0]] as $member) {
            if (SchemaBranches::isAnnotatedReference($this->schemaClassifier, $member)) {
                $refs[] = $member;
            } elseif (!NestedContainerValidation::admitsNoObject($member)) {
                return null;
            } elseif ($member !== ['type' => 'null']) {
                $values++;
            }
        }
        if ($refs === [] || $values === 0) {
            return null;
        }
        $mapping = $discriminator['mapping'] ?? [];
        if (!is_array($mapping)) {
            return null;
        }
        $named = array_column($refs, '$ref');
        foreach ($mapping as $mapped) {
            if (!is_string($mapped) || !in_array($mapped, $named, true)) {
                return null;
            }
        }

        return [$keywords[0] => $refs, 'discriminator' => $discriminator];
    }

    /**
     * The property of a split value union ({@see discriminatedValueUnionSplit()}): the interface hoisted where
     * its first class stood, the value members where they were, the discriminator gone — the interface
     * carries it — and every other keyword as written.
     *
     * @param array<mixed> $property
     * @return array<mixed>
     */
    private static function valueUnionBesideHoisted(array $property, string $hoistedRef): array
    {
        $beside = [];
        foreach ($property as $keyword => $value) {
            if ($keyword === 'discriminator') {
                continue;
            }
            if (!in_array($keyword, ['oneOf', 'anyOf'], true) || !is_array($value)) {
                $beside[$keyword] = $value;

                continue;
            }
            $members = [];
            foreach ($value as $member) {
                if (NestedContainerValidation::admitsNoObject($member)) {
                    $members[] = $member;
                } elseif (!in_array(['$ref' => $hoistedRef], $members, true)) {
                    $members[] = ['$ref' => $hoistedRef];
                }
            }
            $beside[$keyword] = $members;
        }

        return $beside;
    }

    /**
     * The name a hoisted pointer takes: its path spelled as a class (`PetPropertiesName`), or the next
     * free suffix when that class exists. A path deep enough spells a name past what a file system
     * takes as a file name (255 bytes) — twenty-odd `properties/a` levels — so a long one is cut and
     * told apart from its neighbours by a checksum of the pointer.
     *
     * @param list<string> $segments
     * @param array<string, true> $takenClassNames lower-cased class names already in use
     */
    private function hoistedSchemaName(string $pointer, array $segments, array $takenClassNames): string
    {
        $base = implode(separator: '', array: array_map(
            callback: static fn(string $segment): string => $segment === ''
                ? 'Empty'
                : ucfirst((string)preg_replace('/[^A-Za-z0-9]+/', '', $segment)),
            array: $segments,
        ));
        if ($base === '') {
            $base = 'Pointed';
        }
        if (strlen($base) > self::HOISTED_NAME_MAX_LENGTH) {
            $base = substr($base, 0, self::HOISTED_NAME_MAX_LENGTH - 10) . sprintf('%010u', crc32($pointer));
        }
        $name = $base;
        $suffix = 2;
        while (array_key_exists(strtolower(SchemaNames::schemaClassName($name)), $takenClassNames)) {
            $name = $base . $suffix++;
        }

        return $name;
    }

    /**
     * A discriminated union with its `null` taken out — the `{type: null}` members and a `nullable: true`
     * beside it — and whether there was one. Anything else comes back as it was, with `false`.
     *
     * @param array<mixed> $property
     * @return array{0: array<mixed>, 1: bool}
     */
    private function discriminatedUnionWithoutNull(array $property): array
    {
        $keywords = array_values(array_intersect(['oneOf', 'anyOf'], array_keys($property)));
        if (!is_string($property['discriminator']['propertyName'] ?? null) || count($keywords) !== 1 || !is_array($property[$keywords[0]])) {
            return [$property, false];
        }
        $nullable = false;
        $members = [];
        foreach ($property[$keywords[0]] as $member) {
            if (is_array($member) && array_keys($member) === ['type'] && $member['type'] === 'null') {
                $nullable = true;

                continue;
            }
            $members[] = $member;
        }
        $withoutNull = [];
        foreach ($property as $keyword => $value) {
            if ($keyword === 'nullable' && $value === true) {
                $nullable = true;

                continue;
            }
            // The normalizer's mark on that `nullable` ({@see SchemaNormalizer::HONOURED_NULLABLE}) goes with it.
            if ($keyword === SchemaNormalizer::HONOURED_NULLABLE) {
                continue;
            }
            $withoutNull[$keyword] = $keyword === $keywords[0] ? $members : $value;
        }

        return $nullable && $members !== [] ? [$withoutNull, true] : [$property, false];
    }

    /**
     * Folds JSON Schema's `$defs` (2019-09/2020-12) into OpenAPI's `components.schemas`:
     * every root-level `$defs` entry is copied into `components.schemas` (an existing
     * component of the same name wins) and every `#/$defs/X` pointer (local `#/$defs/X`
     * OR external `file.yaml#/$defs/X`) is rewritten to the `#/components/schemas/X` form.
     * The rest of the generator resolves only `#/components/schemas/`, so it then handles
     * `$defs`-based specs unchanged. Applied to the root document AND each external file
     * (see externalSchemasOf), so cross-file `$defs` references resolve too.
     *
     * Not folded: subschema-LOCAL `$defs` (e.g. `#/components/schemas/Foo/$defs/Bar`) —
     * rare; prefer `components.schemas` for shared types.
     *
     * @param array<string, mixed> $openApi
     * @return array<string, mixed>
     */
    private function foldJsonSchemaDefs(array $openApi): array
    {
        $defs = $openApi['$defs'] ?? null;
        $hasDefs = is_array($defs) && $defs !== [];

        if ($hasDefs) {
            $components = is_array($openApi['components'] ?? null) ? $openApi['components'] : [];
            $schemas = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
            foreach ($defs as $name => $schema) {
                if (is_string($name) && !array_key_exists($name, $schemas)) {
                    $schemas[$name] = $schema;
                }
            }
            $components['schemas'] = $schemas;
            $openApi['components'] = $components;
            $openApi = array_diff_key($openApi, ['$defs' => true]);
        }

        $rewritten = $this->rewriteDefsRefs($openApi);

        return is_array($rewritten) ? $rewritten : $openApi;
    }

    /**
     * Recursively rewrites every `$ref` pointer containing `#/$defs/` (local or
     * external-file) to the `#/components/schemas/` form. Subschema-local `$defs`
     * pointers (`.../Foo/$defs/Bar`, no leading `#/`) are intentionally left untouched.
     * Other keys/values are returned unchanged.
     *
     * The value of `enum`, `const`, `default`, `example` and `examples` is DATA: a `{"$ref": …}` in
     * it is a value a payload must equal, and rewritten it named a pointer no payload ever sends —
     * `enum: [{$ref: '#/$defs/a'}]` refused the very object it lists. Below a map of NAMES
     * (`properties`, `$defs`, …) a key spelled `enum` is a property name, and its value a schema.
     */
    private function rewriteDefsRefs(mixed $node, bool $namesKeys = false): mixed
    {
        if (!is_array($node)) {
            return $node;
        }

        $result = [];
        foreach ($node as $key => $value) {
            if (!$namesKeys && in_array($key, SchemaNormalizer::DATA_VALUED_KEYWORDS, true)) {
                $result[$key] = $value;
                continue;
            }
            if (!$namesKeys && $key === '$ref' && is_string($value)) {
                $value = $this->decodeRefFragment($value);
                $result[$key] = str_contains($value, '#/$defs/')
                    ? str_replace('#/$defs/', '#/components/schemas/', $value)
                    : $value;
                continue;
            }
            $result[$key] = $this->rewriteDefsRefs(
                node: $value,
                namesKeys: !$namesKeys && in_array($key, self::NAME_KEYED_KEYWORDS, true),
            );
        }

        return $result;
    }

    /**
     * A `$ref` fragment is a URI fragment, so its JSON pointer arrives percent-encoded (RFC 6901 §6):
     * `#/components/schemas/Big%20Cat` names `Big Cat`. Read as written, it named nothing.
     */
    private function decodeRefFragment(string $ref): string
    {
        $hash = strpos($ref, '#');
        if ($hash === false || !str_contains($ref, '%')) {
            return $ref;
        }

        return substr($ref, 0, $hash + 1) . rawurldecode(substr($ref, $hash + 1));
    }

    /**
     * A `$ref` that points INSIDE a component — `#/components/schemas/Pet/properties/name` — names a
     * schema no class is written for. It read as a class named `Pet/properties/name` and stopped
     * generation as unresolvable. Each such schema becomes a component of its own, named after its
     * path (`PetPropertiesName`), and every reference to it is rewritten there; references to one place
     * stay one component. A boolean component — `true`, the schema everything satisfies, `false`, the
     * one nothing does — is written in an object spelling the readers know — see
     * `booleanSchemaAsObject()`.
     *
     * @param array<string, mixed> $openApi
     * @return array<string, mixed>
     */
    private function hoistComponentSubschemas(array $openApi): array
    {
        $schemas = $openApi['components']['schemas'] ?? null;
        if (!is_array($schemas)) {
            return $openApi;
        }
        foreach ($schemas as $name => $schema) {
            if (is_bool($schema)) {
                $schemas[$name] = self::booleanSchemaAsObject($schema);
            }
        }
        $openApi['components']['schemas'] = $schemas;

        $prefix = '#/components/schemas/';
        $hoisted = [];
        // A hoisted schema may point inside another component in turn; a few rounds reach the end.
        for ($round = 0; $round < 8; $round++) {
            $pointers = [];
            $this->collectComponentSubschemaPointers(node: $openApi, prefix: $prefix, pointers: $pointers);
            $fresh = array_diff_key($pointers, $hoisted);
            if ($fresh === []) {
                break;
            }
            // A component named like a number (`"123"`) is an integer key here.
            /** @var array<array-key, mixed> $schemas */
            $schemas = $openApi['components']['schemas'];
            // A name is taken when its CLASS is: `widgetPropertiesInner` and `WidgetPropertiesInner`
            // are one class, and a pointer that took the second beside the first stopped generation.
            $takenClassNames = [];
            foreach (array_keys($schemas) as $schemaName) {
                $takenClassNames[strtolower(SchemaNames::schemaClassName((string)$schemaName))] = true;
            }
            /** @var array<string, array<mixed>> $copies */
            $copies = [];
            foreach (array_keys($fresh) as $pointer) {
                $segments = self::componentPointerSegments($pointer, $prefix);
                $node = $schemas;
                foreach ($segments as $segment) {
                    if (!is_array($node) || !array_key_exists($segment, $node)) {
                        $node = null;
                        break;
                    }
                    $node = $node[$segment];
                }
                if (is_bool($node)) {
                    $node = self::booleanSchemaAsObject($node);
                }
                if (!is_array($node)) {
                    $hoisted[$pointer] = null;
                    continue;
                }
                $name = $this->hoistedSchemaName(pointer: $pointer, segments: $segments, takenClassNames: $takenClassNames);
                $takenClassNames[strtolower(SchemaNames::schemaClassName($name))] = true;
                $copies[$pointer] = $this->withoutReservedKeywords(schema: $node, ref: $pointer);
                $hoisted[$pointer] = $name;
            }
            $renames = array_filter($hoisted, is_string(...));
            foreach ($copies as $pointer => $node) {
                $schemas[$renames[$pointer]] = $this->referenceHoistedDescendants(
                    node: $node,
                    pointer: $pointer,
                    prefix: $prefix,
                    renames: $renames,
                );
            }
            $openApi['components']['schemas'] = $schemas;
            $rewritten = $this->rewriteComponentSubschemaPointers(node: $openApi, prefix: $prefix, renames: $renames);
            $openApi = is_array($rewritten) ? $rewritten : $openApi;
        }

        return $openApi;
    }

    /**
     * @param array<string, string> $renames
     */
    private function rewriteComponentSubschemaPointers(mixed $node, string $prefix, array $renames): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value) && array_key_exists($value, $renames)) {
                $node[$key] = $prefix . $renames[$value];
                continue;
            }
            if (is_array($value)) {
                $node[$key] = $this->rewriteComponentSubschemaPointers(node: $value, prefix: $prefix, renames: $renames);
            }
        }

        return $node;
    }

    /**
     * A hoisted schema is a copy of the subtree it points at. A schema below it that another pointer
     * names is that pointer's component already, so the copy refers to it instead of carrying a second
     * copy — with its own set of classes. Copied whole, N pointers down one chain of depth D wrote
     * N·D classes from a document of D + N lines. The nearest such schema is replaced first; one below
     * it is inside that component already, and its path no longer leads anywhere here.
     *
     * Only a schema position is replaced: a pointer at a `properties` map is hoisted as written, but
     * putting a `$ref` in place of the map would empty the object that holds it.
     *
     * @param array<mixed> $node
     * @param array<string, string> $renames pointer => hoisted component name
     * @return array<mixed>
     */
    private function referenceHoistedDescendants(array $node, string $pointer, string $prefix, array $renames): array
    {
        $descendants = array_filter(
            array: array_keys($renames),
            callback: static fn(string $candidate): bool => str_starts_with($candidate, $pointer . '/'),
        );
        usort($descendants, static fn(string $left, string $right): int => strlen($left) <=> strlen($right));
        $depth = count(self::componentPointerSegments($pointer, $prefix));
        foreach ($descendants as $descendant) {
            $segments = self::componentPointerSegments($descendant, $prefix);
            if (!self::isSchemaPosition($segments)) {
                continue;
            }
            $node = self::replacedAtPath(
                node: $node,
                path: array_slice($segments, $depth),
                replacement: ['$ref' => $prefix . $renames[$descendant]],
            ) ?? $node;
        }

        return $node;
    }

    /**
     * `$node` with the value at `$path` replaced, or null when the path does not lead there.
     *
     * @param array<mixed> $node
     * @param list<string> $path
     * @param array<string, string> $replacement
     * @return array<mixed>|null
     */
    private static function replacedAtPath(array $node, array $path, array $replacement): ?array
    {
        $segment = $path[0] ?? null;
        if ($segment === null || !array_key_exists($segment, $node)) {
            return null;
        }
        $rest = array_slice($path, 1);
        if ($rest === []) {
            $node[$segment] = $replacement;

            return $node;
        }
        $child = $node[$segment];
        if (!is_array($child)) {
            return null;
        }
        $replaced = self::replacedAtPath(node: $child, path: $rest, replacement: $replacement);
        if ($replaced === null) {
            return null;
        }
        $node[$segment] = $replaced;

        return $node;
    }

    /**
     * Whether a component path (`Pet`, `properties`, `name`) ends at a schema rather than at a keyword's
     * map or list of schemas, read from the component down.
     *
     * @param list<string> $segments
     */
    private static function isSchemaPosition(array $segments): bool
    {
        $count = count($segments);
        $position = 1;
        while ($position < $count) {
            $keyword = $segments[$position];
            $next = $segments[$position + 1] ?? null;
            $indexed = $next !== null && ctype_digit($next);
            // `items` holds one schema, or — the draft-4 tuple form — a list of them.
            if ($keyword === 'items' && $indexed) {
                $position += 2;
                continue;
            }
            if (in_array($keyword, self::SCHEMA_LIST_KEYWORDS, true)) {
                if (!$indexed) {
                    return false;
                }
                $position += 2;
                continue;
            }
            if (in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true)) {
                if ($next === null) {
                    return false;
                }
                $position += 2;
                continue;
            }
            if (!in_array($keyword, self::SCHEMA_VALUED_KEYWORDS, true)) {
                return false;
            }
            $position++;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function componentPointerSegments(string $pointer, string $prefix): array
    {
        return array_map(
            callback: static fn(string $segment): string => str_replace(['~1', '~0'], ['/', '~'], $segment),
            array: explode('/', substr($pointer, strlen($prefix))),
        );
    }

    /**
     * @param array<string, true> $pointers
     */
    private function collectComponentSubschemaPointers(mixed $node, string $prefix, array &$pointers): void
    {
        if (!is_array($node)) {
            return;
        }
        $ref = $node['$ref'] ?? null;
        if (is_string($ref) && str_starts_with($ref, $prefix) && str_contains(substr($ref, strlen($prefix)), '/')) {
            $pointers[$ref] = true;
        }
        foreach ($node as $value) {
            if (is_array($value)) {
                $this->collectComponentSubschemaPointers(node: $value, prefix: $prefix, pointers: $pointers);
            }
        }
    }

    /**
     * A boolean schema in an object spelling. `false` is `{not: {}}`. `true` is not `{}`: an empty
     * component is how a document names a free-form OBJECT here, and keeps a class — so it is
     * `{not: {not: {}}}`, which admits every value and, asserting something, is a value of any type
     * with no class of its own.
     *
     * @return array<string, mixed>
     */
    private static function booleanSchemaAsObject(bool $schema): array
    {
        return $schema ? ['not' => ['not' => []]] : ['not' => []];
    }

    /**
     * The document in the canonical spelling of `SchemaNormalizer` — the same schema written one way
     * whatever wrapper the document put around it — under the rules the generator already reads alike
     * (`SchemaNormalizer::GENERATION_RULES`). A referenced file without an `openapi` field is read as the
     * root document's version.
     *
     * @param array<array-key, mixed> $document
     * @return array<array-key, mixed>
     */
    private function normalizedDocument(array $document, ?string $sourceFile): array
    {
        // An alias chain is followed into the files the document reads (rule 5): the normalizer reads their
        // components as they are generated — normalized, read once — by the file a `$ref` spells.
        $loader = $sourceFile === null ? null : function (string $file, ?string $reader) use ($sourceFile): ?array {
            // The normalizer names a file by its path from this document's directory, a directory too.
            $base = $reader === null ? $sourceFile : dirname($sourceFile) . DIRECTORY_SEPARATOR . $reader;
            try {
                $resolved = $this->resolveExternalSchemaPointer(ref: $file . '#/components/schemas/', currentSourceFile: $base);
            } catch (RuntimeException) {
                return null;
            }
            if ($resolved === null || in_array($resolved[0], $this->normalizingFiles, true)) {
                return null;
            }

            return ['components' => ['schemas' => $this->externalSchemasOf($resolved[0])]];
        };
        $this->normalizingFiles[] = $sourceFile ?? '';
        try {
            return (new SchemaNormalizer(rules: SchemaNormalizer::GENERATION_RULES, documentLoader: $loader))->normalize(document: $document, assumedVersion: $this->run->rootOpenApiVersion());
        } finally {
            array_pop($this->normalizingFiles);
        }
    }

    /**
     * Parse (once, cached) the components.schemas map of an external document.
     *
     * @return array<string, mixed>
     */
    public function externalSchemasOf(string $filePath): array
    {
        if (array_key_exists($filePath, $this->externalDocSchemas)) {
            return $this->externalDocSchemas[$filePath];
        }

        $data = $this->parseSpecFile(filePath: $filePath, referenced: true);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf('OpenAPI root must be an object/array in %s.', $filePath));
        }
        $this->assertReadsAsDocument(data: $data, filePath: $filePath);
        // Its anchor and `$id` references resolve against the file itself, as its pointers do.
        $data = (new SchemaResourceResolver())->resolve(document: $data, documentBase: $this->fileUri($filePath));
        // Fold this external document's own `$defs` into its components.schemas (and rewrite
        // its internal `#/$defs/` pointers) so cross-file `file#/$defs/X` references resolve.
        $data = $this->preparedDocument(document: $data, sourceFile: $filePath);
        $this->run->recordPreparedDocument(file: $filePath, document: $data);
        // Cached before its references are rewritten: a file they lead to may point back here, and
        // finds the components it declares.
        $this->externalDocuments[$filePath] = $data;
        $this->externalDocSchemas[$filePath] = $this->extractSchemas($data);

        $data = $this->rewriteSchemaPointers(document: $data, sourceFile: $filePath, isRootDocument: false);
        // The components given to pointers into this file meanwhile — its own, and those of files
        // that point back into it — are kept beside what it declares.
        $components = is_array($data['components'] ?? null) ? $data['components'] : [];
        $schemas = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
        foreach ($this->pointedSchemaComponents[$filePath] ?? [] as $name) {
            $schemas[$name] = $this->externalDocuments[$filePath]['components']['schemas'][$name] ?? null;
        }
        $components['schemas'] = $schemas;
        $data['components'] = $components;
        $this->externalDocuments[$filePath] = $data;

        return $this->externalDocSchemas[$filePath] = $this->extractSchemas($data);
    }

    /**
     * A referenced file is read only when it is a document a `$ref` may name (5.3.14): an OpenAPI
     * document, a JSON Schema document, or a file of schemas — {@see ReadableDocument}. The extension was the
     * only gate, so `config/secrets.yaml#/parameters` beside the spec copied a framework's parameters —
     * passwords, DSNs — into the generated classes as a schema's `default` and `enum`. What a refused file
     * holds is never printed.
     *
     * @param array<array-key, mixed> $data
     */
    private function assertReadsAsDocument(array $data, string $filePath): void
    {
        if (ReadableDocument::admits($data)) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Referenced file %s is neither an OpenAPI document nor a JSON Schema: its root names no `openapi` / `swagger` version, no JSON Schema or OpenAPI `$schema`, no `components`, `paths`, `$defs` or `definitions` of the kind, and it is no file of schemas (every key a schema keyword, no `default`, `example` or `const` on a schema of a `type` alone). A `$ref` may read only such files; add `$schema: https://json-schema.org/draft/2020-12/schema` (or put its schemas under `$defs`) if it is one.',
            $filePath,
        ));
    }

    /**
     * A schema `$ref` may address a file whole (`./Pet.yaml`, a JSON Schema document) or any place
     * in a document (`shapes.yaml#/Side`, `#/definitions/Corner`), not only a component. The rest of
     * the generator resolves `#/components/schemas/Name` and nothing else, and a reference in any
     * other spelling read as "no constraint": the property became `mixed`, every mode accepted
     * whatever arrived, and generation reported success — a missing file included.
     *
     * Each such target becomes a component of the document it lives in, ONCE (every reference to it
     * names the same class), and each reference is rewritten to point at it; a target that is not
     * there stops generation. Only references in SCHEMA positions are rewritten: a path item, a
     * parameter or a request body is referenced by file as well, and is not a schema.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function rewriteSchemaPointers(array $document, ?string $sourceFile, bool $isRootDocument): array
    {
        // A file read meanwhile is rewritten in a walk of its own; this one's lifts are kept apart.
        $outerLocal = $this->swapLocalPointedSchemas([]);
        $context = ['document' => $document, 'sourceFile' => $sourceFile, 'isRootDocument' => $isRootDocument];
        $rewritten = $this->rewriteDocumentSchemaPointers(node: $document, path: [], context: $context);
        $rewritten = is_array($rewritten) ? $rewritten : $document;

        $liftedSchemas = $this->swapLocalPointedSchemas($outerLocal);
        if ($liftedSchemas !== []) {
            $components = is_array($rewritten['components'] ?? null) ? $rewritten['components'] : [];
            $schemas = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
            foreach ($liftedSchemas as $lifted) {
                // A pointer at a schema that only named a component was spelled with that name: nothing lifted.
                if ($lifted['schema'] !== null) {
                    $schemas[$lifted['name']] = $lifted['schema'];
                }
            }
            $components['schemas'] = $schemas;
            $rewritten['components'] = $components;
        }
        $this->assertCompositionsFitBudget(document: $rewritten, sourceFile: $sourceFile);

        /** @var array<string, mixed> $rewritten */
        return $rewritten;
    }

    /**
     * Stops a document whose compositions read more schema than {@see CompositionSize::BUDGET} allows — a
     * diamond of `allOf` / `oneOf` / `if` members, each naming the next twice, that 30 lines deep held the
     * generator for hours (5.3.14).
     *
     * @param array<array-key, mixed> $document
     */
    private function assertCompositionsFitBudget(array $document, ?string $sourceFile): void
    {
        $schemas = $document['components']['schemas'] ?? null;
        if (!is_array($schemas)) {
            return;
        }
        $file = $this->countedFileKey($sourceFile);
        $this->compositionSizes ??= new CompositionSize($this->compositionTarget(...));
        $outerDocument = $this->countedDocuments[$file] ?? null;
        $this->countedDocuments[$file] = $document;
        try {
            $over = $this->compositionSizes->overBudget(file: $file, schemas: $schemas);
        } finally {
            $this->countedDocuments = $outerDocument === null
                ? array_diff_key($this->countedDocuments, [$file => true])
                : [...$this->countedDocuments, $file => $outerDocument];
        }
        if ($over === null) {
            return;
        }
        $place = ($sourceFile === null ? '' : basename($sourceFile)) . '#/components/schemas/' . strtr($over['component'], ['~' => '~0', '/' => '~1']);

        throw new RuntimeException($over['documentWide']
            ? sprintf(
                'The components of this document read more than %d schemas through their compositions (`allOf`, `anyOf`, `oneOf`, `not`, `if`/`then`/`else`, `patternProperties`, `propertyNames`, …) together, every file it reads included; %s took it past. Nothing was generated.',
                CompositionSize::DOCUMENT_BUDGET,
                $place,
            )
            : sprintf(
                '%s reads more than %d schemas through its compositions (`allOf`, `anyOf`, `oneOf`, `not`, `if`/`then`/`else`, `patternProperties`, `propertyNames`, …) — components that each name the next more than once? Nothing was generated.',
                $place,
                CompositionSize::BUDGET,
            ));
    }

    /**
     * The name a counted file goes by: the canonical path a `$ref` into it resolves to, `''` for an array.
     */
    private function countedFileKey(?string $sourceFile): string
    {
        if ($sourceFile === null) {
            return '';
        }
        $real = realpath($sourceFile);

        return $real === false ? $sourceFile : $this->canonicalSourceFile($real);
    }

    /**
     * Where a `$ref` read in `$file` leads, for {@see CompositionSize}: in this file or another, a component or
     * any place a JSON pointer names. A reference the generator would refuse (a file outside the tree, not
     * there, no document) is left to the generator, which says so where it reads it; null as well for an
     * anchor or a remote URI, which `SchemaResourceResolver` has resolved already.
     *
     * @return array{key: string, file: string, node: mixed, namesClass: bool}|null
     */
    private function compositionTarget(string $ref, string $file): ?array
    {
        $ref = $this->stripDocumentSelfPrefix($ref);
        $hash = strpos($ref, '#');
        $filePart = $hash === false ? $ref : substr($ref, 0, $hash);
        $pointer = $hash === false ? '' : substr($ref, $hash + 1);
        if (($pointer !== '' && !str_starts_with($pointer, '/')) || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $filePart) === 1) {
            return null;
        }
        if ($filePart !== '') {
            try {
                $resolved = $this->resolveExternalSchemaPointer(ref: $filePart . '#/components/schemas/', currentSourceFile: $file === '' ? null : $file);
            } catch (RuntimeException) {
                return null;
            }
            if ($resolved === null) {
                return null;
            }
            $file = $resolved[0];
        }
        $document = $this->countedDocuments[$file] ?? $this->externalDocuments[$file] ?? null;
        if ($document === null && $file !== '') {
            $this->externalSchemasOf($file);
            $document = $this->externalDocuments[$file] ?? null;
        }
        $segments = $pointer === '' ? [] : array_map(
            static fn(string $segment): string => str_replace(['~1', '~0'], ['/', '~'], rawurldecode($segment)),
            array_slice(explode('/', $pointer), 1),
        );
        $node = $document;
        foreach ($segments as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }
        // A whole file, a component, an entry of a root `$defs` is generated as a class of its own.
        $namesClass = $segments === []
            || (count($segments) === 3 && $segments[0] === 'components' && $segments[1] === 'schemas')
            || (count($segments) === 2 && in_array($segments[0], ['$defs', 'definitions'], true));

        return [
            'key' => $file . '#/' . implode('/', array_map(static fn(string $segment): string => strtr($segment, ['~' => '~0', '/' => '~1']), $segments)),
            'file' => $file,
            'node' => $node,
            'namesClass' => $namesClass,
        ];
    }

    /**
     * The walk outside schemas: a schema starts under `schema` (of a parameter, a header or a media
     * type), as a component of `components.schemas`, or as an entry of a root `$defs`/`definitions`.
     *
     * @param list<int|string> $path
     * @param array{document: array<string, mixed>, sourceFile: ?string, isRootDocument: bool} $context
     */
    private function rewriteDocumentSchemaPointers(mixed $node, array $path, array $context): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $result = [];
        foreach ($node as $key => $value) {
            $childPath = [...$path, $key];
            $isSchemaMap = $childPath === ['components', 'schemas']
                || $childPath === ['$defs']
                || $childPath === ['definitions'];
            if ($isSchemaMap && is_array($value)) {
                $schemas = [];
                foreach ($value as $name => $schema) {
                    $schemas[$name] = $this->rewriteSchemaNodePointers(node: $schema, context: $context);
                }
                $result[$key] = $schemas;
                continue;
            }
            // `schema` of a parameter, a header or a media type — not a component, a response, a
            // header or a path that happens to be called `schema`.
            $parentKey = $path === [] ? null : $path[array_key_last($path)];
            $namesObjects = (count($path) === 2 && $path[0] === 'components')
                || in_array($parentKey, ['paths', 'webhooks', 'responses', 'headers', 'content', 'callbacks', 'links', 'encoding'], true);
            if ($key === 'schema' && !$namesObjects) {
                $result[$key] = $this->rewriteSchemaNodePointers(node: $value, context: $context);
                continue;
            }
            if (in_array($key, ['example', 'examples'], true) || (is_string($key) && str_starts_with($key, 'x-'))) {
                $result[$key] = $value;
                continue;
            }
            $result[$key] = $this->rewriteDocumentSchemaPointers(node: $value, path: $childPath, context: $context);
        }

        return $result;
    }

    /**
     * The walk inside a schema, where every `$ref` names a schema — except under the keywords whose
     * value is data (`enum`, `default`, …) and in extensions.
     *
     * @param array{document: array<string, mixed>, sourceFile: ?string, isRootDocument: bool} $context
     */
    private function rewriteSchemaNodePointers(mixed $node, array $context, bool $namesKeys = false): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $result = [];
        foreach ($node as $key => $value) {
            if (!$namesKeys && (in_array($key, SchemaNormalizer::DATA_VALUED_KEYWORDS, true) || (is_string($key) && str_starts_with($key, 'x-')))) {
                $result[$key] = $value;
                continue;
            }
            if (!$namesKeys && $key === '$ref' && is_string($value)) {
                $result[$key] = $this->pointedSchemaReference(ref: $value, context: $context);
                continue;
            }
            if (!$namesKeys && $key === 'discriminator' && is_array($value) && is_array($value['mapping'] ?? null)) {
                $mapping = [];
                foreach ($value['mapping'] as $wireValue => $target) {
                    $isReference = is_string($target)
                        && (str_contains($target, '#') || preg_match('/\.(ya?ml|json)$/i', $target) === 1);
                    // A bare name is a component name, not a reference (OAS 3.1): written as the reference to that
                    // component of this document, which every reader of a mapping resolves — left bare, the run
                    // stopped at it ("must reference #/components/schemas/*").
                    $components = $context['document']['components']['schemas'] ?? null;
                    if (!$isReference && is_string($target) && is_array($components) && array_key_exists($target, $components)) {
                        $target = '#/components/schemas/' . str_replace(['~', '/'], ['~0', '~1'], $target);
                        $isReference = true;
                    }
                    $mapping[$wireValue] = $isReference ? $this->pointedSchemaReference(ref: $target, context: $context) : $target;
                }
                $value['mapping'] = $mapping;
                $result[$key] = $value;
                continue;
            }
            $result[$key] = $this->rewriteSchemaNodePointers(
                node: $value,
                context: $context,
                namesKeys: !$namesKeys && in_array($key, self::NAME_KEYED_KEYWORDS, true),
            );
        }

        return $result;
    }

    /**
     * The `$ref` in the spelling the generator resolves: a component pointer, in the same file.
     *
     * @param array{document: array<string, mixed>, sourceFile: ?string, isRootDocument: bool} $context
     */
    private function pointedSchemaReference(string $ref, array $context): string
    {
        $ref = $this->stripDocumentSelfPrefix($ref);
        $hash = strpos($ref, '#');
        $filePart = $hash === false ? $ref : substr($ref, 0, $hash);
        $pointer = $hash === false ? '' : rawurldecode(substr($ref, $hash + 1));

        // An anchor, a remote URI and a component are someone else's to resolve.
        $isAnchor = $pointer !== '' && !str_starts_with($pointer, '/');
        $isRemote = preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $filePart) === 1;
        // A pointer below a component of ANOTHER file (`other.yaml#/components/schemas/Gear/properties/o`) is
        // lifted like any other pointer there: left as written, no reader took it, and it was typed `mixed`.
        $namesAComponent = preg_match('#^/components/schemas/[^/]+$#', $pointer) === 1;
        if ($isAnchor || $isRemote || ($filePart === '' && str_starts_with($pointer, '/components/schemas/'))) {
            return $ref;
        }
        if ($namesAComponent) {
            return $this->rootedFilePart(filePart: $filePart, context: $context) . substr($ref, $hash);
        }

        if ($filePart === '') {
            if ($pointer === '' && $context['isRootDocument']) {
                // The whole OpenAPI document is not a schema; left as it was.
                return $ref;
            }
            if ($context['isRootDocument'] || $context['sourceFile'] === null) {
                return '#/components/schemas/' . $this->localPointedSchema(ref: $ref, pointer: $pointer, context: $context);
            }

            return '#/components/schemas/' . $this->pointedSchemaComponent(
                file: $context['sourceFile'],
                pointer: $pointer,
                ref: $ref,
            );
        }

        if ($context['sourceFile'] === null) {
            // A document given as an array names no directory its files could be read from.
            return $ref;
        }
        $resolved = $this->resolveExternalSchemaPointer(
            ref: $filePart . '#/components/schemas/',
            currentSourceFile: $context['sourceFile'],
            reportedRef: $ref,
        );
        if ($resolved === null) {
            return $ref;
        }

        return $this->rootedFilePart(filePart: $filePart, context: $context)
            . '#/components/schemas/'
            . $this->pointedSchemaComponent(file: $resolved[0], pointer: $pointer, ref: $this->writtenReference($ref));
    }

    /**
     * The file part of a schema `$ref` in a referenced document, spelled so that it names the same file
     * wherever the schema is read (5.4.0).
     *
     * A relative `$ref` is relative to the document it is written in. A schema of another document is read
     * outside it all the time — an inline `allOf` over it merges its members into a class of the root, a
     * union branch, a check spelled out where it is used — and every such reader resolved the reference
     * beside the document it was in instead: `place.yaml#/…` written in `common/shared.yaml` was looked up
     * beside the root ("Referenced OpenAPI file not found"), and a `place.yaml` there was READ in its stead.
     * So a referenced document's references are spelled by the file they name, the canonical absolute
     * path — a spelling no reading place changes — and {@see resolveExternalSchemaPointer()} looks that
     * spelling up here, judging the file as it would have judged the written one. The root document's own
     * references stay as written: they are read from its directory, the base every reader falls back to.
     *
     * @param array{document: array<string, mixed>, sourceFile: ?string, isRootDocument: bool} $context
     */
    private function rootedFilePart(string $filePart, array $context): string
    {
        $writtenIn = $context['sourceFile'];
        if ($writtenIn === null || $filePart === '' || array_key_exists($filePart, $this->rootedFileParts)) {
            return $filePart;
        }
        $trimmed = rtrim($filePart, '/');
        $effectivePart = preg_replace('/\.(dist|example|local|sample)$/i', '', $trimmed) ?? $trimmed;
        // A file that is no document is refused where it is read, by the message that names it as written.
        if (str_contains($trimmed, "\0") || !in_array(strtolower(pathinfo($effectivePart, PATHINFO_EXTENSION)), ['yaml', 'yml', 'json'], true)) {
            return $filePart;
        }
        $joined = dirname($writtenIn) . DIRECTORY_SEPARATOR . $trimmed;
        $real = realpath($joined);
        $file = $real === false ? false : $this->canonicalSourceFile($real);
        // A missing file keeps a spelling of its own, so it is still missing wherever it is read — never a
        // file of that name beside the reader.
        $rooted = SchemaNormalizer::rootedFilePart($file === false ? $joined : $file);
        $this->rootedFileParts[$rooted] ??= ['file' => $real === false ? false : $real, 'written' => $trimmed];

        return $rooted;
    }

    /**
     * A reference as its document wrote it, for a message: a rooted file part (`rootedFilePart()`) is
     * named as written — an absolute path of this machine is no part of what the document says.
     */
    public function writtenReference(string $ref): string
    {
        $hash = strpos($ref, '#');
        $rooted = $this->rootedFileParts[$hash === false ? $ref : substr($ref, 0, $hash)] ?? null;

        return $rooted === null ? $ref : $rooted['written'] . ($hash === false ? '' : substr($ref, $hash));
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public function resolveExternalSchemaPointer(string $ref, ?string $currentSourceFile, ?string $reportedRef = null): ?array
    {
        $reportedRef ??= $ref;
        if ($currentSourceFile === null || !str_contains($ref, '#/components/schemas/')) {
            return null;
        }

        [$filePart, $pointerPart] = explode('#', $ref, 2) + [1 => ''];
        $filePart = rtrim($filePart, '/');
        if ($filePart === '') {
            return null;
        }

        // A document names the files it reads, so it may name only documents: a `$ref` at any
        // other local file would have the generator read it into its output or its error message.
        $effectivePart = preg_replace('/\.(dist|example|local|sample)$/i', '', $filePart) ?? $filePart;
        if (!in_array(strtolower(pathinfo($effectivePart, PATHINFO_EXTENSION)), ['yaml', 'yml', 'json'], true)) {
            throw new RuntimeException(sprintf('Referenced file must be a .yaml, .yml or .json document: %s', $reportedRef));
        }

        $rooted = $this->rootedFileParts[$filePart] ?? null;
        if ($rooted !== null) {
            // Spelled by the file it names (`rootedFilePart()`): judged as the reference written there.
            $reportedRef = $this->writtenReference($reportedRef);
            $absoluteFile = $rooted['file'];
        } else {
            // A NUL byte names no file, and `realpath()` throws a ValueError at it.
            $absoluteFile = str_contains($filePart, "\0") ? false : realpath(dirname($currentSourceFile) . DIRECTORY_SEPARATOR . $filePart);
        }
        if ($absoluteFile === false) {
            throw new RuntimeException(sprintf('Referenced OpenAPI file not found: %s', str_replace("\0", '\0', $reportedRef)));
        }
        $this->assertReferenceReadable(ref: $reportedRef, realFile: $absoluteFile);

        return [$this->canonicalSourceFile($absoluteFile), '#' . $pointerPart];
    }

    /**
     * One name per file, whatever spelling reached it — see `$canonicalSourceFiles`.
     */
    public function canonicalSourceFile(string $realPath): string
    {
        $stat = @stat($realPath);
        // No inode (Windows reports 0): the path is all there is to go on.
        if ($stat === false || $stat['ino'] === 0) {
            return $realPath;
        }

        return $this->canonicalSourceFiles[$stat['dev'] . ':' . $stat['ino']] ??= $realPath;
    }

    /**
     * The document and the files beside it may be someone else's; the directories around them are the
     * user's. So a `$ref` reads below the root document's directory, or from a file a `--ref` maps —
     * the user named that one. `../secret/creds.yaml` used to be read like any neighbour, and its
     * schema's defaults and enums were copied into the generated class.
     *
     * `$realFile` is a `realpath()`, so a link inside the tree is judged by where it leads; the
     * containment is compared by inode, so a spelling in another case on a case-folding filesystem is
     * judged by the directory it reaches, not by its letters.
     */
    public function assertReferenceReadable(string $ref, string $realFile): void
    {
        if ($this->run->rootSpecFile() === null) {
            return;
        }

        $rootDirectory = dirname($this->run->rootSpecFile());
        if ($this->isWithin(path: $realFile, directory: $rootDirectory)) {
            return;
        }
        if ($this->matchRefMapping(sourceFile: $realFile, map: $this->config->refOutputDirectoryMap, separator: '/') !== null) {
            return;
        }

        // The reference is named, not the file it reached: what a document points at outside its tree
        // is the user's, and an error message is output too.
        throw new RuntimeException(message: sprintf(
            '$ref "%s" leaves the directory of the root document, %s. To read it, map the directory it points into with --ref.',
            $ref,
            $rootDirectory,
        ));
    }

    private function isWithin(string $path, string $directory): bool
    {
        return $this->within[$path][$directory] ??= OutputPaths::isWithin(path: $path, directory: $directory);
    }

    /**
     * Resolves an external $ref source file against a --ref map. A map key is a single file (exact
     * match), a directory (matches any file inside it, recursively) or a mask (a path with `*`, `?` or
     * `[…]` in it, see `matchRefMask()`). An exact file wins, then the DEEPEST containing directory, then a mask.
     *
     * The deepest directory used to be the FIRST one in option order, so `specs` and `specs/shared`
     * mapped together sent `specs/shared/x.yml` wherever the earlier option said.
     *
     * @param array<string, string> $map
     * @param string $separator what joins the segments a `**` matched: `/` in a directory, `\` in a namespace
     */
    public function matchRefMapping(string $sourceFile, array $map, string $separator): ?string
    {
        if ($map === []) {
            return null;
        }

        $canonical = $this->canonicalizeRefPath($sourceFile);

        if (array_key_exists($canonical, $map)) {
            return $map[$canonical];
        }

        // `realpath()` keeps the case it was given, so on a filesystem that folds case `../SHARED/x.yaml`
        // reaches the mapped `shared` under letters no key starts with. A key is judged by the file or
        // directory it names, by inode, the way `assertReferenceReadable()` judges the root tree: a
        // comparison of letters refused the read, and before that guard put the class below
        // `--directory`, in a namespace spelled after the reference.
        foreach ($map as $key => $value) {
            if (!$this->isRefMask($key) && is_file($key) && $this->isSameFile(path: $canonical, other: $key)) {
                return $value;
            }
        }

        $deepest = null;
        foreach ($map as $key => $value) {
            if (
                !$this->isRefMask($key)
                && is_dir($key)
                && $this->isWithin(path: $canonical, directory: $key)
                && ($deepest === null || strlen($key) > strlen($deepest))
            ) {
                $deepest = $key;
            }
        }
        if ($deepest !== null) {
            return $map[$deepest];
        }

        $matched = [];
        foreach ($map as $key => $value) {
            $captures = $this->isRefMask($key) ? $this->matchRefMask(mask: $key, path: $canonical) : null;
            if ($captures !== null) {
                $matched[$key] = $this->fillRefPlaceholders(value: $value, captures: $captures, separator: $separator);
            }
        }
        if (count($matched) > 1) {
            throw new RuntimeException(message: sprintf(
                '"%s" matches more than one --ref mask: %s. Map it with an exact --ref, or narrow the masks.',
                $sourceFile,
                implode(', ', array_keys($matched)),
            ));
        }

        return $matched === [] ? null : reset($matched);
    }

    /**
     * `{n}` in a mask's directory or namespace becomes what the n-th wildcard segment matched, in
     * class-name case — `catalog` → `Catalog`, `order_history`… → `OrderHistory` — in both, so
     * the directory and the namespace segment are the same word and PSR-4 finds the class. A `**` that
     * matched several segments gives each its own: `Billing/Invoices` in a directory,
     * `Billing\Invoices` in a namespace; one that matched none leaves no empty segment behind.
     *
     * @param list<list<string>> $captures
     */
    public function fillRefPlaceholders(string $value, array $captures, string $separator): string
    {
        $filled = (string)preg_replace_callback(
            pattern: '/\{(\d+)\}/',
            callback: fn(array $placeholder): string => implode(
                separator: $separator,
                array: array_map(SchemaNames::normalizeClassName(...), $captures[(int)$placeholder[1] - 1] ?? []),
            ),
            subject: $value,
        );
        $quoted = preg_quote($separator, '/');

        return rtrim((string)preg_replace('/(?<=.)' . $quoted . '{2,}/', $separator, $filled), $separator);
    }

    /**
     * Matches a mask against a file's path one segment at a time, `fnmatch()` per segment, so `*`
     * never crosses a `/`. Like a directory key, a mask that matches the leading segments covers
     * everything below them. Returns what each wildcard segment matched, in order — what `{1}`,
     * `{2}`… stand for — or null when the mask does not match.
     *
     * @return list<list<string>>|null
     */
    private function matchRefMask(string $mask, string $path): ?array
    {
        return $this->matchMaskSegments(
            mask: explode(DIRECTORY_SEPARATOR, $mask),
            path: explode(DIRECTORY_SEPARATOR, $path),
            wholePath: false,
        );
    }

    /**
     * A `**` segment matches any number of whole segments, none included, and takes as FEW as it can:
     * a `**` between `specs` and `common`, against `specs/a/common/b/common/x.yml`, stops at the first
     * `common`. Every other
     * wildcard segment matches exactly one. Each capture is the list of segments its wildcard matched —
     * one, or for `**` any number.
     *
     * @param list<string> $mask
     * @param list<string> $path
     * @param bool $wholePath false: the mask may stop above the path's end, as a --ref key covers what is below it
     * @return list<list<string>>|null
     */
    public function matchMaskSegments(array $mask, array $path, bool $wholePath): ?array
    {
        if ($mask === []) {
            return $path === [] || !$wholePath ? [] : null;
        }

        $segment = array_shift($mask);
        if ($segment === '**') {
            for ($taken = 0; $taken <= count($path); $taken++) {
                $rest = $this->matchMaskSegments(mask: $mask, path: array_slice($path, $taken), wholePath: $wholePath);
                if ($rest !== null) {
                    return [array_slice($path, 0, $taken), ...$rest];
                }
            }

            return null;
        }

        if ($path === [] || !fnmatch($segment, $path[0])) {
            return null;
        }
        $rest = $this->matchMaskSegments(mask: $mask, path: array_slice($path, 1), wholePath: $wholePath);
        if ($rest === null) {
            return null;
        }

        return $this->isRefMask($segment) ? [[$path[0]], ...$rest] : $rest;
    }

    /**
     * Whether a --ref key is a mask: `*`, `?` or a `[…]` class, matched one path segment at a time.
     */
    public function isRefMask(string $path): bool
    {
        return strpbrk($path, '*?[') !== false;
    }

    /**
     * Whether two paths name one file: by device and inode, or — where the filesystem reports no
     * inode — by the path itself.
     */
    private function isSameFile(string $path, string $other): bool
    {
        $pathStat = @stat($path);
        $otherStat = @stat($other);
        if ($pathStat === false || $otherStat === false || $pathStat['ino'] === 0) {
            return $path === $other;
        }

        return $pathStat['dev'] === $otherStat['dev'] && $pathStat['ino'] === $otherStat['ino'];
    }

    public function canonicalizeRefPath(string $path): string
    {
        if (!$this->isRefMask($path)) {
            $real = realpath($path);

            return $real !== false ? $real : $path;
        }

        // A mask names no file, so realpath() cannot take it whole: the literal segments before the
        // first wildcard are resolved, the rest is kept as written.
        $segments = explode('/', str_replace('\\', '/', $path));
        $literal = [];
        foreach ($segments as $segment) {
            if ($this->isRefMask($segment)) {
                break;
            }
            $literal[] = $segment;
        }
        $prefix = implode('/', $literal);
        $realPrefix = $prefix === '' ? false : realpath($prefix);
        $tail = array_slice($segments, count($literal));

        return implode(DIRECTORY_SEPARATOR, [$realPrefix !== false ? $realPrefix : $prefix, ...$tail]);
    }

    /**
     * The component a schema of another file — the file whole, or the place a pointer names in it —
     * is generated as; added to that file's components the first time.
     */
    private function pointedSchemaComponent(string $file, string $pointer, string $ref): string
    {
        if (array_key_exists($pointer, $this->pointedSchemaComponents[$file] ?? [])) {
            return $this->pointedSchemaComponents[$file][$pointer];
        }

        $declared = $this->externalSchemasOf($file);
        // Reading the file may have reached this very pointer from inside it.
        $knownAfterReading = $this->pointedSchemaComponentsOf($file);
        if (array_key_exists($pointer, $knownAfterReading)) {
            return $knownAfterReading[$pointer];
        }
        $document = $this->externalDocuments[$file] ?? [];
        if ($pointer === '') {
            if (array_key_exists('openapi', $document) || array_key_exists('swagger', $document) || array_key_exists('paths', $document)) {
                throw new RuntimeException(sprintf(
                    'Unresolvable reference "%s": the file is an OpenAPI document, not a schema. Point at one of its schemas instead.',
                    $ref,
                ));
            }
            // A JSON Schema document whose `$defs` were folded into components: those stay components.
            $schema = [];
            foreach ($document as $keyword => $value) {
                if ($keyword !== 'components') {
                    $schema[$keyword] = $value;
                }
            }
            $schema = $this->withoutReservedKeywords(schema: $schema, ref: $ref);
        } else {
            // In an OpenAPI document a pointer must end at a schema: `#/info` became a class of its metadata.
            $isOpenApi = array_key_exists('openapi', $document) || array_key_exists('swagger', $document) || array_key_exists('paths', $document);
            $segments = array_map(
                callback: static fn(string $segment): string => str_replace(['~1', '~0'], ['/', '~'], $segment),
                array: array_slice(explode('/', $pointer), 1),
            );
            if ($isOpenApi && !SpecDiagnostics::namesASchema($segments)) {
                throw new RuntimeException(sprintf('Unresolvable reference "%s": the pointer leads to no schema of that OpenAPI document.', $ref));
            }
            $schema = $this->schemaAtPointer(document: $document, pointer: $pointer, ref: $ref);
        }

        $name = $this->pointedSchemaName(pointer: $pointer, file: $file, taken: array_map(strval(...), array_keys($declared)));
        $this->pointedSchemaComponents[$file][$pointer] = $name;
        $context = ['document' => $document, 'sourceFile' => $file, 'isRootDocument' => false];
        $schema = $this->normalizeEnumSpelling($this->rewriteSchemaNodePointers(node: $schema, context: $context));
        // A pointer at a schema there that only names one of its components is that component.
        $aliased = $this->pointedAliasTarget($schema);
        if ($aliased !== null && $aliased !== $name && array_key_exists($aliased, $this->externalDocSchemas[$file] ?? [])) {
            $this->pointedSchemaComponents[$file][$pointer] = $aliased;

            return $aliased;
        }

        $this->externalDocSchemas[$file][$name] = $schema;
        $components = is_array($this->externalDocuments[$file]['components'] ?? null) ? $this->externalDocuments[$file]['components'] : [];
        $schemas = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
        $schemas[$name] = $schema;
        $components['schemas'] = $schemas;
        $this->externalDocuments[$file]['components'] = $components;

        return $name;
    }

    /**
     * The component a pointed schema only names — `{$ref: '#/components/schemas/X'}`, annotations at most
     * beside it, in the document it is read from — whose name a pointer at it is then spelled with; null
     * for anything else (a `nullable` beside it included: that is no longer only X).
     *
     * @param mixed $schema the pointed schema, its own references rewritten
     */
    private function pointedAliasTarget(mixed $schema): ?string
    {
        $ref = is_array($schema) && !array_key_exists('nullable', $schema) ? $this->schemaClassifier->aliasTarget($schema) : null;
        $prefix = '#/components/schemas/';

        return $ref !== null && str_starts_with($ref, $prefix) ? substr($ref, strlen($prefix)) : null;
    }

    /**
     * One spelling for a component enum: the 3.0 one, `type: string` plus `nullable: true`, which is
     * the one that becomes a backed enum. OpenAPI 3.1's `type: [string, 'null']`, and an enum with no
     * `type` at all, were taken for an object and generated as an EMPTY DTO — every value, null
     * included, then failed with "Cannot deserialize nested DTO … from non-array value".
     */
    private function normalizeEnumSpelling(mixed $schema): mixed
    {
        if (!is_array($schema) || !is_array($schema['enum'] ?? null) || $schema['enum'] === []) {
            return $schema;
        }
        $members = array_values(array_filter($schema['enum'], static fn(mixed $member): bool => $member !== null));
        // Whether null passes the schema as written — its `type`, its `enum`, a `const` or `not` beside them
        // ({@see NullStance}); `nullable` then says the same in the one spelling a backed enum is read from.
        $nullable = NullStance::of(schema: $schema) === true;

        $type = $schema['type'] ?? null;
        if (is_string($type)) {
            return $schema;
        }
        if (is_array($type)) {
            $nonNullTypes = array_values(array_filter($type, static fn(mixed $name): bool => $name !== 'null'));
            if (count($nonNullTypes) !== 1 || !in_array($nonNullTypes[0], ['string', 'integer'], true)) {
                return $schema;
            }
            $type = $nonNullTypes[0];
        } elseif ($members !== [] && array_filter($members, 'is_string') === $members) {
            $type = 'string';
        } elseif ($members !== [] && array_filter($members, 'is_int') === $members) {
            $type = 'integer';
        } else {
            return $schema;
        }

        $schema['type'] = $type;
        if ($nullable) {
            $schema['nullable'] = true;
        }

        return $schema;
    }

    /**
     * A class name for a pointed schema: the file's name for a whole file, the last segment of the
     * pointer otherwise — the whole path when that segment is a keyword or an index. Never one the
     * document already uses, in any case.
     *
     * @param list<string> $taken
     */
    private function pointedSchemaName(string $pointer, ?string $file, array $taken): string
    {
        $words = static function (string $text): string {
            $parts = preg_split('/[^A-Za-z0-9]+/', $text);

            return implode('', array_map(ucfirst(...), $parts === false ? [] : $parts));
        };
        $segments = array_map(
            callback: static fn(string $segment): string => str_replace(['~1', '~0'], ['/', '~'], $segment),
            array: array_slice(explode('/', $pointer), 1),
        );
        if ($pointer === '') {
            $base = $words(pathinfo((string)preg_replace('/\.(dist|example|local|sample)$/i', '', basename((string)$file)), PATHINFO_FILENAME));
        } else {
            $last = (string)end($segments);
            $structural = ['schema', 'items', 'not', 'additionalProperties', 'contains', 'if', 'then', 'else', 'propertyNames'];
            $base = in_array($last, $structural, true) || preg_match('/^\d*$/', $last) === 1
                ? implode('', array_map($words, $segments))
                : $words($last);
        }
        $base = $base === '' || ctype_digit($base[0]) ? 'Pointed' . $base : $base;

        $folded = array_map(strtolower(...), $taken);
        foreach ($this->pointedSchemaComponents[(string)$file] ?? [] as $name) {
            $folded[] = strtolower($name);
        }
        $name = $base;
        $suffix = 2;
        while (in_array(strtolower($name), $folded, true)) {
            $name = $base . $suffix++;
        }

        return $name;
    }

    /**
     * @param array<mixed> $document
     * @return array<mixed>
     */
    private function schemaAtPointer(array $document, string $pointer, string $ref): array
    {
        $node = $document;
        foreach (array_slice(explode('/', $pointer), 1) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                $node = null;
                break;
            }
            $node = $node[$segment];
        }
        if (is_bool($node)) {
            return self::booleanSchemaAsObject($node);
        }
        if (!is_array($node)) {
            throw new RuntimeException(sprintf('Unresolvable reference "%s": the pointer leads to no schema.', $ref));
        }

        return $this->withoutReservedKeywords(schema: $node, ref: $ref);
    }

    /**
     * A pointed schema without the keywords the generator reserves (5.3.14). The document was stripped
     * where schemas stand, but a pointer may lead where the strip does not look — under an extension
     * (`#/x-defs/Widget`), into data (`default`, `example`) — and its target is lifted into a class as it
     * is: a `x-php-schema-of` there named the class the runtime services asked for its schema.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withoutReservedKeywords(array $schema, string $ref): array
    {
        [$stripped, $reserved] = ReservedExtensions::stripped($schema);
        foreach ($reserved as $keyword => $pointer) {
            $this->specWarnings[sprintf(
                '%s%s: `%s` is a keyword the generator reserves for its own readings; the document\'s was ignored (every place it stands).',
                $ref,
                substr($pointer, 1),
                $keyword,
            )] = true;
        }

        return $stripped;
    }

    /**
     * @return array<string, string>
     */
    private function pointedSchemaComponentsOf(string $file): array
    {
        return $this->pointedSchemaComponents[$file] ?? [];
    }

    /**
     * A pointer into the document being rewritten, which is not cached anywhere yet: its target is
     * lifted into the document's own components.
     *
     * @param array{document: array<string, mixed>, sourceFile: ?string, isRootDocument: bool} $context
     */
    private function localPointedSchema(string $ref, string $pointer, array $context): string
    {
        if (array_key_exists($pointer, $this->localPointedSchemas)) {
            return $this->localPointedSchemas[$pointer]['name'];
        }
        $schema = $this->schemaAtPointer(document: $context['document'], pointer: $pointer, ref: $ref);
        $taken = array_keys(is_array($context['document']['components']['schemas'] ?? null) ? $context['document']['components']['schemas'] : []);
        foreach ($this->localPointedSchemas as $lifted) {
            $taken[] = $lifted['name'];
        }
        $name = $this->pointedSchemaName(pointer: $pointer, file: null, taken: $taken);
        // Named before its own references are rewritten, so one that leads back here terminates.
        $this->localPointedSchemas[$pointer] = ['name' => $name, 'schema' => $schema];
        $rewritten = $this->rewriteSchemaNodePointers(node: $schema, context: $context);
        $aliased = $this->pointedAliasTarget($rewritten);
        if ($aliased !== null && $aliased !== $name) {
            // A pointer at a schema that only names a component is that component: lifted, it was an
            // alias every reference had to be redirected from.
            $kept = [];
            foreach ($this->localPointedSchemas as $keptPointer => $lifted) {
                $kept[$keptPointer] = $keptPointer === $pointer ? ['name' => $aliased, 'schema' => null] : $lifted;
            }
            $this->localPointedSchemas = $kept;

            return $aliased;
        }
        $this->localPointedSchemas[$pointer]['schema'] = $rewritten;

        return $name;
    }

    /**
     * Rewrites a `$ref` that addresses this very document by its `$self` URI into the equivalent
     * local pointer, so it resolves against the loaded document instead of being treated as an
     * unreachable external file.
     */
    public function stripDocumentSelfPrefix(string $ref): string
    {
        if ($this->run->documentSelfUri() === null || !str_starts_with($ref, $this->run->documentSelfUri())) {
            return $ref;
        }

        $remainder = substr($ref, strlen($this->run->documentSelfUri()));

        return $remainder === '' || $remainder[0] !== '#' ? $ref : $remainder;
    }

    /**
     * @param array<string, array{name: string, schema: mixed}> $replacement
     * @return array<string, array{name: string, schema: mixed}>
     */
    private function swapLocalPointedSchemas(array $replacement): array
    {
        $previous = $this->localPointedSchemas;
        $this->localPointedSchemas = $replacement;

        return $previous;
    }

    /**
     * The document's `components.schemas`, keyed as the parser handed them over.
     *
     * `array-key`, not `string`: a component name of digits — `0`, `2024` — is legal by the
     * specification's own key pattern and comes back as an INT from YAML and JSON alike. Promising
     * `string` here was how such a name reached `schemaClassName(string …)` and killed the run with
     * an uncaught TypeError, on a document that was never wrong.
     *
     * @param array<mixed> $openApi
     * @return array<array-key, mixed>
     */
    public function extractSchemas(array $openApi): array
    {
        $schemas = $openApi['components']['schemas'] ?? [];
        $this->assertDocumentNodeIsAnObject($schemas, 'components.schemas');

        return is_array($schemas) ? array_map($this->normalizeEnumSpelling(...), $schemas) : [];
    }

    /**
     * A node the specification says is an object has to be one, and a scalar there stops generation.
     *
     * `paths: "none"`, `components: {schemas: 5}`, `properties: 7` — each was skipped in silence and
     * the run ended with `[OK] Generated 0 DTO class(es)` and exit 0. That is a SUCCESS message for a
     * document nobody could read: a green CI, an empty output directory, and no sentence connecting
     * the two.
     *
     * Absent is fine — `paths` is optional in 3.1, and an empty object is a legitimate way to say
     * "nothing here". Only a value of the wrong KIND is refused.
     *
     * Deliberately NOT a "must be a map, not a list" check. A property named with digits comes back
     * from any parser as an integer key, so `properties: {0: …, 1: …}` is a PHP list by shape while
     * being a perfectly good object in the document. Only the root is checked for that, where a
     * sequence cannot be right under any reading.
     */
    public function assertDocumentNodeIsAnObject(mixed $node, string $path): void
    {
        if ($node === null || is_array($node)) {
            return;
        }

        throw new RuntimeException(sprintf(
            'The document declares `%s` as %s; it must be an object. A value of the wrong kind is '
            . 'read as nothing at all, and generation would report success having produced nothing.',
            $path,
            get_debug_type($node),
        ));
    }

    /**
     * The URI a document read from disk is retrieved by — the base its relative `$id`s resolve
     * against when it declares no `$self`.
     */
    public function fileUri(string $realPath): string
    {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $realPath);

        return 'file://' . (str_starts_with($path, '/') ? '' : '/') . implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /**
     * Parses an OpenAPI document from disk. A `.json` spec is decoded with json_decode
     * for strict, fast parsing and clear JSON error messages; every other extension is
     * parsed as YAML (which also accepts JSON, so unknown extensions still work).
     *
     * A REFERENCED file is named by the document, not by the user, so a failure to parse it reports
     * where, never what: a `$ref` at a file that is no OpenAPI document printed its offending line
     * into the CI log.
     */
    public function parseSpecFile(string $filePath, bool $referenced = false): mixed
    {
        // Strip common env/sample suffixes so `openapi.json.dist` still takes the JSON path.
        $effectivePath = preg_replace('/\.(dist|example|local|sample)$/i', '', $filePath) ?? $filePath;

        if (strtolower(pathinfo($effectivePath, PATHINFO_EXTENSION)) === 'json') {
            $contents = file_get_contents($filePath);
            if ($contents === false) {
                throw new RuntimeException(sprintf('Cannot read file: %s', $filePath));
            }

            try {
                // Depth well above JSON's default 512: deeply nested (but valid) specs must
                // not be misreported as malformed JSON.
                // Read as objects: in a `const` or an `enum`, `{}` and `{"0": "a"}` are objects, and only
                // the objects tell them from a list (`DocumentValues`).
                return DocumentValues::fromObjects(json_decode($contents, associative: false, depth: 4096, flags: JSON_THROW_ON_ERROR));
            } catch (JsonException $e) {
                throw new RuntimeException(
                    message: sprintf('Invalid JSON in %s: %s', $filePath, $e->getMessage()),
                    previous: $e,
                );
            }
        }

        $text = @file_get_contents($filePath);
        try {
            // Tried in a child process first, where it can: deep flow nesting makes the parser's
            // recursion kill the process, and a dead process reports nothing at all. A parse error the
            // child met is thrown from the probe, so it is reported here like one met in this process.
            $crashStatus = is_string($text) ? (new YamlParserProbe())->crashStatus(filePath: $filePath, text: $text) : null;
            if ($crashStatus !== null) {
                throw new RuntimeException(message: sprintf(
                    '%s crashed the YAML parser (status %d), as a document that nests flow collections ([ ] or { }) thousands of levels deep does. Nothing was generated.',
                    $filePath,
                    $crashStatus,
                ));
            }

            $parsed = Yaml::parseFile($filePath, Yaml::PARSE_OBJECT_FOR_MAP);
        } catch (ParseException $e) {
            // symfony/yaml from 7.4.14 / 8.0.x counts alias expansion itself and stops the bomb before
            // the budget below sees it. Same refusal, same words, whichever release did the counting.
            if (str_starts_with($e->getMessage(), 'Maximum number of nodes expanded by collection aliases')) {
                throw new RuntimeException(
                    message: sprintf(
                        '%s expands to more than the YAML parser\'s alias limit allows from %d bytes of text — YAML aliases nested into one another? Nothing was generated.',
                        $filePath,
                        is_string($text) ? strlen($text) : 0,
                    ),
                    previous: $e,
                );
            }
            if (!$referenced) {
                throw $e;
            }
            throw new RuntimeException(sprintf('Invalid YAML in referenced file %s at line %d.', $filePath, $e->getParsedLine()));
        }

        // The budget grows with the text: written out, a document holds about one node per twenty
        // bytes, so four per byte leaves an honest document's anchors far more room than they use,
        // while a few hundred bytes of nested aliases standing for millions of nodes — a 600-byte
        // document took 16 s and 856 MB under the old fixed budget — is refused before anything is built.
        $textBytes = is_string($text) ? strlen($text) : 0;
        $limit = min(self::MAX_DOCUMENT_NODES, max(self::MIN_DOCUMENT_NODE_BUDGET, self::DOCUMENT_NODES_PER_BYTE * $textBytes));
        $budget = $limit;
        if (!$this->fitsNodeBudget(node: $parsed, budget: $budget)) {
            throw new RuntimeException(message: sprintf(
                '%s expands to more than %d nodes from %d bytes of text — YAML aliases nested into one another? Nothing was generated.',
                $filePath,
                $limit,
                $textBytes,
            ));
        }

        return DocumentValues::fromObjects($parsed);
    }

    /**
     * YAML aliases share one parsed array between every place that names it, so a few hundred bytes
     * of anchors nested ten deep stand for 10^10 nodes — and every pass that rebuilds the document
     * (`rewriteDefsRefs()` first) materialises them, until memory runs out. Counting stops at the
     * budget, so the check itself stays cheap.
     */
    private function fitsNodeBudget(mixed $node, int &$budget): bool
    {
        if ($node instanceof stdClass) {
            $node = get_object_vars($node);
        }
        if (!is_array($node)) {
            return true;
        }
        $budget -= count($node);
        if ($budget < 0) {
            return false;
        }
        foreach ($node as $child) {
            if ((is_array($child) || $child instanceof stdClass) && !$this->fitsNodeBudget(node: $child, budget: $budget)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A `requestBodies` / `mediaTypes` component however its `$ref` is spelled — `#/components/…`,
     * through the document's own file name or `$self`, or in another file — with the file that
     * declares it, against which its own `$ref`s resolve. A node that is no reference is returned
     * as it is, with `$sourceFile`. Null for anything that cannot be followed, as before: a body the
     * walk cannot read was always skipped, and a reference out of the tree is not read at all.
     *
     * @param array<mixed> $openApi the root document
     * @return array{0: array<mixed>, 1: string|null}|null
     */
    public function resolveComponentAcrossFiles(mixed $node, string $section, array $openApi, ?string $sourceFile): ?array
    {
        $prefix = '#/components/' . $section . '/';
        // Bounded: a chain of components that loops back on itself names nothing.
        for ($hop = 0; $hop < 16; ++$hop) {
            if (!is_array($node)) {
                return null;
            }
            $ref = $node['$ref'] ?? null;
            if (!is_string($ref)) {
                return [$node, $sourceFile];
            }

            $ref = $sourceFile === $this->run->rootSpecFile() ? $this->stripDocumentSelfPrefix($ref) : $ref;
            [$filePart, $pointer] = explode('#', $ref, 2) + [1 => ''];
            if ($filePart !== '') {
                $sourceFile = $this->readableReferencedFile(filePart: $filePart, currentSourceFile: $sourceFile);
                if ($sourceFile === null) {
                    return null;
                }
            }
            $pointer = '#' . $pointer;
            $name = str_starts_with($pointer, $prefix) ? substr($pointer, strlen($prefix)) : '';
            if ($name === '' || str_contains($name, '/')) {
                return null;
            }

            $document = $sourceFile === null || $sourceFile === $this->run->rootSpecFile()
                ? $openApi
                : $this->externalDocumentOf($sourceFile);
            $node = $document['components'][$section][$name] ?? null;
        }

        return null;
    }

    /**
     * The canonical path of the document a `$ref`'s file part names, relative to the document it is
     * written in, or null when it is not one the generator reads: not a document, missing, or out of
     * the tree with no `--ref` to it.
     */
    private function readableReferencedFile(string $filePart, ?string $currentSourceFile): ?string
    {
        $filePart = rtrim($filePart, '/');
        if ($currentSourceFile === null || $filePart === '') {
            return null;
        }
        $effectivePart = preg_replace('/\.(dist|example|local|sample)$/i', '', $filePart) ?? $filePart;
        if (!in_array(strtolower(pathinfo($effectivePart, PATHINFO_EXTENSION)), ['yaml', 'yml', 'json'], true)) {
            return null;
        }
        $absoluteFile = str_contains($filePart, "\0") ? false : realpath(dirname($currentSourceFile) . DIRECTORY_SEPARATOR . $filePart);
        if ($absoluteFile === false) {
            return null;
        }
        try {
            $this->assertReferenceReadable(ref: $filePart, realFile: $absoluteFile);
        } catch (RuntimeException) {
            return null;
        }

        return $this->canonicalSourceFile($absoluteFile);
    }

    /**
     * An external document whole, parsed once — read through {@see externalSchemasOf()}, so the run
     * lists it among the files it read.
     *
     * @return array<mixed>
     */
    private function externalDocumentOf(string $filePath): array
    {
        $this->externalSchemasOf($filePath);

        return $this->externalDocuments[$filePath] ?? [];
    }
}
