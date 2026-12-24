<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Target\Emission\Syntax;
use OpenapiPhpDtoGenerator\Service\DtoValidationWalk;

/**
 * The interpreter's walk, rendered: its entry, then one section per keyword family — `const` and `enum`,
 * the unions, `type`, the scalar, object and array keywords, the applicators and `unevaluated*` — joined
 * with the helpers it calls (`InterpreterHelperSections`) into the validation trait's body, and the two
 * families beside it (`InterpreterKernelSections`) into theirs.
 *
 * Every rendering is one `InterpreterWalkOptions`: what the mode asked and what follows from it, the
 * wire validator of symfony and yii3 included. Made by `SchemaInterpreterRenderer` for the run.
 *
 * @internal
 */
final readonly class InterpreterWalkRenderer
{
    /**
     * The depth from which the interpreter counts the levels a kept verdict's walk reached below its node, half the
     * limit: a verdict is reused at another depth only where those levels stay short of the limit there too — see
     * {@see rememberedVerdictParts()}.
     */
    private const int DEEP_FROM = DtoValidationWalk::MAX_VALIDATION_DEPTH >> 1;

    /** The subtrees a build keeps per fold at most, the newest — see {@see BUILD_SCOPE_METHOD}. */
    private const int ACCEPTED_KEPT = 64;

    /**
     * The walk's entry, building: a member its parent's walk accepted is not walked again — see
     * {@see BUILD_SCOPE_METHOD}.
     */
    private const string BUILD_LOOKUP = <<<'PHP'
        // Building (`openApiBuildScope()`), a member is asked about after the walk of its parent accepted it already.
        if ($verdicts[4] > 0 && count($schema) === 1 && is_string($schema['x-openapi-recurse'] ?? null)) {
            $accepted = $verdicts[5][self::openApiVerdictKey($schema)] ?? [];
            for ($index = count($accepted) - 1; $index >= 0; $index--) {
                if ($accepted[$index] === $value) {
                    return [];
                }
            }
        }

PHP;

    /** The walk's exit, building: what the walk kept by path is no use to the next one — see {@see BUILD_SCOPE_METHOD}. */
    private const string BUILD_END = <<<'PHP'

            if ($verdicts[0] === $verdicts[4]) {
                $verdicts[1] = [];
            }
PHP;

    /**
     * The build scope of the two Laravel modes. `fromValidated()` builds each member of a union of classes as the first
     * class whose schema accepts it, and asks with a walk of its own: at every level of a recursive union the walk of
     * a member walked the whole subtree below it again — depth × width for a valid body. While a class builds, the
     * walks it starts keep the subtrees of its folds they accepted (by value, `===`), and the walk asked about one of
     * them next returns at once. Emptied when the outermost build of the class returns.
     */
    private const string BUILD_SCOPE_METHOD = <<<'PHP'
    /**
     * Opens (`true`) or closes a build of this class (`fromValidated()`): the walks started inside it keep, until
     * it is closed, the subtrees they accepted under the name of their fold, and a walk asked about one returns at
     * once — every level of a recursive union asked about the whole subtree below it again.
     */
    private static function openApiBuildScope(bool $open): void
    {
        $verdicts = &self::openApiWalkVerdicts();
        if ($open) {
            ++$verdicts[0];
            ++$verdicts[4];

            return;
        }
        --$verdicts[4];
        if (--$verdicts[0] === 0) {
            $verdicts = [0, [], 0, 0, 0, []];
        }
    }
PHP;

    public function __construct(
        private GenerationConfig $config,
        private InterpreterHelperSections $helpers,
        private InterpreterKernelSections $kernelSections,
    ) {
    }

    /**
     * The walk and its two families, as one rendering was asked for them (`SchemaInterpreterRenderer::renderEveryInterpreterBranch()`).
     *
     * @param array{enum: bool, temporal: bool} $valueKinds
     * @param bool $rendersWireTrait the wire validator of symfony and yii3 is being rendered
     * @return array{walk: string, keywords: string, formats: string}
     */
    public function render(
        array $valueKinds,
        bool $payloadIsHydratedObject,
        bool $resolvesRecursiveRefs,
        bool $judgesUnionsAroundNestedDtos,
        bool $readsDateTimeLeniently,
        bool $readsRawJsonShapes,
        bool $rendersWireTrait,
    ): array {
        // Skipping a nested DTO — it validates its own schema through its own callback — is a question
        // only a hydrated payload can raise. Over a raw decoded payload every value is an array or a
        // scalar, so the helper would be emitted to answer `false` at four call sites.
        $needsGeneratedDtoSkip = $payloadIsHydratedObject;
        // symfony and yii3 judge the values PHP built, where the JSON `[1]` and `{"0": 1}` are one array: read
        // only as a map, a list failed `not: {type: object}`, an `if` or a `oneOf` that runtime, reading the body
        // as sent, passes. A value is refused only when it fails read both ways — a non-empty list as a map
        // first, as it always was, then as the JSON array it most likely was (README.support-matrix).
        $readsListsBothWays = !$readsRawJsonShapes
            && in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true);
        $options = new InterpreterWalkOptions(
            payloadIsHydratedObject: $payloadIsHydratedObject,
            resolvesRecursiveRefs: $resolvesRecursiveRefs,
            readsDateTimeLeniently: $readsDateTimeLeniently,
            readsRawJsonShapes: $readsRawJsonShapes,
            canHoldEnum: $valueKinds['enum'],
            canHoldTemporal: $valueKinds['temporal'],
            needsGeneratedDtoSkip: $needsGeneratedDtoSkip,
            // What the nested DTO cannot see is the union AROUND it: a member class checks its own object
            // keywords, never the `oneOf` / `anyOf` it is one branch of — only the enclosing schema can count
            // which branches the value matches. Skipped together with the rest, an overlapping `oneOf` whose
            // matched member had an interpreter of its own accepted `{}` as matching once. A `not` or an
            // `allOf` beside the properties is not around the class but part of it — the class checks it
            // itself, and judging it here too reported every violation twice.
            needsNestedDtoApplicators: $judgesUnionsAroundNestedDtos && $needsGeneratedDtoSkip,
            // A subschema written AROUND the built class — the keywords beside `allOf: [$ref Coral]` — is no
            // part of the class's own check: the value is judged against it like any other, through its
            // payload view. Skipped, `required`, `minProperties`, `not`, `if` and every union beside the
            // reference went unchecked wherever the class carried an interpreter of its own.
            judgesAroundNestedDtos: $needsGeneratedDtoSkip,
            // The value a union nothing matched is described by: an enum case as the scalar it holds.
            mismatchValue: $valueKinds['enum'] ? '$value instanceof \BackedEnum ? $value->value : $value' : '$value',
            readsListsBothWays: $readsListsBothWays,
            // laravel and laravel-data read `[]` both ways as well: the `{}` a PHP client sends, and the empty list —
            // inside the list branch of a union, `not: {type: object}` refused the `[]` runtime passes (5.3.4).
            readsTwice: $readsListsBothWays || $readsRawJsonShapes,
            rendersWireTrait: $rendersWireTrait,
            // The two Laravel modes' validation trait, and the wire validator of symfony and yii3, read `x-php-schema-of`.
            readsWireSchemas: $rendersWireTrait
                || in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true),
            // A subschema several classes share is held by one of them (`x-openapi-fold-of`, 5.4.0): every
            // validation trait reads it off that class.
            readsFoldsOfOtherClasses: $resolvesRecursiveRefs && !$rendersWireTrait,
        );

        // The two families beside the walk, each its own trait (`interpreterFamilyTraitNames()`): the keyword
        // verdicts, and the formats with `content*`. The walk calls them; they call nothing of it.
        return [
            'walk' => $this->joinedSections(options: $options, sections: [
                ...$this->helpers->wireJudgeMethods(),
                ...$this->helpers->wireSchemaReadingMethods($options),
                ...$this->walkEntrySections($options),
                ...$this->constAndEnumSections(),
                ...$this->oneOfSections($options),
                ...$this->typeSections(),
                ...$this->scalarKeywordSections(),
                ...$this->objectKeywordSections($options),
                ...$this->arrayKeywordSections($options),
                ...$this->applicatorSections($options),
                ...$this->unevaluatedSections($options),
                ...$this->helpers->typeMatcherMethods($options),
                ...$this->helpers->valueViewMethods($options),
                ...$this->helpers->nestedDtoAndPathMethods($options),
                ...$this->helpers->annotationApplicatorMethods($options),
            ]),
            'keywords' => $this->joinedSections(options: $options, sections: $this->kernelSections->keywordVerdictSections()),
            'formats' => $this->joinedSections(options: $options, sections: $this->kernelSections->formatSections($options)),
        ];
    }

    /**
     * `validateOpenApiNode()` and the head of `validateOpenApiNodeUnchecked()`: the depth limit, the
     * recursive reference, the fast path, and the values the keywords below read.
     *
     * @return list<string>
     */
    private function walkEntrySections(InterpreterWalkOptions $options): array
    {
        $sections = [];
        $resolveRecursiveRef = $this->recursiveRefResolution($options);
        // A scalar against a schema that says nothing but its type — a map's or a list's items, most often —
        // is judged by its type alone: the whole walk asks every keyword in turn, and a map of seven integers
        // cost seven such walks (5.3.1). After the reading of a string as a scalar above, before anything else.
        // An empty schema says nothing at all: every value passes it. The mark of a schema written around a
        // built class (`x-php-around-dto`) says nothing a scalar can fail: a union's scalar branches carry it.
        $scalarTypeFastPath = <<<'PHP'

        if ($schema === []) {
            return [];
        }
PHP;
        $scalarTypeFastPath .= "\n" . <<<'PHP'

        if (is_scalar($value) && is_string($schema['type'] ?? null) && (count($schema) === 1 || (count($schema) === 2 && array_key_exists('x-php-around-dto', $schema)))) {
            return $this->matchesOpenApiCallbackType($value, $schema['type']) ? [] : [$this->openApiTypeError($path, $value, $schema['type'])];
        }
PHP;
        $scalarTypeFastPath .= "\n";
        $entryBody = $options->readsTwice
            ? <<<'PHP'
        $verdicts = &self::openApiWalkVerdicts();
/*BUILD-LOOKUP*/        ++$verdicts[0];
        $deepestOutside = $verdicts[3];
        try {
            $errors = $this->validateOpenApiNodeUnchecked($value, $schema, $path, $depth);
            if ($errors === []) {
                return [];
            }
            self::openApiListsAreArrays(true);
            try {
                return $this->validateOpenApiNodeUnchecked($value, $schema, $path, $depth) === [] ? [] : array_slice($errors, 0, self::OPENAPI_MAX_VALIDATION_ERRORS);
            } finally {
                self::openApiListsAreArrays(false);
            }
        } catch (\OverflowException $error) {
            return [$error->getMessage()];
        } finally {
            // A walk started inside another hands it back the deepest level it had reached, whatever a node cut
            // short by the depth limit left behind.
            if (--$verdicts[0] === 0) {
                $verdicts = [0, [], 0, 0, 0, []];
            } elseif ($verdicts[3] < $deepestOutside) {
                $verdicts[3] = $deepestOutside;
            }/*BUILD-END*/
        }
PHP
            : <<<'PHP'
        $verdicts = &self::openApiWalkVerdicts();
/*BUILD-LOOKUP*/        ++$verdicts[0];
        $deepestOutside = $verdicts[3];
        try {
            return array_slice($this->validateOpenApiNodeUnchecked($value, $schema, $path, $depth), 0, self::OPENAPI_MAX_VALIDATION_ERRORS);
        } catch (\OverflowException $error) {
            return [$error->getMessage()];
        } finally {
            // A walk started inside another hands it back the deepest level it had reached, whatever a node cut
            // short by the depth limit left behind.
            if (--$verdicts[0] === 0) {
                $verdicts = [0, [], 0, 0, 0, []];
            } elseif ($verdicts[3] < $deepestOutside) {
                $verdicts[3] = $deepestOutside;
            }/*BUILD-END*/
        }
PHP;
        [$nestedCall, $rememberedVerdict, $depthLimit] = self::rememberedVerdictParts($options);
        $builds = self::buildsFromValidated($options);
        $entryBody = str_replace(
            ['/*BUILD-LOOKUP*/', '/*BUILD-END*/'],
            $builds ? [self::BUILD_LOOKUP, self::BUILD_END] : ['', ''],
            $entryBody,
        );
        $sections[] = <<<PHP
    /**
     * @param array<string, mixed> \$schema
     * @return array<int, string>
     */
    private function validateOpenApiNode(mixed \$value, array \$schema, string \$path, int \$depth): array
    {
        if (\$depth > 0) {
{$nestedCall}
        }
{$entryBody}
    }

{$rememberedVerdict}

    /**
     * @param array<string, mixed> \$schema
     * @return array<int, string>
     */
    private function validateOpenApiNodeUnchecked(mixed \$value, array \$schema, string \$path, int \$depth): array
    {
{$depthLimit}
{$resolveRecursiveRef}{$scalarTypeFastPath}
        \$errors = [];
PHP;

        // The local setup lines belong to the same statement group as `$errors = []`, so they are
        // appended to that section instead of becoming blank-line separated sections of their own.
        $prologue = [];
        // With neither enums nor dates in play there is nothing to normalize, so skip the hop.
        $prologue[] = $options->canHoldEnum || $options->canHoldTemporal
            ? '        $normalizedValue = is_object($value) ? $this->normalizeOpenApiCallbackValue($value, $schema) : $value;'
            : '        $normalizedValue = $value;';

        $prologue[] = '        $structuredValue = is_object($value) ? $this->normalizeOpenApiStructuralValue($value) : $value;';
        // A non-empty LIST is a JSON array, and the object keywords ignore an array: `required`,
        // `properties`, `dependentRequired` refused `[1, 2, 3]` as an object missing its keys. Only
        // where `type` pins `object` is a list a map keyed 0..n-1. The empty array stays an object
        // — decoded, `[]` and `{}` are one value, and `json_encode([])` is how a PHP client sends
        // the empty object. A list that survives is that object, so every key below is a NAME:
        // `{"0": 1, "1": 2}` skipped `additionalProperties` as list indexes and passed unchecked.
        // Over a raw body (`readsRawJsonShapes`) every JSON object is a `\stdClass`, so the shape is
        // known rather than guessed: a non-empty array is the JSON array it was, and an object keyed
        // "0".."n-1" is still an object, whose names the list test took for indexes and left
        // unchecked. `[]` is the empty object where `type` pins `object` alone — what `json_encode([])`
        // sends for `{}` — so `required` and `minProperties` judge it as one there; elsewhere it is the
        // list it says, which the object keywords leave alone.
        $prologue[] = ($options->readsRawJsonShapes ? <<<'PHP'
        if (property_exists(self::class, 'openApiJsonShapesKnown') && self::$openApiJsonShapesKnown) {
            $structuredValue = is_array($value)
                && ($value !== [] || self::openApiListsAreArrays() || !self::openApiPinsObjectAlone($schema)
                    || (defined(self::class . '::OPENAPI_EMPTY_ARRAY_IS_A_LIST') && self::OPENAPI_EMPTY_ARRAY_IS_A_LIST))
                ? null
                : $structuredValue;
        } elseif (

PHP : "        if (\n") . <<<'PHP'
            is_array($structuredValue)
            && $structuredValue !== []
            && array_is_list($structuredValue)
            && (!in_array('object', (array)($schema['type'] ?? []), true) || in_array('array', (array)($schema['type'] ?? []), true))
        ) {
            $structuredValue = null;
        }
PHP;

        $sections[array_key_last($sections)] .= "\n" . implode("\n", $prologue);
        // Before the walk's entry, whose last section runs on into the keyword sections.
        if ($options->readsFoldsOfOtherClasses) {
            array_unshift($sections, self::foldEnteredMethod());
        }
        // yii3 names its fold-reading entry in the DTO's `#[Callback]` instead (`Yii3Traits::FOLD_READING_ENTRY`).
        if ($options->readsFoldsOfOtherClasses && $this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_YII3) {
            array_unshift($sections, self::foldsReadableMethod());
        }
        if ($options->readsFoldsOfOtherClasses || $options->resolvesRecursiveRefs) {
            array_unshift($sections, self::foldLaidOverMethod());
        }

        return $sections;
    }

    /**
     * Whether the walk is the validation trait of a Laravel mode, whose classes build members of unions of classes
     * after a walk of their own (`openApiBuildScope()`).
     */
    private static function buildsFromValidated(InterpreterWalkOptions $options): bool
    {
        return $options->readsWireSchemas && !$options->rendersWireTrait;
    }

    /**
     * A node that names a schema stored once — a fold (`x-openapi-recurse`), a definition (`x-php-def`), a
     * class's wire schema (`x-php-schema-of`) — judged once per value and path in one walk (5.4.0). A
     * union of overlapping members that each hold such a node below — `anyOf` of maps of the same recursive
     * schema — walked the value below once per member at every level: N members, depth D, N^D walks, and an
     * invalid body of a few hundred bytes held a worker for minutes. The verdict is the same every time: the
     * walk reads nothing but the value, the schema, the path, the depth and the reading flags, all in the
     * key or compared. Kept for one walk only, from its entry at depth 0 to its return, and emptied then.
     * The key rules are the runtime walk's ({@see DtoValidationWalk::rememberedVerdict()}), and so are its
     * two numbers: only a node whose walk reached {@see DtoValidationWalk::REMEMBERED_FROM_WORK} stored nodes
     * below is kept — a leaf is judged anew for less than a lookup costs, and a valid body walked once kept
     * an entry per value (100 MB for 1 MB of JSON) — and at most {@see DtoValidationWalk::REMEMBERED_VALUES_PER_NODE}
     * values per key.
     *
     * The depth is no part of the key: it reads only the depth limit, and a union whose member reaches the same
     * node one composition level deeper (`anyOf: [Node, {allOf: [Node, …]}]`) asked about each subtree at a new
     * depth on every level — depth × width. A verdict is reused at another depth where the walk below stays clear
     * of the limit there too: each is kept with the levels its walk reached below the node. Levels are counted
     * from {@see DEEP_FROM} only, by the limit's own test, so a shallow node pays nothing for it; a walk that
     * stayed above counts as reaching it, which only keeps a verdict from a depth close to the limit. A walk that
     * meets the limit throws to its entry, so no verdict that met it is kept. The third part is the depth limit,
     * which counts the levels where verdicts are kept.
     *
     * @return array{string, string, string}
     */
    private static function rememberedVerdictParts(InterpreterWalkOptions $options): array
    {
        $markers = [
            ...($options->resolvesRecursiveRefs || $options->readsFoldsOfOtherClasses ? ["\$schema['x-openapi-recurse']"] : []),
            ...($options->readsWireSchemas ? ["\$schema['x-php-def']", "\$schema['x-php-schema-of']"] : []),
        ];
        $flags = [
            ...($options->readsTwice ? ["(self::openApiListsAreArrays() ? '1' : '0')"] : []),
            ...($options->readsRawJsonShapes
                ? [
                    "(property_exists(self::class, 'openApiJsonShapesKnown') && self::\$openApiJsonShapesKnown ? '1' : '0')",
                    "(property_exists(self::class, 'openApiScalarsFromStrings') && self::\$openApiScalarsFromStrings ? '1' : '0')",
                ]
                : []),
        ];
        $keyHead = $flags === [] ? '' : implode(' . ', $flags) . ' . ';
        $markerTest = 'is_string(' . implode(' ?? ', $markers) . ' ?? null)';
        $fromWork = DtoValidationWalk::REMEMBERED_FROM_WORK;
        $perNode = 3 * DtoValidationWalk::REMEMBERED_VALUES_PER_NODE;
        $deepFrom = self::DEEP_FROM;
        $aboveDeep = self::DEEP_FROM - 1;
        $acceptedKept = self::ACCEPTED_KEPT;
        // Building (`openApiBuildScope()`): a subtree a member's walk accepted is kept for the walk the build asks of it
        // next, under the name of its fold — where the node beside the marker says nothing its fold does not. A fold
        // another class holds, named with nothing beside it, is that fold: kept under the marker as it stands.
        $recordAccepted = !self::buildsFromValidated($options) ? '' : <<<PHP
            if (\$failures === [] && \$verdicts[4] > 0 && \$verdicts[2] - \$work >= {$fromWork} && is_string(\$schema['x-openapi-recurse'] ?? null)) {
                \$foldKey = null;
                if (count(\$schema) === 2 && is_string(\$schema['x-openapi-fold-of'] ?? null)) {
                    \$foldKey = self::openApiVerdictKey(\$schema);
                } elseif (!array_key_exists('x-openapi-fold-of', \$schema) && defined(self::class . '::OPENAPI_RECURSIVE_SCHEMAS') && is_array(self::OPENAPI_RECURSIVE_SCHEMAS[\$schema['x-openapi-recurse']] ?? null)) {
                    \$fold = self::OPENAPI_RECURSIVE_SCHEMAS[\$schema['x-openapi-recurse']];
                    \$asItsFold = true;
                    foreach (\$schema as \$keyword => \$beside) {
                        \$asItsFold = \$asItsFold && (\$keyword === 'x-openapi-recurse' || (array_key_exists(\$keyword, \$fold) && \$fold[\$keyword] === \$beside));
                    }
                    \$foldKey = \$asItsFold ? self::openApiVerdictKey(['x-openapi-recurse' => \$schema['x-openapi-recurse']]) : null;
                }
                if (\$foldKey !== null) {
                    \$verdicts[5][\$foldKey][] = \$value;
                    if (count(\$verdicts[5][\$foldKey]) > {$acceptedKept}) {
                        array_shift(\$verdicts[5][\$foldKey]);
                    }
                }
            }

PHP;
        // Building, a node below the walk's entry is looked up the same way: the walk a build asks of a member written
        // inline (`TreeOneOf1` of `Tree: oneOf: [allOf: [$ref Node, …], …]`) found nothing kept under that name — its
        // parent's walk kept the subtree as `Tree` — and walked the whole subtree again at every level, twice per
        // member it tried: 4 s at 14 levels, past 15 s at 18 (5.4.0). The subtrees below it are kept as `Tree`, a fold
        // another class holds by its marker.
        $lookUpAccepted = !self::buildsFromValidated($options) ? '' : <<<'PHP'
            if ($verdicts[4] > 0 && is_string($schema['x-openapi-recurse'] ?? null) && (count($schema) === 1 || (count($schema) === 2 && is_string($schema['x-openapi-fold-of'] ?? null)))) {
                $accepted = $verdicts[5][self::openApiVerdictKey($schema)] ?? [];
                for ($index = count($accepted) - 1; $index >= 0; $index--) {
                    if ($accepted[$index] === $value) {
                        return [];
                    }
                }
            }

PHP;
        $verdictsMethod = <<<'PHP'
    /**
     * The walks running (a walk's entry at depth 0, and one started inside it), the verdicts of the nodes
     * that name a stored schema, by path, reading and schema — each a flat list of value, failures, levels
     * reached below, value, … —, the stored nodes the walk reached so far, the deepest level the walk of the
     * stored node being judged reached (0 above the levels counted), the builds of the class running and the
     * subtrees their walks accepted, by fold (`openApiBuildScope()` of the Laravel modes). The DTO's own (a
     * trait declares no static state); a class without them keeps none.
     *
     * @return array{int, array<string, array<string, list<mixed>>>, int, int, int, array<string, list<mixed>>}
     */
    private static function &openApiWalkVerdicts(): array
    {
        if (!property_exists(self::class, 'openApiWalkVerdicts')) {
            $none = [0, [], 0, 0, 0, []];

            return $none;
        }

        return self::$openApiWalkVerdicts;
    }
PHP;
        $limit = <<<'PHP'
        // An incomplete check is not a branch mismatch: not/if/anyOf must not invert or swallow it.
        if ($depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            throw new \OverflowException($path . ' exceeds maximum validation depth.');
        }
PHP;
        if (self::buildsFromValidated($options)) {
            $verdictsMethod .= "\n\n" . self::BUILD_SCOPE_METHOD;
        }
        if ($markers === []) {
            return ['            return $this->validateOpenApiNodeUnchecked($value, $schema, $path, $depth);', $verdictsMethod, $limit];
        }
        // The levels a kept verdict's walk reached, counted where the limit is tested and only from DEEP_FROM on.
        $countedLimit = <<<PHP
        // An incomplete check is not a branch mismatch: not/if/anyOf must not invert or swallow it. From {$deepFrom}
        // levels on, the deepest level reached is counted for the verdicts kept (`validateOpenApiNode()`).
        if (\$depth >= {$deepFrom}) {
            if (property_exists(self::class, 'openApiWalkVerdicts') && \$depth > self::\$openApiWalkVerdicts[3]) {
                self::\$openApiWalkVerdicts[3] = \$depth;
            }
            if (\$depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
                throw new \\OverflowException(\$path . ' exceeds maximum validation depth.');
            }
        }
PHP;
        // Written into `validateOpenApiNode()` itself rather than a method of its own: every stored node a walk reaches
        // passes here, and a call per node cost a recursive body more than the bookkeeping does.
        $nestedCall = <<<PHP
            if (!{$markerTest} || !property_exists(self::class, 'openApiWalkVerdicts') || self::\$openApiWalkVerdicts[0] === 0) {
                return \$this->validateOpenApiNodeUnchecked(\$value, \$schema, \$path, \$depth);
            }
            // A node naming a stored schema, judged once per value at its path in one walk: a union whose members hold
            // the same recursive schema below walked the value there once per member, at every level. A value is the
            // one judged when it is identical (`===`): the same array or the same object. Outside a walk (no entry at
            // depth 0 running), nothing is kept. Judged at another depth, a verdict is the same where the levels its
            // walk reached below stay short of the limit here too.
            \$verdicts = &self::\$openApiWalkVerdicts;
{$lookUpAccepted}            \$work = ++\$verdicts[2];
            // Kept by path first: most paths are walked once, and a node at a path nothing was kept for builds no key.
            \$key = null;
            if (array_key_exists(\$path, \$verdicts[1])) {
                \$key = self::openApiVerdictKey(\$schema);
                \$known = \$verdicts[1][\$path][\$key] ?? [];
                \$knownCount = count(\$known);
                for (\$index = 0; \$index < \$knownCount; \$index += 3) {
                    \$reached = \$depth + \$known[\$index + 2];
                    if (\$known[\$index] === \$value && \$reached < self::OPENAPI_MAX_VALIDATION_DEPTH) {
                        if (\$reached > \$verdicts[3] && \$reached >= {$deepFrom}) {
                            \$verdicts[3] = \$reached;
                        }

                        return \$known[\$index + 1];
                    }
                }
            }
            \$deepestOutside = \$verdicts[3];
            \$verdicts[3] = 0;
            \$failures = \$this->validateOpenApiNodeUnchecked(\$value, \$schema, \$path, \$depth);
            // A walk that stayed above the levels counted reached {$aboveDeep} at most.
            \$reach = max(\$verdicts[3], {$aboveDeep}) - \$depth;
            if (\$verdicts[3] < \$deepestOutside) {
                \$verdicts[3] = \$deepestOutside;
            }
            // Kept where the walk below reached {$fromWork} stored nodes, and for a few values per key at most (the
            // value and a view of it): a leaf costs less to judge again than to keep. Kept the second time its path is
            // walked: the first only marks the path. A valid body walks each path once and keeps nothing; a union
            // whose members walk the same subtree walks it twice at most, its children kept by then.
{$recordAccepted}            if (\$verdicts[2] - \$work >= {$fromWork}) {
                if (!array_key_exists(\$path, \$verdicts[1])) {
                    \$verdicts[1][\$path] = [];
                } else {
                    \$key ??= self::openApiVerdictKey(\$schema);
                    if (count(\$verdicts[1][\$path][\$key] ?? []) < {$perNode}) {
                        \$verdicts[1][\$path][\$key][] = \$value;
                        \$verdicts[1][\$path][\$key][] = \$failures;
                        \$verdicts[1][\$path][\$key][] = \$reach;
                    }
                }
            }

            return \$failures;
PHP;
        $rememberedMethod = <<<PHP
    /**
     * The key a stored node's verdict is kept by at its path: reading and the node. A bare reference — the marker
     * alone, or a definition with its owner — is keyed by its names: serialized instead, every level of a recursive
     * body paid for a `serialize()` of the node.
     *
     * @param array<string, mixed> \$schema
     */
    private static function openApiVerdictKey(array \$schema): string
    {
        \$node = count(\$schema) === 1 || (count(\$schema) === 2 && is_string(\$schema['x-php-def'] ?? null) && is_string(\$schema['x-php-def-of'] ?? null))
            ? implode("\\x1E", array_keys(\$schema)) . "\\x1F" . implode("\\x1E", \$schema)
            : serialize(\$schema);

        return {$keyHead}"\\x1F" . \$node;
    }

{$verdictsMethod}
PHP;

        return [$nestedCall, $rememberedMethod, $countedLimit];
    }

    /**
     * The walk's reading of a fold marker with keywords beside it: the stored fold with the marker's own keywords
     * laid over it, the local ones winning. A marker whose one keyword beside it the fold already holds, with the
     * same value, is the fold itself — the common `x-php-around-dto` beside a fold that is marked so too — and is
     * read without building the pair again at every level of a recursive body.
     */
    private static function foldLaidOverMethod(): string
    {
        return <<<'PHP'
    /**
     * @param array<mixed> $fold
     * @param array<mixed> $marker
     * @return array<mixed>
     */
    private static function openApiFoldLaidOver(array $fold, array $marker): array
    {
        if (count($marker) === 2) {
            $beside = array_key_first($marker) === 'x-openapi-recurse' ? array_key_last($marker) : array_key_first($marker);
            if (array_key_exists($beside, $fold) && $fold[$beside] === $marker[$beside]) {
                return $fold;
            }
        }

        return [...$fold, ...array_diff_key($marker, ['x-openapi-recurse' => true])];
    }
PHP;
    }

    /**
     * The method a symfony, laravel or laravel-data DTO whose constants name the class holding a fold
     * (`x-openapi-fold-of`, 5.4.0) calls before its schema is walked: only a trait that follows those markers has
     * it. Beside an older copy of the trait, left in a shared traits directory, the DTO fails at once instead of
     * being judged by half its schema — the older walk read such a marker off the DTO itself, found nothing, and
     * passed what it should have refused.
     */
    private static function foldsReadableMethod(): string
    {
        return <<<'PHP'
    /**
     * Called by a DTO whose constants name the class holding a fold (`x-openapi-fold-of`): a trait older than
     * those markers has no such method, and the DTO is refused at once rather than judged by half its schema.
     */
    private static function openApiFoldsReadable(): void
    {
    }
PHP;
    }

    /**
     * The resolution of a `x-openapi-recurse` marker, every framework mode (5.4.0). Without `x-openapi-fold-of`, the fold is the
     * walking class's own, read as it always was — a DTO an older version wrote judges as before. With it, the
     * fold is held by the generated DTO it names, read off that class's `OPENAPI_RECURSIVE_SCHEMAS`: a class
     * named by union branches of several others holds its fold once. A name that is no class, or a class
     * without that fold, is refused: a schema left half-checked would pass what it should not. One reflection
     * per entry and no more: the class, its two methods and its constant each looked up first made a `oneOf`
     * of two such branches 6% slower to validate than the spelled-out branches of 5.3.
     */
    private static function foldEnteredMethod(): string
    {
        return <<<'PHP'
    /**
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function openApiFoldEntered(array $schema, string $path): array
    {
        $recursiveRef = $schema['x-openapi-recurse'] ?? null;
        if (!is_string($recursiveRef)) {
            return $schema;
        }
        if (!array_key_exists('x-openapi-fold-of', $schema)) {
            if (!defined(self::class . '::OPENAPI_RECURSIVE_SCHEMAS') || !array_key_exists($recursiveRef, self::OPENAPI_RECURSIVE_SCHEMAS)) {
                return $schema;
            }
            /** @var array<string, mixed> $resolved */
            $resolved = self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef];

            return count($schema) === 1 ? $resolved : self::openApiFoldLaidOver($resolved, $schema);
        }
        $holder = $schema['x-openapi-fold-of'];
        $folds = null;
        if ($holder === self::class && defined(self::class . '::OPENAPI_RECURSIVE_SCHEMAS')) {
            $folds = self::OPENAPI_RECURSIVE_SCHEMAS;
        } elseif (is_string($holder)) {
            try {
                $folds = (new \ReflectionClassConstant($holder, 'OPENAPI_RECURSIVE_SCHEMAS'))->getValue();
            } catch (\ReflectionException) {
                $folds = null;
            }
        }
        if (!is_array($folds) || !is_array($folds[$recursiveRef] ?? null)) {
            throw new \LogicException(sprintf(
                '%s points at the schema of %s held by %s, which is no generated DTO holding it: regenerate the DTOs.',
                $path === '' ? 'A union branch' : $path,
                $recursiveRef,
                is_string($holder) ? $holder : get_debug_type($holder),
            ));
        }

        if (count($schema) === 2) {
            return $folds[$recursiveRef];
        }
        // The keywords a marker keeps beside it are most often the stored node's own, as they were.
        $beside = array_diff_key($schema, ['x-openapi-recurse' => true, 'x-openapi-fold-of' => true]);

        return array_intersect_key($folds[$recursiveRef], $beside) === $beside ? $folds[$recursiveRef] : [...$folds[$recursiveRef], ...$beside];
    }
PHP;
    }

    /**
     * The lines that put a stored schema in place of what points at it, at the single entry point of
     * the walk.
     */
    private function recursiveRefResolution(InterpreterWalkOptions $options): string
    {
        // A self-referential schema is stored once and pointed at. Resolved here, at the single entry
        // point of the walk, so every position that can hold one — a property, an item, a branch — gets
        // it for free. The local keywords win over the stored ones: `nullable` is added at the marker. The
        // common marker — `x-php-around-dto` beside a fold marked so too — is the fold, told here without a call.
        $resolveRecursiveRef = $options->readsFoldsOfOtherClasses
            ? <<<'PHP'

        $recursiveRef = $schema['x-openapi-recurse'] ?? null;
        if (is_string($recursiveRef)) {
            // The walking class's own fold, read in place; one another class holds is read off that class.
            $schema = !array_key_exists('x-openapi-fold-of', $schema) && defined(self::class . '::OPENAPI_RECURSIVE_SCHEMAS') && is_array(self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef] ?? null)
                ? (count($schema) === 1 || (count($schema) === 2 && ($schema['x-php-around-dto'] ?? null) === true && (self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef]['x-php-around-dto'] ?? null) === true)
                    ? self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef]
                    : self::openApiFoldLaidOver(self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef], $schema))
                : $this->openApiFoldEntered($schema, $path);
        }
PHP
            : ($options->resolvesRecursiveRefs
            ? <<<'PHP'

        $recursiveRef = $schema['x-openapi-recurse'] ?? null;
        if (is_string($recursiveRef) && defined(self::class . '::OPENAPI_RECURSIVE_SCHEMAS') && array_key_exists($recursiveRef, self::OPENAPI_RECURSIVE_SCHEMAS)) {
            /** @var array<string, mixed> $resolved */
            $schema = count($schema) === 1 || (count($schema) === 2 && ($schema['x-php-around-dto'] ?? null) === true && (self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef]['x-php-around-dto'] ?? null) === true)
                ? self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef]
                : self::openApiFoldLaidOver(self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef], $schema);
        }
PHP
            : '');
        // A wire schema's reference to a generated class (`x-php-schema-of`, 5.0): that class's own wire
        // schema, read off its constant, as one more `allOf` member — what the reference says joins what
        // stands beside it, and an `unevaluated*` beside it sees what it evaluated. The two Laravel modes
        // judge a body by it, and so does the wire validator of symfony and yii3.
        if ($options->readsWireSchemas) {
            $resolveRecursiveRef .= <<<'PHP'

        // A payload read off a form or a query string holds every scalar as the string it was sent as, which
        // Laravel's own rules read as the number or the boolean it spells: judged so where no raw JSON says
        // otherwise (`openApiJudgeWire()` raises the flag).
        if (property_exists(self::class, 'openApiScalarsFromStrings') && self::$openApiScalarsFromStrings) {
            $value = self::openApiScalarFromString($value, $schema['type'] ?? null);
        }
        $wireClass = $schema['x-php-schema-of'] ?? null;
        if (is_string($wireClass) && !defined(self::openApiClassName($wireClass) . '::OPENAPI_WIRE_SCHEMA')) {
            // Named and not there: a class generated by another run, or a generator defect. Never a silent pass.
            throw new \LogicException(sprintf('%s names the wire schema of %s, which declares none: regenerate both.', $path, $wireClass));
        }
        // A bare reference — a class's wire schema or a definition, nothing beside it — is the one `allOf` member it
        // stands for, judged in its place: wrapped, every level of a recursive body walked a node holding the member
        // and nothing else. At the same depth, as a fold is read in place: a level of the reference cost a level of
        // nesting the class validation of symfony and yii3 never counted, and a body 62 levels deep was refused here
        // and accepted there. A member that is a bare reference again counts a level, so a chain of them ends.
        if ((count($schema) === 1 && is_string($wireClass)) || (count($schema) === 2 && is_string($schema['x-php-def'] ?? null) && is_string($schema['x-php-def-of'] ?? null))) {
            /** @var array<string, mixed> $member */
            $member = self::openApiWithWireSchemaOf($schema)['allOf'][0];
            $chained = count($member) === 1 && is_string($member['x-php-schema-of'] ?? null)
                || count($member) === 2 && is_string($member['x-php-def'] ?? null) && is_string($member['x-php-def-of'] ?? null);

            return $chained ? $this->validateOpenApiNode($value, $member, $path, $depth + 1) : $this->validateOpenApiNodeUnchecked($value, $member, $path, $depth);
        }
        // A class composed of `allOf` and a union under a written `discriminator.mapping` is a discriminator base
        // runtime's deserializer picks the member of by the tag alone: a tag the mapping does not hold is refused
        // there whatever branch the object holds by, and so here (5.4.0). A property-level union keeps its reading.
        $tagged = is_array($schema['discriminator'] ?? null) && is_array($schema['allOf'] ?? null) && (is_array($schema['oneOf'] ?? null) || is_array($schema['anyOf'] ?? null)) && ($value instanceof \stdClass || (is_array($value) && $value !== [] && !array_is_list($value)))
            ? (array)$value
            : null;
        $tagProperty = $tagged === null ? null : ($schema['discriminator']['propertyName'] ?? null);
        $tagMapping = $tagged === null ? null : ($schema['discriminator']['mapping'] ?? null);
        if (is_string($tagProperty) && is_array($tagMapping) && $tagMapping !== [] && array_key_exists($tagProperty, $tagged)) {
            $wireTag = $tagged[$tagProperty];
            if (!(is_string($wireTag) || is_int($wireTag)) || !array_key_exists((string)$wireTag, $tagMapping)) {
                return [sprintf(ValidationError::DiscriminatorValue->template(), $path, $tagProperty, implode(', ', array_keys($tagMapping)))];
            }
        }
        $schema = self::openApiWithWireSchemaOf($schema);
        // `[]` where the node asks for an object alone is the empty object a PHP client sends, for the node and
        // for every applicator below it alike: read as a list by an `allOf` member that states no `type`, it
        // passed that member's `minProperties` while the member beside it took it as the object (5.3.4).
        if (
            $value === []
            && property_exists(self::class, 'openApiJsonShapesKnown') && self::$openApiJsonShapesKnown
            && !(defined(self::class . '::OPENAPI_EMPTY_ARRAY_IS_A_LIST') && self::OPENAPI_EMPTY_ARRAY_IS_A_LIST)
            // The class member of a union beside a list member says `not: {type: array}`: `[]` is the list there.
            && !in_array('array', (array)(is_array($schema['not'] ?? null) ? ($schema['not']['type'] ?? []) : []), true)
            // Not in the second reading, where `[]` is the list it says (`validateOpenApiNode()`).
            && !self::openApiListsAreArrays()
        ) {
            // One value is one JSON value, decided here, where the value meets the node, for every applicator below
            // alike: the empty object where the node takes an object and no list, the list everywhere else — each
            // deciding for itself, `type: array` beside `oneOf: [{type: object}]` passed `[]` as both (5.3.4). An
            // empty value holds nothing deeper, so the second reading's flag says "list" for the subtree.
            if (self::openApiPinsObjectAlone($schema) || (self::openApiAdmitsKind($schema, 'object') && !self::openApiAdmitsKind($schema, 'array'))) {
                $value = new \stdClass();
            } elseif (self::openApiListsAreArrays(true)) {
                // Only where the class keeps the flag: without it nothing changes, and the node met itself again.
                try {
                    return self::validateOpenApiNodeUnchecked($value, $schema, $path, $depth);
                } finally {
                    self::openApiListsAreArrays(false);
                }
            }
        }
PHP;
        }

        return $resolveRecursiveRef;
    }

    /**
     * `const` and `enum`, asked only of a value of the right type.
     *
     * @return list<string>
     */
    private function constAndEnumSections(): array
    {
        $sections = [];
        // A value of the wrong type is told so once (5.3.7), as `DtoValidator` tells it: the `type` check
        // below refuses it, and "must be one of: 0, 1." beside "must be of type integer." was noise.
        $typeGuard = '';
        // The null `nullable: true` admits passes the type check below, so it is no wrong type here.
        $nullAdmitted = "\n            && !(\$value === null && (\$schema['nullable'] ?? false) === true)";
        $sections[] = <<<PHP
        \$wrongType = array_key_exists('type', \$schema){$nullAdmitted}
            && (is_string(\$schema['type'])
                ? !\$this->matchesOpenApiCallbackType(\$normalizedValue, \$schema['type'])
                : array_filter((array)\$schema['type'], fn(mixed \$candidateType): bool => is_string(\$candidateType) && \$this->matchesOpenApiCallbackType(\$normalizedValue, \$candidateType)) === []);
PHP;
        $typeGuard = ' && !$wrongType';

        $sections[] = <<<PHP
        if (array_key_exists('const', \$schema){$typeGuard}) {
            \$errors = [...\$errors, ...\$this->openApiConstErrors(\$path, \$normalizedValue, \$schema['const'])];
        }
PHP;

        $sections[] = <<<PHP
        if (is_array(\$schema['enum'] ?? null){$typeGuard}) {
            \$errors = [...\$errors, ...\$this->openApiEnumErrors(\$path, \$normalizedValue, \$schema['enum'])];
        }
PHP;

        return $sections;
    }

    /**
     * The discriminator check, as `oneOf` carries it; a `discriminator` standing alone reads the same
     * lines one level out.
     */
    private function discriminatorCheck(): string
    {
        // A member held as the decoded value — an inline union nested in an outer one, whose classes
        // nothing builds — has no class to ask: the tag is read from its keys, a missing or unknown one
        // is refused, and the member it names must be the branch that matched (`x-discriminator-branches`,
        // the branch index per tag). Under `anyOf` that branch is judged on its own.
        $decodedDiscriminatorCheck = <<<'PHP'
 elseif (
                    $discriminatorProperty !== null
                    && $discriminatorMap !== null
                    && ((is_array($value) && !array_is_list($value)) || $value instanceof \stdClass)
                ) {
                    $discriminatorCarrier = (array)$value;
                    if (!array_key_exists($discriminatorProperty, $discriminatorCarrier)) {
                        $errors[] = sprintf('%s discriminator property %s is required', $path, $discriminatorProperty);
                    } else {
                        $discriminatorValue = $discriminatorCarrier[$discriminatorProperty];
                        $mapKey = is_scalar($discriminatorValue) ? (string)$discriminatorValue : null;
                        $memberBranch = $mapKey !== null && is_array($schema['x-discriminator-branches'] ?? null)
                            ? ($schema['x-discriminator-branches'][$mapKey] ?? null)
                            : null;
                        if ($mapKey === null || !array_key_exists($mapKey, $discriminatorMap)) {
                            $errors[] = sprintf(
                                ValidationError::DiscriminatorValue->template(),
                                $path,
                                $discriminatorProperty,
                                implode(', ', array_keys($discriminatorMap)),
                            );
                        } elseif (is_int($memberBranch)) {
                            $memberSchema = $schema['anyOf'][$memberBranch] ?? null;
                            $memberMatched = $matchedBranchIndex !== null
                                ? $matchedBranchIndex === $memberBranch
                                : !is_array($memberSchema) || $this->validateOpenApiNode($value, $memberSchema, $path, $depth + 1) === [];
                            if (!$memberMatched) {
                                $errors[] = sprintf(ValidationError::DiscriminatorClass->template(), $path, $discriminatorProperty);
                            }
                        }
                    }
                }
PHP;

        // The discriminator picks the variant, whichever keyword lists them: a value of one variant
        // carrying another's tag — or a tag the mapping does not name — is refused. Under `oneOf` once
        // the union itself has matched; under `anyOf` on its own, since the branches of a property-level
        // one may live elsewhere (Symfony's `Assert\AtLeastOneOf`) and only the mapping stays here.
        $discriminatorCheck = <<<'PHP'
                $discriminatorProperty = is_string($schema['x-discriminator-property'] ?? null)
                    ? $schema['x-discriminator-property']
                    : null;
                $discriminatorPhpProperty = is_string($schema['x-discriminator-php-property'] ?? null)
                    ? $schema['x-discriminator-php-property']
                    : null;
                $discriminatorMap = is_array($schema['x-discriminator-map'] ?? null)
                    ? $schema['x-discriminator-map']
                    : null;

                if ($discriminatorProperty !== null && $discriminatorMap !== null && is_object($value)__DECODED_OBJECT_GUARD__) {
                    $phpProperty = $discriminatorPhpProperty ?? $discriminatorProperty;
                    // The DTO keeps its state private: read the discriminator from the payload it
                    // reports, keyed by the OpenAPI name, and fall back to a public property for a
                    // hand-written object. get_object_vars() lists only what this scope may read:
                    // property_exists() also answers for a private property of another DTO, and
                    // reading that one is an Error.
                    $discriminatorPayload = $this->normalizeOpenApiStructuralValue($value);
                    $discriminatorCarrier = is_array($discriminatorPayload) ? $discriminatorPayload : [];
                    $readableProperties = get_object_vars($value);
                    if (!array_key_exists($discriminatorProperty, $discriminatorCarrier) && !array_key_exists($phpProperty, $readableProperties)) {
                        $errors[] = sprintf('%s discriminator property %s is required', $path, $discriminatorProperty);
                    } else {
                        $discriminatorValue = $discriminatorCarrier[$discriminatorProperty]
                            ?? $readableProperties[$phpProperty] ?? null;
                        // A variant whose discriminator is a one-value `enum` holds it as its enum case.
                        if ($discriminatorValue instanceof \BackedEnum) {
                            $discriminatorValue = $discriminatorValue->value;
                        }
                        $mapKey = is_scalar($discriminatorValue) ? (string)$discriminatorValue : null;
                        if ($mapKey === null || !array_key_exists($mapKey, $discriminatorMap)) {
                            $errors[] = sprintf(
                                ValidationError::DiscriminatorValue->template(),
                                $path,
                                $discriminatorProperty,
                                implode(', ', array_keys($discriminatorMap)),
                            );
                        } elseif (is_string($expectedClass = $discriminatorMap[$mapKey]) && $expectedClass !== '') {
                            $expectedFqcn = self::openApiClassName($expectedClass);
                            // Refused only where the property could have been built as the class the tag names — a
                            // branch of this union is that class. A tag naming a class the property never holds — the
                            // schema's own `allOf` part, a class a use-site discriminator names beside one built class —
                            // is judged by the schema alone, as runtime does (5.4.0).
                            $expectedIsABranch = false;
                            foreach ([...(is_array($schema['oneOf'] ?? null) ? $schema['oneOf'] : []), ...(is_array($schema['anyOf'] ?? null) ? $schema['anyOf'] : [])] as $unionBranch) {
                                $branchClass = is_array($unionBranch) ? ($unionBranch['x-php-instanceof'] ?? null) : null;
                                $expectedIsABranch = $expectedIsABranch || (is_string($branchClass) && ltrim($branchClass, '\\') === ltrim($expectedFqcn, '\\'));
                            }
                            if (!$value instanceof $expectedFqcn && $expectedIsABranch) {
                                $errors[] = sprintf(ValidationError::DiscriminatorClass->template(), $path, $discriminatorProperty);
                            }
                        }
                    }
                }
PHP . $decodedDiscriminatorCheck;
        // A decoded object (`stdClass`) has no class either: it goes to the decoded check, not `instanceof`.
        return str_replace(
            search: '__DECODED_OBJECT_GUARD__',
            replace: ' && !$value instanceof \stdClass',
            subject: $discriminatorCheck,
        );
    }

    /**
     * `oneOf`: the branches counted, the discriminator beside them.
     *
     * @return list<string>
     */
    private function oneOfSections(InterpreterWalkOptions $options): array
    {
        $sections = [];
        $discriminatorCheck = $this->discriminatorCheck();
        // Mirror the runtime validator: a branch whose declared type cannot match is skipped
        // instead of contributing a misleading "must be of type ..." reason.
        $oneOfTypeGate = <<<'PHP'
                // `nullable: true` says "or null": it admits null, and never makes null match twice — save where
                // the branch's own `type` lists null (`x-null-is-typed`): judged whole, null is a match like any other.
                if ($normalizedValue === null && ($branch['nullable'] ?? false) === true) {
                    if (($branch['x-null-is-typed'] ?? false) !== true) {
                        $nullableBranchAdmitsNull = true;
                        continue;
                    }
                } elseif (array_key_exists('type', $branch) && !$this->matchesOpenApiCallbackType($normalizedValue, $branch['type'])) {
                    continue;
                }

PHP;
        $oneOfTypeGate .= <<<'PHP'
                if (is_array($normalizedValue) && array_is_list($normalizedValue) && $this->openApiListBelongsToArrayBranch($normalizedValue, $schema['oneOf'], $branch)) {
                    continue;
                }

PHP;
        $nullableInit = "\n            \$nullableBranchAdmitsNull = false;";
        $nullableFold = "\n\n            if (\$matchingBranches === 0 && \$nullableBranchAdmitsNull) {\n                \$matchingBranches = 1;\n            }";
        // A hydrated date has lost its wire shape, and each branch renders it in that branch's own
        // format — so `format: date` and `format: date-time` both matched it. On the wire the two
        // never overlap, so among the temporal branches one match is all a date can have.
        $temporalMatchCount = $options->canHoldTemporal
            ? <<<'PHP'
                    if ($value instanceof \DateTimeInterface && in_array($branch['format'] ?? null, ['date', 'date-time'], true)) {
                        $temporalBranchMatched = true;
                        continue;
                    }

PHP
            : '';
        $temporalMatchInit = $options->canHoldTemporal ? "\n            \$temporalBranchMatched = false;" : '';
        $temporalMatchFold = $options->canHoldTemporal
            ? "\n\n            if (\$temporalBranchMatched) {\n                \$matchingBranches++;\n            }"
            : '';
        // A branch a generated class checks, which the interpreter cannot judge: a value of its
        // type may be it. Counted apart, it neither fails the union nor makes a second match.
        $oneOfCheckedByClass = <<<'PHP'
                if (($branch['x-php-checked-by-class'] ?? false) === true) {
                    if ($this->openApiValueFitsCheckedByClassBranch($value, $branch, $path, $depth)) {
                        $undecidedBranches++;
                    }
                    continue;
                }


PHP;
        $undecidedInit = "\n            \$undecidedBranches = 0;";
        // The decoded-value discriminator check asks WHICH branch matched, not only how many.
        $matchedBranchInit = "\n            \$matchedBranchIndex = null;";
        $branchLoopKey = '$branchIndex => ';
        $recordMatchedBranch = "\n                        \$matchedBranchIndex = \$branchIndex;";
        $recordMatchedBranchInNodePath = "\n                    \$matchedBranchIndex = \$branchIndex;";
        // A decoded object whose tag names a member branch is judged against THAT member only: members
        // that overlap apart from the tag both fit it, and counting both refused every valid payload
        // as matching more than one branch, where the discriminated union is one match.
        $decodedRouteInit = <<<'PHP'

            $routedBranchIndex = null;
            if (
                is_array($schema['x-discriminator-branches'] ?? null)
                && is_string($schema['x-discriminator-property'] ?? null)
                && ((is_array($value) && !array_is_list($value)) || $value instanceof \stdClass)
            ) {
                $routedTag = ((array)$value)[$schema['x-discriminator-property']] ?? null;
                $routedBranchIndex = is_scalar($routedTag) ? ($schema['x-discriminator-branches'][(string)$routedTag] ?? null) : null;
            }
PHP;
        // A decoded object whose tag names no member: members that overlap apart from the tag both fit
        // it, and "matches more than one branch" hid that the tag itself is what is wrong.
        // symfony and yii3 alone mark the member branches (`x-discriminator-branches`).
        $unknownTagCheck = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)
            ? <<<'PHP'
if (
                $matchingBranches > 1
                && $routedBranchIndex === null
                && is_array($schema['x-discriminator-branches'] ?? null)
                && is_array($schema['x-discriminator-map'] ?? null)
                && is_string($schema['x-discriminator-property'] ?? null)
                && ((is_array($value) && !array_is_list($value)) || $value instanceof \stdClass)
            ) {
                $errors[] = sprintf(
                    ValidationError::DiscriminatorValue->template(),
                    $path,
                    $schema['x-discriminator-property'],
                    implode(', ', array_keys($schema['x-discriminator-map'])),
                );
            } else
PHP
            : '';
        $decodedRouteSkip = <<<'PHP'
                if (
                    is_int($routedBranchIndex)
                    && $branchIndex !== $routedBranchIndex
                    && in_array($branchIndex, $schema['x-discriminator-branches'], true)
                ) {
                    continue;
                }

PHP;
        // Symfony: a class branch carrying its schema written out (`x-php-raw-object`) judges the raw
        // object the serializer left it against that schema, as `anyOf` does — "is that class"
        // refused every decoded object, the valid ones included. A built object is still judged by
        // its class alone.
        $oneOfRawObject = <<<'PHP'
 elseif (
                        is_array($branch['x-php-raw-object'] ?? null)
                        && ((is_array($value) && ($value === [] || !array_is_list($value))) || $value instanceof \stdClass)
                    ) {
                        $errorsForBranch = $this->validateOpenApiNode($value, self::openApiRawObjectSchema($branch), $path, $depth + 1);
                        if ($errorsForBranch === []) {
                            $matchingBranches++;
PHP
            . $recordMatchedBranch
            . <<<'PHP'

                        } else {
                            array_push($branchErrors, ...$errorsForBranch);
                        }
                    }
PHP;
        $noMatchCondition = '$matchingBranches === 0 && $undecidedBranches === 0';
        $sections[] = <<<PHP
        if (is_array(\$schema['oneOf'] ?? null)) {
            \$matchingBranches = 0;{$temporalMatchInit}{$nullableInit}{$undecidedInit}{$matchedBranchInit}{$decodedRouteInit}
            \$branchErrors = [];
            foreach (\$schema['oneOf'] as {$branchLoopKey}\$branch) {
                // A boolean branch: `true` takes every value, `false` none (5.3.4).
                if (is_bool(\$branch)) {
                    \$branch = \$branch ? [] : ['not' => []];
                }
                if (!is_array(\$branch)) {
                    continue;
                }

{$decodedRouteSkip}{$oneOfCheckedByClass}                if (is_string(\$branchClass = \$branch['x-php-instanceof'] ?? null) && \$branchClass !== '') {
                    \$branchFqcn = self::openApiClassName(\$branchClass);
                    // `{\$ref: X, nullable: true}`: X or null.
                    if ((is_object(\$value) && \$value instanceof \$branchFqcn) || (\$value === null && (\$branch['nullable'] ?? false) === true)) {
                        \$matchingBranches++;{$recordMatchedBranch}
                    }{$oneOfRawObject}
                    continue;
                }

{$oneOfTypeGate}                // Keep why each branch failed: with no match at all those reasons are far more
                // useful than "does not match any oneOf branch".
                \$errorsForBranch = \$this->validateOpenApiNode(\$value, \$branch, \$path, \$depth + 1);
                if (\$errorsForBranch === []) {
{$temporalMatchCount}                    \$matchingBranches++;{$recordMatchedBranchInNodePath}
                    continue;
                }

                array_push(\$branchErrors, ...\$errorsForBranch);
            }{$temporalMatchFold}{$nullableFold}

            {$unknownTagCheck}if (\$matchingBranches > 1) {
                \$errors[] = sprintf(ValidationError::SeveralOneOfBranches->template(), \$path);
            } elseif ({$noMatchCondition}) {
                \$errors = \$branchErrors === []
                    ? [...\$errors, \$this->openApiUnionMismatchError(\$path, 'oneOf', \$schema['oneOf'], {$options->mismatchValue})]
                    : [...\$errors, ...array_values(array_unique(\$branchErrors))];
            }

            if (\$matchingBranches === 1) {
{$discriminatorCheck}
            }
        }
PHP;

        return $sections;
    }

    /**
     * `type`, as one name or as a list of them.
     *
     * @return list<string>
     */
    private function typeSections(): array
    {
        $sections = [];
        $unionTypeBranch = match (true) {
            $this->config->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES) => <<<'PHP'
            } elseif (is_array($typeConstraint)) {
                if (!array_any($typeConstraint, fn(mixed $candidateType): bool => is_string($candidateType) && $this->matchesOpenApiCallbackType($normalizedValue, $candidateType))) {
                    $errors[] = $this->openApiTypeError($path, $normalizedValue, $typeConstraint);
                }

PHP,
            default => <<<'PHP'
            } elseif (is_array($typeConstraint)) {
                $typeMatched = false;
                foreach ($typeConstraint as $candidateType) {
                    if (is_string($candidateType) && $this->matchesOpenApiCallbackType($normalizedValue, $candidateType)) {
                        $typeMatched = true;
                        break;
                    }
                }
                if (!$typeMatched) {
                    $errors[] = $this->openApiTypeError($path, $normalizedValue, $typeConstraint);
                }

PHP,
        };
        // The sentence is `DtoValidator`'s own (`DtoSchemaKeywords::typeError()`): an associative array for
        // `array`, an integer past PHP's range, a number past the float range each named as such.
        $listTypeMessage = <<<'PHP'
                    $errors[] = $this->openApiTypeError($path, $normalizedValue, $typeConstraint);
PHP;
        $nullableTypeGuard = " && !(\$value === null && (\$schema['nullable'] ?? false) === true)";
        $sections[] = <<<PHP
        if (array_key_exists('type', \$schema){$nullableTypeGuard}) {
            \$typeConstraint = \$schema['type'];
            if (is_string(\$typeConstraint)) {
                if (!\$this->matchesOpenApiCallbackType(\$normalizedValue, \$typeConstraint)) {
{$listTypeMessage}
                }
{$unionTypeBranch}            }
        }
PHP;

        return $sections;
    }

    /**
     * Whether the schema holds any of the keywords, written as one `array_key_exists()` per keyword: a call
     * asked at every scalar the walk reaches cost more than the keywords it looks for.
     *
     * @param list<string> $keywords
     */
    private static function holdsAnyKeyword(array $keywords): string
    {
        return '(' . implode(' || ', array_map(
            callback: static fn(string $keyword): string => sprintf("array_key_exists('%s', \$schema)", $keyword),
            array: $keywords,
        )) . ')';
    }

    /**
     * The numeric bounds, the string keywords and `content*`.
     *
     * @return list<string>
     */
    private function scalarKeywordSections(): array
    {
        $sections = [];
        $numericKeywordTest = self::holdsAnyKeyword(['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf']);

        // The bounds are read in their canonical form only: `SchemaNormalizer` writes a 3.0 boolean
        // `exclusiveMinimum` as the numeric one and a number written as a string as the number.
        $sections[] = sprintf(
            "        if ((is_int(\$normalizedValue) || is_float(\$normalizedValue)) && %s) {\n            \$errors = [...\$errors, ...\$this->openApiNumericErrors(\$path, \$normalizedValue, \$schema)];\n        }",
            $numericKeywordTest,
        );

        $sections[] = <<<'PHP'
        if ((is_int($normalizedValue) || is_float($normalizedValue)) && is_string($format = $schema['format'] ?? null)) {
            $errors = [...$errors, ...$this->validateOpenApiNumericFormat($path, $normalizedValue, $format)];
        }
PHP;

        $stringKeywordTest = self::holdsAnyKeyword(['minLength', 'maxLength', 'pattern', 'format']);

        $lengthChecks = <<<'PHP'
            $length = mb_strlen($normalizedValue);
            $errors = [...$errors, ...$this->openApiLengthErrors($path, $length, $schema)];

PHP;
        // A value already too long is refused, and the length was the cheap question: running the
        // pattern over it as well let a long value buy a full backtrack-limit burn.
        $withinMaxLength = '(($maxLength = $this->openApiIntConstraint($schema[\'maxLength\'] ?? null)) === null || $length <= $maxLength) && ';
        // A pattern `preg_match()` could not RUN has no verdict, so it is thrown like the depth
        // limit: `not`, `if` and `contains` read errors as "did not match" and passed a value the
        // engine gave up on, and the throw also ends the walk — the next item of a long list would
        // burn the whole backtrack limit again. Invalid UTF-8 in the value is thrown with it.
        // A pattern PCRE cannot COMPILE (`PREG_INTERNAL_ERROR`: valid ECMA-262 such as an
        // unbounded lookbehind) is a fact about the document, not an unfinished check: it stays
        // an ordinary error, so a branch carrying it fails and a sibling still decides, as it did
        // before run-time failures refused — the runtime validator draws the same line.
        $patternCheck = <<<PHP
            if ({$withinMaxLength}is_string(\$pattern = \$schema['pattern'] ?? null) && \$pattern !== '') {
                \$regex = \$this->delimitOpenApiPattern(\$pattern);
                set_error_handler(static fn(): bool => true);
                try {
                    \$match = preg_match(\$regex, \$normalizedValue);
                } finally {
                    restore_error_handler();
                }

                if (\$match === false && preg_last_error() === PREG_INTERNAL_ERROR) {
                    \$errors[] = sprintf(ValidationError::InvalidPattern->template(), \$path, \$pattern);
                } elseif (\$match === false) {
                    throw new \\OverflowException(preg_last_error() === PREG_BAD_UTF8_ERROR
                        ? sprintf(ValidationError::InvalidUtf8->template(), \$path)
                        : sprintf('%s could not be checked: the regex engine gave up on pattern %s', \$path, \$pattern));
                } elseif (\$match !== 1) {
                    \$errors[] = sprintf(ValidationError::Pattern->template(), \$path, \$pattern);
                }
            }

PHP;

        $formatCheck = <<<'PHP'
            if (is_string($format = $schema['format'] ?? null) && !$this->isValidOpenApiStringFormat($normalizedValue, $format)) {
                $errors[] = sprintf(ValidationError::Format->template(), $path, $format);
            }

PHP;

        $stringBody = rtrim($lengthChecks . $patternCheck . $formatCheck, "\n");
        $sections[] = <<<PHP
        if (is_string(\$normalizedValue) && {$stringKeywordTest}) {
{$stringBody}
        }
PHP;

        $sections[] = <<<'PHP'
        if (is_string($value) && (array_key_exists('contentEncoding', $schema) || array_key_exists('contentMediaType', $schema) || array_key_exists('contentSchema', $schema))) {
            $content = $this->openApiContentDocument($path, $value, $schema);
            $errors = [...$errors, ...$content['errors']];
            if ($content['judge'] && is_array($schema['contentSchema'] ?? null)) {
                $errors = [
                    ...$errors,
                    ...$this->openApiContentShapeErrors($path, $content['document'], $schema['contentSchema'], $depth + 1),
                    ...$this->validateOpenApiNode($content['document'], $schema['contentSchema'], $path, $depth + 1),
                ];
            }
        }
PHP;

        return $sections;
    }

    /**
     * The object keywords: the counts and `uniqueItems`, `required`, `properties`, `patternProperties`,
     * `additionalProperties` and what depends on a property being there.
     *
     * @return list<string>
     */
    private function objectKeywordSections(InterpreterWalkOptions $options): array
    {
        $sections = [];
        // Over a raw body a non-empty array is a JSON array: no properties to count. `[]` where `type`
        // pins `object` alone is the empty object a PHP client sends, `json_encode([])`, and counts.
        $rawShapeCount = $options->readsRawJsonShapes ? <<<'PHP'

            if (property_exists(self::class, 'openApiJsonShapesKnown') && self::$openApiJsonShapesKnown) {
                $countsProperties = !is_array($value)
                    || ($value === [] && self::openApiPinsObjectAlone($schema)
                        && !(defined(self::class . '::OPENAPI_EMPTY_ARRAY_IS_A_LIST') && self::OPENAPI_EMPTY_ARRAY_IS_A_LIST));
            }
PHP : '';
        $sections[] = <<<'PHP'
        if (is_array($value) || is_object($value)) {
            $structural = is_array($value) ? $value : $this->normalizeOpenApiStructuralValue($value);
            // Presence belongs to the payload view. Null remains a real list item/object value.
            $valueArray = is_array($structural) ? $structural : [];
            $count = count($valueArray);
            // An enum case or a date the DTO built is the scalar it was sent as: no properties to count — read as
            // an empty object, `1` failed `contains: {minProperties: 1}` (5.3.4).
            $countsProperties = is_array($structural) || is_object($structural);
            // The item keywords speak about a LIST. A JSON object reaches this point as an array with
            // its member names for keys, and `minItems` beside no `type` counted those members as
            // items — refusing an object the keyword says nothing about.
            $isList = is_array($value) && array_is_list($value);
            if ($isList) {
                $errors = [...$errors, ...$this->openApiItemCountErrors($path, $count, $schema)];
            }

            // A non-empty list has no properties to count, unless `type` pins `object` — see
            // `$structuredValue`.
            $countsProperties = $countsProperties && (!$isList
                || $valueArray === []
                || (in_array('object', (array)($schema['type'] ?? []), true) && !in_array('array', (array)($schema['type'] ?? []), true)));RAW_SHAPE_COUNT
            if ($countsProperties) {
                $errors = [...$errors, ...$this->openApiPropertyCountErrors($path, $count, $schema)];
            }

            if ($isList && ($schema['uniqueItems'] ?? false) === true) {
                $errors = [...$errors, ...$this->openApiUniqueItemsErrors($path, RAW_UNIQUE_ITEMS)];
            }
        }
PHP;
        $sections[array_key_last($sections)] = str_replace('RAW_SHAPE_COUNT', $rawShapeCount, $sections[array_key_last($sections)]);
        // Laravel's first reading takes an empty `[]` item for the `{}` a PHP client sends: as `{}` it is the twin
        // of a `{}` beside it — compared as a list, `[[], {}]` passed `uniqueItems` (5.3.4).
        $sections[array_key_last($sections)] = str_replace(
            search: 'RAW_UNIQUE_ITEMS',
            replace: $options->readsRawJsonShapes
                ? 'self::openApiListsAreArrays() ? $valueArray : array_map(static fn(mixed $item): mixed => $item === [] ? new \stdClass() : $item, $valueArray)'
                : '$valueArray',
            subject: $sections[array_key_last($sections)],
        );

        // A wire schema keeps a required `readOnly` property required, for a response; this walk judges a
        // request, which does not send one.
        $requestSkipsReadOnly = $options->readsWireSchemas
            ? " && ((\$schema['properties'][\$requiredProp] ?? null)['readOnly'] ?? false) !== true"
            : '';
        $requiredSection = <<<'PHP'
        if (is_array($structuredValue) && is_array($schema['required'] ?? null)) {
            foreach ($schema['required'] as $requiredProp) {
                if (is_string($requiredProp) && !array_key_exists($requiredProp, $structuredValue)REQUEST_SKIPS_READ_ONLY) {
                    $errors[] = sprintf(ValidationError::Required->template(), $this->openApiChildPath($path, $requiredProp));
                }
            }
        }
PHP;
        $sections[] = str_replace('REQUEST_SKIPS_READ_ONLY', $requestSkipsReadOnly, $requiredSection);

        $sections[] = <<<'PHP'
        $definedProperties = [];
        $patternMatchedProperties = [];
PHP;

        $trackDefined = "                \$definedProperties[\$propertyName] = true;\n";
        $skipNestedDtoProperty = $this->skipNestedDto(
            options: $options,
            accessor: '$structuredValue[$propertyName]',
            schemaAccessor: '$propertySchema',
            pathExpression: '$this->openApiChildPath($path, $propertyName)',
        );
        $sections[] = <<<PHP
        if (is_array(\$schema['properties'] ?? null) && is_array(\$structuredValue)) {
            foreach (\$schema['properties'] as \$propertyName => \$propertySchema) {
                // A property named by digits arrives as an int key; it is still a name.
                \$propertyName = (string)\$propertyName;
                // A boolean entry declares its name too (`b: true`): skipped before it was counted, `b` was
                // additional to an `additionalProperties` beside it (5.3.4). `false` admits no value.
                if (is_bool(\$propertySchema)) {
{$trackDefined}                    if (\$propertySchema === false && array_key_exists(\$propertyName, \$structuredValue)) {
                        \$errors[] = sprintf('%s is not allowed by the schema', \$this->openApiChildPath(\$path, \$propertyName));
                    }
                    continue;
                }
                if (!is_array(\$propertySchema)) {
                    continue;
                }
{$trackDefined}                if (!array_key_exists(\$propertyName, \$structuredValue)) {
                    continue;
                }
{$skipNestedDtoProperty}                \$memberErrors = \$this->validateOpenApiNode(\$structuredValue[\$propertyName], \$propertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1);
                if (\$memberErrors !== []) {
                    array_push(\$errors, ...\$memberErrors);
                    if (count(\$errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                        return \$errors;
                    }
                }
            }
        }
PHP;

        $trackPatternMatched = "                    \$patternMatchedProperties[\$propertyName] = true;\n";
        $sections[] = <<<PHP
        if (is_array(\$schema['patternProperties'] ?? null) && is_array(\$structuredValue)) {
            foreach (\$schema['patternProperties'] as \$pattern => \$propertySchema) {
                // A boolean schema: `true` takes every value — the key is still one the pattern matched, which
                // `additionalProperties` leaves alone — and `false` none (5.3.4).
                if (is_bool(\$propertySchema)) {
                    \$propertySchema = \$propertySchema ? [] : ['not' => []];
                }
                if (!is_array(\$propertySchema)) {
                    continue;
                }
                // A pattern that reads as an integer ("1") is an int key: read as the string it is.
                \$pattern = (string)\$pattern;
                \$regex = \$this->delimitOpenApiPattern(\$pattern);
                // A pattern PCRE cannot compile matches no key. Asked once, under a handler that takes
                // the warning: `@` on every match did not stop an application handler that raises each
                // warning regardless, and every request carrying such an object was a 500.
                set_error_handler(static fn(): bool => true);
                try {
                    \$compiles = preg_match(\$regex, '') !== false;
                } finally {
                    restore_error_handler();
                }
                if (!\$compiles) {
                    continue;
                }
                foreach (\$structuredValue as \$propertyName => \$propertyValue) {
                    \$propertyName = (string)\$propertyName;
                    \$matched = preg_match(\$regex, \$propertyName);
                    // A key the engine ran out of resources on is undecided, not unmatched: its value
                    // skipped the very schema the pattern guards. Thrown, so no further key burns too.
                    if (\$matched === false && preg_last_error() !== PREG_INTERNAL_ERROR && preg_last_error() !== PREG_BAD_UTF8_ERROR) {
                        throw new \\OverflowException(sprintf('%s key "%s" could not be checked: the regex engine gave up on pattern %s', \$path, \$propertyName, \$pattern));
                    }
                    if (\$matched !== 1) {
                        continue;
                    }
{$trackPatternMatched}                    \$memberErrors = \$this->validateOpenApiNode(\$propertyValue, \$propertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1);
                    if (\$memberErrors !== []) {
                        array_push(\$errors, ...\$memberErrors);
                        if (count(\$errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                            return \$errors;
                        }
                    }
                }
            }
        }
PHP;

        $sections[] = <<<'PHP'
        if (is_array($schema['propertyNames'] ?? null) && is_array($structuredValue)) {
            foreach (array_keys($structuredValue) as $propertyName) {
                $propertyName = (string)$propertyName;
                // The key in quotes, a quote or a backslash in it escaped as a member name is.
                $keySubject = sprintf('%s key "%s"', $path, str_replace(['\\', '"'], ['\\\\', '\"'], $propertyName));
                $memberErrors = $this->validateOpenApiNode($propertyName, $schema['propertyNames'], $keySubject, $depth + 1);
                if ($memberErrors !== []) {
                    array_push($errors, ...$memberErrors);
                    if (count($errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                        return $errors;
                    }
                }
            }
        }
PHP;

        $sections[] = <<<'PHP'
        if (is_array($schema['dependentRequired'] ?? null) && is_array($structuredValue)) {
            foreach ($schema['dependentRequired'] as $propertyName => $deps) {
                $propertyName = (string)$propertyName;
                if (!is_array($deps) || !array_key_exists($propertyName, $structuredValue)) {
                    continue;
                }
                foreach ($deps as $depProperty) {
                    if (is_string($depProperty) && !array_key_exists($depProperty, $structuredValue)) {
                        $errors[] = sprintf(ValidationError::DependentRequired->template(), $this->openApiChildPath($path, $depProperty), $propertyName);
                    }
                }
            }
        }
PHP;

        $sections[] = <<<'PHP'
        if (is_array($schema['dependentSchemas'] ?? null) && is_array($structuredValue)) {
            foreach ($schema['dependentSchemas'] as $propertyName => $depSchema) {
                $propertyName = (string)$propertyName;
                if (!is_array($depSchema) || !array_key_exists($propertyName, $structuredValue)) {
                    continue;
                }
                array_push($errors, ...$this->validateOpenApiNode($value, $depSchema, $path, $depth + 1));
            }
        }
PHP;

        // Laravel builds from the validator's data, where `{}` and `[]` are both `[]`: the empty value that
        // the `not` refuses as one is let through as the other. `{"b": {}, "x1": []}` beside `b: {not: {type:
        // array}}` and `^x: {type: array}` matched no reading of the two, and the class built was the other
        // branch's (5.3.4).
        $emptyEitherWay = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)
            ? <<<'PHP'

            && !(
                $value === []
                && !(property_exists(self::class, 'openApiJsonShapesKnown') && self::$openApiJsonShapesKnown)
                && !self::openApiListsAreArrays()
                && !$this->matchesOpenApiNode(new \stdClass(), $schema['not'], $path, $depth + 1)
            )
PHP
            : '';
        $sections[] = <<<PHP
        // `not: true` is `false`: the never schema spelled as a keyword, as a property beside `allOf: [false]` writes it (5.3.4).
        if ((\$schema['not'] ?? null) === true) {
            \$errors[] = \$this->openApiNotError(\$path, []);
        } elseif (
            is_array(\$schema['not'] ?? null)
            && \$this->matchesOpenApiNode(\$value, \$schema['not'], \$path, \$depth + 1){$emptyEitherWay}
        ) {
            \$errors[] = \$this->openApiNotError(\$path, \$schema['not']);
        }
PHP;

        $sections[] = <<<'PHP'
        // A boolean is a whole schema in all three: `if: false` applies `else` to every value, `then: false` refuses
        // what matched — dropped, `not: {if: false, else: {type: string}}` refused every object (5.3.4).
        if (is_array($schema['if'] ?? null) || is_bool($schema['if'] ?? null)) {
            $outcome = (is_bool($schema['if']) ? $schema['if'] : $this->matchesOpenApiNode($value, $schema['if'], $path, $depth + 1))
                ? ($schema['then'] ?? null)
                : ($schema['else'] ?? null);
            if (is_bool($outcome)) {
                $outcome = $outcome ? [] : ['not' => []];
            }
            if (is_array($outcome)) {
                $errors = [...$errors, ...$this->validateOpenApiNode($value, $outcome, $path, $depth + 1)];
            }
        }
PHP;

        return $sections;
    }

    /**
     * The array keywords: `prefixItems`, `items`, `contains`.
     *
     * @return list<string>
     */
    private function arrayKeywordSections(InterpreterWalkOptions $options): array
    {
        $sections = [];
        $listDeclarations = ['        $listValue = is_array($value) && array_is_list($value);'];
        $listDeclarations[] = '        $evaluatedItemIndices = [];';
        $listDeclarations[] = '        $prefixCount = 0;';
        $sections[] = implode("\n", $listDeclarations);

        $prefixOffsetAssignment = "            \$prefixCount = count(\$schema['prefixItems']);\n";
        $trackPrefixIndex = "                \$evaluatedItemIndices[\$index] = true;\n";
        $skipNestedDtoPrefixItem = $this->skipNestedDto(
            options: $options,
            accessor: '$value[$index]',
            schemaAccessor: '$itemSchema',
            pathExpression: "\$path . '[' . \$index . ']'",
        );
        $sections[] = <<<PHP
        if (\$listValue && is_array(\$schema['prefixItems'] ?? null)) {
{$prefixOffsetAssignment}            foreach (\$schema['prefixItems'] as \$index => \$itemSchema) {
                if (!is_array(\$itemSchema) || !array_key_exists(\$index, \$value)) {
                    continue;
                }
{$trackPrefixIndex}{$skipNestedDtoPrefixItem}                \$memberErrors = \$this->validateOpenApiNode(\$value[\$index], \$itemSchema, \$path . '[' . \$index . ']', \$depth + 1);
                if (\$memberErrors !== []) {
                    array_push(\$errors, ...\$memberErrors);
                    if (count(\$errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                        return \$errors;
                    }
                }
            }
        }
PHP;

        $skipPrefixItems = "                if (\$index < \$prefixCount) {\n                    continue;\n                }\n";
        $trackItemIndex = "                \$evaluatedItemIndices[\$index] = true;\n";
        $skipNestedDtoItem = $this->skipNestedDto(
            options: $options,
            accessor: '$itemValue',
            schemaAccessor: "\$schema['items']",
            pathExpression: "\$path . '[' . \$index . ']'",
        );
        // `items: false` is the BOOLEAN spelling, and it is what closes a tuple: `prefixItems`
        // names the members, `items: false` says there are no others. Only the schema spelling was
        // read here, so a closed tuple accepted any tail — and the constants did not even carry the
        // keyword until the filter learned to keep a boolean. Two modes went with it: yii3 emits
        // this same interpreter. Measured against runtime, which refused the identical payload.
        $sections[] = <<<PHP
        if (\$listValue && (\$schema['items'] ?? null) === false) {
            foreach (array_keys(\$value) as \$index) {
{$skipPrefixItems}                \$errors[] = sprintf('%s[%s] is not allowed by the schema', \$path, \$index);
                if (count(\$errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                    return \$errors;
                }
            }
        }
PHP;
        $sections[] = <<<PHP
        if (\$listValue && is_array(\$schema['items'] ?? null)) {
            foreach (\$value as \$index => \$itemValue) {
{$skipPrefixItems}{$trackItemIndex}{$skipNestedDtoItem}                \$memberErrors = \$this->validateOpenApiNode(\$itemValue, \$schema['items'], \$path . '[' . \$index . ']', \$depth + 1);
                if (\$memberErrors !== []) {
                    array_push(\$errors, ...\$memberErrors);
                    if (count(\$errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                        return \$errors;
                    }
                }
            }
        }
PHP;

        $trackContainsIndex = "                    \$evaluatedItemIndices[\$index] = true;\n";
        // `contains` defaults to "at least one match" — the runtime validator's reading of the bounds
        // (`DtoSchemaKeywords::containsCountErrors()`).
        $sections[] = <<<PHP
        if (\$listValue && is_array(\$schema['contains'] ?? null)) {
            \$matchCount = 0;
            foreach (\$value as \$index => \$itemValue) {
                if (\$this->matchesOpenApiNode(\$itemValue, \$schema['contains'], \$path . '[' . \$index . ']', \$depth + 1)) {
                    \$matchCount++;
{$trackContainsIndex}                }
            }

            \$errors = [...\$errors, ...\$this->openApiContainsCountErrors(\$path, \$matchCount, \$schema)];
        }
PHP;

        return $sections;
    }

    /**
     * `allOf`, `anyOf` and a `discriminator` standing without `oneOf`.
     *
     * @return list<string>
     */
    private function applicatorSections(InterpreterWalkOptions $options): array
    {
        $sections = [];
        $discriminatorCheck = $this->discriminatorCheck();
        // Every branch must pass, so there is no matching to do and no branch to skip on type:
        // each one is validated and its errors are all kept, exactly as the runtime validator
        // does it. Only a NESTED allOf gets here — see the filter — because a property-level one
        // is already covered by attributes or by the class it became.
        $sections[] = <<<'PHP'
        if (is_array($schema['allOf'] ?? null)) {
            foreach ($schema['allOf'] as $branch) {
                // A boolean member: `true` takes every value, `false` none (5.3.4).
                if (is_bool($branch)) {
                    $branch = $branch ? [] : ['not' => []];
                }
                if (!is_array($branch)) {
                    continue;
                }

                array_push($errors, ...$this->validateOpenApiNode($value, $branch, $path, $depth + 1));
            }
        }
PHP;

        // Property-level anyOf becomes #[Assert\AtLeastOneOf]; only a nested one reaches the
        // constant, and then it is on the callback to check it — same shape as oneOf, except
        // one matching branch is enough.
        $anyOfTypeGate = <<<'PHP'
                if (
                    array_key_exists('type', $branch)
                    && !($normalizedValue === null && ($branch['nullable'] ?? false) === true)
                    && !$this->matchesOpenApiCallbackType($normalizedValue, $branch['type'])
                ) {
                    continue;
                }

PHP;
        $anyOfTypeGate .= <<<'PHP'
                if (is_array($normalizedValue) && array_is_list($normalizedValue) && $this->openApiListBelongsToArrayBranch($normalizedValue, $schema['anyOf'], $branch)) {
                    continue;
                }

PHP;
        // A branch naming a generated class (Symfony mode only) is "is that class": the class checked
        // itself. Without this arm the branch had no keyword to fail and matched every value, so it
        // took the scalar branches beside it along. A raw object nothing turned into an object
        // class cannot be told from it and is not judged — the runtime validator's rule. No array
        // is an enum case, and a non-empty list is no object: `[""]` matched `anyOf: [$ref
        // EnumClass, {type: array, items: {minLength: 1}}]` through the class branch.
        // Symfony: a class held beside `array` (`array|Pet`) carries its schema written out
        // (`x-php-raw-object`): the serializer falls back to the array when it cannot build the class,
        // and such a raw object is judged against that schema instead of passed.
        $anyOfClassBranch = <<<'PHP'
                if (is_string($branchClass = $branch['x-php-instanceof'] ?? null) && $branchClass !== '') {
                    $branchFqcn = self::openApiClassName($branchClass);
                    $rawObject = (is_array($value) && ($value === [] || !array_is_list($value))) || $value instanceof \stdClass;
                    $nullBranch = $value === null && ($branch['nullable'] ?? false) === true;
                    if ((is_object($value) && $value instanceof $branchFqcn) || $nullBranch) {
                        $anyOfMatched = true;
                        break;
                    }
                    if ($rawObject && !enum_exists($branchFqcn)) {
                        if (!is_array($branch['x-php-raw-object'] ?? null)) {
                            $anyOfMatched = true;
                            break;
                        }
                        $errorsForBranch = $this->validateOpenApiNode($value, self::openApiRawObjectSchema($branch), $path, $depth + 1);
                        if ($errorsForBranch === []) {
                            $anyOfMatched = true;
                            break;
                        }
                        array_push($anyOfErrors, ...$errorsForBranch);
                    }
                    continue;
                }

PHP;
        $anyOfCheckedByClass = <<<'PHP'
                if (($branch['x-php-checked-by-class'] ?? false) === true) {
                    if ($this->openApiValueFitsCheckedByClassBranch($value, $branch, $path, $depth)) {
                        $anyOfMatched = true;
                        break;
                    }
                    continue;
                }


PHP;
        $sections[] = <<<PHP
        if (is_array(\$schema['anyOf'] ?? null)) {
            \$anyOfMatched = false;
            \$anyOfErrors = [];
            foreach (\$schema['anyOf'] as \$branch) {
                // A boolean branch: `true` takes every value, `false` none (5.3.4).
                if (is_bool(\$branch)) {
                    \$branch = \$branch ? [] : ['not' => []];
                }
                if (!is_array(\$branch)) {
                    continue;
                }

{$anyOfCheckedByClass}{$anyOfClassBranch}{$anyOfTypeGate}                \$errorsForBranch = \$this->validateOpenApiNode(\$value, \$branch, \$path, \$depth + 1);
                if (\$errorsForBranch === []) {
                    \$anyOfMatched = true;
                    break;
                }

                array_push(\$anyOfErrors, ...\$errorsForBranch);
            }

            if (!\$anyOfMatched) {
                \$errors = \$anyOfErrors === []
                    ? [...\$errors, \$this->openApiUnionMismatchError(\$path, 'anyOf', \$schema['anyOf'], {$options->mismatchValue})]
                    : [...\$errors, ...array_values(array_unique(\$anyOfErrors))];
            }
        }
PHP;

        $standaloneDiscriminatorCheck = (string)preg_replace('/^    /m', '', $discriminatorCheck);
        // No `oneOf` here, so no branch is known to have matched: the decoded check judges the member itself.
        $standaloneMatchedBranchInit = "\n            \$matchedBranchIndex = null;";
        $sections[] = <<<PHP
        if (!is_array(\$schema['oneOf'] ?? null) && !is_array(\$schema['allOf'] ?? null)) {{$standaloneMatchedBranchInit}
{$standaloneDiscriminatorCheck}
        }
PHP;

        return $sections;
    }

    /**
     * `unevaluatedItems` and `unevaluatedProperties`, then the end of `validateOpenApiNodeUnchecked()`
     * and `matchesOpenApiNode()` after it.
     *
     * @return list<string>
     */
    private function unevaluatedSections(InterpreterWalkOptions $options): array
    {
        $sections = [];
        // TWO spellings, and only the first was emitted until 2.15.14. `unevaluatedItems: false`
        // forbids an item the other keywords did not reach; `unevaluatedItems: {schema}` requires
        // such an item to MATCH that schema, which is the form a document uses to type the tail
        // after `prefixItems`. The runtime validator has always read both; here the schema form was
        // carried in the constants and read by nothing, so every item past the prefix was accepted
        // whatever it held — measured against runtime, which refused the same payload.
        $sections[] = sprintf(
            <<<'PHP'
        if ($listValue && array_key_exists('unevaluatedItems', $schema)) {
            $unevaluatedItemsSchema = $schema['unevaluatedItems'];
%s            foreach ($value as $index => $itemValue) {
                if (array_key_exists($index, $evaluatedItemIndices)) {
                    continue;
                }

                if ($unevaluatedItemsSchema === false) {
                    $errors[] = sprintf(ValidationError::UnevaluatedItem->template(), $path, $index);
                    if (count($errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                        return $errors;
                    }

                    continue;
                }

                if (!is_array($unevaluatedItemsSchema)) {
                    continue;
                }

%s                $memberErrors = $this->validateOpenApiNode($itemValue, $unevaluatedItemsSchema, $path . '[' . $index . ']', $depth + 1);
                if ($memberErrors !== []) {
                    array_push($errors, ...$memberErrors);
                    if (count($errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                        return $errors;
                    }
                }
            }
        }
PHP,
            "            \$evaluatedItemIndices += \$this->collectOpenApiApplicatorItems(\$value, \$schema, \$path, \$depth);\n",
            $this->skipNestedDto(
                options: $options,
                accessor: '$itemValue',
                schemaAccessor: '$unevaluatedItemsSchema',
                pathExpression: "\$path . '[' . \$index . ']'",
            ),
        );

        $sections[] = <<<'PHP'
        if (is_array($structuredValue)) {
            $extraPropertySchema = $schema['additionalProperties'] ?? null;
            $unevaluatedProperties = $schema['unevaluatedProperties'] ?? null;
            $evaluatedProperties = $definedProperties + $patternMatchedProperties;
            // `additionalProperties` reads its siblings alone: a name an applicator evaluates (`dependentSchemas`,
            // `allOf`) is still additional to it (5.3.4).
            $adjacentProperties = $evaluatedProperties;
PHP;
        // Only where this node reads `unevaluatedProperties`: `additionalProperties` never sees
        // what an applicator evaluates, and the walker shared by every DTO of a namespace meets
        // nodes with and without the keyword.
        $sections[] = <<<'PHP'
            if ($unevaluatedProperties !== null) {
                $evaluatedProperties += $this->collectOpenApiApplicatorProperties($value, $structuredValue, $schema, $path, $depth);
            }
PHP;

        $skipNestedDtoExtra = $this->skipNestedDto(
            options: $options,
            accessor: '$propertyValue',
            schemaAccessor: '$extraPropertySchema',
            pathExpression: '$this->openApiChildPath($path, $propertyName)',
            indent: '                    ',
            extraBeforeContinue: "                        \$evaluatedProperties[\$propertyName] = true;\n",
        );
        $sections[] = <<<PHP
            if (\$extraPropertySchema === false || is_array(\$extraPropertySchema)) {
                foreach (\$structuredValue as \$propertyName => \$propertyValue) {
                    if (array_key_exists(\$propertyName, \$adjacentProperties)) {
                        continue;
                    }
                    \$propertyName = (string)\$propertyName;
                    if (\$extraPropertySchema === false) {
                        \$errors[] = sprintf(ValidationError::AdditionalProperty->template(), \$path, \$propertyName);
                        if (count(\$errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                            return \$errors;
                        }
                        continue;
                    }
{$skipNestedDtoExtra}                    \$memberErrors = \$this->validateOpenApiNode(\$propertyValue, \$extraPropertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1);
                    if (\$memberErrors !== []) {
                        array_push(\$errors, ...\$memberErrors);
                        if (count(\$errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                            return \$errors;
                        }
                    }
                    \$evaluatedProperties[\$propertyName] = true;
                }
            }
PHP;

        // The SCHEMA form as well: `unevaluatedProperties: {…}` requires each leftover value to
        // match. Only `false` was read, so the schema form accepted anything.
        $sections[] = sprintf(
            <<<'PHP'
            if ($unevaluatedProperties === false) {
                foreach ($structuredValue as $propertyName => $_propertyValue) {
                    if (array_key_exists($propertyName, $evaluatedProperties)) {
                        continue;
                    }
                    $propertyName = (string)$propertyName;
                    if ($extraPropertySchema !== false) {
                        $errors[] = sprintf(ValidationError::UnevaluatedProperty->template(), $path, $propertyName);
                        if (count($errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                            return $errors;
                        }
                    }
                }
            } elseif (is_array($unevaluatedProperties)) {
                foreach ($structuredValue as $propertyName => $propertyValue) {
                    if (array_key_exists($propertyName, $evaluatedProperties)) {
                        continue;
                    }
                    $propertyName = (string)$propertyName;
%s                    $memberErrors = $this->validateOpenApiNode($propertyValue, $unevaluatedProperties, $this->openApiChildPath($path, $propertyName), $depth + 1);
                    if ($memberErrors !== []) {
                        array_push($errors, ...$memberErrors);
                        if (count($errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {
                            return $errors;
                        }
                    }
                }
            }
PHP,
            $this->skipNestedDto(
                options: $options,
                accessor: '$propertyValue',
                schemaAccessor: '$unevaluatedProperties',
                pathExpression: '$this->openApiChildPath($path, $propertyName)',
                indent: '                    ',
            ),
        );

        // Appended to the PREVIOUS section rather than pushed as its own: the sections are joined
        // with a blank line between them, and a section that is nothing but a closing brace put
        // that blank line INSIDE the block it closes — `Blank line found at end of control
        // structure`, in every mode that carries this interpreter. Measured with PSR-12 over the
        // emitted corpus, which is the only thing that reads this code's style.
        $sections[array_key_last($sections)] .= "\n        }";

        $sections[] = <<<'PHP'
        return $errors;
    }
PHP;

        $sections[] = <<<'PHP'

    /**
     * Whether a subschema matches; its errors are thrown away. The path is not: an unfinished check —
     * the depth limit, a pattern the engine gave up on — is thrown out of here with it, and is the
     * refusal the caller ends up reporting, so it has to name the value it could not finish.
     *
     * @param array<string, mixed> $schema
     */
    private function matchesOpenApiNode(mixed $value, array $schema, string $path, int $depth): bool
    {
        return $this->validateOpenApiNode($value, $schema, $path, $depth) === [];
    }
PHP;

        return $sections;
    }

    /**
     * The guard at each of the four places a nested value is walked into, emitted only when such a
     * value can be a DTO at all.
     */
    private function skipNestedDto(
        InterpreterWalkOptions $options,
        string $accessor,
        string $schemaAccessor,
        string $pathExpression,
        string $indent = '                ',
        string $extraBeforeContinue = '',
    ): string {
        if (!$options->needsGeneratedDtoSkip) {
            return '';
        }
        $notAround = $options->judgesAroundNestedDtos
            ? sprintf(
                " && !(is_array(%s) && array_key_exists('%s', %s))",
                $schemaAccessor,
                InterpreterConstraintFilter::AROUND_NESTED_DTO_MARKER,
                $schemaAccessor,
            )
            : '';
        $applicators = $options->needsNestedDtoApplicators
            ? sprintf(
                "%1\$s    array_push(\$errors, ...\$this->validateOpenApiApplicatorsAroundDto(%2\$s, %3\$s, %4\$s, \$depth + 1));\n"
                    . "%1\$s    if (count(\$errors) >= self::OPENAPI_MAX_VALIDATION_ERRORS) {\n%1\$s        return \$errors;\n%1\$s    }\n",
                $indent,
                $accessor,
                $schemaAccessor,
                $pathExpression,
            )
            : '';

        return sprintf(
            "%sif (\$this->isGeneratedOpenApiDtoObject(%s)%s) {\n%s%s%s    continue;\n%s}\n",
            $indent,
            $accessor,
            $notAround,
            $applicators,
            $extraBeforeContinue,
            $indent,
            $indent,
        );
    }

    /**
     * Sections are separated by exactly one blank line: some carry their own leading newline (whole
     * methods), so joining alone would double it up.
     *
     * @param list<string> $sections
     */
    private function joinedSections(InterpreterWalkOptions $options, array $sections): string
    {
        $body = implode("\n\n", $sections);
        if (!$options->rendersWireTrait) {
            $body = self::withoutEmptyArrayListGuard($body);
        }

        return preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;
    }

    /**
     * The walk without its reading of `OPENAPI_EMPTY_ARRAY_IS_A_LIST`, which only the wire validator declares:
     * every other trait reads `[]` as it always did, and its bytes stay as they were.
     */
    private static function withoutEmptyArrayListGuard(string $body): string
    {
        $guard = "(defined(self::class . '::OPENAPI_EMPTY_ARRAY_IS_A_LIST') && self::OPENAPI_EMPTY_ARRAY_IS_A_LIST)";

        return str_replace(
            search: [
                "\n                    || " . $guard . ')',
                "\n                        && !" . $guard . ');',
                '(($value === [] && !' . $guard . ') || !(property_exists',
            ],
            replace: [
                ')',
                ');',
                '($value === [] || !(property_exists',
            ],
            subject: $body,
        );
    }
}
