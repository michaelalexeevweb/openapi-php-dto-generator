<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command;

use Closure;
use InvalidArgumentException;
use OpenapiPhpDtoGenerator\Command\Generation\DtoGenerator;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GeneratorVersion;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;
use OpenapiPhpDtoGenerator\Command\Target\Emission\EmitterProfile;
use OpenapiPhpDtoGenerator\Command\Target\Emission\EmitterProfileFactory;
use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Command\Target\TargetResolver;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use Twig\Environment;

/**
 * @phpstan-type SchemaProperty array{
 *   name: string,
 *   openApiName: string,
 *   type: string,
 *   nullable: bool,
 *   schemaNullable?: bool,
 *   required: bool,
 *   default: mixed,
 *   description: string|null,
 *   example: string|null,
 *   temporalFormat?: string|null,
 *   unionTemporalFormats?: list<string>,
 *   itemsTemporalFormat?: string|null,
 *   inPath?: bool,
 *   inQuery?: bool,
 *   inHeader?: bool,
 *   inCookie?: bool,
 *   inQueryString?: bool,
 *   parameterStyle?: string|null,
 *   parameterExplode?: bool|null,
 *   allowReserved?: bool,
 *   allowEmptyValue?: bool|null,
 *   constraints?: array<string, mixed>,
 *   readOnly?: bool,
 *   writeOnly?: bool,
 *   deprecated?: bool,
 *   isMap?: bool,
 *   isShapeUnion?: bool
 * }
 * @phpstan-type SchemaMetadata array{
 *   properties: array<int, SchemaProperty>,
 *   extends: string|null,
 *   unionTypes: array<string>,
 *   discriminator: array{propertyName: string, mapping: array<array-key, string>}|null,
 *   abstract?: bool
 * }
 */
#[AsCommand(name: 'openapi:generate-dto', description: 'Generate DTO classes from an OpenAPI document: schemas, request bodies, parameters and responses')]
final class GenerateDtoCommand extends Command
{
    // The command reads the options and the settings below; the generation itself is a `DtoGenerator`,
    // a fresh one per `generateFrom*()` call and per document of a CLI run. The generator makes the
    // run's services and picks the mode's emitter (`Command\Mode`); after a run, the registry it built
    // is copied onto the public properties of this class (`mirrorRunOutput()`).

    /**
     * Asks whether a class or interface is autoloadable in THIS process — the generator usually runs
     * inside the application, so it answers for the application's vendor. Replaceable for tests.
     *
     * @var Closure(string): bool
     */
    private readonly Closure $classExists;

    private readonly GeneratorVersion $installedGeneratorVersion;

    /** The generator of the current run (or of the last one, until the next starts). */
    private DtoGenerator $generator;

    /** The executor of every plan a run publishes; null: a default one. */
    private readonly ?GeneratedFilePublisher $publisher;

    /**
     * @param (Closure(string): bool)|null $classExists whether a class or interface is autoloadable here
     * @param GeneratorVersion|null $generatorVersion the version the generated headers name; null: the one
     *                                                Composer installed. A test passes a fixed one.
     * @param GeneratedFilePublisher|null $publisher the executor of the plans; null: a default one. A test passes
     *                                               one whose filesystem step fails, to reach the rollback.
     */
    public function __construct(
        ?string $name = null,
        ?Closure $classExists = null,
        ?GeneratorVersion $generatorVersion = null,
        ?GeneratedFilePublisher $publisher = null,
    ) {
        parent::__construct($name);
        $this->publisher = $publisher;
        $this->installedGeneratorVersion = $generatorVersion ?? GeneratorVersion::installed();
        $this->classExists = $classExists ?? static fn(string $class): bool => class_exists($class) || interface_exists($class);
        $this->useTarget(Target::minimum(self::ATTRIBUTE_MODE_RUNTIME));
        $this->generator = new DtoGenerator(config: $this->generationConfig(), capabilities: $this->capabilities);
    }

    /** Generation mode backed by this library's runtime (DtoValidator/Normalizer/Deserializer). */
    public const string ATTRIBUTE_MODE_RUNTIME = 'runtime';

    /** Generation mode emitting Symfony Validator/Serializer attributes (no library runtime). */
    public const string ATTRIBUTE_MODE_SYMFONY = 'symfony';

    /**
     * Generation mode emitting first-party Laravel artefacts: a plain DTO carrying a `rules()` array
     * for `illuminate/validation` (no library runtime, and nothing to install — `FormRequest` and the
     * validator ship with the framework).
     */
    public const string ATTRIBUTE_MODE_LARAVEL = 'laravel';

    /**
     * Generation mode emitting `spatie/laravel-data` classes: ONE `Data` subclass per schema instead of
     * the FormRequest + DTO pair, hydrated and normalized by that package's own pipeline.
     *
     * Opt-in rather than default, and the only mode whose output needs a third-party package installed.
     * What it buys is presence tracking as a language-level fact: an unprovided optional property IS a
     * `Spatie\LaravelData\Optional`, so PATCH semantics need no emitted flag array.
     */
    public const string ATTRIBUTE_MODE_LARAVEL_DATA = 'laravel-data';

    /**
     * Generation mode emitting `yiisoft/validator` attributes on a `yiisoft/input-http` input class,
     * hydrated by `yiisoft/hydrator` and validated through `yiisoft/hydrator-validator`.
     *
     * Yii3 applications are already served by runtime mode over PSR-7 (`DtoDeserializerPsr7`), so this
     * mode buys native-attribute ergonomics rather than capability — with one honest limit the other
     * framework modes do not have: Yii3 does NOT turn a failed validation into a 422 by itself. The
     * emitted class implements `ValidatedInputInterface`, and the action reads `getValidationResult()`.
     *
     * Two measured facts shape the emitter, both verified against the real packages rather than the
     * docs: `#[Callback]` is `TARGET_CLASS`, so the interpreter is entered ONCE per object with the DTO
     * as its value (the Symfony packaging, not the Laravel one); and a bare `#[Nested]` cascades into a
     * nested class's own attributes, so recursive schemas need no repeated rule set.
     */
    public const string ATTRIBUTE_MODE_YII3 = 'yii3';

    /** @var array<int, string> */
    public const array ATTRIBUTE_MODES = [
        self::ATTRIBUTE_MODE_RUNTIME,
        self::ATTRIBUTE_MODE_SYMFONY,
        self::ATTRIBUTE_MODE_LARAVEL,
        self::ATTRIBUTE_MODE_LARAVEL_DATA,
        self::ATTRIBUTE_MODE_YII3,
    ];

    /**
     * `--traits-directory` and its namespace: where the framework modes' traits are written once, for
     * every DTO to import. Null: one copy next to the DTOs of each namespace.
     *
     * @var array{directory: string, namespace: string}|null
     */
    private ?array $traitsPlacement = null;

    public ?Environment $twig = null;

    /** @var array<string, array<mixed>> */
    public array $dtoSchemas = [];

    /** @var array<string, array{type: string, values: array<int, string|int>, caseNames: array<int, string>, descriptions: array<int, ?string>}> */
    public array $enumSchemas = [];

    /** @var array<string, true> */
    public array $parentClasses = [];

    /** @var array<string, array<int, string>> */
    public array $unionInterfacesByClass = [];

    /** @var array<string, array{propertyName: string, mapping: array<array-key, string>}> */
    public array $discriminatorSchemas = [];

    /** @var array<string, string|null> */
    public array $schemaSourceFiles = [];

    /** @var array<string, string> */
    public array $schemaNamespaces = [];

    /** @var array<string, string> */
    public array $schemaOutputDirectories = [];

    /** @var array<string, string|null> */
    public array $enumSourceFiles = [];

    /** @var array<string, string> */
    public array $enumNamespaces = [];

    /** @var array<string, string> */
    public array $enumOutputDirectories = [];

    /**
     * Source endpoint (e.g. "GET /api/orders/shipment-report/{date}") of a DTO derived from an
     * operation — path/query parameters, an inline request body, or an inline response schema —
     * keyed by generated class name. Emitted as a `Route:` doc line so the endpoint a DTO belongs
     * to is discoverable.
     *
     * @var array<string, string>
     */
    public array $endpointByClass = [];

    /**
     * The one docblock line of an `<Operation>QueryParams` class: which of the operation's parameter
     * locations it holds, keyed by generated class name.
     *
     * @var array<string, string>
     */
    public array $parameterSummaryByClass = [];

    /**
     * Classes whose schema — or the operation that produced it — is marked `deprecated`.
     *
     * Read by every renderer when it builds the class docblock, the same way `endpointByClass` is.
     *
     * @var array<string, true>
     */
    public array $deprecatedByClass = [];

    /**
     * Origin of a DTO the generator synthesised itself (an inline nested object/array-item/allOf
     * schema that has no name in the spec), keyed by generated class name and expressed as
     * "OwnerClass.property" (with a "[]" suffix for array-item types). Emitted as a `From:` doc line
     * so the field a nameless DTO was inlined from is discoverable.
     *
     * @var array<string, string>
     */
    public array $relatedByClass = [];

    /**
     * Cache of parsed external documents: canonical file path => [schemaName => schemaDefinition].
     *
     * @var array<string, array<string, mixed>>
     */
    public array $externalDocSchemas = [];

    /**
     * Raw, unmodified schema definitions keyed by generated class name, captured for every
     * registered schema (DTOs and enums alike). Lets a property that only carries a $ref recover
     * keywords declared on the referenced schema itself — notably `default`, which lives on the
     * target schema, not on the inline `{$ref: ...}` node.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $rawSchemasByClass = [];

    public ?string $rootSpecFile = null;

    public string $baseOutputDirectory = '';
    public string $baseNamespace = '';

    /**
     * Generation mode. 'runtime' (default) emits DTOs backed by this library's
     * DtoValidator/DtoNormalizer/DtoDeserializer. 'symfony' emits plain data classes
     * decorated with Symfony Validator/Serializer attributes, validated and mapped by
     * Symfony itself (no copy-runtime).
     */
    public string $attributeMode = self::ATTRIBUTE_MODE_RUNTIME;

    /**
     * The emission strategies the run's `Target` (`--mode=<mode>[:<version>]`, `--php`, else the
     * consumer's composer.json) picked per slot. The minimum profile — PHP 8.3, the oldest framework —
     * until `useTarget()` says otherwise.
     */
    public EmitterProfile $emitterProfile;

    /** What the target turned on; read where the output is checked rather than written. */
    private Capabilities $capabilities;

    /**
     * Explicit per-external-ref placement, keyed by the canonical (realpath) ref file. When an
     * external $ref resolves to a mapped file, its schemas go to the mapped output directory /
     * namespace instead of the default spec-name-derived placement. Set via --ref / --ref-namespace.
     *
     * @var array<string, string>
     */
    public array $refOutputDirectoryMap = [];

    /** @var array<string, string> */
    public array $refNamespaceMap = [];

    /**
     * Symfony mode: also emit `<Op>PathParams`, a DTO of the operation's `in: path` parameters. Symfony
     * has no attribute that binds route parameters to an object, so the class is only of use to an
     * application that registers a value resolver of its own — README.symfony.md shows one.
     */
    public bool $symfonyPathParams = false;

    /**
     * symfony and yii3: also give each JSON request body class its wire schema, `OPENAPI_WIRE_SCHEMA`, and the
     * `OpenApiWireValidation` trait with `validateOpenApiBody()` — the recipe that judges a body as the client
     * sent it, before the framework builds the DTO (README.symfony.md, README.yii3.md). Off by default since
     * 5.3: without the recipe it is code nothing calls.
     */
    public bool $wireValidation = false;

    /**
     * Whether the header of every generated file names the generator's version —
     * ` * Generated by michaelalexeevweb/openapi-php-dto-generator 5.3.14.` — so a project can check in CI
     * that its generated code comes from the version it expects. On by default; `--no-generator-version`.
     */
    public bool $generatorVersion = true;

    /**
     * Whether a `pattern` with nested repetition (`(a+)+`), which can spend the whole PCRE backtrack limit on
     * one value of every request, is generated anyway, with a warning. Off: it stops generation.
     * `--allow-backtracking-patterns`.
     */
    public bool $allowBacktrackingPatterns = false;

    /**
     * Laravel mode: whether every request payload DTO gets its `<Dto>FormRequest`. Off for a project with
     * `illuminate/validation` but no `laravel/framework`, where `FormRequest` does not exist and the DTO's
     * `rules()`, `withValidator()` and `fromValidated()` are driven by the project's own code.
     */
    public bool $laravelFormRequest = true;

    /**
     * The framework modes: the words their validation trait reports failures with (`--messages-class`),
     * written into the trait at generation time. Runtime mode takes an instance at run time instead —
     * `new DtoValidator($templates)`.
     */
    public ?ValidationMessageTemplatesInterface $messageTemplates = null;

    public string $generatedDtoInterfaceImportFqcn = 'OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface';
    public string $unsetValueImportFqcn = 'OpenapiPhpDtoGenerator\Contract\UnsetValue';

    /** Emit for this target from now on: the strategy of every slot is picked from its capabilities. */
    public function useTarget(Target $target): void
    {
        $this->capabilities = Capabilities::of($target);
        $this->emitterProfile = EmitterProfileFactory::create($this->capabilities);
    }

    /**
     * `--wire-validation`: symfony and yii3 also write `validateOpenApiBody()` for each JSON request body class.
     */
    public function withWireValidation(bool $enabled = true): static
    {
        $this->wireValidation = $enabled;

        return $this;
    }

    /**
     * `--no-generator-version` is `withGeneratorVersion(false)`: no version line in the generated headers.
     */
    public function withGeneratorVersion(bool $enabled = true): static
    {
        $this->generatorVersion = $enabled;

        return $this;
    }

    /**
     * `--allow-backtracking-patterns` is `withBacktrackingPatternsAllowed()`: a `pattern` with nested repetition
     * is generated, with a warning, instead of stopping generation.
     */
    public function withBacktrackingPatternsAllowed(bool $allowed = true): static
    {
        $this->allowBacktrackingPatterns = $allowed;

        return $this;
    }

    /**
     * Write the framework modes' traits once into `$directory` under `$namespace`, imported by every DTO,
     * as `--traits-directory` / `--traits-namespace` do.
     */
    public function useSharedTraits(string $directory, string $namespace): void
    {
        $this->traitsPlacement = [
            'directory' => rtrim($directory, '/'),
            'namespace' => DtoGenerator::assertNamespaceName(namespace: trim($namespace, '\\'), source: 'The traits namespace'),
        ];
    }

    protected function configure(): void
    {
        $this->addOption(
            name: 'file',
            shortcut: 'f',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Path to the OpenAPI document, or a mask ("specs/*/api.yml") that generates every matching document, with {n} in --directory and --namespace standing for the n-th wildcard segment',
        );
        $this->addOption(
            name: 'directory',
            shortcut: 'd',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Output directory for generated DTO classes',
        );
        $this->addOption(
            name: 'namespace',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Namespace for generated DTO classes (overrides directory-derived namespace)',
        );
        $this->addOption(
            name: 'runtime-services-directory',
            mode: InputOption::VALUE_OPTIONAL,
            description: 'With --mode=runtime: copy the runtime services into this directory (absolute, or relative to the working directory; without a value, Common inside --directory) instead of using them from vendor/',
            default: false,
        );
        $this->addOption(
            name: 'runtime-services-namespace',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Namespace for the copied runtime services (derived from --runtime-services-directory if omitted)',
        );
        $this->addOption(
            name: 'traits-directory',
            mode: InputOption::VALUE_REQUIRED,
            description: 'With a framework mode: write the shared traits (OpenApi<Mode>Validation with its OpenApi<Mode>KeywordChecks and OpenApi<Mode>FormatChecks — OpenApiLaravelValidation for laravel-data —, OpenApi<Mode>WireFormat, and OpenApiWireValidation with --wire-validation) once into this directory (absolute, or relative to the working directory) instead of one copy next to the DTOs of every namespace',
        );
        $this->addOption(
            name: 'traits-namespace',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Namespace for the shared traits of --traits-directory (derived from the directory if omitted)',
        );
        // Renamed in 3.0; registered only to answer with the new name.
        $this->addOption(
            name: 'dto-generator-directory',
            mode: InputOption::VALUE_OPTIONAL,
            description: 'Removed in 3.0: use --runtime-services-directory (see UPGRADE-3.0.md)',
            default: false,
        );
        $this->addOption(
            name: 'dto-generator-namespace',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Removed in 3.0: use --runtime-services-namespace (see UPGRADE-3.0.md)',
        );
        $this->addOption(
            name: 'mode',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Generation mode, optionally with the lowest framework version the code must run on ("symfony:8.2"): "runtime" (default, library runtime), "symfony" (Symfony Validator/Serializer attributes), "laravel" (plain DTO + Laravel validation rules), "laravel-data" (spatie/laravel-data Data classes) or "yii3" (yiisoft/validator attributes + hydrator input). Without a version, the oldest supported one: symfony 7.4, laravel 11.1, laravel-data 4.23, yii3\'s oldest. Nothing is read from composer.json',
            default: self::ATTRIBUTE_MODE_RUNTIME,
        );
        $this->addOption(
            name: 'php',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Lowest PHP version the generated code must run on ("8.4"). Default: 8.3. Nothing is read from composer.json',
        );
        $this->addOption(
            name: 'attributes',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Removed in 3.0: use --mode (see UPGRADE-3.0.md)',
        );
        $this->addOption(
            name: 'with-psr7',
            mode: InputOption::VALUE_NONE,
            description: 'Also copy the PSR-7 deserializer (DtoDeserializerPsr7) when vendoring the runtime. Requires symfony/psr-http-message-bridge in the consuming project.',
        );
        $this->addOption(
            name: 'symfony-path-params',
            mode: InputOption::VALUE_NONE,
            description: 'With --mode=symfony: also generate <Operation>PathParams DTOs of the path parameters, for a value resolver of your own (see README.symfony.md).',
        );
        $this->addOption(
            name: 'wire-validation',
            mode: InputOption::VALUE_NONE,
            description: 'With --mode=symfony or --mode=yii3: also generate validateOpenApiBody() for each JSON request body class, to judge a body as the client sent it before the framework builds the DTO (see README.symfony.md).',
        );
        $this->addOption(
            name: 'laravel-form-request',
            mode: InputOption::VALUE_NEGATABLE,
            description: 'With --mode=laravel: generate a <Dto>FormRequest next to every request payload DTO (default). --no-laravel-form-request generates the DTOs only, for a project without laravel/framework (see README.laravel.md).',
        );
        $this->addOption(
            name: 'no-generator-version',
            mode: InputOption::VALUE_NONE,
            description: 'Leave the generator version out of the header of the generated files. By default every one carries " * Generated by michaelalexeevweb/openapi-php-dto-generator <version>.", for a CI check of the version (see README.cli.md).',
        );
        $this->addOption(
            name: 'allow-backtracking-patterns',
            mode: InputOption::VALUE_NONE,
            description: 'Generate a "pattern" with nested repetition such as (a+)+, which can spend the whole PCRE backtrack limit on every value, with a warning instead of stopping (see README.validation.md).',
        );
        $this->addOption(
            name: 'messages-class',
            mode: InputOption::VALUE_REQUIRED,
            description: 'Framework modes: a class implementing OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface, autoloadable and constructible without arguments; its sentences are written into the validation trait (see UPGRADE-5.0.md).',
        );
        $this->addOption(
            name: 'ref',
            mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            description: 'Placement for an external $ref file or directory: "<refFileOrDir>=<directory>=<namespace>". A directory key maps every ref\'d file inside it. Repeatable. The two-part form "<refFileOrDir>=<directory>" takes its namespace from a matching --ref-namespace.',
        );
        $this->addOption(
            name: 'ref-namespace',
            mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            description: 'Namespace for a two-part --ref: "<refFileOrDir>=<namespace>". Repeatable. Not needed with the three-part --ref, which names the namespace itself.',
        );
        $this->addOption(
            name: 'only',
            mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            description: 'Generate only the classes whose name matches this mask ("Pet", "Order*"), and every class they need. Repeatable.',
        );
        $this->addOption(
            name: 'exclude',
            mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            description: 'Do not generate the classes whose name matches this mask; a kept class that needs one is an error. Repeatable.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // File path must be provided only via --file
        $fileOption = $input->getOption('file');
        $file = is_string($fileOption) ? trim($fileOption) : '';
        $directoryOption = $input->getOption('directory');
        $directory = is_string($directoryOption) ? trim($directoryOption) : '';
        $namespaceOption = $input->getOption('namespace');
        $namespaceOption = is_string($namespaceOption) ? trim($namespaceOption) : '';
        $removedOption = $this->removedOptionError($input);
        if ($removedOption !== null) {
            $io->error($removedOption);

            return Command::FAILURE;
        }
        $modeOption = $input->getOption('mode');
        $phpOption = $input->getOption('php');
        try {
            $target = (new TargetResolver(modes: self::ATTRIBUTE_MODES))->resolve(
                modeOption: is_string($modeOption) && $modeOption !== '' ? $modeOption : self::ATTRIBUTE_MODE_RUNTIME,
                phpOption: is_string($phpOption) ? trim($phpOption) : null,
            );
        } catch (InvalidArgumentException $exception) {
            $io->error($exception->getMessage());
            return Command::FAILURE;
        }
        $mode = $target->mode;
        $this->useTarget($target);

        $missingOption = self::missingOptionError(
            file: $file,
            directory: $directory,
            emptyNamespaceGiven: $input->hasParameterOption('--namespace') && $namespaceOption === '',
        );
        if ($missingOption !== null) {
            $io->error($missingOption);

            return Command::FAILURE;
        }

        try {
            $documents = $this->generator->resolveDocuments(file: $file, directory: $directory, namespace: $namespaceOption);
        } catch (RuntimeException $exception) {
            $io->error($exception->getMessage());
            return Command::FAILURE;
        }

        try {
            ['directory' => $dtoGeneratorDirectory, 'namespace' => $dtoGeneratorNamespace] = $this->runtimeServicesOption($input);
            $traitsPlacement = $this->traitsPlacementOption($input);
        } catch (RuntimeException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $refPairs = $this->stringListOption($input, 'ref');
        $refNamespacePairs = $this->stringListOption($input, 'ref-namespace');
        $filter = new GeneratedClassFilter(
            only: $this->stringListOption($input, 'only'),
            exclude: $this->stringListOption($input, 'exclude'),
        );

        $withPsr7 = $input->getOption('with-psr7') === true;
        $this->symfonyPathParams = $input->getOption('symfony-path-params') === true;
        $this->wireValidation = $input->getOption('wire-validation') === true;
        $this->generatorVersion = $input->getOption('no-generator-version') !== true;
        $this->allowBacktrackingPatterns = $input->getOption('allow-backtracking-patterns') === true;
        $formRequestOption = $input->getOption('laravel-form-request');
        $this->laravelFormRequest = $formRequestOption !== false;

        try {
            $messagesClass = $input->getOption('messages-class');
            if (is_string($messagesClass)) {
                $this->messageTemplates = self::messageTemplatesOf($messagesClass);
            }
        } catch (RuntimeException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        try {
            $this->setExternalRefMappings($refPairs, $refNamespacePairs);
            ['count' => $count, 'warnings' => $warnings] = DtoGenerator::generateDocuments(
                config: $this->generationConfig(mode: $mode),
                capabilities: $this->capabilities,
                documents: $documents,
                namesDocumentInErrors: $this->generator->isMask($file),
                filter: $filter,
                dtoGeneratorDirectory: $dtoGeneratorDirectory,
                dtoGeneratorNamespace: $dtoGeneratorNamespace,
                withPsr7: $withPsr7,
                traitsPlacement: $mode === self::ATTRIBUTE_MODE_RUNTIME ? null : $traitsPlacement,
                publisher: $this->publisher,
            );
        } catch (RuntimeException $exception) {
            $io->error($exception->getMessage());
            return Command::FAILURE;
        }

        $warnings = [
            ...$warnings,
            ...$this->ignoredOptionWarnings(
                input: $input,
                mode: $mode,
                formRequestOption: $formRequestOption,
                dtoGeneratorDirectory: $dtoGeneratorDirectory,
                traitsPlacement: $traitsPlacement,
            ),
        ];

        $this->reportWarnings(
            io: $io,
            warnings: $warnings,
            psr7InRuntimeMode: $withPsr7 && $mode === self::ATTRIBUTE_MODE_RUNTIME,
            servicesCopied: $dtoGeneratorDirectory !== null,
        );
        $this->reportGenerated(io: $io, documents: $documents, count: $count, isMask: $this->generator->isMask($file));

        return Command::SUCCESS;
    }

    /**
     * The error for an option 3.0 removed or renamed, null when the command line has none.
     */
    private function removedOptionError(InputInterface $input): ?string
    {
        if ($input->getOption('attributes') !== null) {
            return 'Option --attributes was removed in 3.0: use --mode=<mode>[:<version>] instead (--attributes=symfony is --mode=symfony). See UPGRADE-3.0.md.';
        }
        foreach (['dto-generator-directory' => 'runtime-services-directory', 'dto-generator-namespace' => 'runtime-services-namespace'] as $removed => $renamed) {
            if ($input->hasParameterOption('--' . $removed)) {
                return sprintf('Option --%s was renamed in 3.0: use --%s instead. See UPGRADE-3.0.md.', $removed, $renamed);
            }
        }

        return null;
    }

    /**
     * The error for a required option left out or left empty, null when all are given.
     */
    private static function missingOptionError(string $file, string $directory, bool $emptyNamespaceGiven): ?string
    {
        if ($file === '') {
            return 'Option --file is required. Example: --file=OpenApiExamples/example-3.0.yaml';
        }

        if ($directory === '') {
            return 'Option --directory is required. Example: --directory=generated/test';
        }

        if ($emptyNamespaceGiven) {
            return 'Option --namespace cannot be empty. Example: --namespace=Generated\Test';
        }

        return null;
    }

    /**
     * Where `--runtime-services-directory` copies the runtime services, and under which namespace;
     * both null without the option.
     *
     * @return array{directory: string|null, namespace: string|null}
     */
    private function runtimeServicesOption(InputInterface $input): array
    {
        $dtoGeneratorDirectoryOption = $input->getOption('runtime-services-directory');
        if ($dtoGeneratorDirectoryOption === false) {
            return ['directory' => null, 'namespace' => null];
        }
        $dtoGeneratorNamespaceOption = $input->getOption('runtime-services-namespace');

        if (is_string($dtoGeneratorDirectoryOption) && trim($dtoGeneratorDirectoryOption) === '') {
            throw new RuntimeException(
                'Option --runtime-services-directory cannot be empty. Example: --runtime-services-directory=src/Generated/Runtime',
            );
        }

        return self::runtimeServicesPlacement(
            directory: is_string($dtoGeneratorDirectoryOption) ? $dtoGeneratorDirectoryOption : 'Common',
            namespace: is_string($dtoGeneratorNamespaceOption) ? $dtoGeneratorNamespaceOption : null,
            namespaceSource: '--runtime-services-namespace',
        );
    }

    /**
     * Where the runtime services are copied and under which namespace, read alike from the CLI options and
     * from the PHP API's arguments: a namespace given is checked, a directory other than the default
     * `Common` without one names its own (`src/Runtime` → `Src\Runtime`); `Common` without one lives under
     * the DTO namespace, decided per document.
     *
     * @return array{directory: string, namespace: string|null}
     */
    private static function runtimeServicesPlacement(string $directory, ?string $namespace, string $namespaceSource): array
    {
        if ($namespace !== null && trim($namespace) !== '') {
            DtoGenerator::assertNamespaceName(namespace: trim($namespace, '\\'), source: $namespaceSource);
        }

        // Keep existing CLI behavior: when custom directory is provided without namespace,
        // derive namespace from directory path itself.
        if ($namespace === null && $directory !== 'Common') {
            $namespace = DtoGenerator::directoryToNamespace($directory);
        }

        return ['directory' => $directory, 'namespace' => $namespace];
    }

    /**
     * The options given that the mode of this run has no use for.
     *
     * @param array{directory: string, namespace: string}|null $traitsPlacement
     * @return list<string>
     */
    private function ignoredOptionWarnings(
        InputInterface $input,
        string $mode,
        mixed $formRequestOption,
        ?string $dtoGeneratorDirectory,
        ?array $traitsPlacement,
    ): array {
        $warnings = [];
        // The copied services are the runtime mode's own deserializer, normalizer and validator;
        // a DTO of any other mode never references them, so copying them there only left
        // dead code in the consumer's tree.
        if ($this->symfonyPathParams && $mode !== self::ATTRIBUTE_MODE_SYMFONY) {
            $warnings[] = sprintf(
                'Option --symfony-path-params is ignored with --mode=%s: path parameters are already part of its DTO.',
                $mode,
            );
        }
        if ($this->wireValidation && !in_array($mode, [self::ATTRIBUTE_MODE_SYMFONY, self::ATTRIBUTE_MODE_YII3], true)) {
            $warnings[] = sprintf(
                'Option --wire-validation is ignored with --mode=%s: it judges the body as sent itself.',
                $mode,
            );
        }
        if ($formRequestOption !== null && $mode !== self::ATTRIBUTE_MODE_LARAVEL) {
            $warnings[] = sprintf(
                'Option --%slaravel-form-request is ignored with --mode=%s: only laravel mode generates a FormRequest.',
                $formRequestOption === false ? 'no-' : '',
                $mode,
            );
        }
        if ($this->messageTemplates !== null && $mode === self::ATTRIBUTE_MODE_RUNTIME) {
            $warnings[] = 'Option --messages-class is ignored with --mode=runtime: pass the templates to the runtime services instead (new DtoValidator($templates)).';
        }
        if (($dtoGeneratorDirectory !== null || $input->getOption('runtime-services-namespace') !== null) && $mode !== self::ATTRIBUTE_MODE_RUNTIME) {
            $warnings[] = sprintf(
                'Options --runtime-services-directory and --runtime-services-namespace are ignored with --mode=%s: those DTOs use no runtime services.',
                $mode,
            );
        }
        if (($traitsPlacement !== null || $input->getOption('traits-namespace') !== null) && $mode === self::ATTRIBUTE_MODE_RUNTIME) {
            $warnings[] = 'Options --traits-directory and --traits-namespace are ignored with --mode=runtime: its DTOs use no generated traits.';
        } elseif ($traitsPlacement === null && $input->getOption('traits-namespace') !== null) {
            $warnings[] = 'Option --traits-namespace is ignored without --traits-directory: the traits are written next to the DTOs that use them.';
        }

        return $warnings;
    }

    /**
     * @param list<string> $warnings
     */
    private function reportWarnings(SymfonyStyle $io, array $warnings, bool $psr7InRuntimeMode, bool $servicesCopied): void
    {
        if ($psr7InRuntimeMode && !$servicesCopied) {
            // Nothing is copied without a directory to copy into; the note said "copied" all the same.
            $io->warning('Option --with-psr7 is ignored without --runtime-services-directory: the runtime services are used from vendor/, where DtoDeserializerPsr7 already is.');
        } elseif ($psr7InRuntimeMode) {
            $io->note(
                message: 'PSR-7 deserializer copied. Install the bridge in your project: '
                . 'composer require symfony/psr-http-message-bridge',
            );
        }

        foreach (array_unique($warnings) as $warning) {
            $io->warning($warning);
        }
    }

    /**
     * @param list<array{file: string, directory: string, namespace: string}> $documents
     */
    private function reportGenerated(SymfonyStyle $io, array $documents, int $count, bool $isMask): void
    {
        if (!$isMask) {
            $io->success(sprintf(
                'Generated %d DTO class(es) in %s with namespace %s.',
                $count,
                SchemaPlacement::resolveOutputDirectory($documents[0]['directory']),
                $documents[0]['namespace'],
            ));

            return;
        }

        $io->listing(array_map(
            callback: fn(array $document): string => sprintf(
                '%s → %s (%s)',
                $document['file'],
                SchemaPlacement::resolveOutputDirectory($document['directory']),
                $document['namespace'],
            ),
            array: $documents,
        ));
        $io->success(sprintf('Generated %d DTO class(es) from %d document(s).', $count, count($documents)));
    }

    /**
     * Where `--traits-directory` writes the framework modes' traits, once for every DTO: the directory
     * (absolute, or from the working directory) and its namespace — `--traits-namespace`, else derived
     * from the directory as the runtime services' namespace is. Null without the option: each namespace
     * of DTOs then gets its own copy.
     *
     * @return array{directory: string, namespace: string}|null
     */
    private function traitsPlacementOption(InputInterface $input): ?array
    {
        $directoryOption = $input->getOption('traits-directory');
        if (!is_string($directoryOption)) {
            return null;
        }
        $directory = trim($directoryOption);
        if ($directory === '') {
            throw new RuntimeException('Option --traits-directory cannot be empty. Example: --traits-directory=src/Generated/Traits');
        }
        $namespaceOption = $input->getOption('traits-namespace');
        $namespace = is_string($namespaceOption) ? trim(trim($namespaceOption), '\\') : '';
        // The global namespace is no place for them: a DTO there could not import a trait of that name.
        $namespace = $namespace !== ''
            ? DtoGenerator::assertNamespaceName(namespace: $namespace, source: '--traits-namespace')
            : DtoGenerator::directoryToNamespace($directory);

        return ['directory' => SchemaPlacement::resolveOutputDirectory($directory), 'namespace' => $namespace];
    }

    /**
     * @return list<string>
     */
    private function stringListOption(InputInterface $input, string $name): array
    {
        $value = $input->getOption($name);

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /**
     * Generates the DTOs of the document in `$filePath` into `$outputDirectory`.
     *
     * With `$runtimeServicesDirectory` (runtime mode) the run also copies the runtime services, exactly as
     * `--runtime-services-directory` / `--runtime-services-namespace` / `--with-psr7` do on the command line:
     * the DTOs, the shared traits and the service copies are ONE plan, checked once before anything on disk
     * changes and written in one transaction — a failure leaves the tree as it was — and the files are those
     * the command writes for the same options. `'Common'` is the default `<output>/Common`; another
     * relative directory is read from the working directory. Without it the call writes the DTOs alone, as
     * before; `copyCommonServices()` after it still copies the services as a second publication.
     */
    public function generateFromFile(
        string $filePath,
        string $outputDirectory,
        string $namespace,
        string $mode = self::ATTRIBUTE_MODE_RUNTIME,
        ?string $runtimeServicesDirectory = null,
        ?string $runtimeServicesNamespace = null,
        bool $withPsr7 = false,
    ): int {
        try {
            $this->setAttributeMode($mode);
            if ($runtimeServicesDirectory === null && $runtimeServicesNamespace === null && !$withPsr7) {
                $this->generator = new DtoGenerator(config: $this->generationConfig(), capabilities: $this->capabilities, publisher: $this->publisher);

                return $this->generator->generateFromFile(filePath: $filePath, outputDirectory: $outputDirectory, namespace: $namespace);
            }

            return $this->generateAsTheCommand(
                filePath: $filePath,
                openApi: null,
                outputDirectory: $outputDirectory,
                namespace: $namespace,
                runtimeServicesDirectory: $runtimeServicesDirectory,
                runtimeServicesNamespace: $runtimeServicesNamespace,
                withPsr7: $withPsr7,
            );
        } finally {
            $this->mirrorRunOutput();
        }
    }

    /**
     * Generates the DTOs of a document handed over as an array; `$runtimeServicesDirectory`,
     * `$runtimeServicesNamespace` and `$withPsr7` as in {@see generateFromFile()}.
     *
     * @param array<mixed> $openApi
     */
    public function generateFromArray(
        array $openApi,
        string $outputDirectory,
        string $namespace,
        string $mode = self::ATTRIBUTE_MODE_RUNTIME,
        ?string $runtimeServicesDirectory = null,
        ?string $runtimeServicesNamespace = null,
        bool $withPsr7 = false,
    ): int {
        try {
            DtoGenerator::assertNamespaceName(namespace: $namespace, source: 'namespace');
            $this->setAttributeMode($mode);
            if ($runtimeServicesDirectory === null && $runtimeServicesNamespace === null && !$withPsr7) {
                $this->generator = new DtoGenerator(config: $this->generationConfig(), capabilities: $this->capabilities, publisher: $this->publisher);

                return $this->generator->generateFromArray(openApi: $openApi, outputDirectory: $outputDirectory, namespace: $namespace);
            }

            return $this->generateAsTheCommand(
                filePath: '',
                openApi: $openApi,
                outputDirectory: $outputDirectory,
                namespace: $namespace,
                runtimeServicesDirectory: $runtimeServicesDirectory,
                runtimeServicesNamespace: $runtimeServicesNamespace,
                withPsr7: $withPsr7,
            );
        } finally {
            $this->mirrorRunOutput();
        }
    }

    /**
     * One document generated as the command generates it, services included, in one plan and one
     * transaction; the options the mode has no use for are named in the run's warnings, as the command
     * prints them.
     *
     * @param array<mixed>|null $openApi the document itself; null: read `$filePath`
     */
    private function generateAsTheCommand(
        string $filePath,
        ?array $openApi,
        string $outputDirectory,
        string $namespace,
        ?string $runtimeServicesDirectory,
        ?string $runtimeServicesNamespace,
        bool $withPsr7,
    ): int {
        // An empty directory is the working directory under the namespace `Generated`, never what was meant.
        if ($runtimeServicesDirectory !== null && trim($runtimeServicesDirectory) === '') {
            throw new RuntimeException("runtimeServicesDirectory cannot be empty. Example: runtimeServicesDirectory: 'src/Generated/Runtime'");
        }
        $placement = $runtimeServicesDirectory === null
            ? ['directory' => null, 'namespace' => null]
            : self::runtimeServicesPlacement(
                directory: $runtimeServicesDirectory,
                namespace: $runtimeServicesNamespace,
                namespaceSource: 'runtimeServicesNamespace',
            );
        $runtime = $this->attributeMode === self::ATTRIBUTE_MODE_RUNTIME;
        $count = DtoGenerator::generateDocumentWithServices(
            config: $this->generationConfig(),
            capabilities: $this->capabilities,
            document: [
                'file' => $filePath,
                'directory' => $outputDirectory,
                'namespace' => DtoGenerator::assertNamespaceName(namespace: trim(trim($namespace), '\\'), source: 'namespace'),
            ],
            openApi: $openApi,
            dtoGeneratorDirectory: $placement['directory'],
            dtoGeneratorNamespace: $placement['namespace'],
            withPsr7: $withPsr7,
            traitsPlacement: $runtime ? null : $this->traitsPlacement,
            started: function (DtoGenerator $generator): void {
                $this->generator = $generator;
            },
            publisher: $this->publisher,
        );

        $run = $this->generator->run();
        if (!$runtime) {
            $run->warnOnce(sprintf(
                'runtimeServicesDirectory, runtimeServicesNamespace and withPsr7 are ignored with mode %s: those DTOs use no runtime services.',
                $this->attributeMode,
            ));
        } elseif ($runtimeServicesDirectory === null) {
            $run->warnOnce('runtimeServicesNamespace and withPsr7 are ignored without runtimeServicesDirectory: the runtime services are used from vendor/.');
        }

        return $count;
    }

    private function setAttributeMode(string $mode): void
    {
        if (!in_array($mode, self::ATTRIBUTE_MODES, true)) {
            throw new RuntimeException(sprintf(
                'Unknown generation mode: %s (expected one of: %s).',
                $mode,
                implode(', ', array_map(static fn(string $known): string => '"' . $known . '"', self::ATTRIBUTE_MODES)),
            ));
        }

        $this->attributeMode = $mode;
    }

    /**
     * What a run started now is asked to do: the command's settings as they stand — copied when a
     * `generateFrom*()` call starts, so a setting changed after construction is the one a run uses.
     */
    private function generationConfig(?string $mode = null): GenerationConfig
    {
        return new GenerationConfig(
            mode: $mode ?? $this->attributeMode,
            emitterProfile: $this->emitterProfile,
            refOutputDirectoryMap: $this->refOutputDirectoryMap,
            refNamespaceMap: $this->refNamespaceMap,
            symfonyPathParams: $this->symfonyPathParams,
            wireValidation: $this->wireValidation,
            laravelFormRequest: $this->laravelFormRequest,
            traitsPlacement: $this->traitsPlacement,
            extraOutputRoots: [],
            generatedDtoInterfaceImportFqcn: $this->generatedDtoInterfaceImportFqcn,
            unsetValueImportFqcn: $this->unsetValueImportFqcn,
            classExists: $this->classExists,
            messageTemplates: $this->messageTemplates,
            generatorVersion: $this->generatorVersion ? $this->installedGeneratorVersion : null,
            allowBacktrackingPatterns: $this->allowBacktrackingPatterns,
        );
    }

    /**
     * The instance `--messages-class` names: an autoloadable class implementing the templates interface,
     * built without arguments.
     */
    private static function messageTemplatesOf(string $class): ValidationMessageTemplatesInterface
    {
        $class = ltrim(trim($class), '\\');
        if ($class === '' || !class_exists($class)) {
            throw new RuntimeException(sprintf('Option --messages-class: class "%s" cannot be autoloaded.', $class));
        }
        if (!is_subclass_of($class, ValidationMessageTemplatesInterface::class)) {
            throw new RuntimeException(sprintf('Option --messages-class: %s does not implement %s.', $class, ValidationMessageTemplatesInterface::class));
        }

        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new RuntimeException(sprintf('Option --messages-class: %s cannot be instantiated (abstract, or its constructor is not public).', $class));
        }
        if (($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            throw new RuntimeException(sprintf('Option --messages-class: %s must be constructible without arguments.', $class));
        }

        try {
            return new $class();
        } catch (Throwable $exception) {
            // The option's own error, not a stack trace: whatever the constructor threw is its cause.
            throw new RuntimeException(
                message: sprintf('Option --messages-class: building %s failed: %s', $class, $exception->getMessage()),
                previous: $exception,
            );
        }
    }

    /**
     * Configures explicit per-external-ref placement: an output directory and a namespace for each
     * mapped ref file or directory. Keys are canonicalised (realpath) so they match the resolved ref
     * target regardless of how the `$ref` is written. When a ref file is not mapped, the default
     * placement is used.
     *
     * A `--ref` entry is either the three-part `<refFile>=<directory>=<namespace>`, which is the whole
     * mapping, or the two-part `<refFile>=<directory>`, whose namespace comes from the
     * `<refFile>=<namespace>` entry of `--ref-namespace` with the same key. The two-part form split one
     * mapping across two options matched by key, so which namespace belonged to which directory was a
     * question the reader had to answer by lining up paths; the three-part one cannot be misread that way.
     *
     * @param array<int, string> $refDirectoryPairs `<refFile>=<directory>=<namespace>` or `<refFile>=<directory>` entries
     * @param array<int, string> $refNamespacePairs `<refFile>=<namespace>` entries for the two-part form
     */
    public function setExternalRefMappings(array $refDirectoryPairs, array $refNamespacePairs): void
    {
        [$this->refOutputDirectoryMap, $this->refNamespaceMap] = $this->generator->refMappings($refDirectoryPairs, $refNamespacePairs);
    }

    /** Copies the runtime services into `$dtoGeneratorDirectory` (default `<output>/Common`), as `--runtime-services-directory` does. */
    public function copyCommonServices(
        string $outputDirectory,
        string $namespace,
        ?string $dtoGeneratorDirectory = null,
        ?string $dtoGeneratorNamespace = null,
        bool $withPsr7 = false,
    ): void {
        if ($dtoGeneratorDirectory !== null && trim($dtoGeneratorDirectory) === '') {
            throw new RuntimeException("dtoGeneratorDirectory cannot be empty. Example: dtoGeneratorDirectory: 'src/Generated/Runtime'");
        }
        $this->generator->copyCommonServices(
            outputDirectory: $outputDirectory,
            namespace: $namespace,
            dtoGeneratorDirectory: $dtoGeneratorDirectory,
            dtoGeneratorNamespace: $dtoGeneratorNamespace,
            withPsr7: $withPsr7,
        );
    }

    /**
     * The run's registry, copied onto this command's public properties of the same names — they were the
     * registry itself before `GenerationRun`, and stay readable after a run as they were.
     */
    private function mirrorRunOutput(): void
    {
        $run = $this->generator->run();
        $this->dtoSchemas = $run->dtoSchemas();
        $this->enumSchemas = $run->enumSchemas();
        $this->rawSchemasByClass = $run->rawSchemasByClass();
        $this->parentClasses = $run->parentClasses();
        $this->unionInterfacesByClass = $run->unionInterfacesByClass();
        $this->discriminatorSchemas = $run->discriminatorSchemas();
        $this->schemaSourceFiles = $run->schemaSourceFiles();
        $this->schemaNamespaces = $run->schemaNamespaces();
        $this->schemaOutputDirectories = $run->schemaOutputDirectories();
        $this->enumSourceFiles = $run->enumSourceFiles();
        $this->enumNamespaces = $run->enumNamespaces();
        $this->enumOutputDirectories = $run->enumOutputDirectories();
        $this->externalDocSchemas = $this->generator->externalDocSchemas();
        $this->endpointByClass = $run->endpointByClass();
        $this->parameterSummaryByClass = $run->parameterSummaryByClass();
        $this->deprecatedByClass = $run->deprecatedByClass();
        $this->relatedByClass = $run->relatedByClass();
        $this->rootSpecFile = $run->rootSpecFile();
        $this->baseOutputDirectory = $run->baseOutputDirectory();
        $this->baseNamespace = $run->baseNamespace();
        $this->twig = $this->generator->twig();
    }

    /**
     * @return array<int, string>
     */
    public function getGenerationWarnings(): array
    {
        return $this->generator->run()->warnings();
    }
}
