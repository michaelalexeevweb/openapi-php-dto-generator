<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistryReads;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;

/**
 * Laravel validation for a schema beyond the rule list of a property: what the rules leave to the
 * interpreter (the constraints no rule expresses, the keywords a rule already covers pruned), the
 * recursive folds, and the imports the rules need. The rule list itself, with the nested and item
 * rules, is `LaravelPropertyRules`, which this class asks and which never asks back.
 *
 * Laravel mode and laravel-data mode validate through the same Laravel validator, so both emit these
 * rules. They lived in the laravel mode, and laravel-data called into that mode for them; now both
 * modes call this class and neither calls the other.
 *
 * Made per run with the run's config, state and services (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class LaravelValidationRules
{
    /** @var array<string, array<string, true>> */
    private array $laravelReachableCache = [];

    /** @var array<string, bool> see `laravelWritesListRule()` */
    private array $laravelListRuleWriters = [];

    /**
     * The helpers every Laravel-mode class may call whatever its schema says: the blank-string rule every
     * rule list is wrapped in, the raw-body object restorer and empty-list check, the error key of an
     * object-level message, the empty-object writer led by a wire schema. Both modes write them into their wire-format trait (`trait.laravel.shared-helpers`),
     * so a namespace whose classes need no interpreter does not compile one.
     */
    public const array LARAVEL_SHARED_TRAIT_HELPERS = [
        'withOpenApiBlankStrings', 'withOpenApiRawJsonObjects', 'openApiJudgedData', 'assertOpenApiRawEmptyLists', 'openApiObjectErrorKey',
        'openApiEmptyObjectsBySchema',
    ];

    /**
     * Schemas that refer to themselves, folded once and keyed by class name, filled while the constraint
     * map of the class being rendered is built.
     *
     * A recursive schema has no finite inline form, and the two other modes never needed one: Symfony
     * cascades through `#[Assert\Valid]` into each nested DTO's own constraints, and runtime mode walks
     * the schema it holds in memory. Laravel mode has one flat rule map and one emitted literal, so
     * without this the walk stopped at the first turn of the cycle — measured: a child violating
     * `minimum` was accepted while the same violation at the root was reported.
     *
     * @var array<string, mixed>
     */
    private array $laravelRecursiveFolds = [];

    /**
     * `laravelUnconsumedKeywords()` of each subschema below the one `laravelPruneRuleCoveredKeywords()` prunes,
     * by path and hop; null outside it. The pruning asks it of a subschema, then prunes that subschema, which
     * asks it of the subschemas below once more: N objects nested inline were walked N^2 times (5.4.0).
     *
     * @var array<string, array<int, string>>|null
     */
    private ?array $laravelUnconsumedMemo = null;

    /**
     * The folds being computed right now, by key: their entry in `$laravelRecursiveFolds` is the placeholder
     * `[]`, which says nothing yet of whether the fold checks anything.
     *
     * @var array<string, true>
     */
    private array $laravelFoldsInProgress = [];

    /** Whether the interpreter constraints of a class are being collected, folds included (5.3.5). */
    private bool $collectingInterpreterConstraints = false;

    /**
     * Each shared fold as first computed in the run, with every fold its computation recorded beside it
     * (`closure`). A shared fold cannot depend on the path that reaches it — that is what lets it be shared —
     * so it is the same for every class that renders it; computed again for each of them, a chain of N inline
     * objects folded its whole tail under every class, N^3 work (5.4.0). Only a computation that met no fold
     * recorded before it began is kept: of such a fold the closure is not known.
     *
     * @var array<string, array{fold: array<string, mixed>, closure: array<string, mixed>}>
     */
    private array $laravelSharedFoldMemo = [];

    /**
     * The shared folds being computed, innermost last: where each began (`start`, a fold ordinal), the folds
     * it recorded or met (`closure`), and those it met that were recorded before it began and are not kept
     * (`external`).
     *
     * @var list<array{start: int, closure: array<string, true>, external: array<string, true>}>
     */
    private array $laravelFoldFrames = [];

    /** @var array<string, int> the order each fold was recorded in, see `laravelFoldFrames` */
    private array $laravelFoldOrdinals = [];

    private int $laravelNextFoldOrdinal = 0;

    /** How many folds were recorded or met so far in the run: a computation that changed it depends on them. */
    private int $laravelFoldRequests = 0;

    /**
     * `laravelObjectLevelConstraints()` by class, as first extracted where it met no fold (5.4.0): a fold
     * written out under every class above it extracted each class of a chain of N inline objects N times.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $laravelObjectLevelMemo = [];

    /** Inside `laravelReachableClasses()`, whose folds are thrown away: nothing is kept or tracked. */
    private int $laravelFoldTrackingSuspended = 0;

    /**
     * Keywords JSON Schema applies to an array instance and to nothing else.
     *
     * @var array<int, string>
     */
    private const array LARAVEL_ARRAY_ONLY_KEYWORDS = [
        'items',
        'prefixItems',
        'contains',
        'minContains',
        'maxContains',
        'minItems',
        'maxItems',
        'uniqueItems',
        'unevaluatedItems',
    ];

    /**
     * Keywords JSON Schema applies to an object instance and to nothing else.
     *
     * @var array<int, string>
     */
    private const array LARAVEL_OBJECT_ONLY_KEYWORDS = [
        'properties',
        'patternProperties',
        'additionalProperties',
        'unevaluatedProperties',
        'propertyNames',
        'required',
        'dependentRequired',
        'dependentSchemas',
        'minProperties',
        'maxProperties',
        'discriminator',
    ];

    /**
     * Keywords that assert nothing — documentation, defaults and access flags. They are neither emitted
     * as rules nor handed to the interpreter, so they must not make a schema "unenforced".
     *
     * @var array<int, string>
     */
    private const array LARAVEL_ANNOTATION_KEYWORDS = [
        'description',
        'title',
        'example',
        'examples',
        'default',
        'deprecated',
        'readOnly',
        'writeOnly',
        'nullable',
        'discriminator',
        'x-parameter-in',
        'x-parameter-style',
        'x-parameter-explode',
        'x-parameter-allow-reserved',
        'x-parameter-allow-empty-value',
        'x-format-pattern',
    ];

    /**
     * The object-wide keywords this mode carries. `properties` and `required` are excluded: the rule
     * map owns them, and repeating them here would report every violation twice.
     */
    private const array LARAVEL_OBJECT_LEVEL_KEYWORDS = [
        'minProperties',
        'maxProperties',
        'dependentRequired',
        'dependentSchemas',
        'propertyNames',
        'patternProperties',
        'not',
        'if',
        'then',
        'else',
    ];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly SchemaRegistryView $view,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistryReads $references,
        private readonly InheritanceModel $inheritance,
        private readonly UnionModel $unions,
        private readonly NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
        private readonly TypeResolver $types,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly InterpreterConstraintFilter $constraintFilter,
        private readonly DtoParts $parts,
        private readonly LaravelPropertyRules $propertyRules,
        private readonly InlineBranchFolds $branchFolds,
    ) {
        // A property's constraints are extracted before its class renders: a class that reaches itself is
        // pointed at there as well, its fold recorded once the class renders (`laravelInterpreterConstraintsOf()`).
        if (in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)) {
            $this->nested->standRecursionMarker(
                fn(string $ref, array $schema): ?array => $this->laravelRecursionMarked(ref: $ref, schema: $schema, recordsFold: $this->collectingInterpreterConstraints),
            );
        }
    }

    /**
     * @param SchemaProperty $property
     * @return array<int, string>
     */
    public function laravelImportsForProperty(array $property, string $namespace, string $className): array
    {
        $imports = [];

        // By the type, not by the getter: the hydrator writes `new DateTimeImmutable(…)` for a
        // `date | date-time` union too, which has no temporal getter of its own, and the import used
        // to arrive with the interpreter's whatever the class needed.
        if (
            $this->parts->temporalGetterBody($property) !== null
            || $this->parts->temporalArrayGetterBody($property) !== null
            || str_contains($property['type'], 'DateTimeImmutable')
        ) {
            $imports[] = 'DateTimeImmutable';
        }
        if ($this->propertyRules->laravelIsUploadedFileProperty($property)) {
            // Laravel's own UploadedFile extends this one, so the Symfony class is the right hint.
            $imports[] = 'Symfony\Component\HttpFoundation\File\UploadedFile';
        }
        // Not imported when the document owns a `Rule` here: the rule names the facade in full, and the
        // emitted file's import pass gives it an alias instead of the short name the class declares.
        if ($this->laravelRulesNeedRuleFacade($property) && !$this->emission->namespaceDeclaresClass('Rule', $namespace)) {
            $imports[] = 'Illuminate\Validation\Rule';
        }
        if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL && $this->laravelInlineDiscriminator($property) !== null) {
            $this->emission->importLibraryClass(fqcn: 'InvalidArgumentException', namespace: $namespace, useStatements: $imports);
        }

        // The members a union component is built as are named by the hydration, not by the type — as a
        // list item or map value too, in laravel mode.
        $builtMembers = [];
        if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL) {
            foreach ($this->emission->generatedClassesNamedByType($property['type']) as $namedClass) {
                $builtMembers = [...$builtMembers, ...$this->unions->laravelUnionComponentMembers($namedClass)];
                // A discriminated union beside a scalar (`string|Scarlet`) is built by the member its tag
                // names, spelled short: imported only for a property typed by the union alone, a union of
                // another namespace built `Azure` the holder's namespace has no class of.
                $builtMembers = [...$builtMembers, ...array_values($this->view->discriminatorSchemas()[$namedClass]['mapping'] ?? [])];
            }
        }
        foreach ([...$this->emission->generatedClassesNamedByType($property['type']), ...$this->unions->laravelUndiscriminatedUnionClasses($property), ...$builtMembers] as $nested) {
            $this->emission->appendImportForClass($imports, $nested, $namespace, $className);
        }

        foreach ([$this->propertyRules->laravelEnumClass($property), $this->unions->laravelDtoClass($property), $this->unions->laravelDtoItemClass($property)] as $referenced) {
            if ($referenced !== null) {
                $this->emission->appendImportForClass($imports, $referenced, $namespace, $className);
            }

            // The hydrator throws where such a union would have to be built — but only laravel mode has
            // a hydrator of ours. laravel-data shares this import collector and hydrates through spatie,
            // so importing there would leave a `use` nothing uses.
            // {@see laravelUnhydratableUnionThrow()}
            if (
                $referenced !== null
                && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL
                && $this->unions->isUnhydratableUnionClass($referenced)
                // A property, item or value typed as such a component is built as its matching member
                // instead, when every member is a `$ref` class or a union of them.
                && $this->unions->laravelUnionComponentMembers($referenced) === []
            ) {
                $this->emission->importLibraryClass(fqcn: 'RuntimeException', namespace: $namespace, useStatements: $imports);
            }

            // A discriminated union resolves to one of its members, so those are referenced too.
            if ($referenced === null || !array_key_exists($referenced, $this->view->discriminatorSchemas())) {
                continue;
            }

            $this->emission->importLibraryClass(fqcn: 'InvalidArgumentException', namespace: $namespace, useStatements: $imports);
            foreach ($this->view->discriminatorSchemas()[$referenced]['mapping'] as $targetClass) {
                $this->emission->appendImportForClass($imports, $targetClass, $namespace, $className);
            }
        }

        return $imports;
    }

    /**
     * @param SchemaProperty $property
     */
    private function laravelRulesNeedRuleFacade(array $property): bool
    {
        // The NESTED expansion counts too: `discriminator.type => Rule::enum(...)` is emitted from the
        // nested schema, so a class whose own rules need no facade still references it. Missing that
        // import is a fatal on the first `rules()` call — found by running the demo controller, not by a
        // unit test.
        $ruleSets = [
            // `Rule::` never comes from a pattern, so which half owns it does not matter here.
            $this->propertyRules->laravelRulesForProperty($property, false),
            ...array_values($this->propertyRules->laravelItemRulesForProperty($property)),
            // A nested class that writes its own rules imports its own facade.
            ...($this->propertyRules->laravelComposedChild($property) === null ? array_values($this->propertyRules->laravelNestedRules($property)) : []),
        ];

        foreach ($ruleSets as $ruleSet) {
            foreach ($ruleSet as $rule) {
                if (str_starts_with($rule, '\Illuminate\Validation\Rule::')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The query, path, header and cookie parameters to read as the document serializes them before the
     * rules run, one entry per property: its wire name, whether it is a list, the delimiter its `style` joins the items
     * with (null for `form` exploded, where a lone value is a list of one), and what a string item or
     * value stands for.
     *
     * Everything there arrives as a string. Laravel's `boolean` rule refuses `"true"`, which is how
     * OpenAPI writes a boolean in a query; its `list` rule refuses `?ids=1,2`, which is how
     * `explode: false` writes a list; and nothing turned `?levels[]=2` into the int an `array<int>` or an
     * int-backed enum promises. Symfony mode reads them this way since 2.15.76. A header or a cookie is a
     * string just the same: `X-Flag: true` was refused by the `boolean` rule and `X-Ids: 1,2` by `list`.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, array{wireName: string, list: bool, delimiter: ?string, kind: string}>
     */
    public function laravelParameterReads(array $properties): array
    {
        $reads = [];
        foreach ($properties as $property) {
            $location = match (true) {
                ($property['inQuery'] ?? false) === true => 'query',
                ($property['inPath'] ?? false) === true => 'path',
                ($property['inHeader'] ?? false) === true => 'header',
                ($property['inCookie'] ?? false) === true => 'cookie',
                default => null,
            };
            if ($location === null) {
                continue;
            }

            $type = ltrim($property['type'], '?');
            // `?tint=` — the empty value of an optional query parameter the empty text is no value of (an
            // enum, a number, a boolean, a date) — is a parameter not sent (5.3.2), as in every mode.
            // Only where `allowEmptyValue` is not stated: `false` refuses it, `true` keeps it as a value.
            if (DtoParts::emptyQueryValueIsNotSent($property)) {
                $reads[] = ['wireName' => $property['openApiName'], 'list' => false, 'delimiter' => null, 'kind' => 'absentWhenEmpty'];
            }
            if (preg_match('/^array<\??([A-Za-z_\\\][\w\\\]*)(?:\|null)?>$/', $type, $itemMatch) !== 1) {
                if ($type === 'bool') {
                    $reads[] = ['wireName' => $property['openApiName'], 'list' => false, 'delimiter' => null, 'kind' => 'bool', 'keepEmpty' => ($property['allowEmptyValue'] ?? null) === false];
                }
                // A number as the number it spells: the interpreter judges `maximum`, `exclusiveMinimum` and
                // `multipleOf` of a number, and `"11"` passed them all as a string (5.3.3). One it does not
                // spell stays the string, for the rules to refuse.
                $constraints = is_array($property['constraints'] ?? null) ? $property['constraints'] : [];
                $bounded = array_intersect_key($constraints, array_flip(['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'])) !== [];
                if ($bounded && in_array($type, ['int', 'float'], true)) {
                    $reads[] = ['wireName' => $property['openApiName'], 'list' => false, 'delimiter' => null, 'kind' => $type];
                }
                continue;
            }

            // OpenAPI's defaults: `simple` for a path or a header, `form` for a query or a cookie.
            $style = $property['parameterStyle'] ?? (in_array($location, ['path', 'header'], true) ? 'simple' : 'form');
            $explode = $property['parameterExplode'] ?? $style === 'form';
            $delimiter = match ($style) {
                'form' => $explode ? null : ',',
                'spaceDelimited' => ' ',
                'pipeDelimited' => '|',
                'simple' => ',',
                default => false,
            };
            if ($delimiter === false) {
                continue;
            }

            $itemType = $itemMatch[1];
            $enum = $this->view->enumSchemas()[PhpEmission::shortClassName($itemType)] ?? null;
            $kind = match (true) {
                in_array($itemType, ['int', 'float', 'bool', 'string'], true) => $itemType,
                $enum !== null => $enum['type'] === 'int' ? 'int' : 'string',
                default => null,
            };
            if ($kind === null) {
                continue;
            }

            // `allowEmptyValue: false`: `?ids=` stays the empty value, for the rules to refuse — read as `[]`, it passed.
            $reads[] = ['wireName' => $property['openApiName'], 'list' => true, 'delimiter' => $delimiter, 'kind' => $kind, 'keepEmpty' => ($property['allowEmptyValue'] ?? null) === false];
        }

        return $reads;
    }

    /**
     * The key type `rules()` declares. A property named like an integer — `2` — is an INT key once PHP
     * has the array, so `array<string, …>` was a lie static analysis reported in the generated class.
     *
     * @param array<int, string> $paths
     */
    public function laravelRulesKeyType(array $paths): string
    {
        foreach ($paths as $path) {
            if ((string)(int)$path === $path) {
                return 'array-key';
            }
        }

        return 'string';
    }

    /**
     * The members a class judged by its wire schema carries for the interpreter trait's
     * `openApiJudgeWire()` (5.0): the schema as a constant and the two flags the judge raises while it runs.
     *
     * @param array<array-key, mixed>|bool $wireSchema
     * @param array<string, string> $openObjectKeys see `DtoParts::openObjectKeyFlags()`
     * @param list<string> $asSentDefinitions see `WireSchema::asSentDefinitions()`
     */
    public function renderLaravelWireSchemaMembers(array|bool $wireSchema, bool $declaresShapesFlag, array $openObjectKeys = [], array $asSentDefinitions = []): string
    {
        $wireLiteral = is_array($wireSchema)
            ? $this->interpreter->renderPhpArrayLiteral($this->interpreter->expandBooleanSubschemasForInterpreter($wireSchema), 1)
            : ($wireSchema ? 'true' : 'false');

        return "\n\n    /**\n     * The schema this class's JSON body is judged by, whole, as the document wrote it: a reference to\n"
            . "     * another generated class is `x-php-schema-of` that class, read off its own constant.\n     */\n"
            . '    public const array|bool OPENAPI_WIRE_SCHEMA = ' . $wireLiteral . ';'
            . ($openObjectKeys === [] ? '' : "\n\n    /**\n     * The properties whose value may hold a JSON object the wire schema leaves open, `object` where the value\n"
                . "     * itself may be one, `raw` where it builds no class: only these are read back off the request body, here\n"
                . "     * and where this class is held.\n     */\n"
                . '    public const array OPENAPI_OPEN_OBJECT_KEYS = ' . $this->interpreter->renderPhpArrayLiteral($openObjectKeys, 1) . ';')
            . ($asSentDefinitions === [] ? '' : "\n\n    /**\n     * The definitions under `\$defs` that leave every JSON container as the body sent it: below one, each object\n"
                . "     * of the request body is read back as sent, and the value is written back as it is held, without a walk.\n     */\n"
                . '    public const array OPENAPI_AS_SENT_DEFINITIONS = ' . $this->interpreter->renderPhpArrayLiteral($asSentDefinitions, 1) . ';')
            . ($declaresShapesFlag ? '' : "\n\n    /** Whether the JSON objects of the body being judged are `\\stdClass`. Set by `openApiJudgeWire()`. */\n    private static bool \$openApiJsonShapesKnown = false;")
            . "\n\n    /** Whether the body being judged holds its scalars as strings (no raw JSON). Set by `openApiJudgeWire()`. */\n    private static bool \$openApiScalarsFromStrings = false;"
            . "\n\n    /** Whether the walk reads an empty `[]` as the JSON array it was (its second reading). */\n    private static bool \$openApiListsAreArrays = false;"
            . "\n\n    /** The verdicts of the walk running, emptied when it returns (`openApiWalkVerdicts()`). */\n    private static array \$openApiWalkVerdicts = [0, [], 0, 0, 0, []];";
    }

    /**
     * The emitted OpenAPI interpreter, packaged for this mode: everything no rule vocabulary can express
     * — `oneOf`, `anyOf`, `allOf`, `not`, `if`/`then`/`else`, `contains`, `prefixItems`, `unevaluated*`,
     * `content*`, `propertyNames`, `patternProperties`, `dependentSchemas`, `discriminator`.
     *
     * There is ONE implementation of it, generated by `InterpreterWalkRenderer::render()`
     * and mode-agnostic in substance: it reads a value, a schema literal and a path, and returns a list of
     * messages. Only the packaging differs —
     *
     *   - Symfony: instance methods on the DTO, entered from `#[Assert\Callback]`, fed the object's own
     *     payload (`toOpenApiValidationPayload()`), reporting through a `ConstraintViolationBuilder`;
     *   - Laravel (here): STATIC methods, entered from `withValidator()`, fed the raw payload the
     *     validator already holds, reporting through `$validator->errors()->add()`.
     *
     * A mechanical rewrite, not a second implementation: the emitted code only ever reads its arguments
     * and its own constants, so `$this->` becomes `self::` and the methods become static. The one
     * instance-bound part — the `#[Assert\Callback]` entry point plus the object-payload view it feeds —
     * is not emitted at all here (`payloadIsHydratedObject: false`), because in Laravel the payload IS an
     * array: validation runs before anything is hydrated.
     *
     * @param string $className the class the constants are written into
     * @param array{fields: array<string, mixed>, object: array<string, mixed>} $constraints
     * @param array<string, mixed> $recursiveSchemas self-referential schemas a marker re-enters
     * @param bool $readsRawBody whether `withValidator()` puts the JSON objects of the raw body back into
     *                           the payload it hands the interpreter (`withOpenApiRawJsonObjects()`)
     * @return array{consts: string, methods: string, readsRawJsonShapes: bool, foldsReadableGuard: string}
     */
    public function renderLaravelInterpreterBlock(string $className, array $constraints, array $recursiveSchemas = [], bool $readsRawBody = false): array
    {
        if ($constraints['fields'] === [] && $constraints['object'] === []) {
            return ['consts' => '', 'methods' => '', 'readsRawJsonShapes' => false, 'foldsReadableGuard' => ''];
        }

        // The envelope separates payload names from root assertions. Its slots are storage, not
        // schema keywords, so expand each schema before handing the envelope to the shared renderer.
        foreach ($constraints['fields'] as $property => $schema) {
            if (is_array($schema)) {
                $constraints['fields'][$property] = $this->interpreter->expandBooleanSubschemasForInterpreter($schema);
            }
        }
        $constraints['object'] = $this->interpreter->expandBooleanSubschemasForInterpreter($constraints['object']);

        // With the raw body's JSON objects put back as `\stdClass`, a PHP array the interpreter meets is a
        // JSON array, so `type: object` refuses it — inside a union, below an `array` member, where no
        // static path of the raw shape check reaches. Only worth a flag where `object` is asked at all.
        $readsRawJsonShapes = $readsRawBody && in_array(
            needle: 'object',
            haystack: $this->interpreter->collectSchemaKeywordStrings(['fields' => $constraints, 'folds' => $recursiveSchemas], 'type'),
            strict: true,
        );

        $qualifiedClassName = ltrim(($this->view->schemaNamespaces()[$className] ?? $this->view->baseNamespace()) . '\\' . $className, '\\');
        $consts = $this->interpreter->renderInterpreterConstants(
            constraints: $constraints,
            recursiveSchemas: $recursiveSchemas,
            qualifiedClassName: $qualifiedClassName,
            envelope: true,
        );
        if ($readsRawJsonShapes) {
            // The DTO's own: the shared trait declares no static state, and reads this one only where a
            // DTO declares it. Set by `withValidator()` on every run.
            $consts .= <<<'PHP'


    /**
     * Whether the payload being judged holds every JSON object of the raw body as a `\stdClass`: a PHP
     * array is then a JSON array, and no `type: object`. Set by `withValidator()` on every run.
     */
    private static bool $openApiJsonShapesKnown = false;
PHP;
        }

        return [
            'consts' => $consts,
            'methods' => '',
            'readsRawJsonShapes' => $readsRawJsonShapes,
            // The first line of `withValidator()` where the constants as written name the class holding a fold: a
            // trait older than those markers lacks the method, and the DTO fails at once (5.4.0).
            'foldsReadableGuard' => $consts === '' ? '' : $this->interpreter->foldReadingChoice(
                qualifiedClassName: $qualifiedClassName,
                reading: '        self::' . SchemaInterpreterRenderer::FOLDS_READABLE_METHOD . "();\n",
                plain: '',
            ),
        ];
    }

    /**
     * The validation trait of the two Laravel modes: the interpreter in STATIC form, entered from
     * `withValidator()` with the raw payload the validator already holds. No enum or temporal
     * normalization — those values are still the scalars the client sent — and the one mode whose
     * recursive schemas are re-entered from a stored copy.
     */
    public function renderLaravelValidationTrait(string $namespace, string $traitName): string
    {
        return $this->interpreter->renderInterpreterTraitFile(
            namespace: $namespace,
            traitName: $traitName,
            // Mode-neutral text: laravel and laravel-data share this file byte for byte.
            purpose: ' * The OpenAPI schema interpreter of the laravel- and laravel-data-mode DTOs: it checks what Laravel\'s'
                . "\n * rule vocabulary cannot express — composition, conditionals, `contains`, `unevaluated*`,"
                . "\n * `content*`, `propertyNames`, `discriminator` — from the DTO's `withValidator()`.",
            reporter: '',
            branches: array_map(
                callback: $this->interpreter->staticForm(...),
                array: $this->interpreter->renderEveryInterpreterBranch(
                    valueKinds: ['enum' => false, 'temporal' => false],
                    // No `#[Assert\Callback]`, and no object-payload view for it to feed.
                    payloadIsHydratedObject: false,
                    resolvesRecursiveRefs: true,
                    judgesUnionsAroundNestedDtos: true,
                    readsDateTimeLeniently: false,
                    readsRawJsonShapes: true,
                ),
            ),
        );
    }

    /**
     * The schema the interpreter enforces: every property that carries a keyword the rules cannot
     * express, with its FULL subschema — a composition branch is only meaningful next to the keywords
     * it composes.
     *
     * Properties whose whole schema is expressible as rules are left out, so the emitted interpreter
     * stays as small as the document allows and a plain DTO gets none at all.
     *
     * @param array<int, SchemaProperty> $properties
     * @param string $ownerClass the class these properties belong to, which seeds the cycle guard: a
     *        schema that refers back to ITSELF from the root is a cycle like any other, and treating it
     *        as a fresh class expanded it one level with the pruning of a level the dotted rules cover —
     *        which they do not, because `laravelNestedRules()` cannot expand a cycle either. A child
     *        violating `minimum` was then enforced by nobody.
     * @return array{fields: array<string, mixed>, object: array<string, mixed>}
     */
    public function laravelInterpreterConstraints(array $properties, string $ownerClass): array
    {
        // A class that reaches itself is pointed at from wherever it recurs, not unrolled (5.3.5): only here,
        // where the folds the markers point at are collected for the class being rendered.
        $collectingBefore = $this->collectingInterpreterConstraints;
        $this->collectingInterpreterConstraints = true;
        try {
            return $this->nested->withRecursionMarker(
                marker: fn(string $ref, array $schema): ?array => $this->laravelRecursionMarked(ref: $ref, schema: $schema),
                walk: fn(): array => $this->laravelInterpreterConstraintsOf(properties: $properties, ownerClass: $ownerClass),
            );
        } finally {
            $this->collectingInterpreterConstraints = $collectingBefore;
        }
    }

    /**
     * @param array<int, SchemaProperty> $properties
     * @return array{fields: array<string, mixed>, object: array<string, mixed>}
     */
    private function laravelInterpreterConstraintsOf(array $properties, string $ownerClass): array
    {
        $this->laravelRecursiveFolds = [];
        $this->laravelFoldOrdinals = [];
        $constraints = [];
        foreach ($properties as $property) {
            // The gate is the FOLDED schema, not the property's own: a plain `$ref` carries nothing
            // unenforced by itself, while the class behind it may declare `contains` or
            // `dependentRequired` that only the interpreter can check. An empty result means the rules
            // cover the property after all.
            $folded = $this->laravelInterpreterSchemaFor(property: $property, visitedClasses: [$ownerClass], ownProperty: true);
            if ($folded === []) {
                continue;
            }

            $constraints[$property['openApiName']] = $folded;
        }

        // The class of a union beside a free-form object is built only from a value it matches, which
        // the hydrator asks the interpreter: its whole fold, the way a cycle's is stored.
        foreach ($properties as $property) {
            $matchedClass = $this->laravelUnionClassBesideFreeFormObject($property);
            if ($matchedClass !== null) {
                $this->laravelRecordRecursiveFold($matchedClass);
            }
            // A union of classes is built as the first member whose own schema the value matches — and a
            // union component among them (`Shape|Disc`, `Shape|string`) as the first of ITS members.
            $besideScalars = $this->parts->unionClassBesideScalars($property['type']);
            foreach ([...$this->unions->laravelUndiscriminatedUnionClasses($property), ...($besideScalars === null ? [] : [$besideScalars])] as $memberClass) {
                if ($memberClass !== $besideScalars) {
                    $this->laravelRecordRecursiveFold($memberClass);
                }
                foreach ($this->unions->laravelUnionComponentMembers($memberClass) as $componentMember) {
                    $this->laravelRecordRecursiveFold($componentMember);
                }
            }
            // So is a list item or map value of such a union component, at any depth — in laravel mode,
            // whose hydrator builds it; laravel-data holds those items as the decoded arrays.
            if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL) {
                continue;
            }
            foreach ($this->emission->generatedClassesNamedByType($property['type']) as $namedClass) {
                foreach ($this->unions->laravelUnionComponentMembers($namedClass) as $memberClass) {
                    $this->laravelRecordRecursiveFold($memberClass);
                }
            }
        }

        $object = $this->laravelObjectLevelConstraints($ownerClass);
        // A marker the property's own extraction wrote, before this class rendered, points at a fold
        // recorded only now.
        // A fold holds such markers in turn: recorded until every one points at a fold.
        $pending = ConstraintExtractor::recursiveMarkersIn(['fields' => $constraints, 'object' => $object]);
        while ($pending !== []) {
            $markedClass = array_pop($pending);
            if (array_key_exists($markedClass, $this->laravelRecursiveFolds)) {
                continue;
            }
            $this->laravelRecordRecursiveFold($markedClass);
            $pending = [...$pending, ...ConstraintExtractor::recursiveMarkersIn($this->laravelRecursiveFolds[$markedClass])];
        }
        foreach ($this->laravelRecursiveFolds as $fold) {
            foreach (ConstraintExtractor::recursiveMarkersIn($fold) as $markedClass) {
                if (!array_key_exists($markedClass, $this->laravelRecursiveFolds)) {
                    $pending[] = $markedClass;
                }
            }
        }
        while ($pending !== []) {
            $markedClass = array_pop($pending);
            if (array_key_exists($markedClass, $this->laravelRecursiveFolds)) {
                continue;
            }
            $this->laravelRecordRecursiveFold($markedClass);
            $pending = [...$pending, ...ConstraintExtractor::recursiveMarkersIn($this->laravelRecursiveFolds[$markedClass])];
        }

        // Each inline class branch written once and pointed at, where the tail below it was spelled out again (5.4.0).
        $factored = $this->branchFolds->factored(ownerClass: $ownerClass, properties: $constraints, entries: $this->laravelRecursiveFolds);
        $constraints = $factored['properties'];
        $this->laravelRecursiveFolds += $factored['entries'];

        // Root assertions and property assertions occupy separate slots. Every JSON property name
        // is legal here, including the old sentinel and the names of these storage slots themselves.
        return [
            'fields' => $constraints,
            'object' => $object,
        ];
    }

    /**
     * The object-wide keywords of a class schema, pruned of what the rule map already covers.
     *
     * `$folded`: the class is spelled out inside another schema — a union branch, a variant, a cycle —
     * where nothing below it is materialized. The extraction then runs nested in the outer one, which
     * does not inline references, so `additionalProperties: {$ref: Flag}` scrubbed to nothing and the
     * branch took any extra key. Inlined here first, as the union-class fold does.
     *
     * @return array<string, mixed>
     */
    private function laravelObjectLevelConstraints(string $className, bool $folded = false): array
    {
        // Kept for the run where the extraction met no fold — of one that recorded or met a fold, what it
        // recorded depends on what was recorded before — and spent no budget of an extraction underway.
        $memoKey = $this->view->extraction()->extractionsUnderway === 0 && !$this->view->extraction()->constraintRootUnmaterialized
            ? implode("\0", [$className, $folded ? '1' : '0', $this->collectingInterpreterConstraints ? '1' : '0', $this->view->extraction()->constraintSourceFile ?? ''])
            : null;
        if ($memoKey !== null && array_key_exists($memoKey, $this->laravelObjectLevelMemo)) {
            return $this->laravelObjectLevelMemo[$memoKey];
        }
        $requestsBefore = $this->laravelFoldRequests;
        $objectLevel = $this->laravelObjectLevelConstraintsOf(className: $className, folded: $folded);
        if ($memoKey !== null && $this->laravelFoldRequests === $requestsBefore) {
            $this->laravelObjectLevelMemo[$memoKey] = $objectLevel;
        }

        return $objectLevel;
    }

    /**
     * A folded class's schema with every reference it can reach inlined, for its object-level keywords.
     *
     * Of its properties, and those of its `allOf` members, only the names are read off the result — the class's
     * fold spells each property, a class each — so a chain below a property that reaches the inline ceiling here
     * cuts off nothing that is checked, and warned of rules the fold checks (5.4.0). The walk is the same as
     * before, folds it meets recorded as before; its ceiling reports are held, and only those the names-only
     * walk (a part of the same paths) still meets are made.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function laravelFoldedClassInlined(array $schema): array
    {
        ['result' => $inlined, 'held' => $held] = $this->nested->withCeilingReportsHeld(
            fn(): array => $this->nested->inlineNestedContainerValidation(schema: $schema, belowMaterialization: true),
        );
        if ($held !== []) {
            $this->nested->inlineNestedContainerValidation(schema: self::laravelPropertyNamesOnly($schema), belowMaterialization: true);
        }

        return $inlined;
    }

    /**
     * The schema with each property of it and of its `allOf` members, at any depth of `allOf`, an empty schema:
     * the names the object-level keywords read (`DtoParts::unevaluatedPropertiesEvaluation()`), without the
     * subschemas the class's fold spells.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function laravelPropertyNamesOnly(array $schema): array
    {
        if (is_array($schema['properties'] ?? null)) {
            $schema['properties'] = array_map(static fn(): array => [], $schema['properties']);
        }
        if (is_array($schema['allOf'] ?? null)) {
            $schema['allOf'] = array_map(static fn(mixed $member): mixed => is_array($member) ? self::laravelPropertyNamesOnly($member) : $member, $schema['allOf']);
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function laravelObjectLevelConstraintsOf(string $className, bool $folded): array
    {
        $schema = $this->view->dtoSchemas()[$className] ?? [];
        if ($schema === []) {
            return [];
        }

        $extracted = $this->shapes->withConstraintSourceOf(
            className: $className,
            extraction: fn(): array => $this->constraints->extractValidationConstraints(
                $folded ? $this->laravelFoldedClassInlined($schema) : $schema,
            ),
        );
        $objectLevel = [];
        foreach (self::LARAVEL_OBJECT_LEVEL_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $extracted)) {
                $objectLevel[$keyword] = $extracted[$keyword];
            }
        }
        // The `anyOf` / `oneOf` a class judges itself by as a whole — beside its `allOf`, or arms that
        // only name which declared key is required. Carried nowhere, the root accepted `{}`.
        $objectLevel = [...$objectLevel, ...$this->constraints->classLevelUnionsBesideAllOf(className: $className, extracted: $extracted)];

        // The object-wide keywords of what the class is built from with `allOf`: one entry per branch,
        // never merged, so two parents that both carry a `not` keep both.
        $branchParts = $this->laravelAllOfBranchObjectLevel(className: $className, visitedClasses: [$className]);
        // And what each branch says about the KEYS — its `additionalProperties`, `false` or a schema,
        // over the names of its `allOf`: the closed-object flag below reads the top level only, and a
        // class spelled `allOf: [{properties: {crane}, additionalProperties: false}]` took any extra key.
        // Where `unevaluatedProperties` reads the tree, the evaluation below carries the branches itself.
        $evaluation = $this->parts->unevaluatedPropertiesEvaluation(schema: $schema, extracted: $extracted);
        if ($evaluation === []) {
            $branchParts = [...$branchParts, ...$this->parts->allOfBranchKeyConstraints(schema: $schema, className: $className, objectKeywords: [])];
        }
        if ($branchParts !== []) {
            $objectLevel['allOf'] = $branchParts;
        }

        // A `required` name the class does not declare. The rule map holds the declared properties
        // only, so such a name reached no rule at any level: `{}` passed a root that requires `zed`,
        // and `{"tail": "x"}` a nested class that requires `ear`. The raw payload still has the key.
        $undeclaredRequired = $this->parts->undeclaredRequiredNamesOfClass(schema: $schema, sourceClass: $className);
        if ($undeclaredRequired !== []) {
            $objectLevel['required'] = $undeclaredRequired;
        }

        // A reference for the keys the class does not declare is checked as what it names: the extraction
        // leaves a reference to what hydrates it, so `{$ref: Lime}` judged nothing and `{$ref: Lime,
        // nullable: true}` only the null.
        $extraSchema = $schema['additionalProperties'] ?? null;
        $extractedAdditional = is_array($extraSchema) && array_key_exists('$ref', $extraSchema)
            ? $this->shapes->withConstraintSourceOf(
                className: $className,
                extraction: fn(): array => $this->constraints->extractValidationConstraints($this->nested->inlineNestedContainerValidation(schema: $extraSchema, belowMaterialization: true)),
            )
            : $extracted['additionalProperties'] ?? null;
        $objectLevel = $this->laravelWithClosedObjectFlag(
            schema: $schema,
            objectLevel: $objectLevel,
            extractedAdditional: $extractedAdditional,
        );

        // Where an in-place applicator evaluates keys too, the interpreter decides `unevaluatedProperties`
        // from the whole tree — see `unevaluatedPropertiesEvaluation()`. `additionalProperties` beside
        // the keyword evaluates every key, which leaves the keyword itself nothing to refuse.
        if ($evaluation !== []) {
            $objectLevel = [...$objectLevel, ...$evaluation];
            if (array_key_exists('unevaluatedProperties', $extracted) && !array_key_exists('additionalProperties', $schema)) {
                $objectLevel['unevaluatedProperties'] = $extracted['unevaluatedProperties'];
            }
        }

        return $objectLevel;
    }

    /**
     * The object-wide keywords of each `allOf` branch of a class — a `$ref`'d parent's `not`, `anyOf`,
     * `if`/`then`, `minProperties`, `dependentRequired`, … — one entry per branch, down the whole chain
     * (`A allOf $ref B`, `B allOf $ref C`).
     *
     * A class built from `allOf` is flattened here: it declares the parent's properties and `required`
     * itself, but the parent's object-wide keywords were carried nowhere. The parent used directly
     * refused `{"size": 7}` against `not: {properties: {size: {minimum: 5}}, required: [size]}`, and
     * the child, which `allOf` binds to the same `not`, accepted it — at any depth and at the root.
     *
     * `properties` and `required` stay out: the rule map already holds them, and repeating them here
     * would report one violation twice. A parent's `anyOf` / `oneOf` naming classes is taken only where
     * it judges that parent as a whole (`classLevelUnionsBesideAllOf()`): a discriminator base's
     * `oneOf: [$ref Cat, $ref Dog]` describes its variants, not a check every variant must pass.
     *
     * @param list<string> $visitedClasses the chain walked so far, so a cycle ends
     * @return list<array<string, mixed>>
     */
    private function laravelAllOfBranchObjectLevel(string $className, array $visitedClasses): array
    {
        $allOf = $this->view->dtoSchemas()[$className]['allOf'] ?? null;
        if (!is_array($allOf)) {
            return [];
        }

        $parts = [];
        foreach ($allOf as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $ref = $branch['$ref'] ?? null;
            if (!is_string($ref)) {
                $part = $this->laravelBranchObjectKeywords(sourceClass: $className, branch: $branch);
                if ($part !== []) {
                    $parts[] = $part;
                }
                continue;
            }

            $parentClass = $this->references->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
            $parentSchema = $this->view->dtoSchemas()[$parentClass] ?? null;
            if (in_array($parentClass, $visitedClasses, true) || !is_array($parentSchema)) {
                continue;
            }
            $part = $this->laravelBranchObjectKeywords(sourceClass: $parentClass, branch: $parentSchema);
            if ($part !== []) {
                $parts[] = $part;
            }
            $parts = [
                ...$parts,
                ...$this->laravelAllOfBranchObjectLevel(className: $parentClass, visitedClasses: [...$visitedClasses, $parentClass]),
            ];
        }

        return $parts;
    }

    /**
     * The object-wide keywords one `allOf` branch asserts, extracted with its `$ref`s spelled out.
     *
     * @param array<mixed> $branch
     * @return array<string, mixed>
     */
    private function laravelBranchObjectKeywords(string $sourceClass, array $branch): array
    {
        // Only the object-wide keywords are extracted: the properties are the rule map's, and the
        // branch's own `allOf` is walked as a chain by the caller.
        $objectWide = [];
        foreach ([...self::LARAVEL_OBJECT_LEVEL_KEYWORDS, 'anyOf', 'oneOf'] as $keyword) {
            if (!array_key_exists($keyword, $branch)) {
                continue;
            }
            $unionNamesClasses = in_array($keyword, ['anyOf', 'oneOf'], true)
                && (!is_array($branch[$keyword]) || $this->unions->unionHasReferenceBranch($branch[$keyword]));
            if (!$unionNamesClasses) {
                $objectWide[$keyword] = $branch[$keyword];
            }
        }

        $extracted = $objectWide === [] ? [] : $this->shapes->withConstraintSourceOf(
            className: $sourceClass,
            extraction: fn(): array => $this->constraints->extractValidationConstraints(
                $this->nested->inlineNestedContainerValidation(schema: $objectWide, belowMaterialization: true),
            ),
        );
        $part = [];
        foreach ([...self::LARAVEL_OBJECT_LEVEL_KEYWORDS, 'anyOf', 'oneOf'] as $keyword) {
            if (array_key_exists($keyword, $extracted)) {
                $part[$keyword] = $extracted[$keyword];
            }
        }

        // A union of classes beside the parent's own `allOf` does judge the parent as a whole.
        $parentSchema = $this->view->dtoSchemas()[$sourceClass] ?? [];
        if ($parentSchema !== $branch || !is_array($parentSchema['allOf'] ?? null) || $parentSchema['allOf'] === []) {
            return $part;
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (is_array($branch[$keyword] ?? null) && $this->unions->unionHasReferenceBranch($branch[$keyword])) {
                $part[$keyword] = $this->constraints->classLevelUnionWithReferencesInlined(
                    className: $sourceClass,
                    keyword: $keyword,
                    branches: $branch[$keyword],
                );
            }
        }

        return $part;
    }

    /**
     * `additionalProperties: false` written at the TOP of a component, carried into the object slot.
     *
     * It used to be carried nowhere. Nested one level down the same keyword was enforced — that schema
     * reaches the interpreter as a property's own — so a document closing its root object was refused
     * by runtime and accepted here, silently, with nothing in the emitted class mentioning it.
     *
     * The declared NAMES have to travel with the flag: the interpreter decides what counts as
     * additional from the `properties` of the same schema, so the flag alone would make every key
     * additional and refuse every payload. Their schemas are deliberately EMPTY — Laravel's rule map
     * already validates each property, and repeating it here is how one violation becomes two
     * messages, which is the same reason `properties` is otherwise kept out of this slot.
     *
     * `unevaluatedProperties: false` closes the object the same way, and is spelled as the keyword the
     * document used so the message says what the reader wrote.
     *
     * An `additionalProperties` SCHEMA travels the same way and for the same reason: `{"name":"x",
     * "red":"s"}` against `additionalProperties: {type: integer}` passed at the root and behind a
     * `$ref`, where runtime refuses the undeclared key's value.
     *
     * @param array<string, mixed> $schema the class schema as the document declared it
     * @param array<string, mixed> $objectLevel the slot built from the object-level keywords
     * @param mixed $extractedAdditional the class's `additionalProperties` as the constraint extractor wrote it
     * @return array<string, mixed>
     */
    private function laravelWithClosedObjectFlag(array $schema, array $objectLevel, mixed $extractedAdditional): array
    {
        $closesWithAdditional = ($schema['additionalProperties'] ?? null) === false;
        $closesWithUnevaluated = ($schema['unevaluatedProperties'] ?? null) === false
            && !array_key_exists('additionalProperties', $schema);
        // `{}` admits every value, so it asserts nothing and needs no slot.
        $additionalSchema = is_array($extractedAdditional) && $extractedAdditional !== [] ? $extractedAdditional : null;

        if (!$closesWithAdditional && !$closesWithUnevaluated && $additionalSchema === null) {
            return $objectLevel;
        }

        $declaredProperties = $schema['properties'] ?? [];
        $declaredNames = [];
        if (is_array($declaredProperties)) {
            foreach (array_keys($declaredProperties) as $declaredName) {
                $declaredNames[(string)$declaredName] = [];
            }
        }

        $objectLevel['properties'] = $declaredNames;

        if ($closesWithAdditional) {
            $objectLevel['additionalProperties'] = false;
        } elseif ($additionalSchema !== null) {
            $objectLevel['additionalProperties'] = $additionalSchema;
        }

        if ($closesWithUnevaluated) {
            $objectLevel['unevaluatedProperties'] = false;
        }

        return $objectLevel;
    }

    /**
     * Keywords this schema carries that CANNOT fire, whatever the payload — noise the interpreter
     * would be emitted to check and then never report.
     *
     * Two sources, both provable from the schema alone:
     *
     *   - a `format` no mode enforces (`uppercase`, `slug`, …): the emitted `match` has no arm for it
     *     and falls through to `default => true`, so the keyword asserts nothing anywhere;
     *   - a keyword that only applies to one JSON type, on a schema that pins a DIFFERENT type —
     *     `contains` beside `type: string`, `required` beside `type: array`. JSON Schema ignores those
     *     by definition, so emitting them buys an interpreter for a property that needs none.
     *
     * Only a PINNED type counts: a union (`type: [string, array]`) or an absent one leaves every
     * keyword reachable.
     *
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    private function laravelInertKeywords(array $schema): array
    {
        $inert = [];

        $format = $schema['format'] ?? null;
        if (is_string($format) && !$this->interpreter->openApiInterpreterChecksFormat($format)) {
            $inert[] = 'format';
        }

        $type = $schema['type'] ?? null;
        if (!is_string($type)) {
            return $inert;
        }

        if ($type !== 'array') {
            $inert = [...$inert, ...self::LARAVEL_ARRAY_ONLY_KEYWORDS];
        }

        if ($type !== 'object') {
            $inert = [...$inert, ...self::LARAVEL_OBJECT_ONLY_KEYWORDS];
        }

        return $inert;
    }

    /**
     * The assertions in a subschema that the rules leave unenforced, at this level or deeper.
     *
     * @param array<string, mixed> $schema
     * @param string|null $path where the schema sits below the one being pruned, see `laravelUnconsumedMemo`
     * @return array<int, string>
     */
    private function laravelUnconsumedKeywords(array $schema, int $hop = 0, ?string $path = null): array
    {
        $memoKey = $path === null || $this->laravelUnconsumedMemo === null ? null : $path . '#' . $hop;
        if ($memoKey !== null && array_key_exists($memoKey, $this->laravelUnconsumedMemo ?? [])) {
            return $this->laravelUnconsumedMemo[$memoKey];
        }
        $unconsumed = $this->laravelUnconsumedKeywordsOf(schema: $schema, hop: $hop, path: $memoKey === null ? null : $path);
        if ($memoKey !== null) {
            $this->laravelUnconsumedMemo[$memoKey] = $unconsumed;
        }

        return $unconsumed;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    private function laravelUnconsumedKeywordsOf(array $schema, int $hop, ?string $path): array
    {
        // An annotation asserts nothing at any depth. A RULE, on the other hand, only covers what
        // `laravelDeepItemRules()` actually emitted — past its limit there is no dotted path, so
        // nothing down here is covered and every assertion belongs to the interpreter.
        $consumed = $this->laravelInertKeywords($schema);
        if ($hop <= LaravelPropertyRules::LARAVEL_MAX_DOTTED_RULE_HOP) {
            $consumed = [...$consumed, ...$this->propertyRules->laravelSchemaRuleSpec($schema)['consumed']];
        }
        $unconsumed = [];

        foreach (array_keys($schema) as $keyword) {
            if (in_array($keyword, $consumed, true) || in_array($keyword, self::LARAVEL_ANNOTATION_KEYWORDS, true)) {
                continue;
            }

            // A container is unenforced only when its CONTENTS are.
            if ($keyword === 'items' || $keyword === 'additionalProperties') {
                if ($this->propertyRules->laravelWildcardReaches($schema, $keyword) && $this->laravelUnconsumedKeywords($schema[$keyword], $hop + 1, self::laravelSubschemaPath($path, $keyword)) === []) {
                    continue;
                }
            }

            if ($keyword === 'properties' && is_array($schema['properties'])) {
                $nestedUnenforced = false;
                foreach ($schema['properties'] as $name => $nested) {
                    if (is_array($nested) && $this->laravelUnconsumedKeywords($nested, $hop, self::laravelSubschemaPath($path, 'properties', $name)) !== []) {
                        $nestedUnenforced = true;
                        break;
                    }
                }
                if (!$nestedUnenforced) {
                    continue;
                }
            }

            $unconsumed[] = $keyword;
        }

        return $unconsumed;
    }

    /**
     * Whether the nested class behind `$property` itself requires every name of `$required` — in its
     * own `required` or in an inline `allOf` part of its schema. Any other property owns no such list.
     *
     * @param SchemaProperty $property
     * @param array<mixed> $required
     */
    private function laravelNestedClassRequires(array $property, array $required): bool
    {
        $nestedClass = $this->unions->laravelDtoClass($property);
        if ($nestedClass === null) {
            return true;
        }
        $schema = $this->view->dtoSchemas()[$nestedClass];
        $own = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $part) {
            if (is_array($part) && is_array($part['required'] ?? null)) {
                $own = [...$own, ...$part['required']];
            }
        }

        return array_diff($required, $own) === [];
    }

    /**
     * Drops the keywords the emitted rules already enforce, so a payload that breaks one of them is
     * reported ONCE. Measured before doing it: a property that lands in the interpreter and also carries
     * a rule-expressible keyword produced two messages for one mistake — `validation.min.string` from
     * Laravel and `f length must be at least 3 characters` from the interpreter.
     *
     * Only the TOP level is pruned. Inside `anyOf`/`oneOf`/`not`/`if`/`then`/`else`/`items`/`contains`
     * the same keyword is part of a branch, not a standalone assertion: dropping `minLength` from an
     * `anyOf` branch would make the branch match values it must reject.
     *
     * A keyword is only dropped when the rules REALLY took it: `uniqueItems` becomes `distinct` for
     * scalar members but not for object ones, so over objects it stays with the interpreter (measured —
     * pruning it unconditionally made a duplicate-object payload pass).
     *
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @param bool $patternAsRule whether the rules took this property's `pattern` — only a property of
     *        the class itself, see `laravelSchemaRuleSpec()`
     * @return array<string, mixed>
     */
    private function laravelPruneRuleCoveredKeywords(array $schema, array $property, bool $patternAsRule): array
    {
        $memoBefore = $this->laravelUnconsumedMemo;
        $this->laravelUnconsumedMemo = [];
        try {
            return $this->laravelPruneRuleCoveredKeywordsOf(schema: $schema, property: $property, patternAsRule: $patternAsRule);
        } finally {
            $this->laravelUnconsumedMemo = $memoBefore;
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @return array<string, mixed>
     */
    private function laravelPruneRuleCoveredKeywordsOf(array $schema, array $property, bool $patternAsRule): array
    {
        $ruleConsumed = $this->propertyRules->laravelRuleSpecFor($property, $patternAsRule)['consumed'];
        KeywordCoverage::assertCoverable(mode: KeywordCoverage::LARAVEL, covered: $ruleConsumed);
        // Plus the keywords that assert nothing about this value at all — a format no mode checks, an
        // array keyword on a string — which the interpreter would only skip.
        $consumed = [...$ruleConsumed, ...$this->laravelInertKeywords($schema)];
        $keysUnmaterialized = $this->laravelKeysUnmaterialized($property);
        $consumed = $this->laravelRuleConsumedOf(
            consumed: $consumed,
            schema: $schema,
            property: $property,
            keysUnmaterialized: $keysUnmaterialized,
        );

        // `items` at the top level is covered by the `field.*` rules, but only when the item schema
        // itself needs nothing more than rules. `additionalProperties` is the MAP spelling of the same
        // thing and reaches the same `field.*` rules — left out of this test, a map's value schema was
        // handed to the interpreter whole and every mistake in it was reported twice: once as
        // `validation.string`, once as `plainMap.k must be of type string`.
        $containerCoveredByRules = [];
        foreach (['items', 'additionalProperties'] as $containerKey) {
            // Depth 1: the ITEM is one container hop from the property, and coverage is judged by
            // distance from the PROPERTY — that is where the dotted path starts counting.
            $containerCoveredByRules[$containerKey] = !$keysUnmaterialized
                && $this->propertyRules->laravelWildcardReaches($schema, $containerKey)
                && $this->laravelUnconsumedKeywords($schema[$containerKey], 1, self::laravelSubschemaPath('', $containerKey)) === [];
        }

        $keptProperties = $this->laravelKeptNestedProperties(schema: $schema, keysUnmaterialized: $keysUnmaterialized);

        // Rebuilt rather than unset key by key: the result is what the interpreter must still check,
        // stated positively.
        $pruned = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword === 'properties') {
                if ($keptProperties !== []) {
                    $pruned['properties'] = $keptProperties;
                }
                continue;
            }

            if (($keyword === 'items' || $keyword === 'additionalProperties') && is_array($value)) {
                if ($containerCoveredByRules[$keyword]) {
                    // The rules check every item, but `unevaluatedItems` beside them still has to know
                    // that `items` EVALUATED them: the empty schema says so and checks nothing twice.
                    if ($keyword === 'items' && $this->nested->inPlaceTreeUses(schema: $schema, keyword: 'unevaluatedItems')) {
                        $pruned[$keyword] = [];
                    }
                    continue;
                }

                // Where no `field.*` rule reaches the members, nothing below is covered either.
                $pruned[$keyword] = $keysUnmaterialized || !$this->propertyRules->laravelWildcardReaches($schema, $keyword)
                    ? $value
                    : $this->laravelPruneNestedRuleCoveredKeywords(schema: $value, hop: 1, path: self::laravelSubschemaPath('', $keyword));
                continue;
            }

            if ($keyword === 'allOf' && is_array($value)) {
                $branches = $this->laravelPrunedAllOf(schema: $schema, value: $value);
                if ($branches !== null) {
                    $pruned[$keyword] = $branches;
                }

                continue;
            }

            if (in_array($keyword, $consumed, true)) {
                continue;
            }

            $pruned[$keyword] = $value;
        }

        return $pruned;
    }

    /**
     * Whether the keys the schema describes are left without a class or a dotted rule of their own.
     *
     * Two different assertions share one keyword name. `$property['required']` is a bool — is the
     * KEY there — and the rule builder consumes it as `present`/`sometimes`. A `required` LIST on
     * the schema is "this object must carry these keys", which no rule expresses. Where the object
     * became a nested DTO its own rules own that; where it stayed a map nothing does, so it has to
     * reach the interpreter.
     *
     * A `mixed` property is the other such place: an untyped schema with `properties` is not
     * materialized — JSON Schema lets it hold any value — so no nested class and no dotted rule
     * reaches the keys it describes, and its `required` and `properties` are the interpreter's.
     *
     * So is a union of classes (`Cat|Dog`) with `properties` / `required` of its own beside the
     * `oneOf` / `anyOf`: JSON Schema applies them to the same value, but no member class declares
     * them and no dotted rule was ever written for them — `{"kind": "dog"}` passed `required:
     * [value]`, and `maxLength` on a sibling was never checked.
     *
     * @param SchemaProperty $property
     */
    private function laravelKeysUnmaterialized(array $property): bool
    {
        return $property['type'] === 'mixed'
            || ($this->unions->laravelDtoClass($property) === null && str_contains($property['type'], '|') && !str_contains($property['type'], '<'));
    }

    /**
     * The consumed keywords as the rules REALLY took them: `required` and `nullable` handed back where
     * no rule expresses them, `uniqueItems` added where `distinct` stands for it.
     *
     * @param array<int, string> $consumed
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @return array<int, string>
     */
    private function laravelRuleConsumedOf(array $consumed, array $schema, array $property, bool $keysUnmaterialized): array
    {
        // And a `required` list the nested class does not hold: beside `allOf: [$ref: Coral]` the object
        // IS Coral, whose rules never heard of the use site's names, so `{required: [bee], properties:
        // {bee: {minimum: 9}}}` there accepted `{}`.
        if (
            is_array($schema['required'] ?? null)
            && (!is_array($schema['properties'] ?? null) || $keysUnmaterialized || !$this->laravelNestedClassRequires($property, $schema['required']))
        ) {
            $consumed = array_values(array_filter(
                array: $consumed,
                callback: static fn(string $keyword): bool => $keyword !== 'required',
            ));
        }

        // `nullable` qualifies `type`: the rule covers it only together with a type rule. A `type` left
        // to the interpreter (an enum-typed property gets no `string` rule) needs its `nullable` too,
        // or the interpreter's type check refuses the null the `nullable` rule just let through.
        if (array_key_exists('type', $schema) && !in_array('type', $consumed, true)) {
            $consumed = array_values(array_filter(
                array: $consumed,
                callback: static fn(string $keyword): bool => $keyword !== 'nullable',
            ));
        }

        $itemRules = $this->propertyRules->laravelItemRulesForProperty($property);
        foreach ($itemRules as $ruleSet) {
            if (in_array("'distinct'", $ruleSet, true)) {
                $consumed[] = 'uniqueItems';
                break;
            }
        }

        return $consumed;
    }

    /**
     * A nested object's properties are covered by the dotted rules. The NAMES still have to survive
     * when `additionalProperties`/`unevaluatedProperties` is present — those keywords are defined in
     * terms of which keys `properties` declares — so such an entry keeps its key and loses its
     * rules, exactly as `DtoValidator::withPropertyRulesOwnedByTheDto()` does for a DTO value
     * (E2 in `.todo.codegeneration_symfony_vs_runtime`).
     *
     * @param array<string, mixed> $schema
     * @return array<mixed>
     */
    private function laravelKeptNestedProperties(array $schema, bool $keysUnmaterialized): array
    {
        $keptProperties = [];
        if (is_array($schema['properties'] ?? null)) {
            $namesMatter = $this->nested->inPlaceTreeUses(schema: $schema, keyword: 'unevaluatedProperties')
                || array_key_exists('additionalProperties', $schema);

            foreach ($schema['properties'] as $name => $nested) {
                if ($keysUnmaterialized) {
                    $keptProperties[$name] = $nested;
                } elseif (is_array($nested) && $this->laravelUnconsumedKeywords($nested, 0, self::laravelSubschemaPath('', 'properties', $name)) !== []) {
                    $keptProperties[$name] = $this->laravelPruneNestedRuleCoveredKeywords(schema: $nested, path: self::laravelSubschemaPath('', 'properties', $name));
                } elseif ($namesMatter) {
                    $keptProperties[$name] = [];
                }
            }
        }

        return $keptProperties;
    }

    /**
     * An `allOf` BRANCH describes the same value as the property that carries it, so the same
     * dotted rules cover it and the same pruning applies. Copied whole — which is what happened
     * until 2.15.11, when the interpreter learnt the keyword — a branch repeated every check
     * the rules already make: `bag.test` reported `validation.string` AND
     * `bag.test must be of type string`. What no rule expresses (a `required` list inside the
     * branch) survives the pruning and is reported once.
     *
     * @param array<string, mixed> $schema the schema that carries the `allOf`
     * @param array<mixed> $value its branches
     * @return array<mixed>|null null where nothing is left for the interpreter
     */
    private function laravelPrunedAllOf(array $schema, array $value): ?array
    {
        // Unfolded scalar branches have independent assertions, without native rules.
        if ($this->constraintFilter->allOfHasPlainBranches($value)) {
            return $value;
        }

        $branches = [];
        foreach ($value as $index => $branch) {
            // `false` is the branch no rule covers: it refuses every value, so the whole `allOf`
            // is that one branch. Skipped with `true`, it left a schema that admits nothing
            // admitting everything.
            if ($branch === false) {
                $branches = [false];
                break;
            }
            if (!is_array($branch)) {
                continue;
            }

            $prunedBranch = $this->laravelPruneNestedRuleCoveredKeywords(
                schema: $branch,
                path: self::laravelSubschemaPath('', 'allOf', $index),
                evaluationMatters: $this->nested->inPlaceTreeUses(schema: $schema, keyword: 'unevaluatedProperties')
                    || $this->nested->inPlaceTreeUses(schema: $schema, keyword: 'unevaluatedItems'),
            );
            if ($prunedBranch !== []) {
                $branches[] = $prunedBranch;
            }
        }

        return $branches !== [] ? $branches : null;
    }

    /**
     * The same pruning one level down, for a subschema the dotted and wildcard rules also validate
     * (`test.tags`, `tags.*.name`, `rows.*.id`).
     *
     * Without it a nested subschema that carries ONE keyword the rules cannot express was handed to the
     * interpreter WHOLE, so every keyword beside it was checked twice and reported twice: `test.tags.*`
     * failed both `validation.string` and `test.tags[0] must be of type string`.
     *
     * Only `$consumed` is dropped — an annotation keyword (`nullable`, `discriminator`, `readOnly`) is
     * not an assertion and must survive, or the interpreter would start rejecting a legal null.
     *
     * @param array<string, mixed> $schema
     * @param string|null $path where the schema sits below the one being pruned, see `laravelUnconsumedMemo`
     * @return array<string, mixed>
     */
    private function laravelPruneNestedRuleCoveredKeywords(array $schema, int $hop = 0, bool $evaluationMatters = false, ?string $path = null): array
    {
        // Same unit and same rule as the coverage test: past the last hop the dotted rules reach, a
        // rule covers nothing, so every assertion from here down has to survive into the interpreter.
        $consumed = $this->laravelInertKeywords($schema);
        if ($hop <= LaravelPropertyRules::LARAVEL_MAX_DOTTED_RULE_HOP) {
            $consumed = [...$consumed, ...$this->propertyRules->laravelSchemaRuleSpec($schema)['consumed']];
        }

        // An `allOf` branch hands what it evaluates to the `unevaluated*` of the schema above it, so with
        // one there its names and its `items` survive the pruning as empty schemas, as they do here.
        $namesMatter = $evaluationMatters
            || $this->nested->inPlaceTreeUses(schema: $schema, keyword: 'unevaluatedProperties')
            || array_key_exists('additionalProperties', $schema);
        $itemsMatter = $evaluationMatters || $this->nested->inPlaceTreeUses(schema: $schema, keyword: 'unevaluatedItems');

        $pruned = [];
        foreach ($schema as $keyword => $value) {
            if (($keyword === 'items' || $keyword === 'additionalProperties') && is_array($value)) {
                // No `field.*` rule reaches these members, so no rule covers anything below them.
                if (!$this->propertyRules->laravelWildcardReaches($schema, $keyword)) {
                    $pruned[$keyword] = $value;
                    continue;
                }
                $valuePath = self::laravelSubschemaPath($path, $keyword);
                if ($this->laravelUnconsumedKeywords($value, $hop + 1, $valuePath) === []) {
                    if ($keyword === 'items' && $itemsMatter) {
                        $pruned[$keyword] = [];
                    }
                    continue;
                }

                $pruned[$keyword] = $this->laravelPruneNestedRuleCoveredKeywords(schema: $value, hop: $hop + 1, path: $valuePath);
                continue;
            }

            if ($keyword === 'properties' && is_array($value)) {
                $kept = [];
                foreach ($value as $name => $nested) {
                    $nestedPath = self::laravelSubschemaPath($path, 'properties', $name);
                    if (is_array($nested) && $this->laravelUnconsumedKeywords($nested, 0, $nestedPath) !== []) {
                        $kept[$name] = $this->laravelPruneNestedRuleCoveredKeywords(schema: $nested, path: $nestedPath);
                    } elseif ($namesMatter) {
                        $kept[$name] = [];
                    }
                }

                if ($kept !== []) {
                    $pruned['properties'] = $kept;
                }
                continue;
            }

            if (in_array($keyword, $consumed, true)) {
                continue;
            }

            $pruned[$keyword] = $value;
        }

        return $pruned;
    }

    /**
     * The path of a subschema below the schema being pruned: a key of `laravelUnconsumedMemo`, null outside a
     * pruning. Each segment is length-prefixed, so no property name can spell another path.
     */
    private static function laravelSubschemaPath(?string $path, string $keyword, int|string|null $name = null): ?string
    {
        if ($path === null) {
            return null;
        }
        $path .= '/' . $keyword;
        if ($name !== null) {
            $name = (string)$name;
            $path .= '/' . strlen($name) . ':' . $name;
        }

        return $path;
    }

    /**
     * Puts an enum back into the schema the interpreter sees.
     *
     * A branch like `anyOf: [{type: string, enum: [a, b]}, {type: integer}]` becomes the PHP type
     * `ProbeF|int`: the enum moves into the type and the constraint map keeps only `type: string`.
     * Runtime mode is fine — its deserializer casts through the enum and rejects an unknown member —
     * and Symfony mode fails at denormalization. Laravel validates BEFORE anything is hydrated, so
     * without this the members are never checked at all (measured: `"zz"` was accepted).
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function laravelRestoreUnionEnumBranches(array $schema, string $phpType): array
    {
        $branches = $schema['anyOf'] ?? $schema['oneOf'] ?? null;
        if (!is_array($branches) || !str_contains($phpType, '|')) {
            return $schema;
        }

        $key = array_key_exists('anyOf', $schema) ? 'anyOf' : 'oneOf';

        foreach (explode('|', str_replace('?', '', $phpType)) as $member) {
            $enumName = PhpEmission::shortClassName(trim($member));
            if (!array_key_exists($enumName, $this->view->enumSchemas())) {
                continue;
            }

            $enum = $this->view->enumSchemas()[$enumName];
            $backingType = $enum['type'] === 'int' ? 'integer' : 'string';
            // A `$ref` branch arrives with its members already spelled out; a sibling string branch
            // given them too would stop matching what it was written for.
            $members = array_values($enum['values']);
            foreach ($branches as $branch) {
                if (is_array($branch) && ($branch['enum'] ?? null) === $members) {
                    continue 2;
                }
            }
            foreach ($branches as $index => $branch) {
                if (!is_array($branch) || ($branch['type'] ?? null) !== $backingType || array_key_exists('enum', $branch)) {
                    continue;
                }
                $branches[$index]['enum'] = array_values($enum['values']);
                break;
            }
        }

        $schema[$key] = $branches;

        return $schema;
    }

    /**
     * The string-backed enums of a union that also holds a date and no plain `string` —
     * `oneOf: [{enum: [red]}, {format: date}]`, typed `BoxA|DateTimeImmutable`, optionally beside a
     * `bool`, an `int` or a class. Empty for any other type.
     *
     * Such a union is not a `isTemporalScalarUnion()`: a string arriving there is the enum OR the date,
     * so it needs `tryFrom()` first and the date parse only when that finds no case. Treated as a plain
     * enum union, the date string reached the constructor as a string (a TypeError in laravel mode) or
     * went through laravel-data's global ATOM cast with the enum value as well (`CannotCastDate`).
     *
     * @return list<string>
     */
    public function laravelStringEnumsBesideDate(string $type): array
    {
        $members = array_map(PhpEmission::shortClassName(...), $this->unions->unionMembersBesideNull($type));
        if (!in_array('DateTimeImmutable', $members, true)) {
            return [];
        }

        $stringEnums = [];
        foreach ($members as $member) {
            if (in_array($member, ['DateTimeImmutable', 'int', 'float', 'bool', 'array'], true) || array_key_exists($member, $this->view->dtoSchemas())) {
                continue;
            }
            if (($this->view->enumSchemas()[$member]['type'] ?? null) === 'int') {
                continue;
            }
            if (($this->view->enumSchemas()[$member]['type'] ?? null) !== 'string') {
                // A plain `string` (or anything unknown) beside the date: the string is a legitimate
                // value of its own, not this shape.
                return [];
            }
            $stringEnums[] = $member;
        }

        return $stringEnums;
    }

    /**
     * A union with an enum member — `oneOf: [$ref Palette, string, integer]` is `Palette|string|int` — takes
     * the enum case when the value is one of its members, and the scalar otherwise. Handed over as it
     * came, `"crimson"` stayed a string where the type promised `Palette`.
     *
     * The validator has already decided which branch the value matched, so `tryFrom()` on the backing
     * type is the whole decision; a value of the other scalar type is never passed to it, which under
     * strict types would be a TypeError.
     */
    public function laravelWithUnionEnumCast(string $declaredType, string $raw, string $fallback): string
    {
        $members = explode('|', str_replace('?', '', $declaredType));
        if (count($members) < 2) {
            return $fallback;
        }

        $casts = [];
        foreach ($members as $member) {
            $enumName = PhpEmission::shortClassName(trim($member));
            if (!array_key_exists($enumName, $this->view->enumSchemas())) {
                continue;
            }
            $casts[] = sprintf(
                '(%s(%s) ? %s::tryFrom(%s) : null)',
                $this->view->enumSchemas()[$enumName]['type'] === 'int' ? 'is_int' : 'is_string',
                $raw,
                $enumName,
                $raw,
            );
        }

        return $casts === [] ? $fallback : implode(' ?? ', [...$casts, $fallback]);
    }

    /**
     * The discriminator of a `oneOf` / `anyOf` written inline on the property — `Circle|Square`, no base class to
     * carry it — once `laravelDiscriminatorDispatch()` has turned it into checks per variant.
     *
     * @param SchemaProperty $property
     * @return array{propertyName: string, mapping: array<array-key, string>}|null
     */
    public function laravelInlineDiscriminator(array $property): ?array
    {
        $constraints = $property['constraints'] ?? [];
        $propertyName = $constraints['x-discriminator-property'] ?? null;
        $mapping = $constraints['x-discriminator-map'] ?? null;
        if (!is_string($propertyName) || !is_array($mapping) || array_key_exists('oneOf', $constraints) || array_key_exists('anyOf', $constraints)) {
            return null;
        }

        $classes = [];
        foreach ($mapping as $value => $class) {
            if (is_string($class)) {
                $classes[(string)$value] = $class;
            }
        }

        return $classes === [] ? null : ['propertyName' => $propertyName, 'mapping' => $classes];
    }

    /**
     * The union interfaces a class belongs to: the ones Symfony mode already computes, plus the base of
     * every discriminated union whose mapping names this class. Membership has to be declared or the
     * union-typed property that holds it rejects the value at construction.
     *
     * @return array<int, string>
     */
    public function laravelImplementedUnionInterfaces(string $className): array
    {
        $interfaces = $this->parts->implementedUnionInterfaces($className, null);

        foreach ($this->view->discriminatorSchemas() as $baseClass => $discriminator) {
            // Only a UNION base is rendered as an interface. A discriminator declared on a plain
            // `type: object` schema is a class (runtime mode gives it children that `extends` it), and
            // declaring `implements` against it is a fatal: "cannot implement … it is not an interface".
            if (!$this->laravelDiscriminatorBaseIsInterface($baseClass)) {
                continue;
            }

            if (in_array($className, array_values($discriminator['mapping']), true) && !$this->inheritance->memberIsWrittenByItsOwnDocument($className, $baseClass)) {
                $interfaces[] = $baseClass;
            }
        }

        return array_values(array_unique($interfaces));
    }

    /**
     * Whether a discriminator base is emitted as an interface: a `oneOf`/`anyOf` schema, and in Laravel
     * mode the object base of the allOf pattern too.
     */
    public function laravelDiscriminatorBaseIsInterface(string $baseClass): bool
    {
        $schema = $this->view->dtoSchemas()[$baseClass] ?? null;

        return (is_array($schema) && (array_key_exists('oneOf', $schema) || array_key_exists('anyOf', $schema)))
            || $this->propertyRules->laravelIsAllOfDiscriminatorBase($baseClass);
    }

    /**
     * What the interpreter must check for one property: its own unenforced keywords, plus — for a nested
     * DTO or a list of them — the same thing computed for the nested schema.
     *
     * A nested class carries its own `rules()`, but nobody calls it: the parent's rules only expand the
     * rule-expressible keywords into dotted paths. So without folding the nested schema in here, a
     * `contains` or a `dependentRequired` declared INSIDE a referenced schema was never enforced —
     * measured on the demo spec, where `test.tags` accepted a list missing its required member.
     *
     * Nested `required` comes along for the ride, which is exactly where it belongs: no Laravel rule can
     * say "required only if the parent has a value".
     *
     * @param SchemaProperty $property
     * @param array<int, string> $visitedClasses guards a self-referential schema
     * @param bool $ownProperty the property belongs to the class being rendered rather than to a class
     *        folded into it: only there is a `pattern` a native rule, see `laravelSchemaRuleSpec()`
     * @return array<string, mixed>
     */
    private function laravelInterpreterSchemaFor(
        array $property,
        array $visitedClasses = [],
        bool $pruneByOwnRules = true,
        bool $insideRecursiveFold = false,
        bool $ownProperty = false,
    ): array {
        $constraints = $this->laravelRestoreUnionEnumBranches(
            schema: $this->propertyRules->laravelConstraintsFor($property),
            phpType: $property['type'],
        );
        $schema = $pruneByOwnRules
            ? $this->laravelPruneRuleCoveredKeywords(schema: $constraints, property: $property, patternAsRule: $ownProperty)
            : $constraints;
        // Inside a fold no rule asserts what the PHP type pins, so the schema says it: a `$ref` to an
        // object or to a list alias carried no `type` of its own, and a discriminated member took
        // `{"toy": 7}` and `{"nums": "x"}` to hydration — a TypeError, a 500.
        if ($insideRecursiveFold) {
            $schema = $this->laravelWithPhpPinnedType(
                schema: $schema,
                phpType: $property['type'],
                nullable: ($property['schemaNullable'] ?? false) === true,
            );
        }

        $nestedClass = $this->unions->laravelDtoClass($property);
        $itemClass = $nestedClass === null ? $this->unions->laravelDtoItemClass($property) : null;
        $target = $nestedClass ?? $itemClass;

        if ($target !== null && $itemClass !== null && $this->unions->laravelIsEnumClass($target)) {
            // Inside a fold no `field.*` rule checks the items, so the members do.
            return $pruneByOwnRules && $this->propertyRules->laravelItemEnumIsRuleChecked($property)
                ? $this->laravelWithoutItemEnumKeywords($schema, $property)
                : $this->laravelWithItemEnumMembers($schema, $property, $target);
        }

        $enumClass = $this->unions->laravelBaseTypeName($property['type']);
        if ($enumClass !== null && !$pruneByOwnRules && $this->unions->laravelIsEnumClass($enumClass)) {
            return $this->laravelWithFoldedEnumMembers($schema, $property, $enumClass);
        }

        if ($target === null || $this->unions->laravelIsEnumClass($target)) {
            return $schema;
        }

        $containerKey = $this->propertyRules->laravelContainerValueKey($property);
        $local = $nestedClass !== null ? $schema : (is_array($schema[$containerKey] ?? null) ? $schema[$containerKey] : []);
        if (in_array($target, $visitedClasses, true) || ($insideRecursiveFold && $this->laravelFoldStandsFor(target: $target, local: $local))) {
            return $this->laravelCycleMarker(
                schema: $schema,
                property: $property,
                target: $target,
                valueIsClass: $nestedClass !== null,
                insideRecursiveFold: $insideRecursiveFold,
            );
        }

        $shared = $this->laravelSharedFold(
            target: $target,
            visitedClasses: $visitedClasses,
            insideRecursiveFold: $insideRecursiveFold,
            local: $local,
            valueIsClass: $nestedClass !== null,
        );
        if ($shared !== null) {
            return $this->laravelSharedFoldMarker(
                schema: $nestedClass !== null ? $shared['local'] : $schema,
                property: $property,
                target: $target,
                shared: $shared,
                valueIsClass: $nestedClass !== null,
                insideRecursiveFold: $insideRecursiveFold,
            );
        }

        $nested = $this->laravelInterpreterSchemaForClass($target, [...$visitedClasses, $target], $insideRecursiveFold);
        if ($nested === []) {
            return $schema;
        }

        return $this->laravelWithNestedFold(
            schema: $schema,
            nested: $nested,
            property: $property,
            target: $target,
            valueIsClass: $nestedClass !== null,
            insideRecursiveFold: $insideRecursiveFold,
        );
    }

    /**
     * Inside a fold no dotted rule names this field, so its enum class checks nothing before hydration
     * casts the value: `{"hue": "zzq"}` in a spelled-out union branch was a ValueError. The members are
     * the check, and null with them where the property admits it.
     *
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @return array<string, mixed>
     */
    private function laravelWithFoldedEnumMembers(array $schema, array $property, string $enumClass): array
    {
        if (array_key_exists('enum', $schema)) {
            return $schema;
        }
        $members = array_values($this->view->enumSchemas()[$enumClass]['values']);
        if ($property['nullable'] && ($property['schemaNullable'] ?? false) === true) {
            $members[] = null;
        }

        return [...$schema, 'enum' => $members];
    }

    /**
     * Whether a class met inside a fold is pointed at there and not written out once more (5.3.12): a class
     * that reaches itself has a fold of its own, and written out under every class of its cycle, a cycle of
     * three classes held nine copies. Only beside keywords the marker carries itself — the type and the null
     * — since a marker's own keywords replace the fold's, where a written-out fold is merged with them.
     *
     * @param array<array-key, mixed> $local the keywords the marker would stand beside
     */
    private function laravelFoldStandsFor(string $target, array $local): bool
    {
        if (!array_key_exists($target, $this->laravelReachableClasses($target))) {
            return false;
        }
        foreach (array_keys($local) as $keyword) {
            if (!in_array($keyword, ['type', 'nullable'], true) && !str_starts_with((string)$keyword, 'x-')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The cycle. Instead of stopping — which silently dropped every assertion below this point — leaves
     * a marker the emitted interpreter follows into the folded schema, stored once.
     *
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @param bool $valueIsClass the property holds the class itself rather than a list or map of it
     * @return array<string, mixed>
     */
    private function laravelCycleMarker(array $schema, array $property, string $target, bool $valueIsClass, bool $insideRecursiveFold): array
    {
        // Emitted unconditionally, including while this very fold is still being computed and its
        // entry is the placeholder: a marker inside the fold is how depth 2 and beyond are reached.
        // A fold that turns out empty is dropped from the map afterwards, and the emitted resolver
        // ignores a marker with nothing behind it.
        $this->laravelRecordRecursiveFold($target);

        return $valueIsClass
            ? $this->laravelWithNullableNestedMarker(
                schema: $schema,
                property: $property,
                target: $target,
                className: $target,
                insideRecursiveFold: $insideRecursiveFold,
            )
            : [...$schema, $this->propertyRules->laravelContainerValueKey($property) => $this->laravelFoldItemTyped(
                item: ['x-openapi-recurse' => $target],
                property: $property,
                className: $target,
                insideRecursiveFold: $insideRecursiveFold,
            )];
    }

    /**
     * The marker of a fold stored once and shared between its use sites, beside the property's own
     * keywords.
     *
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @param array{key: string, fold: array<string, mixed>, local: array<string, mixed>} $shared
     * @param bool $valueIsClass the property holds the class itself rather than a list or map of it
     * @return array<string, mixed>
     */
    private function laravelSharedFoldMarker(
        array $schema,
        array $property,
        string $target,
        array $shared,
        bool $valueIsClass,
        bool $insideRecursiveFold,
    ): array {
        // An empty fold checks nothing and is left out — but not the placeholder of a fold still being computed,
        // reached again through a union member's branches: without the marker the member's class was judged by
        // `{type: object}` alone, so a union picked it for a value its required key was missing from, and
        // `fromValidated()` failed on the key (a TypeError where runtime refused or built another member).
        if ($shared['fold'] === [] && !array_key_exists($shared['key'], $this->laravelFoldsInProgress)) {
            return $schema;
        }
        if ($valueIsClass) {
            return $this->laravelWithNullableNestedMarker(
                schema: $schema,
                property: $property,
                target: $shared['key'],
                className: $target,
                insideRecursiveFold: $insideRecursiveFold,
            );
        }
        $containerKey = $this->propertyRules->laravelContainerValueKey($property);
        $marked = $this->laravelFoldItemTyped(
            item: [
                ...(is_array($schema[$containerKey] ?? null) ? $schema[$containerKey] : []),
                'x-openapi-recurse' => $shared['key'],
            ],
            property: $property,
            className: $target,
            insideRecursiveFold: $insideRecursiveFold,
        );
        // A null item of `array<?Shape>`: the fold of a discriminated union asserts `type: object`,
        // which refused the null the items admit. Let through the way `laravelWithNullableNestedMarker()`
        // lets a property's: `nullable` beside a typed fold, a null branch beside a bare union.
        if ($this->propertyRules->laravelItemsNullable($property)) {
            $marked = $this->laravelFoldIsUnion($shared['fold']) ? $this->laravelUnionOrNull($marked) : [...$marked, 'nullable' => true];
        }
        $schema[$containerKey] = $marked;

        return $schema;
    }

    /**
     * The nested class's own fold merged into the property's schema: beside its keywords for a class
     * value, under the container key for a list or a map of the class.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $nested
     * @param SchemaProperty $property
     * @param bool $valueIsClass the property holds the class itself rather than a list or map of it
     * @return array<string, mixed>
     */
    private function laravelWithNestedFold(
        array $schema,
        array $nested,
        array $property,
        string $target,
        bool $valueIsClass,
        bool $insideRecursiveFold,
    ): array {
        if ($valueIsClass) {
            $merged = $this->laravelMergedFold(local: $schema, nested: $nested);
            $admitsNull = $this->laravelNestedValueAdmitsNull(
                property: $property,
                className: $target,
                insideRecursiveFold: $insideRecursiveFold,
            );
            if ($admitsNull && $this->laravelFoldIsUnion($nested)) {
                return $this->laravelUnionOrNull($merged);
            }

            // A nullable nested value must survive: `{"child": null}` is legal, and the interpreter
            // skips a null only when the schema says it may be one.
            if ($admitsNull) {
                $merged['nullable'] = true;
            }

            return $merged;
        }

        // A map's values live under `additionalProperties`, a list's under `items`. Writing `items`
        // for both put a map's value schema where the walk only looks for a LIST — `array_is_list()`
        // is false for a populated map, so every keyword folded in from the value class was skipped
        // in silence.
        $containerKey = $this->propertyRules->laravelContainerValueKey($property);
        $schema[$containerKey] = $this->laravelFoldItemTyped(
            item: array_key_exists($containerKey, $schema) && is_array($schema[$containerKey])
                ? $this->laravelMergedFold(local: $schema[$containerKey], nested: $nested)
                : $nested,
            property: $property,
            className: $target,
            insideRecursiveFold: $insideRecursiveFold,
        );

        return $schema;
    }

    /**
     * A list item or map value that is a generated object class, typed as one where no rule types it.
     * Inside a fold — a spelled-out union branch, a recursive schema — no `field.*` rule asserts the
     * item is an array, and the fold itself names no `type`: `{"pack": ["x"]}` matched a union branch
     * whose items are Teal, the union counted it, and the hydrator's closure took a string — a TypeError,
     * a 500. A null item passes where the items admit one. A union class pins nothing: its branches
     * type the value.
     *
     * @param array<string, mixed> $item
     * @param SchemaProperty $property
     * @return array<string, mixed>
     */
    private function laravelFoldItemTyped(array $item, array $property, string $className, bool $insideRecursiveFold): array
    {
        $definition = $this->view->dtoSchemas()[$className] ?? [];
        $unionClass = array_key_exists('oneOf', $definition) || array_key_exists('anyOf', $definition);
        if (!$insideRecursiveFold || array_key_exists('type', $item) || $unionClass) {
            return $item;
        }
        $typed = [...$item, 'type' => 'object'];
        if ($this->propertyRules->laravelItemsNullable($property)) {
            $typed['nullable'] = true;
        }

        return $typed;
    }

    /**
     * A property's own schema with its class's fold laid over it. The two `required` lists are joined,
     * not replaced: `{allOf: [$ref Shape], required: [paw]}` lost `paw` to Shape's own list, and a
     * payload without it passed.
     *
     * @param array<string, mixed> $local
     * @param array<string, mixed> $nested
     * @return array<string, mixed>
     */
    private function laravelMergedFold(array $local, array $nested): array
    {
        $merged = [...$local, ...$nested];
        if (is_array($local['required'] ?? null) && is_array($nested['required'] ?? null)) {
            $merged['required'] = array_values(array_unique([...$local['required'], ...$nested['required']]));
        }

        return $merged;
    }

    /**
     * A schema with the JSON type its PHP type pins spelled out where the schema names none: an object
     * for a generated class, an array of the item type for a list, an object of the value type for a
     * map, and the scalar's type. A union, an enum or `mixed` pins nothing here.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function laravelWithPhpPinnedType(array $schema, string $phpType, bool $nullable): array
    {
        foreach (['type', '$ref', 'allOf', 'anyOf', 'oneOf', 'enum', 'const', 'x-openapi-recurse'] as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                return $schema;
            }
        }
        $members = $this->unions->unionMembersBesideNull($phpType);
        if (count($members) !== 1) {
            return $schema;
        }
        $member = $members[0];
        $short = PhpEmission::shortClassName($member);
        $pinned = match (true) {
            $member === 'int' => ['type' => 'integer'],
            $member === 'float' => ['type' => 'number'],
            $member === 'string' => ['type' => 'string'],
            $member === 'bool' => ['type' => 'boolean'],
            preg_match('/^array<string, (.+)>$/s', $member, $map) === 1 => [
                'type' => 'object',
                'additionalProperties' => $this->laravelWithPhpPinnedType(
                    schema: is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties'] : [],
                    phpType: $map[1],
                    nullable: str_starts_with($map[1], '?') || str_contains($map[1], 'null'),
                ),
            ],
            preg_match('/^array<(?:int, )?(.+)>$/s', $member, $list) === 1 => [
                'type' => 'array',
                'items' => $this->laravelWithPhpPinnedType(
                    schema: is_array($schema['items'] ?? null) ? $schema['items'] : [],
                    phpType: $list[1],
                    nullable: str_starts_with($list[1], '?') || str_contains($list[1], 'null'),
                ),
            ],
            array_key_exists($short, $this->view->dtoSchemas())
                && !array_key_exists('oneOf', $this->view->dtoSchemas()[$short])
                && !array_key_exists('anyOf', $this->view->dtoSchemas()[$short]) => ['type' => 'object'],
            default => [],
        };
        if ($pinned === []) {
            return $schema;
        }
        if ($nullable) {
            $pinned['nullable'] = true;
        }

        return [...$schema, ...$pinned];
    }

    /**
     * The container schema with what `Rule::enum()` on `field.*` already checks taken out of its items.
     *
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @return array<string, mixed>
     */
    private function laravelWithoutItemEnumKeywords(array $schema, array $property): array
    {
        $key = $this->propertyRules->laravelContainerValueKey($property);
        if (!is_array($schema[$key] ?? null)) {
            return $schema;
        }

        $kept = [];
        foreach ($schema[$key] as $keyword => $value) {
            if (!in_array($keyword, ['type', 'enum', 'nullable'], true)) {
                $kept[$keyword] = $value;
            }
        }

        $pruned = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword !== $key) {
                $pruned[$keyword] = $value;
            } elseif ($kept !== []) {
                $pruned[$keyword] = $kept;
            }
        }

        return $pruned;
    }

    /**
     * The members of an enum-valued container's items, for the interpreter. A local `$ref` arrives here
     * already resolved, members included; one into ANOTHER file does not, and there was no rule on
     * `field.*` either — so `["bad"]` passed validation and `fromValidated()` died on `Enum::from()`, a
     * 500. The generated enum knows its members, wherever its schema lives.
     *
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @return array<string, mixed>
     */
    private function laravelWithItemEnumMembers(array $schema, array $property, string $enumClass): array
    {
        $key = $this->propertyRules->laravelContainerValueKey($property);
        $items = is_array($schema[$key] ?? null) ? $schema[$key] : [];
        if (array_key_exists('enum', $items)) {
            return $schema;
        }

        $members = array_values($this->view->enumSchemas()[$enumClass]['values']);
        if ($this->propertyRules->laravelItemsNullable($property)) {
            $members[] = null;
        }
        $schema[$key] = [...$items, 'enum' => $members];

        return $schema;
    }

    /**
     * The recursion marker for a nested-object property, carrying the nullability the folded schema
     * cannot know about.
     *
     * @param array<string, mixed> $schema
     * @param SchemaProperty $property
     * @param string $target the fold the marker points at
     * @param string $className the class behind that fold
     * @return array<string, mixed>
     */
    private function laravelWithNullableNestedMarker(
        array $schema,
        array $property,
        string $target,
        string $className,
        bool $insideRecursiveFold = false,
    ): array {
        $marked = [...$schema, 'x-openapi-recurse' => $target];
        $admitsNull = $this->laravelNestedValueAdmitsNull(
            property: $property,
            className: $className,
            insideRecursiveFold: $insideRecursiveFold,
        );
        if ($admitsNull && $this->laravelFoldIsUnion($this->laravelRecursiveFolds[$target] ?? [])) {
            return $this->laravelUnionOrNull($marked);
        }
        if ($admitsNull) {
            $marked['nullable'] = true;
        }

        return $marked;
    }

    /**
     * Whether the interpreter may let a `null` through for a nested class. For an object class, whenever
     * the PHP property is nullable — an optional one included: its `array` rule already refuses the
     * null, and the permission only keeps the interpreter from repeating that. A union class has no such
     * rule — it may hold a scalar — so the interpreter is the only thing that refuses `null` there, and
     * only the SCHEMA may allow it: an optional non-nullable union property took `null` (the dispatch
     * of a discriminated union skipped it, a bare union got a `null` branch) and built nothing.
     *
     * @param SchemaProperty $property
     */
    private function laravelNestedValueAdmitsNull(array $property, string $className, bool $insideRecursiveFold = false): bool
    {
        $definition = $this->view->dtoSchemas()[$className] ?? [];
        // Inside a fold there is no `array` rule to refuse the null either: only the schema may allow it.
        if ($insideRecursiveFold || array_key_exists('oneOf', $definition) || array_key_exists('anyOf', $definition)) {
            return ($property['schemaNullable'] ?? $property['nullable']) === true;
        }

        return $property['nullable'] === true || !$this->unions->propertyIsRequiredOnInput($property);
    }

    /**
     * Whether a folded class is a bare `oneOf` / `anyOf`. The interpreter reads `nullable` beside a
     * `type` only; a union check counts its own branches and ignores the flag beside it.
     *
     * @param array<string, mixed> $fold
     */
    private function laravelFoldIsUnion(array $fold): bool
    {
        return is_array($fold['oneOf'] ?? null) || is_array($fold['anyOf'] ?? null);
    }

    /**
     * A NULLABLE property whose class folds to a union, as one more branch beside it. With `nullable`
     * beside the union, `{"pet": null}` was refused with "does not match any oneOf branch" in a
     * property that every other mode lets be null. An optional property that is not nullable keeps
     * the union alone, so its null is still refused — no rule beside a union of objects does that.
     *
     * @param array<string, mixed> $union
     * @return array<string, mixed>
     */
    private function laravelUnionOrNull(array $union): array
    {
        return ['anyOf' => [['type' => 'null'], $union]];
    }

    /**
     * A schema holding a reference to a class that reaches itself, as the marker pointing at its fold: the
     * schema's own keywords beside it, the object type the fold leaves to the rules, and the null the
     * reference or its target admits. Null for a reference to anything but an emitted class.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    private function laravelRecursionMarked(string $ref, array $schema, bool $recordsFold = true): ?array
    {
        $className = $this->references->schemaRefToClassName($ref, $this->view->extraction()->constraintSourceFile ?? $this->view->rootSpecFile());
        $definition = $this->view->dtoSchemas()[$className] ?? null;
        if (!is_array($definition) || array_key_exists($className, $this->view->enumSchemas())) {
            return null;
        }
        if ($recordsFold) {
            $this->laravelRecordRecursiveFold($className);
        }

        $types = is_array($definition['type'] ?? null) ? $definition['type'] : [$definition['type'] ?? null];
        $admitsNull = ($schema['nullable'] ?? false) === true
            || ($definition['nullable'] ?? false) === true
            || in_array('null', $types, true);
        $beside = array_diff_key($schema, ['$ref' => true, 'nullable' => true, 'x-opg-nullable' => true]);
        if ($this->laravelFoldIsUnion($definition)) {
            $marker = [...$beside, 'x-openapi-recurse' => $className];

            return $admitsNull ? $this->laravelUnionOrNull($marker) : $marker;
        }

        return [
            ...$beside,
            'type' => 'object',
            'x-openapi-recurse' => $className,
            ...($admitsNull ? ['nullable' => true] : []),
        ];
    }

    /**
     * Folds a self-referential class once, so a marker has something to point at.
     *
     * The placeholder is registered BEFORE the fold is computed: folding re-enters this very class, and
     * the marker branch has to find the key already there or it would recurse without end.
     */
    private function laravelRecordRecursiveFold(string $className): void
    {
        if (array_key_exists($className, $this->laravelRecursiveFolds)) {
            $this->laravelFoldMet($className);

            return;
        }

        $this->laravelFoldPlaceholder($className);
        $this->laravelComputeFold(key: $className, target: $className, insideRecursiveFold: true);
    }

    /**
     * A discriminated union component, folded for the interpreter the way its hydrator reads it: by
     * the variant the discriminator value names. The bare `oneOf` the fold used to carry knew nothing of
     * the discriminator — the branches are inlined by then, so the `$ref`s the property-level dispatch
     * keys on are gone — and a value the mapping does not name, or a cat's fields under `"kind": "Dog"`,
     * passed validation and broke the `match` in `fromValidated()`: a 500.
     *
     * The mapping is the class's own, the implicit one included, so a document that writes none is
     * dispatched by schema name exactly as the hydrator does. laravel-data too since 2.15.153: its morph
     * base builds the member the tag names, so members that overlap apart from the tag were refused
     * there as matching twice.
     *
     * @param array<string, mixed> $definition the union component as the document declared it
     * @param array<string, mixed> $extracted the fold built branch by branch
     * @return array<string, mixed>|null null when the fold stays branch by branch
     */
    private function laravelDispatchedUnionFold(string $className, array $definition, array $extracted): ?array
    {
        $mapping = $this->view->discriminatorSchemas()[$className]['mapping'] ?? [];
        $variants = $definition['oneOf'] ?? null;
        $branches = $extracted['oneOf'] ?? null;
        if ($mapping === [] || !is_array($variants) || !is_array($branches)) {
            return null;
        }

        $dispatched = $this->constraints->laravelDiscriminatorDispatch(
            variants: $variants,
            branchConstraints: array_values($branches),
            propertyName: $this->view->discriminatorSchemas()[$className]['propertyName'],
            classMap: $mapping,
        );
        if ($dispatched === null) {
            return null;
        }

        $rest = [];
        foreach ($extracted as $keyword => $value) {
            if (!in_array($keyword, ['oneOf', 'x-discriminator-property', 'x-discriminator-php-property', 'x-discriminator-map'], true)) {
                $rest[$keyword] = $value;
            }
        }

        return [...$rest, ...$dispatched];
    }

    /**
     * The object schema the interpreter needs for a generated class: only the properties that still have
     * something unenforced, plus the required list.
     *
     * @param array<int, string> $visitedClasses
     * @return array<string, mixed>
     */
    private function laravelInterpreterSchemaForClass(
        string $className,
        array $visitedClasses,
        bool $insideRecursiveFold = false,
    ): array {
        if ($this->propertyRules->laravelIsAllOfDiscriminatorBase($className)) {
            return $this->laravelAllOfDiscriminatorConstraints($className, $visitedClasses);
        }

        $definition = $this->view->dtoSchemas()[$className] ?? [];
        if (array_key_exists('oneOf', $definition) || array_key_exists('anyOf', $definition)) {
            // Dotted rules cannot select a union member. Keep each branch's complete schema,
            // including its enum, required keys and closed-object constraints, in the interpreter.
            $extracted = $this->shapes->withConstraintSourceOf(
                className: $className,
                extraction: fn(): array => $this->constraints->extractValidationConstraints($this->nested->inlineNestedContainerValidation(
                    schema: $definition,
                    belowMaterialization: true,
                )),
            );

            return $this->laravelDispatchedUnionFold($className, $definition, $extracted) ?? $extracted;
        }

        $properties = [];
        $required = [];

        foreach ($this->types->getSchemaProperties($className) as $property) {
            if ($this->unions->propertyIsRequiredOnInput($property)) {
                $required[] = $property['openApiName'];
            }

            // Inside a fold there are no dotted rules at any depth — `laravelNestedRules()` cannot expand
            // a cycle — so nothing may be pruned on their behalf. That is exactly what left a `minimum`
            // inside a recursive schema enforced by nobody.
            $nested = $this->laravelInterpreterSchemaFor(
                property: $property,
                visitedClasses: $visitedClasses,
                pruneByOwnRules: !$insideRecursiveFold,
                insideRecursiveFold: $insideRecursiveFold,
            );
            if ($nested !== []) {
                $properties[$property['openApiName']] = $nested;
            }
        }

        // The class's object-wide keywords travel with it, exactly as the root class carries them in its
        // object slot. Without them a `$ref` one level down kept only its properties: the class validated
        // on its own refused an undeclared key, a fifth property past `maxProperties` or a missing
        // `dependentRequired` partner, and the same class reached through a property accepted all three
        // — the undeclared key then vanished on hydration.
        $objectLevel = $this->laravelObjectLevelConstraints(className: $className, folded: $insideRecursiveFold);

        // No `type` here: the rules already assert `array` for the property, and repeating it would
        // report one mistake twice — and would reject a NULLABLE nested value outright. Inside a fold there
        // are no rules, and Laravel's `array` takes a list anyway: without `type` a JSON array passed for
        // the class — `required` and `properties` say nothing of a list — and `fromValidated()` built the
        // class of it, a `TypeError` for the missing key (5.3.8). A null the site admits is said beside the
        // marker, as `nullable` or a null branch, so the fold may pin `object`.
        $schema = $insideRecursiveFold ? ['type' => 'object'] : [];
        if ($properties === [] && $required === [] && $objectLevel === []) {
            return $schema;
        }

        foreach ($objectLevel as $keyword => $value) {
            if ($keyword !== 'properties') {
                $schema[$keyword] = $value;
            }
        }
        // A closed class lists every declared name with an empty schema, so the interpreter knows what
        // is not additional; a name that also carries constraints of its own keeps them.
        $declaredNames = is_array($objectLevel['properties'] ?? null) ? $objectLevel['properties'] : [];
        $properties += $declaredNames;
        if ($properties !== []) {
            $schema['properties'] = $properties;
        }
        // The object slot's `required` names what the class does not declare; the declared ones join it.
        $required = [...$required, ...(is_array($objectLevel['required'] ?? null) ? $objectLevel['required'] : [])];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * A value typed with an allOf base is one of its variants, chosen by the discriminator. The dotted
     * rules only know the base's own properties, so each variant's complete schema goes to the
     * interpreter behind an `if` on its discriminator value — a `oneOf` of the variants would match
     * twice wherever two of them accept the same payload.
     *
     * A discriminator value the mapping does not name is refused here unless the base's property lists
     * its members itself, in which case the rules already say so; past this point it reached the
     * hydrator's `match` and came out as a 500.
     *
     * @param array<int, string> $visitedClasses
     * @return array<string, mixed>
     */
    private function laravelAllOfDiscriminatorConstraints(string $className, array $visitedClasses): array
    {
        $discriminator = $this->view->discriminatorSchemas()[$className];
        $propertyName = $discriminator['propertyName'];

        $branches = [];
        foreach ($discriminator['mapping'] as $value => $variant) {
            // Built from the variant's CLASS, not by inlining its definition: a variant declared in
            // another file names its own neighbours relative to that file, and inlining resolved them
            // against the root document — `'other.yml#/…'` landed on a different file of the same name.
            $variantSchema = in_array($variant, $visitedClasses, true)
                ? []
                : $this->laravelInterpreterSchemaForClass(
                    className: $variant,
                    visitedClasses: [...$visitedClasses, $variant],
                    insideRecursiveFold: true,
                );
            if ($variantSchema === []) {
                continue;
            }
            $branches[] = [
                'if' => ['properties' => [$propertyName => ['const' => $value]], 'required' => [$propertyName]],
                'then' => $variantSchema,
            ];
        }

        $schema = $branches === [] ? [] : ['allOf' => $branches];
        $baseProperty = $this->view->dtoSchemas()[$className]['properties'][$propertyName] ?? null;
        if (!is_array($baseProperty) || !array_key_exists('enum', $baseProperty)) {
            $schema['properties'] = [$propertyName => ['enum' => $this->unions->discriminatorValuesOf(
                className: $className,
                tag: $propertyName,
                mapping: $discriminator['mapping'],
            )]];
        }

        return $schema;
    }

    /**
     * The paths of list-or-map values below a property (see `holdsJsonObjectAsList()`): the property
     * itself, or one in a nested class or a list or map of them. Decoded, `{}` and `{"0": 1}` sent there
     * are the PHP lists a JSON array is; `withValidator()` puts the object back from the raw body, and
     * `fromValidated()` notes it for `toArray()`.
     *
     * @param SchemaProperty $property
     * @param list<string> $visitedClasses guards a self-referential schema
     * @return list<string>
     */
    public function laravelListOrMapPaths(array $property, string $prefix, array $visitedClasses, int $depth): array
    {
        $segment = $this->propertyRules->laravelPathSegment($property['openApiName']);
        $path = $prefix === '' ? $segment : $prefix . '.' . $segment;
        if ($this->parts->holdsJsonObjectAsList($property)) {
            return [$path];
        }

        $nestedClass = $this->unions->laravelDtoClass($property);
        $itemClass = $this->unions->laravelDtoItemClass($property);
        $recurseClass = $nestedClass ?? ($itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass) ? $itemClass : null);
        if ($recurseClass === null || in_array($recurseClass, $visitedClasses, true) || $depth > LaravelPropertyRules::LARAVEL_SHAPE_PATH_DEPTH) {
            return [];
        }

        $paths = [];
        foreach ($this->types->getSchemaProperties($recurseClass) as $childProperty) {
            $childPaths = $this->laravelListOrMapPaths(
                property: $childProperty,
                prefix: $nestedClass !== null ? $path : $path . '.*',
                visitedClasses: [...$visitedClasses, $recurseClass],
                depth: $depth + 1,
            );
            foreach ($childPaths as $childPath) {
                $paths[] = $childPath;
            }
        }

        return $paths;
    }

    /**
     * The class of a `Lime|array` union whose document also admits an object the class may refuse —
     * `anyOf: [{$ref: Lime}, {type: object}]`. Any array with keys used to be built into the class, and
     * `{"any": 1}`, valid as the free-form member, died in the constructor: a 500. Such a union builds
     * the class only from a value the class's own schema accepts (see `laravelClassMatchCondition()`).
     *
     * @param SchemaProperty $property
     */
    private function laravelUnionClassBesideFreeFormObject(array $property): ?string
    {
        $class = $this->parts->unionClassBesideScalars($property['type']);
        if ($class === null || !$this->parts->unionHasArrayMember($property['type'])) {
            return null;
        }

        // The class member is a `$ref`, or already inlined as one of the object-admitting members — so
        // without a `$ref` it takes two of those for one to be free-form.
        $constraints = $property['constraints'] ?? [];
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $members = $constraints[$keyword] ?? null;
            if (!is_array($members)) {
                continue;
            }
            $classReferenced = false;
            $objectMembers = 0;
            foreach ($this->laravelUnionMembersFlattened($members) as $member) {
                if (array_key_exists('$ref', $member)) {
                    $classReferenced = true;

                    continue;
                }
                $types = $this->parts->admittedJsonTypes($member);
                if ($types === null || in_array('object', $types, true)) {
                    $objectMembers++;
                }
            }
            if ($objectMembers >= ($classReferenced ? 1 : 2)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The members of a union, with a member that is itself only a union (`oneOf: [{oneOf: [A, B]},
     * {type: null}]`, a nullable wrapper around the real one) replaced by ITS members. Counted at the top
     * alone, the wrapper was one object member, the free-form `{type: object, required: [gecko]}` inside
     * it went unseen, and every object was built into the class beside it — `{"gecko": 1}` died in the
     * constructor for the `crane` the class requires.
     *
     * @param array<mixed> $members
     * @return list<array<mixed>>
     */
    private function laravelUnionMembersFlattened(array $members, int $depth = 0): array
    {
        $flattened = [];
        foreach ($members as $member) {
            if (!is_array($member)) {
                continue;
            }
            $nested = $member['oneOf'] ?? $member['anyOf'] ?? null;
            if (
                $depth < 8
                && is_array($nested)
                && !array_key_exists('$ref', $member)
                // `type: object` beside the union says no more than its object members do (5.3.4: `{oneOf: [{properties},
                // {type: object}], type: object}` hid the free-form one, and every object was built into the class).
                && (!array_key_exists('type', $member) || in_array('object', (array)$member['type'], true))
                && !array_key_exists('properties', $member)
            ) {
                $flattened = [...$flattened, ...$this->laravelUnionMembersFlattened($nested, $depth + 1)];

                continue;
            }
            $flattened[] = $member;
        }

        return $flattened;
    }

    /**
     * The PHP condition, beside the "array with keys" test, under which `$valueAccess` is built into
     * the union's class; `null` where every such array is the class.
     *
     * @param SchemaProperty $property
     */
    public function laravelClassMatchCondition(array $property, string $valueAccess): ?string
    {
        $class = $this->laravelUnionClassBesideFreeFormObject($property);

        // Through the member condition, which records the fold it points at — or says `true` where the fold checks
        // nothing: written directly, the pointer named a fold never stored, an undefined constant (5.3.4).
        return $class === null ? null : $this->laravelUnionMemberMatchCondition($class, $valueAccess);
    }

    /**
     * The PHP condition under which `$valueAccess` is a JSON object one of the classes of such a union
     * may be built from: an array, and beside a list member one with keys.
     */
    public function laravelUnionClassesObjectCondition(string $phpType, string $valueAccess): string
    {
        return $this->parts->unionHasArrayMember($phpType)
            ? sprintf('is_array(%1$s) && !array_is_list(%1$s)', $valueAccess)
            : sprintf('is_array(%s)', $valueAccess);
    }

    /**
     * The PHP condition under which `$valueAccess` matches the folded schema of one member of a union of
     * classes (see `laravelUndiscriminatedUnionClasses()`); its fold is recorded by
     * `laravelInterpreterConstraints()`.
     */
    public function laravelUnionMemberMatchCondition(string $className, string $valueAccess): string
    {
        // A member whose fold checks nothing (`{properties: {z: true}}`) takes every object; it is never
        // written among the folds, so pointing at it was an undefined constant (5.3.4).
        $this->laravelRecordRecursiveFold($className);
        if (($this->laravelRecursiveFolds[$className] ?? null) === []) {
            return 'true';
        }

        // `validated()` holds every `{}` as `[]`: the member is matched as the data reads and with each `[]` read as
        // `{}` (`openApiEmptyArraysAsObjects()`) — read as a list alone, `{}` failed the member's `not: {type: array}`
        // and was built as the next member, a crash (5.3.4).
        $fold = sprintf("['x-openapi-recurse' => %s]", $this->emission->phpStringLiteral($className));

        return sprintf(
            "(self::validateOpenApiNode(%1\$s, %2\$s, '', 0) === [] || self::validateOpenApiNode(self::openApiEmptyArraysAsObjects(%1\$s), %2\$s, '', 0) === [] || self::openApiMatchesWithMapsAsObjects(%1\$s, %2\$s))",
            $valueAccess,
            $fold,
        );
    }

    /**
     * The conditions tried before the members of a property's union are by their own schemas: the tag of a
     * discriminated branch names the class ({@see UnionModel::laravelDiscriminatorTagsByClass()}), and the class
     * takes the value. An object no tag names is left to {@see laravelUnionMemberMatchCondition()}.
     *
     * @param SchemaProperty $property
     * @param list<string> $classNames
     * @return array<string, string> class => condition
     */
    public function laravelTaggedMemberConditions(array $property, array $classNames, string $valueAccess): array
    {
        $tagsByClass = $this->unions->laravelDiscriminatorTagsByClass($property);
        $conditions = [];
        foreach ($classNames as $className) {
            $tagged = $tagsByClass[PhpEmission::shortClassName($className)] ?? null;
            if ($tagged === null) {
                continue;
            }
            $conditions[$className] = sprintf(
                '(in_array(%s[%s] ?? null, [%s], true) && %s)',
                $valueAccess,
                $this->emission->phpStringLiteral($tagged['propertyName']),
                implode(', ', array_map($this->emission->phpStringLiteral(...), $tagged['tags'])),
                $this->laravelUnionMemberMatchCondition($className, $valueAccess),
            );
        }

        return $conditions;
    }

    /**
     * A nested class's fold, stored once in `OPENAPI_RECURSIVE_SCHEMAS` and pointed at, where written
     * out it was repeated under every path that reaches the class — exponentially, for classes that
     * reach one another along several paths. The pointer is the one cycles already use.
     *
     * Only where the fold cannot depend on the path: a class that reaches back to one ABOVE it folds
     * that one into a cycle marker, and a fold computed elsewhere would expand it instead. And only where
     * the marker means the same: its local keywords win over the stored ones, a written-out fold won over
     * the local ones, so a keyword in both keeps the written-out form.
     *
     * Beside a class value that form is said by the marker too (5.4.0): the local keywords the fold also
     * holds are left to the fold, and the two `required` lists stand joined beside it. Refused instead, the
     * fold of an inline object was written out under its parent, and that one under its own: a chain of N
     * inline objects whose leaf keeps a check the rules leave over wrote N^3 bytes, classes too big to load.
     *
     * @param array<int, string> $visitedClasses
     * @param array<string, mixed> $local the keywords the marker sits beside
     * @param bool $valueIsClass the property holds the class itself rather than a list or map of it
     * @return array{key: string, fold: array<string, mixed>, local: array<string, mixed>}|null `local`: the
     *     keywords left beside the marker
     */
    private function laravelSharedFold(string $target, array $visitedClasses, bool $insideRecursiveFold, array $local, bool $valueIsClass): ?array
    {
        if (array_intersect_key(array_flip($visitedClasses), $this->laravelReachableClasses($target)) !== []) {
            return null;
        }

        // Inside a recursive fold nothing is pruned, which is what a cycle's own fold is: the same entry.
        $key = $insideRecursiveFold ? $target : $target . '@rules';
        if (array_key_exists($key, $this->laravelRecursiveFolds)) {
            $this->laravelFoldMet($key);
        } else {
            $this->laravelComputeSharedFold(key: $key, target: $target, insideRecursiveFold: $insideRecursiveFold);
        }
        $fold = $this->laravelRecursiveFolds[$key];
        if (array_intersect_key($fold, $local) === []) {
            return ['key' => $key, 'fold' => $fold, 'local' => $local];
        }
        if (!$valueIsClass || $fold === []) {
            return null;
        }

        // What `laravelMergedFold()` makes of the two, as the keywords the resolved marker lays over the fold.
        $beside = [];
        foreach ($local as $keyword => $value) {
            if ($keyword === 'required' && is_array($value) && is_array($fold['required'] ?? null)) {
                $beside['required'] = array_values(array_unique([...$value, ...$fold['required']]));
            } elseif (!array_key_exists($keyword, $fold)) {
                $beside[$keyword] = $value;
            }
        }

        return ['key' => $key, 'fold' => $fold, 'local' => $beside];
    }

    /**
     * Records the shared fold `$key`: from the run's memo where its computation was kept, else computed and
     * kept when it met nothing recorded before it.
     */
    private function laravelComputeSharedFold(string $key, string $target, bool $insideRecursiveFold): void
    {
        // Only where nothing outside the fold can reach into it: no extraction underway whose budgets it would
        // spend, no unmaterialized root it would read, and folds being collected for a class. The source file
        // in force resolves what a class of no file of its own refers to: kept apart per file.
        $memoizable = $this->collectingInterpreterConstraints
            && $this->laravelFoldTrackingSuspended === 0
            && $this->view->extraction()->extractionsUnderway === 0
            && !$this->view->extraction()->constraintRootUnmaterialized;
        $memoKey = $this->laravelSharedFoldMemoKey($key);
        $memo = $memoizable ? $this->laravelSharedFoldMemo[$memoKey] ?? null : null;
        if ($memo !== null) {
            foreach ($memo['closure'] as $closureKey => $closureFold) {
                if (!array_key_exists($closureKey, $this->laravelRecursiveFolds)) {
                    $this->laravelFoldPlaceholder($closureKey);
                    $this->laravelRecursiveFolds[$closureKey] = $closureFold;
                }
            }
            $this->laravelFoldPlaceholder($key);
            $this->laravelRecursiveFolds[$key] = $memo['fold'];
            $this->laravelFoldFramesNote(array_keys($memo['closure']));

            return;
        }

        if (!$memoizable) {
            $this->laravelFoldPlaceholder($key);
            $this->laravelComputeFold(key: $key, target: $target, insideRecursiveFold: $insideRecursiveFold);

            return;
        }

        $this->laravelFoldFrames[] = ['start' => $this->laravelNextFoldOrdinal, 'closure' => [], 'external' => []];
        try {
            $this->laravelFoldPlaceholder($key);
            $this->laravelComputeFold(key: $key, target: $target, insideRecursiveFold: $insideRecursiveFold);
        } finally {
            $frame = array_pop($this->laravelFoldFrames) ?? ['start' => 0, 'closure' => [], 'external' => [$key => true]];
        }
        $this->laravelFoldFrameClosed(frame: $frame, key: $key, memoKey: $memoKey);
    }

    /**
     * A computed shared fold kept, where it met nothing recorded before it, and what it recorded or met
     * handed to the fold around it.
     *
     * @param array{start: int, closure: array<string, true>, external: array<string, true>} $frame
     */
    private function laravelFoldFrameClosed(array $frame, string $key, string $memoKey): void
    {
        $closure = [];
        foreach (array_keys($frame['closure']) as $closureKey) {
            if (!array_key_exists($closureKey, $this->laravelRecursiveFolds)) {
                $frame['external'][$closureKey] = true;
                continue;
            }
            if ($closureKey !== $key) {
                $closure[$closureKey] = $this->laravelRecursiveFolds[$closureKey];
            }
        }
        if ($frame['external'] === []) {
            $this->laravelSharedFoldMemo[$memoKey] = ['fold' => $this->laravelRecursiveFolds[$key], 'closure' => $closure];
        }

        $parent = array_key_last($this->laravelFoldFrames);
        if ($parent === null) {
            return;
        }
        $this->laravelFoldFrames[$parent]['closure'] += $frame['closure'];
        foreach (array_keys($frame['external']) as $externalKey) {
            if (($this->laravelFoldOrdinals[$externalKey] ?? -1) < $this->laravelFoldFrames[$parent]['start']) {
                $this->laravelFoldFrames[$parent]['external'][$externalKey] = true;
            }
        }
    }

    /**
     * The fold `$key` computed over its placeholder, marked in progress while it is: reached again through a union
     * member's branches, the placeholder `[]` is a fold not known yet, never one that checks nothing
     * (`laravelSharedFoldMarker()`). A fold that meets one in progress above it meets a fold recorded before its
     * frame began, so it is never kept in `laravelSharedFoldMemo` nor replayed.
     */
    private function laravelComputeFold(string $key, string $target, bool $insideRecursiveFold): void
    {
        $this->laravelFoldsInProgress[$key] = true;
        try {
            $this->laravelRecursiveFolds[$key] = $this->laravelInterpreterSchemaForClass(
                className: $target,
                visitedClasses: [$target],
                insideRecursiveFold: $insideRecursiveFold,
            );
        } finally {
            $this->laravelFoldsInProgress = array_diff_key($this->laravelFoldsInProgress, [$key => true]);
        }
    }

    /** A shared fold's key in `laravelSharedFoldMemo`: the source file in force resolves what it refers to. */
    private function laravelSharedFoldMemoKey(string $key): string
    {
        return $key . "\0" . ($this->view->extraction()->constraintSourceFile ?? '');
    }

    /** A fold about to be computed, recorded first so the computation re-entering it finds it. */
    private function laravelFoldPlaceholder(string $key): void
    {
        $this->laravelFoldRequests++;
        $this->laravelRecursiveFolds[$key] = [];
        if ($this->laravelFoldTrackingSuspended > 0) {
            return;
        }
        $this->laravelFoldOrdinals[$key] = $this->laravelNextFoldOrdinal++;
        $this->laravelFoldFramesNote([$key]);
    }

    /** A fold met already recorded: the computation around depends on it. */
    private function laravelFoldMet(string $key): void
    {
        $this->laravelFoldRequests++;
        $top = array_key_last($this->laravelFoldFrames);
        if ($top === null || $this->laravelFoldTrackingSuspended > 0) {
            return;
        }
        // One still being computed is met as its placeholder, whatever the memo holds for it: a fold around that
        // marks it so (`laravelSharedFoldMarker()`) depends on the moment, never kept as if it met the memo's fold.
        $memo = array_key_exists($key, $this->laravelFoldsInProgress)
            ? null
            : $this->laravelSharedFoldMemo[$this->laravelSharedFoldMemoKey($key)] ?? null;
        if ($memo !== null) {
            $this->laravelFoldFramesNote([$key, ...array_keys($memo['closure'])]);

            return;
        }
        $this->laravelFoldFramesNote([$key]);
        if (($this->laravelFoldOrdinals[$key] ?? -1) < $this->laravelFoldFrames[$top]['start']) {
            $this->laravelFoldFrames[$top]['external'][$key] = true;
        }
    }

    /**
     * @param list<string> $keys
     */
    private function laravelFoldFramesNote(array $keys): void
    {
        $top = array_key_last($this->laravelFoldFrames);
        if ($top === null || $this->laravelFoldTrackingSuspended > 0) {
            return;
        }
        foreach ($keys as $key) {
            $this->laravelFoldFrames[$top]['closure'][$key] = true;
        }
    }

    /**
     * Every class a class's fold can reach — through its properties, list items and map values, and an
     * allOf base's variants — itself excluded unless a cycle leads back to it.
     *
     * @return array<string, true>
     */
    public function laravelReachableClasses(string $className): array
    {
        if (array_key_exists($className, $this->laravelReachableCache)) {
            return $this->laravelReachableCache[$className];
        }

        // A question, not part of the class being rendered: the properties it reads are extracted on the way,
        // and that recorded folds for the class in hand, spent the inlining count and the spelled-out branches
        // of the extraction it interrupted. Cached, it did so only for whichever class asked first, and a fold
        // came out one way or the other depending on the order the document lists its components (5.3.9).
        $foldsBefore = $this->laravelRecursiveFolds;
        $spelledOutBefore = $this->view->extraction()->spelledOutBranches;
        $this->laravelFoldTrackingSuspended++;
        try {
            return $this->laravelReachableCache[$className] = $this->nested->withInliningCountKept(
                fn(): array => $this->laravelReachableClassesOf($className),
            );
        } finally {
            $this->laravelFoldTrackingSuspended--;
            $this->laravelRecursiveFolds = $foldsBefore;
            $this->view->extraction()->spelledOutBranches = $spelledOutBefore;
        }
    }

    /**
     * @return array<string, true>
     */
    private function laravelReachableClassesOf(string $className): array
    {
        $reached = [];
        $queue = [$className];
        while ($queue !== []) {
            $current = array_pop($queue);
            $next = [];
            if ($this->propertyRules->laravelIsAllOfDiscriminatorBase($current)) {
                foreach ($this->view->discriminatorSchemas()[$current]['mapping'] as $variant) {
                    $next[] = $variant;
                }
            }
            foreach ($this->types->getSchemaProperties($current) as $property) {
                $target = $this->unions->laravelDtoClass($property) ?? $this->unions->laravelDtoItemClass($property);
                if ($target !== null && !$this->unions->laravelIsEnumClass($target)) {
                    $next[] = $target;
                }
            }
            foreach ($next as $class) {
                if (!array_key_exists($class, $reached)) {
                    $reached[$class] = true;
                    $queue[] = $class;
                }
            }
        }

        return $reached;
    }

    /**
     * Whether `withValidator()` has to tell an EMPTY JSON object from an empty JSON array.
     *
     * Decoded, `{}` and `[]` are one PHP array, so a list rule took `{"ant": {}}` and the `array` member
     * of `oneOf: [{type: object, required: [zebu]}, {type: array}]` took `{"bee": {}}`. The raw body
     * still says which it was: a `list` rule anywhere the class reaches, or an `array` type the
     * interpreter judges, is where the answer matters. A parameter class reads no JSON body.
     *
     * @param array<string, mixed> $interpreterConstraints
     * @param array<string, mixed> $recursiveSchemas
     */
    public function laravelReadsEmptyContainers(string $className, array $interpreterConstraints, array $recursiveSchemas): bool
    {
        if (array_key_exists($className, $this->view->parameterPayloadClasses())) {
            return false;
        }

        return $this->laravelSchemaNamesArrayType($interpreterConstraints)
            || $this->laravelSchemaNamesArrayType($recursiveSchemas)
            || $this->laravelReachesListRule($className);
    }

    /**
     * Whether a list rule is written for the class or for any class its rules reach.
     */
    private function laravelReachesListRule(string $className): bool
    {
        foreach ([$className, ...array_keys($this->laravelReachableClasses($className))] as $class) {
            if ($this->laravelWritesListRule($class)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a list rule is written for a property of the class itself; asked once per class and run. */
    private function laravelWritesListRule(string $className): bool
    {
        if (array_key_exists($className, $this->laravelListRuleWriters)) {
            return $this->laravelListRuleWriters[$className];
        }
        foreach ($this->types->getSchemaProperties($className) as $property) {
            $ruleSets = [
                $this->propertyRules->laravelRulesForProperty($property, false),
                ...array_values($this->propertyRules->laravelItemRulesForProperty($property)),
            ];
            foreach ($ruleSets as $rules) {
                if (in_array("'list'", $rules, true)) {
                    return $this->laravelListRuleWriters[$className] = true;
                }
            }
        }

        return $this->laravelListRuleWriters[$className] = false;
    }

    /**
     * Whether a `type: array` (alone or in a type list) appears anywhere in a constraint tree.
     */
    private function laravelSchemaNamesArrayType(mixed $schema): bool
    {
        if (!is_array($schema)) {
            return false;
        }
        $type = $schema['type'] ?? null;
        if ($type === 'array' || (is_array($type) && in_array('array', $type, true))) {
            return true;
        }
        foreach ($schema as $value) {
            if ($this->laravelSchemaNamesArrayType($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The schema a `$ref` union branch names, for the interpreter: an enum as its members, an object
     * as its class's checks. Resolved by class name — the branch may sit in another file, whose
     * relative references mean nothing against the root document. Anything else stays unspelled,
     * and the union is left to the rules as before.
     *
     * @return array<string, mixed>
     */
    public function laravelSpelledOutRefBranch(string $ref): array
    {
        $className = $this->references->schemaRefToClassName($ref, $this->view->extraction()->constraintSourceFile ?? $this->view->rootSpecFile());
        if (array_key_exists($className, $this->view->enumSchemas())) {
            return [
                'type' => $this->view->enumSchemas()[$className]['type'] === 'int' ? 'integer' : 'string',
                'enum' => array_values($this->view->enumSchemas()[$className]['values']),
            ];
        }
        if (!array_key_exists($className, $this->view->dtoSchemas())) {
            return [];
        }
        // A union component as one branch of a wider union (`oneOf: [$ref Shape, string]`) is its fold,
        // pointed at the way a bare `$ref` to it is. Spelled as nothing, the branch matched everything,
        // the whole union was pruned and the rules said only `sometimes`: `5` reached the constructor
        // as a TypeError, and two matching members of a `oneOf` went through.
        if ($this->laravelDiscriminatorBaseIsInterface($className)) {
            $this->laravelRecordRecursiveFold($className);

            return ['x-openapi-recurse' => $className];
        }
        // A class that reaches itself is its fold, pointed at, as a reference below a container is (5.3.5).
        if ($this->nested->refReachesItself($ref)) {
            $marked = $this->laravelRecursionMarked(ref: $ref, schema: ['$ref' => $ref], recordsFold: $this->collectingInterpreterConstraints);
            if ($marked !== null) {
                return $marked;
            }
        }

        return ['type' => 'object', ...$this->laravelInterpreterSchemaForClass(
            className: $className,
            visitedClasses: [$className],
            insideRecursiveFold: true,
        )];
    }

    /**
     * The recursive schemas the class being rendered re-enters (`x-openapi-recurse`), by class: what
     * `laravelInterpreterConstraints()` folded, without the folds still being built.
     *
     * @return array<string, mixed>
     */
    public function laravelRecursiveSchemas(): array
    {
        // By name: a fold is recorded when it is first met, which the order the classes render decides.
        $folds = array_filter($this->laravelRecursiveFolds, static fn(mixed $fold): bool => $fold !== []);
        ksort($folds);

        // A boolean subschema spelled as the class's own constraints spell it: the walk skips a `false` that is
        // not an array under `contains`, `dependentSchemas` or `propertyNames`, so `{trigger: false}` stored here
        // refused nothing where the same fold written out in the class refused the trigger (5.4.0).
        return array_map(
            fn(mixed $fold): mixed => is_array($fold) ? $this->interpreter->expandBooleanSubschemasForInterpreter($fold) : $fold,
            $folds,
        );
    }

    /** Called before the first class renders: a fold recorded while the classes were analysed is not one of theirs. */
    public function forgetLaravelRecursiveFolds(): void
    {
        $this->laravelRecursiveFolds = [];
        $this->laravelFoldOrdinals = [];
    }
}
