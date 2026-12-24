<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaNames;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistry;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Schema\ConfusableNames;
use RuntimeException;

/**
 * The run-level checks of `DtoGenerator`: the warnings about the document as a whole and about the output
 * it replaces (`warnAbout*`), the class names the emitted code also uses, and the `required`-names check.
 * Each reads several services and belongs to no one mode; the generator calls each at its point of the run
 * (`finalizeGeneration()`, `planFiles()`), and they report through `GenerationRun::warn()` / `warnOnce()`
 * or refuse the document with an exception.
 *
 * Made per run in `DtoGenerator::beginRun()`.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 *
 * @internal
 */
final readonly class RunChecks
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

    public function __construct(
        private GenerationConfig $config,
        private GenerationRun $run,
        private PhpEmission $emission,
        private SchemaShapes $shapes,
        private SchemaRegistry $registry,
        private InheritanceModel $inheritance,
        private UnionModel $unions,
        private TypeResolver $types,
        private DtoParts $parts,
    ) {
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
    public function warnAboutReplacedModes(array $files): void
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
    public function warnAboutStaleTraitCopies(array $files): void
    {
        if ($this->config->traitsPlacement === null) {
            return;
        }
        $directories = [];
        foreach (array_keys($files) as $path) {
            $directory = dirname($path);
            // Asked only of directories that exist: `isWithin()` stats the directory, and a missing one warns.
            $within = static fn(string $root): bool => is_dir($root) && OutputPaths::isWithin(path: $directory, directory: $root);
            if (is_dir($directory) && !$within($this->run->baseOutputDirectory()) && !$within($this->config->traitsPlacement['directory'])) {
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
    public function refuseClassNamesTheEmittedCodeAlsoUses(): void
    {
        // Looked up case-insensitively, as PHP resolves class names: the schema `stdClass` is generated
        // as class `StdClass`, which a case-sensitive lookup never matched against `use stdClass;`.
        $reserved = array_change_key_case($this->classNamesTheEmittedCodeAlsoUses());

        foreach ([...array_keys($this->run->dtoSchemas()), ...array_keys($this->run->enumSchemas())] as $generatedClass) {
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
    public function warnAboutImportsShadowingGeneratedClasses(array $files): void
    {
        $generated = [];
        foreach (array_keys($this->run->dtoSchemas()) as $className) {
            $generated[strtolower(trim(($this->run->schemaNamespaces()[$className] ?? $this->run->baseNamespace()) . '\\' . $className, '\\'))] = $className;
        }
        foreach (array_keys($this->run->enumSchemas()) as $enumName) {
            $generated[strtolower(trim(($this->run->enumNamespaces()[$enumName] ?? $this->run->baseNamespace()) . '\\' . $enumName, '\\'))] = $enumName;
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
                    $this->run->componentNames()[$className] ?? $className,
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
    public function warnAboutUnionBodyWithoutEntryPoint(string $className): void
    {
        if (!array_key_exists($className, $this->run->requestPayloadClasses()) || !$this->inheritance->rendersAsUnionInterface($className)) {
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
    public function warnAboutHydratedReadOnlyProperties(): void
    {
        $readme = match ($this->config->mode) {
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => 'README.laravel-data.md',
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => 'README.yii3.md',
            default => null,
        };
        if ($readme === null) {
            return;
        }

        $queue = array_keys($this->run->requestPayloadClasses());
        $seen = array_fill_keys($queue, true);
        while ($queue !== []) {
            $className = array_pop($queue);
            $readOnly = [];
            foreach ($this->types->getSchemaProperties($className) as $property) {
                if (($property['readOnly'] ?? false) === true) {
                    $readOnly[] = $property['openApiName'];
                }
                foreach ($this->emission->generatedClassesNamedByType($property['type']) as $nested) {
                    if (!array_key_exists($nested, $seen) && array_key_exists($nested, $this->run->dtoSchemas())) {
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
    public function warnAboutValueUnionBodies(): void
    {
        $prefix = '#/components/schemas/';
        foreach ($this->run->valueRequestBodies() as $body) {
            $schema = $body['schema'];
            $component = null;
            $bodyRef = $schema['$ref'] ?? null;
            if (is_string($bodyRef)) {
                if (!str_starts_with($bodyRef, $prefix)) {
                    continue;
                }
                $component = SchemaNames::schemaClassName(substr($bodyRef, strlen($prefix)));
                $schema = $this->run->dtoSchemas()[$component] ?? null;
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
                $target = $this->run->dtoSchemas()[$class] ?? null;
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
    public function warnAboutUnhydratableUnionProperties(string $className, array $properties): void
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
     * Reports a runtime class whose schema judges keys the class does not declare while nothing settles
     * those keys: `{properties: {a}, minProperties: 1}` admits `{"z": 1}` — `additionalProperties` is not
     * set (or `true`, which says the same), so `z` is allowed and counted — but the class holds only `a`, so the DTO writes back `{}` and its
     * own response check refuses it. `additionalProperties: {schema}` keeps such keys
     * (`undeclaredProperties()`), `additionalProperties: false` or `unevaluatedProperties: false` refuses
     * them; either settles it, here or in an `allOf` member the class is built from. `patternProperties`
     * is not such a keyword: the keys it names are kept since 5.1.2.
     *
     * Runtime only. Symfony and yii3 judge these keywords on the built object, so the key is never
     * counted there, and the request bodies whose verdict needs it are named by the wire-recipe warning;
     * laravel and laravel-data judge the body and build a DTO that keeps no undeclared key at all, an
     * `additionalProperties` schema included (README.support-matrix.md, divergences).
     *
     * A class that declares no property is free-form — held as a map wherever it is a value — and is left out.
     *
     * @param SchemaMetadata $schemaMetadata
     */
    public function warnAboutUndeclaredKeysCounted(string $className, array $schemaMetadata): void
    {
        $writesARuntimeClass = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
            && $schemaMetadata['unionTypes'] === []
            && !($schemaMetadata['abstract'] ?? false);
        if (!$writesARuntimeClass) {
            return;
        }
        // What the class holds as rendered: its own properties and its parent's (`getSchemaProperties()` of
        // the class itself analyses it again, and rendering only reads the registry).
        $held = [...$schemaMetadata['properties'], ...($schemaMetadata['extends'] === null ? [] : $this->types->getParentProperties($schemaMetadata['extends']))];
        $declared = array_values(array_unique(array_map(static fn(array $property): string => $property['openApiName'], $held)));
        if ($declared === []) {
            return;
        }
        // The declared keys every accepted payload and every write-back carry: a `minProperties` they reach
        // already is met with or without an undeclared key. A `readOnly` / `writeOnly` one is left out of one
        // of the two directions, so it proves nothing.
        $alwaysCarried = array_values(array_unique(array_map(
            static fn(array $property): string => $property['openApiName'],
            array_filter(
                array: $held,
                callback: static fn(array $property): bool => $property['required'] && !($property['readOnly'] ?? false) && !($property['writeOnly'] ?? false),
            ),
        )));

        $keywords = [];
        $admitsExplicitly = false;
        $visited = [];
        $pending = [[$this->run->dtoSchemas()[$className] ?? [], $className]];
        while ($pending !== []) {
            [$schema, $sourceClass] = array_shift($pending);
            if (!is_array($schema)) {
                continue;
            }
            // `additionalProperties: true` admits any key and keeps none, as leaving it out does.
            $settled = (array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== true)
                || ($schema['unevaluatedProperties'] ?? null) === false;
            if ($settled) {
                return;
            }
            $admitsExplicitly = $admitsExplicitly || ($schema['additionalProperties'] ?? null) === true;
            $keywords = [...$keywords, ...$this->keywordsJudgingUndeclaredKeys(schema: $schema, declared: $declared, alwaysCarried: count($alwaysCarried))];
            // A `$ref` beside other keywords is a member as an `allOf` one is.
            $members = [...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []), ...(is_string($schema['$ref'] ?? null) ? [['$ref' => $schema['$ref']]] : [])];
            foreach ($members as $member) {
                $ref = is_array($member) ? ($member['$ref'] ?? null) : null;
                if (!is_string($ref)) {
                    $pending[] = [$member, $sourceClass];

                    continue;
                }
                $memberClass = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($sourceClass));
                if (array_key_exists($memberClass, $visited)) {
                    continue;
                }
                $visited[$memberClass] = true;
                $pending[] = [$this->run->dtoSchemas()[$memberClass] ?? [], $memberClass];
            }
        }
        $keywords = array_values(array_unique($keywords));
        if ($keywords === []) {
            return;
        }

        $counting = array_filter($keywords, static fn(string $keyword): bool => str_starts_with($keyword, 'minProperties') || str_starts_with($keyword, 'maxProperties'));
        $verb = count($keywords) === 1
            ? ($counting === [] ? 'judges' : 'counts')
            : (count($counting) === count($keywords) ? 'count' : 'judge');
        // What a key that is not kept does depends on the keyword: one that holds only while the key is there
        // (`minProperties`, an object `enum`, a `dependentSchemas` entry) can fail the write-back; one that only
        // limits keys (`maxProperties`, `propertyNames`) can refuse the request, and a write-back with fewer
        // keys never fails it.
        $requestOnly = array_values(array_filter(
            array: $keywords,
            callback: static fn(string $keyword): bool => str_starts_with($keyword, 'maxProperties') || $keyword === 'propertyNames',
        ));
        $writeBack = array_values(array_diff($keywords, $requestOnly));
        $consequences = [];
        if ($writeBack !== []) {
            $consequences[] = sprintf('under %s its own response check can refuse that', implode(', ', $writeBack));
        }
        if ($requestOnly !== []) {
            $consequences[] = sprintf('under %s such a key can only get the request refused, the write-back never fails it', implode(', ', $requestOnly));
        }
        $this->run->warnOnce(sprintf(
            '%s: %s %s keys the class does not declare (%s). '
                . 'Such a key is not kept: the DTO writes back only %s; %s. '
                . 'Declare the keys, give additionalProperties a schema to keep them (undeclaredProperties()), '
                . 'or set additionalProperties: false to refuse them.',
            $className,
            implode(', ', $keywords),
            $verb,
            $admitsExplicitly ? 'additionalProperties: true admits any key' : 'additionalProperties is not set, so any key is admitted',
            implode(', ', array_map(static fn(string $name): string => '"' . $name . '"', $declared)),
            implode('; ', $consequences),
        ));
    }

    /**
     * The keywords of one schema node whose verdict depends on a key the class does not declare, as the
     * warning names them (`minProperties: 1`, `propertyNames`, …). An object `enum` / `const` counts only
     * where one of its values holds such a key, a `dependentSchemas` entry only where it judges keys
     * itself or names one the class does not declare.
     *
     * A `minProperties` the declared keys every payload carries reach already (`$alwaysCarried` of them, the
     * required ones) is met whatever undeclared key comes: `{required: [a], properties: {a}, minProperties: 1}`.
     *
     * @param array<array-key, mixed> $schema
     * @param list<string> $declared
     * @return list<string>
     */
    private function keywordsJudgingUndeclaredKeys(array $schema, array $declared, int $alwaysCarried): array
    {
        $found = [];
        foreach (['minProperties', 'maxProperties'] as $keyword) {
            $bound = $schema[$keyword] ?? null;
            if (is_int($bound) && ($keyword === 'maxProperties' || $bound > $alwaysCarried)) {
                $found[] = sprintf('%s: %d', $keyword, $bound);
            }
        }
        if (array_key_exists('propertyNames', $schema) && $schema['propertyNames'] !== true && $schema['propertyNames'] !== []) {
            $found[] = 'propertyNames';
        }
        $values = [
            'enum' => is_array($schema['enum'] ?? null) ? $schema['enum'] : [],
            'const' => array_key_exists('const', $schema) ? [$schema['const']] : [],
        ];
        foreach ($values as $keyword => $candidates) {
            foreach ($candidates as $candidate) {
                if (is_array($candidate) && !array_is_list($candidate) && array_diff(array_map('strval', array_keys($candidate)), $declared) !== []) {
                    $found[] = $keyword;

                    break;
                }
            }
        }
        foreach (is_array($schema['dependentSchemas'] ?? null) ? $schema['dependentSchemas'] : [] as $dependent) {
            if (is_array($dependent) && $this->dependentSchemaJudgesUndeclaredKeys(schema: $dependent, declared: $declared, alwaysCarried: $alwaysCarried)) {
                $found[] = 'dependentSchemas';

                break;
            }
        }

        return $found;
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param list<string> $declared
     */
    private function dependentSchemaJudgesUndeclaredKeys(array $schema, array $declared, int $alwaysCarried): bool
    {
        $named = [
            ...(is_array($schema['properties'] ?? null) ? array_map('strval', array_keys($schema['properties'])) : []),
            ...(is_array($schema['required'] ?? null) ? array_map('strval', $schema['required']) : []),
        ];
        if (array_diff($named, $declared) !== []) {
            return true;
        }
        if ($this->keywordsJudgingUndeclaredKeys(schema: $schema, declared: $declared, alwaysCarried: $alwaysCarried) !== []) {
            return true;
        }
        foreach (['additionalProperties', 'unevaluatedProperties', 'patternProperties'] as $keyword) {
            if (array_key_exists($keyword, $schema) && $schema[$keyword] !== true && $schema[$keyword] !== []) {
                return true;
            }
        }

        return false;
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
    public function assertRequiredNamesAreDeclared(): void
    {
        $declaredBesideMember = [];
        foreach ($this->run->dtoSchemas() as $className => $schema) {
            $this->collectNamesDeclaredBesideUnionMembers(node: $schema, ownerClass: $className, declared: $declaredBesideMember, depth: 0);
        }
        $problems = [];
        foreach ($this->run->dtoSchemas() as $className => $schema) {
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
                $this->run->componentNames()[$className] ?? $className,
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
                $memberSchema = $member === null ? $branch : ($this->run->dtoSchemas()[$member] ?? []);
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
}
