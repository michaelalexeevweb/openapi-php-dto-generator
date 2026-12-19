<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use FilesystemIterator;
use LogicException;
use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\EmittedTextSafety;
use OpenapiPhpDtoGenerator\Command\Emit\InterpreterConstraintFilter;
use OpenapiPhpDtoGenerator\Command\Emit\LaravelPropertyRules;
use OpenapiPhpDtoGenerator\Command\Emit\LaravelValidationRules;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GeneratedClassFilter;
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
use OpenapiPhpDtoGenerator\Command\Schema\SchemaBranches;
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
use OpenapiPhpDtoGenerator\Schema\ConfusableNames;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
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
 * the request-body attribution, the `required`-names check — live here too: they read several services
 * and belong to no one mode.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 *
 * @internal
 */
final class DtoGenerator
{
    /** The traits the framework modes write next to their DTOs — see `interpreterTraitName()`, `wireFormatTraitName()`. */
    private const array GENERATED_TRAIT_NAMES = [
        'OpenApiSymfonyValidation', 'OpenApiLaravelValidation', 'OpenApiYii3Validation',
        // the validation trait's two parts (5.3.11, `SchemaInterpreterRenderer::interpreterFamilyTraitNames()`)
        'OpenApiSymfonyKeywordChecks', 'OpenApiLaravelKeywordChecks', 'OpenApiYii3KeywordChecks',
        'OpenApiSymfonyFormatChecks', 'OpenApiLaravelFormatChecks', 'OpenApiYii3FormatChecks',
        'OpenApiSymfonyWireFormat', 'OpenApiLaravelWireFormat', 'OpenApiLaravelDataWireFormat', 'OpenApiYii3WireFormat',
        'OpenApiWireValidation',
        // the wire validation up to 5.1, a class: a copy left behind is still one of these files
        'OpenApiWireValidator',
    ];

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

    /**
     * @param Capabilities $capabilities what the target turned on; read where the output is checked rather than written
     * @param bool $deferOutputPublication queue the files in the run instead of writing them: a CLI run publishes every document at once
     * @param bool $renderInReverseOrder render the analysed classes last to first — only a test sets it, to prove the
     *                                   output does not depend on the order classes are rendered in (`finalizeGeneration()`)
     */
    public function __construct(
        private readonly GenerationConfig $config,
        private readonly Capabilities $capabilities,
        private readonly bool $deferOutputPublication = false,
        private readonly bool $renderInReverseOrder = false,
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
     * reach the next, so a mask run gives exactly what one run per document would — then published at
     * once. `$config` carries what every document shares; the services' imports, the output roots and
     * the traits placement are set per document.
     *
     * @param list<array{file: string, directory: string, namespace: string}> $documents
     * @param array{directory: string, namespace: string}|null $traitsPlacement
     * @return array{count: int, warnings: list<string>}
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
    ): array {
        $files = [];
        /** @var array<string, string> $classFiles lower-cased fully qualified class name => the file declaring it */
        $classFiles = [];
        $ownedDirectories = [];
        $staleFiles = [];
        $warnings = [];
        $readFiles = array_column($documents, 'file');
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

                // Two documents may emit the same file — a --ref'd document both of them use, the
                // services of a shared --runtime-services-directory — and the same bytes twice are one
                // file. Different bytes at one path would leave whichever came last.
                foreach ($generated['files'] as $path => $content) {
                    if (array_key_exists($path, $files) && $files[$path] !== $content) {
                        throw new RuntimeException(sprintf(
                            '%s: generates %s differently from a document before it.',
                            $document['file'],
                            $path,
                        ));
                    }
                    $files[$path] = $content;
                }
                foreach ($generated['classes'] as $path => $fqcn) {
                    // PHP names a class case-insensitively: `Review\Widget` and `review\widget` are one.
                    $declaredBy = $classFiles[strtolower($fqcn)] ?? $path;
                    if ($declaredBy !== $path) {
                        throw new RuntimeException(sprintf(
                            '%s is declared by both %s and %s — the documents write one namespace into different '
                            . 'directories, and PHP loads only one class of a name. Give each document a namespace '
                            . 'of its own: put the placeholder of --directory into --namespace too (e.g. {1}).',
                            $fqcn,
                            $declaredBy,
                            $path,
                        ));
                    }
                    $classFiles[strtolower($fqcn)] = $path;
                }
                $ownedDirectories = [...$ownedDirectories, ...$generated['ownedDirectories']];
                $staleFiles = [...$staleFiles, ...$generated['staleFiles']];
                $warnings = [...$warnings, ...$generated['warnings']];
                $readFiles = [...$readFiles, ...$generated['readFiles']];
                $count += $generated['count'];
            }
            MemoryExhaustionReport::stopWatching();
            $filter->assertEveryMaskMatched();

            (new GeneratedFilePublisher())->publish(
                files: $files,
                ownedDirectories: $ownedDirectories,
                inputFiles: $readFiles,
                checksParse: self::parsesTheOutput($capabilities),
            );
            // A file another document of this run writes is not stale.
            self::removeStaleOutputFiles(array_values(array_filter(
                array: array_unique($staleFiles),
                callback: static fn(string $path): bool => !array_key_exists($path, $files),
            )));
        } finally {
            MemoryExhaustionReport::stopWatching();
        }

        return ['count' => $count, 'warnings' => $warnings];
    }

    /**
     * One document of `generateDocuments()`, on a fresh generator.
     *
     * @param array{file: string, directory: string, namespace: string} $document
     * @param array{directory: string, namespace: string}|null $traitsPlacement
     * @return array{files: array<string, string>, classes: array<string, string>, ownedDirectories: list<string>, staleFiles: list<string>, warnings: list<string>, count: int, readFiles: list<string>}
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

        $count = $generator->generateFromFile(
            filePath: $document['file'],
            outputDirectory: $outputDirectory,
            namespace: $document['namespace'],
        );
        $generatedFiles = count($generator->run->pendingOutputFiles);
        $generator->run->pendingOutputFiles = $filter->filter(
            files: $generator->run->pendingOutputFiles,
            companions: $generator->run->companionClasses,
        );
        $count -= $generatedFiles - count($generator->run->pendingOutputFiles);

        if ($dtoGeneratorDirectory !== null && $runtime) {
            $generator->copyCommonServices(
                outputDirectory: $outputDirectory,
                namespace: $document['namespace'],
                dtoGeneratorDirectory: $dtoGeneratorDirectory,
                dtoGeneratorNamespace: $servicesNamespace,
                withPsr7: $withPsr7,
            );
        }

        return [
            'files' => $generator->run->pendingOutputFiles,
            'classes' => array_intersect_key($generator->run->declaredClassFiles, $generator->run->pendingOutputFiles),
            'ownedDirectories' => $generator->run->ownedOutputDirectories,
            'staleFiles' => $generator->run->staleOutputFiles,
            'warnings' => $generator->run->warnings(),
            'count' => $count,
            // The root and every document a `$ref` led to, so an output directory holding one is
            // refused — the same list the PHP API's immediate publication checks.
            'readFiles' => $generator->run->inputDocuments(),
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
        $this->run->rootOpenApiVersion = $rootOpenApiVersion;
        $warningsBeforePreparation = count($this->run->warnings());
        $data = $this->documents->preparedDocument(document: $data, sourceFile: $realFilePath);
        $data = $this->withYii3NestedPayloadTwins($data);
        // What preparing the document found is the run's to report, and `initializeGeneration()` starts
        // the run afresh: carried over, or the CLI — which generates from a file — never printed the
        // warnings a document handed over as an array got.
        $preparationWarnings = array_slice($this->run->warnings(), $warningsBeforePreparation);
        $specWarnings = $this->documents->specWarnings();

        $this->initializeGeneration(
            outputDirectory: $outputDirectory,
            namespace: $namespace,
            rootSpecFile: $realFilePath,
        );
        foreach ($preparationWarnings as $warning) {
            $this->run->warnOnce($warning);
        }
        $this->documents->keepSpecWarnings($specWarnings);
        // The run proper reads the documents a `$ref` leads to with the root's version too.
        $this->run->rootOpenApiVersion = $rootOpenApiVersion;
        // After initializeGeneration: it resets the per-run document state this reads into.
        $this->readDocumentLevelFields($data);
        $this->run->preparedDocuments[$realFilePath] = $data;
        $this->run->preparedDocuments[$this->run->rootSpecFile ?? $realFilePath] = $data;
        $data = $this->documents->rewriteSchemaPointers(document: $data, sourceFile: $this->run->rootSpecFile, isRootDocument: true);
        $this->registerDocumentSchemas(openApi: $data, sourceFile: $realFilePath, includeInlineSchemas: true);
        $this->registry->scanExternalSchemaRefs(node: $data, currentSourceFile: $realFilePath);

        return $this->finalizeGeneration();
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
        $this->run->rootOpenApiVersion = is_string($openApi['openapi'] ?? null) ? $openApi['openapi'] : null;
        $openApi = $this->withYii3NestedPayloadTwins($this->documents->preparedDocument($openApi));
        $this->run->preparedDocuments[''] = $openApi;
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

        return $this->finalizeGeneration();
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
        $copies = new RuntimeServiceCopies();
        $pendingFiles = [];
        foreach ($copies->render(targetNamespace: $targetNamespace, withPsr7: $withPsr7) as $fileName => $content) {
            $pendingFiles[$commonDir . '/' . $fileName] = $content;
            $this->run->declaredClassFiles[$commonDir . '/' . $fileName] = $targetNamespace . '\\' . basename($fileName, '.php');
        }
        // The default `<output>/Common` is the generator's own and is regenerated whole. A directory
        // the user names is shared, not owned: it may hold the consumer's own classes, or be the
        // project itself (`--runtime-services-directory=.`), so each service file replaces only itself,
        // and only a copy this package wrote — anything else there is refused before a byte is written.
        $owned = $dtoGeneratorDirectory === 'Common';
        if (!$owned) {
            $this->assertServiceFilesReplaceable(files: $pendingFiles, copies: $copies, targetNamespace: $targetNamespace);
        }
        $this->publishGeneratedFiles(
            files: $pendingFiles,
            ownedDirectories: $owned ? [$commonDir] : [],
        );

        // …and a service file this version no longer copies goes only when it is provably this package's
        // copy for that namespace: left behind, it names classes that are gone. A file that only looks like
        // one — same namespace, same class — stays, and the run names it.
        $retired = self::RETIRED_SERVICE_FILES;
        if (!$withPsr7) {
            $retired[] = basename(RuntimeServiceCopies::PSR7_FILE);
        }
        $stale = [];
        foreach ($owned ? [] : $retired as $fileName) {
            $path = $commonDir . '/' . $fileName;
            if (array_key_exists($path, $pendingFiles) || !is_file($path)) {
                continue;
            }
            if ($copies->isPackageCopy(path: $path, targetNamespace: $targetNamespace)) {
                $stale[] = $path;
            } elseif ($this->isVendoredServiceCopy(path: $path, targetNamespace: $targetNamespace)) {
                $this->run->warn(sprintf(
                    '%s stays: this run copies no %s, and the file cannot be proven a copy this package wrote. '
                    . 'Delete it if an earlier version copied it and nothing of yours uses it.',
                    $path,
                    basename($fileName, '.php'),
                ));
            }
        }
        if ($this->deferOutputPublication) {
            $this->run->staleOutputFiles = [...$this->run->staleOutputFiles, ...$stale];

            return;
        }
        self::removeStaleOutputFiles($stale);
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
     * @return list<string>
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
                $stale[$path] = true;
            }
        }

        return array_keys($stale);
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
     * A named `--runtime-services-directory` is shared with the application: a file there of a service's
     * name is replaced only when it is that service's copy this package wrote (or already the bytes it
     * writes). Anything else — a class of the application's own — refuses the run, before a byte is written.
     *
     * @param array<string, string> $files path => the copy this run writes there
     */
    private function assertServiceFilesReplaceable(array $files, RuntimeServiceCopies $copies, string $targetNamespace): void
    {
        $foreign = [];
        foreach ($files as $path => $content) {
            if (!file_exists($path) && !is_link($path)) {
                continue;
            }
            if (is_file($path) && (file_get_contents($path) === $content || $copies->isPackageCopy(path: $path, targetNamespace: $targetNamespace))) {
                continue;
            }
            $foreign[] = $path;
        }
        if ($foreign === []) {
            return;
        }
        throw new RuntimeException(sprintf(
            'Refusing to replace %s in the runtime services directory: %s not a copy of this package\'s runtime '
            . 'services for namespace %s. Move %s, or give the services a directory or namespace of their own '
            . '(--runtime-services-directory, --runtime-services-namespace).',
            implode(', ', $foreign),
            count($foreign) === 1 ? 'it is' : 'they are',
            $targetNamespace,
            count($foreign) === 1 ? 'it' : 'them',
        ));
    }

    /**
     * @param list<string> $paths
     */
    private static function removeStaleOutputFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException(sprintf('Cannot remove a service file this version no longer copies: %s', $path));
            }
        }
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
        $this->documents = new DocumentLoader(config: $this->config, run: $this->run, schemaClassifier: $this->schemaClassifier);
        $this->operations = new OperationSchemas(config: $this->config, run: $this->run, documents: $this->documents, schemaClassifier: $this->schemaClassifier);
        $this->placement = new SchemaPlacement(config: $this->config, run: $this->run, documents: $this->documents);
        $this->emission = new PhpEmission(config: $this->config, run: $this->run, placement: $this->placement);
        $this->enums = new EnumRegistry(config: $this->config, run: $this->run, placement: $this->placement, emission: $this->emission, schemaClassifier: $this->schemaClassifier);
        $this->shapes = new SchemaShapes(config: $this->config, run: $this->run, documents: $this->documents, schemaClassifier: $this->schemaClassifier);
        $this->registry = new SchemaRegistry(config: $this->config, run: $this->run, documents: $this->documents, placement: $this->placement, enums: $this->enums, shapes: $this->shapes, schemaClassifier: $this->schemaClassifier);
        $this->inheritance = new InheritanceModel(config: $this->config, run: $this->run, placement: $this->placement, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, schemaClassifier: $this->schemaClassifier);
        $this->unions = new UnionModel(config: $this->config, run: $this->run, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, schemaClassifier: $this->schemaClassifier);
        $this->nested = new NestedContainerValidation(config: $this->config, run: $this->run, documents: $this->documents, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, schemaClassifier: $this->schemaClassifier);
        $this->constraints = new ConstraintExtractor(config: $this->config, run: $this->run, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, schemaClassifier: $this->schemaClassifier);
        $this->details = new PropertyDetails(config: $this->config, run: $this->run, documents: $this->documents, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, schemaClassifier: $this->schemaClassifier);
        $this->types = new TypeResolver(config: $this->config, run: $this->run, documents: $this->documents, enums: $this->enums, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, constraints: $this->constraints, details: $this->details, schemaClassifier: $this->schemaClassifier);
        $constraintFilter = new InterpreterConstraintFilter(config: $this->config, run: $this->run, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, schemaClassifier: $this->schemaClassifier, constraints: $this->constraints);
        $this->interpreter = new SchemaInterpreterRenderer(config: $this->config, emission: $this->emission);
        $this->parts = new DtoParts(config: $this->config, run: $this->run, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types);
        $this->propertyRules = new LaravelPropertyRules(config: $this->config, run: $this->run, emission: $this->emission, registry: $this->registry, unions: $this->unions, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, constraintFilter: $constraintFilter, parts: $this->parts);
        $this->laravelRules = new LaravelValidationRules(config: $this->config, run: $this->run, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, types: $this->types, interpreter: $this->interpreter, constraintFilter: $constraintFilter, parts: $this->parts, propertyRules: $this->propertyRules);
        // The schema a class's JSON is judged by before anything is built — one for every mode that judges it.
        $wire = new WireSchema(run: $this->run, shapes: $this->shapes, registry: $this->registry, nested: $this->nested, schemaClassifier: $this->schemaClassifier);
        $this->soundness = new TypeSoundness(run: $this->run, wire: $wire, shapes: $this->shapes, registry: $this->registry);
        $this->modeEmitter = match ($this->config->mode) {
            GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME => new RuntimeEmitter(config: $this->config, run: $this->run, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, parts: $this->parts, wire: $wire),
            GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => new SymfonyEmitter(config: $this->config, run: $this->run, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, constraintFilter: $constraintFilter, wire: $wire, parts: $this->parts, decisions: new SymfonySchemaDecisions(run: $this->run, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, constraintFilter: $constraintFilter, parts: $this->parts), rawBranches: new SymfonyRawBranches(nested: $this->nested, constraints: $this->constraints)),
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => new LaravelEmitter(config: $this->config, run: $this->run, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, unions: $this->unions, details: $this->details, types: $this->types, interpreter: $this->interpreter, parts: $this->parts, laravelRules: $this->laravelRules, propertyRules: $this->propertyRules, wire: $wire),
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => new LaravelDataEmitter(run: $this->run, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, inheritance: $this->inheritance, unions: $this->unions, details: $this->details, types: $this->types, interpreter: $this->interpreter, parts: $this->parts, laravelRules: $this->laravelRules, propertyRules: $this->propertyRules, wire: $wire),
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => new Yii3Emitter(run: $this->run, placement: $this->placement, emission: $this->emission, shapes: $this->shapes, registry: $this->registry, inheritance: $this->inheritance, unions: $this->unions, nested: $this->nested, constraints: $this->constraints, details: $this->details, types: $this->types, schemaClassifier: $this->schemaClassifier, interpreter: $this->interpreter, constraintFilter: $constraintFilter, wire: $wire, parts: $this->parts),
            default => throw new LogicException(sprintf('No emitter for mode %s.', $this->config->mode)),
        };
        $this->constraints->useModeEmitter($this->modeEmitter);
    }

    private function initializeGeneration(string $outputDirectory, string $namespace, ?string $rootSpecFile): void
    {
        $this->beginRun();
        $this->run->rootSpecFile = $rootSpecFile === null ? null : $this->documents->canonicalSourceFile($rootSpecFile);
        $this->run->baseOutputDirectory = $outputDirectory;
        $this->run->baseNamespace = $namespace;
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
        foreach ($this->run->dtoSchemas as $className => $schema) {
            $this->run->dtoSchemas[$className] = $this->registry->withNormalizedReferences($schema, $this->shapes->getSchemaSourceFile($className));
        }
        // From here on every registration is normalized on the way in — see `registerSchema()`.
        $this->run->referencesNormalized = true;
    }

    private function finalizeGeneration(): int
    {
        $this->registry->releaseLaravelDataHeldContainerItems();
        $this->registry->localizeExternalValueComponentReferences();
        $this->registry->foldAllOfWrappedValueUnionComponents();
        $this->attributeReferencedRequestBodies();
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
        $this->assertRequiredNamesAreDeclared();

        // Every schema is registered by now (including nested and external ones), which is what
        // makes the document-wide decision below reliable.
        $this->modeEmitter->beginRendering();

        $this->refuseClassNamesTheEmittedCodeAlsoUses();

        // Render everything into memory BEFORE touching the output directory. A document can only
        // be proven fully renderable once every synthesised schema is registered, and that happens
        // during rendering — so an unresolvable `$ref` is detected at the very end. Emptying the
        // directory up front meant such a run printed its error having ALREADY replaced the
        // application's working classes with a half-generated set: a DTO type-hinting a class that
        // was never emitted, which fatals on the next request. Buffering makes a failed generation
        // leave the previous output exactly as it was.
        //
        // The publisher stages these bytes, then replaces the output with rollback on failure.
        // Multiple output roots still require an inactive build directory during publication.
        /** @var array<string, string> $pendingFiles absolute path => file contents */
        $pendingFiles = [];
        /** @var array<string, true> $generatedClasses */
        $generatedClasses = [];

        $analysedClasses = $this->analyseGeneratedClasses();
        if ($this->renderInReverseOrder) {
            $analysedClasses = array_reverse($analysedClasses, true);
        }
        ['count' => $generatedCount, 'traitPlacements' => $traitPlacements] = $this->queueDtoClasses(
            analysedClasses: $analysedClasses,
            files: $pendingFiles,
            classes: $generatedClasses,
        );
        $this->warnAboutValueUnionBodies();
        $this->warnAboutHydratedReadOnlyProperties();

        $generatedCount += $this->queueEnums(files: $pendingFiles, classes: $generatedClasses);
        $retired = $this->queueTraits(traitPlacements: $traitPlacements, files: $pendingFiles, classes: $generatedClasses);

        // Last, when every schema — declared, extracted and synthesised — is registered, and still
        // before a single byte has been written.
        $this->registry->assertEveryLocalReferenceResolved();
        foreach ($this->documents->specWarnings() as $warning) {
            $this->run->warnOnce($warning);
        }
        $this->warnAboutImportsShadowingGeneratedClasses($pendingFiles);
        $this->warnAboutStaleTraitCopies($pendingFiles);
        foreach ($this->modeEmitter->endRendering() as $warning) {
            $this->run->warn($warning);
        }

        $this->publishGeneratedFiles($this->withGeneratorVersion($pendingFiles), [$this->run->baseOutputDirectory]);
        if ($this->deferOutputPublication) {
            $this->run->staleOutputFiles = [...$this->run->staleOutputFiles, ...$retired];
        } else {
            self::removeStaleOutputFiles($retired);
        }

        return $generatedCount;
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
        /** @var array<string, SchemaMetadata> $analysedClasses */
        $analysedClasses = [];
        foreach ($this->run->dtoSchemas as $className => $schemaDefinition) {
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
            $this->run->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
            try {
                if (!$this->registry->writesAClass($className)) {
                    continue;
                }
                $analysedClasses[$className] = $this->types->analyzeSchema(className: $className, schemaDefinition: $schemaDefinition);
            } finally {
                $this->run->constraintSourceFile = null;
            }
        }
        $this->run->registryComplete = true;
        // A type may be wider than its schema, never narrower: the wire schema judged the value before it is
        // built, so a value it admits must land in the type (`TypeSoundness`).
        $this->soundness->writes(array_map(strval(...), array_keys($analysedClasses)));
        foreach ($analysedClasses as $className => $schemaMetadata) {
            $this->run->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
            try {
                $analysedClasses[$className] = $this->soundness->widened(className: $className, metadata: $schemaMetadata);
            } finally {
                $this->run->constraintSourceFile = null;
            }
        }

        return $analysedClasses;
    }

    /**
     * Renders every analysed class, with the classes its mode writes beside it, into the pending files.
     *
     * @param array<string, SchemaMetadata> $analysedClasses in rendering order
     * @param array<string, string> $files absolute path => file contents
     * @param array<string, true> $classes
     * @return array{count: int, traitPlacements: array<string, array<string, string>>} the files queued, and trait => namespace => output directory of a DTO using it
     */
    private function queueDtoClasses(array $analysedClasses, array &$files, array &$classes): array
    {
        $generatedCount = 0;
        /** @var array<string, array<string, string>> $traitPlacements trait => namespace => output directory of a DTO using it */
        $traitPlacements = [];
        foreach ($analysedClasses as $className => $schemaMetadata) {
            $this->run->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
            try {
                $this->warnAboutUnhydratableUnionProperties($className, $schemaMetadata['properties']);
                $namespace = $this->run->schemaNamespaces[$className] ?? $this->run->baseNamespace;
                $outputDirectory = $this->run->schemaOutputDirectories[$className] ?? $this->run->baseOutputDirectory;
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
                $this->run->constraintSourceFile = null;
            }
            $filePath = rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $className . '.php';
            $this->queueGeneratedClass(
                namespace: $namespace,
                className: $className,
                filePath: $filePath,
                content: $classCode,
                files: $files,
                classes: $classes,
            );
            $generatedCount++;

            // A mode may write classes beside the DTO: Laravel's FormRequest is the first-party entry
            // point for an INCOMING payload, so the application type-hints it and gets a validated,
            // typed object without writing anything.
            foreach ($this->modeEmitter->companions($namespace, $className) as $companionName => $companionCode) {
                $this->run->companionClasses[ltrim(trim($namespace, '\\') . '\\' . $companionName, '\\')] = ltrim(trim($namespace, '\\') . '\\' . $className, '\\');
                $this->queueGeneratedClass(
                    namespace: $namespace,
                    className: $companionName,
                    filePath: rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $companionName . '.php',
                    content: $companionCode,
                    files: $files,
                    classes: $classes,
                );
                $generatedCount++;
            }

            $this->warnAboutUnionBodyWithoutEntryPoint($className);
        }

        return ['count' => $generatedCount, 'traitPlacements' => $traitPlacements];
    }

    /**
     * @param array<string, string> $files absolute path => file contents
     * @param array<string, true> $classes
     * @return int the files queued
     */
    private function queueEnums(array &$files, array &$classes): int
    {
        $generatedCount = 0;
        foreach ($this->run->enumSchemas as $enumName => $enumDefinition) {
            $namespace = $this->run->enumNamespaces[$enumName] ?? $this->run->baseNamespace;
            $outputDirectory = $this->run->enumOutputDirectories[$enumName] ?? $this->run->baseOutputDirectory;
            $enumCode = $this->enums->renderEnum(
                namespace: $namespace,
                enumName: $enumName,
                backingType: $enumDefinition['type'],
                values: $enumDefinition['values'],
                caseNames: $enumDefinition['caseNames'],
                descriptions: $enumDefinition['descriptions'],
            );
            $filePath = rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $enumName . '.php';
            $this->queueGeneratedClass(
                namespace: $namespace,
                className: $enumName,
                filePath: $filePath,
                content: $enumCode,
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
     * @param array<string, string> $files absolute path => file contents
     * @param array<string, true> $classes
     * @return list<string> the wire validator copies this run retires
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
                $fqcn = strtolower(trim($namespace, '\\') . '\\' . $traitName);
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
                    namespace: $namespace,
                    className: $traitName,
                    filePath: rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $traitName . '.php',
                    content: $this->modeEmitter->renderTrait(traitName: $traitName, namespace: $namespace),
                    files: $files,
                    classes: $classes,
                );
            }
        }

        return $retired;
    }

    /**
     * @param array<string, string> $files
     * @param array<string, true> $classes
     */
    private function queueGeneratedClass(
        string $namespace,
        string $className,
        string $filePath,
        string $content,
        array &$files,
        array &$classes,
    ): void {
        // A file name has 255 bytes on every common file system. A longer class name — a long path, schema
        // or operationId — failed only when written, as "Cannot write generated file", naming no cause.
        if (strlen(basename($filePath)) > self::MAX_FILE_NAME_BYTES) {
            throw new RuntimeException(sprintf(
                'Class name %s… (%d characters) is too long for a file name: the limit is %d bytes with ".php". It comes from a schema name, an operationId or a path of the document; shorten it, or give the operation a shorter operationId.',
                substr($className, 0, 60),
                strlen($className),
                self::MAX_FILE_NAME_BYTES,
            ));
        }
        $fqcn = strtolower(trim($namespace, '\\') . '\\' . $className);
        if (array_key_exists($filePath, $files) || array_key_exists($fqcn, $classes)) {
            throw new RuntimeException(sprintf('Generated class/output collision for %s at %s.', $className, $filePath));
        }
        $classes[$fqcn] = true;
        $files[$filePath] = $content;
        $this->run->declaredClassFiles[$filePath] = ltrim(trim($namespace, '\\') . '\\' . $className, '\\');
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
     * Reports a directory whose DTOs were generated in another mode and are about to be replaced.
     *
     * Schemas shared through `--ref` land in one directory for every spec that references them, so
     * generating one spec in a new mode rewrote them under the specs still generated in the old one,
     * and those broke at runtime (a runtime DTO passing `UnsetValue` to a Symfony one) with nothing
     * said at generation time. The modes cannot share such a directory; this names the clash.
     *
     * @param array<string, string> $files
     */
    private function warnAboutReplacedModes(array $files): void
    {
        $reported = [];
        foreach ($files as $path => $content) {
            $directory = dirname($path);
            if (array_key_exists($directory, $reported) || !is_file($path)) {
                continue;
            }
            $existing = file_get_contents($path);
            $previousMode = is_string($existing) ? self::generatedModeOf($existing) : null;
            $nextMode = self::generatedModeOf($content);
            if ($previousMode === null || $nextMode === null || $previousMode === $nextMode) {
                continue;
            }
            $reported[$directory] = true;
            $this->run->warn(sprintf(
                '%s holds DTOs generated with --mode=%s; they are being replaced by %s ones. '
                . 'Every spec that shares this directory (e.g. through --ref) must be generated in one mode.',
                $directory,
                $previousMode,
                $nextMode,
            ));
        }
    }

    /**
     * The mode a generated DTO class was emitted in, read from what only that mode imports; null for
     * a file that says nothing mode-specific, an enum for instance.
     */
    private static function generatedModeOf(string $source): ?string
    {
        if (!str_contains($source, 'auto-generated from an OpenAPI schema')) {
            return null;
        }

        return match (true) {
            str_contains($source, 'GeneratedDtoInterface;') => GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
            str_contains($source, 'use Spatie\LaravelData\\') => GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA,
            str_contains($source, 'use Illuminate\\') => GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL,
            str_contains($source, 'use Yiisoft\\') => GenerateDtoCommand::ATTRIBUTE_MODE_YII3,
            // A prefix, not the alias: beside a schema named `Assert` the constraints are imported one by one.
            str_contains($source, 'use Symfony\Component\Validator\Constraints') => GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY,
            default => null,
        };
    }

    /**
     * With `--traits-directory`, the DTOs import the traits from there — but a run without it wrote a copy
     * next to the DTOs of every namespace, and the copies in a `--ref` target stay behind: only
     * `--directory` is regenerated whole. Unused, they still declare the trait in the namespace, and read
     * like code that runs. Named here, for the application to delete.
     *
     * @param array<string, string> $files
     */
    private function warnAboutStaleTraitCopies(array $files): void
    {
        if ($this->config->traitsPlacement === null) {
            return;
        }
        $publisher = new GeneratedFilePublisher();
        $directories = [];
        foreach (array_keys($files) as $path) {
            $directory = dirname($path);
            // Asked only of directories that exist: `isWithin()` stats the directory, and a missing one warns.
            $within = static fn(string $root): bool => is_dir($root) && $publisher->isWithin(path: $directory, directory: $root);
            if (is_dir($directory) && !$within($this->run->baseOutputDirectory) && !$within($this->config->traitsPlacement['directory'])) {
                $directories[$directory] = true;
            }
        }
        foreach (array_keys($directories) as $directory) {
            $copies = [glob($directory . '/OpenApi*Validation.php'), glob($directory . '/OpenApi*WireFormat.php')];
            foreach (array_merge(...array_filter($copies, is_array(...))) as $copy) {
                $source = file_get_contents($copy);
                if (
                    array_key_exists($copy, $files)
                    || !is_string($source)
                    || !str_contains($source, 'auto-generated from an OpenAPI schema')
                    || preg_match('/^trait OpenApi\w+$/m', $source) !== 1
                ) {
                    continue;
                }
                $this->run->warn(sprintf(
                    '%s is a copy of a shared trait left by a run without --traits-directory: the DTOs next to it '
                    . 'use the one in %s now. Delete the copy.',
                    $copy,
                    $this->config->traitsPlacement['directory'],
                ));
            }
        }
    }

    /**
     * Every generated file — class, enum, interface, trait, FormRequest — with the generator's version in
     * its header, unless `--no-generator-version` asked for none. One place for all of them, after the last
     * one is rendered: a file kind added later carries the line without knowing of it.
     *
     * @param array<string, string> $files
     * @return array<string, string>
     */
    private function withGeneratorVersion(array $files): array
    {
        $version = $this->config->generatorVersion;
        if ($version === null) {
            return $files;
        }

        return array_map($version->stamp(...), $files);
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $ownedDirectories
     */
    private function publishGeneratedFiles(array $files, array $ownedDirectories): void
    {
        $this->warnAboutReplacedModes($files);
        // Document text in a literal or a comment keeps its value, never a character that changes
        // what a reviewer of the file sees (a bidirectional control, a NUL that makes git call it binary).
        foreach ($files as $path => $content) {
            if (str_ends_with($path, '.php')) {
                $files[$path] = EmittedTextSafety::apply($content);
            }
        }
        if (!$this->deferOutputPublication) {
            (new GeneratedFilePublisher())->publish(
                files: $files,
                ownedDirectories: $ownedDirectories,
                inputFiles: $this->run->inputDocuments(),
                checksParse: self::parsesTheOutput($this->capabilities),
            );
            return;
        }
        foreach ($files as $path => $content) {
            if (array_key_exists($path, $this->run->pendingOutputFiles)) {
                throw new RuntimeException(sprintf('Generated output file collision: %s', $path));
            }
            $this->run->pendingOutputFiles[$path] = $content;
        }
        $this->run->ownedOutputDirectories = [...$this->run->ownedOutputDirectories, ...$ownedDirectories];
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
        $this->run->documentSelfUri = is_string($self) && $self !== '' ? rtrim($self, '#') : null;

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

    /**
     * Reports a schema whose CLASS NAME is one the emitted code already uses for a library class.
     *
     * The generator carries a PHP type as a short name — `UploadedFile` is what `format: binary`
     * resolves to, `DateTimeImmutable` what `format: date-time` does — so a component schema of that
     * name is, from there on, indistinguishable from the library class. What the emitted file then does
     * depends on where the name lands, and none of it is what the document asked for:
     *
     *     the file DECLARING it     `use X;` beside `class X` is a fatal — the file never loads
     *     any SIBLING file          the import wins over the same-namespace class, so the property is
     *                               typed with the library's class and its payload is a TypeError
     *     a resolved TYPE           `format: binary` and a `$ref` to a schema named UploadedFile
     *                               produce the same string, so the property is treated as an upload
     *
     * Only the first two are fixable from the import list, and laravel-data mode does exactly that
     * (`libraryClassRef()`). The third is not: it would take a type representation that keeps a
     * class's namespace all the way through, which this generator does not have. So the collision
     * stops generation at BUILD time (a warning until 5.3.14, over files that never loaded) instead of
     * surfacing as a fatal or a wrong type at request time.
     */
    private function refuseClassNamesTheEmittedCodeAlsoUses(): void
    {
        // Looked up case-insensitively, as PHP resolves class names: the schema `stdClass` is generated
        // as class `StdClass`, which a case-sensitive lookup never matched against `use stdClass;`.
        $reserved = array_change_key_case($this->classNamesTheEmittedCodeAlsoUses());

        foreach ([...array_keys($this->run->dtoSchemas), ...array_keys($this->run->enumSchemas)] as $generatedClass) {
            $usedFor = $reserved[strtolower($generatedClass)] ?? null;
            if ($usedFor === null) {
                continue;
            }

            // Refused since 5.3.14, warned before: no spelling saves such a file — the class that declares
            // the name beside its import never loads, and a property typed by it is the library's class.
            throw new RuntimeException(sprintf(
                'Schema "%s" is generated as class %s, which is also %s in %s mode. The emitted code '
                    . 'cannot tell the two apart — rename the schema, or move it to a namespace of its '
                    . 'own with --ref-namespace. Nothing was generated.',
                $generatedClass,
                $generatedClass,
                $usedFor,
                $this->config->mode,
            ));
        }
    }

    /**
     * The short names {@see refuseClassNamesTheEmittedCodeAlsoUses()} knows in advance, with what the
     * emitted code uses each for. What a mode's file imports beyond these is found in the rendered files
     * themselves, by {@see warnAboutImportsShadowingGeneratedClasses()}.
     *
     * @return array<string, string>
     */
    private function classNamesTheEmittedCodeAlsoUses(): array
    {
        // Keyed by the short name a document must not take, valued by what the emitted code uses it for.
        // Two are shared by every mode because they are what a schema KEYWORD resolves to; the rest are
        // the classes a mode's own emitted file imports.
        $reserved = [
            'DateTimeImmutable' => 'the type `format: date-time` and `format: date` resolve to',
            'UploadedFile' => 'the type `format: binary` resolves to',
        ];

        $byMode = [
            // runtime resolves its own imports against the document (`libraryClassRef()`), so a
            // schema named `GeneratedDtoInterface`, `JsonException`, `Stringable`, `Closure` or
            // `RuntimeException` is spelled `\Foo` in the emitted file and needs no warning.
            //
            // `UnsetValue` is the exception, and not because of the emitter: DtoDeserializer
            // recognises the sentinel by SHORT name (`str_ends_with($typeName, '\UnsetValue')`),
            // deliberately, so that a sentinel copied into the user's own namespace by
            // `--runtime-services-namespace` is still recognised. A document schema of that name falls
            // under the same test and is skipped instead of hydrated, whatever the emitted file says.
            GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME => [
                'UnsetValue' => 'the sentinel every optional property defaults to, which the '
                    . 'deserializer recognises by short name',
            ],
            // Symfony writes every library class out in full, and the rendered file imports it only under a
            // name no class of the document owns — the `Assert` alias included, whose constraints are then
            // imported one by one. So a schema named `Context` or `Assert` loads, as in runtime mode.
            GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => [],
            // Laravel names every library class in full as well — `Rule`, `stdClass`, the `Validator`
            // withValidator() takes, the `FormRequest` base — and imports each only when the document
            // owns no class of that name, so such a schema loads.
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => [],
            // laravel-data resolves its own imports against the document (`libraryClassRef()`),
            // so only the two shared type names are left to warn about there.
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => [],
            // yii3 resolves its own imports against the document too, since 2.15.2: every framework
            // short name its renderer writes goes through `yii3Lib()`, and `yii3SortedImports()` drops
            // the import the document's class would collide with. Both ask `namespaceDeclaresClass()`,
            // so the body and the import list cannot disagree.
            //
            // `DateTimeImmutable` is not in reach of that and stays in the shared list above: the type
            // a `format: date-time` resolves to is produced by the mode-neutral type mapper, which does
            // not know the namespace, so a schema of that name silently TYPES the property as its own
            // class. Runtime mode has the same gap for the same reason.
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => [],
        ];

        return [...$reserved, ...$byMode[$this->config->mode] ?? []];
    }

    /**
     * Reports a generated class whose short name a generated file imports from somewhere else.
     *
     * The list in {@see classNamesTheEmittedCodeAlsoUses()} is kept by hand, and it fell behind what
     * the modes actually import — `Context` for a date-time in Symfony, `JsonSerializable` in Laravel,
     * `stdClass` and `Rule` in laravel-data and yii3. Each of those was a file that fatals on load
     * behind a run that reported success. Read from the rendered files, the check cannot fall behind:
     * an import whose short name is a class generated into the same namespace is either the class's own
     * file, a fatal, or a sibling whose type silently becomes the library's class.
     *
     * @param array<string, string> $files absolute path => contents, as about to be published
     */
    private function warnAboutImportsShadowingGeneratedClasses(array $files): void
    {
        $generated = [];
        foreach (array_keys($this->run->dtoSchemas) as $className) {
            $generated[strtolower(trim(($this->run->schemaNamespaces[$className] ?? $this->run->baseNamespace) . '\\' . $className, '\\'))] = $className;
        }
        foreach (array_keys($this->run->enumSchemas) as $enumName) {
            $generated[strtolower(trim(($this->run->enumNamespaces[$enumName] ?? $this->run->baseNamespace) . '\\' . $enumName, '\\'))] = $enumName;
        }
        $alreadyListed = array_change_key_case($this->classNamesTheEmittedCodeAlsoUses());

        $reported = [];
        foreach ($files as $path => $contents) {
            if (preg_match('/^namespace ([^;\s]+);$/m', $contents, $namespaceMatch) !== 1) {
                continue;
            }
            // A generated trait names no class of the document, so its imports shadow nothing it means.
            if (in_array(basename($path, '.php'), self::GENERATED_TRAIT_NAMES, true)) {
                continue;
            }
            preg_match_all('/^use ([A-Za-z0-9_\\\]+)(?: as ([A-Za-z0-9_]+))?;$/m', $contents, $imports, PREG_SET_ORDER);
            foreach ($imports as $import) {
                $imported = ltrim($import[1], '\\');
                $alias = ($import[2] ?? '') !== '' ? $import[2] : substr((string)strrchr('\\' . $imported, '\\'), 1);
                $shadowed = strtolower($namespaceMatch[1] . '\\' . $alias);
                $className = $generated[$shadowed] ?? null;
                if (
                    $className === null
                    || strtolower($imported) === $shadowed
                    || array_key_exists(strtolower($className), $alreadyListed)
                    || array_key_exists($shadowed, $reported)
                ) {
                    continue;
                }
                $reported[$shadowed] = true;

                $this->run->warn(sprintf(
                    'Schema "%s" is generated as class %s, which %s also imports as %s in %s mode. The '
                        . 'emitted code cannot tell the two apart — rename the schema, or move it to a '
                        . 'namespace of its own with --ref-namespace.',
                    $this->run->componentNames[$className] ?? $className,
                    $className,
                    basename($path),
                    $imported,
                    $this->config->mode,
                ));
            }
        }
    }

    /**
     * Reports a request body that is an undiscriminated union with no entry point in this mode. Runtime
     * reaches such a body through the union's `OPENAPI_UNION_CONSTRAINTS`, laravel through the generated
     * `<Union>FormRequest` (`laravelUnionBodyMembers()`); the other framework modes generate DTOs only,
     * and the README recipe each gives ("A body that is a union …") tries the payload against the
     * members the interface names in `OPENAPI_UNION_MEMBERS`. Neither exists when a member
     * is not a plain class (`oneOf: [$ref Circle, $ref Pet]`, `Pet` itself a discriminated union): the
     * interface is all there is, and nothing validates or builds the payload.
     *
     * Symfony is told even with the member list: the serializer cannot build an interface, so under
     * `#[MapRequestPayload]` every payload is a 500 until the application tries the members itself.
     */
    private function warnAboutUnionBodyWithoutEntryPoint(string $className): void
    {
        if (!array_key_exists($className, $this->run->requestPayloadClasses) || !$this->inheritance->rendersAsUnionInterface($className)) {
            return;
        }

        // Runtime always has one since 5.0: the interface names every class the value can be built as
        // (`RuntimeEmitter::runtimeUnionInterfaceBuildableMembers()`) where it names no plain member list.
        $hasMemberList = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
            || $this->parts->undiscriminatedUnionMemberList($className, $this->parts->unionInterfaceMembers($className)) !== null;
        $recipe = match ($this->config->mode) {
            GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME => null,
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => 'README.yii3.md, "A body that is a union"',
            // Reached only with --no-laravel-form-request: the generated FormRequest is the entry point otherwise.
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => 'README.laravel.md, "One FormRequest base class instead of the generated ones"',
            default => sprintf('README.%s.md, "A body that is a union without a discriminator"', $this->config->mode),
        };

        $warning = null;
        if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL && $this->config->laravelFormRequest) {
            if ($this->unions->laravelUnionBodyMembers($className) === null) {
                $warning = sprintf(
                    'The request body %s is an undiscriminated union whose members are not all plain classes: %s mode '
                        . 'generates no entry point for it (no %sFormRequest), so nothing validates or builds the payload. '
                        . 'Add a discriminator, or make every member an object schema.',
                    $className,
                    $this->config->mode,
                    $className,
                );
            }
        } elseif (!$hasMemberList) {
            $warning = sprintf(
                'The request body %s is an undiscriminated union whose members are not all plain classes: %s mode '
                    . 'generates no entry point for it (no %s), so nothing validates or builds the payload%s. '
                    . 'Add a discriminator, or make every member an object schema.',
                $className,
                $this->config->mode,
                $recipe === null ? 'OPENAPI_UNION_CONSTRAINTS' : 'OPENAPI_UNION_MEMBERS',
                $recipe === null ? '' : ' — the recipe (' . $recipe . ') has no members to try',
            );
        } elseif ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY) {
            $warning = sprintf(
                'The request body %s is an undiscriminated union: the Symfony serializer cannot build the '
                    . 'interface, so #[MapRequestPayload] answers every payload with a 500. Try the members in '
                    . '%s::OPENAPI_UNION_MEMBERS yourself (%s), or add a discriminator.',
                $className,
                $className,
                $recipe,
            );
        }
        if ($warning !== null) {
            $this->run->warnOnce($warning);
        }
    }

    /**
     * laravel-data and the yii3 hydrator fill every declared property from a request, a `readOnly` one
     * included, so a client can set `id` or `role` there. The class stays one class — it is the response
     * too — and the fix is the application's: drop `OPENAPI_READ_ONLY` before hydration (README recipe).
     * Named for every class a request payload reaches, nested ones included.
     */
    private function warnAboutHydratedReadOnlyProperties(): void
    {
        $readme = match ($this->config->mode) {
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => 'README.laravel-data.md',
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => 'README.yii3.md',
            default => null,
        };
        if ($readme === null) {
            return;
        }

        $queue = array_keys($this->run->requestPayloadClasses);
        $seen = array_fill_keys($queue, true);
        while ($queue !== []) {
            $className = array_pop($queue);
            $readOnly = [];
            foreach ($this->types->getSchemaProperties($className) as $property) {
                if (($property['readOnly'] ?? false) === true) {
                    $readOnly[] = $property['openApiName'];
                }
                foreach ($this->emission->generatedClassesNamedByType($property['type']) as $nested) {
                    if (!array_key_exists($nested, $seen) && array_key_exists($nested, $this->run->dtoSchemas)) {
                        $seen[$nested] = true;
                        $queue[] = $nested;
                    }
                }
            }
            if ($readOnly !== []) {
                $this->run->warnOnce(sprintf(
                    '%s reaches a request, and its readOnly %s %s still filled from the client there; drop %s::OPENAPI_READ_ONLY before hydration (%s, "readOnly fields in a request").',
                    $className,
                    count($readOnly) === 1 ? 'property' : 'properties',
                    implode(', ', array_map(static fn(string $name): string => '"' . $name . '"', $readOnly)) . (count($readOnly) === 1 ? ' is' : ' are'),
                    $className,
                    $readme,
                ));
            }
        }
    }

    /**
     * Reports a request body that is a union of a class and a value — `oneOf: [$ref Circle, {type:
     * string}]`, written in the body or as a component it `$ref`s. Such a union is a value alias: no
     * class stands for it in any mode, so there is no payload class, input class or DTO to
     * type-hint, and generation used to report success with only `Circle` written. A union of classes
     * gets an interface instead (`warnAboutUnionBodyWithoutEntryPoint()`), and a plain value body — a
     * string, a list — is not a union of a class and a value.
     */
    private function warnAboutValueUnionBodies(): void
    {
        $prefix = '#/components/schemas/';
        foreach ($this->run->valueRequestBodies as $body) {
            $schema = $body['schema'];
            $component = null;
            $bodyRef = $schema['$ref'] ?? null;
            if (is_string($bodyRef)) {
                if (!str_starts_with($bodyRef, $prefix)) {
                    continue;
                }
                $component = SchemaNames::schemaClassName(substr($bodyRef, strlen($prefix)));
                $schema = $this->run->dtoSchemas[$component] ?? null;
                if (!is_array($schema) || !$this->registry->isScalarAliasSchema($schema)) {
                    continue;
                }
            }
            $members = $this->valueUnionBodyMembers($schema);
            if ($members === null) {
                continue;
            }

            $entryPoint = match ($this->config->mode) {
                GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => $this->config->laravelFormRequest ? 'FormRequest' : 'DTO',
                GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => 'DTO',
                GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => 'payload class',
                GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => 'input class',
                default => 'DTO',
            };
            $warning = sprintf(
                'The request body of %s%s is a union of a class and a value (%s): %s mode generates no %s for it, '
                    . 'so nothing validates or builds the payload%s. Make the body an object schema, or wrap the '
                    . 'value in a property.',
                $body['operation'],
                $component === null ? '' : ' (' . $component . ')',
                implode('|', $members),
                $this->config->mode,
                $entryPoint,
                $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
                    ? ' — DtoDeserializer::deserializeValue() over the decoded body with the PHP union type checks the member types only'
                    : '',
            );
            $this->run->warnOnce($warning);
        }
    }

    /**
     * The members of a `oneOf` / `anyOf` body that holds a class beside a value — the class names and the
     * value types, in document order — or null for any other body.
     *
     * @param array<mixed> $schema
     * @return list<string>|null
     */
    private function valueUnionBodyMembers(array $schema): ?array
    {
        $keywords = array_values(array_intersect(['oneOf', 'anyOf'], array_keys($schema)));
        $branches = count($keywords) === 1 ? $schema[$keywords[0]] : null;
        if (!is_array($branches) || $branches === []) {
            return null;
        }
        $prefix = '#/components/schemas/';
        $members = [];
        $classes = 0;
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return null;
            }
            $ref = $branch['$ref'] ?? null;
            if (is_string($ref) && str_starts_with($ref, $prefix)) {
                $class = SchemaNames::schemaClassName(substr($ref, strlen($prefix)));
                $target = $this->run->dtoSchemas[$class] ?? null;
                if (is_array($target) && !$this->registry->isScalarAliasSchema($target) && !$this->registry->isArrayAliasComponent($target)) {
                    $classes++;
                }
                $members[] = $class;
                continue;
            }
            $type = $branch['type'] ?? null;
            if ($type === 'object' && is_array($branch['properties'] ?? null) && $branch['properties'] !== []) {
                $classes++;
                $members[] = 'object';
                continue;
            }
            $members[] = is_string($type) ? $type : (is_array($type) ? implode('|', array_map(strval(...), $type)) : 'value');
        }

        return $classes > 0 && $classes < count($branches) ? $members : null;
    }

    /**
     * Reports a property whose schema is a union of OBJECTS with no `discriminator`.
     *
     * Such a union is emitted as an interface its members implement, and the framework modes cannot turn a
     * payload back into one of them: the document does not say which member a given object is, and their
     * hydrators build a DECLARED type, which an interface is not. Each of them fails on a payload the
     * document allows, differently and late — measured:
     *
     *     symfony       NotNormalizableValueException: … must be one of "Shape" ("array" given)
     *     laravel       Error: Call to undefined method Shape::fromValidated()
     *     laravel-data  TypeError: Argument #1 ($shape) must be of type Shape, array given
     *
     * Runtime mode is not warned: the owner's `getConstraints()` names the members as branches, and
     * `DtoDeserializer` builds the payload into the member it matches, as it does for an inline
     * `Olive|Teal` — the first under `anyOf`, the only one under `oneOf`. It used to refuse every payload
     * with `Unsupported type: Shape`. Nor is symfony mode since 2.15.155: it holds such a property, list
     * item or map value as the decoded object, checked against the members by the callback
     * (`SymfonyEmitter::symfonyWithUndiscriminatedUnionsHeldDecoded()`).
     *
     * A 500 at request time for a shape the generator could see at build time is the actual defect, so it
     * is named here instead. Generation still succeeds: the interface and its members are useful as types,
     * and a document may reference the union only in a response, which never gets hydrated.
     *
     * The remedy is in the document — add a `discriminator` — and then every mode resolves it: runtime and
     * laravel switch on the mapping in generated hydration, Symfony uses the serializer's discriminator
     * map, and laravel-data gets an abstract `Data` base with `morph()`.
     *
     * @param array<int, SchemaProperty> $properties
     */
    private function warnAboutUnhydratableUnionProperties(string $className, array $properties): void
    {
        if (in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME, GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY], true)) {
            return;
        }
        foreach ($properties as $property) {
            $target = $this->unions->undiscriminatedUnionTypeOf($property);
            if ($target === null) {
                continue;
            }

            $warning = sprintf(
                'Property "%s" of %s refers to %s, an undiscriminated %s union: this mode cannot hydrate a '
                    . 'payload into it (runtime mode can). Add a discriminator to %s, or type the property as one member.',
                $property['openApiName'],
                $className,
                $target['class'],
                $target['keyword'],
                $target['class'],
            );

            $this->run->warnOnce($warning);
        }
    }

    /**
     * Gives each request body that names no class of its own to the class actually generated for it:
     * a `$ref` followed through alias components (a chain of them, one in another file, one that
     * points back), and a single-reference `allOf` / `oneOf` / `anyOf` unwrapped.
     *
     * A body declared under a form or multipart type that cannot be pinned to ONE class — a union of
     * several, a reference that leads nowhere generated — takes the JSON-only mark off every class it
     * may arrive as, and when even those are unknown, off every class of its document: wrongly refusing
     * a request the document allows breaks valid traffic, while a missing mark only keeps the permissive
     * lookup every class had before the mark existed. A JSON body needs no such care: it adds only a JSON
     * type, which cannot make a class look JSON-only that is not.
     *
     * A body naming a union component arrives as one of its members, never as the abstract base or
     * the interface generated for the union itself, which nothing can deserialize — so the members
     * are what its media type is attributed to.
     *
     * A body `$ref` into another file names that class as the operation's payload, as a local one does
     * — when this run owns the class. A class generated into a place several documents share — a
     * `--ref` target, the `common` convention — is written by every run that reaches it, so what it is
     * as a payload (a FormRequest, `#[FromBody]`, the root-array check, the media-type mark) is decided
     * by its OWN document's operations alone, read off that document (`ownRequestBodiesOf()`), in
     * every run: the run of its document and a run that references it write the same file. An operation
     * of this document posting such a class uses it as its own document reads it, and is reported when
     * that document never receives it as a body, or not under this media type.
     */
    private function attributeReferencedRequestBodies(): void
    {
        $sharedDocuments = [];
        foreach (array_keys($this->run->dtoSchemas) as $className) {
            $sourceFile = $this->run->schemaSourceFiles[$className] ?? null;
            if ($sourceFile !== null && $this->placement->isGeneratedIntoASharedPlace($className)) {
                $sharedDocuments[$sourceFile] = true;
            }
        }

        $payloads = [];
        foreach (array_keys($this->run->requestPayloadClasses) as $className) {
            if ($this->requestBodyOwnerDocument($className) === $this->run->rootSpecFile) {
                $payloads[$className] = true;
            }
        }
        $bodies = $this->run->referencedRequestBodies;
        foreach (array_keys($sharedDocuments) as $document) {
            $own = $this->ownRequestBodiesOf($document);
            foreach ($own['payloads'] as $className) {
                if ($this->requestBodyOwnerDocument($className) === $document) {
                    $payloads[$className] = true;
                }
            }
            $bodies = [...$bodies, ...$own['bodies']];
        }

        $uncertain = [];
        $unmarkedDocuments = [];
        $foreignBodies = [];
        foreach ($bodies as $body) {
            $mediaType = $body['mediaType'];
            $document = $body['document'];
            $wrapped = $this->singleReferenceOfBody($body['schema']);
            $classNames = $wrapped === null
                ? null
                : $this->requestBodyArrivalClasses(ref: $wrapped, sourceFile: $body['sourceFile']);
            if ($classNames !== null) {
                foreach ($classNames as $className) {
                    if ($this->requestBodyOwnerDocument($className) === $document) {
                        $this->operations->recordRequestBodyMediaType(className: $className, mediaType: $mediaType);
                    }
                }
                $directRef = $body['schema']['$ref'] ?? null;
                if ($body['namesPayload'] && is_string($directRef) && !str_starts_with($this->documents->stripDocumentSelfPrefix($directRef), '#')) {
                    $named = $classNames[0];
                    if ($this->requestBodyOwnerDocument($named) === $document) {
                        $payloads[$named] = true;
                    } else {
                        $foreignBodies[] = ['operation' => $body['operation'], 'className' => $named, 'mediaType' => $mediaType];
                    }
                }
                continue;
            }
            if (OperationSchemas::isJsonMediaTypeName($mediaType)) {
                continue;
            }
            foreach ($this->composedReferencesOfBody($body['schema']) as $reference) {
                $candidates = $this->requestBodyArrivalClasses(ref: $reference, sourceFile: $body['sourceFile']);
                if ($candidates === null) {
                    $unmarkedDocuments[(string)$document] = true;

                    break;
                }
                foreach ($candidates as $candidate) {
                    if ($this->requestBodyOwnerDocument($candidate) === $document) {
                        $uncertain[$candidate] = true;
                    }
                }
            }
        }

        $attributed = [];
        foreach ($this->run->requestBodyMediaTypes as $className => $mediaTypes) {
            $owner = (string)$this->requestBodyOwnerDocument($className);
            if (!array_key_exists($className, $uncertain) && !array_key_exists($owner, $unmarkedDocuments)) {
                $attributed[$className] = $mediaTypes;
            }
        }
        $this->run->requestBodyMediaTypes = $attributed;
        $this->run->requestPayloadClasses = $payloads;

        foreach ($foreignBodies as $foreign) {
            $this->warnAboutForeignRequestBody(
                operation: $foreign['operation'],
                className: $foreign['className'],
                mediaType: $foreign['mediaType'],
            );
        }
    }

    /**
     * Reports an operation whose body is a class of another document that its own document does not
     * receive as a body under this media type: the class is written as that document reads it, so
     * nothing makes it this operation's payload (no FormRequest, no `#[FromBody]`, no media-type mark).
     */
    private function warnAboutForeignRequestBody(string $operation, string $className, string $mediaType): void
    {
        $mediaTypes = $this->run->requestBodyMediaTypes[$className] ?? [];
        $isPayload = array_key_exists($className, $this->run->requestPayloadClasses);
        if ($isPayload && ($mediaTypes === [] || in_array($mediaType, $mediaTypes, true))) {
            return;
        }

        $document = basename((string)$this->requestBodyOwnerDocument($className));
        $warning = sprintf(
            'The request body of %s is %s, a class of %s that %s: the class is shared, and is written as its '
                . 'own document reads it, so %s mode treats it as no request payload of %s. Declare the body '
                . 'in %s too, or give the operation a schema of its own.',
            $operation,
            $className,
            $document,
            $isPayload
                ? sprintf('its operations receive as %s only, not as %s', implode(', ', $mediaTypes), $mediaType)
                : 'no operation of that document receives as a body',
            $this->config->mode,
            $operation,
            $document,
        );
        $this->run->warnOnce($warning);
    }

    /**
     * The document whose operations decide what a class is as a request body: its own document when
     * it is generated into a place other runs write too, this run's root document otherwise.
     */
    private function requestBodyOwnerDocument(string $className): ?string
    {
        return $this->placement->isGeneratedIntoASharedPlace($className)
            ? $this->run->schemaSourceFiles[$className] ?? null
            : $this->run->rootSpecFile;
    }

    /**
     * The request bodies a document's OWN operations receive, read off the document as written — what
     * the run of that document records for them in `extractInlineRequestSchemas()`: each class a body
     * `$ref`s locally as a payload, and each body that names no class of its own with its media type,
     * for `attributeReferencedRequestBodies()` to attribute. An inline object body is a class of that
     * run alone, and is left out.
     *
     * @return array{payloads: list<string>, bodies: list<array{schema: array<mixed>, mediaType: string, sourceFile: string|null, operation: string, document: string|null, namesPayload: bool}>}
     */
    private function ownRequestBodiesOf(string $document): array
    {
        $openApi = $this->run->preparedDocuments[$document] ?? null;
        if (!is_array($openApi)) {
            return ['payloads' => [], 'bodies' => []];
        }

        $payloads = [];
        $bodies = [];
        foreach ($this->operations->collectPathItems($openApi) as $path => $pathItem) {
            foreach ($pathItem as $method => $operation) {
                if (!is_string($method) || !OperationSchemas::isHttpMethod($method) || !is_array($operation)) {
                    continue;
                }

                $requestBody = $this->operations->resolveComponentRef($operation['requestBody'] ?? null, 'requestBodies', $openApi);
                $bodySourceFile = $document;
                $attributionOnly = false;
                if (!is_array($requestBody)) {
                    $reached = $this->documents->resolveComponentAcrossFiles(
                        node: $operation['requestBody'] ?? null,
                        section: 'requestBodies',
                        openApi: $openApi,
                        sourceFile: $document,
                    );
                    if ($reached === null) {
                        continue;
                    }
                    [$requestBody, $bodySourceFile] = $reached;
                    $attributionOnly = true;
                }
                $content = is_array($requestBody['content'] ?? null) ? $requestBody['content'] : [];

                foreach ($content as $mediaType => $mediaTypeObject) {
                    $schemaSourceFile = $bodySourceFile;
                    $mediaTypeAttributionOnly = $attributionOnly;
                    $resolvedMediaType = $attributionOnly ? null : $this->operations->resolveComponentRef($mediaTypeObject, 'mediaTypes', $openApi);
                    if (!is_array($resolvedMediaType)) {
                        $reached = $this->documents->resolveComponentAcrossFiles(
                            node: $mediaTypeObject,
                            section: 'mediaTypes',
                            openApi: $openApi,
                            sourceFile: $bodySourceFile,
                        );
                        if ($reached === null) {
                            continue;
                        }
                        [$resolvedMediaType, $schemaSourceFile] = $reached;
                        $mediaTypeAttributionOnly = true;
                    }
                    $schema = $resolvedMediaType['schema'] ?? null;
                    if (!is_array($schema) || !is_string($mediaType) || $mediaType === '') {
                        continue;
                    }

                    $bodyRef = $schema['$ref'] ?? null;
                    $localName = is_string($bodyRef) ? SchemaNames::externalPointerSchemaName($bodyRef) : null;
                    if (!$mediaTypeAttributionOnly && $localName !== null) {
                        $payloads[] = SchemaNames::schemaClassName($localName);
                    }
                    if (is_string($bodyRef) || ($schema['type'] ?? null) !== 'object') {
                        $bodies[] = [
                            'schema' => $schema,
                            'mediaType' => $mediaType,
                            'sourceFile' => $schemaSourceFile,
                            'operation' => strtoupper($method) . ' ' . $path,
                            'document' => $document,
                            // Its own run names a payload by a local `$ref` alone, collected above.
                            'namesPayload' => false,
                        ];
                    }
                }
            }
        }

        return ['payloads' => $payloads, 'bodies' => $bodies];
    }

    /**
     * Every generated class a body `$ref` may arrive as: the class it names, and when that class is a
     * union (`oneOf` / `anyOf` with no properties of its own), each class its members name, at any
     * depth. Null when any of them cannot be found.
     *
     * @return list<string>|null
     */
    private function requestBodyArrivalClasses(string $ref, ?string $sourceFile): ?array
    {
        $classNames = [];
        $pending = [[$ref, $sourceFile]];
        while ($pending !== []) {
            [$nextRef, $nextSourceFile] = array_shift($pending);
            $target = $this->requestBodyTarget(ref: $nextRef, sourceFile: $nextSourceFile);
            if ($target === null) {
                return null;
            }
            if (in_array($target['className'], $classNames, true)) {
                continue;
            }
            $classNames[] = $target['className'];

            $definition = $target['definition'];
            if (array_key_exists('properties', $definition) || array_key_exists('allOf', $definition)) {
                continue;
            }
            foreach (['oneOf', 'anyOf'] as $keyword) {
                $members = $definition[$keyword] ?? null;
                if (!is_array($members)) {
                    continue;
                }
                foreach ($members as $member) {
                    $memberRef = is_array($member) ? ($member['$ref'] ?? null) : null;
                    if (is_string($memberRef)) {
                        $pending[] = [$memberRef, $target['sourceFile']];
                    }
                }
            }
        }

        return $classNames;
    }

    /**
     * The one `$ref` a body consists of: plain (whatever stands beside it, the class is still the one
     * it names), or wrapped in a single-member `allOf` / `oneOf` / `anyOf` with nothing but annotations
     * beside the wrapper. Null for any other shape.
     *
     * @param array<mixed> $schema
     */
    private function singleReferenceOfBody(array $schema): ?string
    {
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            return $ref;
        }

        $wrapper = null;
        foreach (array_keys($schema) as $keyword) {
            if (in_array($keyword, ['allOf', 'oneOf', 'anyOf'], true) && $wrapper === null) {
                $wrapper = $keyword;
                continue;
            }
            if (!in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true) && !str_starts_with((string)$keyword, 'x-')) {
                return null;
            }
        }
        $members = $wrapper === null ? null : $schema[$wrapper];
        if (!is_array($members) || count($members) !== 1 || !is_array($members[0] ?? null)) {
            return null;
        }

        return $this->singleReferenceOfBody($members[0]);
    }

    /**
     * Every `$ref` a body may arrive as: its own, and those of its `allOf` / `oneOf` / `anyOf` members
     * at any depth. A reference under a property names a nested value, not the body's class.
     *
     * @param array<mixed> $schema
     * @return list<string>
     */
    private function composedReferencesOfBody(array $schema): array
    {
        $references = [];
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $references[] = $ref;
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (!is_array($members)) {
                continue;
            }
            foreach ($members as $member) {
                if (is_array($member)) {
                    $references = [...$references, ...$this->composedReferencesOfBody($member)];
                }
            }
        }

        return $references;
    }

    /**
     * The generated class a body `$ref` arrives as, followed through every alias that gets no class
     * of its own: a local one (`isAliasComponent()`) and one that only points into another
     * file — with the definition it was generated from and the file that declares it, against which
     * that definition's own `$ref`s resolve. `$sourceFile` is the document the `$ref` is written in.
     * Null when the chain ends anywhere but at a registered component.
     *
     * @return array{className: string, definition: array<mixed>, sourceFile: string|null}|null
     */
    private function requestBodyTarget(string $ref, ?string $sourceFile): ?array
    {
        $prefix = '#/components/schemas/';
        // Bounded: a chain of aliases that loops back on itself names no class.
        for ($hop = 0; $hop < 64; ++$hop) {
            $ref = $this->documents->stripDocumentSelfPrefix($ref);
            if (!str_starts_with($ref, $prefix)) {
                $resolved = $this->documents->resolveExternalSchemaPointer(ref: $ref, currentSourceFile: $sourceFile);
                if ($resolved === null) {
                    return null;
                }
                [$sourceFile, $ref] = $resolved;
            }
            $schemaName = SchemaNames::externalPointerSchemaName($ref);
            if ($schemaName === null) {
                return null;
            }
            $definition = $sourceFile === null || $sourceFile === $this->run->rootSpecFile
                ? ($this->run->requestBodyComponents[$schemaName] ?? null)
                : ($this->documents->externalSchemasOf($sourceFile)[$schemaName] ?? null);
            if (!is_array($definition)) {
                return null;
            }

            $className = SchemaNames::schemaClassName($schemaName);
            $next = null;
            if ($this->shapes->isPureExternalSchemaAlias($definition)) {
                $next = $definition['$ref'];
            } elseif ($this->registry->isAliasComponent($definition)) {
                $next = $this->schemaClassifier->aliasTarget($definition);
            }
            if (!is_string($next)) {
                return array_key_exists($className, $this->run->dtoSchemas) || array_key_exists($className, $this->run->enumSchemas)
                    ? ['className' => $className, 'definition' => $definition, 'sourceFile' => $sourceFile]
                    : null;
            }
            $ref = $next;
        }

        return null;
    }

    /**
     * Refuses a class whose `required` names a property the class does not declare — its own list and
     * those of the `allOf` members it is built from, against the properties all of them declare.
     *
     * The class is generated without such a key, so it can never hold it: `toArray()` / the payload
     * view never writes it, and a response built from the class failed `field "x" is required` in every
     * mode that checks the built object, while the modes that read the raw body demanded it of every
     * request. Such a document is a mistake — usually a renamed or removed property — and generating
     * from it produced classes that could not satisfy their own schema. Until 2.15.167 it was a warning.
     *
     * Only a CLASS's own requirement counts. A `required` inside a union branch, an `if` / `then` /
     * `else` or a `dependentSchemas` subschema narrows which declared keys must be present; a union
     * class judges itself branch by branch and is not asked here, and a member may require what its
     * sibling members or the class around the union declare. An object that declares no property at
     * all is held whole, and keeps every key it requires.
     */
    private function assertRequiredNamesAreDeclared(): void
    {
        $declaredBesideMember = [];
        foreach ($this->run->dtoSchemas as $className => $schema) {
            $this->collectNamesDeclaredBesideUnionMembers(node: $schema, ownerClass: $className, declared: $declaredBesideMember, depth: 0);
        }
        $problems = [];
        foreach ($this->run->dtoSchemas as $className => $schema) {
            // An object that declares no property at all — `{type: object, required: [kind]}` — holds the
            // value whole, as a free-form object does, so the keys it requires are kept.
            $declared = $this->parts->requiredAndDeclaredNamesOfClass(schema: $schema, sourceClass: $className, depth: 0)['declared'];
            if ($declared === []) {
                continue;
            }
            $names = array_values(array_diff(
                $this->parts->undeclaredRequiredNamesOfClass(schema: $schema, sourceClass: $className),
                $declaredBesideMember[$className] ?? [],
                $declaredBesideMember[$this->requiredDeclaredSignature(schema: $schema, sourceClass: $className)] ?? [],
            ));
            if ($names === []) {
                continue;
            }
            $problems[] = sprintf(
                '- schema "%s" (class %s) in %s: %s',
                $this->run->componentNames[$className] ?? $className,
                $className,
                $this->shapes->getSchemaSourceFile($className) ?? 'the in-memory document',
                implode(separator: ', ', array: array_map(
                    // A name spelled with a lookalike letter of a declared one is said to be that: the
                    // message alone shows two identical words.
                    callback: static function (string $name) use ($declared): string {
                        $like = ConfusableNames::lookalikeOf($name, $declared);
                        if ($like === null) {
                            return '"' . $name . '"';
                        }
                        $letters = ConfusableNames::lookalikeLetters($name) !== '' ? ConfusableNames::lookalikeLetters($name) : ConfusableNames::lookalikeLetters($like);

                        return sprintf('"%s" (reads like the declared "%s"%s)', $name, $like, $letters === '' ? '' : ': ' . $letters);
                    },
                    array: $names,
                )),
            );
        }
        if ($problems === []) {
            return;
        }

        throw new RuntimeException(sprintf(
            'A schema lists in `required` a name that neither it nor the `allOf` members it is built from '
            . 'declares in `properties`. The class would be generated without that key and could never '
            . 'satisfy its own schema. Declare the property in `properties`, or remove the name from '
            . "`required`:\n%s",
            implode("\n", $problems),
        ));
    }

    /**
     * What a schema requires and declares, through its `allOf`, as one string: how an inline union
     * branch is told apart from the class later registered for it.
     *
     * @param array<array-key, mixed> $schema
     */
    private function requiredDeclaredSignature(array $schema, string $sourceClass): string
    {
        $names = $this->parts->requiredAndDeclaredNamesOfClass(schema: $schema, sourceClass: $sourceClass, depth: 0);
        $required = array_values(array_unique($names['required']));
        $declared = array_values(array_unique($names['declared']));
        sort($required);
        sort($declared);

        return 'inline:' . json_encode([$required, $declared], JSON_THROW_ON_ERROR);
    }

    /**
     * The names a union member may require without declaring them: those its sibling members declare,
     * and those of the class the union sits in. `oneOf: [{properties: {a}}, {properties: {b}, required:
     * [a]}]` names a key of the union, and an object with `properties: {a, b}` whose arms only say which
     * one is required is one class — neither is a class requiring what nothing declares.
     *
     * @param array<array-key, mixed> $node
     * @param array<string, list<string>> $declared member class, or an inline member's
     *                                              `requiredDeclaredSignature()`, => names
     */
    private function collectNamesDeclaredBesideUnionMembers(array $node, string $ownerClass, array &$declared, int $depth): void
    {
        if ($depth > 32) {
            return;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $node[$keyword] ?? null;
            if (!is_array($branches)) {
                continue;
            }
            $names = is_array($node['properties'] ?? null) ? array_map('strval', array_keys($node['properties'])) : [];
            $members = [];
            foreach ($branches as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                $ref = $branch['$ref'] ?? null;
                $member = is_string($ref)
                    ? $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClass))
                    : null;
                $memberSchema = $member === null ? $branch : ($this->run->dtoSchemas[$member] ?? []);
                $names = [
                    ...$names,
                    ...$this->parts->requiredAndDeclaredNamesOfClass(schema: $memberSchema, sourceClass: $member ?? $ownerClass, depth: 0)['declared'],
                ];
                // An inline branch is registered as a class of its own, under a name this walk does not
                // rebuild; it is known by what it requires and declares instead.
                $members[] = $member ?? $this->requiredDeclaredSignature(schema: $branch, sourceClass: $ownerClass);
            }
            foreach ($members as $member) {
                $declared[$member] = array_values(array_unique([...($declared[$member] ?? []), ...$names]));
            }
        }
        foreach ($node as $value) {
            if (is_array($value)) {
                $this->collectNamesDeclaredBesideUnionMembers(node: $value, ownerClass: $ownerClass, declared: $declared, depth: $depth + 1);
            }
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
