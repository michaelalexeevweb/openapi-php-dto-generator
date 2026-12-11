<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

use Closure;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;

/**
 * One answer to "what is this schema node" for a document the {@see SchemaNormalizer} has shaped: the
 * questions the generator's spelling predicates answer one wrapper at a time (is it a class reference,
 * an enum, a list, a map, a union, a discriminated union; does it admit null; which component does it
 * name; what does a docblock read) answered once, from the canonical spelling.
 *
 * Reads a node at a USE SITE — a property, an item, a map value, a union member. At a component's top
 * `{allOf: [{$ref: P}]}` is inheritance, which the caller knows and this reader does not.
 *
 * Also reads the spellings the normalizer folds (the `{allOf: [{$ref: X}], A}` wrapper, 3.0 `{$ref: X,
 * nullable: true}`, a `[S, {type: null}]` union), so a caller may hand it a node either side of the
 * normalizer and get one answer.
 *
 * @internal
 */
final readonly class SchemaClassifier
{
    /** Keywords that assert nothing and that a docblock may read. */
    /** Keywords that limit which JSON types a schema admits; a schema with none of them admits every type. */
    public const array TYPE_PINNING_KEYWORDS = [
        'type' => true, 'enum' => true, 'const' => true, 'allOf' => true, 'anyOf' => true, 'oneOf' => true,
        '$ref' => true, 'x-php-schema-of' => true, 'x-php-def' => true,
    ];

    private const array DOC_ANNOTATIONS = ['description', 'title', 'example', 'examples', 'deprecated', 'externalDocs'];

    /** What may stand beside a one-member `allOf` around a `$ref` for it to be that reference. */
    private const array REFERENCE_ANNOTATIONS = [
        'description', 'title', 'example', 'examples', 'deprecated', 'externalDocs', 'default', 'readOnly',
        'writeOnly', '$comment', 'xml', '$id', '$anchor', '$schema',
    ];

    /**
     * What a component may say beside its `$ref` and still be an alias, naming no class of its own — the
     * resource keywords among them: `{$id: …, $defs: {inner: …}, $ref: '#/$defs/inner'}`, how a document
     * that is one schema names its entry point, only names `inner`; read as more than an alias, it became
     * an empty class that validated nothing, and yii3 died calling a method that class did not have.
     */
    private const array ALIAS_KEYWORDS = [
        'description', 'title', 'example', 'examples', 'deprecated', 'externalDocs', '$id', '$anchor', '$schema',
        '$comment', '$defs',
    ];

    private const array SCALAR_TYPES = ['string', 'integer', 'number', 'boolean'];

    private const array TEMPORAL_FORMATS = ['date', 'date-time'];

    /** The normalizer's internal keys ({@see SchemaNormalizer::HONOURED_NULLABLE}): no document annotation. */
    private const string INTERNAL_PREFIX = 'x-opg-';

    private const string COMPONENT_PATH = '#/components/schemas/';

    /** What a value bound beside a wrapped `$ref` may say without refusing the null its target admits. */
    private const array REFERENCE_BOUNDS = [
        'enum', 'const', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength',
        'maxLength', 'pattern', 'format', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties',
    ];

    /**
     * A normalized document marks an honoured `nullable` beside a `$ref` or an inline union ({@see
     * SchemaNormalizer::HONOURED_NULLABLE}), which admits null whatever `$openApi30` says.
     *
     * @param bool $openApi30 whether `nullable: true` is a keyword (3.0) or an unknown annotation (3.1)
     * @param (Closure(string, ?string): (array{0: array<array-key, mixed>, 1: ?string}|null))|null $resolver
     *        the component a `$ref` names, read from the document a `$ref` is written in (null: the root),
     *        with the document that declares it; null names no component. Without one no `$ref` is followed.
     */
    public function __construct(
        private bool $openApi30 = false,
        private ?Closure $resolver = null,
    ) {
    }

    /**
     * A classifier that follows the `$ref`s of one document set: the root `$document` and the
     * `$externals` it names, keyed by the file as a `$ref` spells it (`other.yaml#/components/schemas/X`
     * → `other.yaml`). `nullable: true` is a keyword when `$openApiVersion` is 3.0.
     *
     * @param array<array-key, mixed> $document
     * @param array<string, array<array-key, mixed>> $externals
     */
    public static function forDocument(array $document, array $externals = [], string $openApiVersion = '3.1.0'): self
    {
        $resolver = static function (string $ref, ?string $file) use ($document, $externals): ?array {
            $hash = strpos($ref, '#');
            if ($hash === false) {
                return null;
            }
            $target = substr($ref, 0, $hash) === '' ? $file : substr($ref, 0, $hash);
            $source = $target === null ? $document : ($externals[$target] ?? null);
            $pointer = substr($ref, $hash + 1);
            if (!is_array($source) || !str_starts_with($pointer, substr(self::COMPONENT_PATH, 1))) {
                return null;
            }
            $name = strtr(rawurldecode(substr($pointer, strlen(self::COMPONENT_PATH) - 1)), ['~1' => '/', '~0' => '~']);
            $components = $source['components'] ?? null;
            $schemas = is_array($components) ? ($components['schemas'] ?? null) : null;
            $definition = is_array($schemas) ? ($schemas[$name] ?? null) : null;

            return is_array($definition) ? [$definition, $target] : null;
        };

        return new self(openApi30: str_starts_with($openApiVersion, '3.0'), resolver: $resolver);
    }

    /**
     * Whether a schema's OWN spelling says null: the {@see SchemaNormalizer::HONOURED_NULLABLE} marker beside a
     * `$ref` or a union, a 3.0 `nullable: true`, `type: 'null'` or a type list with `null`. Nothing is
     * followed and no `enum` / `const` / union is read — what a validator puts beside a value as its null
     * permission.
     *
     * @param array<array-key, mixed> $schema
     */
    public function declaresNull(array $schema): bool
    {
        if ($this->ownNullable($schema)) {
            return true;
        }
        $type = $schema['type'] ?? null;

        return DtoSchemaKeywords::typeAdmitsNull($type);
    }

    /**
     * Whether a schema's `nullable: true` is honoured: always beside a `$ref` or a union the normalizer
     * marked ({@see SchemaNormalizer::HONOURED_NULLABLE}), and anywhere when `nullable` is a keyword (3.0).
     * The one place a reader asks about the keyword — the generator builds its classifier `openApi30: true`,
     * because it writes `nullable: true` itself as its own spelling of "admits null" in any version.
     *
     * @param array<array-key, mixed> $schema
     */
    public function honoursNullable(array $schema): bool
    {
        return $this->ownNullable($schema);
    }

    /**
     * Whether the component a `$ref` names admits null as a whole ({@see componentAdmitsNull()}),
     * following a chain of bare aliases (`Azure: {$ref: Crate}`) to the component that says so. False
     * for a `$ref` the resolver does not know and at a cycle.
     *
     * @param list<string> $visited the references already followed, against a cycle
     */
    public function referenceAdmitsNull(string $ref, ?string $file = null, array $visited = []): bool
    {
        $key = ($file ?? '') . ' ' . $ref;
        if (in_array($key, $visited, true)) {
            return false;
        }
        $resolved = $this->resolver === null ? null : ($this->resolver)($ref, $file);
        if ($resolved === null) {
            return false;
        }
        [$definition, $declaredIn] = $resolved;
        $visited[] = $key;
        if ($this->componentAdmitsNull(definition: $definition, file: $declaredIn, visited: $visited)) {
            return true;
        }
        $next = $definition['$ref'] ?? null;

        return is_string($next) && $this->referenceAdmitsNull(ref: $next, file: $declaredIn, visited: $visited);
    }

    /**
     * A component admits null as a whole: its own spelling says so ({@see declaresNull()}, the 3.1
     * `type: 'null'` aside — a component of that one type is no value of its own), it is a one-member
     * `allOf` of a reference that admits null (bounds beside the `$ref` and annotations beside the
     * `allOf` refuse none), or a `oneOf` / `anyOf` member admits null: the null schema `{type: null}`,
     * an annotated reference that is nullable or names a component admitting null, or an inline member
     * admitting null whose `enum` / `const` leaves null in.
     *
     * @param array<array-key, mixed> $definition
     * @param string|null $file the document `$definition` is written in (null: the root)
     * @param list<string> $visited the references already followed, against a cycle
     */
    public function componentAdmitsNull(array $definition, ?string $file = null, array $visited = []): bool
    {
        if ($this->ownNullable($definition) || is_array($definition['type'] ?? null) && in_array('null', $definition['type'], true)) {
            return true;
        }
        $wrapped = $this->boundedWrappedReference($definition);
        if ($wrapped !== null && $this->referenceAdmitsNull(ref: $wrapped, file: $file, visited: $visited)) {
            return true;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $members = $definition[$keyword] ?? null;
            foreach (is_array($members) ? $members : [] as $member) {
                if (!is_array($member)) {
                    continue;
                }
                if (in_array($member['type'] ?? null, ['null', ['null']], true) && count($member) === 1) {
                    return true;
                }
                $reference = $this->annotatedReference($member);
                if ($reference !== null && ($this->ownNullable($member) || $this->referenceAdmitsNull(ref: $reference, file: $file, visited: $visited))) {
                    return true;
                }
                if (!array_key_exists('$ref', $member) && $this->valuesLeaveNullIn($member) && $this->componentAdmitsNull(definition: $member, file: $file, visited: $visited)) {
                    return true;
                }
            }
        }

        return $this->allOfAdmitsNull(definition: $definition, file: $file, visited: $visited);
    }

    /**
     * Whether the `allOf` takes null: a member does, every other member does or pins no type (`if`,
     * `not`, bounds — what JSON Schema lets null through), and nothing beside it pins one.
     *
     * @param array<array-key, mixed> $definition
     * @param list<string> $visited
     */
    private function allOfAdmitsNull(array $definition, ?string $file, array $visited): bool
    {
        $members = $definition['allOf'] ?? null;
        if (!is_array($members) || $members === [] || array_intersect_key($definition, ['type' => true, 'enum' => true, 'const' => true]) !== []) {
            return false;
        }
        $named = false;
        foreach ($members as $member) {
            if ($member === true) {
                continue;
            }
            if (!is_array($member)) {
                return false;
            }
            $reference = $member['$ref'] ?? null;
            // A member's own spelling says null (`type: [object, null]`) and nothing inside it takes null
            // back out: its `allOf` of objects refuses null whatever its `type` lists.
            $follow = fn(string $ref): ?array => $this->resolver === null ? null : ($this->resolver)($ref, $file)[0] ?? null;
            if (
                is_string($reference)
                ? $this->referenceAdmitsNull(ref: $reference, file: $file, visited: $visited)
                : $this->componentAdmitsNull(definition: $member, file: $file, visited: $visited) && in_array('null', SchemaKinds::admitted(schema: $member, target: $follow, convention: false), true)
            ) {
                $named = true;
            } elseif (array_intersect_key($member, self::TYPE_PINNING_KEYWORDS) !== []) {
                return false;
            }
        }

        return $named;
    }

    /**
     * @param array<array-key, mixed>|bool $node
     */
    public function classify(array|bool $node): SchemaClassification
    {
        if (is_bool($node)) {
            return new SchemaClassification(kind: SchemaClassification::KIND_MIXED, admitsNull: $node);
        }
        $annotations = $this->annotations($node);
        $ownNull = $this->ownNullable($node);

        $reference = $this->referenceOf($node);
        if ($reference !== null) {
            return new SchemaClassification(
                kind: SchemaClassification::KIND_REFERENCE,
                admitsNull: $ownNull,
                reference: $reference,
                component: $this->componentOf($reference),
                annotations: $annotations,
            );
        }

        foreach (['oneOf', 'anyOf'] as $keyword) {
            $members = $node[$keyword] ?? null;
            if (!is_array($members) || !array_is_list($members)) {
                continue;
            }
            /** @var list<array<array-key, mixed>|bool> $members */
            if (is_array($node['discriminator'] ?? null)) {
                return new SchemaClassification(
                    kind: SchemaClassification::KIND_DISCRIMINATED_UNION,
                    admitsNull: $ownNull || $this->anyMemberAdmitsNull($members),
                    annotations: $annotations,
                    members: $members,
                );
            }
            $other = $this->nullPairOther($members);
            if ($other !== null) {
                $inner = $this->classify($other);

                return new SchemaClassification(
                    kind: $inner->kind,
                    admitsNull: true,
                    reference: $inner->reference,
                    component: $inner->component,
                    annotations: $annotations + $inner->annotations,
                    scalarType: $inner->scalarType,
                    temporalFormat: $inner->temporalFormat,
                    members: $members,
                );
            }

            return new SchemaClassification(
                kind: SchemaClassification::KIND_UNION,
                admitsNull: $ownNull || $this->anyMemberAdmitsNull($members),
                annotations: $annotations,
                members: $members,
            );
        }

        return $this->classifiedByType(node: $node, admitsNull: $ownNull, annotations: $annotations);
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, mixed> $annotations
     */
    private function classifiedByType(array $node, bool $admitsNull, array $annotations): SchemaClassification
    {
        $types = $node['type'] ?? null;
        $types = is_string($types) ? [$types] : (is_array($types) ? array_values($types) : []);
        $nonNull = array_values(array_filter($types, static fn(mixed $type): bool => $type !== 'null'));
        $admitsNull = $admitsNull || in_array('null', $types, true);
        $enum = $node['enum'] ?? null;
        if (is_array($enum) && in_array(null, $enum, true)) {
            $admitsNull = true;
        }
        $onlyNull = $types !== [] && $nonNull === []
            || array_key_exists('const', $node) && $node['const'] === null
            || $enum === [null];
        if ($onlyNull) {
            return new SchemaClassification(kind: SchemaClassification::KIND_NULL, admitsNull: true, annotations: $annotations);
        }
        $type = count($nonNull) === 1 && is_string($nonNull[0]) ? $nonNull[0] : null;
        if (count($nonNull) > 1) {
            return new SchemaClassification(kind: SchemaClassification::KIND_MIXED, admitsNull: $admitsNull, annotations: $annotations);
        }
        if ($type === 'array' || $type === null && array_key_exists('items', $node)) {
            return new SchemaClassification(kind: SchemaClassification::KIND_LIST, admitsNull: $admitsNull, annotations: $annotations);
        }
        if ($type === 'object' || $type === null && (array_key_exists('properties', $node) || array_key_exists('additionalProperties', $node) || array_key_exists('allOf', $node))) {
            $isMap = !array_key_exists('properties', $node) && !array_key_exists('allOf', $node) && is_array($node['additionalProperties'] ?? null);

            return new SchemaClassification(
                kind: $isMap ? SchemaClassification::KIND_MAP : SchemaClassification::KIND_OBJECT,
                admitsNull: $admitsNull,
                annotations: $annotations,
            );
        }
        $scalarType = in_array($type, self::SCALAR_TYPES, true) ? $type : null;
        $isEnum = is_array($enum) || array_key_exists('const', $node);
        if ($scalarType === null && !$isEnum) {
            return new SchemaClassification(kind: SchemaClassification::KIND_MIXED, admitsNull: $admitsNull || $types === [], annotations: $annotations);
        }
        $format = $node['format'] ?? null;

        return new SchemaClassification(
            kind: $isEnum ? SchemaClassification::KIND_ENUM : SchemaClassification::KIND_SCALAR,
            admitsNull: $admitsNull,
            annotations: $annotations,
            scalarType: $scalarType,
            temporalFormat: $scalarType === 'string' && in_array($format, self::TEMPORAL_FORMATS, true) ? $format : null,
        );
    }

    /**
     * The `$ref` of a bare reference whose siblings only annotate it (`{$ref: Olive, title: Fern}`, an
     * `x-` extension, a `nullable` of either version); null for anything else, a wrapper included.
     *
     * @param array<array-key, mixed>|bool|null $node
     */
    public function annotatedReference(array|bool|null $node): ?string
    {
        if (!is_array($node)) {
            return null;
        }
        $ref = $node['$ref'] ?? null;

        return is_string($ref) && $this->onlyReferenceAnnotations($node, '$ref') ? $ref : null;
    }

    /**
     * The `$ref` a COMPONENT consists of when it names no class of its own: a `$ref` with nothing beside it
     * but annotations, resource keywords (`$id`, `$anchor`, `$schema`, `$defs`), `x-` extensions and a
     * `nullable` — an alias, which the normalizer has already followed wherever it is named (rule 5).
     *
     * @param array<array-key, mixed> $node
     */
    public function aliasTarget(array $node): ?string
    {
        $ref = $node['$ref'] ?? null;
        if (!is_string($ref)) {
            return null;
        }
        foreach ($node as $keyword => $value) {
            $keyword = (string)$keyword;
            if (
                $keyword !== '$ref'
                && !str_starts_with($keyword, 'x-')
                && !in_array($keyword, self::ALIAS_KEYWORDS, true)
                && !($keyword === 'nullable' && $value === true)
            ) {
                return null;
            }
        }

        return $ref;
    }

    /**
     * The `$ref` a node consists of, whatever stands beside it: its own `$ref`, or the annotated
     * reference ({@see annotatedReference()}) a one-member `allOf` wraps — at a component's top that is
     * the parent or the aliased component.
     *
     * @param array<array-key, mixed> $node
     */
    public function consistsOfReference(array $node): ?string
    {
        $ref = $node['$ref'] ?? null;

        return is_string($ref) ? $ref : $this->wrappedReference($node);
    }

    /**
     * The `$ref` of the annotated reference ({@see annotatedReference()}) a one-member `allOf` wraps,
     * whatever stands beside the `allOf`; null otherwise.
     *
     * @param array<array-key, mixed> $node
     */
    public function wrappedReference(array $node): ?string
    {
        $members = $node['allOf'] ?? null;

        return is_array($members) && count($members) === 1 ? $this->annotatedReference($members[0] ?? null) : null;
    }

    /**
     * The `$ref` a node is at a use site: a bare `$ref` (annotations and internal keys beside it), or the
     * one-member wrapper `{allOf: [{$ref: X}], A}` with annotations (and a 3.0 `nullable`) only beside it.
     *
     * @param array<array-key, mixed> $node
     */
    private function referenceOf(array $node): ?string
    {
        $ref = $node['$ref'] ?? null;
        if (is_string($ref)) {
            return $this->onlyReferenceAnnotations($node, '$ref') ? $ref : null;
        }
        $members = $node['allOf'] ?? null;
        if (!is_array($members) || count($members) !== 1 || !array_is_list($members) || !is_array($members[0])) {
            return null;
        }
        $member = $members[0];
        if (array_keys($member) !== ['$ref'] || !is_string($member['$ref'])) {
            return null;
        }

        return $this->onlyReferenceAnnotations($node, 'allOf') ? $member['$ref'] : null;
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function onlyReferenceAnnotations(array $node, string $holder): bool
    {
        foreach (array_keys($node) as $keyword) {
            $keyword = (string)$keyword;
            if ($keyword === $holder || str_starts_with($keyword, 'x-') || in_array($keyword, self::REFERENCE_ANNOTATIONS, true)) {
                continue;
            }
            if ($keyword === 'nullable') {
                // 3.0: the reference or null; 3.1: no keyword, an annotation the generator ignores.
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * The reference of a null pair written as a union — `anyOf` / `oneOf: [{$ref: X, A}, {type: null}]`,
     * either order, A annotations ({@see annotatedReference()}) — with the keyword it is written under:
     * "X or null", the 3.1 spelling of a nullable reference. `anyOf` is read first. Null for any other node.
     *
     * @param array<array-key, mixed> $node
     * @return array{keyword: string, ref: string}|null
     */
    public function nullPairedReference(array $node): ?array
    {
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $members = $node[$keyword] ?? null;
            if (!is_array($members) || !array_is_list($members)) {
                continue;
            }
            $other = $this->nullPairOther($members);
            $ref = is_array($other) ? $this->annotatedReference($other) : null;
            if ($ref !== null) {
                return ['keyword' => $keyword, 'ref' => $ref];
            }
        }

        return null;
    }

    /**
     * The `$ref` of `{allOf: [{$ref: X, <bounds>}], <annotations>}` — a `nullable` of either value
     * beside it; null for anything else.
     *
     * @param array<array-key, mixed> $node
     */
    private function boundedWrappedReference(array $node): ?string
    {
        $members = $node['allOf'] ?? null;
        if (!is_array($members) || count($members) !== 1) {
            return null;
        }
        $member = array_values($members)[0];
        if (!is_array($member) || !is_string($member['$ref'] ?? null)) {
            return null;
        }
        foreach (array_keys($node) as $keyword) {
            $keyword = (string)$keyword;
            if ($keyword !== 'allOf' && $keyword !== 'nullable' && !$this->isAnnotation($keyword)) {
                return null;
            }
            if ($keyword !== 'allOf' && array_key_exists($keyword, $member)) {
                return null;
            }
        }
        foreach (array_keys($member) as $keyword) {
            $keyword = (string)$keyword;
            if ($keyword !== '$ref' && $keyword !== 'nullable' && !in_array($keyword, self::REFERENCE_BOUNDS, true) && !$this->isAnnotation($keyword)) {
                return null;
            }
        }

        return $member['$ref'];
    }

    private function isAnnotation(string $keyword): bool
    {
        return str_starts_with($keyword, 'x-') || in_array($keyword, self::REFERENCE_ANNOTATIONS, true);
    }

    /**
     * Whether a member's `enum` / `const`, if it has one, still lets null through — `{type: string,
     * nullable: true, enum: [alpha]}` matches no null, whatever `nullable` says.
     *
     * @param array<array-key, mixed> $member
     */
    private function valuesLeaveNullIn(array $member): bool
    {
        if (array_key_exists('const', $member) && $member['const'] !== null) {
            return false;
        }

        return !is_array($member['enum'] ?? null) || in_array(null, $member['enum'], true);
    }

    private function componentOf(string $reference): ?string
    {
        $at = strrpos($reference, self::COMPONENT_PATH);
        if ($at === false) {
            return null;
        }
        $name = substr($reference, $at + strlen(self::COMPONENT_PATH));

        return $name === '' || str_contains($name, '/') ? null : $name;
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function ownNullable(array $node): bool
    {
        // The marker stands beside a `$ref`, or beside the `nullable: true` of an inline union; left behind
        // on the body a reference was inlined as, it speaks for no reference.
        $union = is_array($node['oneOf'] ?? null) || is_array($node['anyOf'] ?? null);
        $marked = ($node[SchemaNormalizer::HONOURED_NULLABLE] ?? null) === true
            && (is_string($node['$ref'] ?? null) || $union && ($node['nullable'] ?? null) === true);

        return $marked || $this->openApi30 && ($node['nullable'] ?? null) === true;
    }

    /**
     * The non-null member of `[S, {type: null}]` (either order); null for any other union.
     *
     * @param list<array<array-key, mixed>|bool> $members
     * @return array<array-key, mixed>|bool|null
     */
    private function nullPairOther(array $members): array|bool|null
    {
        if (count($members) !== 2) {
            return null;
        }
        foreach ([0, 1] as $index) {
            if ($members[$index] === ['type' => 'null']) {
                return $members[1 - $index];
            }
        }

        return null;
    }

    /**
     * @param list<array<array-key, mixed>|bool> $members
     */
    private function anyMemberAdmitsNull(array $members): bool
    {
        foreach ($members as $member) {
            if (!is_array($member) || array_key_exists('$ref', $member)) {
                continue;
            }
            if ($this->classify($member)->admitsNull) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $node
     * @return array<string, mixed>
     */
    private function annotations(array $node): array
    {
        $annotations = [];
        foreach ($node as $keyword => $value) {
            $keyword = (string)$keyword;
            if (in_array($keyword, self::DOC_ANNOTATIONS, true) || str_starts_with($keyword, 'x-') && !str_starts_with($keyword, self::INTERNAL_PREFIX)) {
                $annotations[$keyword] = $value;
            }
        }

        return $annotations;
    }
}
