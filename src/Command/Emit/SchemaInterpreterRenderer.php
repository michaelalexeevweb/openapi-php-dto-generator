<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use Closure;
use LogicException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Command\Rendering\GlobalFunctionImports;
use OpenapiPhpDtoGenerator\Command\Rendering\QualifiedNameImports;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistry;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Target\Emission\Syntax;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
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
     * Keywords that grant permission rather than assert anything. They survive the filter so the
     * callback knows a null is allowed, but they cannot make a schema worth entering.
     *
     * @var array<int, string>
     */
    private const array INTERPRETER_ANNOTATION_KEYWORDS = ['nullable'];

    /**
     * Set while the per-mode validation TRAIT is rendered: every keyword, type, format and encoding
     * then counts as used, so the one copy a namespace shares can serve every DTO in it. Each emitted
     * branch re-checks its keyword at runtime, which is what makes the full walker answer exactly as
     * the one cut down to a single schema did.
     */
    private bool $interpreterRendersEveryBranch = false;

    /**
     * Set while the wire validator of symfony and yii3 is rendered (`renderWireValidatorFile()`):
     * the walk then reads `x-php-schema-of` like the Laravel modes' does, over a body as the client sent it.
     */
    private bool $interpreterRendersWireTrait = false;

    /**
     * The generated traits the class being rendered `use`s, by name, see `recordingTraitUses()`. The
     * generator writes one copy of each next to the classes that list it.
     *
     * @var array<string, true>
     */
    private array $renderedClassTraits = [];

    /** The trait's copies of the `DtoSchemaKeywords` checks, read from that class's source. */
    private readonly KernelSource $kernel;

    /**
     * The RFC 3339 shape of a `format: date-time` string, as the interpreter checks it before its
     * patterns: an offset (`Z`, `z`, `+HH:MM` of a time of day) after an optional fraction, or one of
     * the two offset-less spellings every mode agrees on (`T` without a fraction, a space). yii3 also
     * checks a plain property's raw string against it.
     */
    public const string RFC3339_DATE_TIME_PATTERN = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}((\.\d+)?(Z|z|[+-]([01]\d|2[0-3]):[0-5]\d))?| \d{2}:\d{2}:\d{2})$/D';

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
     * The numeric formats, checked by their own emitted bounds block rather than by a `match` arm in
     * `isValidOpenApiStringFormat()`.
     *
     * @var array<int, string>
     */
    public const array OPENAPI_NUMERIC_FORMATS = ['int32', 'int64', 'uint32', 'uint64'];

    /**
     * Marks a subschema written AROUND a built class rather than by it — the keywords beside
     * `allOf: [$ref Coral]` on a property held as Coral, and everything below them. Coral never heard
     * of those, so the interpreter judges them against its payload view instead of skipping the value
     * as "a nested DTO that checks itself".
     */
    private const string AROUND_NESTED_DTO_MARKER = 'x-php-around-dto';

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly InheritanceModel $inheritance,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
        $this->kernel = new KernelSource();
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
     * @return string the constants, or '' when the schema leaves the interpreter nothing to check
     */
    public function renderInterpreterConstants(array $constraints, array $recursiveSchemas = []): string
    {
        if ($constraints === []) {
            return '';
        }

        // Before ANYTHING reads the schema: the emitted constant is derived from this array, and a
        // boolean left in it would be invisible to the walker.
        $constraintsLiteral = $this->renderPhpArrayLiteral($this->expandBooleanSubschemasForInterpreter($constraints), 1);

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
        $this->renderedClassTraits[$this->interpreterTraitName()] = true;

        // The second reading's flag (`openApiListsAreArrays()`), the class's own: symfony and yii3 judge here. The
        // Laravel modes declare it beside their wire schema (`LaravelValidationRules::renderLaravelWireSchemaMembers()`).
        $listsFlag = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)
            ? "\n\n    /** Whether the walk reads a PHP list as the JSON array it most likely was (its second reading). */\n    private static bool \$openApiListsAreArrays = false;"
            : '';

        return "    private const array OPENAPI_VALIDATION_CONSTRAINTS = {$constraintsLiteral};{$recursiveSchemaConsts}{$listsFlag}";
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
     * Every branch of the walker, for the one trait a namespace shares. The schema-specific emission
     * {@see renderInterpreterMethods()} does for a single constant is run with every keyword counted as
     * used; each branch checks its keyword at runtime, so a DTO whose schema never names it pays nothing.
     *
     * @param array{enum: bool, temporal: bool} $valueKinds
     */
    public function renderEveryInterpreterBranch(
        array $valueKinds,
        bool $payloadIsHydratedObject,
        bool $resolvesRecursiveRefs,
        bool $judgesUnionsAroundNestedDtos,
        bool $readsDateTimeLeniently,
        bool $readsRawJsonShapes,
    ): string {
        $this->interpreterRendersEveryBranch = true;
        try {
            return $this->renderInterpreterMethods(
                constraints: [],
                valueKinds: $valueKinds,
                payloadIsHydratedObject: $payloadIsHydratedObject,
                resolvesRecursiveRefs: $resolvesRecursiveRefs,
                judgesUnionsAroundNestedDtos: $judgesUnionsAroundNestedDtos,
                readsDateTimeLeniently: $readsDateTimeLeniently,
                readsRawJsonShapes: $readsRawJsonShapes,
            );
        } finally {
            $this->interpreterRendersEveryBranch = false;
        }
    }

    /**
     * The trait file itself. Its bytes depend on the mode and the PHP target alone — never on the
     * document — because every run that places a DTO in this namespace writes it: a `--ref`'d component
     * directory shared by several documents gets the same file from each of them. So its imports are
     * decided without the document's class names: the trait names no class of the document, so an
     * import cannot shadow one it means — and a sibling class of the same short name in another file of
     * the namespace does not clash with the import either.
     */
    public function renderInterpreterTraitFile(string $namespace, string $purpose, string $methods): string
    {
        return $this->renderGeneratedTraitFile(
            namespace: $namespace,
            traitName: $this->interpreterTraitName(),
            purpose: $purpose,
            body: "    private const int OPENAPI_MAX_VALIDATION_DEPTH = 256;\n\n" . $methods . "\n\n"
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
     * Whether the walk being rendered reads a wire schema (`x-php-schema-of`): the two Laravel modes'
     * validation trait, and the wire validator of symfony and yii3.
     */
    private function walkReadsWireSchemas(): bool
    {
        return $this->interpreterRendersWireTrait
            || in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true);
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
        $this->interpreterRendersWireTrait = true;
        try {
            $walk = $this->renderEveryInterpreterBranch(
                // The body as sent: an enum or a date is still the string the client wrote.
                valueKinds: ['enum' => false, 'temporal' => false],
                payloadIsHydratedObject: false,
                // A wire schema names a recursive class by `x-php-schema-of`, never by a stored copy.
                resolvesRecursiveRefs: false,
                judgesUnionsAroundNestedDtos: true,
                readsDateTimeLeniently: false,
                readsRawJsonShapes: true,
            );
        } finally {
            $this->interpreterRendersWireTrait = false;
        }
        $entry = <<<'PHP'
    private const int OPENAPI_MAX_VALIDATION_DEPTH = 256;

    /** Whether the JSON objects of the body being judged are `\stdClass`. Set by `validate()`. */
    private static bool $openApiJsonShapesKnown = false;

    /** Whether the walk reads an empty `[]` as the JSON array it was (its second reading). */
    private static bool $openApiListsAreArrays = false;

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
            body: self::wireNamed($entry . "\n\n" . $this->staticForm($walk) . "\n\n"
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
        preg_match_all('/\bstatic function (\w+)\(/', $code, $methods);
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
     * @param array<string, mixed> $constraints
     * @param array{enum: bool, temporal: bool} $valueKinds
     */
    private function renderInterpreterMethods(
        array $constraints,
        array $valueKinds,
        bool $payloadIsHydratedObject = true,
        bool $resolvesRecursiveRefs = false,
        bool $judgesUnionsAroundNestedDtos = true,
        bool $readsDateTimeLeniently = false,
        bool $readsRawJsonShapes = false,
    ): string {
        $hasConst = $this->schemaUsesKeyword($constraints, 'const');
        $hasType = $this->schemaUsesKeyword($constraints, 'type');
        $hasEnum = $this->schemaUsesKeyword($constraints, 'enum');
        $hasMinLength = $this->schemaUsesKeyword($constraints, 'minLength');
        $hasMaxLength = $this->schemaUsesKeyword($constraints, 'maxLength');
        $hasPattern = $this->schemaUsesKeyword($constraints, 'pattern');
        $hasFormat = $this->schemaUsesKeyword($constraints, 'format');
        $hasMinimum = $this->schemaUsesKeyword($constraints, 'minimum');
        $hasMaximum = $this->schemaUsesKeyword($constraints, 'maximum');
        $hasExclusiveMinimum = $this->schemaUsesKeyword($constraints, 'exclusiveMinimum');
        $hasExclusiveMaximum = $this->schemaUsesKeyword($constraints, 'exclusiveMaximum');
        $hasMultipleOf = $this->schemaUsesKeyword($constraints, 'multipleOf');
        $hasMinItems = $this->schemaUsesKeyword($constraints, 'minItems');
        $hasMaxItems = $this->schemaUsesKeyword($constraints, 'maxItems');
        $hasUniqueItems = $this->schemaUsesKeyword($constraints, 'uniqueItems');
        // Nullable modifies only the type check; independent assertions still inspect null.
        $hasNullable = $this->schemaUsesKeyword($constraints, 'nullable');
        $hasMinProperties = $this->schemaUsesKeyword($constraints, 'minProperties');
        $hasMaxProperties = $this->schemaUsesKeyword($constraints, 'maxProperties');
        $hasRequired = $this->schemaUsesKeyword($constraints, 'required');
        $hasProperties = $this->schemaUsesKeyword($constraints, 'properties');
        $hasPatternProperties = $this->schemaUsesKeyword($constraints, 'patternProperties');
        $hasPropertyNames = $this->schemaUsesKeyword($constraints, 'propertyNames');
        $hasDependentRequired = $this->schemaUsesKeyword($constraints, 'dependentRequired');
        $hasDependentSchemas = $this->schemaUsesKeyword($constraints, 'dependentSchemas');
        $hasOneOf = $this->schemaUsesKeyword($constraints, 'oneOf');
        $hasAnyOf = $this->schemaUsesKeyword($constraints, 'anyOf');
        $hasAllOf = $this->schemaUsesKeyword($constraints, 'allOf');
        $hasNot = $this->schemaUsesKeyword($constraints, 'not');
        $hasIf = $this->schemaUsesKeyword($constraints, 'if');
        $hasPrefixItems = $this->schemaUsesKeyword($constraints, 'prefixItems');
        $hasItems = $this->schemaUsesKeyword($constraints, 'items');
        $hasContains = $this->schemaUsesKeyword($constraints, 'contains');
        $hasUnevaluatedItems = $this->schemaUsesKeyword($constraints, 'unevaluatedItems');
        $hasAdditionalProperties = $this->schemaUsesKeyword($constraints, 'additionalProperties');
        $hasUnevaluatedProperties = $this->schemaUsesKeyword($constraints, 'unevaluatedProperties');
        $hasContentEncoding = $this->schemaUsesKeyword($constraints, 'contentEncoding');
        $hasContentMediaType = $this->schemaUsesKeyword($constraints, 'contentMediaType');
        $hasContentSchema = $this->schemaUsesKeyword($constraints, 'contentSchema');

        $needsListLogic = $hasPrefixItems || $hasItems || $hasContains || $hasUnevaluatedItems;
        // The defined/pattern-matched property sets and the evaluated item indices exist only to
        // feed the additionalProperties / unevaluatedProperties / unevaluatedItems checks — without
        // those keywords they would be written but never read, so do not emit them at all.
        $needsObjectTracking = $hasAdditionalProperties || $hasUnevaluatedProperties;
        $needsItemIndexTracking = $hasUnevaluatedItems;
        // An in-place applicator's branch evaluates positions too — `allOf: [{items: …}]` covers every
        // item for an `unevaluatedItems` beside it. Only worth walking when both halves exist.
        $hasApplicators = $hasAllOf || $hasAnyOf || $hasOneOf || $hasIf || $hasDependentSchemas;
        $needsApplicatorItems = $hasUnevaluatedItems && $hasApplicators;
        $needsApplicatorProperties = $hasUnevaluatedProperties && $hasApplicators;
        // prefixItems consumes the leading positions; `items` only needs the offset when both are
        // present in the same schema.
        $needsPrefixOffset = $hasPrefixItems && $hasItems;
        $needsMatcher = $hasContains || $hasNot || $hasIf || $hasOneOf || $hasAnyOf;
        $needsTypeMatcher = $hasType;
        $needsStringValidation = $hasMinLength || $hasMaxLength || $hasPattern || $hasFormat;
        $needsNumericValidation = $hasMinimum || $hasMaximum || $hasExclusiveMinimum || $hasExclusiveMaximum || $hasMultipleOf;

        // The emitted validator interprets this DTO's own constant, so the keyword *values* are
        // known here as well: only the branches those values can reach are worth emitting.
        $usedTypes = $this->collectSchemaKeywordStrings($constraints, 'type');
        $hasUnionType = $this->schemaKeywordHasListValue($constraints, 'type');
        // A union with a list member and an object member: a PHP list there is read as the JSON array it
        // almost always was, not also as an object keyed 0..n-1 — see openApiListBelongsToArrayBranch().
        $needsListBranchGate = $needsTypeMatcher
            && ($hasOneOf || $hasAnyOf)
            && in_array('array', $usedTypes, true)
            && in_array('object', $usedTypes, true);
        $usedFormats = $this->collectSchemaKeywordStrings($constraints, 'format');
        $usedContentEncodings = array_map('strtolower', $this->collectSchemaKeywordStrings($constraints, 'contentEncoding'));
        $usedNumericFormats = array_values(array_intersect($usedFormats, self::OPENAPI_NUMERIC_FORMATS));
        $needsNumericFormatValidation = $usedNumericFormats !== [];
        $needsCollectionCountValidation = $hasMinItems || $hasMaxItems || $hasUniqueItems || $hasMinProperties || $hasMaxProperties;
        $needsValueNormalization = $hasConst
            || $hasEnum
            || $hasType
            || $needsNumericValidation
            || $needsNumericFormatValidation
            || $needsStringValidation;
        $canHoldEnum = $valueKinds['enum'];
        $canHoldTemporal = $valueKinds['temporal'];
        $needsStructuralNormalization = $hasConst || $hasEnum || $hasRequired
            || $hasProperties
            || $hasPatternProperties
            || $hasPropertyNames
            || $hasDependentRequired
            || $hasDependentSchemas
            || $hasAdditionalProperties
            || $hasUnevaluatedProperties
            // These read a nested DTO's state, which is private: they need the payload view.
            // uniqueItems compares items by the payload they report; the property count and the
            // discriminator check read it the same way.
            || $hasUniqueItems
            || $needsCollectionCountValidation
            || $hasOneOf;
        // Skipping a nested DTO — it validates its own schema through its own callback — is a question
        // only a hydrated payload can raise. Over a raw decoded payload every value is an array or a
        // scalar, so the helper would be emitted to answer `false` at four call sites.
        $needsGeneratedDtoSkip = $payloadIsHydratedObject
            && ($hasProperties || $hasPrefixItems || $hasItems || $hasAdditionalProperties);
        // What the nested DTO cannot see is the union AROUND it: a member class checks its own object
        // keywords, never the `oneOf` / `anyOf` it is one branch of — only the enclosing schema can count
        // which branches the value matches. Skipped together with the rest, an overlapping `oneOf` whose
        // matched member had an interpreter of its own accepted `{}` as matching once. A `not` or an
        // `allOf` beside the properties is not around the class but part of it — the class checks it
        // itself, and judging it here too reported every violation twice.
        $needsNestedDtoApplicators = $judgesUnionsAroundNestedDtos && $needsGeneratedDtoSkip && ($hasOneOf || $hasAnyOf);
        // A subschema written AROUND the built class — the keywords beside `allOf: [$ref Coral]` — is no
        // part of the class's own check: the value is judged against it like any other, through its
        // payload view. Skipped, `required`, `minProperties`, `not`, `if` and every union beside the
        // reference went unchecked wherever the class carried an interpreter of its own.
        $judgesAroundNestedDtos = $needsGeneratedDtoSkip && $this->schemaUsesKeyword($constraints, self::AROUND_NESTED_DTO_MARKER);
        // The guard at each of the four places a nested value is walked into, emitted only when such a
        // value can be a DTO at all.
        $skipNestedDto = static function (
            string $accessor,
            string $schemaAccessor,
            string $pathExpression,
            string $indent = '                ',
            string $extraBeforeContinue = '',
        ) use (
            $needsGeneratedDtoSkip,
            $needsNestedDtoApplicators,
            $judgesAroundNestedDtos,
        ): string {
            if (!$needsGeneratedDtoSkip) {
                return '';
            }
            $notAround = $judgesAroundNestedDtos
                ? sprintf(
                    " && !(is_array(%s) && array_key_exists('%s', %s))",
                    $schemaAccessor,
                    self::AROUND_NESTED_DTO_MARKER,
                    $schemaAccessor,
                )
                : '';
            $applicators = $needsNestedDtoApplicators
                ? sprintf(
                    "%s    \$errors = [...\$errors, ...\$this->validateOpenApiApplicatorsAroundDto(%s, %s, %s, \$depth + 1)];\n",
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
        };

        // The value a union nothing matched is described by: an enum case as the scalar it holds.
        $mismatchValue = $canHoldEnum ? '$value instanceof \BackedEnum ? $value->value : $value' : '$value';

        $sections = [];

        // A self-referential schema is stored once and pointed at. Resolved here, at the single entry
        // point of the walk, so every position that can hold one — a property, an item, a branch — gets
        // it for free. The local keywords win over the stored ones: `nullable` is added at the marker.
        $resolveRecursiveRef = $resolvesRecursiveRefs
            ? <<<'PHP'

        $recursiveRef = $schema['x-openapi-recurse'] ?? null;
        if (is_string($recursiveRef) && defined(self::class . '::OPENAPI_RECURSIVE_SCHEMAS') && array_key_exists($recursiveRef, self::OPENAPI_RECURSIVE_SCHEMAS)) {
            /** @var array<string, mixed> $resolved */
            $resolved = self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef];
            $schema = [...$resolved, ...array_diff_key($schema, ['x-openapi-recurse' => true])];
        }
PHP
            : '';
        // A wire schema's reference to a generated class (`x-php-schema-of`, 5.0): that class's own wire
        // schema, read off its constant, as one more `allOf` member — what the reference says joins what
        // stands beside it, and an `unevaluated*` beside it sees what it evaluated. The two Laravel modes
        // judge a body by it, and so does the wire validator of symfony and yii3.
        if ($this->walkReadsWireSchemas()) {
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

        if (in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)) {
            $sections[] = <<<'PHP'
    /**
     * The validated data with every empty `[]` read as the `{}` it most likely was: the validator judged the raw
     * JSON, but `validated()` holds `{}` as `[]`, so a union member is matched against both readings — read as a
     * list alone, `{"b": {}}` failed a member's `b: {not: {type: array}}` and was built as the next one (5.3.4).
     *
     * @internal
     */
    public static function openApiEmptyArraysAsObjects(mixed $value): mixed
    {
        if ($value === []) {
            return new \stdClass();
        }
        if (!is_array($value)) {
            return $value;
        }
        $read = [];
        foreach ($value as $key => $item) {
            $read[$key] = self::openApiEmptyArraysAsObjects($item);
        }

        return $read;
    }

    /**
     * Whether the validated data matches `$schema` read with every map an object and every `[]` the empty list,
     * the shape the validator saw in the raw body: without it any array passed for an object, `"x": []` matched
     * `x: {$ref: Self}` beside another `oneOf` branch, the member was refused as matching twice and the next one
     * was built of the payload, a `TypeError` (5.3.8).
     *
     * @internal
     * @param array<string, mixed> $schema
     */
    public static function openApiMatchesWithMapsAsObjects(mixed $value, array $schema): bool
    {
        // A class that judges no raw body declares no flag, and reads every array as an object anyway.
        if (!property_exists(self::class, 'openApiJsonShapesKnown')) {
            return false;
        }
        $shapesKnown = self::$openApiJsonShapesKnown;
        self::$openApiJsonShapesKnown = true;
        // The member's own value is an object whatever it holds: `{}` too, which read as the empty list passed
        // every `required` of a member whose fold names no `type`.
        $read = self::openApiMapsAsObjects($value);
        try {
            return self::validateOpenApiNode(is_array($read) ? (object)$read : $read, $schema, '', 0) === [];
        } finally {
            self::$openApiJsonShapesKnown = $shapesKnown;
        }
    }

    private static function openApiMapsAsObjects(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $read = [];
        foreach ($value as $key => $item) {
            $read[$key] = self::openApiMapsAsObjects($item);
        }

        return $value === [] || array_is_list($value) ? $read : (object)$read;
    }

PHP;
            $sections[] = <<<'PHP'
    /**
     * The body's failures against the class's wire schema, each with the validator key it is reported under —
     * the one judge of a payload of this class (5.0).
     *
     * @internal called by `rules()` and `withValidator()`
     * @param array<array-key, mixed>|object $body the raw body decoded with its objects as `\stdClass`, or the
     *                                              validator's data where the raw body is not at hand
     * @return list<array{0: string, 1: string, 2: string}> the key, the sentence, and the failure's code (`type`,
     *                                                     `required`, … — `ValidationError` of the generator)
     */
    public static function openApiJudgeWire(array|object $body, bool $shapesKnown): array
    {
        self::$openApiJsonShapesKnown = $shapesKnown;
        self::$openApiScalarsFromStrings = !$shapesKnown;
        try {
            $errors = match (true) {
                is_array(self::OPENAPI_WIRE_SCHEMA) => self::validateOpenApiNode($body, self::OPENAPI_WIRE_SCHEMA, 'payload', 0),
                self::OPENAPI_WIRE_SCHEMA => [],
                default => ['payload must not be present'],
            };
        } finally {
            self::$openApiJsonShapesKnown = false;
            self::$openApiScalarsFromStrings = false;
        }

        return array_map(
            callback: static function (string $error): array {
                $violation = self::openApiViolation($error);

                return [self::openApiWireErrorKey($error), $violation['message'], $violation['code']];
            },
            array: array_values($errors),
        );
    }

    /**
     * The validator key a failure is reported under: the dotted path it names, as Laravel keys a rule's
     * failure — `field "roles"[0] …` under `roles.0`, `field "f".radius …` under `f.radius`; a key the body
     * should not have sent under its own name; the body as a whole under `payload`.
     */
    private static function openApiWireErrorKey(string $error): string
    {
        if (preg_match('/^(?:payload|field "(?:[^"\\\\]|\\\\.)*"(?:\.[^ .\[]+|\[\d+\])*) has (?:additional|unevaluated) property "(.*)" which is not allowed/s', $error, $match) === 1
            && str_starts_with($error, 'payload ')) {
            return $match[1];
        }
        if (preg_match('/^field "((?:[^"\\\\]|\\\\.)*)"((?:\.[^ .\[]+|\[\d+\])*)/s', $error, $match) !== 1) {
            return 'payload';
        }
        preg_match_all('/\.([^ .\[]+)|\[(\d+)\]/', $match[2], $segments, PREG_SET_ORDER);

        $key = implode('.', [stripslashes($match[1]), ...array_map(static fn(array $segment): string => ($segment[2] ?? '') !== '' ? $segment[2] : $segment[1], $segments)]);
        // A key the object below should not have sent is reported under its own path, as at the top.
        if (preg_match('/ has (?:additional|unevaluated) property "(.*)" which is not allowed/s', $error, $extra) === 1) {
            $key .= '.' . $extra[1];
        }

        return $key;
    }

    /**
     * The judge of a validator built from `rules()` alone: an implicit rule — it runs with its key absent too —
     * that asks `openApiJudgeWire()` of the whole payload, unless `withValidator()` judges it over the raw body.
     */
    public static function openApiWireJudgeRule(string $key): \Illuminate\Contracts\Validation\ValidationRule
    {
        return new class (self::class, $key) implements \Illuminate\Contracts\Validation\ValidationRule, \Illuminate\Contracts\Validation\ValidatorAwareRule {
            public bool $implicit = true;

            private ?\Illuminate\Validation\Validator $validator = null;

            /**
             * @param class-string $owner the DTO whose body this rule judges
             * @param string $key the payload key it is written under in the owner's `rules()`
             */
            public function __construct(private readonly string $owner, private readonly string $key)
            {
            }

            // `$self`, not the arrow on `$this`: the Laravel modes write this trait in static form, which turns
            // every such arrow into `self::` (`laravelStaticizeEmittedInterpreter()`).
            public function setValidator(\Illuminate\Contracts\Validation\Validator $validator): static
            {
                $self = $this;
                $self->validator = $validator instanceof \Illuminate\Validation\Validator ? $validator : null;

                return $self;
            }

            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                $self = $this;
                $validator = $self->validator;
                $owner = $self->owner;
                // laravel-data merges a nested class's rules into its parent's under the parent's path
                // (`logs.*.author`): the parent's own judge covers that value, so the copy steps aside.
                if ($attribute !== $self->key || $validator === null || ($validator->customValues[$owner::openApiJudgedByHookKey()] ?? false) === true) {
                    return;
                }
                /** @var array<string, mixed> $payload */
                $payload = (static function (\Illuminate\Validation\Validator $bound): array {
                    return (function (): array {
                        $validator = $this;

                        return $validator->replacePlaceholders($validator->getData());
                    })->call($bound);
                })($validator);
                foreach ($owner::openApiJudgeWire($payload, false) as [$key, $message]) {
                    $validator->errors()->add($key, $message);
                }
            }
        };
    }

    /** @internal the custom value `withValidator()` marks a validator with */
    public static function openApiJudgedByHookKey(): string
    {
        return "\0openapi-wire-judged-by-hook";
    }

    /** @internal the key the judge is written under in the `rules()` of a class with no property to carry it */
    public static function openApiWireJudgeKey(): string
    {
        return "\0openapi-wire-judge";
    }
PHP;
        }
        if ($this->walkReadsWireSchemas()) {
            $sections[] = <<<'PHP'
    /**
     * Whether a node lets a value of `$kind` (`object`, `array`) through as far as its `type` and the `type`s of its
     * `allOf` members and `oneOf` / `anyOf` branches tell — every member, and one branch at least. A keyword it
     * cannot weigh this way lets it through.
     *
     * @param array<string, mixed> $schema
     */
    private static function openApiAdmitsKind(array $schema, string $kind, int $depth = 0): bool
    {
        if ($depth > 16) {
            return true;
        }
        $type = (array)($schema['type'] ?? []);
        if ($type !== [] && !in_array($kind, $type, true)) {
            return false;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            if ($member === false || (is_array($member) && !self::openApiAdmitsKind(self::openApiWithWireSchemaOf($member), $kind, $depth + 1))) {
                return false;
            }
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches) || $branches === []) {
                continue;
            }
            $admitted = false;
            foreach ($branches as $branch) {
                if ($branch === true || (is_array($branch) && self::openApiAdmitsKind(self::openApiWithWireSchemaOf($branch), $kind, $depth + 1))) {
                    $admitted = true;
                    break;
                }
            }
            if (!$admitted) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a node asks for an object alone — its `type`, or, where it states none, an `allOf` member's
     * or every branch of a `oneOf` / `anyOf`, a generated class named by `x-php-schema-of` included. There
     * `[]` is the empty object a PHP client sends (`json_encode([])`), and the node's own `minProperties` /
     * `required` judge it as one: beside `allOf: [$ref One]` the member took `[]` as the empty object while
     * `minProperties: 2` beside it read the list and let it through (5.3.4).
     *
     * @param array<string, mixed> $schema
     */
    private static function openApiPinsObjectAlone(array $schema, int $depth = 0): bool
    {
        $type = (array)($schema['type'] ?? []);
        if ($type !== []) {
            return in_array('object', $type, true) && !in_array('array', $type, true);
        }
        if ($depth > 16) {
            return false;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            if (is_array($member) && self::openApiPinsObjectAlone(self::openApiWithWireSchemaOf($member), $depth + 1)) {
                return true;
            }
        }
        // An `if` that asks for an object alone beside an `else` that does too: a value either matched the `if`, an
        // object, or must pass the `else`, an object as well. `if` read `[]` as the object and `then` judged it
        // as the list, so `then: {required: [b]}` passed (5.3.4).
        if (
            is_array($schema['if'] ?? null)
            && is_array($schema['else'] ?? null)
            && self::openApiPinsObjectAlone(self::openApiWithWireSchemaOf($schema['if']), $depth + 1)
            && self::openApiPinsObjectAlone(self::openApiWithWireSchemaOf($schema['else']), $depth + 1)
        ) {
            return true;
        }
        // A union every branch of which asks for an object alone asks for one too.
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches) || $branches === []) {
                continue;
            }
            $allObjects = true;
            foreach ($branches as $branch) {
                if (!is_array($branch) || !self::openApiPinsObjectAlone(self::openApiWithWireSchemaOf($branch), $depth + 1)) {
                    $allObjects = false;
                    break;
                }
            }
            if ($allObjects) {
                return true;
            }
        }

        return false;
    }

    /**
     * A node naming a generated class's wire schema (`x-php-schema-of`) as that schema joined, as one more
     * `allOf` member, to what stands beside it — for the validation walk and for the walk that collects
     * what an applicator evaluated alike, so an `unevaluated*` beside the reference sees its keys. A node
     * naming a definition (`x-php-def`, a cycle of schemas no class carries, written once under the `$defs`
     * of the wire schema of `x-php-def-of`) joins that definition the same way: each level of the data is
     * judged by it, and the walk ends where the data does.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function openApiWithWireSchemaOf(array $schema): array
    {
        $definition = $schema['x-php-def'] ?? null;
        $definitionOwner = $schema['x-php-def-of'] ?? null;
        if (is_string($definition) && is_string($definitionOwner)) {
            /** @var array<string, mixed>|bool $ownerWire */
            $ownerWire = constant(self::openApiClassName($definitionOwner) . '::OPENAPI_WIRE_SCHEMA');
            $definitions = is_array($ownerWire) && is_array($ownerWire['$defs'] ?? null) ? $ownerWire['$defs'] : [];
            if (!array_key_exists($definition, $definitions)) {
                // Named and not there: an owner generated by another run, or a generator defect. Never a silent pass.
                throw new \LogicException(sprintf('A wire schema names the definition %s of %s, which carries none: regenerate both.', $definition, $definitionOwner));
            }
            $defined = $definitions[$definition];
            $schema = array_diff_key($schema, ['x-php-def' => true, 'x-php-def-of' => true]);
            $schema['allOf'] = [...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []), is_array($defined) ? $defined : ($defined ? [] : ['not' => []])];
        }
        $wireClass = $schema['x-php-schema-of'] ?? null;
        if (!is_string($wireClass)) {
            return $schema;
        }
        /** @var array<string, mixed>|bool $wire */
        $wire = constant(self::openApiClassName($wireClass) . '::OPENAPI_WIRE_SCHEMA');
        $beside = array_diff_key($schema, ['x-php-schema-of' => true]);

        return [...$beside, 'allOf' => [...(is_array($beside['allOf'] ?? null) ? $beside['allOf'] : []), is_array($wire) ? $wire : ($wire ? [] : ['not' => []])]];
    }
PHP;
            $sections[] = <<<'PHP'
    /**
     * A scalar sent as a string — a form field, a query value — as the number or boolean the schema's type
     * reads it as: `"5"` an integer, `"1.5"` a number, `"0"`/`"1"` (and `0`/`1`) a boolean. Anything else
     * stays as it was, so it fails the type it does not spell.
     */
    private function openApiScalarFromString(mixed $value, mixed $type): mixed
    {
        $types = is_array($type) ? $type : [$type];
        if (is_string($value) && in_array('integer', $types, true) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int)$value;
        }
        if (is_string($value) && in_array('number', $types, true) && is_numeric($value)) {
            return $value + 0;
        }
        if (in_array('boolean', $types, true) && !in_array('integer', $types, true) && !in_array('number', $types, true) && in_array($value, [0, 1, '0', '1'], true)) {
            return (bool)(int)$value;
        }

        return $value;
    }
PHP;
        }

        // A scalar against a schema that says nothing but its type — a map's or a list's items, most often —
        // is judged by its type alone: the whole walk asks every keyword in turn, and a map of seven integers
        // cost seven such walks (5.3.1). After the reading of a string as a scalar above, before anything else.
        // An empty schema says nothing at all: every value passes it.
        $scalarTypeFastPath = <<<'PHP'

        if ($schema === []) {
            return [];
        }
PHP;
        if ($hasType) {
            $scalarTypeFastPath .= "\n" . <<<'PHP'

        if (is_scalar($value) && count($schema) === 1 && is_string($schema['type'] ?? null)) {
            return $this->matchesOpenApiCallbackType($value, $schema['type']) ? [] : [$this->openApiTypeError($path, $value, $schema['type'])];
        }
PHP;
        }
        $scalarTypeFastPath .= "\n";
        // symfony and yii3 judge the values PHP built, where the JSON `[1]` and `{"0": 1}` are one array: read
        // only as a map, a list failed `not: {type: object}`, an `if` or a `oneOf` that runtime, reading the body
        // as sent, passes. A value is refused only when it fails read both ways — a non-empty list as a map
        // first, as it always was, then as the JSON array it most likely was (README.support-matrix).
        $readsListsBothWays = !$readsRawJsonShapes
            && in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true);
        // laravel and laravel-data read `[]` both ways as well: the `{}` a PHP client sends, and the empty list —
        // inside the list branch of a union, `not: {type: object}` refused the `[]` runtime passes (5.3.4).
        $readsTwice = $readsListsBothWays || $readsRawJsonShapes;
        $entryBody = $readsTwice
            ? <<<'PHP'
        try {
            $errors = $this->validateOpenApiNodeUnchecked($value, $schema, $path, $depth);
            if ($errors === []) {
                return [];
            }
            self::openApiListsAreArrays(true);
            try {
                return $this->validateOpenApiNodeUnchecked($value, $schema, $path, $depth) === [] ? [] : $errors;
            } finally {
                self::openApiListsAreArrays(false);
            }
        } catch (\OverflowException $error) {
            return [$error->getMessage()];
        }
PHP
            : <<<'PHP'
        try {
            return $this->validateOpenApiNodeUnchecked($value, $schema, $path, $depth);
        } catch (\OverflowException $error) {
            return [$error->getMessage()];
        }
PHP;
        $sections[] = <<<PHP
    /**
     * @param array<string, mixed> \$schema
     * @return array<int, string>
     */
    private function validateOpenApiNode(mixed \$value, array \$schema, string \$path, int \$depth): array
    {
        if (\$depth > 0) {
            return \$this->validateOpenApiNodeUnchecked(\$value, \$schema, \$path, \$depth);
        }
{$entryBody}
    }

    /**
     * @param array<string, mixed> \$schema
     * @return array<int, string>
     */
    private function validateOpenApiNodeUnchecked(mixed \$value, array \$schema, string \$path, int \$depth): array
    {
        // An incomplete check is not a branch mismatch: not/if/anyOf must not invert or swallow it.
        if (\$depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            throw new \\OverflowException(\$path . ' exceeds maximum validation depth.');
        }
{$resolveRecursiveRef}{$scalarTypeFastPath}
        \$errors = [];
PHP;

        // The local setup lines belong to the same statement group as `$errors = []`, so they are
        // appended to that section instead of becoming blank-line separated sections of their own.
        $prologue = [];
        if ($needsValueNormalization) {
            // With neither enums nor dates in play there is nothing to normalize, so skip the hop.
            $prologue[] = $canHoldEnum || $canHoldTemporal
                ? '        $normalizedValue = $this->normalizeOpenApiCallbackValue($value, $schema);'
                : '        $normalizedValue = $value;';
        }

        if ($needsStructuralNormalization) {
            $prologue[] = '        $structuredValue = $this->normalizeOpenApiStructuralValue($value);';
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
            $prologue[] = ($readsRawJsonShapes ? <<<'PHP'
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
        }

        if ($prologue !== []) {
            $sections[array_key_last($sections)] .= "\n" . implode("\n", $prologue);
        }

        // A value of the wrong type is told so once (5.3.7), as `DtoValidator` tells it: the `type` check
        // below refuses it, and "must be one of: 0, 1." beside "must be of type integer." was noise.
        $typeGuard = '';
        if ($hasType && ($hasConst || $hasEnum)) {
            // The null `nullable: true` admits passes the type check below, so it is no wrong type here.
            $nullAdmitted = $hasNullable ? "\n            && !(\$value === null && (\$schema['nullable'] ?? false) === true)" : '';
            $sections[] = <<<PHP
        \$wrongType = array_key_exists('type', \$schema){$nullAdmitted}
            && array_filter((array)\$schema['type'], fn(mixed \$candidateType): bool => is_string(\$candidateType) && \$this->matchesOpenApiCallbackType(\$normalizedValue, \$candidateType)) === [];
PHP;
            $typeGuard = ' && !$wrongType';
        }

        if ($hasConst) {
            $sections[] = <<<PHP
        if (array_key_exists('const', \$schema){$typeGuard}) {
            \$errors = [...\$errors, ...\$this->openApiConstErrors(\$path, \$normalizedValue, \$schema['const'])];
        }
PHP;
        }

        if ($hasEnum) {
            $sections[] = <<<PHP
        if (is_array(\$schema['enum'] ?? null){$typeGuard}) {
            \$errors = [...\$errors, ...\$this->openApiEnumErrors(\$path, \$normalizedValue, \$schema['enum'])];
        }
PHP;
        }

        // A member held as the decoded value — an inline union nested in an outer one, whose classes
        // nothing builds — has no class to ask: the tag is read from its keys, a missing or unknown one
        // is refused, and the member it names must be the branch that matched (`x-discriminator-branches`,
        // the branch index per tag). Under `anyOf` that branch is judged on its own.
        $decodedDiscriminatorCheck = $this->schemaUsesKeyword($constraints, 'x-discriminator-map')
            ? <<<'PHP'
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
PHP
            : '';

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
                            if (!$value instanceof $expectedFqcn) {
                                $errors[] = sprintf(ValidationError::DiscriminatorClass->template(), $path, $discriminatorProperty);
                            }
                        }
                    }
                }
PHP . $decodedDiscriminatorCheck;
        // A decoded object (`stdClass`) has no class either: it goes to the decoded check, not `instanceof`.
        $discriminatorCheck = str_replace(
            search: '__DECODED_OBJECT_GUARD__',
            replace: $decodedDiscriminatorCheck !== '' ? ' && !$value instanceof \stdClass' : '',
            subject: $discriminatorCheck,
        );

        if ($hasOneOf) {
            // Mirror the runtime validator: a branch whose declared type cannot match is skipped
            // instead of contributing a misleading "must be of type ..." reason.
            $oneOfTypeGate = $needsTypeMatcher
                ? <<<'PHP'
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

PHP
                : '';
            $oneOfTypeGate .= $needsListBranchGate
                ? <<<'PHP'
                if ($this->openApiListBelongsToArrayBranch($normalizedValue, $schema['oneOf'], $branch)) {
                    continue;
                }

PHP
                : '';
            $nullableInit = $needsTypeMatcher ? "\n            \$nullableBranchAdmitsNull = false;" : '';
            $nullableFold = $needsTypeMatcher
                ? "\n\n            if (\$matchingBranches === 0 && \$nullableBranchAdmitsNull) {\n                \$matchingBranches = 1;\n            }"
                : '';
            // A hydrated date has lost its wire shape, and each branch renders it in that branch's own
            // format — so `format: date` and `format: date-time` both matched it. On the wire the two
            // never overlap, so among the temporal branches one match is all a date can have.
            $temporalMatchCount = $canHoldTemporal
                ? <<<'PHP'
                    if ($value instanceof \DateTimeInterface && in_array($branch['format'] ?? null, ['date', 'date-time'], true)) {
                        $temporalBranchMatched = true;
                        continue;
                    }

PHP
                : '';
            $temporalMatchInit = $canHoldTemporal ? "\n            \$temporalBranchMatched = false;" : '';
            $temporalMatchFold = $canHoldTemporal
                ? "\n\n            if (\$temporalBranchMatched) {\n                \$matchingBranches++;\n            }"
                : '';
            // A branch a generated class checks, which the interpreter cannot judge: a value of its
            // type may be it. Counted apart, it neither fails the union nor makes a second match.
            $usesCheckedByClass = $this->schemaUsesKeyword($constraints, 'x-php-checked-by-class');
            $oneOfCheckedByClass = $usesCheckedByClass
                ? <<<'PHP'
                if (($branch['x-php-checked-by-class'] ?? false) === true) {
                    if ($this->openApiValueFitsCheckedByClassBranch($value, $branch, $path, $depth)) {
                        $undecidedBranches++;
                    }
                    continue;
                }


PHP
                : '';
            $undecidedInit = $usesCheckedByClass ? "\n            \$undecidedBranches = 0;" : '';
            // The decoded-value discriminator check asks WHICH branch matched, not only how many.
            $tracksMatchedBranch = $decodedDiscriminatorCheck !== '';
            $matchedBranchInit = $tracksMatchedBranch ? "\n            \$matchedBranchIndex = null;" : '';
            $branchLoopKey = $tracksMatchedBranch ? '$branchIndex => ' : '';
            $recordMatchedBranch = $tracksMatchedBranch ? "\n                        \$matchedBranchIndex = \$branchIndex;" : '';
            $recordMatchedBranchInNodePath = $tracksMatchedBranch ? "\n                    \$matchedBranchIndex = \$branchIndex;" : '';
            // A decoded object whose tag names a member branch is judged against THAT member only: members
            // that overlap apart from the tag both fit it, and counting both refused every valid payload
            // as matching more than one branch, where the discriminated union is one match.
            $decodedRouteInit = $tracksMatchedBranch
                ? <<<'PHP'

            $routedBranchIndex = null;
            if (
                is_array($schema['x-discriminator-branches'] ?? null)
                && is_string($schema['x-discriminator-property'] ?? null)
                && ((is_array($value) && !array_is_list($value)) || $value instanceof \stdClass)
            ) {
                $routedTag = ((array)$value)[$schema['x-discriminator-property']] ?? null;
                $routedBranchIndex = is_scalar($routedTag) ? ($schema['x-discriminator-branches'][(string)$routedTag] ?? null) : null;
            }
PHP
                : '';
            $decodedRouteSkip = $tracksMatchedBranch
                ? <<<'PHP'
                if (
                    is_int($routedBranchIndex)
                    && $branchIndex !== $routedBranchIndex
                    && in_array($branchIndex, $schema['x-discriminator-branches'], true)
                ) {
                    continue;
                }

PHP
                : '';
            // Symfony: a class branch carrying its schema written out (`x-php-raw-object`) judges the raw
            // object the serializer left it against that schema, as `anyOf` does — "is that class"
            // refused every decoded object, the valid ones included. A built object is still judged by
            // its class alone.
            $oneOfRawObject = $this->schemaUsesKeyword($constraints, 'x-php-raw-object')
                ? <<<'PHP'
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
                            $branchErrors = [...$branchErrors, ...$errorsForBranch];
                        }
                    }
PHP
                : '';
            $noMatchCondition = $usesCheckedByClass ? '$matchingBranches === 0 && $undecidedBranches === 0' : '$matchingBranches === 0';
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

                \$branchErrors = [...\$branchErrors, ...\$errorsForBranch];
            }{$temporalMatchFold}{$nullableFold}

            if (\$matchingBranches > 1) {
                \$errors[] = sprintf(ValidationError::SeveralOneOfBranches->template(), \$path);
            } elseif ({$noMatchCondition}) {
                \$errors = \$branchErrors === []
                    ? [...\$errors, \$this->openApiUnionMismatchError(\$path, 'oneOf', \$schema['oneOf'], {$mismatchValue})]
                    : [...\$errors, ...array_values(array_unique(\$branchErrors))];
            }

            if (\$matchingBranches === 1) {
{$discriminatorCheck}
            }
        }
PHP;
        }

        if ($hasType) {
            $unionTypeBranch = match (true) {
                !$hasUnionType => '',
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
            $nullableTypeGuard = $hasNullable
                ? " && !(\$value === null && (\$schema['nullable'] ?? false) === true)"
                : '';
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
        }

        if ($needsNumericValidation) {
            // Per keyword, like the string block below. One shared gate emitted all five checks for
            // a schema carrying one of them, so a `minimum: 10` property was also asked about
            // `exclusiveMinimum`, `exclusiveMaximum` and `multipleOf` — keywords the document never
            // wrote. The verdict was the same; the generated method was 40 lines longer than the spec.
            $numericKeywords = array_values(array_filter(
                array: ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'],
                callback: fn(string $keyword): bool => $this->schemaUsesKeyword($constraints, $keyword),
            ));
            $numericKeywordList = "'" . implode("', '", $numericKeywords) . "'";

            // The bounds are read in their canonical form only: `SchemaNormalizer` writes a 3.0 boolean
            // `exclusiveMinimum` as the numeric one and a number written as a string as the number.
            $sections[] = sprintf(
                "        if ((is_int(\$normalizedValue) || is_float(\$normalizedValue)) && \$this->schemaHasAnyOpenApiKey(\$schema, [%s])) {\n            \$errors = [...\$errors, ...\$this->openApiNumericErrors(\$path, \$normalizedValue, \$schema)];\n        }",
                $numericKeywordList,
            );
        }

        if ($needsNumericFormatValidation) {
            $sections[] = <<<'PHP'
        if ((is_int($normalizedValue) || is_float($normalizedValue)) && is_string($format = $schema['format'] ?? null)) {
            $errors = [...$errors, ...$this->validateOpenApiNumericFormat($path, $normalizedValue, $format)];
        }
PHP;
        }

        if ($needsStringValidation) {
            // Only the string keywords this schema actually uses get a check (and only then does
            // the block need the length reader at all).
            $stringKeywords = array_values(array_filter(
                array: ['minLength', 'maxLength', 'pattern', 'format'],
                callback: fn(string $keyword): bool => $this->schemaUsesKeyword($constraints, $keyword),
            ));
            $stringKeywordList = "'" . implode("', '", $stringKeywords) . "'";

            $lengthChecks = $hasMinLength || $hasMaxLength ? <<<'PHP'
            $length = mb_strlen($normalizedValue);
            $errors = [...$errors, ...$this->openApiLengthErrors($path, $length, $schema)];

PHP : '';
            // A value already too long is refused, and the length was the cheap question: running the
            // pattern over it as well let a long value buy a full backtrack-limit burn.
            $withinMaxLength = $hasMaxLength ? '(($maxLength = $this->openApiIntConstraint($schema[\'maxLength\'] ?? null)) === null || $length <= $maxLength) && ' : '';
            // A pattern `preg_match()` could not RUN has no verdict, so it is thrown like the depth
            // limit: `not`, `if` and `contains` read errors as "did not match" and passed a value the
            // engine gave up on, and the throw also ends the walk — the next item of a long list would
            // burn the whole backtrack limit again. Invalid UTF-8 in the value is thrown with it.
            // A pattern PCRE cannot COMPILE (`PREG_INTERNAL_ERROR`: valid ECMA-262 such as an
            // unbounded lookbehind) is a fact about the document, not an unfinished check: it stays
            // an ordinary error, so a branch carrying it fails and a sibling still decides, as it did
            // before run-time failures refused — the runtime validator draws the same line.
            $patternCheck = $hasPattern ? <<<PHP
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

PHP : '';

            // Only a STRING format has an arm, and only then is `isValidOpenApiStringFormat()` emitted
            // (below). `format: int64` alone wrote the call without the method, so a wrong-typed value
            // ended in "Call to undefined method" instead of a violation.
            $hasStringFormatArm = array_intersect($usedFormats, self::OPENAPI_STRING_FORMATS) !== [];
            $formatCheck = $hasFormat && $hasStringFormatArm ? <<<'PHP'
            if (is_string($format = $schema['format'] ?? null) && !$this->isValidOpenApiStringFormat($normalizedValue, $format)) {
                $errors[] = sprintf(ValidationError::Format->template(), $path, $format);
            }

PHP : '';

            $stringBody = rtrim($lengthChecks . $patternCheck . $formatCheck, "\n");
            $sections[] = <<<PHP
        if (is_string(\$normalizedValue) && \$this->schemaHasAnyOpenApiKey(\$schema, [{$stringKeywordList}])) {
{$stringBody}
        }
PHP;
        }

        if ($hasContentEncoding || $hasContentMediaType || $hasContentSchema) {
            $sections[] = <<<'PHP'
        if (is_string($value) && $this->schemaHasAnyOpenApiKey($schema, ['contentEncoding', 'contentMediaType', 'contentSchema'])) {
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
        }

        if ($needsCollectionCountValidation) {
            // Over a raw body a non-empty array is a JSON array: no properties to count. `[]` where `type`
            // pins `object` alone is the empty object a PHP client sends, `json_encode([])`, and counts.
            $rawShapeCount = $readsRawJsonShapes ? <<<'PHP'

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
                replace: $readsRawJsonShapes
                    ? 'self::openApiListsAreArrays() ? $valueArray : array_map(static fn(mixed $item): mixed => $item === [] ? new \stdClass() : $item, $valueArray)'
                    : '$valueArray',
                subject: $sections[array_key_last($sections)],
            );
        }

        if ($hasRequired) {
            // A wire schema keeps a required `readOnly` property required, for a response; this walk judges a
            // request, which does not send one.
            $requestSkipsReadOnly = $this->walkReadsWireSchemas()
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
        }

        if ($needsObjectTracking) {
            $sections[] = <<<'PHP'
        $definedProperties = [];
        $patternMatchedProperties = [];
PHP;
        }

        if ($hasProperties) {
            $trackDefined = $needsObjectTracking
                ? "                \$definedProperties[\$propertyName] = true;\n"
                : '';
            $skipNestedDtoProperty = $skipNestedDto(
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
{$skipNestedDtoProperty}                \$errors = [
                    ...\$errors,
                    ...\$this->validateOpenApiNode(\$structuredValue[\$propertyName], \$propertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1),
                ];
            }
        }
PHP;
        }

        if ($hasPatternProperties) {
            $trackPatternMatched = $needsObjectTracking
                ? "                    \$patternMatchedProperties[\$propertyName] = true;\n"
                : '';
            $sections[] = <<<PHP
        if (is_array(\$schema['patternProperties'] ?? null) && is_array(\$structuredValue)) {
            foreach (\$schema['patternProperties'] as \$pattern => \$propertySchema) {
                // A boolean schema: `true` takes every value — the key is still one the pattern matched, which
                // `additionalProperties` leaves alone — and `false` none (5.3.4).
                if (is_bool(\$propertySchema)) {
                    \$propertySchema = \$propertySchema ? [] : ['not' => []];
                }
                if (!is_string(\$pattern) || !is_array(\$propertySchema)) {
                    continue;
                }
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
{$trackPatternMatched}                    \$errors = [
                        ...\$errors,
                        ...\$this->validateOpenApiNode(\$propertyValue, \$propertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1),
                    ];
                }
            }
        }
PHP;
        }

        if ($hasPropertyNames) {
            $sections[] = <<<'PHP'
        if (is_array($schema['propertyNames'] ?? null) && is_array($structuredValue)) {
            foreach (array_keys($structuredValue) as $propertyName) {
                $propertyName = (string)$propertyName;
                $errors = [
                    ...$errors,
                    ...$this->validateOpenApiNode($propertyName, $schema['propertyNames'], sprintf('%s key "%s"', $path, $propertyName), $depth + 1),
                ];
            }
        }
PHP;
        }

        if ($hasDependentRequired) {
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
        }

        if ($hasDependentSchemas) {
            $sections[] = <<<'PHP'
        if (is_array($schema['dependentSchemas'] ?? null) && is_array($structuredValue)) {
            foreach ($schema['dependentSchemas'] as $propertyName => $depSchema) {
                $propertyName = (string)$propertyName;
                if (!is_array($depSchema) || !array_key_exists($propertyName, $structuredValue)) {
                    continue;
                }
                $errors = [...$errors, ...$this->validateOpenApiNode($value, $depSchema, $path, $depth + 1)];
            }
        }
PHP;
        }

        if ($hasNot) {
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
        }

        if ($hasIf) {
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
        }

        if ($needsListLogic) {
            $listDeclarations = ['        $listValue = is_array($value) && array_is_list($value);'];
            if ($needsItemIndexTracking) {
                $listDeclarations[] = '        $evaluatedItemIndices = [];';
            }
            if ($needsPrefixOffset) {
                $listDeclarations[] = '        $prefixCount = 0;';
            }
            $sections[] = implode("\n", $listDeclarations);
        }

        if ($hasPrefixItems) {
            $prefixOffsetAssignment = $needsPrefixOffset
                ? "            \$prefixCount = count(\$schema['prefixItems']);\n"
                : '';
            $trackPrefixIndex = $needsItemIndexTracking
                ? "                \$evaluatedItemIndices[\$index] = true;\n"
                : '';
            $skipNestedDtoPrefixItem = $skipNestedDto(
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
{$trackPrefixIndex}{$skipNestedDtoPrefixItem}                \$errors = [
                    ...\$errors,
                    ...\$this->validateOpenApiNode(\$value[\$index], \$itemSchema, \$path . '[' . \$index . ']', \$depth + 1),
                ];
            }
        }
PHP;
        }

        if ($hasItems) {
            $skipPrefixItems = $needsPrefixOffset
                ? "                if (\$index < \$prefixCount) {\n                    continue;\n                }\n"
                : '';
            $trackItemIndex = $needsItemIndexTracking
                ? "                \$evaluatedItemIndices[\$index] = true;\n"
                : '';
            $skipNestedDtoItem = $skipNestedDto(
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
            }
        }
PHP;
            $sections[] = <<<PHP
        if (\$listValue && is_array(\$schema['items'] ?? null)) {
            foreach (\$value as \$index => \$itemValue) {
{$skipPrefixItems}{$trackItemIndex}{$skipNestedDtoItem}                \$errors = [
                    ...\$errors,
                    ...\$this->validateOpenApiNode(\$itemValue, \$schema['items'], \$path . '[' . \$index . ']', \$depth + 1),
                ];
            }
        }
PHP;
        }

        if ($hasContains) {
            $trackContainsIndex = $needsItemIndexTracking
                ? "                    \$evaluatedItemIndices[\$index] = true;\n"
                : '';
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
        }

        if ($hasAllOf) {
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

                $errors = [...$errors, ...$this->validateOpenApiNode($value, $branch, $path, $depth + 1)];
            }
        }
PHP;
        }

        if ($hasAnyOf) {
            // Property-level anyOf becomes #[Assert\AtLeastOneOf]; only a nested one reaches the
            // constant, and then it is on the callback to check it — same shape as oneOf, except
            // one matching branch is enough.
            $anyOfTypeGate = $needsTypeMatcher
                ? <<<'PHP'
                if (
                    array_key_exists('type', $branch)
                    && !($normalizedValue === null && ($branch['nullable'] ?? false) === true)
                    && !$this->matchesOpenApiCallbackType($normalizedValue, $branch['type'])
                ) {
                    continue;
                }

PHP
                : '';
            $anyOfTypeGate .= $needsListBranchGate
                ? <<<'PHP'
                if ($this->openApiListBelongsToArrayBranch($normalizedValue, $schema['anyOf'], $branch)) {
                    continue;
                }

PHP
                : '';
            // A branch naming a generated class (Symfony mode only) is "is that class": the class checked
            // itself. Without this arm the branch had no keyword to fail and matched every value, so it
            // took the scalar branches beside it along. A raw object nothing turned into an object
            // class cannot be told from it and is not judged — the runtime validator's rule. No array
            // is an enum case, and a non-empty list is no object: `[""]` matched `anyOf: [$ref
            // EnumClass, {type: array, items: {minLength: 1}}]` through the class branch.
            // Symfony: a class held beside `array` (`array|Pet`) carries its schema written out
            // (`x-php-raw-object`): the serializer falls back to the array when it cannot build the class,
            // and such a raw object is judged against that schema instead of passed.
            $anyOfClassBranch = $this->schemaUsesKeyword($constraints, 'x-php-raw-object')
                ? <<<'PHP'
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
                        $anyOfErrors = [...$anyOfErrors, ...$errorsForBranch];
                    }
                    continue;
                }

PHP
                : '';
            $anyOfClassBranch = $anyOfClassBranch !== '' || !$this->schemaUsesKeyword($constraints, 'x-php-instanceof')
                ? $anyOfClassBranch
                : <<<'PHP'
                if (is_string($branchClass = $branch['x-php-instanceof'] ?? null) && $branchClass !== '') {
                    $branchFqcn = self::openApiClassName($branchClass);
                    $rawObject = (is_array($value) && ($value === [] || !array_is_list($value))) || $value instanceof \stdClass;
                    $nullBranch = $value === null && ($branch['nullable'] ?? false) === true;
                    if ((is_object($value) && $value instanceof $branchFqcn) || ($rawObject && !enum_exists($branchFqcn)) || $nullBranch) {
                        $anyOfMatched = true;
                        break;
                    }
                    continue;
                }

PHP;
            $anyOfCheckedByClass = $this->schemaUsesKeyword($constraints, 'x-php-checked-by-class')
                ? <<<'PHP'
                if (($branch['x-php-checked-by-class'] ?? false) === true) {
                    if ($this->openApiValueFitsCheckedByClassBranch($value, $branch, $path, $depth)) {
                        $anyOfMatched = true;
                        break;
                    }
                    continue;
                }


PHP
                : '';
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

                \$anyOfErrors = [...\$anyOfErrors, ...\$errorsForBranch];
            }

            if (!\$anyOfMatched) {
                \$errors = \$anyOfErrors === []
                    ? [...\$errors, \$this->openApiUnionMismatchError(\$path, 'anyOf', \$schema['anyOf'], {$mismatchValue})]
                    : [...\$errors, ...array_values(array_unique(\$anyOfErrors))];
            }
        }
PHP;
        }

        if ($this->discriminatorStandsWithoutOneOf($constraints)) {
            $standaloneDiscriminatorCheck = (string)preg_replace('/^    /m', '', $discriminatorCheck);
            // No `oneOf` here, so no branch is known to have matched: the decoded check judges the member itself.
            $standaloneMatchedBranchInit = $decodedDiscriminatorCheck !== '' ? "\n            \$matchedBranchIndex = null;" : '';
            $sections[] = <<<PHP
        if (!is_array(\$schema['oneOf'] ?? null) && !is_array(\$schema['allOf'] ?? null)) {{$standaloneMatchedBranchInit}
{$standaloneDiscriminatorCheck}
        }
PHP;
        }

        if ($hasUnevaluatedItems) {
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

                    continue;
                }

                if (!is_array($unevaluatedItemsSchema)) {
                    continue;
                }

%s                $errors = [
                    ...$errors,
                    ...$this->validateOpenApiNode($itemValue, $unevaluatedItemsSchema, $path . '[' . $index . ']', $depth + 1),
                ];
            }
        }
PHP,
                $needsApplicatorItems ? "            \$evaluatedItemIndices += \$this->collectOpenApiApplicatorItems(\$value, \$schema, \$depth);\n" : '',
                $skipNestedDto(
                    accessor: '$itemValue',
                    schemaAccessor: '$unevaluatedItemsSchema',
                    pathExpression: "\$path . '[' . \$index . ']'",
                ),
            );
        }

        if ($hasAdditionalProperties || $hasUnevaluatedProperties) {
            $sections[] = <<<'PHP'
        if (is_array($structuredValue)) {
            $extraPropertySchema = $schema['additionalProperties'] ?? null;
            $unevaluatedProperties = $schema['unevaluatedProperties'] ?? null;
            $evaluatedProperties = $definedProperties + $patternMatchedProperties;
            // `additionalProperties` reads its siblings alone: a name an applicator evaluates (`dependentSchemas`,
            // `allOf`) is still additional to it (5.3.4).
            $adjacentProperties = $evaluatedProperties;
PHP;
            if ($needsApplicatorProperties) {
                // Only where this node reads `unevaluatedProperties`: `additionalProperties` never sees
                // what an applicator evaluates, and the walker shared by every DTO of a namespace meets
                // nodes with and without the keyword.
                $sections[] = <<<'PHP'
            if ($unevaluatedProperties !== null) {
                $evaluatedProperties += $this->collectOpenApiApplicatorProperties($value, $structuredValue, $schema, $depth);
            }
PHP;
            }

            if ($hasAdditionalProperties) {
                $skipNestedDtoExtra = $skipNestedDto(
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
                        continue;
                    }
{$skipNestedDtoExtra}                    \$errors = [
                        ...\$errors,
                        ...\$this->validateOpenApiNode(\$propertyValue, \$extraPropertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1),
                    ];
                    \$evaluatedProperties[\$propertyName] = true;
                }
            }
PHP;
            }

            if ($hasUnevaluatedProperties) {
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
                    }
                }
            } elseif (is_array($unevaluatedProperties)) {
                foreach ($structuredValue as $propertyName => $propertyValue) {
                    if (array_key_exists($propertyName, $evaluatedProperties)) {
                        continue;
                    }
                    $propertyName = (string)$propertyName;
%s                    $errors = [
                        ...$errors,
                        ...$this->validateOpenApiNode($propertyValue, $unevaluatedProperties, $this->openApiChildPath($path, $propertyName), $depth + 1),
                    ];
                }
            }
PHP,
                    $skipNestedDto(
                        accessor: '$propertyValue',
                        schemaAccessor: '$unevaluatedProperties',
                        pathExpression: '$this->openApiChildPath($path, $propertyName)',
                        indent: '                    ',
                    ),
                );
            }

            // Appended to the PREVIOUS section rather than pushed as its own: the sections are joined
            // with a blank line between them, and a section that is nothing but a closing brace put
            // that blank line INSIDE the block it closes — `Blank line found at end of control
            // structure`, in every mode that carries this interpreter. Measured with PSR-12 over the
            // emitted corpus, which is the only thing that reads this code's style.
            $sections[array_key_last($sections)] .= "\n        }";
        }

        $sections[] = <<<'PHP'
        return $errors;
    }
PHP;

        if ($needsMatcher) {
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
        }

        // The keyword verdicts themselves are the runtime validator's (`DtoSchemaKeywords`), copied in for the
        // keywords this interpreter can meet.
        if ($hasConst) {
            $sections[] = $this->kernel->methods('constErrors');
        }
        if ($hasEnum) {
            $sections[] = $this->kernel->methods('enumErrors');
        }
        if ($hasType) {
            $sections[] = $this->kernel->methods('typeError');
        }
        if ($hasOneOf || $hasAnyOf) {
            $sections[] = $this->kernel->methods('unionMismatchError', 'jsonTypeName');
        }
        if ($hasNot) {
            $sections[] = $this->kernel->methods('notError');
        }
        if ($needsCollectionCountValidation) {
            $sections[] = $this->kernel->methods('itemCountErrors', 'propertyCountErrors', 'uniqueItemsErrors');
        }
        if ($hasContains) {
            $sections[] = $this->kernel->methods('containsCountErrors');
        }
        if ($hasContentEncoding || $hasContentMediaType || $hasContentSchema) {
            $sections[] = $this->kernel->methods('contentDocument', 'decodeContent', 'isJsonMediaType');
        }

        if ($needsTypeMatcher) {
            $typeTests = [
                // A JSON `42.0` is an integer per JSON Schema 2020-12 §6.1.1 — a number with a zero
                // fractional part — and PHP decodes it to a float. One past PHP's int range decodes to a
                // float too, and no int holds it: `[1e20]` was taken for a list of integers. `PHP_INT_MAX`
                // compares as the float 2^63, the first magnitude out of range.
                'integer' => 'is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < PHP_INT_MAX)',
                // A number past the float range decodes to INF, which no JSON encoder writes back.
                'number' => 'is_int($value) || (is_float($value) && is_finite($value))',
                'string' => 'is_string($value)',
                'boolean' => 'is_bool($value)',
                'array' => 'is_array($value) && array_is_list($value)',
                // A map is a PHP array by the time a constraint runs, and a dense-integer-key map is
                // indistinguishable from a list, so any array satisfies `object` here. Only the runtime
                // deserializer sees the raw JSON and can refuse an array for a `type: object` property —
                // and Laravel, once it has put every JSON object of the raw body back as a `\stdClass`.
                // There a non-empty array is the JSON array it was. `[]` still counts: it is how PHP encodes
                // an empty array, `json_encode([])`, so it is what every PHP client sends for `{}`.
                // The flag is the DTO's own (a trait declares no static state), and only a DTO that reads
                // the raw body declares it: without it no JSON object shape is known.
                'object' => $readsRawJsonShapes
                    ? "is_object(\$value) || (is_array(\$value) && ((\$value === [] && !self::openApiListsAreArrays() && !(defined(self::class . '::OPENAPI_EMPTY_ARRAY_IS_A_LIST') && self::OPENAPI_EMPTY_ARRAY_IS_A_LIST)) || !(property_exists(self::class, 'openApiJsonShapesKnown') && self::\$openApiJsonShapesKnown)))"
                    : ($readsListsBothWays
                        ? 'is_object($value) || (is_array($value) && ($value === [] || !array_is_list($value) || !self::openApiListsAreArrays()))'
                        : 'is_array($value) || is_object($value)'),
                'null' => '$value === null',
            ];
            $typeArms = '';
            foreach ($typeTests as $typeName => $test) {
                if (in_array($typeName, $usedTypes, true)) {
                    $typeArms .= sprintf("            '%s' => %s,\n", $typeName, $test);
                }
            }
            $enumUnwrapInMatcher = $canHoldEnum
                ? <<<'PHP'
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

PHP
                : '';
            $listTypeRecursion = match (true) {
                !$hasUnionType => '',
                $this->config->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES) => <<<'PHP'
        if (is_array($type)) {
            return $type === [] || array_any($type, fn(mixed $candidate): bool => is_string($candidate) && $candidate !== '' && $this->matchesOpenApiCallbackType($value, $candidate));
        }

PHP,
                default => <<<'PHP'
        if (is_array($type)) {
            if ($type === []) {
                return true;
            }
            foreach ($type as $candidate) {
                if (is_string($candidate) && $candidate !== '' && $this->matchesOpenApiCallbackType($value, $candidate)) {
                    return true;
                }
            }

            return false;
        }

PHP,
            };
            $sections[] = <<<PHP

    private function matchesOpenApiCallbackType(mixed \$value, mixed \$type): bool
    {
{$listTypeRecursion}        if (!is_string(\$type) || \$type === '') {
            return true;
        }

{$enumUnwrapInMatcher}        return match (\$type) {
{$typeArms}            default => true,
        };
    }
PHP;
        }

        if ($needsListBranchGate) {
            // Any PHP array satisfies `object` (a dense-key map is a list), so a union of a map and a list
            // let `[7]` through as a map of numbers, and counted `["ab"]` twice under `oneOf`. Beside a
            // branch that admits a list, a list is that list: an object-only branch is skipped for it.
            $siblingAdmitsList = $this->config->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES)
                ? <<<'PHP'
        return array_any($branches, fn(mixed $sibling): bool => in_array('array', self::openApiAssertedTypes($sibling), true));
PHP
                : <<<'PHP'
        foreach ($branches as $sibling) {
            if (in_array('array', self::openApiAssertedTypes($sibling), true)) {
                return true;
            }
        }

        return false;
PHP;
            $sections[] = <<<'PHP'

    /**
     * @param array<array-key, mixed> $branches
     * @param array<array-key, mixed> $branch
     */
    private function openApiListBelongsToArrayBranch(mixed $value, array $branches, array $branch): bool
    {
        $branchTypes = self::openApiAssertedTypes($branch);
        if (!is_array($value) || !array_is_list($value) || !in_array('object', $branchTypes, true) || in_array('array', $branchTypes, true)) {
            return false;
        }


PHP . $siblingAdmitsList . <<<'PHP'

    }

    /**
     * The types a schema admits through its own `type`, every `allOf` member's, and a nested `oneOf` /
     * `anyOf` whose members all say: an object branch spelled `allOf: [{type: object}]` or
     * `oneOf: [{type: object, required: [a]}, {type: object}]` is one as much as `type: object` is.
     * Empty when nothing says.
     *
     * @return array<array-key, mixed>
     */
    private static function openApiAssertedTypes(mixed $schema): array
    {
        if (!is_array($schema)) {
            return [];
        }
        $types = is_string($schema['type'] ?? null) ? [$schema['type']] : (is_array($schema['type'] ?? null) ? $schema['type'] : null);
        $asserted = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            $asserted[] = self::openApiAssertedTypes($member);
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($schema[$keyword] ?? null) || $schema[$keyword] === []) {
                continue;
            }
            // A union admits what any member does — and says nothing once one member says nothing.
            $unionTypes = [];
            foreach ($schema[$keyword] as $member) {
                $memberTypes = self::openApiAssertedTypes($member);
                if ($memberTypes === []) {
                    $unionTypes = [];

                    break;
                }
                $unionTypes = [...$unionTypes, ...$memberTypes];
            }
            $asserted[] = array_values(array_unique($unionTypes));
        }
        foreach ($asserted as $memberTypes) {
            if ($memberTypes !== []) {
                $types = $types === null ? $memberTypes : array_values(array_intersect($types, $memberTypes));
            }
        }

        return $types ?? [];
    }
PHP;
        }

        if ($this->schemaUsesKeyword($constraints, 'x-php-checked-by-class')) {
            // A union branch a generated class checks: the interpreter can only ask whether the value
            // is of the branch's type. A non-empty list is an array and nothing else.
            $sections[] = <<<'PHP'

    /**
     * @param array<array-key, mixed> $branch
     */
    private function openApiValueFitsCheckedByClassBranch(mixed $value, array $branch, string $path, int $depth): bool
    {
        if (!array_key_exists('type', $branch)) {
            return true;
        }
        $types = is_array($branch['type']) ? $branch['type'] : [$branch['type']];
        if (is_array($value) && $value !== [] && array_is_list($value) && !in_array('array', $types, true)) {
            return false;
        }

        return $this->validateOpenApiNode($value, ['type' => $branch['type']], $path, $depth + 1) === [];
    }
PHP;
        }

        if ($needsValueNormalization && ($canHoldEnum || $canHoldTemporal)) {
            $enumUnwrap = $canHoldEnum
                ? <<<'PHP'
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

PHP
                : '';
            $temporalUnwrap = $canHoldTemporal
                ? <<<'PHP'
        if (!$value instanceof \DateTimeInterface) {
            return $value;
        }

        $format = $schema['format'] ?? null;
        if (!is_string($format)) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        return match ($format) {
            'date' => $value->format('Y-m-d'),
            default => $value->format(\DateTimeInterface::ATOM),
        };
PHP
                : '        return $value;';
            $schemaParameter = $canHoldTemporal ? 'array $schema' : 'array $_schema';
            $sections[] = <<<PHP

    private function normalizeOpenApiCallbackValue(mixed \$value, {$schemaParameter}): mixed
    {
{$enumUnwrap}{$temporalUnwrap}
    }
PHP;
        }

        if ($needsStructuralNormalization) {
            // The DTO branch belongs to the mode whose payload IS a DTO. Where the interpreter reads a
            // raw decoded payload, no value has a `toOpenApiValidationPayload()` to call — the method
            // is not even emitted there.
            $dtoPayloadView = $payloadIsHydratedObject
                ? <<<'PHP'

        // Generated DTOs expose their OpenAPI-named payload themselves.
        if (method_exists($value, 'toOpenApiValidationPayload')) {
            return $value->toOpenApiValidationPayload();
        }
PHP
                : '';
            $sections[] = <<<PHP

    private function normalizeOpenApiStructuralValue(mixed \$value): mixed
    {
        if (is_array(\$value) || !is_object(\$value)) {
            return \$value;
        }
        // An enum case or a date the DTO built from a string is that string on the wire, no object: read
        // as one, an enum's `name` and `value` were unevaluated properties of `"one"` (5.3.4).
        if (\$value instanceof \\UnitEnum || \$value instanceof \\DateTimeInterface) {
            return \$value instanceof \\BackedEnum ? \$value->value : \$value;
        }
{$dtoPayloadView}
        // Any other object: only its public state is visible, under PHP property names.
        return get_object_vars(\$value);
    }
PHP;
        }

        if ($readsTwice) {
            $sections[] = <<<'PHP'

    /**
     * Whether a non-empty PHP list is read as the JSON array it most likely was rather than also as a map keyed
     * 0, 1, … — the second reading `validateOpenApiNode()` tries before it refuses. Per class, reset after use.
     */
    private static function openApiListsAreArrays(?bool $set = null): bool
    {
        // The flag is the DTO's own (a trait declares no static state); a class without it reads once.
        if (!property_exists(self::class, 'openApiListsAreArrays')) {
            return false;
        }
        if ($set !== null) {
            self::$openApiListsAreArrays = $set;
        }

        return self::$openApiListsAreArrays;
    }
PHP;
        }
        if ($hasConst || $hasEnum || $hasUniqueItems) {
            $sections[] = $this->kernel->methods('jsonValueFingerprint');
        }
        if ($hasConst || $hasEnum) {
            $sections[] = $this->kernel->methods('equalsSchemaValue', 'schemaValue');
            $sections[] = $this->renderOpenApiListStandsForObjectMethod($readsListsBothWays);
        }

        if ($needsGeneratedDtoSkip) {
            $sections[] = <<<'PHP'

    private function isGeneratedOpenApiDtoObject(mixed $value): bool
    {
        // Such a DTO validates its own schema through its own #[Assert\Callback], reached by the
        // #[Assert\Valid] cascade — the enclosing DTO must not report the same errors again.
        return is_object($value)
            && method_exists($value, 'validateOpenApiConstraints')
            && method_exists($value, 'toOpenApiValidationPayload');
    }
PHP;
        }

        if ($needsNestedDtoApplicators) {
            $sections[] = <<<'PHP'

    /**
     * The union a nested DTO is one branch of: the DTO checks its own keywords — a `not` or `allOf`
     * beside them included — the enclosing schema judges which of its branches the value matches.
     *
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    private function validateOpenApiApplicatorsAroundDto(mixed $value, array $schema, string $path, int $depth): array
    {
        $applicators = [];
        foreach (['oneOf', 'anyOf', 'x-discriminator-property', 'x-discriminator-php-property', 'x-discriminator-map', 'x-discriminator-branches'] as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                $applicators[$keyword] = $schema[$keyword];
            }
        }

        return $applicators === [] ? [] : $this->validateOpenApiNode($value, $applicators, $path, $depth);
    }
PHP;
        }

        // Gated exactly the way the ENTRY that calls it is gated, and for a reason worth saying: an
        // earlier version asked for properties as well, and a schema carrying only object-level
        // keywords (`minProperties`, `dependentRequired`, a nested `required`) then emitted the call
        // without the method — `Call to undefined method`, on the eight cases that have exactly that
        // shape.
        //
        // Only the two modes whose interpreter is entered once per OBJECT need to read a property name
        // back out of a message: laravel enters it once per PROPERTY and passes the name to
        // `errors()->add()` at the call site, so there is nothing to recover there.
        if ($payloadIsHydratedObject) {
            $sections[] = <<<'PHP'

    /**
     * The property a message is about, as a value path, or null when it is about the payload itself.
     *
     * The interpreter bakes the subject INTO the sentence — `field "tags" must …`, and one level down
     * `field "tags".id must …` — because the wording has to match the runtime validator's word for
     * word. Reading it back here is what lets the violation carry the FIELD as well as the sentence:
     * an error response groups by property, and every keyword this interpreter owns was landing at
     * the root instead, where a per-field renderer never shows it.
     */
    private static function openApiViolationPath(string $error): ?string
    {
        // The field, as quoted: a quote or a backslash in its name escaped (`field "q\"x"`).
        if (preg_match('/^field "((?:[^"\\\\]|\\\\.)*)"/s', $error, $field) !== 1 || $field[1] === '') {
            return null;
        }
        $property = (string)preg_replace('/\\\\(.)/s', '$1', $field[1]);

        // Anything after the closing quote up to the first space is the rest of the path, so
        // `field "tags".id must …` answers `tags.id` rather than just `tags`, and an item,
        // `field "ids"[0] must …`, answers `ids[0]` — the index Symfony's own constraints put there.
        $rest = substr($error, strlen($field[0]));
        $deeper = '';
        if (str_starts_with($rest, '.') || str_starts_with($rest, '[')) {
            $space = strpos($rest, ' ');
            $deeper = $space === false ? $rest : substr($rest, 0, $space);
        }

        return $property . $deeper;
    }
PHP;
        }

        if ($hasProperties || $hasPatternProperties || $hasAdditionalProperties || $hasUnevaluatedProperties || $hasRequired || $hasDependentRequired) {
            $sections[] = <<<'PHP'

    private function openApiChildPath(string $path, string $propertyName): string
    {
        // The first level names the field the way the runtime validator's caller does, so both
        // modes report the same subject: `field "tags" must ...`. Below it a name holding a dot, a
        // bracket or a space is quoted, `field "pc"."a.b"`, as the runtime validator writes it.
        return $path === 'payload'
            ? 'field "' . str_replace(['\\', '"'], ['\\\\', '\\"'], $propertyName) . '"'
            : $this->openApiMemberSubject($path, $propertyName);
    }
PHP;
        }

        if (
            $needsStringValidation
            || $needsNumericValidation
            || $needsCollectionCountValidation
            || $hasContentEncoding
            || $hasContentMediaType
            || $hasContentSchema
        ) {
            $sections[] = $this->config->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES)
                ? <<<'PHP'

    /**
     * @param array<int, string> $keys
     */
    private function schemaHasAnyOpenApiKey(array $schema, array $keys): bool
    {
        return array_any($keys, fn(string $key): bool => array_key_exists($key, $schema));
    }
PHP
                : <<<'PHP'

    /**
     * @param array<int, string> $keys
     */
    private function schemaHasAnyOpenApiKey(array $schema, array $keys): bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $schema)) {
                return true;
            }
        }

        return false;
    }
PHP;
        }

        if ($hasPattern || $hasPatternProperties || in_array('regex', $usedFormats, true)) {
            // `DtoSchemaKeywords::delimitPattern()` spells an ECMA-262 Unicode property name the way PCRE
            // reads it (`\p{Letter}` → `\p{L}`), and so does this copy — but the name table is only
            // worth emitting where a document pattern names a property at all.
            $namesUnicodeProperties = $this->schemaPatternsNameUnicodeProperties($constraints);
            $sections[] = $this->kernel->methods('delimitPattern');
            $sections[] = $this->renderOpenApiUnicodePropertyNameMethod();
        }

        // Read helpers follow their own keywords: lengths/counts need the int reader, the numeric
        // bounds need the float one.
        if ($hasMinLength || $hasMaxLength || $needsCollectionCountValidation || $hasContains) {
            $sections[] = $this->kernel->methods('intConstraint');
        }

        if ($hasMinLength || $hasMaxLength) {
            $sections[] = $this->kernel->methods('lengthErrors');
        }

        if ($needsNumericValidation) {
            $sections[] = $this->kernel->methods('numericErrors', 'significantDigits');
        }

        if ($hasMultipleOf) {
            $sections[] = $this->kernel->methods('isDecimalMultiple', 'decimalParts');
        }

        if ($needsNumericValidation) {
            $sections[] = $this->kernel->methods('stringifyNumber');
        }

        if ($usedFormats !== [] || $usedContentEncodings !== []) {
            // The checks are the runtime validator's own (`DtoSchemaKeywords`); only reading a date-time
            // is the mode's.
            $sections[] = $this->kernel->methods('isValidStringFormat', 'isValidDateFormat');
            $sections[] = $this->renderOpenApiDateTimeFormatMethod(readsDateTimeLeniently: $readsDateTimeLeniently);
            $sections[] = $this->kernel->methods(
                'isValidTimeFormat',
                'isValidUuid',
                'isValidUri',
                'isValidIdnEmail',
                'isValidUriReference',
                'isValidUriTemplate',
                'isValidIri',
                'isValidDuration',
                'isValidJsonPointer',
                'isValidRelativeJsonPointer',
                'isValidRegexFormat',
                'isValidIdnHostname',
                'isValidBase64',
            );
        }

        if ($needsNumericFormatValidation) {
            $sections[] = $this->kernel->methods('validateNumericFormat', 'validateIntegerFormat');
        }

        if ($needsApplicatorItems || $needsApplicatorProperties) {
            // The annotation half of the applicators — the same walk `DtoValidator` makes in
            // `collectEvaluatedItems()` / `collectEvaluatedProperties()`: every `allOf` branch, the
            // passing `anyOf` / `oneOf` branches, the arm of `if` that applied, the triggered
            // `dependentSchemas`. A branch carrying its own `unevaluated*` has evaluated everything.
            $patternArm = $hasPatternProperties
                ? <<<'PHP'
        if (is_array($branch['patternProperties'] ?? null)) {
            foreach (array_keys($branch['patternProperties']) as $pattern) {
                if (!is_string($pattern)) {
                    continue;
                }
                $regex = $this->delimitOpenApiPattern($pattern);
                // Matches no key when PCRE cannot compile it — asked once, without a warning, as the
                // validation walk asks it.
                set_error_handler(static fn(): bool => true);
                try {
                    $compiles = preg_match($regex, '') !== false;
                } finally {
                    restore_error_handler();
                }
                if (!$compiles) {
                    continue;
                }
                foreach (array_keys($object) as $key) {
                    $matched = preg_match($regex, (string)$key);
                    // Undecided marks nothing — an unevaluated key is the closed answer — and stops:
                    // the validation walk refuses this object on the same key.
                    if ($matched === false && preg_last_error() !== PREG_INTERNAL_ERROR && preg_last_error() !== PREG_BAD_UTF8_ERROR) {
                        break 2;
                    }
                    if ($matched === 1) {
                        $evaluated[(string)$key] = true;
                    }
                }
            }
        }

PHP
                : '';
            // Symfony: a class branch carrying its schema written out (`x-php-raw-object`) is that schema for
            // the decoded object the serializer left — as the `oneOf` / `anyOf` checks judge it. Read as the
            // wrapper, the branch evaluated no key, and a closed object refused the keys its matching
            // branch declares: `{oneOf: [{$ref: One}, …], unevaluatedProperties: false}` refused `{"b": 1}`.
            // With what is written beside the class, as the checks read it: the class's schema alone left out an
            // `anyOf` merged into the branch, and `{"y": -1}` was refused as unevaluated (5.3.10).
            $rawObjectArm = $this->schemaUsesKeyword($constraints, 'x-php-raw-object')
                ? <<<'PHP'
                if (
                    is_array($branch) && is_array($branch['x-php-raw-object'] ?? null)
                    && ((is_array($value) && ($value === [] || !array_is_list($value))) || $value instanceof \stdClass)
                ) {
                    $branch = self::openApiRawObjectSchema($branch);
                }

PHP
                : '';
            $sections[] = sprintf(<<<'PHP'

    /**
     * @param array<string, mixed> $schema
     * @return array<int, array<string, mixed>>
     */
    private function openApiAppliedBranches(mixed $value, mixed $object, array $schema, int $depth): array
    {
        $branches = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            if (is_array($branch)) {
                $branches[] = $branch;
            }
        }
        foreach (['anyOf', 'oneOf'] as $unionKey) {
            foreach (is_array($schema[$unionKey] ?? null) ? $schema[$unionKey] : [] as $branch) {
%s                if (is_array($branch) && $this->validateOpenApiNode($value, $branch, '', $depth + 1) === []) {
                    $branches[] = $branch;
                }
            }
        }
        if (is_array($schema['if'] ?? null) || is_bool($schema['if'] ?? null)) {
            if (is_bool($schema['if']) ? $schema['if'] : $this->validateOpenApiNode($value, $schema['if'], '', $depth + 1) === []) {
                if (is_array($schema['if'])) {
                    $branches[] = $schema['if'];
                }
                if (is_array($schema['then'] ?? null)) {
                    $branches[] = $schema['then'];
                }
            } elseif (is_array($schema['else'] ?? null)) {
                $branches[] = $schema['else'];
            }
        }
        if (is_array($object) && is_array($schema['dependentSchemas'] ?? null)) {
            foreach ($schema['dependentSchemas'] as $trigger => $branch) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $trigger = (string)$trigger;
                if (array_key_exists($trigger, $object) && is_array($branch)) {
                    $branches[] = $branch;
                }
            }
        }
%s
        return %s;
    }
PHP, $rawObjectArm, $resolvesRecursiveRefs
                // A branch that is a recursive marker evaluated what its fold evaluates (5.3.5).
                ? <<<'PHP'
        foreach ($branches as $index => $branch) {
            $recursiveRef = $branch['x-openapi-recurse'] ?? null;
            if (is_string($recursiveRef) && defined(self::class . '::OPENAPI_RECURSIVE_SCHEMAS') && array_key_exists($recursiveRef, self::OPENAPI_RECURSIVE_SCHEMAS)) {
                /** @var array<string, mixed> $resolved */
                $resolved = self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef];
                $branches[$index] = [...$resolved, ...array_diff_key($branch, ['x-openapi-recurse' => true])];
            }
        }

PHP
                : '', $this->walkReadsWireSchemas()
                // A branch naming a class's wire schema evaluated what that schema evaluates.
                ? 'array_map(self::openApiWithWireSchemaOf(...), $branches)'
                : '$branches');
            if ($needsApplicatorItems) {
                $sections[] = <<<'PHP'

    /**
     * @param array<int, mixed> $value
     * @param array<string, mixed> $schema
     * @return array<int, true>
     */
    private function collectOpenApiApplicatorItems(array $value, array $schema, int $depth): array
    {
        if ($depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            return [];
        }
        $evaluated = [];
        foreach ($this->openApiAppliedBranches($value, null, $schema, $depth) as $branch) {
            $prefixCount = is_array($branch['prefixItems'] ?? null) ? count($branch['prefixItems']) : 0;
            $coversAll = array_key_exists('unevaluatedItems', $branch) && $branch['unevaluatedItems'] !== false;
            foreach ($value as $index => $itemValue) {
                if (
                    $coversAll
                    || $index < $prefixCount
                    || (is_array($branch['items'] ?? null) && $index >= $prefixCount)
                    || (is_array($branch['contains'] ?? null) && $this->validateOpenApiNode($itemValue, $branch['contains'], '', $depth + 1) === [])
                ) {
                    $evaluated[$index] = true;
                }
            }
            $evaluated += $this->collectOpenApiApplicatorItems($value, $branch, $depth + 1);
        }

        return $evaluated;
    }
PHP;
            }
            if ($needsApplicatorProperties) {
                $sections[] = sprintf(<<<'PHP'

    /**
     * @param array<string, mixed> $schema
     * @return array<string, true>
     */
    private function collectOpenApiApplicatorProperties(mixed $value, mixed $object, array $schema, int $depth): array
    {
        if (!is_array($object) || $depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            return [];
        }
        $evaluated = [];
        foreach ($this->openApiAppliedBranches($value, $object, $schema, $depth) as $branch) {
            $coversAll = (array_key_exists('unevaluatedProperties', $branch) && $branch['unevaluatedProperties'] !== false)
                || (array_key_exists('additionalProperties', $branch) && $branch['additionalProperties'] !== false);
            foreach (array_keys($object) as $key) {
                if ($coversAll || (is_array($branch['properties'] ?? null) && array_key_exists($key, $branch['properties']))) {
                    $evaluated[(string)$key] = true;
                }
            }
%s            $evaluated += $this->collectOpenApiApplicatorProperties($value, $object, $branch, $depth + 1);
        }

        return $evaluated;
    }
PHP, preg_replace('/^(?=.)/m', '    ', $patternArm) ?? $patternArm);
            }
        }

        if ($hasContentSchema) {
            $sections[] = $this->kernel->methods('contentShapeErrors');
        }
        // A member's subject, once for both readers: the child path and the content shape check.
        if ($hasProperties || $hasPatternProperties || $hasAdditionalProperties || $hasUnevaluatedProperties || $hasRequired || $hasDependentRequired || $hasContentSchema) {
            $sections[] = $this->kernel->methods('memberSubject');
        }

        // Sections are separated by exactly one blank line: some carry their own leading newline
        // (whole methods), so joining alone would double it up.
        $body = implode("\n\n", $sections);
        if (!$this->interpreterRendersWireTrait) {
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

    /** @param array<string, mixed> $constraints */
    public function enumRequiresJsonEquality(array $constraints): bool
    {
        foreach ($constraints['enum'] ?? [] as $value) {
            if (is_int($value) || is_float($value) || is_array($value) || is_object($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fold only compatible fragments. Different values for the same keyword remain independent
     * assertions; nullable stays scoped to its own branch instead of granting every branch null.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    public function foldScalarAllOfConstraints(array $constraints): array
    {
        return $this->inheritance->allOfFragmentsMerged(schema: $constraints, depth: 0) ?? $constraints;
    }

    /**
     * Whether every branch is a plain fragment — a value assertion, no reference, object or union —
     * counting a branch that is an `allOf` of plain fragments as the fragments it nests.
     *
     * @param array<mixed> $branches
     */
    public function allOfHasPlainBranches(array $branches, int $depth = 0): bool
    {
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return false;
            }
            $nested = $branch['allOf'] ?? null;
            if (is_array($nested) && $nested !== [] && $depth < 8) {
                $beside = [];
                foreach ($branch as $key => $value) {
                    if ($key !== 'allOf') {
                        $beside[(string)$key] = $value;
                    }
                }
                if (!$this->inheritance->canFlattenAllOfPropertyItem($beside) || !$this->allOfHasPlainBranches($nested, $depth + 1)) {
                    return false;
                }

                continue;
            }
            if (!$this->inheritance->canFlattenAllOfPropertyItem($branch)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The trait's `isValidOpenApiDateTimeFormat()`: the one format check that is the mode's own rather
     * than `DtoSchemaKeywords`'s, because it follows how the mode reads a `DateTimeImmutable` property.
     *
     * @param bool $readsDateTimeLeniently whether the mode's own parser reads a `DateTimeImmutable`
     *                                     property loosely (Symfony), so a string date-time is judged by the
     *                                     shared patterns alone, with `t` and `z` in either case
     */
    private function renderOpenApiDateTimeFormatMethod(bool $readsDateTimeLeniently): string
    {
        return $readsDateTimeLeniently ? <<<'PHP'

    private function isValidOpenApiDateTimeFormat(string $value): bool
    {
        // This mode's serializer reads a date-time property with PHP's free-form parser, and RFC 3339
        // allows `t` and `z` in lower case: a value the interpreter meets as a string is held to the
        // shared patterns only, in either case, as loosely as the property beside it.
        $value = strtoupper($value);
        foreach (['Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s.up', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) {
            if (\DateTimeImmutable::createFromFormat($format, $value) === false) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors === false) {
                return true;
            }
            if ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0) {
                return true;
            }
        }

        return false;
    }
PHP : <<<'PHP'

    private function isValidOpenApiDateTimeFormat(string $value): bool
    {
PHP . ($this->interpreterRendersWireTrait ? <<<'PHP'

        // A body judged as sent reads `t` and `z` in either case, as RFC 3339 and the runtime deserializer do.
        $value = strtoupper($value);
PHP : '') . <<<'PHP'

        // The shape first: PHP's `p` reads `+0200`, `+02`, `+25:00` and a zone name (`EST`) as offsets,
        // and the patterns below alone let all four through. An RFC 3339 offset (`Z`, `z`, `+HH:MM` of a
        // time of day) after an optional fraction, or one of the two offset-less spellings every mode
        // agrees on (`T` without a fraction, a space).
        if (preg_match(
PHP . $this->emission->phpStringLiteral(self::RFC3339_DATE_TIME_PATTERN) . <<<'PHP'
, $value) !== 1) {
            return false;
        }
        // The four shapes every mode agrees on, and a WARNING check per shape. `createFromFormat()`
        // alone is not a validator: it overflows silently, so `2026-13-45T99:99:99+00:00` parsed
        // clean and a payload the schema forbids was accepted.
        foreach (['Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s.up', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) {
            if (\DateTimeImmutable::createFromFormat($format, $value) === false) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors === false) {
                return true;
            }
            if ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0) {
                return true;
            }
        }

        return false;
    }
PHP;
    }

    /**
     * Every distinct string value a keyword takes anywhere in the constraint tree (list values are
     * flattened, so `type: [string, null]` contributes both). Used to emit only the branches the
     * baked-in constant can actually reach.
     *
     * @param array<string, mixed> $constraints
     * @return array<int, string>
     */
    public function collectSchemaKeywordStrings(array $constraints, string $keyword): array
    {
        if ($this->interpreterRendersEveryBranch) {
            return match ($keyword) {
                'type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'],
                'format' => [...self::OPENAPI_STRING_FORMATS, 'password', 'binary', ...self::OPENAPI_NUMERIC_FORMATS],
                'contentEncoding' => ['base64', 'base16', 'quoted-printable'],
                default => [],
            };
        }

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
     * Whether the keyword ever holds a list — `type: [string, null]` needs the multi-type branch,
     * a plain `type: string` does not.
     *
     * @param array<string, mixed> $constraints
     */
    private function schemaKeywordHasListValue(array $constraints, string $keyword): bool
    {
        if ($this->interpreterRendersEveryBranch) {
            return true;
        }
        foreach ($constraints as $key => $value) {
            if ($key === $keyword && is_array($value)) {
                return true;
            }
            if ($key !== $keyword && is_array($value) && $this->schemaKeywordHasListValue($value, $keyword)) {
                return true;
            }
        }

        return false;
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
     * Whether some schema in the tree carries a discriminator mapping with no `oneOf` beside it — an
     * `anyOf` one, or one whose branches went to a framework attribute — so the check runs on its own.
     * Laravel's dispatched union, an `allOf` of the variants, needs none.
     *
     * @param array<mixed> $constraints
     */
    private function discriminatorStandsWithoutOneOf(array $constraints): bool
    {
        if ($this->interpreterRendersEveryBranch) {
            return true;
        }
        // Laravel's dispatched union (`allOf` of `if`/`then` per value) already says what the mapping does.
        if (
            array_key_exists('x-discriminator-map', $constraints)
            && !array_key_exists('oneOf', $constraints)
            && !array_key_exists('allOf', $constraints)
        ) {
            return true;
        }
        foreach ($constraints as $value) {
            if (is_array($value) && $this->discriminatorStandsWithoutOneOf($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $constraints
     */
    private function schemaUsesKeyword(array $constraints, string $keyword): bool
    {
        if ($this->interpreterRendersEveryBranch) {
            return true;
        }
        foreach ($constraints as $key => $value) {
            if ($key === $keyword) {
                return true;
            }
            // A `false` member of a union or an `allOf`, or a `false` pattern schema, is judged as `not: {}` (5.3.4).
            if (
                $keyword === 'not'
                && in_array($key, ['allOf', 'anyOf', 'oneOf', 'patternProperties'], true)
                && is_array($value)
                && in_array(false, $value, true)
            ) {
                return true;
            }
            if (is_array($value) && $this->schemaUsesKeyword($value, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $value
     */
    public function renderPhpArrayLiteral(array $value, int $indentLevel): string
    {
        if ($value === []) {
            return '[]';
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
     * Whether a `pattern` or a `patternProperties` key anywhere in the constraints names a Unicode
     * property — `\p{…}` or `\P{…}` — and so needs the emitted name table. A literal `\\p{` matches
     * too; that costs one unused method, never a missed translation.
     *
     * @param array<mixed> $constraints
     */
    private function schemaPatternsNameUnicodeProperties(array $constraints): bool
    {
        if ($this->interpreterRendersEveryBranch) {
            return true;
        }
        foreach ($constraints as $keyword => $value) {
            if ($keyword === 'pattern' && is_string($value) && preg_match('/\\\[pP]\{/', $value) === 1) {
                return true;
            }
            if ($keyword === 'patternProperties' && is_array($value)) {
                foreach (array_keys($value) as $key) {
                    if (preg_match('/\\\[pP]\{/', (string)$key) === 1) {
                        return true;
                    }
                }
            }
            if (is_array($value) && $this->schemaPatternsNameUnicodeProperties($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The trait's side of the `DtoSchemaKeywords::listStandsForObject()` hook. symfony and yii3 judge a
     * DTO's values as PHP built them, where `{"0": "a"}` is the list `["a"]` — the same reason they take
     * a list for a `type: object` (README.support-matrix). The Laravel modes judge the body as decoded.
     */
    private function renderOpenApiListStandsForObjectMethod(bool $readsListsBothWays): string
    {
        $answer = match (true) {
            $readsListsBothWays => 'is_array($value) && array_is_list($value) && !self::openApiListsAreArrays()',
            in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true) => 'is_array($value) && array_is_list($value)',
            default => 'false',
        };

        return <<<PHP

    private function openApiListStandsForObject(mixed \$value): bool
    {
        return {$answer};
    }
PHP;
    }

    /**
     * The trait's side of the `DtoSchemaKeywords::unicodePropertyName()` hook: the kernel's
     * General_Category table written out as a `match`, so the two cannot drift apart.
     */
    private function renderOpenApiUnicodePropertyNameMethod(): string
    {
        $namesByShortName = [];
        foreach (DtoSchemaKeywords::UNICODE_GENERAL_CATEGORIES as $name => $shortName) {
            $namesByShortName[$shortName][] = var_export($name, true);
        }
        $arms = '';
        foreach ($namesByShortName as $shortName => $names) {
            $arms .= '            ' . implode(', ', $names) . ' => ' . var_export($shortName, true) . ",\n";
        }

        return <<<PHP

    private function openApiUnicodePropertyName(string \$name): string
    {
        // A General_Category value, alone or after `General_Category=` / `gc=`, by its short name; a
        // script after `Script=` / `sc=` by its bare name, which is how PCRE reads one; anything else
        // as written.
        \$parts = explode('=', \$name, 2);
        if (count(\$parts) === 2 && in_array(\$parts[0], ['Script', 'sc'], true)) {
            return \$parts[1];
        }
        if (count(\$parts) === 2 && !in_array(\$parts[0], ['General_Category', 'gc'], true)) {
            return \$name;
        }
        \$category = \$parts[count(\$parts) - 1];

        return match (\$category) {
{$arms}            default => \$category,
        };
    }
PHP;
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
     * What an `allOf` branch EVALUATES, with nothing it asserts: each position it addresses maps to
     * `true`. `additionalProperties: false` and the like are left out — they are assertions.
     */
    private function evaluationShadow(mixed $branch): mixed
    {
        if (!is_array($branch)) {
            return true;
        }

        $shadow = [];
        foreach (['properties', 'patternProperties'] as $mapKey) {
            if (is_array($branch[$mapKey] ?? null)) {
                $shadow[$mapKey] = array_map(static fn(mixed $_schema): bool => true, $branch[$mapKey]);
            }
        }
        foreach (['additionalProperties', 'unevaluatedProperties', 'items', 'unevaluatedItems'] as $singleKey) {
            if (array_key_exists($singleKey, $branch) && $branch[$singleKey] !== false) {
                $shadow[$singleKey] = true;
            }
        }
        if (is_array($branch['prefixItems'] ?? null)) {
            $shadow['prefixItems'] = array_map(static fn(mixed $_schema): bool => true, $branch['prefixItems']);
        }
        if (is_array($branch['allOf'] ?? null)) {
            $shadow['allOf'] = array_map($this->evaluationShadow(...), $branch['allOf']);
        }

        return $shadow === [] ? true : $shadow;
    }

    /**
     * The JSON type a union branch admits, read from the branch as the document wrote it: its own
     * `type`, the first typed `allOf` member, every member of a nested `oneOf`/`anyOf`, or `object`
     * for a branch made of object keywords. Null when nothing says.
     *
     * @param array<mixed> $branch
     * @return string|list<string>|null
     */
    public function interpreterShadowType(array $branch): string|array|null
    {
        $type = $branch['type'] ?? null;
        if (is_string($type)) {
            return $type;
        }
        if (is_array($type)) {
            $typeNames = array_values(array_filter($type, is_string(...)));
            if ($typeNames !== []) {
                return $typeNames;
            }
        }
        foreach (is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [] as $member) {
            $memberType = is_array($member) ? $this->interpreterShadowType($member) : null;
            if ($memberType !== null) {
                return $memberType;
            }
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($branch[$keyword] ?? null) || $branch[$keyword] === []) {
                continue;
            }
            $types = [];
            foreach ($branch[$keyword] as $member) {
                $memberType = is_array($member) ? $this->interpreterShadowType($member) : null;
                if ($memberType === null) {
                    return null;
                }
                $types = [...$types, ...(array)$memberType];
            }

            return array_values(array_unique($types));
        }
        foreach (['properties', 'required', 'additionalProperties', 'patternProperties', 'propertyNames'] as $objectKeyword) {
            if (array_key_exists($objectKeyword, $branch)) {
                return 'object';
            }
        }

        return null;
    }

    /**
     * Whether a branch applied to the object itself is read as a class (`x-php-instanceof`) or left to one
     * (`x-php-checked-by-class`): such a branch evaluates no names. Only the applicators reach it — a class
     * under a property or an item judges another value, and the names of this one are known all the same.
     * Matched anywhere in the subtree, a class three properties down dropped the `unevaluatedProperties: false`
     * of a `oneOf` branch, which then matched beside its neighbour (5.3.8).
     */
    private static function appliesAClassBranch(mixed $node, int $depth = 0): bool
    {
        if (!is_array($node) || $depth > 32) {
            return false;
        }
        // …unless it carries the class's schema for the decoded array (`x-php-raw-object`): judged against
        // that, the branch evaluates what the schema does.
        if ((array_key_exists('x-php-instanceof', $node) && !array_key_exists('x-php-raw-object', $node)) || array_key_exists('x-php-checked-by-class', $node)) {
            return true;
        }
        foreach (['allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'dependentSchemas'] as $keyword) {
            $child = $node[$keyword] ?? null;
            if (!is_array($child)) {
                continue;
            }
            $members = in_array($keyword, ['allOf', 'anyOf', 'oneOf', 'dependentSchemas'], true) ? $child : [$child];
            foreach ($members as $member) {
                if (self::appliesAClassBranch($member, $depth + 1)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a `type` names `object` and nothing else beside `null`.
     */
    private function declaresObjectOnly(mixed $type): bool
    {
        $types = is_array($type) ? array_values(array_diff($type, ['null'])) : [$type];

        return $types === ['object'];
    }

    /**
     * A recursive fold as the interpreter reads it (5.3.5): filtered as a schema inside an applicator, and
     * marked whole as written around a nested DTO. The fold is re-entered wherever its class's reference
     * stood — over the decoded array below a container, and over a built DTO under a union, which only
     * the marked schema judges by its payload view instead of skipping it. Over an array the mark is moot.
     *
     * @param array<string, mixed> $fold
     * @return array<string, mixed>
     */
    public function interpreterRecursiveFold(array $fold): array
    {
        $filtered = $this->filterInterpreterConstraints(
            constraints: $fold,
            allowScalarKeywords: true,
            belowContainer: true,
            insideApplicator: true,
        );

        return $filtered === [] ? [] : $this->markedAroundANestedDto(schema: $filtered, evenTypeAlone: true);
    }

    /**
     * Keeps only the Symfony-mode keywords that need the callback path. Supported scalar / count /
     * regex constraints are intentionally removed here so the callback does not duplicate
     * attribute-based violations.
     *
     * `$unmaterializedProperties` names the class properties typed `mixed`: nothing materializes
     * under them, so an `allOf` there has no nested DTO to check it and is the callback's, exactly as
     * it is below a container.
     *
     * `$aroundNestedDtoProperties` names the class properties held as a built class whose schema
     * references that class with keywords beside the reference (`propertiesBesideTheirReferencedClass()`):
     * no attribute and no class checks those, so they are kept whole and marked for the interpreter.
     * `$requiredCheckedOnInput` names, per such property, the `required` names the mode checks on the
     * raw input already (yii3's `yii3UndeclaredRequiredRule()`): the interpreter leaves them out
     * (`withoutRequiredNames()`).
     *
     * @param array<string, mixed> $constraints
     * @param array<string, true> $forceScalarOnProperties
     * @param array<string, true> $unmaterializedProperties
     * @param array<string, true> $aroundNestedDtoProperties
     * @param array<string, list<string>> $requiredCheckedOnInput property name => required names
     * @return array<string, mixed>
     */
    public function filterInterpreterConstraints(
        array $constraints,
        bool $allowScalarKeywords = false,
        array $forceScalarOnProperties = [],
        bool $isPropertySchema = false,
        bool $belowContainer = false,
        array $unmaterializedProperties = [],
        array $aroundNestedDtoProperties = [],
        array $requiredCheckedOnInput = [],
        bool $insideApplicator = false,
    ): array {
        $constraints = $this->foldScalarAllOfConstraints($constraints);
        $filtered = [];
        $unevaluatedUnknowable = false;

        foreach ($constraints as $key => $value) {
            // A scalar keyword (`KeywordCoverage::SCALAR_KEYWORDS`) is the interpreter's only where the
            // property's own scalar keywords are: elsewhere a native rule or the class checks it.
            if (KeywordCoverage::isScalarKeyword($key)) {
                if ($allowScalarKeywords) {
                    $filtered[$key] = $value;
                }

                continue;
            }
            switch ($key) {
                case 'properties':
                    if (!is_array($value)) {
                        break;
                    }
                    $filtered[$key] = [];
                    foreach ($value as $name => $schema) {
                        // A name that reads as an integer (`7`) is an int key of the map.
                        $name = (string)$name;
                        // A BOOLEAN entry is that property's entire schema: `false` admits no value,
                        // `true` constrains nothing. Only the array arm existed, so `false` was
                        // dropped and the property went unchecked.
                        if (is_bool($schema)) {
                            $filtered[$key][$name] = $schema;

                            continue;
                        }
                        if (is_array($schema) && array_key_exists($name, $aroundNestedDtoProperties)) {
                            $aroundSchema = $this->filterInterpreterConstraints(
                                constraints: $schema,
                                allowScalarKeywords: true,
                                isPropertySchema: true,
                            );
                            $filtered[$key][$name] = $this->markedAroundANestedDto($this->withoutRequiredNames(
                                schema: $aroundSchema,
                                names: $requiredCheckedOnInput[$name] ?? [],
                            ));

                            continue;
                        }
                        if (is_array($schema)) {
                            $filteredProperty = $this->filterInterpreterConstraints(
                                constraints: $schema,
                                allowScalarKeywords: $allowScalarKeywords || array_key_exists($name, $forceScalarOnProperties),
                                isPropertySchema: true,
                                belowContainer: $belowContainer || array_key_exists($name, $unmaterializedProperties),
                            );
                            // Inside `not`, `if` or a union the property's value may be a built class, which
                            // knows nothing of this subschema: judged through its payload, not skipped as the
                            // class's own — skipped, `not: {properties: {a: {type: integer}}}` took a built `a`
                            // for an integer and refused it (5.3.4).
                            $filtered[$key][$name] = $insideApplicator
                                ? $this->markedAroundANestedDto(schema: $filteredProperty, evenTypeAlone: true)
                                : $filteredProperty;
                        }
                    }
                    break;
                case 'prefixItems':
                    if (!is_array($value)) {
                        break;
                    }
                    $filtered[$key] = [];
                    foreach ($value as $schema) {
                        // `[]` is the EMPTY schema — the one that accepts everything — so collapsing a
                        // `false` member into it opened the very position the document closed. `true`
                        // really is the empty schema, which is why only `false` needs saying.
                        if (is_bool($schema)) {
                            $filtered[$key][] = $schema === false ? false : [];

                            continue;
                        }
                        $member = is_array($schema)
                            ? $this->filterInterpreterConstraints(
                                constraints: $schema,
                                allowScalarKeywords: true,
                                belowContainer: true,
                            )
                            : [];
                        $filtered[$key][] = $insideApplicator && $member !== []
                            ? $this->markedAroundANestedDto(schema: $member, evenTypeAlone: true)
                            : $member;
                    }
                    break;
                case 'items':
                    if (is_array($value)) {
                        // Every keyword of an item is the callback's: Symfony mode emits no
                        // `Assert\All` with a bound in it — the callback owns a scalar item's `type`,
                        // and a bound beside it would ask a value of the wrong type about it as well.
                        $nested = $this->filterInterpreterConstraints(
                            constraints: $value,
                            allowScalarKeywords: true,
                            belowContainer: true,
                        );
                        // Inside `not`, `if` or a union an item may be a built class as well: judged through its
                        // payload, not skipped as the class's own — `if: {items: {type: integer}}` took a list
                        // of built objects for integers (5.3.4).
                        if ($insideApplicator && $nested !== []) {
                            $nested = $this->markedAroundANestedDto(schema: $nested, evenTypeAlone: true);
                        }
                        if ($nested !== []) {
                            $filtered[$key] = $nested;
                        }
                    } elseif (is_bool($value)) {
                        // A BOOLEAN subschema, which is what closes a tuple: `prefixItems` names the
                        // members and `items: false` says there are no others. Only the array arm
                        // existed, so `false` fell through and was dropped — the emitted constraints
                        // carried `prefixItems` and nothing else, and both modes that read this filter
                        // accepted a tuple with extra elements while runtime mode rejected it. The
                        // three keys below have had this arm all along, for the same reason.
                        $filtered[$key] = $value;
                    }
                    break;
                case 'additionalProperties':
                case 'unevaluatedProperties':
                case 'unevaluatedItems':
                    if (is_array($value)) {
                        $nested = $this->filterInterpreterConstraints(
                            constraints: $value,
                            allowScalarKeywords: true,
                            belowContainer: true,
                        );
                        if ($nested !== []) {
                            $filtered[$key] = $insideApplicator
                                ? $this->markedAroundANestedDto(schema: $nested, evenTypeAlone: true)
                                : $nested;
                        }
                    } elseif (is_bool($value)) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'not':
                case 'if':
                case 'then':
                case 'else':
                case 'contains':
                case 'propertyNames':
                case 'contentSchema':
                    if (is_array($value)) {
                        // `belowContainer: true`, and for the same reason the container keys pass it:
                        // nothing materializes under any of these, so an `allOf` here has no class to
                        // check it and must reach the interpreter. Without it the flag was lost at the
                        // first hop and Symfony emitted `{}` for a branch carrying `required` and bounds
                        // — measured against runtime, which kept them, on all four keys.
                        $nested = $this->filterInterpreterConstraints(
                            constraints: $value,
                            allowScalarKeywords: true,
                            belowContainer: true,
                            insideApplicator: in_array($key, ['not', 'if', 'then', 'else'], true),
                        );
                        if ($nested !== []) {
                            $filtered[$key] = $nested;
                        }
                    } elseif (is_bool($value)) {
                        // The seven keys above are the direct siblings of `items`, which got this arm
                        // in 2.15.36 while they were left behind. A boolean is a legal subschema in
                        // every one of them — `not: true` forbids every value, `then: false` makes a
                        // matched condition fatal — and dropping it left the keyword doing nothing.
                        $filtered[$key] = $value;
                    }
                    break;
                case 'oneOf':
                case 'anyOf':
                case 'allOf':
                    // Property-level anyOf uses AtLeastOneOf; object allOf uses the nested DTO
                    // cascade. Plain allOf fragments that could not be folded retain independent
                    // assertions here. Below a container no attribute or child DTO covers them.
                    // …unless an `unevaluated*` beside it has to know which branches MATCHED: what a
                    // matching branch evaluates counts, and only the interpreter can tell which did.
                    // `AtLeastOneOf` answers the keyword itself, so the branches travel whole for that.
                    if (
                        $key === 'anyOf'
                        && !$allowScalarKeywords
                        && !array_key_exists('unevaluatedProperties', $constraints)
                        && !array_key_exists('unevaluatedItems', $constraints)
                    ) {
                        break;
                    }
                    // A `false` branch is not something a nested DTO can check: it makes the whole `allOf`
                    // unsatisfiable, and the class it would cascade into does not exist — `allOf: [true,
                    // false]` types the property `mixed`. Left to the cascade, the branch was checked by
                    // nothing and every value passed; it goes to the interpreter below like a plain one.
                    $holdsFalse = is_array($value) && in_array(false, $value, true);
                    // A fragment the class merge kept apart (`DtoParts::JUDGED_HERE`) has no class to check it.
                    $judgedHere = is_array($value) && array_filter($value, static fn(mixed $branch): bool => is_array($branch) && ($branch[DtoParts::JUDGED_HERE] ?? false) === true) !== [];
                    if ($key === 'allOf' && !$belowContainer && !$holdsFalse && !$judgedHere && (!is_array($value) || !$this->allOfHasPlainBranches($value))) {
                        // The nested DTO checks these branches, but an `unevaluated*` beside them still
                        // needs what they EVALUATED: keep that shadow, every subschema `true`.
                        if (
                            is_array($value)
                            && (array_key_exists('unevaluatedProperties', $constraints) || array_key_exists('unevaluatedItems', $constraints))
                        ) {
                            $filtered[$key] = array_map($this->evaluationShadow(...), $value);
                            // A shadow keeps the names a branch evaluates for certain; what an `anyOf` / `oneOf` /
                            // `if` / reference inside it evaluates depends on which part matched, and the shadow
                            // has none of it — `{"y": null}` for `allOf: [$ref One, {anyOf: [$ref Four, …]}]`
                            // beside `unevaluatedProperties: false` was refused for its `y` (5.3.4).
                            $branchesJson = (string)json_encode($value);
                            foreach (['"anyOf"', '"oneOf"', '"if"', '"dependentSchemas"', '"$ref"', '"x-php-schema-of"', '"x-php-instanceof"'] as $matchDependent) {
                                $unevaluatedUnknowable = $unevaluatedUnknowable || str_contains($branchesJson, $matchDependent);
                            }
                        }
                        break;
                    }
                    if (!is_array($value)) {
                        break;
                    }
                    $branches = [];
                    $checkedByClassBranches = [];
                    foreach ($value as $branch) {
                        // A boolean branch is not noise. `oneOf: [true, {type: string}]` refuses every
                        // string — `true` matches it as well, so TWO branches match and `oneOf` wants
                        // exactly one — and dropping the `true` reversed that verdict. In `allOf` a
                        // `false` branch makes the whole keyword unsatisfiable.
                        if (is_bool($branch)) {
                            $branches[] = $branch;

                            continue;
                        }
                        if (!is_array($branch)) {
                            continue;
                        }
                        $nested = $this->filterInterpreterConstraints(
                            constraints: $branch,
                            allowScalarKeywords: true,
                            // yii3 holds a union as the decoded array and builds no branch's class, so an
                            // `allOf` inside a `oneOf` / `anyOf` branch has no nested DTO to check it: the
                            // branch kept only `type: object` and matched every object — `{}` for `oneOf:
                            // [{allOf: [Two, Four]}, One]` was refused as matching twice (5.3.4). Symfony
                            // builds ONE member, so a branch's `allOf` left to the branch's class was judged by
                            // nothing whenever another member was built: `oneOf: [$ref One, {allOf: [{required:
                            // [y]}]}]` took `{"a": 1}` as matching both. Judged here over what was built, it says
                            // what the class would.
                            belowContainer: $belowContainer
                                || ($key !== 'allOf' && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3)
                                || ($key !== 'allOf' && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY),
                            insideApplicator: true,
                        );
                        // Symfony: an object branch whose `allOf` was left to the class it hydrates into is
                        // that class's to judge as a whole: `{type: object, allOf: [{required: [hyena]}]}`
                        // kept only `type: object`, matched every object, and a `oneOf` refused each value of
                        // the other branch as matching twice. Judged like the same branch without the `type`.
                        // A scalar branch has no class: its `allOf` is judged where it is kept.
                        $allOfLeftToClass = $key !== 'allOf'
                            && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY
                            && ($branch['type'] ?? null) === 'object'
                            && is_array($branch['allOf'] ?? null)
                            && $branch['allOf'] !== []
                            && !array_key_exists('allOf', $nested);
                        if ($nested !== [] && !$allOfLeftToClass) {
                            $branches[] = $nested;
                        } elseif ($key !== 'allOf') {
                            // Filtered to nothing, a `oneOf`/`anyOf` branch is still an alternative: the
                            // class it hydrates into checks it. Dropped, the union shrank to its other
                            // branches and refused the very object this one admits — `oneOf: [{type:
                            // string}, {allOf: [object, object]}]` refused every object. It stays as a
                            // branch nobody here can judge, typed where its type is known.
                            $checkedByClassBranches[] = count($branches);
                            $shadowType = $this->interpreterShadowType($branch);
                            $branches[] = ['x-php-checked-by-class' => true, ...($shadowType === null ? [] : ['type' => $shadowType])];
                        }
                    }
                    // Only a union with a branch the interpreter judges is emitted at all: one made of
                    // undecidable branches alone says nothing, as before.
                    if ($branches !== [] && count($checkedByClassBranches) < count($branches)) {
                        $filtered[$key] = $branches;
                    }
                    break;
                case 'patternProperties':
                case 'dependentSchemas':
                    if (!is_array($value)) {
                        break;
                    }
                    $filtered[$key] = [];
                    foreach ($value as $name => $schema) {
                        // A name that reads as an integer (`7`) is an int key of the map.
                        $name = (string)$name;
                        // `dependentSchemas: {a: false}` says an object carrying `a` is invalid — the
                        // boolean IS the dependent schema, and skipping it said nothing at all.
                        if (is_bool($schema)) {
                            $filtered[$key][$name] = $schema;

                            continue;
                        }
                        if (is_array($schema)) {
                            $nested = $this->filterInterpreterConstraints($schema, allowScalarKeywords: true, insideApplicator: $key === 'dependentSchemas');
                            if ($nested !== []) {
                                $filtered[$key][$name] = $nested;
                            } elseif ($key === 'patternProperties' && (array_key_exists('additionalProperties', $constraints) || array_key_exists('unevaluatedProperties', $constraints))) {
                                // A pattern whose schema checks nothing here still evaluates its keys: dropped,
                                // `additionalProperties: false` refused every `x1` the pattern takes (5.3.4).
                                $filtered[$key][$name] = true;
                            }
                        }
                    }
                    if ($filtered[$key] === []) {
                        $filtered = array_diff_key($filtered, [$key => true]);
                    }
                    break;
                case 'dependentRequired':
                    $filtered[$key] = $value;
                    break;
                case 'required':
                    // At the CLASS level the constructor enforces it: a required property is a
                    // parameter without a default, so repeating it in the callback would only
                    // double-report. Inside a property's schema nothing does when that schema stayed a
                    // map — an object constraining only its keys never becomes a DTO. Where it did
                    // become one, the emitted `isGeneratedOpenApiDtoObject()` guard skips the value
                    // here and lets the nested class report for itself.
                    if (is_array($value) && ($allowScalarKeywords || $isPropertySchema)) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'const':
                    $filtered[$key] = $value;
                    break;
                case 'enum':
                    if ($allowScalarKeywords || $this->schemaClassifier->declaresNull($constraints) || $this->enumRequiresJsonEquality($constraints)) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'uniqueItems':
                    $filtered[$key] = $value;
                    break;
                case 'minProperties':
                case 'maxProperties':
                    // On a PROPERTY these two become `#[Assert\Count]`, so the callback must not repeat
                    // them. On the CLASS ITSELF there is no attribute that counts an object's own keys —
                    // `Assert\Count` measures an array-typed value, not the DTO — so dropping them left
                    // the keyword enforced by nothing. Measured 2026-08-31: Symfony was the one mode
                    // accepting an object with too few properties once the other four refused it.
                    if ($allowScalarKeywords || (!$isPropertySchema && !$belowContainer)) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'nullable':
                    // Not an assertion — permission. Dropping it did not relax anything, it made the
                    // callback REJECT a null the document allows: `items: {nullable: true}` and its
                    // map twin both came back "must be of type string". It belongs with the other
                    // annotations, which survive whatever `allowScalarKeywords` says.
                    $filtered[$key] = $value;
                    break;
                case 'x-php-instanceof':
                case 'x-openapi-recurse':
                case 'x-php-raw-object':
                case 'x-php-checked-by-class':
                case ConstraintExtractor::NULL_IS_TYPED:
                case 'x-discriminator-property':
                case 'x-discriminator-php-property':
                case 'x-discriminator-map':
                case 'x-discriminator-branches':
                    $filtered[$key] = $value;
                    break;
            }
        }

        // The key keywords read a value as an OBJECT only where `type` says so: a decoded `{"0": 1}` is
        // the PHP list `[1]`, and without the type the interpreter took it for a JSON array and skipped
        // `additionalProperties` altogether. The attribute that checks the type does not tell it.
        if (!array_key_exists('type', $filtered) && $this->declaresObjectOnly($constraints['type'] ?? null)) {
            foreach (['additionalProperties', 'unevaluatedProperties', 'patternProperties', 'propertyNames'] as $keyKeyword) {
                if (array_key_exists($keyKeyword, $filtered)) {
                    $filtered['type'] = $constraints['type'];

                    break;
                }
            }
        }

        // minContains / maxContains are modifiers of `contains` — the runtime callback reads them
        // but they carry no meaning on their own, so they only survive next to a kept `contains`.
        if (array_key_exists('contains', $filtered)) {
            foreach (['minContains', 'maxContains'] as $containsModifier) {
                // `2.0` is the integer 2 to JSON Schema; dropped as "not an int", the modifier was gone
                // and `contains` fell back to its default of one match.
                $modifier = $constraints[$containsModifier] ?? null;
                if (is_int($modifier) || (is_float($modifier) && floor($modifier) === $modifier)) {
                    $filtered[$containsModifier] = $constraints[$containsModifier];
                }
            }
        }

        if (is_array($filtered['properties'] ?? null)) {
            $hasAdditionalOrUnevaluated = array_key_exists('additionalProperties', $filtered)
                || array_key_exists('unevaluatedProperties', $filtered);
            if (!$hasAdditionalOrUnevaluated) {
                $hasMeaningfulPropertyConstraints = false;
                foreach ($filtered['properties'] as $schema) {
                    if ($schema !== []) {
                        $hasMeaningfulPropertyConstraints = true;
                        break;
                    }
                }
                if (!$hasMeaningfulPropertyConstraints) {
                    $filtered = array_diff_key($filtered, ['properties' => true]);
                }
            }
        }

        // Symfony and yii3 judge the built object: a branch read as "is that class" (`x-php-instanceof`) or
        // left to a class (`x-php-checked-by-class`) evaluates no names, so an `unevaluatedProperties` beside
        // it refused the very keys that branch's schema evaluates — `{"y": null}` for `allOf: [$ref One,
        // {anyOf: [$ref Four, …]}]` (5.3.4). Not judged there; the closed-object limitation covers it.
        if ($unevaluatedUnknowable && in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)) {
            $filtered = array_diff_key($filtered, ['unevaluatedProperties' => true]);
        }
        if (
            array_key_exists('unevaluatedProperties', $filtered)
            && in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)
        ) {
            $applicators = array_intersect_key($filtered, array_flip(['allOf', 'anyOf', 'oneOf', 'if', 'then', 'else', 'dependentSchemas', 'not']));
            if (self::appliesAClassBranch($applicators)) {
                $filtered = array_diff_key($filtered, ['unevaluatedProperties' => true]);
            }
        }

        // `nullable` rides along, it never keeps a subschema alive on its own: it grants permission,
        // it asserts nothing, and a schema holding only permissions has nothing for the callback to
        // do. Without this the callback was emitted for classes that needed none — measured, the
        // symfony corpus grew five hundred lines of interpreter that would never report anything.
        if ($filtered !== [] && array_diff(array_keys($filtered), self::INTERPRETER_ANNOTATION_KEYWORDS) === []) {
            return [];
        }

        return $filtered;
    }

    /**
     * The properties held as a built class whose schema REFERENCES that very class and says more beside
     * the reference: `{allOf: [$ref Coral], required: [bee]}` or `{$ref: Coral, not: {…}}`, typed Coral.
     * What stands beside the reference is the use site's — Coral checks its own schema and never heard
     * of it — so the interpreter judges it against Coral's payload view. A property whose class was
     * written FROM its schema (an inline object, an `allOf` with an inline part) is not one: that class
     * owns every keyword there. Nor is a reference to a union, whose branches are its own.
     *
     * @param array<string, mixed> $classSchema the class schema the constraints are extracted from
     * @param array<int, SchemaProperty> $properties the class's properties, typed as rendered
     * @return array<string, true>
     */
    public function propertiesBesideTheirReferencedClass(array $classSchema, array $properties, string $className): array
    {
        $rawProperties = is_array($classSchema['properties'] ?? null) ? $classSchema['properties'] : [];
        $around = [];
        foreach ($properties as $property) {
            $rawSchema = $rawProperties[$property['openApiName']] ?? null;
            $ref = is_array($rawSchema) ? $this->shapes->referenceOrSingleRefAllOf($rawSchema) : null;
            if ($ref === null) {
                continue;
            }
            $referenced = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
            // A union is no built class: its member is, and the union's own branches are what the
            // enclosing schema judges it by already (`validateOpenApiApplicatorsAroundDto()`).
            if (
                array_key_exists($referenced, $this->run->dtoSchemas)
                && !$this->inheritance->rendersAsUnionInterface($referenced)
                && PhpEmission::shortClassName(ltrim($property['type'], '?')) === $referenced
            ) {
                $around[$property['openApiName']] = true;
            }
        }

        return $around;
    }

    /**
     * The use-site schema around a built class without the `required` names the mode checks on the
     * raw input already. Those are the names the class does not declare: its payload view
     * (`toOpenApiValidationPayload()`) holds only declared properties, so such a name always looked
     * absent there — `{allOf: [$ref Shape], required: [paw]}`, Shape without `paw`, refused every
     * payload that sent it.
     *
     * @param array<string, mixed> $schema
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private function withoutRequiredNames(array $schema, array $names): array
    {
        if ($names === [] || !is_array($schema['required'] ?? null)) {
            return $schema;
        }
        $required = array_values(array_filter(
            array: $schema['required'],
            callback: static fn(mixed $name): bool => !in_array($name, $names, true),
        ));
        $kept = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword !== 'required') {
                $kept[$keyword] = $value;
            }
        }

        return $required === [] ? $kept : [...$kept, 'required' => $required];
    }

    /**
     * A use-site schema marked, with every subschema below it, as written around a built class (see
     * `AROUND_NESTED_DTO_MARKER`): a branch that reaches into a nested class — `oneOf: [{properties:
     * {walrus: {properties: {crane: {minimum: 5}}}}}]`, `walrus` a built Fox — is the use site's too, and
     * Fox's own check knows nothing of `crane`'s bound there. A use-site schema holding nothing but its
     * `type` says nothing the built object can fail, so it stays as it was.
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function markedAroundANestedDto(array $schema, int $depth = 0, bool $evenTypeAlone = false): array
    {
        if ($schema === [] || $depth >= 64 || ($depth === 0 && !$evenTypeAlone && array_diff(array_keys($schema), ['type', 'nullable']) === [])) {
            return $schema;
        }
        $marked = [];
        foreach ($schema as $keyword => $value) {
            if (!is_array($value)) {
                $marked[$keyword] = $value;

                continue;
            }
            $marked[$keyword] = match (true) {
                in_array($keyword, ['properties', 'patternProperties', 'dependentSchemas', 'prefixItems', 'oneOf', 'anyOf', 'allOf'], true) => array_map(
                    callback: fn(mixed $child): mixed => is_array($child) ? $this->markedAroundANestedDto(schema: $child, depth: $depth + 1) : $child,
                    array: $value,
                ),
                in_array($keyword, ['items', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'contains', 'not', 'if', 'then', 'else'], true) => $this->markedAroundANestedDto(
                    schema: $value,
                    depth: $depth + 1,
                ),
                default => $value,
            };
        }

        return [...$marked, self::AROUND_NESTED_DTO_MARKER => true];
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
        if (array_key_exists($key, $node)) {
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
