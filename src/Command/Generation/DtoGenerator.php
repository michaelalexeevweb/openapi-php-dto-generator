<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use Closure;
use FilesystemIterator;
use LogicException;
use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\EmittedTextSafety;
use OpenapiPhpDtoGenerator\Command\Emit\InlineBranchFolds;
use OpenapiPhpDtoGenerator\Command\Emit\InterpreterConstraintFilter;
use OpenapiPhpDtoGenerator\Command\Emit\LaravelPropertyRules;
use OpenapiPhpDtoGenerator\Command\Emit\LaravelValidationRules;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GeneratedClassFilter;
use OpenapiPhpDtoGenerator\Command\GeneratedClassReferences;
use OpenapiPhpDtoGenerator\Command\GeneratedFilePublisher;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\MemoryExhaustionReport;
use OpenapiPhpDtoGenerator\Command\Mode\LaravelDataEmitter;
use OpenapiPhpDtoGenerator\Command\Mode\LaravelEmitter;
use OpenapiPhpDtoGenerator\Command\Mode\ModeEmitter;
use OpenapiPhpDtoGenerator\Command\Mode\RuntimeEmitter;
use OpenapiPhpDtoGenerator\Command\Mode\SymfonyEmitter;
use OpenapiPhpDtoGenerator\Command\Mode\SymfonyRawBranches;
use OpenapiPhpDtoGenerator\Command\Mode\SymfonySchemaDecisions;
use OpenapiPhpDtoGenerator\Command\Mode\Yii3Emitter;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\EnumRegistry;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\PropertyDetails;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaNames;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistry;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\TypeSoundness;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Command\Schema\WireSchema;
use OpenapiPhpDtoGenerator\Command\SchemaResourceResolver;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;
use OpenapiPhpDtoGenerator\Command\Target\Version;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Twig\Environment;

/**
 * The generation pipeline: one generator, one run. `GenerateDtoCommand` reads its options and settings,
 * makes a generator with them for every `generateFrom*()` call — and for every document of a CLI run
 * (`generateDocuments()`) — and copies the run's registry back onto its public properties afterwards.
 *
 * The generator builds the run's services (`beginRun()`, bottom up, the mode's emitter last), reads the
 * document into the registry, completes the registry (`finalizeGeneration()`), renders every class into
 * memory and only then publishes. The run-level checks — the warnings about the document as a whole,
 * the `required`-names check (`RunChecks`) — and the request-body attribution (`RequestBodyAttribution`)
 * are per-run services of their own: they read several services and belong to no one mode; the generator
 * calls each at its point of the run.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 *
 * @internal
 */
final class DtoGenerator
{
    /** A PHP namespace name: identifier segments joined by single backslashes. */
    private const string NAMESPACE_NAME_PATTERN = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/D';

    /**
     * Runtime services an earlier version vendored into `--runtime-services-directory` and this one no
     * longer copies: removed from that directory, where they would otherwise stay behind and keep
     * referencing classes that are gone.
     *
     * @var list<string>
     */
    private const array RETIRED_SERVICE_FILES = ['EmptyJsonObjectFields.php', 'JsonShapeAwareValidatorInterface.php'];

    /** The longest file name the common file systems take (ext4, APFS, NTFS). */
    private const int MAX_FILE_NAME_BYTES = 255;

    /** The bytes rendered so far, see `queueGeneratedClass()`. */
    private int $renderedBytes = 0;

    /** Reads a schema node of the normalized document (`.local` 3.0 plan: one classifier for every spelling question). */
    private readonly SchemaClassifier $schemaClassifier;

    /**
     * The state of the run: a new one when the run proper starts, see `initializeGeneration()`. The
     * command copies its registry onto its public properties when the run ends.
     */
    private GenerationRun $run;

    private PhpEmission $emission;

    private DocumentLoader $documents;

    private OperationSchemas $operations;

    private SchemaPlacement $placement;

    /** The run's mode: what it writes, and what it decides inside the schema model. */
    private ModeEmitter $modeEmitter;

    private EnumRegistry $enums;

    private SchemaShapes $shapes;

    private SchemaRegistry $registry;

    private InheritanceModel $inheritance;

    private UnionModel $unions;

    private NestedContainerValidation $nested;

    private ConstraintExtractor $constraints;

    private PropertyDetails $details;

    private TypeResolver $types;

    /** Widens a property type that holds less than its wire schema admits — see `TypeSoundness`. */
    private TypeSoundness $soundness;

    /** The Laravel validator rules laravel and laravel-data share: what the property rules leave to the interpreter. */
    private LaravelValidationRules $laravelRules;

    /** The rules a Laravel property and its nested paths get. */
    private LaravelPropertyRules $propertyRules;

    private DtoParts $parts;

    private SchemaInterpreterRenderer $interpreter;

    /** The run-level checks: the warnings about the document, the `required`-names check. */
    private RunChecks $checks;

    /** Which class each request body arrives as. */
    private RequestBodyAttribution $requestBodies;

    /**
     * What the run plans to write, as rendered so far: path => file. {@see plan()} makes the run's
     * {@see GenerationPlan} of it.
     *
     * @var array<string, PlannedFile>
     */
    private array $plannedFiles = [];

    /**
     * The directories the run replaces whole: the output directory, the default services directory.
     *
     * @var list<string>
     */
    private array $ownedOutputDirectories = [];

    /**
     * Copies an earlier run wrote and this one no longer does, each with the proof it is this package's:
     * removed in the same transaction as the writes.
     *
     * @var array<string, PlannedDeletion>
     */
    private array $plannedDeletions = [];

    /**
     * @param Capabilities $capabilities what the target turned on; read where the output is checked rather than written
     * @param bool $deferOutputPublication keep the run's plan instead of publishing it ({@see plan()}): a CLI run merges every
     *                                     document's plan and publishes them at once, a plan-only test reads it
     * @param bool $renderInReverseOrder render the analysed classes last to first — only a test sets it, to prove the
     *                                   output does not depend on the order classes are rendered in (`finalizeGeneration()`)
     * @param GeneratedFilePublisher|null $publisher the executor of the run's plan; null: a default one. A test passes
     *                                               one whose filesystem step fails, to reach the rollback
     */
    public function __construct(
        private readonly GenerationConfig $config,
        private readonly Capabilities $capabilities,
        private readonly bool $deferOutputPublication = false,
        private readonly bool $renderInReverseOrder = false,
        private readonly ?GeneratedFilePublisher $publisher = null,
    ) {
        // `nullable: true` is read in every version here, as the generator has always read it; the
        // resolver reads a component as the generator registered it.
        $this->schemaClassifier = new SchemaClassifier(openApi30: true, resolver: $this->classifiedComponent(...));
        $this->beginRun();
    }

    /** The state of the run, or of the empty one a generator starts with. */
    public function run(): GenerationRun
    {
        return $this->run;
    }

    /**
     * The schemas of every other document the run read, see {@see DocumentLoader::externalDocSchemas()}.
     *
     * @return array<string, array<string, mixed>>
     */
    public function externalDocSchemas(): array
    {
        return $this->documents->externalDocSchemas();
    }

    /** The Twig environment, if a template was rendered this run. */
    public function twig(): ?Environment
    {
        return $this->emission->builtTwig();
    }

    /** Whether a path is a mask (`*`, `?`, `[…]`) rather than one file. */
    public function isMask(string $path): bool
    {
        return $this->documents->isRefMask($path);
    }

    /**
     * The classifier's resolver: the component a local `$ref` names, as the generator registered it.
     *
     * @return array{0: array<array-key, mixed>, 1: null}|null
     */
    private function classifiedComponent(string $ref): ?array
    {
        $definition = $this->registry->localComponentDefinition($ref);

        return $definition === null ? null : [$definition, null];
    }

    /**
     * Whether the PHP running the generator parses the syntax the target writes — false on 8.3 for an
     * `--php=8.4` target. The output is the same either way; only the publisher's parse check is skipped.
     */
    private static function parsesTheOutput(Capabilities $capabilities): bool
    {
        return $capabilities->parsesOn(new Version(major: PHP_MAJOR_VERSION, minor: PHP_MINOR_VERSION));
    }

    /**
     * The documents a run generates, each with its own output directory and namespace. A plain
     * `--file` is one document. A `--file` mask is every file it matches, and `{n}` in `--directory`
     * and `--namespace` is what its n-th wildcard segment matched, in class-name case — the file name's
     * without its extension — the same word in both, so PSR-4 finds the class.
     *
     * @return list<array{file: string, directory: string, namespace: string}>
     */
    public function resolveDocuments(string $file, string $directory, string $namespace): array
    {
        $maskSegments = explode('/', str_replace('\\', '/', $file));
        $wildcards = array_keys(array_filter(
            array: $maskSegments,
            callback: fn(string $segment): bool => $this->documents->isRefMask($segment),
        ));
        foreach (['--directory' => $directory, '--namespace' => $namespace] as $option => $value) {
            preg_match_all('/\{(\d+)\}/', $value, $placeholders);
            foreach ($placeholders[1] as $number) {
                if ((int)$number < 1 || (int)$number > count($wildcards)) {
                    throw new RuntimeException(message: sprintf(
                        '%s "%s" uses {%s}, but --file "%s" has %d wildcard segment(s) to fill it from.',
                        $option,
                        $value,
                        $number,
                        $file,
                        count($wildcards),
                    ));
                }
            }
        }

        if ($wildcards === []) {
            if (!is_file($file)) {
                throw new RuntimeException(sprintf('File not found: %s', $file));
            }

            return [[
                'file' => $file,
                'directory' => $directory,
                'namespace' => $namespace !== ''
                    ? self::assertNamespaceName(namespace: self::normalizeExplicitNamespace($namespace), source: '--namespace')
                    : self::directoryToNamespace($directory),
            ]];
        }

        $matches = in_array('**', $maskSegments, true) ? $this->filesBelow($maskSegments) : glob($file);
        $matches = array_values(array_filter(is_array($matches) ? $matches : [], 'is_file'));
        sort($matches);

        $documents = [];
        foreach ($matches as $match) {
            $captures = $this->documents->matchMaskSegments(
                mask: $maskSegments,
                path: explode('/', str_replace('\\', '/', $match)),
                wholePath: true,
            );
            if ($captures === null) {
                continue;
            }
            // The file name stands for itself without its extension: `specs/*.yml` gives `Billing`.
            if ($this->documents->isRefMask($maskSegments[count($maskSegments) - 1]) && $captures !== []) {
                $last = array_key_last($captures);
                $fileName = array_pop($captures[$last]);
                $captures[$last][] = pathinfo((string)$fileName, PATHINFO_FILENAME);
            }
            $documentDirectory = $this->documents->fillRefPlaceholders(value: $directory, captures: $captures, separator: '/');
            $documents[] = [
                'file' => $match,
                'directory' => $documentDirectory,
                'namespace' => $namespace !== ''
                    ? self::assertNamespaceName(
                        namespace: self::normalizeExplicitNamespace($this->documents->fillRefPlaceholders(value: $namespace, captures: $captures, separator: '\\')),
                        source: '--namespace',
                    )
                    : self::directoryToNamespace($documentDirectory),
            ];
        }
        if ($documents === []) {
            throw new RuntimeException(sprintf('--file "%s" matches no file.', $file));
        }

        return $documents;
    }

    /**
     * Every file below the literal directory a `**` mask starts from, spelled the way the mask is, so
     * its segments line up with the mask's. glob() has no `**`.
     *
     * @param list<string> $maskSegments
     * @return list<string>
     */
    private function filesBelow(array $maskSegments): array
    {
        $literal = [];
        foreach ($maskSegments as $segment) {
            if ($this->documents->isRefMask($segment)) {
                break;
            }
            $literal[] = $segment;
        }
        $base = $literal === [] ? '.' : implode('/', $literal);
        if (!is_dir($base)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', (string)$file);
            $files[] = $literal === [] ? substr($path, 2) : $path;
        }

        return $files;
    }

    /**
     * Every document of a CLI run, each on a generator of its own — the generation state (the schema
     * registry, the render caches, the warnings) belongs to one run, and nothing of one document may
     * reach the next, so a mask run gives exactly what one run per document would. Each document's plan
     * is filtered (`--only`, `--exclude`) and merged into one, which is checked and published at once.
     * `$config` carries what every document shares; the services' imports, the output roots and the
     * traits placement are set per document.
     *
     * @param list<array{file: string, directory: string, namespace: string}> $documents
     * @param array{directory: string, namespace: string}|null $traitsPlacement
     * @param bool $planOnly compute and check the plan, write nothing — for tests; there is no option for it
     * @param GeneratedFilePublisher|null $publisher the executor of the merged plan; null: a default one
     * @return array{count: int, warnings: list<string>, plan: GenerationPlan}
     */
    public static function generateDocuments(
        GenerationConfig $config,
        Capabilities $capabilities,
        array $documents,
        bool $namesDocumentInErrors,
        GeneratedClassFilter $filter,
        ?string $dtoGeneratorDirectory,
        ?string $dtoGeneratorNamespace,
        bool $withPsr7,
        ?array $traitsPlacement,
        bool $planOnly = false,
        ?GeneratedFilePublisher $publisher = null,
    ): array {
        $plan = new GenerationPlan(inputDocuments: array_column($documents, 'file'), files: [], ownedDirectories: []);
        $count = 0;
        try {
            foreach ($documents as $document) {
                MemoryExhaustionReport::watch($document['file']);
                try {
                    $generated = self::generateDocument(
                        config: $config,
                        capabilities: $capabilities,
                        document: $document,
                        filter: $filter,
                        dtoGeneratorDirectory: $dtoGeneratorDirectory,
                        dtoGeneratorNamespace: $dtoGeneratorNamespace,
                        withPsr7: $withPsr7,
                        traitsPlacement: $traitsPlacement,
                    );
                } catch (RuntimeException $exception) {
                    if (!$namesDocumentInErrors) {
                        throw $exception;
                    }
                    throw new RuntimeException(
                        message: sprintf('%s: %s', $document['file'], $exception->getMessage()),
                        previous: $exception,
                    );
                }
                $plan = $plan->merge(next: $generated['plan'], nextDocument: $document['file']);
                $count += $generated['count'];
            }
            MemoryExhaustionReport::stopWatching();
            $filter->assertEveryMaskMatched();

            $publisher ??= new GeneratedFilePublisher();
            if ($planOnly) {
                $publisher->checkPlan(plan: $plan, checksParse: self::parsesTheOutput($capabilities));
            } else {
                $publisher->publishPlan(plan: $plan, checksParse: self::parsesTheOutput($capabilities));
            }
        } finally {
            MemoryExhaustionReport::stopWatching();
        }

        return ['count' => $count, 'warnings' => $plan->warnings, 'plan' => $plan];
    }

    /**
     * The PHP API's one-call run — `generateFromFile()` / `generateFromArray()` given the runtime services'
     * placement: the document planned exactly as one document of a CLI run is ({@see generateDocument()}), the
     * DTOs, the traits and the service copies in ONE plan, checked once and published in one transaction.
     * Unlike {@see generateDocuments()} nothing watches the memory: a library caller owns its process.
     *
     * @param array{file: string, directory: string, namespace: string} $document `file` is '' with `$openApi`
     * @param array<mixed>|null $openApi the document itself, for `generateFromArray()`; null: read `file`
     * @param array{directory: string, namespace: string}|null $traitsPlacement
     * @param Closure(self): void $started told the run's generator before it starts, so the caller can read
     *                                     the run — its registry, its warnings — even when it fails
     * @return int how many classes the run generated
     */
    public static function generateDocumentWithServices(
        GenerationConfig $config,
        Capabilities $capabilities,
        array $document,
        ?array $openApi,
        ?string $dtoGeneratorDirectory,
        ?string $dtoGeneratorNamespace,
        bool $withPsr7,
        ?array $traitsPlacement,
        Closure $started,
        ?GeneratedFilePublisher $publisher,
    ): int {
        $generated = self::generateDocument(
            config: $config,
            capabilities: $capabilities,
            document: $document,
            filter: new GeneratedClassFilter(only: [], exclude: []),
            dtoGeneratorDirectory: $dtoGeneratorDirectory,
            dtoGeneratorNamespace: $dtoGeneratorNamespace,
            withPsr7: $withPsr7,
            traitsPlacement: $traitsPlacement,
            openApi: $openApi,
            started: $started,
        );
        // Built as `generateDocuments()` builds it for one document, so the check reads the same plan.
        $plan = (new GenerationPlan(inputDocuments: $openApi === null ? [$document['file']] : [], files: [], ownedDirectories: []))
            ->merge(next: $generated['plan'], nextDocument: $document['file']);
        ($publisher ?? new GeneratedFilePublisher())->publishPlan(plan: $plan, checksParse: self::parsesTheOutput($capabilities));

        return $generated['count'];
    }

    /**
     * One document of `generateDocuments()` (and of `generateDocumentWithServices()`), on a fresh generator.
     *
     * @param array{file: string, directory: string, namespace: string} $document
     * @param array{directory: string, namespace: string}|null $traitsPlacement
     * @param array<mixed>|null $openApi the document handed over as an array; null: read `$document['file']`
     * @param (Closure(self): void)|null $started told the generator before the run starts
     * @return array{plan: GenerationPlan, count: int} the document's plan as `--only` / `--exclude` leave it,
     *         and how many classes that leaves
     */
    private static function generateDocument(
        GenerationConfig $config,
        Capabilities $capabilities,
        array $document,
        GeneratedClassFilter $filter,
        ?string $dtoGeneratorDirectory,
        ?string $dtoGeneratorNamespace,
        bool $withPsr7,
        ?array $traitsPlacement,
        ?array $openApi = null,
        ?Closure $started = null,
    ): array {
        $outputDirectory = SchemaPlacement::resolveOutputDirectory($document['directory']);
        $runtime = $config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME;

        $servicesNamespace = null;
        $contractNamespace = 'OpenapiPhpDtoGenerator\Contract';
        $extraOutputRoots = [];
        if ($dtoGeneratorDirectory !== null) {
            $servicesNamespace = self::resolveDtoGeneratorTargetNamespace(
                namespace: $document['namespace'],
                dtoGeneratorDirectory: $dtoGeneratorDirectory,
                dtoGeneratorNamespace: $dtoGeneratorNamespace,
            );
            $contractNamespace = $servicesNamespace;
            // Only runtime mode copies the services; in any other mode the option is ignored, and a
            // directory nothing is written to grants nothing.
            $extraOutputRoots = $runtime
                ? [self::dtoGeneratorDirectoryPath(outputDirectory: $outputDirectory, dtoGeneratorDirectory: $dtoGeneratorDirectory)]
                : [];
        }

        $generator = new self(
            config: new GenerationConfig(
                mode: $config->mode,
                emitterProfile: $config->emitterProfile,
                refOutputDirectoryMap: $config->refOutputDirectoryMap,
                refNamespaceMap: $config->refNamespaceMap,
                symfonyPathParams: $config->symfonyPathParams,
                wireValidation: $config->wireValidation,
                laravelFormRequest: $config->laravelFormRequest,
                traitsPlacement: $traitsPlacement,
                extraOutputRoots: $extraOutputRoots,
                generatedDtoInterfaceImportFqcn: $contractNamespace . '\GeneratedDtoInterface',
                unsetValueImportFqcn: $contractNamespace . '\UnsetValue',
                classExists: $config->classExists,
                messageTemplates: $config->messageTemplates,
                generatorVersion: $config->generatorVersion,
                allowBacktrackingPatterns: $config->allowBacktrackingPatterns,
            ),
            capabilities: $capabilities,
            deferOutputPublication: true,
        );
        if ($started !== null) {
            $started($generator);
        }

        $count = $openApi === null
            ? $generator->generateFromFile(
                filePath: $document['file'],
                outputDirectory: $outputDirectory,
                namespace: $document['namespace'],
            )
            : $generator->generateFromArray(
                openApi: $openApi,
                outputDirectory: $outputDirectory,
                namespace: $document['namespace'],
            );
        if ($dtoGeneratorDirectory !== null && $runtime) {
            $generator->copyCommonServices(
                outputDirectory: $outputDirectory,
                namespace: $document['namespace'],
                dtoGeneratorDirectory: $dtoGeneratorDirectory,
                dtoGeneratorNamespace: $servicesNamespace,
                withPsr7: $withPsr7,
            );
        }
        $plan = $generator->plan();
        $filtered = $filter->filter($plan);

        return [
            'plan' => $filtered,
            'count' => $count - (count($plan->files) - count($filtered->files)),
        ];
    }

    /**
     * Generates the document in a file: the run of this generator. The document is prepared before
     * `initializeGeneration()` starts the run proper and drops what preparing it left behind; it starts
     * from the empty run of a new generator.
     */
    public function generateFromFile(string $filePath, string $outputDirectory, string $namespace): int
    {
        if (!is_file($filePath)) {
            throw new RuntimeException(sprintf('File not found: %s', $filePath));
        }

        $data = $this->documents->parseSpecFile($filePath);
        if (!is_array($data) || (array_is_list($data) && $data !== [])) {
            // A LIST root is caught here and nowhere else: every OpenAPI document is a mapping, so a
            // file that parsed into a sequence is not one — and it used to reach the end reporting
            // `Generated 0 DTO class(es)`, which is a success message for a file nobody could read.
            throw new RuntimeException('OpenAPI root must be an object/array.');
        }

        $realFilePath = realpath($filePath);
        if ($realFilePath === false) {
            throw new RuntimeException(sprintf('Cannot resolve real path for file: %s', $filePath));
        }
        // Before the `$defs` fold: it rewrites pointers by their text, and an anchor or an `$id`
        // reference has to be resolved against the document as written.
        $data = (new SchemaResourceResolver())->resolve(document: $data, documentBase: $this->documents->fileUri($realFilePath));
        $rootOpenApiVersion = is_string($data['openapi'] ?? null) ? $data['openapi'] : null;
        $this->run->useRootOpenApiVersion(version: $rootOpenApiVersion);
        $warningsBeforePreparation = count($this->run->warnings());
        $data = $this->documents->preparedDocument(document: $data, sourceFile: $realFilePath);
        $data = $this->withYii3NestedPayloadTwins($data);
        // What preparing the document found is the run's to report, and `initializeGeneration()` starts
        // the run afresh: carried over, or the CLI — which generates from a file — never printed the
        // warnings a document handed over as an array got.
        $preparationWarnings = array_slice($this->run->warnings(), $warningsBeforePreparation);
        $specWarnings = $this->documents->specWarnings();
        $rootedFileParts = $this->documents->rootedFileParts();

        $this->initializeGeneration(
            outputDirectory: $outputDirectory,
            namespace: $namespace,
            rootSpecFile: $realFilePath,
        );
        foreach ($preparationWarnings as $warning) {
            $this->run->warnOnce($warning);
        }
        $this->documents->keepSpecWarnings($specWarnings);
        $this->documents->keepRootedFileParts($rootedFileParts);
        // The run proper reads the documents a `$ref` leads to with the root's version too.
        $this->run->useRootOpenApiVersion(version: $rootOpenApiVersion);
        // After initializeGeneration: it resets the per-run document state this reads into.
        $this->readDocumentLevelFields($data);
        $this->run->recordPreparedDocument(file: $realFilePath, document: $data);
        $this->run->recordPreparedDocument(file: $this->run->rootSpecFile() ?? $realFilePath, document: $data);
        $data = $this->documents->rewriteSchemaPointers(document: $data, sourceFile: $this->run->rootSpecFile(), isRootDocument: true);
        $this->registerDocumentSchemas(openApi: $data, sourceFile: $realFilePath, includeInlineSchemas: true);
        $this->registry->scanExternalSchemaRefs(node: $data, currentSourceFile: $realFilePath);
        $count = $this->finalizeGeneration();
        $this->publishPlanned();

        return $count;
    }

    /**
     * Generates a document handed over as an array: the run of this generator.
     *
     * @param array<mixed> $openApi
     */
    public function generateFromArray(array $openApi, string $outputDirectory, string $namespace): int
    {
        /** @var array<mixed> $openApi */
        $openApi = DocumentValues::fromObjects($openApi);
        $this->initializeGeneration(outputDirectory: $outputDirectory, namespace: $namespace, rootSpecFile: null);
        $this->readDocumentLevelFields($openApi);
        $openApi = (new SchemaResourceResolver())->resolve(document: $openApi, documentBase: SchemaResourceResolver::ARRAY_DOCUMENT_BASE);
        $this->run->useRootOpenApiVersion(version: is_string($openApi['openapi'] ?? null) ? $openApi['openapi'] : null);
        $openApi = $this->withYii3NestedPayloadTwins($this->documents->preparedDocument($openApi));
        $this->run->recordPreparedDocument(file: '', document: $openApi);
        $openApi = $this->documents->rewriteSchemaPointers(document: $openApi, sourceFile: null, isRootDocument: true);
        $schemas = $this->documents->extractSchemas($openApi);
        foreach ($this->operations->extractInlineResponseSchemas($openApi) as $name => $schema) {
            $schemas[$name] = $schema;
        }
        foreach ($this->operations->extractInlineRequestSchemas($openApi) as $name => $schema) {
            $schemas[$name] = $schema;
        }
        foreach ($this->operations->extractParameterSchemas($openApi) as $name => $schema) {
            $schemas[$name] = $schema;
        }

        foreach ($schemas as $schemaName => $schemaDefinition) {
            // A component name of digits — `0`, `2024` — is legal by the specification's own key
            // pattern, and every parser hands such a key back as an INT. It reached
            // `schemaClassName(string $schemaName)` unconverted and killed the run with an uncaught
            // TypeError and a stack trace, on a document that was never wrong.
            $schemaName = (string)$schemaName;
            if (!is_array($schemaDefinition)) {
                continue;
            }

            $className = SchemaNames::schemaClassName($schemaName);
            $this->registry->registerSchema(
                className: $className,
                schemaDefinition: $schemaDefinition,
                sourceFile: null,
                componentName: $schemaName,
            );
        }
        $count = $this->finalizeGeneration();
        $this->publishPlanned();

        return $count;
    }

    /**
     * The `--ref` placement as `GenerateDtoCommand::setExternalRefMappings()` describes it: the output
     * directory and the namespace of each mapped ref file or directory, keyed by the canonical path.
     *
     * @param array<int, string> $refDirectoryPairs `<refFile>=<directory>=<namespace>` or `<refFile>=<directory>` entries
     * @param array<int, string> $refNamespacePairs `<refFile>=<namespace>` entries for the two-part form
     * @return array{0: array<string, string>, 1: array<string, string>} the directory map and the namespace map
     */
    public function refMappings(array $refDirectoryPairs, array $refNamespacePairs): array
    {
        $twoPart = [];
        $threePart = [];
        foreach ($refDirectoryPairs as $entry) {
            if (substr_count($entry, '=') >= 2) {
                $threePart[] = $entry;
            } else {
                $twoPart[] = $entry;
            }
        }

        $directoryMap = $this->parseRefPairs($twoPart, '--ref');
        $refNamespaces = $this->parseRefPairs($refNamespacePairs, '--ref-namespace');
        $namespaceMap = $refNamespaces;

        foreach ($threePart as $entry) {
            [$file, $directory, $namespace] = $this->parseRefTriple($entry);
            if (array_key_exists($file, $directoryMap)) {
                throw new RuntimeException(sprintf('--ref maps "%s" more than once.', $file));
            }
            if (array_key_exists($file, $refNamespaces)) {
                throw new RuntimeException(message: sprintf(
                    '--ref "%s" already names its namespace; drop the --ref-namespace for "%s", or use the two-part --ref.',
                    $entry,
                    $file,
                ));
            }
            $directoryMap[$file] = $directory;
            $namespaceMap[$file] = $namespace;
        }

        foreach (array_keys($directoryMap) as $file) {
            if (!array_key_exists($file, $namespaceMap)) {
                throw new RuntimeException(sprintf('--ref for "%s" requires a matching --ref-namespace.', $file));
            }
        }
        foreach (array_keys($namespaceMap) as $file) {
            if (!array_key_exists($file, $directoryMap)) {
                throw new RuntimeException(sprintf('--ref-namespace for "%s" requires a matching --ref.', $file));
            }
        }

        foreach ([$directoryMap, $namespaceMap] as $map) {
            foreach ($map as $key => $value) {
                $this->assertRefPlaceholdersResolvable(key: $key, value: $value);
            }
        }
        foreach ($namespaceMap as $file => $namespace) {
            // A `{n}` is filled from a path segment later, and a path segment is normalized into a
            // namespace segment, so any one stands in for it here.
            self::assertNamespaceName(
                namespace: trim((string)preg_replace('/\{\d+\}/', 'Segment', $namespace), '\\'),
                source: array_key_exists($file, $refNamespaces) ? '--ref-namespace' : '--ref',
            );
        }

        return [$directoryMap, $namespaceMap];
    }

    /**
     * A `{n}` has to name a wildcard segment of its own key: on a key without one there is nothing to
     * fill it from, and past the last one it would quietly become an empty segment.
     */
    private function assertRefPlaceholdersResolvable(string $key, string $value): void
    {
        if (preg_match_all('/\{(\d+)\}/', $value, $placeholders) === 0) {
            return;
        }

        $wildcards = count(array_filter(
            array: explode(DIRECTORY_SEPARATOR, $key),
            callback: fn(string $segment): bool => $this->documents->isRefMask($segment),
        ));
        foreach ($placeholders[1] as $number) {
            if ((int)$number < 1 || (int)$number > $wildcards) {
                throw new RuntimeException(message: sprintf(
                    '--ref "%s" uses {%s}, but its key has %d wildcard segment(s) to fill it from.',
                    $key,
                    $number,
                    $wildcards,
                ));
            }
        }
    }

    /**
     * `<refFile>=<directory>=<namespace>`: exactly three non-empty parts. A path or namespace holding an
     * `=` of its own cannot be told apart from the separator, so a fourth part is refused, not guessed.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function parseRefTriple(string $entry): array
    {
        $parts = array_map('trim', explode('=', $entry));
        if (count($parts) !== 3 || in_array('', $parts, true)) {
            throw new RuntimeException(message: sprintf(
                'Invalid --ref value "%s" (expected "<refFile>=<directory>=<namespace>" or "<refFile>=<directory>").',
                $entry,
            ));
        }

        return [$this->documents->canonicalizeRefPath($parts[0]), $parts[1], trim($parts[2], '\\')];
    }

    /**
     * @param array<int, string> $pairs
     * @return array<string, string>
     */
    private function parseRefPairs(array $pairs, string $optionName): array
    {
        $map = [];
        foreach ($pairs as $pair) {
            $position = strpos($pair, '=');
            if ($position === false || $position === 0) {
                throw new RuntimeException(sprintf('Invalid %s value "%s" (expected "<refFile>=<value>").', $optionName, $pair));
            }

            $file = trim(substr($pair, 0, $position));
            $value = trim(substr($pair, $position + 1));
            if ($file === '' || $value === '') {
                throw new RuntimeException(sprintf('Invalid %s value "%s" (empty file or value).', $optionName, $pair));
            }

            $key = $this->documents->canonicalizeRefPath($file);
            // The same mapping repeated is harmless; a second, DIFFERENT one used to replace the first
            // without a word, so which directory a ref went to depended on the order of the options.
            if (array_key_exists($key, $map) && $map[$key] !== $value) {
                throw new RuntimeException(sprintf('%s maps "%s" more than once.', $optionName, $file));
            }
            $map[$key] = $value;
        }

        return $map;
    }

    public function copyCommonServices(
        string $outputDirectory,
        string $namespace,
        ?string $dtoGeneratorDirectory = null,
        ?string $dtoGeneratorNamespace = null,
        bool $withPsr7 = false,
    ): void {
        $dtoGeneratorDirectory ??= 'Common';
        $commonDir = self::dtoGeneratorDirectoryPath(outputDirectory: $outputDirectory, dtoGeneratorDirectory: $dtoGeneratorDirectory);

        $targetNamespace = self::resolveDtoGeneratorTargetNamespace(
            namespace: $namespace,
            dtoGeneratorDirectory: $dtoGeneratorDirectory,
            dtoGeneratorNamespace: $dtoGeneratorNamespace,
        );
        // The default `<output>/Common` is the generator's own and is regenerated whole. A directory
        // the user names is shared, not owned: it may hold the consumer's own classes, or be the
        // project itself (`--runtime-services-directory=.`), so each service file replaces only itself,
        // and only a copy this package wrote — the plan's check refuses anything else before a byte is written.
        $owned = $dtoGeneratorDirectory === 'Common';
        $copies = new RuntimeServiceCopies();
        $planned = [];
        foreach ($copies->render(targetNamespace: $targetNamespace, withPsr7: $withPsr7) as $fileName => $content) {
            $planned[] = new PlannedFile(
                path: $commonDir . '/' . $fileName,
                content: $content,
                kind: PlannedFileKind::ServiceCopy,
                fqcn: $targetNamespace . '\\' . basename($fileName, '.php'),
                owner: PlannedFile::PACKAGE_OWNER,
                replaces: $owned ? OwnershipProof::GeneratedNote : OwnershipProof::PackageCopy,
            );
        }
        $this->planFiles(files: $planned, ownedDirectories: $owned ? [$commonDir] : []);

        // …and a service file this version no longer copies goes only when it is provably this package's
        // copy for that namespace: left behind, it names classes that are gone. A file that only looks like
        // one — same namespace, same class — stays, and the run names it.
        $retired = self::RETIRED_SERVICE_FILES;
        if (!$withPsr7) {
            $retired[] = basename(RuntimeServiceCopies::PSR7_FILE);
        }
        foreach ($owned ? [] : $retired as $fileName) {
            $path = $commonDir . '/' . $fileName;
            if (array_key_exists($path, $this->plannedFiles) || !is_file($path)) {
                continue;
            }
            if ($copies->isPackageCopy(path: $path, targetNamespace: $targetNamespace)) {
                $this->plannedDeletions[$path] = new PlannedDeletion(
                    path: $path,
                    reason: 'a runtime service this version no longer copies',
                    proof: OwnershipProof::PackageCopy,
                    namespace: $targetNamespace,
                );
            } elseif ($this->isVendoredServiceCopy(path: $path, targetNamespace: $targetNamespace)) {
                $this->run->warn(sprintf(
                    '%s stays: this run copies no %s, and the file cannot be proven a copy this package wrote. '
                    . 'Delete it if an earlier version copied it and nothing of yours uses it.',
                    $path,
                    basename($fileName, '.php'),
                ));
            }
        }
        $this->publishPlanned();
    }

    /**
     * Wire validation files this generator wrote and this run does not: removed with the run's output where a
     * trait of the run goes, as code nothing calls if left behind.
     *
     * - `OpenApiWireValidator`, the class the wire validation of symfony and yii3 was up to 5.1;
     * - `OpenApiWireValidation`, the trait, in symfony and yii3 generated without `--wire-validation` (5.3): no
     *   DTO of such a run uses it.
     *
     * Only a copy of the generator's own, in the namespace of the directory, goes; anything else of that name
     * is the consumer's and stays. In `--traits-directory` nothing goes: the directory is shared, and the
     * DTOs of another run there may use the file — it stays, and the run names it.
     *
     * @param array<string, array<string, string>> $traitPlacements trait name => namespace => directory
     * @return array<string, string> path => the namespace the copy declares its class in
     */
    private function retiredWireValidatorCopies(array $traitPlacements): array
    {
        $names = [SchemaInterpreterRenderer::RETIRED_WIRE_VALIDATOR_CLASS];
        if (
            !$this->config->wireValidation
            && in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)
        ) {
            $names[] = SchemaInterpreterRenderer::WIRE_VALIDATOR_NAME;
        }
        $directories = [];
        foreach ($traitPlacements as $placements) {
            foreach ($placements as $namespace => $directory) {
                $directories[$directory] = $namespace;
            }
        }
        $traitsDirectory = $this->config->traitsPlacement['directory'] ?? null;
        if ($traitsDirectory !== null) {
            $directories[$traitsDirectory] = $this->config->traitsPlacement['namespace'] ?? '';
        }
        $stale = [];
        foreach ($directories as $directory => $namespace) {
            foreach ($names as $name) {
                $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name . '.php';
                $content = is_file($path) ? file_get_contents($path) : false;
                if (
                    !is_string($content)
                    || !str_contains($content, 'auto-generated from an OpenAPI schema')
                    || !$this->isVendoredServiceCopy(path: $path, targetNamespace: trim($namespace, '\\'))
                ) {
                    continue;
                }
                // `--traits-directory` is shared: the DTOs of another run — another document, another output
                // directory — may use the file, and nothing here can tell. It stays, named.
                if ($directory === $traitsDirectory) {
                    $this->run->warn(sprintf(
                        '%s stays in --traits-directory: no DTO of this run uses it, but the DTOs of another run '
                        . 'that shares the directory may. Delete it once none does.',
                        $path,
                    ));
                    continue;
                }
                $stale[$path] = trim($namespace, '\\');
            }
        }

        return $stale;
    }

    /**
     * Whether the file sits in `$targetNamespace` and declares the class its file is named after — what a
     * copy of this generator's looks like, not proof that it is one.
     */
    private function isVendoredServiceCopy(string $path, string $targetNamespace): bool
    {
        $content = is_file($path) ? file_get_contents($path) : false;

        return is_string($content) && RuntimeServiceCopies::declaresIn(content: $content, className: basename($path, '.php'), namespace: $targetNamespace);
    }

    /**
     * Where `--runtime-services-directory` puts the runtime services: an absolute path as is, the default
     * `Common` inside the output directory, any other relative path from the working directory.
     */
    private static function dtoGeneratorDirectoryPath(string $outputDirectory, string $dtoGeneratorDirectory): string
    {
        if (
            str_starts_with($dtoGeneratorDirectory, '/') || (strlen(
                string: $dtoGeneratorDirectory,
            ) > 1 && $dtoGeneratorDirectory[1] === ':')
        ) {
            return rtrim($dtoGeneratorDirectory, '/');
        }
        if ($dtoGeneratorDirectory === 'Common') {
            // Special case: if default 'Common' value is used,
            // maintain backward compatibility and copy it inside $outputDirectory
            return rtrim($outputDirectory, '/') . '/Common';
        }
        $cwd = getcwd();
        $workingDirectory = $cwd !== false ? $cwd : '.';

        return rtrim($workingDirectory . '/' . ltrim($dtoGeneratorDirectory, '/'), '/');
    }

    /**
     * A new run state and the services that work on it with the current config, each made once and
     * handed what it reads (constructor arguments, bottom up: nothing calls back into this class). The
     * mode's emitter comes last, and the constraint extractor, the one service that asks it a question,
     * is handed it then (`useModeEmitter()`). The config is read when this is called:
     * `initializeGeneration()` calls it after the run's config is built.
     */
    private function beginRun(): void
    {
        $this->run = new GenerationRun();
        $view = new SchemaRegistryView($this->run);
        $this->plannedFiles = [];
        $this->ownedOutputDirectories = [];
        $this->plannedDeletions = [];
        $this->documents = new DocumentLoader(config: $this->config, run: $this->run, schemaClassifier: $this->schemaClassifier);
        $this->operations = new OperationSchemas(config: $this->config, run: $this->run, documents: $this->documents, schemaClassifier: $this->schemaClassifier);
        $this->placement = new SchemaPlacement(config: $this->config, run: $this->run, documents: $this->documents);
        $this->emission = new PhpEmission(config: $this->config, view: $view, placement: $this->placement);
        $this->enums = new EnumRegistry(config: $this->config, run: $this->run, placement: $this->placement, emission: $this->emission, schemaClassifier: $this->schemaClassifier);
        $this->shapes = new SchemaShapes(config: $this->config, run: $this->run, documents: $this->documents, schemaClassifier: $this->schemaClassifier);
        $this->registry = new SchemaRegistry(config: $this->config, run: $this->run, documents: $this->documents, placement: $this->placement, enums: $this->enums, shapes: $this->shapes, schemaClassifier: $this->schemaClassifier);
        $this->inheritance = new InheritanceModel(config: $this->config, run: $this->run, placement: $this->placement, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, schemaClassifier: $this->schemaClassifier, documents: $this->documents);
        $this->unions = new UnionModel(config: $this->config, run: $this->run, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, schemaClassifier: $this->schemaClassifier);
        $this->nested = new NestedContainerValidation(config: $this->config, run: $this->run, documents: $this->documents, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, schemaClassifier: $this->schemaClassifier);
        $this->constraints = new ConstraintExtractor(config: $this->config, run: $this->run, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, schemaClassifier: $this->schemaClassifier);
        $this->details = new PropertyDetails(config: $this->config, run: $this->run, documents: $this->documents, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, schemaClassifier: $this->schemaClassifier);
        $this->types = new TypeResolver(config: $this->config, run: $this->run, documents: $this->documents, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, constraints: $this->constraints, details: $this->details, schemaClassifier: $this->schemaClassifier);
        $constraintFilter = new InterpreterConstraintFilter(config: $this->config, view: $view, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, schemaClassifier: $this->schemaClassifier, constraints: $this->constraints);
        $this->interpreter = new SchemaInterpreterRenderer(config: $this->config, emission: $this->emission);
        $this->parts = new DtoParts(config: $this->config, view: $view, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types);
        $this->propertyRules = new LaravelPropertyRules(config: $this->config, view: $view, emission: $this->emission, registry: $this->registry, unions: $this->unions, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, constraintFilter: $constraintFilter, parts: $this->parts);
        $this->laravelRules = new LaravelValidationRules(config: $this->config, view: $view, emission: $this->emission, shapes: $this->shapes, references: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, types: $this->types, interpreter: $this->interpreter, constraintFilter: $constraintFilter, parts: $this->parts, propertyRules: $this->propertyRules, branchFolds: new InlineBranchFolds(view: $view));
        // The schema a class's JSON is judged by before anything is built — one for every mode that judges it.
        $wire = new WireSchema(view: $view, shapes: $this->shapes, registry: $this->registry, nested: $this->nested, schemaClassifier: $this->schemaClassifier);
        $this->soundness = new TypeSoundness(view: $view, wire: $wire, shapes: $this->shapes, registry: $this->registry);
        $this->checks = new RunChecks(config: $this->config, run: $this->run, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, types: $this->types, parts: $this->parts);
        $this->requestBodies = new RequestBodyAttribution(config: $this->config, run: $this->run, documents: $this->documents, operations: $this->operations, placement: $this->placement, shapes: $this->shapes, registry: $this->registry, schemaClassifier: $this->schemaClassifier);
        $this->modeEmitter = match ($this->config->mode) {
            GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME => new RuntimeEmitter(config: $this->config, view: $view, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, parts: $this->parts, wire: $wire),
            GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => new SymfonyEmitter(config: $this->config, view: $view, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, constraintFilter: $constraintFilter, wire: $wire, parts: $this->parts, decisions: new SymfonySchemaDecisions(view: $view, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, constraintFilter: $constraintFilter, parts: $this->parts), rawBranches: new SymfonyRawBranches(nested: $this->nested, constraints: $this->constraints)),
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => new LaravelEmitter(config: $this->config, view: $view, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, unions: $this->unions, details: $this->details, types: $this->types, interpreter: $this->interpreter, parts: $this->parts, laravelRules: $this->laravelRules, propertyRules: $this->propertyRules, wire: $wire),
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => new LaravelDataEmitter(view: $view, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, inheritance: $this->inheritance, unions: $this->unions, details: $this->details, types: $this->types, interpreter: $this->interpreter, parts: $this->parts, laravelRules: $this->laravelRules, propertyRules: $this->propertyRules, wire: $wire),
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => new Yii3Emitter(view: $view, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, constraintFilter: $constraintFilter, wire: $wire, parts: $this->parts),
            default => throw new LogicException(sprintf('No emitter for mode %s.', $this->config->mode)),
        };
        $this->constraints->useModeEmitter($this->modeEmitter);
    }

    private function initializeGeneration(string $outputDirectory, string $namespace, ?string $rootSpecFile): void
    {
        $this->beginRun();
        $this->run->startAt(
            rootSpecFile: $rootSpecFile === null ? null : $this->documents->canonicalSourceFile($rootSpecFile),
            baseOutputDirectory: $outputDirectory,
            baseNamespace: $namespace,
        );
    }

    private static function resolveDtoGeneratorTargetNamespace(
        string $namespace,
        string $dtoGeneratorDirectory,
        ?string $dtoGeneratorNamespace,
    ): string {
        if (is_string($dtoGeneratorNamespace) && trim($dtoGeneratorNamespace) !== '') {
            return trim($dtoGeneratorNamespace, '\\');
        }

        // Keep BC for copyCommonServices direct calls.
        return rtrim($namespace, '\\') . '\\' . self::directoryToNamespace($dtoGeneratorDirectory);
    }

    /**
     * Yii3: a request body nested in another schema is named there by a twin without `#[FromBody]`
     * ({@see Yii3NestedPayloadTwins}).
     *
     * @param array<mixed> $document
     * @return array<mixed>
     */
    private function withYii3NestedPayloadTwins(array $document): array
    {
        return $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3 ? Yii3NestedPayloadTwins::withTwins($document) : $document;
    }

    /**
     * A property that is a `$ref` to the null schema gets that schema inline.
     *
     * Such a component materializes nothing and no framework rule carries `type: null`, so only the
     * interpreter checks it — and the interpreter reads the extracted constraints, where a bare
     * `$ref` extracts to nothing. Resolved against the OWNER's file, which is what makes a reference
     * from an external document land on the right one.
     */
    private function inlineNullSchemaReferences(): void
    {
        foreach ($this->run->dtoSchemas() as $className => $schema) {
            $this->run->replaceDtoSchema(className: $className, schema: $this->registry->withNormalizedReferences($schema, $this->shapes->getSchemaSourceFile($className)));
        }
        // From here on every registration is normalized on the way in — see `registerSchema()`.
        $this->run->markReferencesNormalized();
    }

    private function finalizeGeneration(): int
    {
        $this->registry->releaseLaravelDataHeldContainerItems();
        $this->registry->localizeExternalValueComponentReferences();
        $this->registry->foldAllOfWrappedValueUnionComponents();
        $this->requestBodies->attributeReferencedRequestBodies();
        $this->registry->mergeObjectReferenceSiblings();
        $this->registry->hoistUnionMembersOfComponentAllOf();
        $this->types->expandNestedSchemas();
        $this->inlineNullSchemaReferences();
        $this->inheritance->resolvePendingAllOfDiscriminators();
        $this->inheritance->detectParentClasses();
        $this->inheritance->detectUnionInterfaces();
        // The union members `detectUnionInterfaces()` registered hold inline objects of their own: a list
        // item `oneOf: [{properties: {c: {type: object, …}}}]` typed `c` with a class nobody wrote (5.3.4).
        $this->types->expandNestedSchemas();
        // Again: the union members `detectUnionInterfaces()` registered may extend a component —
        // `anyOf: [{type: object, allOf: [{$ref: Base}]}]` — and a parent nobody listed was emitted
        // `final`, a fatal the moment the member class loads.
        $this->inheritance->detectParentClasses();
        $this->inheritance->declareUndeclaredDiscriminatorProperties();
        $this->checks->assertRequiredNamesAreDeclared();

        // Every schema is registered by now (including nested and external ones), which is what
        // makes the document-wide decision below reliable.
        $this->modeEmitter->beginRendering();

        $this->checks->refuseClassNamesTheEmittedCodeAlsoUses();

        // Render everything into memory BEFORE touching the output directory. A document can only
        // be proven fully renderable once every synthesised schema is registered, and that happens
        // during rendering — so an unresolvable `$ref` is detected at the very end. Emptying the
        // directory up front meant such a run printed its error having ALREADY replaced the
        // application's working classes with a half-generated set: a DTO type-hinting a class that
        // was never emitted, which fatals on the next request. Buffering makes a failed generation
        // leave the previous output exactly as it was.
        //
        // The plan's executor stages these bytes, then replaces the output with rollback on failure.
        // Multiple output roots still require an inactive build directory during publication.
        /** @var array<string, PlannedFile> $plannedFiles absolute path => the file */
        $plannedFiles = [];
        /** @var array<string, true> $generatedClasses */
        $generatedClasses = [];

        $analysedClasses = $this->analyseGeneratedClasses();
        if ($this->renderInReverseOrder) {
            $analysedClasses = array_reverse($analysedClasses, true);
        }
        ['count' => $generatedCount, 'traitPlacements' => $traitPlacements] = $this->queueDtoClasses(
            analysedClasses: $analysedClasses,
            files: $plannedFiles,
            classes: $generatedClasses,
        );
        // Every class has rendered: which subschemas each holds and where the others point is decided, and their
        // interpreter constants are written (`SharedSchemaFolds`, 5.4.0). A class points only along what its code
        // names already, and a fold its code reads stays in it.
        $renderedClasses = [];
        foreach ($plannedFiles as $file) {
            if ($file->fqcn !== null && $file->kind !== PlannedFileKind::ServiceCopy) {
                $renderedClasses[$file->fqcn] = true;
            }
        }
        foreach ($plannedFiles as $file) {
            if (array_key_exists((string)$file->fqcn, $renderedClasses)) {
                $this->interpreter->noteRenderedClass(
                    qualifiedClassName: (string)$file->fqcn,
                    code: $file->content,
                    referencedClasses: GeneratedClassReferences::in(tokens: PhpToken::tokenize($file->content), classes: $renderedClasses)['all'],
                );
            }
        }
        foreach ($plannedFiles as $path => $file) {
            $plannedFiles[$path] = $file->withContent($this->interpreter->withSharedFoldsWritten($file->content));
        }
        $this->checks->warnAboutValueUnionBodies();
        $this->checks->warnAboutHydratedReadOnlyProperties();

        $generatedCount += $this->queueEnums(files: $plannedFiles, classes: $generatedClasses);
        $retired = $this->queueTraits(traitPlacements: $traitPlacements, files: $plannedFiles, classes: $generatedClasses);

        // Last, when every schema — declared, extracted and synthesised — is registered, and still
        // before a single byte has been written.
        $this->registry->assertEveryLocalReferenceResolved();
        foreach ($this->documents->specWarnings() as $warning) {
            $this->run->warnOnce($warning);
        }
        $pendingFiles = array_map(static fn(PlannedFile $file): string => $file->content, $plannedFiles);
        $this->checks->warnAboutImportsShadowingGeneratedClasses($pendingFiles);
        $this->checks->warnAboutStaleTraitCopies($pendingFiles);
        foreach ($this->modeEmitter->endRendering() as $warning) {
            $this->run->warn($warning);
        }

        $this->planFiles(files: $this->withGeneratorVersion($plannedFiles), ownedDirectories: [$this->run->baseOutputDirectory()]);
        foreach ($retired as $path => $namespace) {
            $this->plannedDeletions[$path] = new PlannedDeletion(
                path: $path,
                reason: 'a wire validation file this run no longer writes',
                proof: OwnershipProof::GeneratedNote,
                namespace: $namespace,
            );
        }

        return $generatedCount;
    }

    /**
     * The run's plan: what it read, writes, replaces whole and removes, and what it warned about.
     */
    public function plan(): GenerationPlan
    {
        return new GenerationPlan(
            inputDocuments: $this->documents->inputDocuments(),
            files: $this->plannedFiles,
            ownedDirectories: $this->ownedOutputDirectories,
            deletions: $this->plannedDeletions,
            warnings: $this->run->warnings(),
        );
    }

    /**
     * The PHP API publishes each call's plan when the call ends — through the same check and executor as
     * the CLI, which keeps every document's plan (`deferOutputPublication`) and publishes them merged.
     */
    private function publishPlanned(): void
    {
        if ($this->deferOutputPublication) {
            return;
        }
        ($this->publisher ?? new GeneratedFilePublisher())->publishPlan(plan: $this->plan(), checksParse: self::parsesTheOutput($this->capabilities));
        $this->plannedFiles = [];
        $this->ownedOutputDirectories = [];
        $this->plannedDeletions = [];
    }

    /**
     * Every class the run writes, analysed and widened to its schema, in registration order.
     *
     * @return array<string, SchemaMetadata>
     */
    private function analyseGeneratedClasses(): array
    {
        // Every class is analysed before the first one is rendered. Analysis registers what a class
        // only implies — an inline enum becomes an enum class, a reference is resolved and recorded —
        // and rendering reads the registry (which short names a namespace already declares, which
        // classes exist). Analysed class by class between renders, the classes rendered first saw a
        // smaller registry than those rendered last; complete up front, no class's output depends on
        // the order of rendering. From here on the registry takes no new class (`registryComplete`).
        // A discriminated union that is a value — a scalar member beside its classes — writes no class, so its
        // members extend or implement nothing: kept, each member was written `extends Top`, and no `Top`.
        foreach (array_keys($this->run->discriminatorSchemas()) as $baseClass) {
            $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($baseClass);
            try {
                if (!$this->registry->writesAClass($baseClass)) {
                    $this->run->withdrawDiscriminator($baseClass);
                }
            } finally {
                $this->run->extraction->constraintSourceFile = null;
            }
        }
        /** @var array<string, SchemaMetadata> $analysedClasses */
        $analysedClasses = [];
        foreach ($this->run->dtoSchemas() as $className => $schemaDefinition) {
            // A component schema whose top-level type is `array` is a type alias (a list), not an
            // object — references to it resolve to the aliased array type, so no empty DTO class
            // file is emitted for it.
            //
            // A free-form `{type: object}` component keeps its class on purpose. Where it is USED
            // as a value (a property, an array item, a `$ref` target) it resolves to a map so the
            // payload survives — but the class itself is also how a response schema is named, so
            // deleting it would take away a type the application may reference.
            // Everything read while this class is analysed and rendered resolves its references
            // against the document that declares it — whether it is an alias at all included.
            $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
            try {
                if (!$this->registry->writesAClass($className)) {
                    continue;
                }
                self::assertFileNameFits($className . '.php');
                $analysedClasses[$className] = $this->types->analyzeSchema(className: $className, schemaDefinition: $schemaDefinition);
            } finally {
                $this->run->extraction->constraintSourceFile = null;
            }
        }
        $this->recordInlineUnionBranchClasses($analysedClasses);
        $this->run->completeRegistry();
        // Every class and enum file name is known now: one too long is refused before anything renders — after
        // rendering, a chain of 300 inline objects was refused only once hours of laravel rules were spent (5.4.0).
        foreach ([...array_keys($analysedClasses), ...array_keys($this->run->enumSchemas())] as $writtenName) {
            self::assertFileNameFits($writtenName . '.php');
        }
        // A type may be wider than its schema, never narrower: the wire schema judged the value before it is
        // built, so a value it admits must land in the type (`TypeSoundness`).
        $this->soundness->writes(array_map(strval(...), array_keys($analysedClasses)));
        foreach ($analysedClasses as $className => $schemaMetadata) {
            $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
            try {
                $analysedClasses[$className] = $this->soundness->widened(className: $className, metadata: $schemaMetadata);
            } finally {
                $this->run->extraction->constraintSourceFile = null;
            }
        }

        return $analysedClasses;
    }

    /**
     * The union branches written in place as an object a class was written for, by owner and property: read off
     * the analysed types while the registry still takes writes, for the framework modes to write such a branch once
     * per class file and point at it (`InlineBranchFolds`).
     *
     * @param array<string, SchemaMetadata> $analysedClasses
     */
    private function recordInlineUnionBranchClasses(array $analysedClasses): void
    {
        if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
            return;
        }
        foreach ($analysedClasses as $className => $metadata) {
            $propertySchemas = $this->run->dtoSchemas()[$className]['properties'] ?? null;
            if (!is_array($propertySchemas)) {
                continue;
            }
            $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
            try {
                foreach ($metadata['properties'] as $property) {
                    $propertySchema = $propertySchemas[$property['openApiName']] ?? null;
                    if (!is_array($propertySchema) || !str_contains($property['type'], '|')) {
                        continue;
                    }
                    $byKeyword = $this->unions->inlineUnionBranchClasses(propertySchema: $propertySchema, type: $property['type'], ownerClassName: $className);
                    if ($byKeyword !== []) {
                        $this->run->recordInlineUnionBranchClasses(ownerClassName: $className, propertyName: $property['openApiName'], byKeyword: $byKeyword);
                    }
                }
            } finally {
                $this->run->extraction->constraintSourceFile = null;
            }
        }
    }

    /**
     * Renders every analysed class, with the classes its mode writes beside it, into the pending files.
     *
     * @param array<string, SchemaMetadata> $analysedClasses in rendering order
     * @param array<string, PlannedFile> $files absolute path => the file
     * @param array<string, true> $classes
     * @return array{count: int, traitPlacements: array<string, array<string, string>>} the files queued, and trait => namespace => output directory of a DTO using it
     */
    private function queueDtoClasses(array $analysedClasses, array &$files, array &$classes): array
    {
        $generatedCount = 0;
        /** @var array<string, array<string, string>> $traitPlacements trait => namespace => output directory of a DTO using it */
        $traitPlacements = [];
        foreach ($analysedClasses as $className => $schemaMetadata) {
            $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
            try {
                $this->checks->warnAboutUnhydratableUnionProperties($className, $schemaMetadata['properties']);
                $this->checks->warnAboutUndeclaredKeysCounted($className, $schemaMetadata);
                $namespace = $this->run->schemaNamespaces()[$className] ?? $this->run->baseNamespace();
                $outputDirectory = $this->run->schemaOutputDirectories()[$className] ?? $this->run->baseOutputDirectory();
                $renderedClass = $this->modeEmitter->renderDto(
                    namespace: $namespace,
                    className: $className,
                    schemaMetadata: $schemaMetadata,
                );
                $classCode = $renderedClass->code;
                foreach ($renderedClass->traits as $traitName) {
                    $traitPlacements[$traitName][$namespace] = $outputDirectory;
                    // The validation trait `use`s its two parts: they are written wherever it is.
                    if ($traitName === $this->interpreter->interpreterTraitName()) {
                        foreach ($this->interpreter->interpreterFamilyTraitNames() as $partName) {
                            $traitPlacements[$partName][$namespace] = $outputDirectory;
                        }
                    }
                }
                foreach ($renderedClass->warnings as $warning) {
                    $this->run->warnOnce($warning);
                }
            } finally {
                $this->run->extraction->constraintSourceFile = null;
            }
            $filePath = rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $className . '.php';
            $sourceDocument = $this->shapes->getSchemaSourceFile($className);
            // A union renders an interface where a class would be; the mode decides when, and says so in the
            // declaration line it writes.
            $isInterface = preg_match('/^interface ' . preg_quote($className, '/') . '\b/m', $classCode) === 1;
            $this->queueGeneratedClass(
                file: new PlannedFile(
                    path: $filePath,
                    content: $classCode,
                    kind: $isInterface ? PlannedFileKind::Interface : PlannedFileKind::Dto,
                    fqcn: self::qualified(namespace: $namespace, className: $className),
                    sourceDocument: $sourceDocument,
                    traits: $renderedClass->traits,
                ),
                files: $files,
                classes: $classes,
            );
            $generatedCount++;

            // A mode may write classes beside the DTO: Laravel's FormRequest is the first-party entry
            // point for an INCOMING payload, so the application type-hints it and gets a validated,
            // typed object without writing anything.
            foreach ($this->modeEmitter->companions($namespace, $className) as $companionName => $companionCode) {
                $this->queueGeneratedClass(
                    file: new PlannedFile(
                        path: rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $companionName . '.php',
                        content: $companionCode,
                        kind: PlannedFileKind::Companion,
                        fqcn: self::qualified(namespace: $namespace, className: $companionName),
                        sourceDocument: $sourceDocument,
                        owner: self::qualified(namespace: $namespace, className: $className),
                    ),
                    files: $files,
                    classes: $classes,
                );
                $generatedCount++;
            }

            $this->checks->warnAboutUnionBodyWithoutEntryPoint($className);
        }

        return ['count' => $generatedCount, 'traitPlacements' => $traitPlacements];
    }

    /**
     * @param array<string, PlannedFile> $files absolute path => the file
     * @param array<string, true> $classes
     * @return int the files queued
     */
    private function queueEnums(array &$files, array &$classes): int
    {
        $generatedCount = 0;
        foreach ($this->run->enumSchemas() as $enumName => $enumDefinition) {
            $namespace = $this->run->enumNamespaces()[$enumName] ?? $this->run->baseNamespace();
            $outputDirectory = $this->run->enumOutputDirectories()[$enumName] ?? $this->run->baseOutputDirectory();
            $enumCode = $this->enums->renderEnum(
                namespace: $namespace,
                enumName: $enumName,
                backingType: $enumDefinition['type'],
                values: $enumDefinition['values'],
                caseNames: $enumDefinition['caseNames'],
                descriptions: $enumDefinition['descriptions'],
            );
            $this->queueGeneratedClass(
                file: new PlannedFile(
                    path: rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $enumName . '.php',
                    content: $enumCode,
                    kind: PlannedFileKind::Enum,
                    fqcn: self::qualified(namespace: $namespace, className: $enumName),
                    sourceDocument: $this->run->enumSourceFiles()[$enumName] ?? null,
                ),
                files: $files,
                classes: $classes,
            );
            $generatedCount++;
        }

        return $generatedCount;
    }

    /**
     * One copy of each of the mode's traits next to the DTOs that `use` it — a `--ref` placement gets
     * its own — or one in `--traits-directory` for all of them. Queued after every class, so a schema
     * class of the same name is already known.
     *
     * @param array<string, array<string, string>> $traitPlacements trait => namespace => output directory of a DTO using it
     * @param array<string, PlannedFile> $files absolute path => the file
     * @param array<string, true> $classes
     * @return array<string, string> the wire validator copies this run retires: path => their namespace
     */
    private function queueTraits(array $traitPlacements, array &$files, array &$classes): array
    {
        if ($this->config->traitsPlacement !== null) {
            foreach ($traitPlacements as $traitName => $placements) {
                $traitPlacements[$traitName] = [$this->config->traitsPlacement['namespace'] => $this->config->traitsPlacement['directory']];
            }
        }
        ksort($traitPlacements);
        $retired = $this->retiredWireValidatorCopies($traitPlacements);
        foreach ($traitPlacements as $traitName => $placements) {
            foreach ($placements as $namespace => $outputDirectory) {
                $fqcn = strtolower(self::qualified(namespace: $namespace, className: $traitName));
                if (array_key_exists($fqcn, $classes)) {
                    throw new RuntimeException(sprintf(
                        'A generated class is named %s in namespace %s, which is the name of the %s '
                        . 'the generated DTOs there use. Rename the schema (or move it with --ref).',
                        $traitName,
                        trim($namespace, '\\'),
                        match ($traitName) {
                            $this->interpreter->interpreterTraitName() => 'validation trait',
                            $this->interpreter->interpreterFamilyTraitNames()['keywords'], $this->interpreter->interpreterFamilyTraitNames()['formats'] => 'part of the validation trait',
                            SchemaInterpreterRenderer::WIRE_VALIDATOR_NAME => 'wire validation trait',
                            default => 'wire-format trait',
                        },
                    ));
                }
                $this->queueGeneratedClass(
                    file: new PlannedFile(
                        path: rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $traitName . '.php',
                        content: $this->modeEmitter->renderTrait(traitName: $traitName, namespace: $namespace),
                        kind: PlannedFileKind::Trait,
                        fqcn: self::qualified(namespace: $namespace, className: $traitName),
                    ),
                    files: $files,
                    classes: $classes,
                );
            }
        }

        return $retired;
    }

    /**
     * @param array<string, PlannedFile> $files
     * @param array<string, true> $classes lower-cased fully qualified names queued so far
     */
    private function queueGeneratedClass(PlannedFile $file, array &$files, array &$classes): void
    {
        $filePath = $file->path;
        $className = basename($filePath, '.php');
        self::assertFileNameFits(basename($filePath));
        // The cap the publisher holds the whole output to, held while rendering too: a document whose output
        // grows faster than it does — a chain of inline objects each restating the checks below it — rendered
        // for minutes before the cap refused it (5.4.0).
        $this->renderedBytes += strlen($file->content);
        if ($this->renderedBytes > GeneratedFilePublisher::MAX_OUTPUT_BYTES) {
            throw new RuntimeException(sprintf(
                'The generated output passes %.1f MB, over the limit of %.1f MB — does the document expand to far more than it says? Nothing was written.',
                $this->renderedBytes / 1048576,
                GeneratedFilePublisher::MAX_OUTPUT_BYTES / 1048576,
            ));
        }
        $fqcn = strtolower((string)$file->fqcn);
        if (array_key_exists($filePath, $files) || array_key_exists($fqcn, $classes)) {
            throw new RuntimeException(sprintf('Generated class/output collision for %s at %s.', $className, $filePath));
        }
        $classes[$fqcn] = true;
        $files[$filePath] = $file;
    }

    /**
     * A file name has 255 bytes on every common file system. A longer class name — a long path, schema or
     * operationId — failed only when written, as "Cannot write generated file", naming no cause.
     */
    private static function assertFileNameFits(string $fileName): void
    {
        if (strlen($fileName) <= self::MAX_FILE_NAME_BYTES) {
            return;
        }
        $className = basename($fileName, '.php');

        throw new RuntimeException(sprintf(
            'Class name %s… (%d characters) is too long for a file name: the limit is %d bytes with ".php". It comes from a schema name, an operationId or a path of the document; shorten it, or give the operation a shorter operationId.',
            substr($className, 0, 60),
            strlen($className),
            self::MAX_FILE_NAME_BYTES,
        ));
    }

    /** `Name\Space` and `Widget` as one fully qualified name, with no leading separator. */
    private static function qualified(string $namespace, string $className): string
    {
        return ltrim(trim($namespace, '\\') . '\\' . $className, '\\');
    }

    /**
     * @param array<mixed> $openApi
     */
    private function registerDocumentSchemas(array $openApi, ?string $sourceFile, bool $includeInlineSchemas): void
    {
        $schemas = $this->documents->extractSchemas($openApi);
        if ($includeInlineSchemas) {
            foreach ($this->operations->extractInlineResponseSchemas($openApi) as $name => $schema) {
                $schemas[$name] = $schema;
            }
            foreach ($this->operations->extractInlineRequestSchemas($openApi) as $name => $schema) {
                $schemas[$name] = $schema;
            }
            foreach ($this->operations->extractParameterSchemas($openApi) as $name => $schema) {
                $schemas[$name] = $schema;
            }
        }

        foreach ($schemas as $schemaName => $schemaDefinition) {
            // A component name of digits — `0`, `2024` — is legal by the specification's own key
            // pattern, and every parser hands such a key back as an INT. It reached
            // `schemaClassName(string $schemaName)` unconverted and killed the run with an uncaught
            // TypeError and a stack trace, on a document that was never wrong.
            $schemaName = (string)$schemaName;
            if (!is_array($schemaDefinition)) {
                continue;
            }

            if ($this->shapes->namesExternalSchemaOfItsOwnName($schemaDefinition, $schemaName)) {
                $externalRef = $schemaDefinition['$ref'];
                if (is_string($externalRef)) {
                    $this->registry->ensureSchemaRefRegistered(ref: $externalRef, currentSourceFile: $sourceFile);
                }
                continue;
            }

            $className = SchemaNames::schemaClassName($schemaName);
            $this->registry->registerSchema(
                className: $className,
                schemaDefinition: $schemaDefinition,
                sourceFile: $sourceFile,
                componentName: $schemaName,
            );
        }
    }

    /**
     * Every generated file — class, enum, interface, trait, FormRequest — with the generator's version in
     * its header, unless `--no-generator-version` asked for none. One place for all of them, after the last
     * one is rendered: a file kind added later carries the line without knowing of it.
     *
     * @param array<string, PlannedFile> $files
     * @return array<string, PlannedFile>
     */
    private function withGeneratorVersion(array $files): array
    {
        $version = $this->config->generatorVersion;
        if ($version === null) {
            return $files;
        }

        return array_map(static fn(PlannedFile $file): PlannedFile => $file->withContent($version->stamp($file->content)), $files);
    }

    /**
     * Adds files to the run's plan, as they are written: document text made safe to show.
     *
     * @param array<array-key, PlannedFile> $files
     * @param list<string> $ownedDirectories
     */
    private function planFiles(array $files, array $ownedDirectories): void
    {
        $contents = [];
        foreach ($files as $file) {
            $contents[$file->path] = $file->content;
        }
        $this->checks->warnAboutReplacedModes($contents);
        foreach ($files as $file) {
            if (array_key_exists($file->path, $this->plannedFiles)) {
                throw new RuntimeException(sprintf('Generated output file collision: %s', $file->path));
            }
            // Document text in a literal or a comment keeps its value, never a character that changes
            // what a reviewer of the file sees (a bidirectional control, a NUL that makes git call it binary).
            $this->plannedFiles[$file->path] = str_ends_with($file->path, '.php')
                ? $file->withContent(EmittedTextSafety::apply($file->content))
                : $file;
        }
        $this->ownedOutputDirectories = [...$this->ownedOutputDirectories, ...$ownedDirectories];
    }

    /**
     * Swagger 2.0 describes payloads with a different model (`definitions`, `in: body`/`formData`,
     * `collectionFormat`), none of which this generator reads — it would quietly emit nothing
     * useful. Refuse such a document instead, and flag anything that is not an OpenAPI 3.x version.
     *
     * @param array<mixed> $openApi
     */
    private function assertSupportedSpecVersion(array $openApi): void
    {
        $swagger = $openApi['swagger'] ?? null;
        if ($swagger !== null) {
            throw new RuntimeException(sprintf(
                'Swagger %s documents are not supported: this generator reads OpenAPI 3.0+ '
                . '(components.schemas, requestBody, parameter schema/content). '
                . 'Convert the document first, e.g. with swagger2openapi.',
                is_scalar($swagger) ? (string)$swagger : '2.0',
            ));
        }

        $version = $openApi['openapi'] ?? null;
        if (!is_string($version) || $version === '') {
            $this->run->warn('Document has no "openapi" version field; it is read as OpenAPI 3.x.');

            return;
        }

        if (!str_starts_with($version, '3.')) {
            $this->run->warn(sprintf(
                'OpenAPI version "%s" is newer than this generator knows; it is read with the 3.x rules.',
                $version,
            ));
        }
    }

    /**
     * Reads the document-level OAS 3.1/3.2 fields that affect how the rest is interpreted:
     * `$self` (the document's own URI, so a `$ref` addressing it is really a local pointer) and
     * `jsonSchemaDialect` (an unfamiliar dialect means the keyword vocabulary may differ from the
     * one this generator implements, which is worth saying out loud rather than guessing).
     *
     * @param array<mixed> $openApi
     */
    private function readDocumentLevelFields(array $openApi): void
    {
        $this->assertSupportedSpecVersion($openApi);

        $self = $openApi['$self'] ?? null;
        $this->run->useDocumentSelfUri(uri: is_string($self) && $self !== '' ? rtrim($self, '#') : null);

        $dialect = $openApi['jsonSchemaDialect'] ?? null;
        if (!is_string($dialect) || $dialect === '') {
            return;
        }

        $known = [
            'https://spec.openapis.org/oas/3.1/dialect/base',
            'https://spec.openapis.org/oas/3.1/dialect/2024-11-10',
            'https://spec.openapis.org/oas/3.2/dialect/2024-11-10',
            'https://json-schema.org/draft/2020-12/schema',
        ];

        if (!in_array(rtrim($dialect, '#'), $known, true)) {
            $this->run->warn(sprintf(
                'Unknown jsonSchemaDialect "%s": schemas are interpreted with the OAS 3.1 dialect (JSON Schema 2020-12).',
                $dialect,
            ));
        }
    }

    public static function directoryToNamespace(string $directory): string
    {
        $normalized = trim(str_replace('\\', '/', $directory), '/');

        if ($normalized === '') {
            return 'Generated';
        }

        $segments = array_filter(explode('/', $normalized), static fn(string $segment): bool => $segment !== '');
        $namespaceParts = [];

        foreach ($segments as $segment) {
            $namespaceParts[] = self::normalizeNamespaceSegment($segment);
        }

        return implode('\\', $namespaceParts);
    }

    private static function normalizeNamespaceSegment(string $segment): string
    {
        $splitResult = preg_split('/[^A-Za-z0-9]+/', $segment);
        $parts = $splitResult !== false ? $splitResult : [];
        $normalized = implode(
            separator: '',
            array: array_map(static fn(string $part): string => ucfirst(strtolower($part)), array_filter($parts)),
        );

        if ($normalized === '') {
            return 'Generated';
        }

        if (is_numeric($normalized[0])) {
            return 'Value' . $normalized;
        }

        return $normalized;
    }

    /**
     * The namespace is written verbatim into `namespace …;` and every `use …;` of the generated files,
     * so anything that is not a namespace name — `Zoo;echo "x";//` — became code that ran on autoload.
     * The empty name is the global namespace.
     */
    public static function assertNamespaceName(string $namespace, string $source): string
    {
        if ($namespace !== '' && preg_match(self::NAMESPACE_NAME_PATTERN, $namespace) !== 1) {
            throw new RuntimeException(sprintf(
                '%s "%s" is not a PHP namespace name: segments of letters, digits and underscores, not starting with a digit, separated by single backslashes.',
                $source,
                $namespace,
            ));
        }

        return $namespace;
    }

    private static function normalizeExplicitNamespace(string $namespace): string
    {
        return trim(trim($namespace), '\\');
    }
}
