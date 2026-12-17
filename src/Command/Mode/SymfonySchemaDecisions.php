<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\KeywordCoverage;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\PropertyDetails;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaBranches;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaNames;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistry;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use OpenapiPhpDtoGenerator\Service\DtoValidator;

/**
 * What symfony mode decides about a schema before `SymfonyEmitter` writes it: which unions, lists and
 * maps are held as the decoded value rather than built into classes (and the extracted constraints
 * rewritten to match), which keywords the `#[Assert\*]` attributes cover and which fall to the
 * interpreter callback, and the constraint specs those attributes are written from.
 *
 * Asked by `SymfonyEmitter` only, and it asks nothing back: it reads the run's services and keeps no
 * state of its own. Made with the emitter, see `DtoGenerator::beginRun()`.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class SymfonySchemaDecisions
{
    /**
     * Container keywords an `Assert\AtLeastOneOf` branch has no spelling for — see
     * `anyOfBranchOutgrowsItsAttribute()`.
     *
     * @var array<int, string>
     */
    private const array SYMFONY_UNSPELLED_CONTAINER_KEYWORDS = [
        'minItems',
        'maxItems',
        'uniqueItems',
        'contains',
        'minContains',
        'maxContains',
        'prefixItems',
        'unevaluatedItems',
        'additionalProperties',
        'unevaluatedProperties',
        'patternProperties',
        'propertyNames',
        'minProperties',
        'maxProperties',
        'required',
        'dependentRequired',
        'dependentSchemas',
        'not',
        'allOf',
        'anyOf',
        'oneOf',
        'if',
        'enum',
        'const',
    ];

    public function __construct(
        private readonly GenerationRun $run,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly InheritanceModel $inheritance,
        private readonly UnionModel $unions,
        private readonly NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
        private readonly PropertyDetails $details,
        private readonly TypeResolver $types,
        private readonly SchemaClassifier $schemaClassifier,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly DtoParts $parts,
    ) {
    }

    /**
     * A property whose `oneOf`/`anyOf` has a free-form `{type: object}` member beside a generated
     * class, held as the plain `array` the free-form member is. A member that declares no properties
     * but closes the object (`additionalProperties: false`) is held so as well: the empty class it
     * became dropped every key, so the extra one it forbids was never seen.
     *
     * Typed `Lime|array`, the serializer tried the class first, and under `#[MapRequestPayload]` the
     * object it could not build was a collected error: `{"fox": {"any": 1}}` was refused for a missing
     * `hue`, and `{"fox": {"hue": 5}}` for its type, although the free-form member admits both. Any
     * object the class admits the free-form member admits too, so the class is never needed to hold
     * the value; the callback still judges the whole `anyOf` / `oneOf` against the decoded array.
     *
     * A list member beside classes the serializer cannot pass over is held so too
     * (`symfonyListBesideUnskippableClasses()`), and so is a union with a discriminated union as a
     * member (`symfonyUnionNestsDiscriminatedUnion()`).
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, SchemaProperty>
     */
    public function symfonyWithFreeFormObjectUnionsHeldAsArray(string $className, array $properties): array
    {
        $schemaProperties = $this->run->dtoSchemas[$className]['properties'] ?? null;
        if (!is_array($schemaProperties)) {
            return $properties;
        }
        foreach ($properties as $index => $property) {
            $schema = $schemaProperties[$property['openApiName']] ?? null;
            if (
                !is_array($schema)
                || (
                    !$this->symfonyUnionHasFreeFormObjectMember(schema: $schema, sourceFile: $this->shapes->getSchemaSourceFile($className))
                    && !$this->symfonyListBesideUnskippableClasses($property['type'])
                    && !$this->symfonyUnionNestsDiscriminatedUnion(schema: $schema, sourceFile: $this->shapes->getSchemaSourceFile($className))
                    && !$this->symfonyUnionHasMemberWrittenElsewhere($schema)
                )
            ) {
                continue;
            }
            $members = $this->details->topLevelTypeMembers(ltrim($property['type'], '?'));
            $kept = [];
            $droppedAClass = false;
            foreach ($members as $member) {
                $short = PhpEmission::shortClassName($member);
                if (array_key_exists($short, $this->run->dtoSchemas) && !array_key_exists($short, $this->run->enumSchemas)) {
                    $droppedAClass = true;

                    continue;
                }
                $kept[] = $member;
            }
            if (!$droppedAClass) {
                continue;
            }
            if (!in_array('array', $kept, true)) {
                $kept[] = 'array';
            }
            $properties[$index]['type'] = (str_starts_with($property['type'], '?') ? '?' : '') . implode('|', $kept);
        }

        return $properties;
    }

    /**
     * Whether a union has an `array` member beside generated classes the serializer, trying a class
     * first, does not fall through to the list from (`symfonyWithFreeFormObjectUnionsHeldAsArray()`
     * holds it as the decoded array then, as the yii3 mode and a union component already are):
     *
     * - two or more classes (`ProbeVoleAnyOf1|array|ProbeVoleAnyOf3`): extra attributes are refused
     *   beside ONE class only (`symfonyContextAttribute()`), so a list became an empty first class —
     *   `["g", "g"]` passed a list of at most one integer, and a valid `[1]` lost its items;
     * - one class that requires a key (`ProbeWren|array`): under `#[MapRequestPayload]` the key the list
     *   lacks is a COLLECTED error rather than a thrown one, so the serializer never tried `array`, and
     *   every list was refused for the missing key.
     */
    private function symfonyListBesideUnskippableClasses(string $phpType): bool
    {
        if (!$this->parts->unionHasArrayMember($phpType)) {
            return false;
        }
        $classes = [];
        foreach ($this->unions->unionMembersBesideNull($phpType) as $member) {
            $short = PhpEmission::shortClassName($member);
            if (array_key_exists($short, $this->run->dtoSchemas) && !array_key_exists($short, $this->run->enumSchemas) && !$this->shapes->rendersAsUnion($this->run->dtoSchemas[$short])) {
                $classes[] = $short;
            }
        }

        return count($classes) >= 2
            || (count($classes) === 1 && $this->details->allOfRequiredNames($this->run->dtoSchemas[$classes[0]]) !== []);
    }

    /**
     * Whether a reference names a discriminated union one of whose members is a class another document's
     * own run writes (`memberIsWrittenByItsOwnDocument()`). Such a member implements no interface of this
     * document, so the serializer could not put it into a property typed with the union: `{"pet":
     * {"kind": "dog"}}` was a 500. The value is held as the decoded array, and the member its tag names
     * judges it, as for a union nested in a union (`symfonyUnionNestsDiscriminatedUnion()`).
     *
     * Any spelling of the reference counts (`unionReferenceTheSchemaConsistsOf()`): beside a null,
     * `anyOf: [$ref Teal, {type: null}]` stayed typed `Teal|array|null`, and the serializer refused the
     * member it built for not being a Teal.
     *
     * @param array<mixed> $schema
     */
    public function symfonyUnionHasMemberWrittenElsewhere(array $schema): bool
    {
        $ref = $this->unions->unionReferenceTheSchemaConsistsOf($schema)['ref'] ?? null;

        return $ref !== null
            && str_starts_with($ref, '#/components/schemas/')
            && $this->constraints->symfonyUnionClassHasMemberWrittenElsewhere(SchemaNames::schemaClassName(substr($ref, strlen('#/components/schemas/'))));
    }

    /**
     * Whether a `oneOf` / `anyOf` has a member that is itself a discriminated union — `oneOf: [{oneOf:
     * [$ref Circle, $ref Square], discriminator: …}, {type: string}]`. The property is typed
     * `Circle|Square|string`, the `discriminator` having no interface to sit on, and the serializer tried
     * `Circle` first: `{"kind": "square"}` failed its `kind` enum, a COLLECTED error under
     * `#[MapRequestPayload]`, so `Square` was never tried and a valid object was refused. Held as the
     * decoded array, the callback judges it against the member its tag names.
     *
     * A `$ref` to a union component written out where it is used (`Pet: {anyOf: [{anyOf: […],
     * discriminator: …}, {type: integer}]}`) is that union: read only inline, `crane: $ref Pet` was typed
     * `Cobalt|Mauve|int` and refused a valid `Mauve` for Cobalt's `kind` enum.
     *
     * @param array<mixed> $schema
     * @param string|null $sourceFile the document the schema is written in
     */
    private function symfonyUnionNestsDiscriminatedUnion(array $schema, int $depth = 0, ?string $sourceFile = null): bool
    {
        // `allOf: [$ref Pet]` is the same reference spelled longer: read only as `$ref`, the wrapped one
        // was typed `Jade|Ivory` and refused a valid Jade for Ivory's `kind` enum.
        $ref = $this->shapes->referenceOrSingleRefAllOf($schema);
        if (is_string($ref) && $depth < 8) {
            $aliased = $this->registry->scalarAliasDefinition($ref, $sourceFile);

            return $aliased !== null && $this->symfonyUnionNestsDiscriminatedUnion(schema: $aliased, depth: $depth + 1, sourceFile: $sourceFile);
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (
                    is_array($branch)
                    && is_array($branch['discriminator'] ?? null)
                    && (is_array($branch['oneOf'] ?? null) || is_array($branch['anyOf'] ?? null))
                ) {
                    return true;
                }
                // A branch naming a discriminated union one of whose members another document's own run
                // writes: the serializer built that member through the union's map, and it is no
                // instance of the union the property is typed with — a 500 for `{"kind": "dog"}`.
                if (is_array($branch) && $this->symfonyUnionHasMemberWrittenElsewhere($branch)) {
                    return true;
                }
                // One level further down: `anyOf: [{anyOf: [{type: string}, <discriminated union>]},
                // {type: null}]` spreads the inner union into `string|Amber|Indigo|null` as much as the
                // one-level spelling does, and the serializer built Amber for a valid `circle` the same.
                if (is_array($branch) && $depth < 8 && $this->symfonyUnionNestsDiscriminatedUnion(schema: $branch, depth: $depth + 1, sourceFile: $sourceFile)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Read through a member that is only a union itself — `oneOf: [{oneOf: [{type: object, required:
     * [gecko]}, {…class…}]}, {type: null}]`, the nullable wrapper around the real union. The free-form
     * member one level down was not seen, the class kept in the type, and the serializer built every
     * object into it: `{"gecko": 1}` refused for the `crane` the class requires.
     *
     * @param array<mixed> $schema
     * @param string|null $sourceFile the document the schema is written in: a `$ref` into another file is
     *        relative to it, not to the root document
     */
    private function symfonyUnionHasFreeFormObjectMember(array $schema, int $depth = 0, ?string $sourceFile = null): bool
    {
        // A `$ref` to a union component that is written out where it is used — one with an object
        // held as the decoded array among its members (`isMixedValueUnionSchema()`) — is that union.
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref) && $depth < 8) {
            $aliased = $this->registry->scalarAliasDefinition($ref, $sourceFile);

            return $aliased !== null && $this->symfonyUnionHasFreeFormObjectMember(schema: $aliased, depth: $depth + 1, sourceFile: $sourceFile);
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (is_array($branch) && $this->shapes->isFreeFormObjectSchema($branch)) {
                    return true;
                }
                if (
                    $depth < 8
                    && is_array($branch)
                    && !array_key_exists('$ref', $branch)
                    && !array_key_exists('type', $branch)
                    && !array_key_exists('properties', $branch)
                    && $this->symfonyUnionHasFreeFormObjectMember(schema: $branch, depth: $depth + 1, sourceFile: $sourceFile)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The properties `symfonyWithUndiscriminatedUnionsHeldDecoded()` holds as the decoded value, by
     * OpenAPI name: nothing is built below them, so every keyword there is the callback's.
     *
     * A list of lists of such a union (`array<array<Shade>>`) is one of them too: past the second
     * container the type says `mixed` already, and the union below was left to the class nothing builds
     * there — `{"rows": [[{}]]}` was accepted.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, true>
     */
    public function symfonyUndiscriminatedUnionsHeldDecoded(string $className, array $properties): array
    {
        $schemaProperties = $this->run->dtoSchemas[$className]['properties'] ?? null;
        $held = [];
        foreach ($properties as $property) {
            $schema = is_array($schemaProperties) ? ($schemaProperties[$property['openApiName']] ?? null) : null;
            if (
                $this->symfonyUndiscriminatedUnionHeldType($property['type']) !== $property['type']
                || (is_array($schema) && $this->symfonyContainerHoldsUndiscriminatedUnion(
                    schema: $schema,
                    className: $className,
                    builtTwoDeep: $this->classesTwoContainersDeep($property['type']),
                ))
            ) {
                $held[$property['openApiName']] = true;
            }
        }

        return $held;
    }

    /**
     * Whether a list or map holds, at any depth, an undiscriminated union component of classes — or a
     * DISCRIMINATED one where the serializer builds nothing.
     *
     * A discriminated union component is built through the discriminator map one container down
     * (`array<Shape>`), and that object checks itself. Below a container held as the decoded array it
     * is not: the item of a list of lists or of a map of lists is typed `mixed`, a tuple is a bare
     * `?array` (its `prefixItems` slots and the `items` tail beside them alike), so the value stays the
     * decoded JSON and no #[Assert\Valid] reaches it. Left for the class, the reference extracted to
     * nothing there, and `{"newt": [1, {"vole": "g"}]}` — no tag, a wrong-typed field, a bare string —
     * was accepted. Such a property is written out like the undiscriminated one: members and tag check.
     *
     * A list of lists or a map of lists of one is the exception two containers down: its type names the
     * union (`array<array<Shape>>`, see `nestedContainerValueBaseDocType()`), the serializer builds each
     * item through the discriminator map, and `#[Assert\Valid]` cascades into it — `$builtTwoDeep` lists
     * the classes the property's type names there.
     *
     * @param array<mixed> $schema
     * @param bool $unbuilt whether nothing is built at `$schema` itself already
     * @param list<string> $builtTwoDeep the classes the property's type names two containers deep
     */
    private function symfonyContainerHoldsUndiscriminatedUnion(
        array $schema,
        string $className,
        int $depth = 0,
        bool $unbuilt = false,
        array $builtTwoDeep = [],
    ): bool {
        if ($depth >= 8) {
            return false;
        }
        // A `$ref` to an array alias is that list here: its tuple tail and inner lists are the same
        // unbuilt positions as when written inline (`{"pack": ["x", 5]}` passed for a tuple of Shapes).
        $aliasRef = $this->shapes->referenceOrSingleRefAllOf($schema);
        $alias = $aliasRef === null ? null : $this->registry->arrayAliasDefinition($aliasRef);
        if ($alias !== null) {
            // Keywords beside the reference win over the alias's, as for the constraints.
            $own = [];
            foreach ($schema as $keyword => $value) {
                if ($keyword !== '$ref' && $keyword !== 'allOf') {
                    $own[$keyword] = $value;
                }
            }
            $schema = $own + $alias;
        }
        $positions = [];
        foreach (['items', 'additionalProperties'] as $containerKey) {
            if (is_array($schema[$containerKey] ?? null)) {
                // One container down the serializer builds the item; past that, and in a tuple tail, it
                // builds nothing.
                $inTuple = $containerKey === 'items' && array_key_exists('prefixItems', $schema);
                $positions[] = [
                    $schema[$containerKey],
                    $unbuilt || $inTuple || ($depth >= 1 && !(
                        $depth === 1 && $this->symfonyRefNamesOneOf(schema: $schema[$containerKey], classes: $builtTwoDeep, className: $className)
                    )),
                ];
            }
        }
        foreach (is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [] as $slot) {
            if (is_array($slot)) {
                $positions[] = [$slot, true];
            }
        }
        foreach ($positions as [$inner, $innerUnbuilt]) {
            if (
                $this->symfonyNamesUnbuiltUnionComponent(schema: $inner, className: $className, unbuilt: $innerUnbuilt)
                || $this->symfonyUnionComponentBranchUnbuilt(union: $inner, className: $className)
                || $this->symfonyContainerHoldsUndiscriminatedUnion(
                    schema: $inner,
                    className: $className,
                    depth: $depth + 1,
                    unbuilt: $innerUnbuilt,
                    builtTwoDeep: $builtTwoDeep,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a schema is a `$ref` to one of `$classes`.
     *
     * @param array<mixed> $schema
     * @param list<string> $classes
     */
    private function symfonyRefNamesOneOf(array $schema, array $classes, string $className): bool
    {
        $ref = $schema['$ref'] ?? null;

        return is_string($ref)
            && in_array($this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className)), $classes, true);
    }

    /**
     * The class names a PHP type names two generics deep — `Shape` of `?array<array<Shape>>` and of
     * `array<string, array<?Shape>>`.
     *
     * @return list<string>
     */
    private function classesTwoContainersDeep(string $type): array
    {
        $classes = [];
        $depth = 0;
        $length = strlen($type);
        for ($i = 0; $i < $length;) {
            if (preg_match('/\G\\\?[A-Z][A-Za-z0-9_\\\]*/', $type, $match, 0, $i) === 1) {
                if ($depth === 2) {
                    $classes[] = PhpEmission::shortClassName(ltrim($match[0], '\\'));
                }
                $i += strlen($match[0]);
                continue;
            }
            $depth += $type[$i] === '<' ? 1 : ($type[$i] === '>' ? -1 : 0);
            $i++;
        }

        return $classes;
    }

    /**
     * Whether a list item, map value or tuple slot names a union component nothing builds: an
     * undiscriminated one anywhere, a discriminated one where `$unbuilt` (see
     * `symfonyContainerHoldsUndiscriminatedUnion()`).
     *
     * @param array<mixed> $schema
     */
    private function symfonyNamesUnbuiltUnionComponent(array $schema, string $className, bool $unbuilt): bool
    {
        $ref = $schema['$ref'] ?? null;
        if (!is_string($ref)) {
            return false;
        }
        $refClass = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
        if ($this->unions->isUnhydratableUnionClass($refClass) || $this->constraints->symfonyUnionClassHasMemberWrittenElsewhere($refClass)) {
            return true;
        }
        $definition = $this->run->dtoSchemas[$refClass] ?? null;

        return $unbuilt
            && array_key_exists($refClass, $this->run->discriminatorSchemas)
            && is_array($definition)
            && $this->shapes->rendersAsUnion($definition);
    }

    /**
     * Whether a list item or map value is a `oneOf`/`anyOf` with a `$ref` to a union COMPONENT
     * (discriminated or not) beside a branch that is not only null: `items: {oneOf: [$ref Shape, {type:
     * string}]}`. The container is typed a bare `array` then, so the serializer builds no member and the
     * item stays the decoded array: "is a Shape" refused every object under `oneOf` and passed it
     * unchecked under `anyOf`. Beside null alone the list is typed `array<?Shape>` and the members are
     * built (or held decoded) as before.
     *
     * @param array<mixed> $union
     */
    private function symfonyUnionComponentBranchUnbuilt(array $union, string $className): bool
    {
        $hasUnionComponent = false;
        $hasOtherValue = false;
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($union[$keyword] ?? null) ? $union[$keyword] : [] as $branch) {
                if (!is_array($branch) || $this->unions->isNullBranch($branch)) {
                    continue;
                }
                $ref = $this->constraints->splitBranchReference($branch)[0];
                $definition = is_string($ref)
                    ? $this->run->dtoSchemas[$this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className))] ?? null
                    : null;
                if (is_array($definition) && $this->shapes->rendersAsUnion($definition)) {
                    $hasUnionComponent = true;

                    continue;
                }
                $hasOtherValue = true;
            }
        }

        return $hasUnionComponent && $hasOtherValue;
    }

    /**
     * The PHP type with every undiscriminated union component of classes in it replaced by the decoded
     * value it is held as, see `symfonyWithUndiscriminatedUnionsHeldDecoded()`.
     */
    private function symfonyUndiscriminatedUnionHeldType(string $type): string
    {
        $topLevel = $this->details->topLevelTypeMembers(ltrim($type, '?'));
        $heldAsMixed = false;
        $replaced = preg_replace_callback(
            pattern: '/\??\\\?[A-Za-z_][A-Za-z0-9_\\\]*/',
            callback: function (array $match) use (&$heldAsMixed): string {
                $class = PhpEmission::shortClassName(ltrim($match[0], '?\\'));
                if (!$this->unions->isUnhydratableUnionClass($class) && !$this->constraints->symfonyUnionClassHasMemberWrittenElsewhere($class)) {
                    return $match[0];
                }
                if (!$this->symfonyUnionHoldsOnlyObjects($class)) {
                    $heldAsMixed = true;

                    return 'mixed';
                }

                // The interface stays beside it: a DTO built by hand — a response — still holds a member.
                return 'array<string, mixed>|' . ltrim($match[0], '?') . (str_starts_with($match[0], '?') ? '|null' : '');
            },
            subject: $type,
        );
        if ($replaced === null || $replaced === $type) {
            return $type;
        }
        // `mixed` admits null and stands in no union: a top-level member held so takes the whole type.
        if ($heldAsMixed) {
            foreach ($topLevel as $member) {
                $class = PhpEmission::shortClassName(ltrim($member, '?\\'));
                if ($this->unions->isUnhydratableUnionClass($class) && !$this->symfonyUnionHoldsOnlyObjects($class)) {
                    return 'mixed';
                }
            }
        }

        return $replaced;
    }

    /**
     * Whether every member of a union component is an object — a generated class, an inline object, or
     * a union of those — so the decoded value it is held as is always an `array`.
     */
    private function symfonyUnionHoldsOnlyObjects(string $class, int $depth = 0): bool
    {
        $schema = $this->run->dtoSchemas[$class] ?? null;
        if (!is_array($schema) || $depth >= 8 || $this->schemaClassifier->honoursNullable($schema)) {
            return false;
        }

        return $this->symfonyBranchesAreObjects(schema: $schema, sourceClass: $class, depth: $depth);
    }

    /**
     * @param array<mixed> $schema
     */
    private function symfonyBranchesAreObjects(array $schema, string $sourceClass, int $depth): bool
    {
        $branches = [];
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                $branches[] = $branch;
            }
        }
        if ($branches === []) {
            return false;
        }
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return false;
            }
            $ref = $branch['$ref'] ?? null;
            if (is_string($ref)) {
                $target = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($sourceClass));
                $definition = $this->run->dtoSchemas[$target] ?? null;
                if (
                    !is_array($definition)
                    || array_key_exists($target, $this->run->enumSchemas)
                    || $this->registry->isScalarAliasSchema($definition)
                    || $this->schemaClassifier->honoursNullable($definition)
                ) {
                    return false;
                }
                if ($this->shapes->rendersAsUnion($definition) && !$this->symfonyUnionHoldsOnlyObjects($target, $depth + 1)) {
                    return false;
                }

                continue;
            }
            if ($this->shapes->isInlineObjectVariant($branch) && !$this->schemaClassifier->honoursNullable($branch)) {
                continue;
            }
            if ($this->symfonyAllOfBranchIsAnObject(branch: $branch, sourceClass: $sourceClass)) {
                continue;
            }
            if (
                $depth < 8
                && !array_key_exists('type', $branch)
                && (array_key_exists('oneOf', $branch) || array_key_exists('anyOf', $branch))
                && $this->symfonyBranchesAreObjects(schema: $branch, sourceClass: $sourceClass, depth: $depth + 1)
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Whether a union branch written as an `allOf` — a `$ref` with siblings arrives as one — is a member
     * class of its own (`collectUnionTypes()`) whose value is never null: one of its parts is typed
     * `object` without `null`, or is a `$ref` to an object component that does not admit null. Counted
     * as something else, the union was held as `mixed` instead of the decoded object.
     *
     * @param array<mixed> $branch
     */
    private function symfonyAllOfBranchIsAnObject(array $branch, string $sourceClass): bool
    {
        if (
            !is_array($branch['allOf'] ?? null)
            || $this->schemaClassifier->honoursNullable($branch)
            || !$this->inheritance->isObjectUnionMemberOfItsOwn($branch, $sourceClass)
        ) {
            return false;
        }
        foreach ($branch['allOf'] as $part) {
            if (!is_array($part) || $this->schemaClassifier->honoursNullable($part)) {
                continue;
            }
            $type = $part['type'] ?? null;
            if ($type === 'object' || (is_array($type) && in_array('object', $type, true) && !in_array('null', $type, true))) {
                return true;
            }
            $ref = $part['$ref'] ?? null;
            if (!is_string($ref)) {
                continue;
            }
            $target = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($sourceClass));
            $definition = $this->run->dtoSchemas[$target] ?? null;
            if (
                is_array($definition)
                && !array_key_exists($target, $this->run->enumSchemas)
                && !$this->registry->isScalarAliasSchema($definition)
                && !$this->shapes->rendersAsUnion($definition)
                && !$this->schemaClassifier->componentAdmitsNull($definition)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A property whose `oneOf`/`anyOf` holds a list of a UNION component beside `null` or a scalar
     * (`oneOf: [{type: array, items: {$ref: Shape}}, {type: integer}]`), typed as that list:
     * `array<Shape>|int`.
     *
     * Typed `array|int`, the serializer kept the items as decoded arrays, and nothing judged them: a
     * union component is not spelled out below the property in this mode (the serializer builds its
     * variants wherever the list is typed — `nestedObjectRefDefinition()`), so the items were left
     * `{type: array}`. `{"quokka": [{"kind": "square", "side": -1}]}` passed a `minimum: 0`, and a tag
     * the mapping does not name passed too. Typed, the variants are built through the discriminator
     * map and cascaded into, as for `type: [array, "null"]`. A list of a plain class is spelled out
     * already and stays as it was.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, SchemaProperty>
     */
    public function symfonyWithUnionListsTyped(string $className, array $properties): array
    {
        $schemaProperties = $this->run->dtoSchemas[$className]['properties'] ?? null;
        if (!is_array($schemaProperties)) {
            return $properties;
        }
        foreach ($properties as $index => $property) {
            $schema = $schemaProperties[$property['openApiName']] ?? null;
            $members = $this->details->topLevelTypeMembers(ltrim($property['type'], '?'));
            if (!is_array($schema) || count(array_keys($members, 'array', true)) !== 1) {
                continue;
            }
            $itemClass = $this->symfonyUnionListItemClass($schema, $className);
            if ($itemClass === null) {
                continue;
            }
            $typed = array_map(
                callback: static fn(string $member): string => $member === 'array' ? 'array<' . $itemClass . '>' : $member,
                array: $members,
            );
            $properties[$index]['type'] = (str_starts_with($property['type'], '?') ? '?' : '') . implode('|', $typed);
        }

        return $properties;
    }

    /**
     * The union component the one list member of a property's `oneOf`/`anyOf` holds, or null.
     *
     * @param array<mixed> $schema
     */
    private function symfonyUnionListItemClass(array $schema, string $className): ?string
    {
        $found = null;
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches)) {
                continue;
            }
            foreach ($branches as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                $type = $branch['type'] ?? null;
                if ($type !== 'array' && !(is_array($type) && in_array('array', $type, true))) {
                    continue;
                }
                // A tuple's leading positions are not the item class: typed `array<Shape>`, the
                // serializer built `[5, {...}]`'s integer as a Shape and refused it. Plain `array`
                // leaves the positions to the emitted tuple checks.
                if ($this->details->hasPrefixItems($branch)) {
                    return null;
                }
                $items = is_array($branch['items'] ?? null) ? $branch['items'] : [];
                $ref = $items['$ref'] ?? null;
                if ($found !== null || !is_string($ref) || array_keys($items) !== ['$ref']) {
                    return null;
                }
                $itemClass = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
                $definition = $this->run->dtoSchemas[$itemClass] ?? null;
                // A union of SCALARS (`Spoke: oneOf: [string, integer]`) is no class: typed
                // `array<Spoke>`, the serializer refused every list as one of a class never written.
                if (
                    !is_array($definition)
                    || $this->registry->isScalarAliasSchema($definition)
                    || ((!is_array($definition['oneOf'] ?? null) || $definition['oneOf'] === [])
                        && (!is_array($definition['anyOf'] ?? null) || $definition['anyOf'] === []))
                ) {
                    return null;
                }
                $found = $itemClass;
            }
        }

        return $found;
    }

    /**
     * The constraints of a whole class, before the callback filter. A `$ref` union branch under a
     * property typed `mixed` names a class nothing hydrates, so those properties are spelled out rather
     * than checked as "is that class".
     *
     * @param array<string, mixed> $schemaDefinition
     * @param array<string, true> $mixedProperties
     * @return array<string, mixed>
     */
    public function symfonyExtractedClassConstraints(string $className, array $schemaDefinition, array $mixedProperties): array
    {
        return $this->shapes->withConstraintSourceOf(
            className: $className,
            extraction: function () use ($className, $schemaDefinition, $mixedProperties): array {
                $classSchema = $this->symfonyWithRawContainerBranchesInlined(
                    classSchema: $this->parts->classSchemaWithInlineAllOfMerged(schemaDefinition: $schemaDefinition, className: $className),
                    className: $className,
                );
                $rawObjectSchemas = $this->symfonyRawObjectSchemasOfHeldClasses(classSchema: $classSchema, className: $className);

                return $this->symfonyWithOwnClassBranchesWrittenOut(
                    constraints: $this->symfonyWithRawObjectSchemasAttached(
                        constraints: $this->constraints->extractValidationConstraints(
                            propertySchema: $this->symfonyWithDiscriminatedUnionPropertiesSpelledOut($this->symfonyNestedClassRefsSpelledOut($classSchema, $className)),
                            unmaterializedProperties: $mixedProperties,
                        ),
                        rawObjectSchemas: $rawObjectSchemas,
                    ),
                    className: $className,
                );
            },
        );
    }

    /**
     * The class's own composition with every `$ref` to a class NESTED in a branch (`oneOf: [{oneOf: [$ref
     * Four]}]`) written out as that class's schema. What the class's callback judges is the class's own view,
     * never an instance of Four, so "is a Four" failed every value: `{"x": 1}` for `allOf: [$ref Two, {oneOf:
     * [{oneOf: [$ref Four]}]}]` matched no branch (5.3.4). A class-level union written directly beside the
     * properties (`oneOf: [$ref A, $ref B]`) keeps its own reading; `properties` are the properties' own.
     *
     * @param array<string, mixed> $schema
     * @param list<string> $visiting
     * @return array<string, mixed>
     */
    private function symfonyNestedClassRefsSpelledOut(array $schema, string $className, int $depth = 0, array $visiting = []): array
    {
        if ($depth > 6) {
            return $schema;
        }
        $ref = $schema['$ref'] ?? null;
        if ($depth >= 2 && is_string($ref) && count($schema) === 1) {
            $refClass = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
            $definition = $this->run->dtoSchemas[$refClass] ?? null;
            if (
                is_array($definition)
                && !in_array($refClass, $visiting, true)
                && !$this->shapes->rendersAsUnion($definition)
                && !array_key_exists($refClass, $this->run->discriminatorSchemas)
            ) {
                return $this->symfonyNestedClassRefsSpelledOut(
                    schema: $this->parts->classSchemaWithInlineAllOfMerged(schemaDefinition: $definition, className: $refClass),
                    className: $refClass,
                    depth: $depth,
                    visiting: [...$visiting, $refClass],
                );
            }

            return $schema;
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            if (!is_array($schema[$keyword] ?? null)) {
                continue;
            }
            foreach ($schema[$keyword] as $index => $branch) {
                if (is_array($branch)) {
                    $schema[$keyword][$index] = $this->symfonyNestedClassRefsSpelledOut($branch, $className, $depth + 1, $visiting);
                }
            }
        }
        foreach (['not', 'if', 'then', 'else'] as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                $schema[$keyword] = $this->symfonyNestedClassRefsSpelledOut($schema[$keyword], $className, $depth + 1, $visiting);
            }
        }

        return $schema;
    }

    /**
     * The written-out schema of each generated class a property holds beside `array` (`array|Pet`), per
     * property and class. The serializer falls back to the array member when it cannot build the class
     * — an unknown or missing tag, `[]`, a key the class refuses — and the branch "is that class" let
     * that raw object through unjudged: `{"tern": {"kind": null}}` and `{"tern": []}` passed `anyOf:
     * [{type: array, minItems: 1}, $ref Pet]`. The interpreter judges such a value against this schema
     * (`x-php-raw-object`), as the runtime validator judges a raw object against the class's metadata.
     *
     * @param array<string, mixed> $classSchema
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function symfonyRawObjectSchemasOfHeldClasses(array $classSchema, string $className): array
    {
        if (!is_array($classSchema['properties'] ?? null)) {
            return [];
        }
        $rendered = $this->symfonyWithFreeFormObjectUnionsHeldAsArray(
            className: $className,
            properties: $this->symfonyWithUnionListsTyped($className, $this->types->getSchemaProperties($className)),
        );
        $schemas = [];
        foreach ($rendered as $property) {
            $typeMembers = array_map(PhpEmission::shortClassName(...), explode('|', ltrim($property['type'], '?')));
            $propertySchema = $classSchema['properties'][$property['openApiName']] ?? null;
            if (!in_array('array', $typeMembers, true) || !is_array($propertySchema)) {
                continue;
            }
            // A property no class member types (`array`, a list of raw objects) hydrates nothing below it:
            // every class a union there names meets the decoded array, an item's included (5.3.8).
            $holdsNoClass = array_filter(
                array: $typeMembers,
                callback: fn(string $member): bool => array_key_exists($member, $this->run->dtoSchemas),
            ) === [];
            foreach ($this->symfonyUnionBranchReferences(schema: $propertySchema, throughContainers: $holdsNoClass) as $ref) {
                $referenced = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
                if ((!$holdsNoClass && !in_array($referenced, $typeMembers, true)) || !array_key_exists($referenced, $this->run->dtoSchemas)) {
                    continue;
                }
                if (array_key_exists($referenced, $schemas[$property['openApiName']] ?? [])) {
                    continue;
                }
                // A class that reaches itself is not written out in place: cycles are folded (5.3.8), and the
                // copy came out empty, which takes every value — the raw object meets its stored schema.
                $folded = $this->nested->refReachesItself($ref) ? $this->constraints->recursiveFoldMarker($referenced) : [];
                if ($folded !== []) {
                    $schemas[$property['openApiName']][$referenced] = $folded;

                    continue;
                }
                // The raw object is no class, so none judges the `allOf` it is built from: below a container.
                $schemas[$property['openApiName']][$referenced] = $this->interpreter->filterInterpreterConstraints(
                    constraints: $this->constraints->extractValidationConstraints($this->symfonyRawContainerInlined(['$ref' => $ref])),
                    allowScalarKeywords: true,
                    belowContainer: true,
                );
            }
        }

        return $schemas;
    }

    /**
     * The class's final constraints with its own branches naming a class pointing at that class's schema for
     * the decoded array — as `symfonyWithOwnClassBranchesWrittenOut()` makes them, again after the steps that
     * put the document's branches back (`DtoParts::withUnevaluatedPropertiesEvaluated()`): those came back as
     * bare "is that class", and a class merged from `allOf: [{oneOf: [$ref Pebble]}, {anyOf: [$ref Hoop, …]}]`
     * refused every payload as matching no `oneOf` branch (5.3.9).
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function symfonyWithOwnClassBranchesFolded(array $constraints, string $className): array
    {
        return $this->symfonyWithOwnClassBranchesWrittenOut(constraints: $constraints, className: $className);
    }

    /**
     * The class's own `oneOf` / `anyOf` branches that name a class, written out (`x-php-raw-object`).
     *
     * The class judges its own payload view, an array, and "is that class" never matches an array: a
     * class merged from `allOf: [{anyOf: [...]}, {oneOf: [{$ref: Probe}]}]` refused every payload as
     * matching no `oneOf` branch, valid ones included (5.3.8). The value is that class's fields, so it is
     * judged against the class written out, as a raw object a property holds is.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function symfonyWithOwnClassBranchesWrittenOut(array $constraints, string $className, int $depth = 0): array
    {
        if ($depth >= 8) {
            return $constraints;
        }
        $written = $constraints;
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            if (!is_array($constraints[$keyword] ?? null)) {
                continue;
            }
            $branches = [];
            foreach ($constraints[$keyword] as $index => $branch) {
                if (!is_array($branch)) {
                    $branches[$index] = $branch;

                    continue;
                }
                $branches[$index] = $this->symfonyWithOwnClassBranchesWrittenOut(
                    constraints: $this->symfonyClassBranchFolded($branch),
                    className: $className,
                    depth: $depth + 1,
                );
            }
            $written[$keyword] = $branches;
        }

        return $written;
    }

    /**
     * A recursive fold with every class branch in it carrying that class written out (`x-php-raw-object`).
     *
     * A fold is re-entered below a raw container, where nothing is built: "is that class" met the decoded
     * array there and refused it. `{"f": [{"z": {"f": [{"y": "s"}]}}]}` was refused for an item whose `z`
     * names the class around the list — the cycle re-entered that class's fold, and its item `oneOf` of
     * classes matched no branch (5.3.8). A built object is still judged by its class alone.
     *
     * @param array<string, mixed> $fold
     * @return array<string, mixed>
     */
    public function symfonyFoldWithClassBranchesWrittenOut(array $fold): array
    {
        return $this->symfonyEveryClassBranchWrittenOut($fold, 0);
    }

    /**
     * A class's constraints with each branch naming a class that reaches itself carrying that class's fold
     * (`x-php-raw-object`), wherever it stands.
     *
     * Such a class is folded, not written out (`NestedContainerValidation`, 5.3.8), and below a raw
     * container the branch met the decoded array as "is that class": `items: {oneOf: [$ref Two, $ref Self]}`
     * refused `{"x": "one"}`, which only the class matches. Other classes stay as they were.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function symfonyCyclicClassBranchesWrittenOut(array $constraints): array
    {
        return $this->symfonyEveryClassBranchWrittenOut($constraints, 0, cyclicOnly: true);
    }

    /**
     * A class branch of a fold pointing at that class's own fold for the decoded array: the class read as a
     * root nothing materializes. Written out in place instead, each class held the next written out, and one
     * schema came to tens of megabytes; through the folds every class is written once.
     *
     * @param array<mixed> $branch
     * @return array<mixed>
     */
    private function symfonyClassBranchFolded(array $branch, bool $cyclicOnly = false): array
    {
        $branchClass = is_string($branch['x-php-instanceof'] ?? null) ? PhpEmission::shortClassName($branch['x-php-instanceof']) : null;
        if ($branchClass === null || array_key_exists('x-php-raw-object', $branch)) {
            return $branch;
        }
        if ($cyclicOnly && !$this->nested->refReachesItself('#/components/schemas/' . $branchClass)) {
            return $branch;
        }
        $marker = $this->constraints->recursiveFoldMarker($branchClass);
        if ($marker !== []) {
            $branch['x-php-raw-object'] = $marker;
        }

        return $branch;
    }

    /**
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function symfonyEveryClassBranchWrittenOut(array $schema, int $depth, bool $cyclicOnly = false): array
    {
        if ($depth >= 24) {
            return $schema;
        }
        $schema = $this->symfonyClassBranchFolded($schema, $cyclicOnly);
        foreach (['oneOf', 'anyOf', 'allOf', 'prefixItems'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $index => $branch) {
                if (is_array($branch)) {
                    $schema[$keyword][$index] = $this->symfonyEveryClassBranchWrittenOut($branch, $depth + 1, $cyclicOnly);
                }
            }
        }
        foreach (['not', 'if', 'then', 'else', 'items', 'additionalProperties', 'contains'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) && !array_is_list($schema[$keyword])) {
                $schema[$keyword] = $this->symfonyEveryClassBranchWrittenOut($schema[$keyword], $depth + 1, $cyclicOnly);
            }
        }
        foreach (['properties', 'patternProperties', 'dependentSchemas'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $name => $child) {
                if (is_array($child)) {
                    $schema[$keyword][$name] = $this->symfonyEveryClassBranchWrittenOut($child, $depth + 1, $cyclicOnly);
                }
            }
        }

        return $schema;
    }

    /**
     * The `$ref`s that stand as branches of a property's `oneOf` / `anyOf`, through `allOf` parts and
     * nested unions.
     *
     * @param array<mixed> $schema
     * @return list<string>
     */
    private function symfonyUnionBranchReferences(array $schema, bool $throughContainers = false, int $depth = 0): array
    {
        if ($depth >= 8) {
            return [];
        }
        $refs = [];
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                $ref = $this->constraints->splitBranchReference($branch)[0];
                if ($ref !== null && $keyword !== 'allOf') {
                    $refs[] = $ref;

                    continue;
                }
                $refs = [...$refs, ...$this->symfonyUnionBranchReferences(schema: $branch, throughContainers: $throughContainers, depth: $depth + 1)];
            }
        }
        foreach ($throughContainers ? self::rawContainerChildren($schema) : [] as $child) {
            $refs = [...$refs, ...$this->symfonyUnionBranchReferences(schema: $child, throughContainers: true, depth: $depth + 1)];
        }

        return $refs;
    }

    /**
     * The subschemas a raw value's parts are judged by: its items, its properties, its other values.
     *
     * @param array<mixed> $schema
     * @return list<array<mixed>>
     */
    private static function rawContainerChildren(array $schema): array
    {
        $children = [];
        foreach (['items', 'additionalProperties'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) && !array_is_list($schema[$keyword])) {
                $children[] = $schema[$keyword];
            }
        }
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $child) {
            if (is_array($child)) {
                $children[] = $child;
            }
        }

        return $children;
    }

    /**
     * The extracted class constraints with each property's "is that class" union branch carrying the
     * class written out, see `symfonyRawObjectSchemasOfHeldClasses()`.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, array<string, array<string, mixed>>> $rawObjectSchemas
     * @return array<string, mixed>
     */
    private function symfonyWithRawObjectSchemasAttached(array $constraints, array $rawObjectSchemas): array
    {
        if ($rawObjectSchemas === [] || !is_array($constraints['properties'] ?? null)) {
            return $constraints;
        }
        $properties = [];
        foreach ($constraints['properties'] as $name => $propertyConstraints) {
            $schemas = $rawObjectSchemas[(string)$name] ?? [];
            $properties[$name] = is_array($propertyConstraints) && $schemas !== []
                ? $this->symfonyClassBranchesWithRawObjectSchema(schema: $propertyConstraints, rawObjectSchemas: $schemas)
                : $propertyConstraints;
        }

        return ['properties' => $properties] + $constraints;
    }

    /**
     * @param array<mixed> $schema
     * @param array<string, array<string, mixed>> $rawObjectSchemas
     * @return array<mixed>
     */
    private function symfonyClassBranchesWithRawObjectSchema(array $schema, array $rawObjectSchemas, int $depth = 0): array
    {
        if ($depth >= 8) {
            return $schema;
        }
        $branchClass = is_string($schema['x-php-instanceof'] ?? null) ? PhpEmission::shortClassName($schema['x-php-instanceof']) : null;
        if (is_string($branchClass) && array_key_exists($branchClass, $rawObjectSchemas)) {
            $schema['x-php-raw-object'] = $rawObjectSchemas[$branchClass];
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $index => $branch) {
                if (is_array($branch)) {
                    $schema[$keyword][$index] = $this->symfonyClassBranchesWithRawObjectSchema(
                        schema: $branch,
                        rawObjectSchemas: $rawObjectSchemas,
                        depth: $depth + 1,
                    );
                }
            }
        }
        // Below a raw value its items and properties are raw too; a hydrated object is still judged by
        // its class, so the written-out schema only ever meets a decoded array.
        foreach (['items', 'additionalProperties'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) && !array_is_list($schema[$keyword])) {
                $schema[$keyword] = $this->symfonyClassBranchesWithRawObjectSchema(
                    schema: $schema[$keyword],
                    rawObjectSchemas: $rawObjectSchemas,
                    depth: $depth + 1,
                );
            }
        }
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $child) {
            if (is_array($child)) {
                $schema['properties'][$name] = $this->symfonyClassBranchesWithRawObjectSchema(
                    schema: $child,
                    rawObjectSchemas: $rawObjectSchemas,
                    depth: $depth + 1,
                );
            }
        }

        return $schema;
    }

    /**
     * The class schema with every container branch of a property's `oneOf` / `anyOf` written out in
     * place, where the property is held as the decoded `array` (`?array`, `array|string`).
     *
     * No class is built below such a property, so a `$ref` there names a class nothing hydrates: as a
     * union branch it became "is that class" and refused every valid object (`{"lynx": {"ka": {…}}}`
     * against a map of a nullable union component), and as a bare `items` / `additionalProperties` it
     * extracted to nothing and accepted every invalid one.
     *
     * Where the property's type names no generated class at all (`oneOf: [{$ref: Teal}, {type: object,
     * additionalProperties: false}]` is held as `?array`), an object `$ref` branch is written out too:
     * "is a Teal" was never true of the array, so `{"panda": -12}` matched no branch and `{}` matched
     * only the closed member.
     *
     * @param array<string, mixed> $classSchema
     * @return array<string, mixed>
     */
    private function symfonyWithRawContainerBranchesInlined(array $classSchema, string $className): array
    {
        if (!is_array($classSchema['properties'] ?? null)) {
            return $classSchema;
        }
        $rawHeld = [];
        // Typed as rendered: a list of a union component beside a scalar is `array<Shape>|int`, and
        // the serializer builds its variants; a union with a free-form or closed empty object member
        // is held as the decoded `array`, its classes dropped.
        $rendered = $this->symfonyWithFreeFormObjectUnionsHeldAsArray(
            className: $className,
            properties: $this->symfonyWithUnionListsTyped($className, $this->types->getSchemaProperties($className)),
        );
        foreach ($rendered as $property) {
            $typeMembers = explode('|', ltrim($property['type'], '?'));
            if (in_array('array', $typeMembers, true)) {
                $rawHeld[$property['openApiName']] = $typeMembers;
            }
        }
        // A union component of classes is held as the decoded object wherever it sits — the property, a
        // list item, a map value: written out in place, members and all.
        $heldDecoded = $this->symfonyUndiscriminatedUnionsHeldDecoded($className, $rendered);
        $properties = [];
        foreach ($classSchema['properties'] as $name => $propertySchema) {
            if (is_array($propertySchema) && array_key_exists((string)$name, $heldDecoded)) {
                $properties[$name] = $this->symfonyNullableLifted($this->symfonyRawContainerInlined($this->symfonyHeldEnumReferencesSpelledOut($propertySchema)));

                continue;
            }
            if (is_array($propertySchema) && array_key_exists((string)$name, $rawHeld)) {
                $propertySchema = $this->symfonyHeldUnionBranchesInlined(
                    schema: $this->symfonyContainerUnionReferenceInlined($propertySchema),
                    className: $className,
                    holdsNoClass: $this->symfonyTypeHoldsNoGeneratedClass($rawHeld[(string)$name]),
                    heldMembers: $rawHeld[(string)$name],
                );
            }
            $properties[$name] = $propertySchema;
        }

        return ['properties' => $properties] + $classSchema;
    }

    /**
     * The enum references below the inline object branches of a held union, spelled as their members
     * (`withEnumReferencesSpelledOut()`); a `$ref` branch of the union itself is left to the branch
     * handling, which writes out what the held type does not name.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function symfonyHeldEnumReferencesSpelledOut(array $schema): array
    {
        if (array_key_exists('$ref', $schema)) {
            return $schema;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $index => $branch) {
                if (is_array($branch) && !array_key_exists('$ref', $branch)) {
                    $schema[$keyword][$index] = $this->symfonyHeldEnumReferencesSpelledOut($branch);
                }
            }
        }
        if (is_array($schema['properties'] ?? null)) {
            $schema = $this->unions->withEnumReferencesSpelledOut($schema);
        }

        return $schema;
    }

    /**
     * The `oneOf` / `anyOf` branches of a union held as the decoded array, see
     * `symfonyWithRawContainerBranchesInlined()` — a union NESTED in a branch included, which is held as
     * the same array.
     *
     * An inline object branch written with `allOf` is merged and written out as well. It was left for
     * the class it names, which the array never becomes: the filter reduced it to `{type: object}`,
     * `required` and `properties` gone, so `{}` matched it — and `{"gecko": 1}` matched it beside the
     * branch that requires `gecko`, refused as matching twice.
     *
     * Where the property holds no generated class, an inline object branch keeps the enums of its
     * properties as their members (`withPropertyEnumsSpelledOut()`): each had moved into a PHP enum the
     * array never holds, and `{"bison": {"raven": 3}}` passed `enum: [0]` beside a map of booleans.
     *
     * A `$ref` branch whose class the held type does not name is written out wherever the type names
     * another: `oneOf: [{enum: [green]}, $ref Umber, {type: object, required: [bison]}]` is held as
     * `ProbeRaven|array`, the enum kept, and "is an Umber" was never true of the array — `{"plover":
     * 65}` was refused.
     *
     * @param array<string, mixed> $schema
     * @param list<string> $heldMembers the members of the held PHP type
     * @return array<string, mixed>
     */
    private function symfonyHeldUnionBranchesInlined(array $schema, string $className, bool $holdsNoClass, array $heldMembers, int $depth = 0): array
    {
        if ($depth >= 8) {
            return $schema;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $index => $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                if ($this->nested->isContainerBranch($branch) || $this->symfonyBranchClassNotHeld(branch: $branch, className: $className, heldMembers: $heldMembers)) {
                    $schema[$keyword][$index] = $this->symfonyRawContainerInlined($branch);

                    continue;
                }
                if (array_key_exists('$ref', $branch)) {
                    continue;
                }
                if ($holdsNoClass) {
                    $branch = $this->symfonyHeldEnumReferencesSpelledOut($this->unions->withPropertyEnumsSpelledOut($branch));
                }
                $branch = $this->symfonyHeldUnionBranchesInlined(
                    schema: $branch,
                    className: $className,
                    holdsNoClass: $holdsNoClass,
                    heldMembers: $heldMembers,
                    depth: $depth + 1,
                );
                // An `allOf` with a `false` member admits nothing, and merged it lost the `false` (5.3.4).
                if (is_array($branch['allOf'] ?? null) && in_array(false, $branch['allOf'], true)) {
                    $branch = false;
                } elseif (is_array($branch['allOf'] ?? null) && $this->interpreter->interpreterShadowType($branch) === 'object') {
                    $branch = $this->symfonyRawContainerInlined($this->parts->classSchemaWithInlineAllOfMerged(schemaDefinition: $branch, className: $className));
                }
                $schema[$keyword][$index] = $branch;
            }
        }

        return $schema;
    }

    /**
     * Whether a union branch is a `$ref` to a class or enum the held PHP type does not name, so the
     * decoded value is never one and the branch has to be judged written out.
     *
     * @param array<mixed> $branch
     * @param list<string> $heldMembers
     */
    private function symfonyBranchClassNotHeld(array $branch, string $className, array $heldMembers): bool
    {
        $ref = $this->constraints->splitBranchReference($branch)[0];
        if ($ref === null) {
            return false;
        }
        $referenced = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));

        return !in_array($referenced, array_map(PhpEmission::shortClassName(...), $heldMembers), true);
    }

    /**
     * Whether a rendered property type names no generated object class: every member a PHP type of its
     * own or a backed enum, so an object the property holds is always the decoded array, never a class
     * the serializer built from one of the union's branches.
     *
     * A backed enum beside the array holds a scalar only. Counted as a class, `ProbeWombatAnyOf2|array`
     * (an integer-enum branch beside an object and a list) left the object branch's property enums to a
     * PHP enum the array never holds, and `{"urchin": 9}` passed `enum: [27, 15]`.
     *
     * @param list<string> $typeMembers
     */
    private function symfonyTypeHoldsNoGeneratedClass(array $typeMembers): bool
    {
        foreach ($typeMembers as $member) {
            $short = PhpEmission::shortClassName($member);
            if (array_key_exists($short, $this->run->dtoSchemas) && !array_key_exists($short, $this->run->enumSchemas)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A property `$ref` to a union component with a container branch (`Amber: {oneOf: [{type: object,
     * additionalProperties: …}, {type: null}]}`), followed through bare aliases, written out in place,
     * so its container branches are judged as the inline union's are — and one with an object held as
     * the decoded array, or a discriminated union as a member. Anything else comes back as is.
     *
     * `{allOf: [$ref Crim]}` is the same reference: left wrapped, the class branch of a union typed
     * `?array` stayed "is an Ivory", which every raw object passed.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function symfonyContainerUnionReferenceInlined(array $propertySchema): array
    {
        $ref = $this->shapes->referenceOrSingleRefAllOf($propertySchema);
        // A union with a member another document writes is held as the decoded array in every spelling
        // (`symfonyUnionHasMemberWrittenElsewhere()`), the one beside a null included: written out here,
        // the null kept as `nullable`.
        $reference = $this->unions->unionReferenceTheSchemaConsistsOf($propertySchema);
        $nullable = false;
        if ($ref === null && $reference !== null && $this->symfonyUnionHasMemberWrittenElsewhere($propertySchema)) {
            $ref = $reference['ref'];
            $nullable = $reference['nullable'];
        }
        $visited = [];
        $definition = null;
        while (is_string($ref) && !in_array($ref, $visited, true)) {
            $visited[] = $ref;
            $definition = $this->registry->localComponentDefinition($ref);
            $ref = SchemaBranches::isAnnotatedReference($this->schemaClassifier, $definition) ? $definition['$ref'] : null;
        }
        if (!is_array($definition)) {
            return $propertySchema;
        }
        $hasContainerBranch = false;
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($definition[$keyword] ?? null) ? $definition[$keyword] : [] as $branch) {
                // An object held as the decoded array (`{type: object, required: [yak]}`) too: the union is
                // then written out where it is used, and its `$ref` branches judge that array, not a class.
                $hasContainerBranch = $hasContainerBranch
                    || (is_array($branch) && ($this->nested->isContainerBranch($branch) || $this->shapes->isDecodedObjectBranch($branch)));
            }
        }
        // A discriminated union member holds the value as the decoded array too
        // (`symfonyUnionNestsDiscriminatedUnion()`), and the members its tag names judge that array.
        if (!$hasContainerBranch && !$this->symfonyUnionNestsDiscriminatedUnion($definition) && !$this->symfonyUnionHasMemberWrittenElsewhere($propertySchema)) {
            return $propertySchema;
        }
        // The members are written out below, so the implicit map — each member named by its schema —
        // is spelled now, while the `$ref`s still name them: read afterwards it was empty, and
        // `{"kind": "zzq"}` passed a discriminated union with a member of another document.
        if (is_array($definition['discriminator'] ?? null) && !array_key_exists('mapping', $definition['discriminator'])) {
            $implicitMapping = $this->shapes->implicitDiscriminatorMapping($definition);
            if ($implicitMapping !== []) {
                $definition['discriminator']['mapping'] = $implicitMapping;
            }
        }
        // The wrapper goes with the reference it held; an `allOf` beside a bare `$ref` stays.
        $referenceKeywords = array_key_exists('$ref', $propertySchema) ? ['$ref'] : ($reference['wrappers'] ?? ['allOf']);
        $own = [];
        foreach ($propertySchema as $keyword => $value) {
            if (!in_array($keyword, $referenceKeywords, true)) {
                $own[$keyword] = $value;
            }
        }
        if ($nullable) {
            $own['nullable'] = true;
        }

        // The component as written still holds `items: {$ref: Indigo, properties: {ferret: …}}`; inlined
        // in that spelling, the keys beside the reference took the place of Indigo's own, which went
        // unchecked. Both halves, as the same union written on the property is judged.
        return $this->registry->objectReferencesWithTheirSiblings($own + $definition);
    }

    /**
     * `nullable: true` beside an inlined union, spelled as the null branch it means.
     *
     * Beside a `oneOf` whose members declare no `type` of their own (`Shape: {type: object, oneOf:
     * [{properties: …}, {properties: …}]}`), the null that `nullable` admits matched EVERY member, and
     * `{"shape": null}` was refused for matching more than one — on a property typed `?Shape`, where the
     * serializer had always let it through.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function symfonyNullableLifted(array $schema): array
    {
        if (!$this->schemaClassifier->honoursNullable($schema)) {
            return $schema;
        }
        $rest = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword !== 'nullable') {
                $rest[$keyword] = $value;
            }
        }

        return ['anyOf' => [['type' => 'null'], $rest]];
    }

    /**
     * A container nothing materializes, its references — union components among them — inlined.
     *
     * @param array<string, mixed> $container
     * @return array<string, mixed>
     */
    private function symfonyRawContainerInlined(array $container): array
    {
        return $this->nested->withUnionComponentsInlined(
            fn(): array => $this->nested->inlineNestedContainerValidation(schema: $container, belowMaterialization: true),
        );
    }

    /**
     * The class schema with each of its properties that names a discriminated union spelled out, and
     * the keywords beside an inline union of classes moved, see `symfonyDiscriminatedUnionSpelledOut()`.
     *
     * @param array<string, mixed> $classSchema
     * @return array<string, mixed>
     */
    private function symfonyWithDiscriminatedUnionPropertiesSpelledOut(array $classSchema): array
    {
        if (!is_array($classSchema['properties'] ?? null)) {
            return $classSchema;
        }
        $properties = [];
        foreach ($classSchema['properties'] as $name => $propertySchema) {
            $properties[$name] = is_array($propertySchema) ? $this->symfonyDiscriminatedUnionSpelledOut($propertySchema) : $propertySchema;
        }

        return ['properties' => $properties] + $classSchema;
    }

    /**
     * Symfony: a `$ref` to a discriminated union component is checked like the same union written
     * inline — each branch "is that class", plus "the tag names the class it sits in". The serializer
     * always builds the class the tag names, so only an object built by hand can disagree, and a
     * response DTO is exactly that: `new Holder(pet: new Cat(kind: 'dog'))` was written out as a dog.
     * The inline spelling had the check until 2.15.145 turned it into an interface of its own.
     *
     * A class's own properties only: two containers down the serializer leaves the value an array (the
     * type there is `mixed`), and a branch "is that class" refused every valid one.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function symfonyDiscriminatedUnionSpelledOut(array $propertySchema): array
    {
        $ref = $propertySchema['$ref'] ?? null;
        if (!is_string($ref) || !str_starts_with($ref, '#/components/schemas/')) {
            return $this->symfonyInlineClassUnionOwnKeywords($propertySchema);
        }
        $targetClass = SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($ref));
        $target = $this->run->dtoSchemas[$targetClass] ?? null;
        if (!is_array($target) || !is_array($target['discriminator'] ?? null) || !is_array($target['discriminator']['mapping'] ?? null)) {
            return $propertySchema;
        }
        $unionKey = is_array($target['oneOf'] ?? null) ? 'oneOf' : (is_array($target['anyOf'] ?? null) ? 'anyOf' : null);
        if ($unionKey === null) {
            return $propertySchema;
        }
        $spelled = [];
        foreach ($propertySchema as $keyword => $value) {
            if ($keyword !== '$ref') {
                $spelled[$keyword] = $value;
            }
        }
        $spelled = $this->symfonyWithKeywordsBesideClassUnion(
            schema: $spelled,
            own: array_intersect_key($target, ['properties' => true, 'required' => true]),
            members: $this->symfonyUnionRefMembers($targetClass),
        );

        return [...$spelled, $unionKey => $target[$unionKey], 'discriminator' => $target['discriminator']];
    }

    /**
     * An inline `oneOf` / `anyOf` of classes with `properties` / `required` of its own beside it, those
     * moved where `symfonyWithKeywordsBesideClassUnion()` says. Left on the property, a `required` name
     * no member declares refused every payload — the built member cannot show the key — and a scalar
     * keyword under `properties` was taken for one a class attribute checks. Anything else as it is.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function symfonyInlineClassUnionOwnKeywords(array $propertySchema): array
    {
        if (!array_key_exists('properties', $propertySchema) && !array_key_exists('required', $propertySchema)) {
            return $propertySchema;
        }
        $keywords = array_values(array_intersect(['oneOf', 'anyOf'], array_keys($propertySchema)));
        if (count($keywords) !== 1 || !is_array($propertySchema[$keywords[0]])) {
            return $propertySchema;
        }
        $members = [];
        foreach ($propertySchema[$keywords[0]] as $branch) {
            if (is_array($branch) && array_keys($branch) === ['type'] && $branch['type'] === 'null') {
                continue;
            }
            $member = SchemaBranches::isAnnotatedReference($this->schemaClassifier, $branch)
                ? $this->registry->schemaRefToClassName($branch['$ref'])
                : null;
            if ($member === null || !array_key_exists($member, $this->run->dtoSchemas)) {
                return $propertySchema;
            }
            $members[] = $member;
        }
        $rest = [];
        foreach ($propertySchema as $keyword => $value) {
            if (!in_array($keyword, ['properties', 'required'], true)) {
                $rest[$keyword] = $value;
            }
        }

        return $this->symfonyWithKeywordsBesideClassUnion(
            schema: $rest,
            own: array_intersect_key($propertySchema, ['properties' => true, 'required' => true]),
            members: $members,
        );
    }

    /**
     * The `properties` and `required` a union of classes carries beside its `oneOf` / `anyOf`, added to
     * the schema as one more `allOf` branch. JSON Schema applies them to the same value, so a
     * component's `value: {type: integer}` refuses `{"kind": "mail", "value": "x"}` where `Mail`
     * declares `value`.
     *
     * Only what the built member can show: the serializer keeps no key the member does not declare,
     * so such a key is dropped unchecked (README.support-matrix, "a property beside a union of
     * classes"), and a `required` name some member lacks is left out — it would refuse every payload
     * of that member. Spelled `{if: {type: object}, then: {…}}`, the same assertion — `properties` and
     * `required` say nothing about a value that is not an object — because the interpreter judges
     * such a branch with its scalar keywords: on the property itself a scalar keyword is taken for one
     * a class attribute checks, and an `allOf` branch with `properties` for one the nested class
     * cascades into.
     *
     * @param array<string, mixed> $schema
     * @param array<mixed> $own
     * @param array<int, string> $members
     * @return array<string, mixed>
     */
    private function symfonyWithKeywordsBesideClassUnion(array $schema, array $own, array $members): array
    {
        $kept = [];
        if (is_array($own['properties'] ?? null) && $own['properties'] !== []) {
            $kept['properties'] = $own['properties'];
        }
        $required = [];
        foreach (is_array($own['required'] ?? null) ? $own['required'] : [] as $name) {
            $everyMemberDeclares = $members !== [];
            foreach ($members as $member) {
                $everyMemberDeclares = $everyMemberDeclares && is_array($this->run->dtoSchemas[$member]['properties'][$name] ?? null);
            }
            if (is_string($name) && $everyMemberDeclares) {
                $required[] = $name;
            }
        }
        if ($required !== []) {
            $kept['required'] = $required;
        }
        if ($kept === []) {
            return $schema;
        }

        return [
            ...$schema,
            'allOf' => [...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []), ['if' => ['type' => 'object'], 'then' => $kept]],
        ];
    }

    /**
     * The generated classes a union schema names through its `oneOf` / `anyOf` `$ref` branches.
     *
     * @return array<int, string>
     */
    public function symfonyUnionRefMembers(string $className): array
    {
        $schema = $this->run->dtoSchemas[$className] ?? [];
        $members = [];
        foreach (['oneOf', 'anyOf'] as $unionKey) {
            foreach (is_array($schema[$unionKey] ?? null) ? $schema[$unionKey] : [] as $branch) {
                $ref = is_array($branch) ? ($branch['$ref'] ?? null) : null;
                if (!is_string($ref)) {
                    continue;
                }
                $member = $this->registry->schemaRefToClassName($ref);
                if (array_key_exists($member, $this->run->dtoSchemas)) {
                    $members[] = $member;
                }
            }
        }

        return $members;
    }

    /**
     * The constraints the attributes are read from: scalar `allOf` folded, and without the keywords the
     * PHP type does not pin.
     *
     * @param SchemaProperty $property
     * @return array<string, mixed>
     */
    public function symfonyAttributeConstraints(array $property): array
    {
        return $this->parts->withoutKeywordsTheTypeDoesNotPin(
            schema: $this->interpreter->foldScalarAllOfConstraints(
                constraints: is_array($property['constraints'] ?? null) ? $property['constraints'] : [],
            ),
            phpType: $property['type'],
        );
    }

    /**
     * @param SchemaProperty $property
     */
    public function shouldSkipSymfonyScalarAttributesForProperty(array $property): bool
    {
        // The callback took them: an attribute would check the default the property holds.
        if ($this->symfonyDefaultBreaksItsKeywords($property)) {
            return true;
        }
        if (preg_match('/[|&]/', $property['type']) === 1) {
            return false;
        }

        $baseType = ltrim($property['type'], '?');
        $short = PhpEmission::shortClassName($baseType);
        if (array_key_exists($short, $this->run->enumSchemas)) {
            return true;
        }

        return $baseType === 'DateTimeImmutable';
    }

    /**
     * Maps the scalar/value-level OpenAPI constraints of a (sub)schema to Symfony constraint
     * specs: [{name, args}]. Shared by property attributes and by #[Assert\All] item constraints.
     * Cross-field / structural keywords are validated by the class-level callback block instead.
     *
     * @param array<string, mixed> $constraints
     * @return array<int, array{name: string, args: string}>
     */
    public function scalarConstraintSpecs(array $constraints, bool $inAnyOfBranch = false): array
    {
        return $this->scalarConstraintSpecList($constraints, $inAnyOfBranch)['specs'];
    }

    /**
     * The same specs, plus the KEYWORDS they enforce.
     *
     * Reported from here rather than re-derived, for the reason laravel's `laravelSchemaRuleSpec()`
     * reports its own `consumed`: a second reading of these branches would drift from them, and the
     * whole point of the list is that the callback drops exactly what an attribute already covers.
     * `type` is deliberately absent — no spec here asserts it, so the callback keeps it.
     *
     * @param array<string, mixed> $constraints
     * @return array{specs: array<int, array{name: string, args: string}>, covered: array<int, string>}
     */
    private function scalarConstraintSpecList(array $constraints, bool $inAnyOfBranch = false): array
    {
        $specs = [];
        $covered = [];

        $length = [];
        $minLength = $this->symfonyIntegralCount($constraints['minLength'] ?? null);
        if ($minLength !== null) {
            $length[] = 'min: ' . $minLength;
            $covered[] = 'minLength';
        }
        $maxLength = $this->symfonyIntegralCount($constraints['maxLength'] ?? null);
        if ($maxLength !== null) {
            $length[] = 'max: ' . $maxLength;
            $covered[] = 'maxLength';
        }
        if ($length !== []) {
            $specs[] = ['name' => 'Length', 'args' => implode(', ', $length)];
        }

        $min = $constraints['minimum'] ?? null;
        $max = $constraints['maximum'] ?? null;
        $exclusiveMin = $constraints['exclusiveMinimum'] ?? null;
        $exclusiveMax = $constraints['exclusiveMaximum'] ?? null;

        if (is_int($exclusiveMin) || is_float($exclusiveMin)) {
            $specs[] = ['name' => 'GreaterThan', 'args' => PhpEmission::numericLiteral($exclusiveMin)];
            $covered[] = 'exclusiveMinimum';
        }

        if (is_int($exclusiveMax) || is_float($exclusiveMax)) {
            $specs[] = ['name' => 'LessThan', 'args' => PhpEmission::numericLiteral($exclusiveMax)];
            $covered[] = 'exclusiveMaximum';
        }

        $range = [];
        if (is_int($min) || is_float($min)) {
            $range[] = 'min: ' . PhpEmission::numericLiteral($min);
            $covered[] = 'minimum';
        }
        if (is_int($max) || is_float($max)) {
            $range[] = 'max: ' . PhpEmission::numericLiteral($max);
            $covered[] = 'maximum';
        }
        if ($range !== []) {
            $specs[] = ['name' => 'Range', 'args' => implode(', ', $range)];
        }

        if (is_int($constraints['multipleOf'] ?? null) || is_float($constraints['multipleOf'] ?? null)) {
            // A JSON number past the float range decodes to INF, and `DivisibleBy` takes `fmod(INF, …)`,
            // a NAN that PHP 8.5 warns about coercing to bool: a 500 where a warning is an error. A
            // finite value is asked for first, which also refuses the INF the check let through.
            $specs[] = [
                'name' => 'Sequentially',
                'args' => sprintf(
                    '[new Assert\Range(min: -\PHP_FLOAT_MAX, max: \PHP_FLOAT_MAX), new Assert\DivisibleBy(%s)]',
                    PhpEmission::numericLiteral($constraints['multipleOf']),
                ),
            ];
            $covered[] = 'multipleOf';
        }

        if (
            is_string($constraints['pattern'] ?? null)
            && $constraints['pattern'] !== ''
            && $this->interpreter->patternCompiles($constraints['pattern'])
        ) {
            $delimited = DtoSchemaKeywords::delimitPattern($constraints['pattern']);
            $specs[] = ['name' => 'Regex', 'args' => $this->emission->phpStringLiteral($delimited)];
            $covered[] = 'pattern';
            // Symfony Regex skips empty strings; only forbid them when the pattern does.
            if (preg_match($delimited, '') === 0) {
                $specs[] = ['name' => 'NotBlank', 'args' => 'allowNull: true'];
            }
        }

        if (!$this->schemaClassifier->declaresNull($constraints) && !$this->interpreter->enumRequiresJsonEquality($constraints) && is_array($constraints['enum'] ?? null) && $constraints['enum'] !== []) {
            $choices = [];
            $allLiteralizable = true;
            foreach ($constraints['enum'] as $enumValue) {
                if (!is_scalar($enumValue) && $enumValue !== null) {
                    $allLiteralizable = false;
                    break;
                }
                $choices[] = $this->enumChoiceLiteral($enumValue);
            }
            if ($allLiteralizable) {
                $specs[] = ['name' => 'Choice', 'args' => 'choices: [' . implode(', ', $choices) . ']'];
                $covered[] = 'enum';
            }
        }

        $format = $constraints['format'] ?? null;
        // A numeric format bounds a NUMBER: `{type: string, format: int32}` holds `"5000000000"`, and
        // `Assert\Range` read the string as the number it spells and refused it.
        $declaredType = $constraints['type'] ?? null;
        if (
            in_array($format, ['int32', 'uint32'], true)
            && $declaredType !== null
            && array_intersect(is_array($declaredType) ? $declaredType : [$declaredType], ['integer', 'number']) === []
        ) {
            $format = null;
        }
        $formatSpecs = $this->formatConstraintSpecs($format, $inAnyOfBranch);
        foreach ($formatSpecs as $spec) {
            $specs[] = $spec;
        }
        // `formatConstraintSpecs()` answers for a HANDFUL of formats and skips the rest, so the
        // keyword counts as covered only when it actually produced something. A `format: date` or an
        // unmapped one is still the callback's to enforce.
        if ($formatSpecs !== []) {
            $covered[] = 'format';
            // Native string format validators also skip empty strings, but these formats forbid them.
            $notBlank = ['name' => 'NotBlank', 'args' => 'allowNull: true'];
            if (!in_array($constraints['format'], ['int32', 'uint32'], true) && !in_array($notBlank, $specs, true)) {
                $specs[] = $notBlank;
            }
        }

        return ['specs' => $specs, 'covered' => array_values(array_unique($covered))];
    }

    /**
     * Maps an OpenAPI `format` to Symfony format constraints. Formats without a clean Symfony
     * equivalent (date/date-time are covered by the DateTimeImmutable type; duration, etc.) are skipped.
     *
     * @return array<int, array{name: string, args: string}>
     */
    private function formatConstraintSpecs(mixed $format, bool $inAnyOfBranch = false): array
    {
        if (!is_string($format)) {
            return [];
        }

        // A branch of `Assert\AtLeastOneOf` is checked by Symfony alone — the callback has no say in
        // which branch matched — so there the format keeps its constraint, worded as Symfony words it.
        if ($inAnyOfBranch) {
            $branchSpec = match ($format) {
                // The shape only, as the callback checks a uuid everywhere else: `Assert\Uuid` pins the
                // version and variant, and refused here what a `oneOf` branch accepted.
                'uuid' => [
                    'name' => 'Regex',
                    'args' => "pattern: '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', message: 'This is not a valid UUID.'",
                ],
                // No TLD asked: a single label (`abc`, `12`) is a hostname (RFC 1123), as the callback reads it.
                'hostname' => ['name' => 'Hostname', 'args' => 'requireTld: false'],
                'ipv4' => ['name' => 'Ip', 'args' => "version: '4'"],
                'ipv6' => ['name' => 'Ip', 'args' => "version: '6'"],
                default => null,
            };
            if ($branchSpec !== null) {
                return [$branchSpec];
            }
        }

        // `uuid`, `email`, `hostname` and the IP formats are the callback's: it checks them on a list
        // item, where an `Assert\All` beside it reported a wrong-typed item twice, and a constraint
        // here worded the same mistake on a plain property differently — `This is not a valid UUID.`
        // against `field "ids"[0] must match format uuid.`. The callback words both alike, as the
        // runtime mode does.
        // `url` reads as `uri` (5.3.5), the callback's too: `Assert\Url` judged a property only, by its own rules.
        return match ($format) {
            'int32' => [['name' => 'Range', 'args' => 'min: -2147483648, max: 2147483647']],
            'uint32' => [['name' => 'Range', 'args' => 'min: 0, max: 4294967295']],
            default => [],
        };
    }

    /**
     * The generated enum an inline `enum` branch of a property's `anyOf` is hydrated into: the
     * property's type member that is an enum listing exactly the branch's members. Null where the
     * branch has no `enum`, or no such enum was generated — a member list that has no PHP enum (bool
     * or null members) stays a scalar `Choice`.
     *
     * @param SchemaProperty $property
     * @param array<mixed> $branch
     */
    private function symfonyAnyOfEnumBranchClass(array $property, array $branch): ?string
    {
        $members = $branch['enum'] ?? null;
        if (!is_array($members) || $members === []) {
            return null;
        }
        $members = array_values(array_filter(array: $members, callback: static fn(mixed $member): bool => $member !== null));

        foreach (explode('|', $property['type']) as $typeMember) {
            $short = PhpEmission::shortClassName(ltrim(trim($typeMember), '?'));
            $values = $this->run->enumSchemas[$short]['values'] ?? null;
            if (is_array($values) && array_values($values) === $members) {
                return $short;
            }
        }

        return null;
    }

    /**
     * Builds `new Assert\*(...)` expressions enforcing an anyOf branch, a value with no PHP type hint
     * of its own: a Type constraint plus the scalar constraint specs.
     *
     * An ITEM of a list branch is held as decoded, nothing casts it: a `number` item is then an `int`
     * as often as a `float`, and `Type('float')` refused `[5]`.
     *
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    private function valueConstraintExpressions(array $schema, bool $isItem = false): array
    {
        $expressions = [];

        // A branch naming a generated class: holding that class is the whole branch here, and its own
        // rules are the cascade's (`symfonyPropertyCascades()`), so `Valid` reports them at their path.
        // An enum the same: the serializer has already turned a member into its case, so holding the
        // enum IS the member check. Left out, the branch had no expression, the whole `AtLeastOneOf`
        // was dropped with it, and the scalar branch beside it — `minimum: 5` — checked nothing.
        $branchClass = is_string($schema['x-php-instanceof'] ?? null) ? PhpEmission::shortClassName($schema['x-php-instanceof']) : null;
        if (is_string($branchClass) && (array_key_exists($branchClass, $this->run->dtoSchemas) || array_key_exists($branchClass, $this->run->enumSchemas))) {
            return ['new Assert\Type(' . $branchClass . '::class)'];
        }

        $symfonyType = $this->openApiTypeToSymfonyType($schema['type'] ?? null);
        if ($isItem && $symfonyType === 'float') {
            $expressions[] = "new Assert\\Type(['int', 'float'])";
        } elseif (($schema['type'] ?? null) === 'array') {
            // A list, not any PHP array: a JSON object decodes to one too, and `{"zz": 1}` passed a list
            // branch of numbers.
            $expressions[] = "new Assert\\Type('list')";
        } elseif ($symfonyType !== null) {
            $expressions[] = "new Assert\\Type('" . $symfonyType . "')";
        }

        // A JSON number past the float range decodes to INF, which `Type('float')` takes and no JSON
        // encoder writes back. A finite `Range` right after the type refuses it alone: a finite value
        // passes it and meets the branch's own bounds next, worded as before, and a `DivisibleBy` after
        // it never sees the INF `fmod()` turns into a NAN.
        if ($symfonyType === 'float') {
            $expressions[] = 'new Assert\Range(min: -\PHP_FLOAT_MAX, max: \PHP_FLOAT_MAX)';
        }

        foreach ($this->scalarConstraintSpecs($schema, inAnyOfBranch: true) as $spec) {
            $expressions[] = 'new Assert\\' . $spec['name'] . '(' . $spec['args'] . ')';
        }

        // A list branch of scalar items — `anyOf: [{type: array, items: {type: integer}}, {type: boolean}]`.
        // The items are part of the branch: left out, `["x"]` matched it as "an array". Only after
        // `Type('list')` has held, which the `Sequentially` the branch becomes guarantees; an item of
        // any other shape keeps the branch at "an array", as before.
        $items = $schema['items'] ?? null;
        if (
            $symfonyType === 'array'
            && ($schema['type'] ?? null) === 'array'
            && is_array($items)
            && in_array($items['type'] ?? null, ['integer', 'number', 'string', 'boolean'], true)
        ) {
            $itemExpressions = $this->valueConstraintExpressions(schema: $items, isItem: true);
            // `Type` takes null for valid, so inside `All` it let `[null]` through as a list of
            // booleans. An item the schema does not let be null is refused it first.
            if (!$this->schemaClassifier->honoursNullable($items)) {
                $itemExpressions = ['new Assert\NotNull()', ...$itemExpressions];
            }
            $expressions[] = 'new Assert\All([' . implode(', ', $itemExpressions) . '])';
        }
        // A list branch of null items — `anyOf: [{type: array, items: {type: 'null'}}, {type: integer}]`.
        // `null` has no `Assert\Type` spelling, so the branch stayed "a list" and `[7]` matched it.
        if (
            ($schema['type'] ?? null) === 'array'
            && is_array($items)
            && in_array($items['type'] ?? null, ['null', ['null']], true)
        ) {
            $expressions[] = 'new Assert\All([new Assert\IsNull()])';
        }

        return $expressions;
    }

    private function openApiTypeToSymfonyType(mixed $type): ?string
    {
        if (!is_string($type)) {
            return null;
        }

        return match ($type) {
            'integer' => 'int',
            'number' => 'float',
            'string' => 'string',
            'boolean' => 'bool',
            'array', 'object' => 'array',
            default => null,
        };
    }

    private function enumChoiceLiteral(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return PhpEmission::numericLiteral($value);
        }

        return $this->emission->phpStringLiteral((string)$value);
    }

    /**
     * True when the property references a generated DTO (directly or as an array of DTOs), so a
     * cascade (#[Assert\Valid]) should be emitted. Enums validate by type and do not cascade.
     *
     * A union holding a scalar beside a class is the exception: Symfony refuses to cascade into a
     * scalar ("Cannot create metadata for non-objects"), so that one is cascaded by hand —
     * `symfonyScalarUnionCascades()`.
     *
     * @param SchemaProperty $property
     */
    public function symfonyPropertyCascades(array $property): bool
    {
        $members = $this->symfonyCascadeCandidateMembers($property);

        return $this->symfonyMembersNameAClass($members)
            && ($this->symfonyTypeIsContainer($property) || !$this->symfonyMembersNameAScalar($members));
    }

    /**
     * The members of the type the property finally holds.
     *
     * Down through every container, a map's key type included: `array<string, array<Item>>` holds
     * Items as surely as `array<Item>` does. Read one level only, a map of lists never cascaded, and
     * an Item with a callback of its own went unchecked — the parent's callback leaves a DTO with one
     * to the cascade.
     *
     * @param SchemaProperty $property
     * @return array<int, string>
     */
    private function symfonyCascadeCandidateMembers(array $property): array
    {
        $type = ltrim($property['type'], '?');
        while (preg_match('/^array<(?:[^,<>]+,\s*)?(.+)>$/', $type, $matches) === 1) {
            $type = ltrim(trim($matches[1]), '?');
        }

        $members = [];
        foreach ($this->details->topLevelTypeMembers($type) as $member) {
            // A list beside other members (`array<Shape>|int`) holds its items as surely as a list
            // alone does.
            while (preg_match('/^array<(?:[^,<>]+,\s*)?(.+)>$/', $member, $matches) === 1) {
                $member = ltrim(trim($matches[1]), '?');
            }
            foreach (explode('|', $member) as $inner) {
                $inner = ltrim(trim($inner), '?');
                if ($inner !== '' && $inner !== 'null') {
                    $members[] = $inner;
                }
            }
        }

        return $members;
    }

    /**
     * A union holds ONE of its members, so any member that is a generated class needs the cascade:
     * `Alpha|Beta` was looked up as a single class name, matched nothing, and `{"a":"x"}` went through
     * against Alpha's `minLength`.
     *
     * @param array<int, string> $members
     */
    private function symfonyMembersNameAClass(array $members): bool
    {
        foreach ($members as $member) {
            if (array_key_exists(PhpEmission::shortClassName($member), $this->run->dtoSchemas)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $members
     */
    private function symfonyMembersNameAScalar(array $members): bool
    {
        return array_intersect($members, ['string', 'int', 'float', 'bool', 'true', 'false', 'mixed']) !== [];
    }

    /**
     * @param SchemaProperty $property
     */
    public function symfonyTypeIsContainer(array $property): bool
    {
        // `array|string|Fox` is a union that may hold an array, not a container: read as one, it kept
        // `#[Assert\Valid]`, which Symfony 8 refuses to point at the string member (a 500).
        return preg_match('/^array(?:<.*>)?$/', ltrim($property['type'], '?')) === 1;
    }

    /**
     * A count keyword's value as the integer it spells: JSON Schema calls `2.0` the integer 2, and a
     * document writing it got no `Assert\Length`/`Assert\Count` at all — while the callback, which
     * drops what an attribute covers, had already let the keyword go.
     */
    public function symfonyIntegralCount(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value,
            is_float($value) && floor($value) === $value => (int)$value,
            default => null,
        };
    }

    /**
     * `minProperties`/`maxProperties` on a generated DTO-typed property cannot use Assert\Count:
     * Count expects array|\Countable, while nested DTOs are objects. These bounds are handled by
     * the callback path instead.
     *
     * @param SchemaProperty $property
     */
    public function shouldCallbackValidateObjectPropertyBounds(array $property): bool
    {
        // What the attributes read, an `allOf` of scalar fragments folded: `{allOf: [$ref Three,
        // {minProperties: 1}]}` holds its bound in a fragment.
        $constraints = $this->symfonyAttributeConstraints($property);
        if (
            $this->symfonyIntegralCount($constraints['minProperties'] ?? null) === null
            && $this->symfonyIntegralCount($constraints['maxProperties'] ?? null) === null
        ) {
            return false;
        }
        // `Assert\Count` counts a PHP array. A property held as anything else — a generated class (an
        // `allOf: [$ref Three, {minProperties: 1}]` the class merge did not reach), `mixed` — was refused
        // as "of type array|\Countable" however many keys it had (5.3.4): the callback counts it instead.
        return preg_match('/^\??array(<.+>)?$/', $property['type']) !== 1;
    }

    /**
     * Whether an optional property's `default` breaks the property's own keywords. A default is not
     * validated (JSON Schema 2020-12 §9.2), yet an attribute checks the property, which holds it — so
     * `{maximum: 3, default: 5}` refused `{}`. Such a property's keywords go to the callback, which
     * checks only what was sent. Answered with the runtime validator, the reference reading of the
     * keywords.
     *
     * @param SchemaProperty $property
     */
    public function symfonyDefaultBreaksItsKeywords(array $property): bool
    {
        $default = $property['default'] ?? null;
        if ($default === null || $this->unions->propertyIsRequiredOnInput($property)) {
            return false;
        }
        $constraints = is_array($property['constraints'] ?? null) ? $property['constraints'] : [];
        // What the property HOLDS while the key is absent: a container default the property holds in
        // another form is written as `[]` (`renderDefaultValue()`), so `{minItems: 1, default: [{…}]}`
        // holds an empty list, which `Assert\Count` refused on `{}` just the same.
        $held = $this->symfonyPropertyHoldsAnArray($property)
            && $this->details->containerDefaultLiteral(default: $default, declaredType: $property['type']) === null ? [] : $default;

        return (new DtoValidator())->validate('default', $held, $constraints) !== [];
    }

    /**
     * Whether the property's PHP type is a non-nullable array — a list or a map.
     *
     * @param SchemaProperty $property
     */
    private function symfonyPropertyHoldsAnArray(array $property): bool
    {
        return $property['type'] === 'array' || str_starts_with($property['type'], 'array<');
    }

    /**
     * @param SchemaProperty $property
     */
    public function shouldForceRootCallbackForProperty(array $property): bool
    {
        if ($this->shouldCallbackValidateObjectPropertyBounds($property)) {
            return true;
        }

        $constraints = is_array($property['constraints'] ?? null) ? $property['constraints'] : [];
        // A `default` is not validated (JSON Schema 2020-12 §9.2): `{maximum: 3, default: 5}` with the
        // key absent is a valid payload. An attribute checks the property, which holds that default,
        // and refused `{}`; the callback checks only what was sent. So where the default breaks the
        // property's own keywords, they go to the callback.
        if ($this->symfonyDefaultBreaksItsKeywords($property)) {
            return true;
        }
        // `pattern` beside no `type`, `minimum` beside `type: [string, integer]`: no attribute says
        // "only if the value is a string", so `resolveSymfonyAttributes()` emits none and the callback,
        // which applies each keyword to its own type, takes them — `Assert\Regex` refused `true`.
        $folded = $this->interpreter->foldScalarAllOfConstraints($constraints);
        if (count($this->parts->withoutKeywordsTheTypeDoesNotPin(schema: $folded, phpType: $property['type'])) !== count($folded)) {
            return true;
        }
        if (($constraints['type'] ?? null) === 'null') {
            return true;
        }
        // An untyped schema with `properties` is not materialized — JSON Schema lets it hold any value,
        // so the property stays `mixed` — and no class carries attributes for the keys it describes.
        // Filtered with the class-level rule, `properties: {foo: {type: integer}}` lost its `type` as
        // "an attribute's job" and the whole keyword went with it: `{"foo": []}` was accepted.
        if ($property['type'] === 'mixed' && $this->parts->schemaDescribesUnmaterializedKeys($constraints)) {
            return true;
        }
        if (is_array($constraints['oneOf'] ?? null)) {
            return true;
        }
        // On a `mixed` property no attribute can say "only if the value is a string": `Assert\Length`
        // inside `AtLeastOneOf` passed the integer 3 for `{type: string, anyOf: [...]}`; an `anyOf` of
        // object branches or of `{type: null}` had no `Assert\*` spelling and was checked by nothing, and
        // neither was a `prefixItems` inside an `allOf` branch;
        // a type LIST (`[array, object, null]`) had no attribute at all and took any value. The
        // callback reads each keyword for its own type.
        if (
            $property['type'] === 'mixed'
            && (
                is_array($constraints['anyOf'] ?? null)
                || is_array($constraints['allOf'] ?? null)
                || is_array($constraints['type'] ?? null)
            )
        ) {
            return true;
        }
        // An `anyOf` no `Assert\AtLeastOneOf` spells — one branch, a branch with no `Assert\*`
        // expression (an `allOf`, a `multipleOf`) — was dropped by the attribute and skipped by the
        // callback: `{"egret": 25}` passed `anyOf: [{maximum: 20}]`.
        // Not on a property held as a generated class: there the branches describe keys the built object
        // may no longer carry, and checked against it a valid payload was refused.
        if (
            is_array($constraints['anyOf'] ?? null)
            && !array_key_exists(PhpEmission::shortClassName(ltrim($property['type'], '?')), $this->run->dtoSchemas)
            && $this->symfonyAtLeastOneOf(property: $property, constraints: $this->symfonyAttributeConstraints($property)) === null
        ) {
            return true;
        }
        if (is_array($constraints['anyOf'] ?? null) && $this->anyOfBranchCarriesPattern($constraints['anyOf'])) {
            return true;
        }
        if (is_array($constraints['anyOf'] ?? null) && $this->anyOfBranchOutgrowsItsAttribute($constraints['anyOf'])) {
            return true;
        }
        if (is_array($constraints['anyOf'] ?? null) && $this->anyOfBranchCarriesUnspelledEnum(property: $property, branches: $constraints['anyOf'])) {
            return true;
        }
        // A BOOLEAN branch has no `Assert\*` spelling, so `Assert\AtLeastOneOf` is not emitted for such an
        // `anyOf` at all — and the callback skipped it too, expecting the attribute. `anyOf: [false,
        // false]` was then checked by nothing and accepted every value the document refuses.
        if (is_array($constraints['anyOf'] ?? null) && array_filter($constraints['anyOf'], is_bool(...)) !== []) {
            return true;
        }

        if (
            is_string($constraints['contentEncoding'] ?? null)
            || is_string($constraints['contentMediaType'] ?? null)
            || is_array($constraints['contentSchema'] ?? null)
        ) {
            return true;
        }

        // Read folded, as the attributes read it: a format inside `allOf` has no attribute either.
        $format = $folded['format'] ?? $constraints['format'] ?? null;
        if (is_string($format) && $this->isCallbackOnlyStringFormat($format)) {
            return true;
        }

        if (($constraints['uniqueItems'] ?? null) === true) {
            return true;
        }

        if (
            $this->shouldSkipSymfonyScalarAttributesForProperty($property)
            && $this->schemaHasSymfonyScalarConstraintKeywords($constraints)
        ) {
            return true;
        }

        return is_string($constraints['pattern'] ?? null)
            && $constraints['pattern'] !== ''
            && !$this->interpreter->patternCompiles($constraints['pattern']);
    }

    /**
     * Whether a branch of the `anyOf` admits integers by its `type`.
     *
     * @param array<array-key, mixed> $branches
     */
    private function anyOfBranchIsInteger(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (is_array($branch) && in_array('integer', (array)($branch['type'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a branch of the `anyOf` holds a composition or a conditional of its own — `{type: integer, oneOf:
     * [{type: [string, number, null]}]}` — which no `Assert\*` beside the branch's `type` spells: read as
     * `Type('int')` alone, `0` was refused (5.3.4).
     *
     * @param array<array-key, mixed> $branches
     */
    private function anyOfBranchComposes(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (is_array($branch) && array_intersect(array_keys($branch), ['oneOf', 'anyOf', 'allOf', 'not', 'if']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a branch of the `anyOf` names two or more types beside null (`type: [string, array]`). Its
     * keywords spell as attributes of ONE type — `Length` for a string — which Symfony applies to any
     * value: `{type: [string, array, null], minLength: 0}` refused `[1]` as "of type string" (5.3.4).
     *
     * @param array<array-key, mixed> $branches
     */
    private function anyOfBranchListsSeveralTypes(array $branches): bool
    {
        foreach ($branches as $branch) {
            $types = is_array($branch) && is_array($branch['type'] ?? null) ? $branch['type'] : [];
            if (count(array_filter($types, static fn(mixed $type): bool => $type !== 'null')) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The `Assert\AtLeastOneOf` attribute a property-level `anyOf` is checked by, or null when none
     * spells it: a single branch, a branch with no `Assert\*` expression, a pattern, a container
     * keyword or an unspelled enum — and on a `mixed` property. Such an `anyOf` is the callback's.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $constraints the folded constraints `resolveSymfonyAttributes()` reads
     */
    public function symfonyAtLeastOneOf(array $property, array $constraints): ?string
    {
        $anyOf = $constraints['anyOf'] ?? null;
        if (
            !is_array($anyOf)
            || count($anyOf) < 2
            || $this->anyOfBranchCarriesPattern($anyOf)
            || $this->anyOfBranchCarriesEmail($anyOf)
            || $this->symfonyAnyOfObjectBranchHeldDecoded(property: $property, branches: $anyOf)
            || $this->anyOfBranchOutgrowsItsAttribute($anyOf)
            || $this->anyOfBranchCarriesUnspelledEnum(property: $property, branches: $anyOf)
            || $this->anyOfBranchRequiresAnUndeclaredName($anyOf)
            || $this->symfonyUnionHasFreeFormObjectMember(['anyOf' => $anyOf])
            || $this->symfonyAnyOfBranchNamesUnionHeldDecoded($anyOf)
            || $this->anyOfBranchListsSeveralTypes($anyOf)
            || $this->anyOfBranchComposes($anyOf)
            // `int|float` is hydrated as a float, and `Assert\Type('int')` refuses the `0.0` an `integer` branch
            // takes (JSON Schema §6.1.1): `0` was refused (5.3.4). The callback reads it as the integer it is.
            || (in_array('float', explode('|', ltrim($property['type'], '?')), true) && $this->anyOfBranchIsInteger($anyOf))
            || $property['type'] === 'mixed'
        ) {
            return null;
        }

        $branches = [];
        foreach ($anyOf as $branchIndex => $branch) {
            // An inline enum branch is hydrated into the PHP enum generated for it, so holding
            // that enum is the member check — `Type('string')` beside a `Choice` refused every
            // member, because by then it was no string.
            $enumClass = is_array($branch) ? $this->symfonyAnyOfEnumBranchClass(property: $property, branch: $branch) : null;
            // A `{type: null}` branch beside two others — `anyOf: [Code, null, integer]` — is the
            // `null` the nullable PHP type admits. It had no expression, the whole attribute was
            // dropped, and the other branches' keywords with it: `"a"` passed a `minLength: 2`.
            $isNullBranch = is_array($branch) && in_array($branch['type'] ?? null, ['null', ['null']], true) && count($branch) === 1;
            // An inline object branch beside scalars is hydrated into the class generated for it,
            // as a `$ref` one is: `Type('array')` refused every valid object, which by then was no
            // array. The class checks its own keywords through the union cascade.
            // Beside nothing but `null` (`?ProbeLemur`), the class is the type itself.
            // A free-form `{type: object}` has no class of its own: it is the `array` it is held as.
            $inlineClass = is_array($branch) && ($branch['type'] ?? null) === 'object' && !array_key_exists('x-php-instanceof', $branch)
                && !$this->shapes->isFreeFormObjectSchema($branch)
                ? $this->parts->unionClassBesideScalars($property['type'])
                    ?? $this->symfonyLoneDtoClass($property['type'])
                    ?? $this->symfonyInlineBranchClassBesideReferences(phpType: $property['type'], branches: $anyOf, branchIndex: $branchIndex)
                : null;
            // A `format: date` / `date-time` branch is hydrated into the `DateTimeImmutable` the PHP
            // type names, so holding one IS the branch: `Type('string')` refused every valid date,
            // because by then it was no string — `anyOf: [{format: date-time}, {type: null}]` with it.
            $isTemporalBranch = is_array($branch)
                && in_array($branch['type'] ?? 'string', ['string', ['string']], true)
                && in_array($branch['format'] ?? null, ['date', 'date-time', 'datetime'], true)
                && in_array('DateTimeImmutable', explode('|', ltrim($property['type'], '?')), true);
            $expressions = match (true) {
                $isNullBranch => ['new Assert\IsNull()'],
                $isTemporalBranch => ['new Assert\Type(DateTimeImmutable::class)'],
                $enumClass !== null => ['new Assert\Type(' . $enumClass . '::class)'],
                $inlineClass !== null => ['new Assert\Type(' . $inlineClass . '::class)'],
                is_array($branch) => $this->valueConstraintExpressions($branch),
                default => [],
            };
            if ($expressions === []) {
                return null;
            }
            // An object branch the value is held as no PHP array for — a property typed `One|Three|ProbeF`,
            // the branch spelled out rather than "is that class" — has no `Assert\*` spelling: `Type('array')`
            // refused every valid object, built by then (5.3.4). The callback judges the union.
            if (
                array_filter($expressions, static fn(string $expression): bool => str_contains($expression, "Type('array')")) !== []
                && !in_array('array', explode('|', ltrim($property['type'], '?')), true)
                && preg_match('/^\??array</', $property['type']) !== 1
            ) {
                return null;
            }
            $branches[] = count($expressions) === 1
                ? $expressions[0]
                : 'new Assert\Sequentially([' . implode(', ', $expressions) . '])';
        }

        return count($branches) >= 2 ? '#[Assert\AtLeastOneOf([' . implode(', ', $branches) . '])]' : null;
    }

    /**
     * Whether an `anyOf` branch names an undiscriminated union component of classes — `anyOf: [$ref
     * Shape, {type: string}]`, Shape an `anyOf` of two classes. The value is held as the decoded array
     * (`symfonyUndiscriminatedUnionHeldType()`), never as the interface, so `Type(Shape::class)` refused
     * every valid object; the callback judges the array against the members, as it does for `oneOf`.
     *
     * @param array<mixed> $anyOf
     */
    private function symfonyAnyOfBranchNamesUnionHeldDecoded(array $anyOf): bool
    {
        foreach ($anyOf as $branch) {
            $branchClass = is_array($branch) ? $branch['x-php-instanceof'] ?? null : null;
            if (is_string($branchClass) && $this->unions->isUnhydratableUnionClass(PhpEmission::shortClassName($branchClass))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The class an inline object branch is hydrated into beside `$ref` branches of other classes —
     * `ProbeOkapi` of `ProbeOkapi|Teal`: the one generated class of the type no `$ref` branch names.
     * `Type('array')` refused it there, the value being by then no array.
     *
     * Two or more inline object branches are named apart (`ProbeLynxAnyOf1|ProbeLynxAnyOf2`), in branch
     * order: the n-th inline object branch is held as the n-th such class.
     *
     * @param array<mixed> $branches
     */
    private function symfonyInlineBranchClassBesideReferences(string $phpType, array $branches, int|string $branchIndex): ?string
    {
        $referenced = [];
        foreach ($branches as $branch) {
            $instanceOf = is_array($branch) ? $branch['x-php-instanceof'] ?? null : null;
            if (is_string($instanceOf)) {
                $referenced[] = PhpEmission::shortClassName($instanceOf);
            }
        }
        $inline = [];
        foreach ($this->unions->unionMembersBesideNull($phpType) as $member) {
            $short = PhpEmission::shortClassName($member);
            if (array_key_exists($short, $this->run->dtoSchemas) && !array_key_exists($short, $this->run->enumSchemas) && !in_array($short, $referenced, true)) {
                $inline[] = $short;
            }
        }

        if (count($inline) === 1) {
            return $inline[0];
        }
        $inlineObjectBranches = array_keys(array_filter(
            array: $branches,
            callback: fn(mixed $branch): bool => is_array($branch)
                && ($branch['type'] ?? null) === 'object'
                && !array_key_exists('x-php-instanceof', $branch)
                && !$this->shapes->isFreeFormObjectSchema($branch),
        ));
        $position = array_search($branchIndex, $inlineObjectBranches, true);

        return $inline !== [] && count($inline) === count($inlineObjectBranches) && is_int($position) ? $inline[$position] : null;
    }

    /**
     * Whether an inline object branch of a property-level `anyOf` requires a name its `properties` do
     * not declare. The class generated for the branch drops that name, so `Type(ProbeFox)` stood in for
     * a branch it does not check: `{"fox": {"tail": "x"}}` passed `required: [ear]`. Such an `anyOf` is
     * the callback's, which reads the branch whole — as a plain object property keeps its callback
     * (README.support-matrix, "a required name no property declares").
     *
     * @param array<mixed> $branches
     */
    private function anyOfBranchRequiresAnUndeclaredName(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (is_array($branch) && ($branch['type'] ?? null) === 'object' && $this->unions->requiresAnUndeclaredName($branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a property-level `anyOf` has a container branch whose keywords `valueConstraintExpressions()`
     * cannot spell: it says "an array", and for a list of scalars "of these items", nothing more. A
     * nullable list alias with `maxItems: 2` took `[1, 2, 3]`, a nullable map of integers took
     * `{"a": "x"}`, and the callback skipped the `anyOf` as the attribute's. Such an `anyOf` is the
     * callback's, which reads every keyword of every branch.
     *
     * @param array<mixed> $branches
     */
    private function anyOfBranchOutgrowsItsAttribute(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (!is_array($branch) || !in_array($branch['type'] ?? null, ['array', 'object'], true)) {
                continue;
            }
            // A class branch is held as its class, which checks its own keywords.
            if (is_string($branch['x-php-instanceof'] ?? null) || array_key_exists('properties', $branch)) {
                continue;
            }
            if (array_intersect(array_keys($branch), self::SYMFONY_UNSPELLED_CONTAINER_KEYWORDS) !== []) {
                return true;
            }
            $items = $branch['items'] ?? null;
            if (is_array($items) && array_diff(array_keys($items), ['type']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a property-level `anyOf` has an `enum` branch no `Assert\*` expression spells: a NUMERIC
     * member list is compared by JSON value (`5` and `5.0` are one member), which `Choice` cannot say, and
     * no PHP enum holds a float. `valueConstraintExpressions()` left the `enum` out, so
     * `anyOf: [{type: number, enum: [5]}, {type: string}]` took `6` as "a number". Such an `anyOf` is the
     * callback's, which reads the branch's `enum` the way every other mode does.
     *
     * A `const` branch the same: no expression spells it, and `anyOf: [{type: string, const: violet},
     * {type: null}]` — the canonical spelling of the `oneOf` pair — took `"red"` as "a string".
     *
     * @param SchemaProperty $property
     * @param array<mixed> $branches
     */
    private function anyOfBranchCarriesUnspelledEnum(array $property, array $branches): bool
    {
        foreach ($branches as $branch) {
            if (is_array($branch) && array_key_exists('const', $branch) && !is_string($branch['x-php-instanceof'] ?? null)) {
                return true;
            }
            if (!is_array($branch) || !is_array($branch['enum'] ?? null) || $branch['enum'] === []) {
                continue;
            }
            // Hydrated into a PHP enum: holding the case is the member check.
            if (is_string($branch['x-php-instanceof'] ?? null) || $this->symfonyAnyOfEnumBranchClass(property: $property, branch: $branch) !== null) {
                continue;
            }
            if (!in_array('enum', $this->scalarConstraintSpecList($branch, inAnyOfBranch: true)['covered'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an object branch of a property-level `anyOf` is held as the decoded array: a `$ref` branch
     * whose class the PHP type does not name, or an inline object branch beside no generated class at
     * all (`symfonyWithFreeFormObjectUnionsHeldAsArray()` dropped it). `Assert\Type('array')` stood for
     * such a branch and read none of its keywords — `{"fox": {"ear": "x"}}` passed a required integer
     * `ear` — and `Type(Lime::class)` refused every object the array held. The callback judges them.
     *
     * @param SchemaProperty $property
     * @param array<mixed> $branches
     */
    private function symfonyAnyOfObjectBranchHeldDecoded(array $property, array $branches): bool
    {
        $held = array_map(PhpEmission::shortClassName(...), $this->unions->unionMembersBesideNull($property['type']));
        $holdsAClass = array_filter(
            array: $held,
            callback: fn(string $member): bool => array_key_exists($member, $this->run->dtoSchemas) && !array_key_exists($member, $this->run->enumSchemas),
        ) !== [];
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $branchClass = is_string($branch['x-php-instanceof'] ?? null) ? PhpEmission::shortClassName($branch['x-php-instanceof']) : null;
            if (is_string($branchClass)) {
                if (array_key_exists($branchClass, $this->run->dtoSchemas) && !array_key_exists($branchClass, $this->run->enumSchemas) && !in_array($branchClass, $held, true)) {
                    return true;
                }

                continue;
            }
            if (($branch['type'] ?? null) === 'object' && !$this->shapes->isFreeFormObjectSchema($branch) && !$holdsAClass) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a property-level `anyOf` has a branch, or the items of a list branch, of `format: email`
     * or `idn-email`. Such an `anyOf` is the callback's: `Assert\Email` checks the HTML5 pattern, which
     * takes `a.@example.com` and `a..b@example.com` — refused on a plain property, where the callback
     * asks `filter_var()` as every other mode does — and refuses the international domain of an
     * `idn-email`.
     *
     * @param array<mixed> $branches
     */
    private function anyOfBranchCarriesEmail(array $branches): bool
    {
        foreach ($branches as $branch) {
            $items = is_array($branch) ? $branch['items'] ?? null : null;
            foreach ([$branch, $items] as $schema) {
                if (is_array($schema) && in_array($schema['format'] ?? null, ['email', 'idn-email'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a property-level `anyOf` has a branch with a document `pattern` — at any depth. Such an
     * `anyOf` is the callback's, not `Assert\AtLeastOneOf`'s: Symfony's `Regex` reads a pattern the
     * engine gave up on as a plain mismatch and moves on to the next branch, so a value that could not
     * be checked was accepted by a sibling — where every other mode refuses it, and where the
     * interpreter tells an engine failure (refused) from a pattern PCRE cannot compile (a failed
     * branch, as before). A pattern one level down — under `allOf`, `not`, `if`, a nested `anyOf`, a
     * map's values — is worse still: the branch's `Assert\*` expressions leave it out altogether, so
     * the regex never ran and the sibling took the value.
     *
     * @param array<mixed> $branches
     */
    private function anyOfBranchCarriesPattern(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (is_array($branch) && $this->schemaCarriesPattern($branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$schema` or any schema inside it names a regex: a `pattern`, or `patternProperties`,
     * whose keys are regexes. Keywords whose values are data — `enum`, `const`, examples, extensions —
     * are not schemas and are not looked into, nor are the names under `properties`, where a member
     * called `pattern` is no keyword.
     *
     * @param array<mixed> $schema
     */
    private function schemaCarriesPattern(array $schema): bool
    {
        foreach ($schema as $keyword => $value) {
            if ($keyword === 'pattern' && is_string($value) && $value !== '') {
                return true;
            }
            if ($keyword === 'patternProperties' && is_array($value) && $value !== []) {
                return true;
            }
            if (
                !is_array($value)
                || (is_string($keyword) && (in_array($keyword, ['enum', 'const', 'default', 'example', 'examples'], true) || str_starts_with($keyword, 'x-')))
            ) {
                continue;
            }
            // A map of named schemas (`properties`, `dependentSchemas`) or a list of them (`allOf`)
            // is searched member by member; any other array value is a schema of its own.
            $members = in_array($keyword, ['properties', 'dependentSchemas', '$defs', 'definitions', 'allOf', 'anyOf', 'oneOf', 'prefixItems'], true)
                ? $value
                : [$value];
            foreach ($members as $member) {
                if (is_array($member) && $this->schemaCarriesPattern($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $constraints
     */
    private function schemaHasSymfonyScalarConstraintKeywords(array $constraints): bool
    {
        foreach (
            [
                'type',
                'const',
                'enum',
                'minLength',
                'maxLength',
                'pattern',
                'format',
                'minimum',
                'maximum',
                'exclusiveMinimum',
                'exclusiveMaximum',
                'multipleOf',
            ] as $keyword
        ) {
            if (array_key_exists($keyword, $constraints)) {
                return true;
            }
        }

        return false;
    }

    private function isCallbackOnlyStringFormat(string $format): bool
    {
        return in_array(
            needle: $format,
            haystack: [
                'uuid',
                'email',
                'idn-email',
                'hostname',
                'ipv4',
                'ipv6',
                'duration',
                'time',
                'regex',
                'json-pointer',
                'relative-json-pointer',
                'uri-reference',
                'iri-reference',
                'uri-template',
                'byte',
                'idn-hostname',
                'iri',
                'uri',
                'url',
                'int64',
                'uint64',
            ],
            strict: true,
        );
    }

    /**
     * The generated class a type names on its own (`?ProbeLemur`), or null for anything else.
     */
    private function symfonyLoneDtoClass(string $phpType): ?string
    {
        $members = $this->unions->unionMembersBesideNull($phpType);
        if (count($members) !== 1) {
            return null;
        }
        $short = PhpEmission::shortClassName($members[0]);

        return array_key_exists($short, $this->run->dtoSchemas) ? $short : null;
    }

    /**
     * The keywords a property's own attributes enforce — `Length`, `Range`, `Regex`, `Choice`, `Count`, …
     * — read from the same decisions `resolveSymfonyAttributes()` makes, so the two cannot drift apart.
     * The interpreter must not check them again: a property whose `format` the interpreter owns (`uuid`,
     * `int64`) took ALL of its keywords there, and `{"mane": -1}` came back twice, once worded by
     * `Assert\Range` and once by the interpreter.
     *
     * @param SchemaProperty $property
     * @return array<int, string>
     */
    public function symfonyKeywordsCoveredByAttributes(array $property): array
    {
        $constraints = $this->symfonyAttributeConstraints($property);
        $covered = $this->shouldSkipSymfonyScalarAttributesForProperty($property)
            ? []
            : $this->scalarConstraintSpecList($constraints)['covered'];
        // The `Count` attribute, with the conditions it is emitted under.
        if (!$this->symfonyDefaultBreaksItsKeywords($property)) {
            $countsProperties = !$this->shouldCallbackValidateObjectPropertyBounds($property);
            foreach (['min' => ['minItems', 'minProperties'], 'max' => ['maxItems', 'maxProperties']] as [$itemsKeyword, $propertiesKeyword]) {
                if ($this->symfonyIntegralCount($constraints[$itemsKeyword] ?? null) !== null) {
                    $covered[] = $itemsKeyword;
                } elseif ($countsProperties && ($constraints[$itemsKeyword] ?? null) === null && $this->symfonyIntegralCount($constraints[$propertiesKeyword] ?? null) !== null) {
                    $covered[] = $propertiesKeyword;
                }
            }
        }

        return $covered;
    }

    /**
     * The interpreter's constraints without what a property's attributes already check — see
     * `symfonyKeywordsCoveredByAttributes()`. Only a property's top-level keywords: an attribute speaks
     * for the property's value, never for an item or a branch below it.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, array<int, string>> $coveredByAttributes keywords by OpenAPI property name
     * @return array<string, mixed>
     */
    public function withoutKeywordsAttributesCover(array $constraints, array $coveredByAttributes): array
    {
        if (!is_array($constraints['properties'] ?? null)) {
            return $constraints;
        }
        foreach ($constraints['properties'] as $name => $schema) {
            $covered = $coveredByAttributes[(string)$name] ?? [];
            if (!is_array($schema) || $covered === []) {
                continue;
            }
            $constraints['properties'][$name] = KeywordCoverage::withoutCovered(mode: KeywordCoverage::SYMFONY, schema: $schema, covered: $covered);
        }

        return $constraints;
    }

    /**
     * A property typed `string|Alpha`: it holds a class only some of the time, and `Assert\Valid`
     * throws on the scalar the rest of the time. Inside a list the same union is fine — Symfony
     * cascades into the objects of an array and steps over its scalars.
     *
     * @param SchemaProperty $property
     */
    public function symfonyScalarUnionCascades(array $property): bool
    {
        $members = $this->symfonyCascadeCandidateMembers($property);

        return !$this->symfonyTypeIsContainer($property)
            && $this->symfonyMembersNameAClass($members)
            && $this->symfonyMembersNameAScalar($members);
    }

    /**
     * A property, list item or map value typed as a union COMPONENT of classes with no `discriminator`
     * (`Shade: {anyOf: [$ref Zebra, $ref Ant]}`), held as the decoded object: `?Shade` becomes `?array`
     * (`array<string, mixed>`), `array<Shade>` becomes `array<array<string, mixed>>`. A union with a
     * member that is not an object is held as `mixed`.
     *
     * Typed as the union's interface, the serializer had no class to build — the document does not say
     * which member an object is — and every object was refused, valid ones included: `{"shade":
     * {"leg": 1}}` came back "must be one of Shade (array given)". The callback judges the decoded
     * value against the members instead (`symfonyWithRawContainerBranchesInlined()`): `anyOf` at least
     * one, `oneOf` exactly one.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, SchemaProperty>
     */
    public function symfonyWithUndiscriminatedUnionsHeldDecoded(array $properties): array
    {
        foreach ($properties as $index => $property) {
            $held = $this->symfonyUndiscriminatedUnionHeldType($property['type']);
            if ($held !== $property['type']) {
                $properties[$index]['type'] = $held;
            }
        }

        return $properties;
    }

    /**
     * The properties `symfonyWithFreeFormObjectUnionsHeldAsArray()` holds as the decoded `array`, by
     * OpenAPI name: their union branches are written out (`symfonyHeldUnionBranchesInlined()`), and no
     * class is built below them, so every keyword there is the callback's.
     *
     * Left to the class the branch would have been, the filter dropped a written-out `$ref` branch
     * (`allOf: [Sienna, {properties: …}]`) as that class's business and kept a marker that matched
     * every object: `{"bison": {"tern": 5}}` passed beside a map of booleans.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, true>
     */
    public function symfonyFreeFormObjectUnionsHeldAsArray(string $className, array $properties): array
    {
        $held = [];
        foreach ($this->symfonyWithFreeFormObjectUnionsHeldAsArray($className, $properties) as $index => $property) {
            if ($property['type'] !== ($properties[$index]['type'] ?? null)) {
                $held[$property['openApiName']] = true;
            }
        }

        return $held;
    }

    /**
     * A list item or map value one container deep that is an enum or null — `additionalProperties: {$ref:
     * Kind, nullable: true}`, `{allOf: [$ref Kind], nullable: true}`, `anyOf: [{$ref: Kind}, {type:
     * null}]` — typed as the strings (or integers) it arrives as (`array<string, ?string>`), the callback
     * checking the enum. Typed `?Kind`, symfony/serializer's `ArrayDenormalizer` handed the null to
     * `BackedEnumNormalizer`, which refuses null: `{"otter": {"ka": null}}` was refused although the
     * document allows it. The inline enum that lists `null` itself is a string already; a nullable list
     * of enums one container deep moved the same way in 2.15.159 (`symfonyAliasInAContainerType()`).
     *
     * A nullable DATE item or value — `items: {type: [string, null], format: date}`, the canonical
     * spelling of `anyOf: [{format: date}, {type: null}]` — is held as the string for the same reason:
     * `DateTimeNormalizer` refuses null too.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, SchemaProperty>
     */
    public function symfonyWithNullableEnumMembersHeldAsStrings(array $properties): array
    {
        foreach ($properties as $index => $property) {
            if (preg_match('/^(\??array<(?:(?:string|int), )?)\?([\\\\\w]+)>$/', $property['type'], $matches) !== 1) {
                continue;
            }
            // A date arrives as a string, the callback checking its format; the backing type is what an
            // enum case arrives as: `string`, or `int` for an integer enum.
            $backing = $matches[2] === 'DateTimeImmutable'
                ? 'string'
                : $this->run->enumSchemas[PhpEmission::shortClassName($matches[2])]['type'] ?? null;
            if (!in_array($backing, ['string', 'int'], true)) {
                continue;
            }
            $properties[$index]['type'] = $matches[1] . '?' . $backing . '>';
        }

        return $properties;
    }

    /**
     * A union branch naming a union component of classes (`Shape: {oneOf: [$ref Square, $ref Circle]}`,
     * with a discriminator or without): "is a Shape" for the member the serializer built, and the
     * members written out (`x-php-raw-object`) for the decoded array it leaves where it builds none — a
     * property no PHP type spells (`anyOf: [{$ref: Shape}, {not: {type: object}}]` is `mixed`). Judged
     * as the bare class, that raw object passed `anyOf` unchecked and failed every `oneOf`. A plain class
     * needs none of this: below a `mixed` property its reference is written out already.
     *
     * @return array<string, mixed>
     */
    public function symfonyUnionComponentBranch(string $ref, string $interface): array
    {
        $members = $this->symfonyRawContainerInlined(['$ref' => $ref]);
        if (array_key_exists('$ref', $members)) {
            return ['x-php-instanceof' => $interface];
        }

        return [
            'x-php-instanceof' => $interface,
            // Nothing is built from a raw value, so no class judges an `allOf` in it: below a container.
            'x-php-raw-object' => $this->interpreter->filterInterpreterConstraints(
                constraints: $this->constraints->extractValidationConstraints($members),
                allowScalarKeywords: true,
                belowContainer: true,
            ),
        ];
    }
}
