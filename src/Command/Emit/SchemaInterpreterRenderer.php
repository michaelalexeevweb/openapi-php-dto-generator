<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use Closure;
use LogicException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Rendering\GlobalFunctionImports;
use OpenapiPhpDtoGenerator\Command\Rendering\QualifiedNameImports;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use RuntimeException;

/**
 * The schema INTERPRETER: the walker four of the five modes carry inside the class they emit.
 *
 * Laravel's rule vocabulary and Symfony's constraint attributes each cover part of what a schema can
 * say, and neither covers `contains`, `not`, `if`/`then`, `propertyNames`, `dependentSchemas`,
 * `unevaluated*` or a boolean subschema. What is left over is checked by a walker over the schema
 * LITERAL emitted next to it — and that walker is one piece of code, written once here.
 *
 * It is ordinary PHP. Nothing in what this class emits references Symfony, Laravel or Yii; only the
 * ENTRY POINT differs, and each mode supplies its own:
 *
 *     symfony        #[Assert\Callback]        $context->buildViolation(...)->atPath(...)
 *     laravel        withValidator()           $validator->errors()->add($property, ...)
 *     laravel-data   the Laravel packaging, reached through LaravelValidationRules
 *     yii3           #[Callback]               $result->addErrorWithoutPostProcessing($message, valuePath: ...)
 *
 * Why one copy rather than four: the walk is ~1500 emitted lines, and the parity suites exist to
 * prove the modes agree about a schema. Sharing the walker makes that agreement true BY
 * CONSTRUCTION, and leaves the suites to check the edges. Four copies would make it a hope.
 *
 * This lived in the symfony mode until it was extracted here, which is why its methods used to
 * be named after that one mode. Since 3.0 the walker is not written into each class: it is the mode's
 * validation trait, one copy per namespace (`renderInterpreterTraitFile()`), and a DTO keeps only its
 * schema constant and the entry its framework calls.
 *
 * This class is what the modes ask: a DTO's constants, the traits it uses, the trait files. The walk's
 * code itself is rendered by `InterpreterWalkRenderer`, with its helpers (`InterpreterHelperSections`) and
 * the kernel copies beside it (`InterpreterKernelSections`), which this class makes and alone asks.
 *
 * Made per run with the run's config, state and services (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 *
 * @internal
 */
final class SchemaInterpreterRenderer
{
    /**
     * The generated traits the class being rendered `use`s, by name, see `recordingTraitUses()`. The
     * generator writes one copy of each next to the classes that list it.
     *
     * @var array<string, true>
     */
    private array $renderedClassTraits = [];

    /**
     * The method of the symfony and Laravel validation traits a DTO whose constants name the class holding a fold
     * (`x-openapi-fold-of`) calls before its schema is walked: a trait older than those markers has none
     * (`InterpreterWalkRenderer::foldsReadableMethod()`).
     */
    public const string FOLDS_READABLE_METHOD = 'openApiFoldsReadable';

    /** The depth from which `renderPhpArrayLiteral()` writes an array on one line. */
    private const int ONE_LINE_FROM_LEVEL = 16;

    /** The walk and its two families, rendered (`renderEveryInterpreterBranch()`). */
    private readonly InterpreterWalkRenderer $walk;

    /** The run's interpreter schemas, each shared subschema held once, written when every class has rendered. */
    private readonly SharedSchemaFolds $sharedFolds;

    /**
     * The classes rendered once the run's classes were written, and whether their constants as written name the
     * class holding a fold.
     *
     * @var array<string, bool>
     */
    private array $renderedAgain = [];

    /**
     * The RFC 3339 shape of a `format: date-time` string, as the interpreter checks it before its
     * patterns: an offset (`Z`, `z`, `+HH:MM` of a time of day) after an optional fraction, or one of
     * the two offset-less spellings every mode agrees on (`T` without a fraction, a space). yii3 also
     * checks a plain property's raw string against it.
     */
    public const string RFC3339_DATE_TIME_PATTERN = InterpreterKernelSections::RFC3339_DATE_TIME_PATTERN;

    /**
     * Every string `format` the emitted interpreter checks — `DtoSchemaKeywords::isValidStringFormat()`
     * has an arm for each. A format outside this list is one no mode enforces, which is what
     * `openApiInterpreterChecksFormat()` reports.
     *
     * @var array<int, string>
     */
    private const array OPENAPI_STRING_FORMATS = [
        'date', 'date-time', 'datetime', 'time', 'email', 'idn-email', 'uuid', 'uri', 'url', 'iri', 'uri-reference',
        'iri-reference', 'uri-template', 'duration', 'json-pointer', 'relative-json-pointer', 'regex', 'hostname',
        'idn-hostname', 'ipv4', 'ipv6', 'byte',
    ];

    /**
     * The emitted limit on the failures of one walk, the trait's `DtoValidator::MAX_REPORTED_ERRORS`: the
     * validation trait and the wire validation trait each declare it (5.3.14).
     */
    private const string MAX_VALIDATION_ERRORS_CONSTANT = <<<'PHP'
    /**
     * How many failures one walk reports: a container stops walking its members once it holds this many,
     * and the list is cut to it — the payload is refused either way, and a hundred thousand wrong members
     * would each pay a message and a path. Below it nothing changes: every failure, in the order it had.
     */
    private const int OPENAPI_MAX_VALIDATION_ERRORS = 100;
PHP;

    /**
     * The numeric formats, checked by their own emitted bounds block rather than by a `match` arm in
     * `isValidOpenApiStringFormat()`.
     *
     * @var array<int, string>
     */
    public const array OPENAPI_NUMERIC_FORMATS = ['int32', 'int64', 'uint32', 'uint64'];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly PhpEmission $emission,
    ) {
        $kernel = new KernelSource();
        $this->sharedFolds = new SharedSchemaFolds();
        $this->walk = new InterpreterWalkRenderer(
            config: $config,
            helpers: new InterpreterHelperSections(config: $config, kernel: $kernel),
            kernelSections: new InterpreterKernelSections(kernel: $kernel, emission: $emission),
        );
    }

    /**
     * This DTO's half of the interpreter: the schema literal it is judged against. The walker that reads
     * it is not written into the class — it is the mode's validation trait
     * ({@see renderInterpreterTraitFile()}), one copy per namespace, which every DTO that needs it `use`s.
     * Rendering a non-empty block records that the class being rendered does.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $recursiveSchemas folded schemas a `x-openapi-recurse` marker points
     *                                               back into, keyed by class name. A recursive schema
     *                                               cannot be written out inline — the literal would be
     *                                               infinite — so it is emitted once and re-entered.
     * @param string|null $qualifiedClassName the class the constants are written into: given, they are written
     *                                         once every class has rendered, each subschema several classes
     *                                         share held by one of them (`SharedSchemaFolds`)
     * @param bool $envelope the Laravel modes' `{fields, object}`, whose slots are the schemas
     * @return string the constants, or '' when the schema leaves the interpreter nothing to check
     */
    public function renderInterpreterConstants(array $constraints, array $recursiveSchemas = [], ?string $qualifiedClassName = null, bool $envelope = false): string
    {
        if ($constraints === []) {
            return '';
        }

        // Before ANYTHING reads the schema: the emitted constant is derived from this array, and a
        // boolean left in it would be invisible to the walker.
        $constraints = $this->expandBooleanSubschemasForInterpreter($constraints);
        if ($qualifiedClassName !== null && $this->sharedFolds->decided()) {
            // Rendered again once the run's classes are written: as the run wrote it, or alone when it renders
            // another schema now.
            ['constraints' => $constraints, 'folds' => $recursiveSchemas] = $this->sharedFolds->writtenAgain(
                qualifiedClassName: $qualifiedClassName,
                envelope: $envelope,
                constraints: $constraints,
                folds: $recursiveSchemas,
            ) ?? ['constraints' => $constraints, 'folds' => $recursiveSchemas];
            $this->renderedAgain[$qualifiedClassName] = ConstraintExtractor::pointsAtFoldsHeldByClasses(constraints: $constraints, recursiveSchemas: $recursiveSchemas);
            $constants = $this->interpreterConstantsText(constraints: $constraints, recursiveSchemas: $recursiveSchemas);
        } elseif ($qualifiedClassName !== null) {
            $this->sharedFolds->record(qualifiedClassName: $qualifiedClassName, envelope: $envelope, constraints: $constraints, folds: $recursiveSchemas);
            $constants = SharedSchemaFolds::placeholderFor($qualifiedClassName);
        } else {
            $constants = $this->interpreterConstantsText(constraints: $constraints, recursiveSchemas: $recursiveSchemas);
        }
        $this->renderedClassTraits[$this->interpreterTraitName()] = true;

        // The second reading's flag (`openApiListsAreArrays()`), the class's own: symfony and yii3 judge here. The
        // Laravel modes declare it beside their wire schema (`LaravelValidationRules::renderLaravelWireSchemaMembers()`).
        $listsFlag = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)
            ? "\n\n    /** The verdicts of the walk running, emptied when it returns (`openApiWalkVerdicts()`). */\n    private static array \$openApiWalkVerdicts = [0, [], 0, 0, 0, []];\n\n    /** Whether the walk reads a PHP list as the JSON array it most likely was (its second reading). */\n    private static bool \$openApiListsAreArrays = false;"
            : '';

        return $constants . $listsFlag;
    }

    /**
     * Notes what a rendered class file's code names: the generated classes it refers to — the classes its
     * constants may point at, through the folds they hold — and the folds it reads outside its constants, which
     * stay where the code reads them.
     *
     * @param list<string> $referencedClasses
     */
    public function noteRenderedClass(string $qualifiedClassName, string $code, array $referencedClasses): void
    {
        $this->sharedFolds->noteRenderedClass(qualifiedClassName: $qualifiedClassName, code: $code, referencedClasses: $referencedClasses);
    }

    /**
     * `$reading` where a class's constants as written name the class holding a fold (`x-openapi-fold-of`), which
     * only a validation trait that reads those markers follows, and `$plain` otherwise: known once every class
     * has rendered.
     */
    public function foldReadingChoice(string $qualifiedClassName, string $reading, string $plain): string
    {
        if (array_key_exists($qualifiedClassName, $this->renderedAgain)) {
            return $this->renderedAgain[$qualifiedClassName] ? $reading : $plain;
        }

        return $this->sharedFolds->choiceFor(qualifiedClassName: $qualifiedClassName, reading: $reading, plain: $plain);
    }

    /**
     * A rendered class file with every placeholder of `renderInterpreterConstants()` and `foldReadingChoice()`
     * answered, now that every class has rendered and which class holds what is decided.
     */
    public function withSharedFoldsWritten(string $code): string
    {
        return $this->sharedFolds->answered(
            code: $code,
            constants: fn(array $constraints, array $folds): string => $this->interpreterConstantsText(constraints: $constraints, recursiveSchemas: $folds),
            names: static fn(array $constraints, array $folds): bool => ConstraintExtractor::pointsAtFoldsHeldByClasses(constraints: $constraints, recursiveSchemas: $folds),
        );
    }

    /**
     * `OPENAPI_VALIDATION_CONSTRAINTS`, and `OPENAPI_RECURSIVE_SCHEMAS` where a marker needs it.
     *
     * @param array<array-key, mixed> $constraints
     * @param array<array-key, mixed> $recursiveSchemas
     */
    private function interpreterConstantsText(array $constraints, array $recursiveSchemas): string
    {
        $constraintsLiteral = $this->renderPhpArrayLiteral($constraints, 1);

        $recursiveSchemaConsts = '';
        // Declared wherever a marker points into it, even with every fold it names empty: the walk reads the
        // constant before it finds the key missing, and a class without one failed with "Undefined constant".
        if ($recursiveSchemas !== [] || self::holdsKey(node: $constraints, key: 'x-openapi-recurse')) {
            $recursiveLiteral = $this->renderPhpArrayLiteral($recursiveSchemas, 1);
            $recursiveSchemaConsts = <<<PHP


    /**
     * The schemas a `x-openapi-recurse` marker re-enters, keyed by the class they came from. A
     * self-referential schema has no finite inline form, so it is written once and followed at runtime;
     * `OPENAPI_MAX_VALIDATION_DEPTH` is what bounds the walk.
     *
     * @var array<string, mixed>
     */
    private const array OPENAPI_RECURSIVE_SCHEMAS = {$recursiveLiteral};
PHP;
        }

        return "    private const array OPENAPI_VALIDATION_CONSTRAINTS = {$constraintsLiteral};{$recursiveSchemaConsts}";
    }

    /**
     * Renders one class with `$render` and records the generated traits it `use`s while it renders: which
     * traits a class uses is that class's own answer, returned with its code. Scoped: what was recorded
     * around the call is back when it returns.
     *
     * @param Closure(): string $render
     * @return array{code: string, traits: list<string>}
     */
    public function recordingTraitUses(Closure $render): array
    {
        $outer = $this->renderedClassTraits;
        $this->renderedClassTraits = [];
        try {
            $code = $render();

            return ['code' => $code, 'traits' => array_keys($this->renderedClassTraits)];
        } finally {
            $this->renderedClassTraits = $outer;
        }
    }

    /**
     * The `use` line of a generated trait, recorded for the class being rendered so its namespace gets a
     * copy of the trait. With `--traits-directory` the one shared copy is named fully qualified, and the
     * file's imports turn it into a `use` at the top (aliased if a class of the namespace has the name).
     */
    private function generatedTraitUse(string $traitName): string
    {
        $this->renderedClassTraits[$traitName] = true;
        if ($this->config->traitsPlacement !== null) {
            return '    use \\' . $this->config->traitsPlacement['namespace'] . '\\' . $traitName . ';';
        }

        return '    use ' . $traitName . ';';
    }

    /**
     * The `use` lines of a framework-mode DTO, one per line: the validation trait when the class has
     * constants for it, then the mode's wire-format trait when `$usesWireFormat`.
     */
    public function generatedTraitUses(string $interpreterConstants, bool $usesWireFormat): string
    {
        $uses = [];
        if ($interpreterConstants !== '') {
            $uses[] = $this->generatedTraitUse($this->interpreterTraitName());
        }
        if ($usesWireFormat) {
            $uses[] = $this->generatedTraitUse($this->wireFormatTraitName());
        }

        return implode("\n", $uses);
    }

    /**
     * The `use` lines a template prints before the class is known to need them: Laravel's classes call
     * the traits' helpers from many conditional blocks, so the rendered class is what answers which traits
     * it uses — {@see withGeneratedTraitUses()}.
     */
    public const string GENERATED_TRAIT_USES_PLACEHOLDER = '    use OpenApiGeneratedTraitUses;';

    /**
     * Replaces the placeholder with the traits the rendered class needs: the validation trait when it has
     * interpreter constants or calls one of `$validationHelpers`, the wire-format trait when
     * `$usesWireFormat` or it calls one of `$wireHelpers`. A helper called by a class without the
     * placeholder is a generator bug, and fails here rather than in the consumer's application.
     *
     * @param array<int, string> $validationHelpers
     * @param array<int, string> $wireHelpers
     */
    public function withGeneratedTraitUses(
        string $php,
        bool $usesValidation,
        bool $usesWireFormat,
        array $validationHelpers,
        array $wireHelpers,
    ): string {
        foreach ($validationHelpers as $helper) {
            $usesValidation = $usesValidation || str_contains($php, 'self::' . $helper . '(');
        }
        foreach ($wireHelpers as $helper) {
            $usesWireFormat = $usesWireFormat || str_contains($php, 'self::' . $helper . '(');
        }
        $uses = [];
        if ($usesValidation) {
            $uses[] = $this->generatedTraitUse($this->interpreterTraitName());
        }
        if ($usesWireFormat) {
            $uses[] = $this->generatedTraitUse($this->wireFormatTraitName());
        }
        if (!str_contains($php, self::GENERATED_TRAIT_USES_PLACEHOLDER)) {
            if ($uses !== []) {
                throw new LogicException('A generated class calls a trait helper but has no place for the trait use.');
            }

            return $php;
        }

        if ($uses === []) {
            return (string)preg_replace('/^' . preg_quote(self::GENERATED_TRAIT_USES_PLACEHOLDER, '/') . '\n\n?/m', '', $php);
        }
        $php = str_replace(self::GENERATED_TRAIT_USES_PLACEHOLDER, implode("\n", $uses), $php);
        if ($this->config->traitsPlacement === null) {
            return $php;
        }
        // The file's imports were written before the shared traits were named in it.
        $namespace = preg_match('/^namespace ([\w\\\]+);$/m', $php, $declared) === 1 ? $declared[1] : '';

        return QualifiedNameImports::apply(php: $php, reservedShortNames: $this->emission->generatedClassNamesIn($namespace));
    }

    /**
     * The name of this mode's wire-format trait: the helpers every DTO of the mode carried verbatim,
     * reading the class only through its own constants. Refused like the validation trait when a schema
     * class of the namespace has the name.
     */
    public function wireFormatTraitName(): string
    {
        return match ($this->config->mode) {
            GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => 'OpenApiSymfonyWireFormat',
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => 'OpenApiLaravelWireFormat',
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => 'OpenApiLaravelDataWireFormat',
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => 'OpenApiYii3WireFormat',
            default => throw new RuntimeException(sprintf('Mode %s has no wire-format trait.', $this->config->mode)),
        };
    }

    /**
     * The name of this mode's validation trait. A schema class of that name in the same namespace is
     * refused when the trait is queued, with both named.
     */
    public function interpreterTraitName(): string
    {
        return match ($this->config->mode) {
            GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => 'OpenApiSymfonyValidation',
            // One trait for both: their interpreter is the same code, the packaging around it is the DTO's.
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => 'OpenApiLaravelValidation',
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => 'OpenApiYii3Validation',
            default => throw new RuntimeException(sprintf('Mode %s has no validation trait.', $this->config->mode)),
        };
    }

    /**
     * The traits the validation trait `use`s, by family: the keyword verdicts (`const`, `enum`, `type`, the
     * bounds and counts) and the formats with `content*`. Copies of `DtoSchemaKeywords`, written beside the
     * walk so that a change to one family is a change to one file. Written wherever the validation trait
     * is (`DtoGenerator`); a class names only the validation trait.
     *
     * Named so that they sort before it (`OpenApiSymfonyFormatChecks`, `OpenApiSymfonyKeywordChecks`,
     * `OpenApiSymfonyValidation`): a trait's own `use` is resolved when it is declared, so a directory loaded
     * file by file in name order still loads.
     *
     * @return array{keywords: string, formats: string}
     */
    public function interpreterFamilyTraitNames(): array
    {
        $prefix = substr($this->interpreterTraitName(), 0, -strlen('Validation'));

        return ['keywords' => $prefix . 'KeywordChecks', 'formats' => $prefix . 'FormatChecks'];
    }

    /**
     * Every branch of the walker, for the one trait a namespace shares. Each branch checks its keyword
     * at runtime, so a DTO whose schema never names it pays nothing. The walk, and the two families it
     * calls, each for its own trait (`interpreterFamilyTraitNames()`).
     *
     * @param array{enum: bool, temporal: bool} $valueKinds
     * @return array{walk: string, keywords: string, formats: string}
     */
    public function renderEveryInterpreterBranch(
        array $valueKinds,
        bool $payloadIsHydratedObject,
        bool $resolvesRecursiveRefs,
        bool $judgesUnionsAroundNestedDtos,
        bool $readsDateTimeLeniently,
        bool $readsRawJsonShapes,
    ): array {
        return $this->walk->render(
            valueKinds: $valueKinds,
            payloadIsHydratedObject: $payloadIsHydratedObject,
            resolvesRecursiveRefs: $resolvesRecursiveRefs,
            judgesUnionsAroundNestedDtos: $judgesUnionsAroundNestedDtos,
            readsDateTimeLeniently: $readsDateTimeLeniently,
            readsRawJsonShapes: $readsRawJsonShapes,
            rendersWireTrait: false,
        );
    }

    /**
     * The trait file itself. Its bytes depend on the mode and the PHP target alone — never on the
     * document — because every run that places a DTO in this namespace writes it: a `--ref`'d component
     * directory shared by several documents gets the same file from each of them. So its imports are
     * decided without the document's class names: the trait names no class of the document, so an
     * import cannot shadow one it means — and a sibling class of the same short name in another file of
     * the namespace does not clash with the import either.
     *
     * `$traitName` is the validation trait or one of its family traits (`interpreterFamilyTraitNames()`):
     * the mode hands in its reporter and the three parts of the walk as it writes them, and gets the file of
     * that name. The validation trait `use`s the families by their short names: they are always written in
     * its namespace.
     *
     * @param array{walk: string, keywords: string, formats: string} $branches
     */
    public function renderInterpreterTraitFile(string $namespace, string $traitName, string $purpose, string $reporter, array $branches): string
    {
        $families = $this->interpreterFamilyTraitNames();
        if ($traitName === $families['keywords']) {
            return $this->renderGeneratedTraitFile(
                namespace: $namespace,
                traitName: $traitName,
                purpose: " * The keyword verdicts of `{$this->interpreterTraitName()}`: `const`, `enum`, `type`, the length, number and"
                    . "\n * count bounds, `uniqueItems`, and comparing two JSON values — copies of the runtime validator's own.",
                body: $branches['keywords'],
            );
        }
        if ($traitName === $families['formats']) {
            return $this->renderGeneratedTraitFile(
                namespace: $namespace,
                traitName: $traitName,
                purpose: " * The formats of `{$this->interpreterTraitName()}`: every string and number `format` it checks, the"
                    . "\n * `pattern` dialect, and `contentEncoding` / `contentMediaType` — copies of the runtime validator's own.",
                body: $branches['formats'],
            );
        }
        if ($traitName !== $this->interpreterTraitName()) {
            throw new LogicException(sprintf('%s is no validation trait of mode %s.', $traitName, $this->config->mode));
        }

        return $this->renderGeneratedTraitFile(
            namespace: $namespace,
            traitName: $traitName,
            purpose: $purpose,
            body: '    use ' . $families['keywords'] . ";\n    use " . $families['formats'] . ";\n\n"
                . "    private const int OPENAPI_MAX_VALIDATION_DEPTH = 256;\n\n"
                . self::MAX_VALIDATION_ERRORS_CONSTANT . "\n\n"
                . ($reporter === '' ? '' : $reporter . "\n\n") . $branches['walk'] . "\n\n"
                . (new MessageCatalog($this->config->messageTemplates))->traitSection() . "\n\n" . <<<'PHP'
    /**
     * A class the schema names relative to the DTO, fully qualified in the DTO's namespace — not the
     * trait's, which DTOs of every namespace may share (`--traits-directory`).
     */
    private static function openApiClassName(string $class): string
    {
        if (str_contains($class, '\\')) {
            return ltrim($class, '\\');
        }
        $separator = strrpos(self::class, '\\');

        return $separator === false ? $class : substr(self::class, 0, $separator + 1) . $class;
    }

    /**
     * The schema a decoded object meets for a class branch: the class's own (`x-php-raw-object`), and every
     * keyword written beside the class with it — the `unevaluatedProperties` that closes the branch, an `allOf`
     * part's `oneOf` merged into it. Read alone, the class's schema left the branch open:
     * `{allOf: [$ref Probe], unevaluatedProperties: false}` took any key, and `{allOf: [{oneOf: [Self, Four]},
     * Self]}` matched where its `oneOf` matched twice (5.3.8, 5.3.9).
     *
     * @param array<string, mixed> $branch
     * @return array<string, mixed>
     */
    private static function openApiRawObjectSchema(array $branch): array
    {
        /** @var array<string, mixed> $rawObject */
        $rawObject = $branch['x-php-raw-object'];
        $beside = array_diff_key($branch, ['x-php-instanceof' => true, 'x-php-raw-object' => true, 'nullable' => true, 'x-php-around-dto' => true]);

        return $beside === [] ? $rawObject : ['allOf' => [$rawObject], ...$beside];
    }
PHP,
        );
    }

    /**
     * The generated trait a symfony- or yii3-mode JSON request body class judges its body with, as sent, before
     * the framework builds it. A trait, as everything a framework mode generates beside its DTOs is: up to 5.1
     * it was a class, `OpenApiWireValidator` ({@see RETIRED_WIRE_VALIDATOR_CLASS}). Only a class that IS a JSON
     * request body uses it. Every member it declares carries `Wire` in its name (`wireNamed()`), so it never
     * meets the validation trait the same class uses.
     */
    public const string WIRE_VALIDATOR_NAME = 'OpenApiWireValidation';

    /** The class the wire validation was up to 5.1: removed where this generator finds its own copy. */
    public const string RETIRED_WIRE_VALIDATOR_CLASS = 'OpenApiWireValidator';

    /**
     * A JSON body class's half of the wire check: its schema, `OPENAPI_WIRE_SCHEMA`, and the wire validation
     * trait, which brings `validateOpenApiBody()` — recorded for the class being rendered, so the trait is
     * written beside it (or once into `--traits-directory`).
     *
     * A class no operation takes as its JSON request body — a nested object, a response — keeps the constant
     * alone: another schema names it there (`x-php-schema-of`), and nothing judges it as a body.
     *
     * @param array<string, mixed>|bool $wireSchema
     */
    public function wireValidationMembers(array|bool $wireSchema, bool $isRequestBody): string
    {
        // Without `--wire-validation` nothing calls it: no schema, no trait (5.3).
        if (!$this->config->wireValidation) {
            return '';
        }
        $wireLiteral = is_array($wireSchema)
            ? $this->renderPhpArrayLiteral($this->expandBooleanSubschemasForInterpreter($wireSchema), 1)
            : ($wireSchema ? 'true' : 'false');

        $constant = "    /**\n     * The schema this class's JSON body is judged by, whole, as the document wrote it: a reference to\n"
            . "     * another generated class is `x-php-schema-of` that class, read off its own constant.\n     */\n"
            . '    public const array|bool OPENAPI_WIRE_SCHEMA = ' . $wireLiteral . ';';
        if (!$isRequestBody) {
            return $constant;
        }

        return $constant . "\n\n" . $this->generatedTraitUse(self::WIRE_VALIDATOR_NAME);
    }

    /**
     * The one warning of a symfony or yii3 run whose JSON request bodies use a keyword that counts or names
     * the keys the client sent: the framework builds the DTO before any constraint runs and drops what the
     * class does not declare, so only the wire-validation recipe, run first, judges those keywords.
     *
     * @param array<string, list<string>> $keywordsByClass see `WireSchema::keyKeywordsOfJsonBodies()`
     * @param string $buildsFirst what builds the DTO first (`#[MapRequestPayload]`, the hydrator)
     * @param string $recipe where the recipe is (`README.symfony.md, "Judging the body as the client sent it"`)
     * @return list<string>
     */
    public function wireRecipeWarnings(array $keywordsByClass, string $buildsFirst, string $recipe): array
    {
        if ($keywordsByClass === []) {
            return [];
        }
        $named = [];
        foreach (array_slice($keywordsByClass, 0, 5, true) as $className => $keywords) {
            $named[] = sprintf('%s (%s)', $className, implode(', ', $keywords));
        }
        $more = count($keywordsByClass) > 5 ? sprintf(' and %d more', count($keywordsByClass) - 5) : '';

        return [sprintf(
            'Request bodies %s%s use keywords that judge the keys the client sent, which %s drops before any '
            . 'constraint runs: they are not enforced unless each body is judged first by the generated '
            . 'validateOpenApiBody() (%s%s).',
            implode(', ', $named),
            $more,
            $buildsFirst,
            $recipe,
            $this->config->wireValidation ? '' : '; generate with --wire-validation to have it',
        )];
    }

    /**
     * The emitted interpreter in static form — the two Laravel modes' validation trait, and the wire-validation
     * trait. Safe because the emitted code is pure: every method takes what it needs as arguments and reads
     * only `self::`-scoped constants. The sole instance-bound helper, `toOpenApiValidationPayload()`, is not
     * emitted for a payload that is already an array (`payloadIsHydratedObject: false`).
     */
    public function staticForm(string $code): string
    {
        return str_replace(
            search: ['    private function ', '$this->'],
            replace: ['    private static function ', 'self::'],
            subject: $code,
        );
    }

    /**
     * The wire validator of symfony and yii3 (one file, the same bytes for both): the interpreter in static form
     * over a body as the client sent it, behind one method, `validate()`, which a DTO's `validateOpenApiBody()`
     * calls with its own class.
     */
    public function renderWireValidatorFile(string $namespace): string
    {
        $walk = $this->walk->render(
            // The body as sent: an enum or a date is still the string the client wrote.
            valueKinds: ['enum' => false, 'temporal' => false],
            payloadIsHydratedObject: false,
            // A wire schema names a recursive class by `x-php-schema-of`, never by a stored copy.
            resolvesRecursiveRefs: false,
            judgesUnionsAroundNestedDtos: true,
            readsDateTimeLeniently: false,
            readsRawJsonShapes: true,
            // The walk then reads `x-php-schema-of` like the Laravel modes' does, over a body as the client sent it.
            rendersWireTrait: true,
        );
        $entry = <<<'PHP'
    private const int OPENAPI_MAX_VALIDATION_DEPTH = 256;

PHP . "\n" . self::MAX_VALIDATION_ERRORS_CONSTANT . "\n" . <<<'PHP'

    /** Whether the JSON objects of the body being judged are `\stdClass`. Set by `validate()`. */
    private static bool $openApiJsonShapesKnown = false;

    /** Whether the walk reads an empty `[]` as the JSON array it was (its second reading). */
    private static bool $openApiListsAreArrays = false;

    /** The verdicts of the walk running, emptied when it returns (`openApiWalkVerdicts()`). */
    private static array $openApiWalkVerdicts = [0, [], 0, 0, 0, []];

    /**
     * `[]` is the JSON array it was, never the empty object a PHP client may have meant — the body is judged
     * as sent, as the runtime deserializer judges it. Read by the walk; the Laravel modes declare no such constant.
     */
    private const bool OPENAPI_EMPTY_ARRAY_IS_A_LIST = true;

    /** The DTO whose body is being judged: a class its schema names without a namespace is in its namespace. */
    private static string $openApiRootClass = '';

    /**
     * The failures of a JSON request body, as the client sent it, against `OPENAPI_WIRE_SCHEMA` — the check
     * to run BEFORE the framework builds this class (README: "Judging the body as the client sent it").
     * `[]` when the body is valid; a body that is no JSON at all is left to the framework.
     *
     * @return list<array{path: list<int|string>, message: string, code: string}> `path` is the keys down to
     *         the value at fault (`[]` for the body as a whole), `code` the failure's (`type`, `required`, …)
     */
    public static function validateOpenApiBody(string $json): array
    {
        try {
            $body = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        /** @var array<string, mixed>|bool $schema */
        $schema = self::OPENAPI_WIRE_SCHEMA;
        self::$openApiJsonShapesKnown = true;
        self::$openApiRootClass = self::class;
        try {
            $errors = match (true) {
                is_array($schema) => self::validateOpenApiNode($body, $schema, 'payload', 0),
                $schema => [],
                default => ['payload must not be present'],
            };
        } finally {
            self::$openApiJsonShapesKnown = false;
            self::$openApiRootClass = '';
        }

        return array_map(
            callback: static function (string $error) use ($body): array {
                $violation = self::openApiViolation($error);

                return ['path' => self::openApiWirePath(error: $error, body: $body), 'message' => $violation['message'], 'code' => $violation['code']];
            },
            array: array_values($errors),
        );
    }
PHP;
        $helpers = <<<'PHP'
    /** A class a wire schema names, fully qualified in the namespace of the DTO being judged. */
    private static function openApiClassName(string $class): string
    {
        if (str_contains($class, '\\')) {
            return ltrim($class, '\\');
        }
        $separator = strrpos(self::$openApiRootClass, '\\');

        return $separator === false ? $class : substr(self::$openApiRootClass, 0, $separator + 1) . $class;
    }

    /**
     * The keys down to the value a failure names: `field "roles"[0] …` is `['roles', 0]`, `field "f".radius …`
     * `['f', 'radius']`, a key the object should not have sent is that key's own path, the body as a whole `[]`.
     * The sentence quotes the names as they are, so a name holding a dot, a space or a quote is read off the
     * body itself: the longest key of the object at hand the sentence goes on with.
     *
     * @return list<int|string>
     */
    private static function openApiWirePath(string $error, mixed $body): array
    {
        $path = [];
        // The field, as quoted: a quote or a backslash in its name escaped (`field "q\"x"`).
        if (preg_match('/^field "((?:[^"\\\\]|\\\\.)*)"/s', $error, $field) === 1) {
            $first = (string)preg_replace('/\\\\(.)/s', '$1', $field[1]);
            $path[] = $first;
            $node = $body instanceof \stdClass && property_exists($body, $first) ? $body->{$first} : null;
            $rest = substr($error, strlen($field[0]));
            while (true) {
                if (preg_match('/^\[(\d+)\]/', $rest, $index) === 1) {
                    $path[] = (int)$index[1];
                    $node = is_array($node) ? ($node[(int)$index[1]] ?? null) : null;
                    $rest = substr($rest, strlen($index[0]));

                    continue;
                }
                // A member: `.name`, or `."a.b"` for a name holding a dot, a bracket, a space or a quote —
                // read off the sentence as written, never matched against the keys the body happens to have.
                if (preg_match('/^\."((?:[^"\\\\]|\\\\.)*)"/s', $rest, $member) === 1) {
                    $key = (string)preg_replace('/\\\\(.)/s', '$1', $member[1]);
                } elseif (preg_match('/^\.([^.\[\s]+)/', $rest, $member) === 1) {
                    $key = $member[1];
                } else {
                    break;
                }
                $path[] = $key;
                $node = $node instanceof \stdClass && property_exists($node, $key) ? $node->{$key} : null;
                $rest = substr($rest, strlen($member[0]));
            }
        }
        if (preg_match('/ has (?:additional|unevaluated) property "(.*)" which is not allowed/s', $error, $extra) === 1) {
            $path[] = $extra[1];
        }

        return $path;
    }
PHP;

        return $this->renderGeneratedTraitFile(
            namespace: $namespace,
            traitName: self::WIRE_VALIDATOR_NAME,
            purpose: ' * The wire validation of the symfony- and yii3-mode JSON request body classes: a body, as the client'
                . "\n * sent it, judged against the class's `OPENAPI_WIRE_SCHEMA` by `validateOpenApiBody()` — the check"
                . "\n * to run before the framework builds the DTO (README recipe).",
            body: self::wireNamed($entry . "\n\n" . $this->staticForm($walk['walk'] . "\n\n" . $walk['keywords'] . "\n\n" . $walk['formats']) . "\n\n"
                . (new MessageCatalog($this->config->messageTemplates))->traitSection() . "\n\n" . $helpers),
        );
    }

    /**
     * The wire validation trait's members renamed with `Wire` in them — `validateOpenApiNode()` is
     * `validateOpenApiWireNode()`, `OPENAPI_MAX_VALIDATION_DEPTH` is `OPENAPI_WIRE_MAX_VALIDATION_DEPTH` — so they
     * never meet the validation trait's members of the same name in the class that uses both. Only what the
     * code declares is renamed (and the static the walk asks after by name), never a constant of another
     * class it reads, such as `OPENAPI_WIRE_SCHEMA`; `validateOpenApiBody()` keeps its name, it is the API.
     */
    private static function wireNamed(string $code): string
    {
        $renames = [];
        preg_match_all('/\bstatic function &?(\w+)\(/', $code, $methods);
        foreach ($methods[1] as $method) {
            if ($method !== 'validateOpenApiBody') {
                $renames[$method] = str_starts_with($method, 'openApi')
                    ? 'openApiWire' . substr($method, strlen('openApi'))
                    : (string)preg_replace('/OpenApi/', 'OpenApiWire', $method, 1);
            }
        }
        preg_match_all('/\bconst (?:\w+ )?(OPENAPI_[A-Z0-9_]+) =/', $code, $constants);
        foreach ($constants[1] as $constant) {
            $renames[$constant] = 'OPENAPI_WIRE_' . substr($constant, strlen('OPENAPI_'));
        }
        preg_match_all('/\bstatic \??\w+ \$(openApi\w+)/', $code, $statics);
        foreach ([...$statics[1], 'openApiScalarsFromStrings'] as $static) {
            $renames[$static] = 'openApiWire' . substr($static, strlen('openApi'));
        }
        foreach ($renames as $from => $to) {
            if ($from === $to || !str_contains($to, 'Wire') && !str_contains($to, 'WIRE')) {
                throw new RuntimeException(sprintf('The wire validation trait cannot rename %s.', $from));
            }
        }

        return (string)preg_replace_callback(
            pattern: '/\b(?:' . implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), array_keys($renames))) . ')\b/',
            callback: static fn(array $match): string => $renames[$match[0]],
            subject: $code,
        );
    }

    /**
     * A generated trait file — the validation trait or the wire-format one — or the wire validator class
     * (`declaration: 'final class'`). Same contract for all: the bytes depend on the mode and the PHP target
     * alone, it holds no schema, and each DTO passes its own constants in.
     */
    public function renderGeneratedTraitFile(string $namespace, string $traitName, string $purpose, string $body, string $declaration = 'trait'): string
    {
        $namespaceLine = trim($namespace, '\\') === '' ? '' : 'namespace ' . trim($namespace, '\\') . ";\n\n";
        $what = $declaration === 'trait' ? 'trait' : 'class';
        $howUsed = $declaration === 'trait'
            ? "It holds no state and no schema: each DTO that `use`s it passes its own constants in. It is written\n * next to the DTOs that need it, or once into `--traits-directory`: the same bytes from every run."
            : "It holds no schema: each DTO that calls it passes its own class in. It is written next to the DTOs\n * that need it, or once into `--traits-directory`: the same bytes from every run.";
        $content = <<<PHP
<?php

declare(strict_types=1);

{$namespaceLine}/**
 * NOTE: This {$what} is auto-generated from an OpenAPI schema.
 * Do not edit this file manually.
 *
{$purpose}
 *
 * {$howUsed}
 */
{$declaration} {$traitName}
{
{$body}
}

PHP;

        // The sentences are `ValidationError`'s own, written in as text: the trait depends on nothing.
        return GlobalFunctionImports::apply(
            php: QualifiedNameImports::apply(
                php: PhpEmission::normalizeEmittedBlankLines(ValidationError::inline($content)),
                reservedShortNames: [],
            ),
        );
    }

    /**
     * Every distinct string value a keyword takes anywhere in the constraint tree (list values are
     * flattened, so `type: [string, null]` contributes both).
     *
     * @param array<string, mixed> $constraints
     * @return array<int, string>
     */
    public function collectSchemaKeywordStrings(array $constraints, string $keyword): array
    {
        $values = [];

        foreach ($constraints as $key => $value) {
            if ($key === $keyword) {
                foreach (is_array($value) ? $value : [$value] as $candidate) {
                    if (is_string($candidate) && $candidate !== '') {
                        $values[$candidate] = true;
                    }
                }
                continue;
            }
            if (is_array($value)) {
                foreach ($this->collectSchemaKeywordStrings($value, $keyword) as $nested) {
                    $values[$nested] = true;
                }
            }
        }

        return array_keys($values);
    }

    /**
     * Keys whose value may be a boolean subschema the emitted interpreter has no branch for.
     *
     * `items`, `additionalProperties`, `unevaluatedItems` and `unevaluatedProperties` are deliberately
     * absent: a boolean is their ORDINARY spelling and the interpreter reads it directly. They are
     * recursed into all the same, because a position further down may still hold one.
     */
    private const array INTERPRETER_BOOLEAN_KEYS = [
        'contains',
        'not',
        'propertyNames',
        'if',
        'then',
        'else',
        'contentSchema',
    ];

    /** Recursed into; of their own booleans only `true` is rewritten — see the expansion below. */
    private const array INTERPRETER_RECURSE_ONLY_KEYS = [
        'items',
        'additionalProperties',
        'unevaluatedItems',
        'unevaluatedProperties',
    ];

    /** Keys holding a MAP of subschemas, any of which may be boolean. */
    private const array INTERPRETER_BOOLEAN_MAP_KEYS = [
        'properties',
        'patternProperties',
        'dependentSchemas',
        '$defs',
    ];

    /** Keys holding a LIST of subschemas, any of which may be boolean. */
    private const array INTERPRETER_BOOLEAN_LIST_KEYS = [
        'allOf',
        'anyOf',
        'oneOf',
        'prefixItems',
    ];

    /**
     * Rewrites a boolean subschema into the object schema it is shorthand for, for the two modes that
     * read their schema through the interpreter emitted INTO the generated class.
     *
     * The interpreter gates every one of those keys on `is_array()`, so a boolean reaching it did
     * nothing — and until 2.15.38 the constraint filter dropped one before it could even get there.
     * Fixing only the filter changed no verdict at all: the value arrived and the branch still would
     * not look at it. That is the second layer, and it is why this is written here rather than as
     * seven more `elseif (is_bool(...))` arms inside the emitted code — one rewrite at the single
     * point both the emitted CONSTANT and the section flags are derived from.
     *
     * `true` is the empty schema. `false` has no direct spelling as an array, and `not` of the empty
     * schema is exactly it: the inner schema matches the value, so `not` rejects it, whatever it is.
     * The same identity `DtoValidator::expandBooleanSubschemas()` uses.
     *
     * Recursion is by KEY, never over every array: `enum: [true, false]` is a list of VALUES, and a
     * walker that could not tell the difference would rewrite a document's enum members into schemas.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function expandBooleanSubschemasForInterpreter(array $constraints): array
    {
        foreach (self::INTERPRETER_BOOLEAN_KEYS as $key) {
            if (!array_key_exists($key, $constraints)) {
                continue;
            }
            $value = $constraints[$key];
            if (is_bool($value)) {
                $constraints[$key] = $value ? [] : ['not' => []];
            } elseif (is_array($value)) {
                $constraints[$key] = $this->expandBooleanSubschemasForInterpreter($value);
            }
        }

        foreach (self::INTERPRETER_RECURSE_ONLY_KEYS as $key) {
            // `false` is read as it is. `true` is not "absent": it EVALUATES every item or extra key,
            // which `unevaluatedItems` / `unevaluatedProperties` read — and only the array arm tracks it.
            if (($constraints[$key] ?? null) === true) {
                $constraints[$key] = [];
            } elseif (is_array($constraints[$key] ?? null)) {
                $constraints[$key] = $this->expandBooleanSubschemasForInterpreter($constraints[$key]);
            }
        }

        foreach ([...self::INTERPRETER_BOOLEAN_MAP_KEYS, ...self::INTERPRETER_BOOLEAN_LIST_KEYS] as $key) {
            if (!is_array($constraints[$key] ?? null)) {
                continue;
            }
            foreach ($constraints[$key] as $name => $subSchema) {
                if (is_bool($subSchema)) {
                    $constraints[$key][$name] = $subSchema ? [] : ['not' => []];
                } elseif (is_array($subSchema)) {
                    $constraints[$key][$name] = $this->expandBooleanSubschemasForInterpreter($subSchema);
                }
            }
        }

        return $constraints;
    }

    /**
     * @param array<mixed> $value
     */
    public function renderPhpArrayLiteral(array $value, int $indentLevel): string
    {
        if ($value === []) {
            return '[]';
        }
        // A schema nested deeper than this is written on one line: indented, a chain of inline objects 40 deep
        // spent 98% of its wire schema's 670 KB on leading spaces (5.4.0).
        if ($indentLevel >= self::ONE_LINE_FROM_LEVEL) {
            $items = [];
            $isList = array_is_list($value);
            foreach ($value as $key => $item) {
                $renderedItem = is_array($item) ? $this->renderPhpArrayLiteral($item, $indentLevel + 1) : var_export($item, true);
                $items[] = $isList ? $renderedItem : (is_int($key) ? (string)$key : var_export($key, true)) . ' => ' . $renderedItem;
            }

            return '[' . implode(', ', $items) . ']';
        }

        $indent = str_repeat('    ', $indentLevel);
        $nestedIndent = str_repeat('    ', $indentLevel + 1);
        $isList = array_is_list($value);
        $lines = [];

        foreach ($value as $key => $item) {
            $renderedItem = is_array($item)
                ? $this->renderPhpArrayLiteral($item, $indentLevel + 1)
                : var_export($item, true);

            if ($isList) {
                $lines[] = $nestedIndent . $renderedItem . ',';
                continue;
            }

            $renderedKey = is_int($key) ? (string)$key : var_export($key, true);
            $lines[] = $nestedIndent . $renderedKey . ' => ' . $renderedItem . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n" . $indent . ']';
    }

    /**
     * Whether PCRE compiles the schema pattern. A native rule is only emitted for one that does: one
     * that does not raised a `preg_match()` warning at validation time — an ErrorException, a 500, in
     * Laravel — so it is left to the interpreter, which reports it as a validation error instead.
     */
    public function patternCompiles(string $pattern): bool
    {
        $regex = DtoSchemaKeywords::delimitPattern($pattern);

        set_error_handler(static fn(): bool => true);
        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Whether the emitted interpreter enforces this `format` at all. A custom or unlisted one
     * (`uppercase`, `slug`, …) falls through to the permissive default, exactly as the runtime
     * validator does — so putting it in a constraint map buys nothing but an emitted interpreter.
     */
    public function openApiInterpreterChecksFormat(string $format): bool
    {
        return in_array($format, self::OPENAPI_NUMERIC_FORMATS, true) || in_array($format, self::OPENAPI_STRING_FORMATS, true);
    }

    /** Whether `$key` is a key anywhere in `$node`. */
    private static function holdsKey(mixed $node, string $key): bool
    {
        if (!is_array($node)) {
            return false;
        }
        // A marker naming the class that holds its fold reads that class's constant, not this one's (5.4.0).
        if (array_key_exists($key, $node) && !array_key_exists('x-openapi-fold-of', $node)) {
            return true;
        }
        foreach ($node as $value) {
            if (self::holdsKey(node: $value, key: $key)) {
                return true;
            }
        }

        return false;
    }
}
