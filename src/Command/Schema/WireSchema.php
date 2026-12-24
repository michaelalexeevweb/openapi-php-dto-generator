<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Schema\NullStance;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;

/**
 * The schema a class's JSON is judged by, as the document wrote it: the registered (normalized) schema
 * with every `$ref` resolved. A reference to a generated DTO class becomes `x-php-schema-of` — the class
 * whose own wire schema the validator reads when it gets there, so a recursive schema needs no depth
 * limit and the schema is written once; a reference to anything else (an alias, a list, an enum, a
 * scalar) is inlined.
 *
 * Nothing here knows how the value will be BUILT: the wire schema is the check, the class only holds
 * the result. Every spelling of one schema — a component, inline, one object deeper, in another
 * document — resolves to the same tree, so the way it was written can no longer decide its verdict.
 *
 * @internal
 */
final class WireSchema
{
    /** Keywords whose value is a map of names to subschemas. */
    private const array SCHEMA_MAPS = ['properties', 'patternProperties', 'dependentSchemas', '$defs'];

    /**
     * Keywords whose subschemas judge a value INSIDE the one at hand — a property, an item, a key: a cycle
     * that passes one of them goes one level deeper into the data at each turn, so it ends where the data does.
     */
    private const array DESCENDING_KEYWORDS = [
        'properties', 'patternProperties', 'additionalProperties', 'unevaluatedProperties', 'propertyNames',
        'items', 'prefixItems', 'additionalItems', 'unevaluatedItems', 'contains',
    ];

    /** Keywords that say nothing of a value's containers, for `leavesContainersAsSent()`. */
    private const array AS_SENT_ANNOTATIONS = ['description', 'title', 'example', 'examples', 'default', 'deprecated', 'readOnly', 'writeOnly', 'nullable', '$comment'];

    /** Written into the inlining path where it went one level deeper into the data — see `classTarget()`. */
    private const string DESCENT = "\0descent";

    /**
     * The definitions the schema being resolved asks for, by class (`$defs`) — see `classTarget()`. Set by
     * `of()` for the one schema it resolves, and put back as it was.
     *
     * @var array<string, true>
     */
    private array $definitionsAskedFor = [];

    /** The class whose schema `of()` is resolving: where a definition it asks for is written. */
    private string $definitionsOwner = '';

    /**
     * {@see openObjectKeys()} by class, worked out once a run.
     *
     * @var array<string, list<string>>
     */
    private array $openObjectKeys = [];

    public function __construct(
        private readonly SchemaRegistryView $view,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly NestedContainerValidation $nested,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * Whether the class is read from the JSON body alone, so the body is judged by its wire schema: a
     * component none of whose properties is a parameter. An operation's parameter class reads the path,
     * the query, headers and cookies, which this schema does not describe.
     */
    public function judgesTheBodyOf(string $className): bool
    {
        if (!array_key_exists($className, $this->view->componentNames()) || array_key_exists($className, $this->view->parameterPayloadClasses())) {
            return false;
        }
        $properties = $this->view->dtoSchemas()[$className]['properties'] ?? [];
        foreach (is_array($properties) ? $properties : [] as $property) {
            if (is_array($property) && array_key_exists('x-parameter-in', $property)) {
                return false;
            }
            // A file is a multipart part, not a JSON value: such a body is read as a form, which the wire
            // schema does not describe.
            if (is_array($property) && str_contains((string)json_encode($property), '"format":"binary"')) {
                return false;
            }
        }

        return true;
    }

    /**
     * {@see judgesTheBodyOf()} for runtime mode, whose deserializer judges a multipart body too: a file is a
     * value there (`format: binary`, the bytes of a part), read from the request's uploads.
     */
    public function judgesTheRuntimeBodyOf(string $className): bool
    {
        // A class written for an inline schema too: deserializeValue(), a list or a stream of it is judged by it.
        if (!array_key_exists($className, $this->view->dtoSchemas()) || array_key_exists($className, $this->view->parameterPayloadClasses())) {
            return false;
        }
        $properties = $this->view->dtoSchemas()[$className]['properties'] ?? [];
        foreach (is_array($properties) ? $properties : [] as $property) {
            if (is_array($property) && array_key_exists('x-parameter-in', $property)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a symfony- or yii3-mode class carries its wire schema (`OPENAPI_WIRE_SCHEMA`, judged by the
     * wire-validation trait): every class {@see judgesTheBodyOf()} — what another wire schema may name — and
     * a class written for an inline JSON body too. Not a multipart one: a file is a part, not a JSON value.
     */
    public function judgesTheJsonBodyOf(string $className): bool
    {
        return $this->judgesTheBodyOf($className)
            || ($this->judgesTheRuntimeBodyOf($className)
                && !str_contains((string)json_encode($this->view->dtoSchemas()[$className]['properties'] ?? []), '"format":"binary"'));
    }

    /**
     * Whether an operation takes `$className` as its JSON request body and the class carries its wire schema:
     * what a symfony or yii3 DTO gets `validateOpenApiBody()` for.
     */
    public function isJsonRequestBody(string $className): bool
    {
        $mediaTypes = $this->view->requestBodyMediaTypes()[$className] ?? [];

        return array_filter($mediaTypes, static fn(string $mediaType): bool => str_contains($mediaType, 'json')) !== []
            && $this->judgesTheJsonBodyOf($className);
    }

    /** Keywords that count or name the keys a body sent — which a framework that builds the DTO first never sees. */
    private const array KEY_KEYWORDS = [
        'additionalProperties', 'unevaluatedProperties', 'patternProperties', 'propertyNames',
        'minProperties', 'maxProperties', 'dependentRequired', 'dependentSchemas',
    ];

    /**
     * The keywords of the JSON request bodies whose verdict depends on the keys the client sent
     * (`additionalProperties`, `minProperties`, …), by body class: what symfony and yii3 cannot judge once
     * the framework has built the DTO, and the wire-validation recipe judges as sent. A body names a class
     * by `x-php-schema-of`; its keywords count as the body's.
     *
     * @return array<string, list<string>>
     */
    public function keyKeywordsOfJsonBodies(): array
    {
        $found = [];
        foreach (array_keys($this->view->requestBodyMediaTypes()) as $className) {
            if (!$this->isJsonRequestBody($className)) {
                continue;
            }
            $keywords = [];
            $pending = [$className];
            $visited = [];
            while ($pending !== []) {
                $current = array_shift($pending);
                if (array_key_exists($current, $visited) || !array_key_exists($current, $this->view->dtoSchemas())) {
                    continue;
                }
                $visited[$current] = true;
                foreach ($this->keywordsAndClassesIn(node: $this->of($current)) as [$keyword, $named]) {
                    if ($keyword !== null) {
                        $keywords[$keyword] = true;
                    }
                    if ($named !== null) {
                        $separator = strrpos($named, '\\');
                        $pending[] = $separator === false ? $named : substr($named, $separator + 1);
                    }
                }
            }
            if ($keywords !== []) {
                $found[$className] = array_keys($keywords);
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * The key keywords a schema node uses and the classes it names (`x-php-schema-of`), one pair each, at
     * any depth — the names of a map of subschemas (`properties`, …) are names, never keywords.
     *
     * @return list<array{0: string|null, 1: string|null}>
     */
    private function keywordsAndClassesIn(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        $found = [];
        $isList = array_is_list($node);
        foreach ($node as $key => $value) {
            // `additionalProperties: true`, `{}`, `minProperties: 0` judge nothing.
            if (!$isList && in_array($key, self::KEY_KEYWORDS, true) && $value !== true && $value !== [] && $value !== 0) {
                $found[] = [$key, null];
            }
            if (!$isList && $key === 'x-php-schema-of' && is_string($value)) {
                $found[] = [null, $value];
            }
            if (!$isList && in_array($key, self::SCHEMA_MAPS, true) && is_array($value)) {
                foreach ($value as $subschema) {
                    $found = [...$found, ...$this->keywordsAndClassesIn(node: $subschema)];
                }

                continue;
            }
            $found = [...$found, ...$this->keywordsAndClassesIn(node: $value)];
        }

        return $found;
    }

    /**
     * Whether a union component's interface carries its wire schema (`OPENAPI_UNION_WIRE_SCHEMA`): a value that
     * IS the union — a body, a list item, a stream record — is judged by it before a member is built. Not
     * with a file anywhere in it: that is a multipart part, which the wire schema does not describe.
     */
    public function judgesTheUnion(string $className): bool
    {
        return array_key_exists($className, $this->view->componentNames())
            && array_key_exists($className, $this->view->dtoSchemas())
            && !str_contains((string)json_encode($this->view->dtoSchemas()[$className]), '"format":"binary"');
    }

    /**
     * Whether `$className` is judged by its wire schema over the values of the WHOLE request — a class that
     * reads parameters (path, query, headers, cookies), its body fields beside them if any: each value as
     * its source carries it, after its serialization style is undone and before anything is built
     * (`getOpenApiRequestSchema()`). A body-only class is {@see judgesTheBodyOf()}.
     */
    public function judgesTheRequestOf(string $className): bool
    {
        if (!array_key_exists($className, $this->view->dtoSchemas()) || $this->judgesTheBodyOf($className)) {
            return false;
        }
        $readsParameters = array_key_exists($className, $this->view->parameterPayloadClasses());
        $properties = $this->view->dtoSchemas()[$className]['properties'] ?? [];
        foreach (is_array($properties) ? $properties : [] as $property) {
            if (is_array($property) && str_contains((string)json_encode($property), '"format":"binary"')) {
                return false;
            }
            $readsParameters = $readsParameters || (is_array($property) && array_key_exists('x-parameter-in', $property));
        }

        return $readsParameters;
    }

    /**
     * {@see of()} for a class {@see judgesTheRequestOf()}, each property under its PHP name: a name the
     * request carries in two locations (`id` in the path and in a cookie) is two properties, and the PHP
     * name is the one key both the generator and the deserializer hold for each. The deserializer names a
     * refused value by its wire name again. How a parameter is carried (`x-parameter-in`, its style) is the
     * deserializer's to undo before the values are judged, and is no part of the schema.
     *
     * @param array<string, string> $phpNames PHP name by location and wire name, `query\0id` (`\0name` in the body)
     * @return array<string, mixed>|bool
     */
    public function ofRequest(string $className, array $phpNames): array|bool
    {
        $schema = $this->of($className);
        if (!is_array($schema) || !is_array($schema['properties'] ?? null)) {
            return $schema;
        }
        $properties = [];
        $renamed = [];
        foreach ($schema['properties'] as $key => $property) {
            $key = (string)$key;
            $location = is_array($property) && is_string($property['x-parameter-in'] ?? null) ? $property['x-parameter-in'] : '';
            $wireName = is_array($property) && is_string($property['x-parameter-name'] ?? null) ? $property['x-parameter-name'] : $key;
            $phpName = $phpNames[$location . "\0" . $wireName] ?? $key;
            $renamed[$key] = $phpName;
            if (is_array($property)) {
                $property = array_filter(
                    array: $property,
                    callback: static fn(int|string $keyword): bool => !str_starts_with((string)$keyword, 'x-parameter-'),
                    mode: ARRAY_FILTER_USE_KEY,
                );
            }
            $properties[$phpName] = $property;
        }
        $schema['properties'] = $properties;
        if (is_array($schema['required'] ?? null)) {
            $schema['required'] = array_values(array_map(
                callback: static fn(mixed $name): mixed => is_string($name) ? ($renamed[$name] ?? $name) : $name,
                array: $schema['required'],
            ));
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>|bool
     */
    public function of(string $className): array|bool
    {
        $schema = $this->view->dtoSchemas()[$className] ?? [];

        $outerAskedFor = $this->definitionsAskedFor;
        $outerOwner = $this->definitionsOwner;
        $this->definitionsAskedFor = [];
        $this->definitionsOwner = ltrim(($this->view->schemaNamespaces()[$className] ?? $this->view->baseNamespace()) . '\\' . $className, '\\');
        try {
            $marked = $this->resolved(node: $schema, sourceFile: $this->shapes->getSchemaSourceFile($className), inlining: [], ownClass: $className);
            // A cycle of schemas no class carries is written once, under `$defs`, and named where it recurs;
            // a definition may ask for another.
            $definitions = [];
            while (($asked = array_diff_key($this->definitionsAskedFor, $definitions)) !== []) {
                foreach (array_keys($asked) as $defined) {
                    $definitions[$defined] = $this->definitionOf(className: $defined, sourceFile: $this->shapes->getSchemaSourceFile($className));
                }
            }
        } finally {
            $this->definitionsAskedFor = $outerAskedFor;
            $this->definitionsOwner = $outerOwner;
        }
        /** @var array<string, mixed>|bool $resolved */
        $resolved = self::withoutBuildingMarks($marked);
        // A class holds an object: a schema with no `type` of its own, judged as the class it is, admits no
        // other value (README.support-matrix: a schema with `properties` and no `type` is an object here).
        // A component that admits null itself (a nullable alias, `allOf` of a nullable target) keeps its own
        // answer: null is what it says, and an object only otherwise — unless its own keys make it an object
        // by the convention (`unevaluatedProperties`, `properties` beside the `allOf`), which no member's
        // null undoes.
        $byConvention = $this->registry->isObjectByConvention($schema) && !in_array('null', $this->registry->admittedKinds($schema), true);
        if (is_array($resolved) && !array_key_exists('type', $resolved) && ($byConvention || !$this->schemaClassifier->componentAdmitsNull($schema) && NullStance::of(schema: $marked, convention: true) !== true)) {
            $resolved['type'] = 'object';
        }
        if ($definitions !== [] && is_array($resolved)) {
            ksort($definitions);
            $resolved['$defs'] = self::withoutBuildingMarks($definitions);
        }

        return $resolved;
    }

    /**
     * The schema of `$className`, a schema no class carries, as a definition of the schema being resolved:
     * resolved afresh from its own document, so every schema that asks for it is given the same tree.
     */
    private function definitionOf(string $className, ?string $sourceFile): mixed
    {
        $raw = $this->view->rawSchemasByClass()[$className] ?? $this->view->dtoSchemas()[$className] ?? true;
        $targetSource = $this->view->schemaSourceFiles()[$className] ?? $this->view->enumSourceFiles()[$className] ?? $sourceFile;

        return $this->resolved(node: $raw, sourceFile: $targetSource, inlining: [$className], ownClass: $className);
    }

    /** The marks only the resolution reads (`x-php-nullable`, `x-php-admits-null`), dropped from the result. */
    private const array BUILDING_MARKS = ['x-php-nullable', 'x-php-admits-null'];

    /**
     * The resolved tree without the marks the resolution leaves for itself: what null a subschema admits, and
     * how, is said by its keywords; the marks only told `withNullMatchedOnce()` which of them came from
     * `nullable`. Left in, a 3.0 `nullable` and the 3.1 type list it means were written differently.
     */
    private static function withoutBuildingMarks(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $clean = [];
        foreach ($node as $keyword => $value) {
            if (in_array($keyword, self::BUILDING_MARKS, true)) {
                continue;
            }
            $clean[$keyword] = in_array($keyword, SchemaNormalizer::DATA_VALUED_KEYWORDS, true) ? $value : self::withoutBuildingMarks($value);
        }

        return $clean;
    }

    /**
     * @param list<string> $inlining the classes inlined on this path, to stop a cycle of non-classes
     */
    private function resolved(mixed $node, ?string $sourceFile, array $inlining, ?string $ownClass = null, ?string $parentOf = null): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        // A subtype a base names by its class only (an implicit discriminator mapping, `withBaseDispatch()`).
        if (is_string($node['x-php-wire-class'] ?? null)) {
            return $this->classTarget(className: $node['x-php-wire-class'], sourceFile: $sourceFile, inlining: $inlining);
        }
        // A discriminated base named as a parent (an `allOf` member of its own subtype) is its own schema: the
        // subtypes it lists (`oneOf`/`anyOf`) and the dispatch its tag makes lead straight back to the
        // subtype being judged.
        if ($parentOf !== null && is_array($node['discriminator'] ?? null) && $this->namesSubtype(schema: $node, sourceFile: $sourceFile, className: $parentOf)) {
            $node = $this->withInheritedTagEnum(base: $node, subtype: $parentOf);
            $node = array_diff_key($node, ['discriminator' => true, 'oneOf' => true, 'anyOf' => true]);
        }
        // The generator's readings of OpenAPI, written as the JSON Schema they mean — see each rule.
        if (is_array($node['discriminator'] ?? null)) {
            $node = $this->nested->discriminatedUnionAsTagDispatch($node);
        }
        if (is_array($node['discriminator'] ?? null) && !array_key_exists('oneOf', $node) && !array_key_exists('anyOf', $node)) {
            $node = $this->withBaseDispatch(schema: $node, sourceFile: $sourceFile, ownClass: $ownClass);
        }
        $node = $this->withNamesTheOtherMembersDeclare(schema: $node, sourceFile: $sourceFile);

        $resolved = [];
        foreach ($node as $keyword => $value) {
            if ($keyword === '$ref' || $keyword === SchemaNormalizer::HONOURED_NULLABLE) {
                continue;
            }
            if (in_array($keyword, SchemaNormalizer::DATA_VALUED_KEYWORDS, true) || (is_string($keyword) && str_starts_with($keyword, 'x-'))) {
                $resolved[$keyword] = $value;
            } elseif (in_array($keyword, self::SCHEMA_MAPS, true) && is_array($value)) {
                $map = [];
                $mapInlining = in_array($keyword, self::DESCENDING_KEYWORDS, true) ? [...$inlining, self::DESCENT] : $inlining;
                foreach ($value as $name => $subschema) {
                    $map[$name] = $this->resolved(node: $subschema, sourceFile: $sourceFile, inlining: $mapInlining);
                }
                $resolved[$keyword] = $map;
            } elseif (in_array($keyword, ['oneOf', 'anyOf'], true) && is_array($value) && array_is_list($value)) {
                $branches = [];
                foreach ($value as $branch) {
                    // The 3.0 null branch, `{nullable: true}` and nothing else, is the branch null takes.
                    $branches[] = is_array($branch) && SchemaBranches::isNullUnionBranch($this->schemaClassifier, $branch)
                        ? ['type' => 'null']
                        : $this->resolved(node: $branch, sourceFile: $sourceFile, inlining: $inlining);
                }
                $resolved[$keyword] = self::withClassBranchesRefusingAList($branches);
            } elseif ($keyword === 'allOf' && is_array($value) && array_is_list($value)) {
                // A member of an `allOf` is a parent: a discriminated base it names is judged without the
                // dispatch its own tag makes, which would lead straight back here.
                $resolved[$keyword] = array_map(
                    callback: fn(mixed $member): mixed => $this->resolved(node: $member, sourceFile: $sourceFile, inlining: $inlining, parentOf: $ownClass),
                    array: $value,
                );
            } else {
                $resolved[$keyword] = $this->resolved(
                    node: $value,
                    sourceFile: $sourceFile,
                    inlining: in_array($keyword, self::DESCENDING_KEYWORDS, true) ? [...$inlining, self::DESCENT] : $inlining,
                );
            }
        }

        $resolved = self::withDefaultedNotRequired($resolved);
        $resolved = self::withNullMatchedOnce($resolved);
        // `nullable: true` is the generator's own spelling of "admits null", in every version (the
        // normalizer writes it for a 3.1 `type: [X, "null"]` too) — see `withNullAdmitted()`.
        $nullable = ($node['nullable'] ?? null) === true && $this->schemaClassifier->honoursNullable($node);
        // "This reference, or null" — `{$ref: X, nullable: true}`, `{nullable: true, allOf: [<one member>]}`, the
        // 3.0 idiom (the normalizer may have inlined a scalar alias and lifted its siblings): null is admitted
        // beside whatever the member says. Two members keep `nullable`'s 3.0 scope.
        $nullableReference = $nullable
            && (is_string($node['$ref'] ?? null) || self::isOneMemberAllOf($node));
        // "This schema, or null", as the normalizer marks the 3.1 pair `anyOf: [S, {type: null}]` and the 3.0
        // `nullable` beside an inline union: null is the other branch, and S is judged as written. Spread
        // into S instead (`withNullAdmitted()`), null went down into S's own `oneOf` and was refused by a
        // branch that is no null — `oneOf: [{type: null}, {oneOf: […], type: object}]` refused null.
        $orNull = $nullable && !$nullableReference && ($node[SchemaNormalizer::HONOURED_NULLABLE] ?? null) === true;
        if ($orNull) {
            $resolved = array_diff_key($resolved, ['nullable' => true]);

            return ['anyOf' => [['type' => 'null'], $resolved === [] ? true : $resolved], 'x-php-nullable' => true];
        }
        if ($nullable && !$nullableReference) {
            $resolved = self::withNullAdmitted($resolved);
        }
        if ($nullableReference) {
            $resolved = array_diff_key($resolved, ['nullable' => true]);
        }

        $ref = $node['$ref'] ?? null;
        if (is_string($ref)) {
            $target = $this->target(ref: $ref, sourceFile: $sourceFile, inlining: $inlining, parentOf: $parentOf);
            // A target that takes null by its own type decides about null itself: the normalizer marks a
            // reference to such a component as "or null", but the component may still refuse it (a
            // 3.1 `type: [object, "null"]` beside an `allOf` of objects does).
            $targetDecidesNull = self::declaresNull($target) || (is_array($target) && ($target['x-php-nullable'] ?? false) === true);
            $nullableReference = $nullableReference && !$targetDecidesNull;
            if (($node[SchemaNormalizer::HONOURED_NULLABLE] ?? null) === true && !$targetDecidesNull) {
                $target = ['anyOf' => [['type' => 'null'], $target]];
            }
            if ($resolved === []) {
                $resolved = $target;
            } else {
                $resolved['allOf'] = [...(is_array($resolved['allOf'] ?? null) ? $resolved['allOf'] : []), $target];
            }
        }

        if (!$nullableReference) {
            return $resolved;
        }
        $orNullReference = ['anyOf' => [['type' => 'null'], $resolved === [] ? true : $resolved]];
        // A 3.0 `nullable` beside a reference is OpenAPI's "or null", which a `oneOf` counts once
        // (`withNullMatchedOnce()`, README.validation) like the same `nullable` on any other branch.
        if ($this->schemaClassifier->honoursNullable(['nullable' => true])) {
            $orNullReference['x-php-nullable'] = true;
        }

        return $orNullReference;
    }

    /**
     * Null is "or null", never one more match: in a `oneOf` where branches take null through OpenAPI's
     * `nullable`, null is taken once, however many branches take it — OpenAPI's `nullable` on a branch and on the property, or a
     * reference to a component that admits null beside another, is one way to write one thing. Any other
     * value is still judged by the `oneOf` as written.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private static function withNullMatchedOnce(array $schema): array
    {
        $branches = $schema['oneOf'] ?? null;
        if (!is_array($branches) || !array_is_list($branches)) {
            return $schema;
        }
        $takingNull = 0;
        foreach ($branches as $branch) {
            $takingNull += self::admitsNullAsNullable($branch) ? 1 : 0;
        }
        if ($takingNull < 2) {
            return $schema;
        }
        $rest = array_diff_key($schema, ['oneOf' => true]);
        $rest['anyOf'] = [['type' => 'null'], ['oneOf' => $branches]];

        return array_key_exists('anyOf', $schema) ? [...$rest, 'allOf' => [...(is_array($rest['allOf'] ?? null) ? $rest['allOf'] : []), ['anyOf' => $schema['anyOf']]]] : $rest;
    }

    /**
     * Whether a resolved subschema takes null through OpenAPI's `nullable` (marked `x-php-nullable`), at
     * its top, through a union branch, or through every member of an `allOf` — and takes it in fact
     * ({@see NullStance}): a `type`, a `not` beside the mark still judge null.
     */
    private static function admitsNullAsNullable(mixed $schema): bool
    {
        return NullStance::takesNullThroughNullable(schema: $schema);
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private static function isOneMemberAllOf(array $schema): bool
    {
        $members = $schema['allOf'] ?? null;

        return is_array($members) && count($members) === 1 && is_array($members[0] ?? null);
    }

    /**
     * Whether a resolved subschema admits null ({@see NullStance}).
     */
    private static function admitsNull(mixed $schema): bool
    {
        return NullStance::of(schema: $schema) === true;
    }

    /**
     * Whether a resolved subschema speaks of null itself — a `type` naming it, an `enum` listing it, a
     * branch of its union or every member of its `allOf` doing so — whatever else then judges it: a
     * reference's target that does decides about null itself.
     */
    private static function declaresNull(mixed $schema): bool
    {
        if ($schema === true) {
            return true;
        }
        if (!is_array($schema)) {
            return false;
        }
        if (($schema['x-php-admits-null'] ?? false) === true) {
            return true;
        }
        $types = $schema['type'] ?? null;
        if (in_array('null', is_array($types) ? $types : [$types], true)) {
            return true;
        }
        if (is_array($schema['enum'] ?? null) && in_array(null, $schema['enum'], true)) {
            return true;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (self::declaresNull($branch)) {
                    return true;
                }
            }
        }
        $members = $schema['allOf'] ?? null;
        if (is_array($members) && $members !== [] && !array_key_exists('type', $schema) && !array_key_exists('enum', $schema) && !array_key_exists('const', $schema)) {
            foreach ($members as $member) {
                if (!self::declaresNull($member)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * What `nullable: true` admits, as OpenAPI 3.0 reads it: null is one more value of what this schema
     * object restricts the type with — its `type`, its `enum` or `const`, the branches of its union —
     * and nothing more. The other keywords still judge null as JSON Schema has them do (`not` among
     * them), and an `allOf` member keeps its own type: `{nullable: true, allOf: [{type: string}]}` admits
     * no null, the scope `nullable` has in 3.0.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private static function withNullAdmitted(array $schema): array
    {
        $admitted = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword === 'nullable') {
                continue;
            }
            if ($keyword === 'type') {
                $types = is_array($value) ? $value : [$value];
                $value = in_array('null', $types, true) ? $value : [...$types, 'null'];
            } elseif ($keyword === 'enum' && is_array($value) && !in_array(null, $value, true)) {
                $value = [...$value, null];
            } elseif ($keyword === 'const') {
                $admitted['enum'] = [$value, null];

                continue;
            } elseif (in_array($keyword, ['oneOf', 'anyOf'], true) && is_array($value)) {
                // Once: a branch that takes null already is where null goes (`nullable` on the property
                // AND on a branch is one common way to write one thing).
                $takesNull = false;
                foreach ($value as $branch) {
                    $takesNull = $takesNull || self::admitsNull($branch);
                }
                $value = $takesNull ? $value : [...$value, ['type' => 'null']];
            }
            $admitted[$keyword] = $value;
        }
        // Null here is OpenAPI's "or null" (`nullable`), which `withNullMatchedOnce()` counts once.
        $admitted['x-php-nullable'] = true;

        return $admitted;
    }

    /**
     * Inherited properties are no extra ones: `additionalProperties` on an object built with `allOf` from a
     * parent (a `$ref` member) does not refuse a property any member declares, and on one of its inline
     * members not one any other member declares, a parent's or a sibling branch's. JSON Schema reads `additionalProperties`
     * against its own `properties` alone; the names the other members declare are added there as `true`,
     * which admits them and judges nothing — their own member judges them. A property declared beside the
     * `allOf` stays unseen by a member, as it always was.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withNamesTheOtherMembersDeclare(array $schema, ?string $sourceFile): array
    {
        $members = $schema['allOf'] ?? null;
        if (!is_array($members) || !array_is_list($members)) {
            return $schema;
        }
        // A 3.0 nullable reference member (`{$ref, nullable: true}`, as the normalizer writes it `{allOf:
        // [{$ref}], nullable: true}`) is that object or null, no parent: the class is not built from it, so the names
        // it declares are not the class's own.
        $isNullable = fn(mixed $member): bool => is_array($member) && ($member['nullable'] ?? false) === true && $this->schemaClassifier->honoursNullable($member)
            && (is_string($member['$ref'] ?? null) || self::isOneMemberAllOf($member) && is_string($member['allOf'][0]['$ref'] ?? null));
        $isParent = static fn(mixed $member): bool => is_array($member) && is_string($member['$ref'] ?? null) && !$isNullable($member);
        $namesByMember = [];
        foreach ($members as $index => $member) {
            $namesByMember[$index] = $isNullable($member) ? [] : $this->declaredNames(schema: $member, sourceFile: $sourceFile, visited: []);
        }
        // On the object itself, where it extends a parent (a `$ref` member): the class is built from every
        // member, so what any of them declares is its own. With no parent, JSON Schema's reading stands — the
        // keys an inline member declares are additional to the object's own `properties`.
        $extendsAParent = false;
        foreach ($members as $member) {
            $extendsAParent = $extendsAParent || $isParent($member);
        }
        if ($extendsAParent && array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== true) {
            $schema = self::withNamesAdmitted($schema, array_merge(...array_values($namesByMember)));
        }
        foreach ($members as $index => $member) {
            if (!is_array($member) || array_key_exists('$ref', $member) || !array_key_exists('additionalProperties', $member) || $member['additionalProperties'] === true) {
                continue;
            }
            $others = array_diff_key($namesByMember, [$index => true]);
            $members[$index] = self::withNamesAdmitted($member, $others === [] ? [] : array_merge(...array_values($others)));
        }
        $schema['allOf'] = $members;

        return $schema;
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param list<string> $names
     * @return array<array-key, mixed>
     */
    private static function withNamesAdmitted(array $schema, array $names): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($names as $name) {
            if (!array_key_exists($name, $properties)) {
                $properties[$name] = true;
            }
        }
        if ($properties !== []) {
            $schema['properties'] = $properties;
        }

        return $schema;
    }

    /**
     * The property names a schema declares, through a `$ref` and the members of its `allOf`.
     *
     * @param list<string> $visited
     * @return list<string>
     */
    private function declaredNames(mixed $schema, ?string $sourceFile, array $visited): array
    {
        if (!is_array($schema)) {
            return [];
        }
        $names = is_array($schema['properties'] ?? null) ? array_map('strval', array_keys($schema['properties'])) : [];
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref) && !in_array($ref, $visited, true)) {
            $className = $this->registry->schemaRefToClassName($ref, $sourceFile);
            $target = $this->view->rawSchemasByClass()[$className] ?? $this->view->dtoSchemas()[$className] ?? null;
            $names = [...$names, ...$this->declaredNames(
                schema: $target,
                sourceFile: $this->view->schemaSourceFiles()[$className] ?? $sourceFile,
                visited: [...$visited, $ref],
            )];
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            $names = [...$names, ...$this->declaredNames(schema: $member, sourceFile: $sourceFile, visited: $visited)];
        }

        return array_values(array_unique($names));
    }

    /**
     * A discriminated base read as the parent of a subtype, with its tag property held to the mapping's values
     * (5.3.5): the class types that property as the enum of those values (`applyDiscriminatorPropertyEnumIfNeeded()`),
     * and a wire schema that let any string through let laravel and laravel-data build the subtype with a tag
     * the enum has no case for — a `ValueError` where runtime refused the value.
     *
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function withInheritedTagEnum(array $base, string $subtype): array
    {
        $propertyName = $base['discriminator']['propertyName'] ?? null;
        $tag = is_string($propertyName) && is_array($base['properties'] ?? null) ? $base['properties'][$propertyName] ?? null : null;
        if (!is_array($tag) || array_key_exists('enum', $tag) || array_key_exists('const', $tag)) {
            return $base;
        }
        foreach ($this->view->discriminatorSchemas() as $discriminator) {
            if ($discriminator['propertyName'] === $propertyName && in_array($subtype, $discriminator['mapping'], true)) {
                // A tag naming an enum of exactly the mapping's values is held to them already: a second
                // enum beside the `$ref` only checked the value twice (5.3.6).
                $tagEnum = $this->registry->tagEnum(schema: $base, tag: $propertyName);
                if (UnionModel::tagEnumIsMapping(mapping: $discriminator['mapping'], tagEnum: $tagEnum)) {
                    return $base;
                }
                $base['properties'][$propertyName] = [...$tag, 'enum' => UnionModel::discriminatorValues(mapping: $discriminator['mapping'], tagEnum: $tagEnum)];

                return $base;
            }
        }

        return $base;
    }

    /**
     * Whether a discriminated base names `$className` among its subtypes — in its mapping or its
     * `oneOf`/`anyOf` — so that, as an `allOf` member of that class, it is the class's parent. A base
     * without a mapping names them implicitly: `classTarget()` asks the registry's mapping too.
     *
     * @param array<array-key, mixed> $schema
     */
    private function namesSubtype(array $schema, ?string $sourceFile, string $className): bool
    {
        $refs = [];
        $mapping = $schema['discriminator']['mapping'] ?? null;
        foreach (is_array($mapping) ? $mapping : [] as $ref) {
            $refs[] = $ref;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                $refs[] = is_array($branch) ? ($branch['$ref'] ?? null) : null;
            }
        }
        foreach ($refs as $ref) {
            if (is_string($ref) && $this->inheritsFrom(className: $this->registry->schemaRefToClassName($ref, $sourceFile), ancestor: $className)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a subtype the registry maps for `$baseClass` (a mapping written or implied) is `$ancestor`
     * or inherits from it — see {@see inheritsFrom()}.
     */
    private function mapsADescendantOf(string $baseClass, string $ancestor): bool
    {
        foreach ($this->view->discriminatorSchemas()[$baseClass]['mapping'] ?? [] as $subtype) {
            if ($this->inheritsFrom(className: $subtype, ancestor: $ancestor)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$className` is `$ancestor` or inherits from it through `allOf` references, at any depth. A
     * subtype the base names may reach it through a schema between them (`Cat: allOf [Pet]`, `Pet: allOf
     * [Animal, …]`): Pet's `allOf` member Animal is a parent as well, and judged with its dispatch it led to
     * Cat, Cat to Pet, Pet to Animal — "exceeds 256 levels of schema nesting" for every payload (5.3.7).
     *
     * @param array<string, true> $visited
     */
    private function inheritsFrom(string $className, string $ancestor, array $visited = []): bool
    {
        if ($className === $ancestor) {
            return true;
        }
        if (array_key_exists($className, $visited)) {
            return false;
        }
        $visited[$className] = true;
        $schema = $this->view->rawSchemasByClass()[$className] ?? $this->view->dtoSchemas()[$className] ?? null;
        $members = is_array($schema) && is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [];
        $sourceFile = $this->view->schemaSourceFiles()[$className] ?? null;
        foreach ($members as $member) {
            $ref = is_array($member) ? ($member['$ref'] ?? null) : null;
            if (is_string($ref) && $this->inheritsFrom(className: $this->registry->schemaRefToClassName($ref, $sourceFile), ancestor: $ancestor, visited: $visited)) {
                return true;
            }
        }

        return false;
    }

    /**
     * In a union with a list member, a class branch is no answer for a JSON array: `[]` is the empty list
     * the list member judges, and the deserializer builds no class of it (`anyOf: [{type: array,
     * minItems: 1}, $ref Circle]` refuses `[]`). Said in the schema, so every judge reads it alike.
     *
     * @param list<mixed> $branches
     * @return list<mixed>
     */
    private static function withClassBranchesRefusingAList(array $branches): array
    {
        $hasListMember = false;
        foreach ($branches as $branch) {
            $type = is_array($branch) ? ($branch['type'] ?? null) : null;
            $hasListMember = $hasListMember || $type === 'array' || (is_array($type) && in_array('array', $type, true));
        }
        if (!$hasListMember) {
            return $branches;
        }

        return array_map(
            callback: static fn(mixed $branch): mixed => is_array($branch) && is_string($branch['x-php-schema-of'] ?? null) && !array_key_exists('not', $branch)
                ? [...$branch, 'not' => ['type' => 'array']]
                : $branch,
            array: $branches,
        );
    }

    /**
     * A base schema that names its subtypes by a discriminator (`{properties: {kind}, discriminator:
     * {propertyName: kind, mapping: {warm: Warm, cold: Cold}}}`, each subtype an `allOf` of the base) is
     * judged as the subtype its tag names: the tag is one of the mapped values, and the subtype it maps to
     * holds — what the deserializer builds. A mapping entry naming the base itself adds nothing.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withBaseDispatch(array $schema, ?string $sourceFile, ?string $ownClass): array
    {
        $tag = $schema['discriminator']['propertyName'] ?? null;
        $mapping = $schema['discriminator']['mapping'] ?? null;
        $schema = array_diff_key($schema, ['discriminator' => true]);
        if ((!is_array($mapping) || $mapping === []) && $ownClass !== null) {
            // No mapping written: the subtypes are named by their schema names, as the registry read them.
            $mapping = array_map(
                callback: static fn(string $memberClass): array => ['x-php-wire-class' => $memberClass],
                array: $this->view->discriminatorSchemas()[$ownClass]['mapping'] ?? [],
            );
        }
        if (!is_string($tag) || !is_array($mapping) || $mapping === []) {
            return $schema;
        }
        $dispatch = [[
            'if' => ['type' => 'object'],
            'then' => ['type' => 'object', 'required' => [$tag], 'properties' => [$tag => ['enum' => UnionModel::discriminatorValues(mapping: $mapping, tagEnum: $this->registry->tagEnum(schema: $schema, tag: $tag))]]],
        ]];
        foreach ($mapping as $value => $ref) {
            $memberClass = is_array($ref) ? $ref['x-php-wire-class'] : (is_string($ref) ? $this->registry->schemaRefToClassName($ref, $sourceFile) : null);
            if ($memberClass === null || $memberClass === $ownClass) {
                continue;
            }
            $dispatch[] = [
                'if' => ['type' => 'object', 'required' => [$tag], 'properties' => [$tag => ['const' => (string)$value]]],
                'then' => is_array($ref) ? $ref : ['$ref' => $ref],
            ];
        }
        $schema['allOf'] = [...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []), ...$dispatch];

        return $schema;
    }

    /**
     * A property with a `default` is given it when absent, so a `required` that names one is not asked of
     * a body. A `readOnly` one stays required: a response sends it, and a request is not asked for it by
     * the judge, which knows which of the two it is reading (`DtoValidator::judgingAResponse()`) — as a
     * `writeOnly` one is not asked of a response.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private static function withDefaultedNotRequired(array $schema): array
    {
        $required = $schema['required'] ?? null;
        $properties = $schema['properties'] ?? null;
        if (!is_array($required) || !is_array($properties)) {
            return $schema;
        }
        // A `default` beside a required property is what the class takes when the key is absent: the body
        // that leaves it out is the one the default is written for (`warnAboutRequiredPropertiesWithDefault()`).
        $kept = array_values(array_filter(
            array: $required,
            callback: static fn(mixed $name): bool => !is_string($name) || !is_array($properties[$name] ?? null)
                || !array_key_exists('default', $properties[$name]),
        ));
        if ($kept === []) {
            return array_diff_key($schema, ['required' => true]);
        }
        $schema['required'] = $kept;

        return $schema;
    }

    /**
     * A cycle of schemas no class carries (`Tree: {type: array, items: {$ref: Tree}}`, an alias chain back to
     * itself): the schema is written once, under the `$defs` of the schema being resolved, and named where it
     * recurs — `x-php-def` the definition, `x-php-def-of` the class whose wire schema holds it — so each level
     * of the data is judged by it, however deep. A cycle that goes no deeper into the data on its way round
     * (`A: {allOf: [$ref B]}`, `B: {allOf: [$ref A]}`) says nothing but itself: the value is let through.
     *
     * @param list<string> $inlining
     */
    private function definitionReference(string $className, mixed $schema, array $inlining): mixed
    {
        $lastDescent = array_search(self::DESCENT, array_reverse($inlining, true), true);
        $sinceDescent = $lastDescent === false ? $inlining : array_slice($inlining, $lastDescent + 1);
        if (in_array($className, $sinceDescent, true)) {
            return true;
        }
        $this->definitionsAskedFor[$className] = true;
        $reference = ['x-php-def' => $className, 'x-php-def-of' => $this->definitionsOwner];
        if (is_array($schema) && $this->schemaClassifier->componentAdmitsNull($schema)) {
            $reference['x-php-admits-null'] = true;
        }
        if (is_array($schema) && ($schema['nullable'] ?? null) === true && $this->schemaClassifier->honoursNullable($schema)) {
            $reference['x-php-nullable'] = true;
        }

        return $reference;
    }

    /**
     * What a `$ref` names, as a subschema: the class it is, or its schema inlined.
     *
     * @param list<string> $inlining
     */
    private function target(string $ref, ?string $sourceFile, array $inlining, ?string $parentOf = null): mixed
    {
        // A pointer below another document's component to a scalar (`lib.yaml#/components/schemas/Widget/
        // properties/id`) is that scalar, inlined — as the generator types it. Read as a class it names no
        // class, and the value was let through unjudged.
        $scalar = $this->shapes->tryInlineExternalScalarRef($ref, $sourceFile);
        if ($scalar !== null) {
            return $this->resolved(node: $scalar, sourceFile: $sourceFile, inlining: $inlining);
        }

        return $this->classTarget(className: $this->registry->schemaRefToClassName($ref, $sourceFile), sourceFile: $sourceFile, inlining: $inlining, parentOf: $parentOf);
    }

    /**
     * Whether a reference to `$className` is written as `x-php-schema-of`: a generated class that carries a
     * wire schema of its own, which the validator reads when it gets there — a schema that reaches itself is
     * then written once and never unrolled.
     */
    public function isNamedByItsOwnSchema(string $className): bool
    {
        $definition = $this->view->dtoSchemas()[$className] ?? null;

        return is_array($definition)
            && !$this->registry->isAliasComponent($definition)
            && !$this->registry->isArrayAliasComponent($definition)
            && !$this->registry->isScalarAliasSchema($definition)
            // A union component is written as an interface, which carries no method: inlined. So is a class
            // that carries no wire schema of its own (`judgesTheBodyOf()`): named, it would check nothing.
            && !$this->shapes->rendersAsUnion($definition)
            && $this->judgesTheBodyOf($className)
            // A discriminated base is written as an abstract class some modes give no schema of its own:
            // inlined, with the dispatch its tag makes (`withBaseDispatch()`).
            && !array_key_exists($className, $this->view->discriminatorSchemas())
            && !is_array($definition['discriminator'] ?? null);
    }

    /** The class `x-php-schema-of` names: `$className` in the namespace it is written to. */
    public function qualifiedNameOf(string $className): string
    {
        return ltrim(($this->view->schemaNamespaces()[$className] ?? $this->view->baseNamespace()) . '\\' . $className, '\\');
    }

    /**
     * What a reference to the generated class `$className` judges — see `target()`.
     *
     * @param list<string> $inlining
     */
    private function classTarget(string $className, ?string $sourceFile, array $inlining, ?string $parentOf = null): mixed
    {
        $definition = $this->view->dtoSchemas()[$className] ?? null;
        // A discriminated base named as a parent is its schema without the dispatch — see `resolved()`.
        $namedAsParent = $parentOf !== null && is_array($definition) && is_array($definition['discriminator'] ?? null)
            && ($this->namesSubtype(schema: $definition, sourceFile: $this->view->schemaSourceFiles()[$className] ?? $sourceFile, className: $parentOf)
                || $this->mapsADescendantOf(baseClass: $className, ancestor: $parentOf));
        if ($namedAsParent) {
            $targetSource = $this->view->schemaSourceFiles()[$className] ?? $sourceFile;

            return in_array($className, $inlining, true)
                ? true
                : $this->resolved(node: $definition, sourceFile: $targetSource, inlining: [...$inlining, $className], parentOf: $parentOf);
        }
        if (is_array($definition) && $this->isNamedByItsOwnSchema($className)) {
            $reference = ['x-php-schema-of' => $this->qualifiedNameOf($className)];

            if ($this->schemaClassifier->componentAdmitsNull($definition)) {
                $reference['x-php-admits-null'] = true;
            }
            if (($definition['nullable'] ?? null) === true && $this->schemaClassifier->honoursNullable($definition)) {
                $reference['x-php-nullable'] = true;
            }

            return $reference;
        }

        $raw = $this->view->rawSchemasByClass()[$className] ?? $definition;
        if ($raw === null) {
            // Nothing to judge by: the value is let through, as the document's unreadable part always was.
            return true;
        }
        if (in_array($className, $inlining, true)) {
            return $this->definitionReference(className: $className, schema: is_array($definition) ? $definition : $raw, inlining: $inlining);
        }
        $targetSource = $this->view->schemaSourceFiles()[$className] ?? $this->view->enumSourceFiles()[$className] ?? $sourceFile;

        return $this->resolved(node: $raw, sourceFile: $targetSource, inlining: [...$inlining, $className], ownClass: $className);
    }

    /**
     * The properties of a class whose value may hold, at any depth, a JSON object its wire schema leaves open:
     * a value of no type, a member no keyword names, a `type: [object, array]`, a union of an object and a
     * list. Decoded, `{}` there is the `[]` a list is, and only the request body says which was sent — so the
     * Laravel modes read the body back at these properties, and only at these. Empty for a class whose wire
     * schema is not written: nothing reads it there. A class held below counts by its own properties, and a
     * class this one is composed of (`allOf` of a class) by its properties, which this one holds too.
     *
     * @return list<string>
     */
    public function openObjectKeys(string $className): array
    {
        if (!array_key_exists($className, $this->openObjectKeys)) {
            $this->openObjectKeys = [...$this->openObjectKeys, ...$this->openObjectKeysReachedFrom($className)];
        }

        return $this->openObjectKeys[$className] ?? [];
    }

    /**
     * `openObjectKeys()` of `$className` and of every class it reaches, worked out together over a local worklist:
     * a class met below itself counts by what the round before found, and a round only adds keys, so the rounds
     * settle.
     *
     * @return array<string, list<string>>
     */
    private function openObjectKeysReachedFrom(string $className): array
    {
        $found = [];
        $reached = [$className];
        $schemas = [];
        do {
            $changed = false;
            for ($index = 0; $index < count($reached); $index++) {
                $class = $reached[$index];
                if (!array_key_exists($class, $schemas)) {
                    $schemas[$class] = $this->judgesTheBodyOf($class) ? $this->of($class) : false;
                }
                $keys = $this->openObjectKeysOf(schema: $schemas[$class], found: $found, reached: $reached);
                if ($keys !== ($found[$class] ?? null)) {
                    $found[$class] = $keys;
                    $changed = true;
                }
            }
        } while ($changed);

        return $found;
    }

    /**
     * What a class met below holds so far: a class worked out by an earlier call is settled already, and one met
     * the first time joins the worklist.
     *
     * @param array<string, list<string>> $found
     * @param list<string> $reached
     * @return list<string>
     */
    private function openObjectKeysMet(string $className, array $found, array &$reached): array
    {
        if (array_key_exists($className, $this->openObjectKeys)) {
            return $this->openObjectKeys[$className];
        }
        if (!in_array($className, $reached, true)) {
            $reached[] = $className;
        }

        return $found[$className] ?? [];
    }

    /**
     * The open properties a class's wire schema names: its own, and those of each class it is composed of.
     *
     * @param array<string, list<string>> $found
     * @param list<string> $reached
     * @return list<string>
     */
    private function openObjectKeysOf(mixed $schema, array $found, array &$reached): array
    {
        $definitions = is_array($schema) && is_array($schema['$defs'] ?? null) ? $schema['$defs'] : [];
        $keys = [];
        foreach (self::partsOf($schema) as $part) {
            $composedOf = $part['x-php-schema-of'] ?? null;
            if (is_string($composedOf)) {
                $keys = [...$keys, ...$this->openObjectKeysMet(className: PhpEmission::shortClassName($composedOf), found: $found, reached: $reached)];
            }
            foreach (is_array($part['properties'] ?? null) ? $part['properties'] : [] as $name => $propertySchema) {
                if ($this->holdsOpenObject(schema: $propertySchema, depth: 0, definitions: $definitions, found: $found, reached: $reached)) {
                    $keys[] = (string)$name;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Whether the wire schema of a class's property says anything of what its value holds — a member, an item,
     * a branch, a class, a definition — so an empty container below it is one the schema decides. A free-form
     * value (`{}`, `{type: object}`) holds nothing the schema names, and its own emptiness is written by its type.
     * A property of a class this one is composed of is read by that class's schema.
     */
    public function describesBelow(string $className, string $wireName): bool
    {
        if (!$this->judgesTheBodyOf($className)) {
            return false;
        }
        $below = ['properties', 'patternProperties', 'prefixItems', 'oneOf', 'anyOf', 'allOf', 'x-php-schema-of', 'x-php-def', 'if', 'then', 'else', 'dependentSchemas', 'contains', '$ref'];
        foreach ($this->partsOfClass($className, []) as $part) {
            $schema = is_array($part['properties'] ?? null) ? $part['properties'][$wireName] ?? null : null;
            if (is_array($schema) && (array_intersect($below, array_keys($schema)) !== [] || is_array($schema['items'] ?? null) || is_array($schema['additionalProperties'] ?? null))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parts of a class's wire schema (`partsOf()`), and those of each class it is composed of.
     *
     * @param list<string> $met the classes read on the way here
     * @return list<array<array-key, mixed>>
     */
    private function partsOfClass(string $className, array $met): array
    {
        if (in_array($className, $met, true) || count($met) > 64 || !$this->judgesTheBodyOf($className)) {
            return [];
        }
        $parts = [];
        foreach (self::partsOf($this->of($className)) as $part) {
            $parts[] = $part;
            $composedOf = $part['x-php-schema-of'] ?? null;
            if (is_string($composedOf)) {
                $parts = [...$parts, ...$this->partsOfClass(PhpEmission::shortClassName($composedOf), [...$met, $className])];
            }
        }

        return $parts;
    }

    /**
     * Whether a wire schema leaves a JSON object open at its value or anywhere below it — see
     * `openObjectKeys()`. Says yes where it cannot tell (a `$ref`, a recursion marker, a deep tree). A definition
     * (`x-php-def`) is read where the class's `$defs` holds it, once a path.
     *
     * @param array<array-key, mixed> $definitions the `$defs` of the class's wire schema
     * @param array<string, list<string>> $found see `openObjectKeysMet()`
     * @param list<string> $reached
     * @param list<string> $definitionsMet
     */
    private function holdsOpenObject(mixed $schema, int $depth, array $definitions, array $found, array &$reached, array $definitionsMet = []): bool
    {
        if (!is_array($schema)) {
            return $schema === true;
        }
        if ($depth > 64 || array_key_exists('$ref', $schema) || array_key_exists('x-openapi-recurse', $schema)) {
            return true;
        }
        $definition = $schema['x-php-def'] ?? null;
        if (is_string($definition)) {
            if (in_array($definition, $definitionsMet, true)) {
                return false;
            }

            return !array_key_exists($definition, $definitions) || $this->holdsOpenObject(
                schema: $definitions[$definition],
                depth: $depth + 1,
                definitions: $definitions,
                found: $found,
                reached: $reached,
                definitionsMet: [...$definitionsMet, $definition],
            );
        }
        $below = function (mixed $member) use ($depth, $definitions, $found, &$reached, $definitionsMet): bool {
            return $this->holdsOpenObject(
                schema: $member,
                depth: $depth + 1,
                definitions: $definitions,
                found: $found,
                reached: $reached,
                definitionsMet: $definitionsMet,
            );
        };
        $class = $schema['x-php-schema-of'] ?? null;
        if (is_string($class) && $this->openObjectKeysMet(className: PhpEmission::shortClassName($class), found: $found, reached: $reached) !== []) {
            return true;
        }
        $annotations = ['description', 'title', 'example', 'examples', 'default', 'deprecated', 'readOnly', 'writeOnly', 'nullable', '$comment', 'x-php-schema-of'];
        $shaping = array_diff(array_map('strval', array_keys($schema)), $annotations);
        if ($shaping === [] && !is_string($class)) {
            return true;
        }
        $types = array_key_exists('type', $schema) ? (array)$schema['type'] : null;
        if ($types !== null && in_array('object', $types, true) && in_array('array', $types, true)) {
            return true;
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $member) {
                if ($below($member)) {
                    return true;
                }
            }
        }
        foreach (['then', 'else', 'contains', 'unevaluatedProperties', 'unevaluatedItems'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) && $below($schema[$keyword])) {
                return true;
            }
        }
        // A condition and a dependent schema judge the value at hand: the members they name are the value's,
        // and what they leave unnamed the schema around them says.
        $conditions = [$schema['if'] ?? null, ...(is_array($schema['dependentSchemas'] ?? null) ? array_values($schema['dependentSchemas']) : [])];
        foreach ($conditions as $condition) {
            foreach (is_array($condition) ? array_intersect_key($condition, ['properties' => true, 'patternProperties' => true]) : [] as $members) {
                foreach (is_array($members) ? $members : [] as $member) {
                    if ($below($member)) {
                        return true;
                    }
                }
            }
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [];
            $admitsList = false;
            $admitsObject = false;
            foreach ($branches as $branch) {
                // By what a branch states: one of no type at all is open on its own, and counted above.
                $branchTypes = is_array($branch) && array_key_exists('type', $branch) ? (array)$branch['type'] : [];
                $admitsList = $admitsList || in_array('array', $branchTypes, true);
                $admitsObject = $admitsObject || in_array('object', $branchTypes, true)
                    || is_array($branch) && array_intersect(['x-php-schema-of', 'properties'], array_keys($branch)) !== [];
            }
            if ($admitsList && $admitsObject) {
                return true;
            }
        }
        $objectLike = $types !== null && in_array('object', $types, true)
            || array_intersect(['properties', 'additionalProperties', 'patternProperties'], array_keys($schema)) !== [];
        if ($objectLike && !is_string($class)) {
            foreach (['properties', 'patternProperties'] as $keyword) {
                foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $member) {
                    if ($below($member)) {
                        return true;
                    }
                }
            }
            $values = $schema['additionalProperties'] ?? null;
            if (is_array($values) ? $below($values) : $values !== false) {
                return true;
            }
        }
        $listLike = $types !== null && in_array('array', $types, true) || array_intersect(['items', 'prefixItems'], array_keys($schema)) !== [];
        if ($listLike) {
            foreach (is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [] as $item) {
                if ($below($item)) {
                    return true;
                }
            }
            $items = $schema['items'] ?? true;

            return is_array($items) ? $below($items) : $items !== false;
        }

        return false;
    }

    /**
     * The definitions under a class's wire schema `$defs` that leave every JSON container of a value as the body
     * sent it, at any depth: a union of typed branches where one admits an object and another a list, each
     * holding values of such a schema in turn (`Json: anyOf: [{type: object, additionalProperties: Json}, {type:
     * array, items: Json}, {type: string}, …]`). The Laravel modes' walks take each object of the body below such
     * a definition back as sent, and write the value back as it is held, without walking it: an empty container
     * is the one sent there, as no branch decides it. A definition held in turn counts as holding while the
     * others do (the largest set that holds).
     *
     * @param array<array-key, mixed>|bool $wireSchema the class's wire schema, as `of()` gives it
     * @return list<string>
     */
    public function asSentDefinitions(string $className, array|bool $wireSchema): array
    {
        $definitions = is_array($wireSchema) && is_array($wireSchema['$defs'] ?? null) ? $wireSchema['$defs'] : [];
        $owner = $this->qualifiedNameOf($className);
        $holding = array_map('strval', array_keys($definitions));
        do {
            $before = $holding;
            $holding = array_values(array_filter(
                $holding,
                fn(string $name): bool => self::leavesContainersAsSent(schema: $definitions[$name], owner: $owner, holding: $before),
            ));
        } while ($holding !== $before);

        return $holding;
    }

    /**
     * Whether a subschema leaves every container of its value as sent — see `asSentDefinitions()`. Nothing else
     * counts: a branch of no `type`, a class, a `properties`, a `prefixItems`, a branch admitting both kinds,
     * a union with no list branch or no object branch (it decides an empty container), a keyword the walks read.
     *
     * @param list<string> $holding the definitions taken to hold
     */
    private static function leavesContainersAsSent(mixed $schema, string $owner, array $holding): bool
    {
        if (!is_array($schema)) {
            return $schema === true;
        }
        if (count($schema) === 2 && is_string($schema['x-php-def'] ?? null) && ($schema['x-php-def-of'] ?? null) === $owner) {
            return in_array($schema['x-php-def'], $holding, true);
        }
        $keywords = array_diff(array_map('strval', array_keys($schema)), self::AS_SENT_ANNOTATIONS);
        if ($keywords === []) {
            return true;
        }
        if ($keywords !== ['anyOf'] && $keywords !== ['oneOf']) {
            return false;
        }
        $branches = $schema[$keywords[0]];
        $objectBranches = 0;
        $listBranches = 0;
        foreach (is_array($branches) ? $branches : [] as $branch) {
            if (!is_array($branch) || !array_key_exists('type', $branch)) {
                return false;
            }
            $types = (array)$branch['type'];
            $admitsObject = in_array('object', $types, true);
            $admitsList = in_array('array', $types, true);
            if (!$admitsObject && !$admitsList) {
                // A scalar: no container is it.
                continue;
            }
            [$allowed, $values] = $admitsObject
                ? [['type', 'additionalProperties', 'minProperties', 'maxProperties', 'propertyNames'], $branch['additionalProperties'] ?? true]
                : [['type', 'items', 'minItems', 'maxItems', 'uniqueItems', 'contains', 'minContains', 'maxContains'], $branch['items'] ?? true];
            if (
                $admitsObject && $admitsList
                || array_diff(array_map('strval', array_keys($branch)), [...$allowed, ...self::AS_SENT_ANNOTATIONS]) !== []
                || $values !== false && $values !== ['not' => []] && !self::leavesContainersAsSent(schema: $values, owner: $owner, holding: $holding)
            ) {
                return false;
            }
            $objectBranches += $admitsObject ? 1 : 0;
            $listBranches += $admitsList ? 1 : 0;
        }

        return $objectBranches > 0 && $listBranches > 0;
    }

    /**
     * A schema with the `allOf` members, `then` and `else` it holds, at any depth.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function partsOf(mixed $schema): array
    {
        $parts = [];
        $pending = [$schema];
        while ($pending !== [] && count($parts) < 64) {
            $part = array_shift($pending);
            if (!is_array($part)) {
                continue;
            }
            $parts[] = $part;
            array_push($pending, ...(is_array($part['allOf'] ?? null) ? array_values($part['allOf']) : []));
            foreach (['then', 'else'] as $keyword) {
                if (array_key_exists($keyword, $part)) {
                    $pending[] = $part[$keyword];
                }
            }
        }

        return $parts;
    }
}
