<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use RuntimeException;

/**
 * Where a generated class goes: the namespace and output directory of a schema of another document
 * (`--ref`, the `common` convention, the document's own directory below the root), the `Spec:` link
 * of a class back to its document, and whether a class is written where other documents write it too.
 *
 * Made per run with the run's config, state and document loader (`DtoGenerator::beginRun()`).
 *
 * @internal
 */
final class SchemaPlacement
{
    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly DocumentLoader $documents,
    ) {
    }

    public function resolveNamespaceForSourceFile(?string $sourceFile): string
    {
        if ($sourceFile === null || $this->run->rootSpecFile() === null || $sourceFile === $this->run->rootSpecFile()) {
            return $this->run->baseNamespace();
        }

        // Explicit --ref-namespace mapping takes highest precedence.
        $explicit = $this->documents->matchRefMapping(sourceFile: $sourceFile, map: $this->config->refNamespaceMap, separator: '\\');
        if ($explicit !== null) {
            return $explicit;
        }

        $sharedNamespace = $this->resolveCommonNamespaceForSourceFile($sourceFile);
        if ($sharedNamespace !== null) {
            return $sharedNamespace;
        }

        $segments = $this->relativeSpecDirectorySegments($sourceFile);
        if ($segments === []) {
            return $this->run->baseNamespace();
        }

        return $this->run->baseNamespace() . '\\' . implode('\\', $segments);
    }

    public function resolveOutputDirectoryForSourceFile(?string $sourceFile): string
    {
        if ($sourceFile === null || $this->run->rootSpecFile() === null || $sourceFile === $this->run->rootSpecFile()) {
            return $this->run->baseOutputDirectory();
        }

        // Explicit --ref mapping takes highest precedence.
        $explicit = $this->documents->matchRefMapping(sourceFile: $sourceFile, map: $this->config->refOutputDirectoryMap, separator: '/');
        if ($explicit !== null) {
            return $explicit;
        }

        $sharedOutputDirectory = $this->resolveCommonOutputDirectoryForSourceFile($sourceFile);
        if ($sharedOutputDirectory !== null) {
            return $sharedOutputDirectory;
        }

        // The directory is built from the SAME segments as the namespace, so the file lands where PSR-4
        // looks for its class. It used to append the raw relative path instead: `../b/schema.yml` wrote
        // `<output>/../../b/ReportRow.php` — outside the output directory — for a class declared in
        // `<namespace>\\B`, and `./sub/deep.yml` wrote `<output>/../sub/Deep.php` for `<namespace>\\Sub`.
        // Neither file could be autoloaded, and the first is a write the output directory does not contain.
        $segments = $this->relativeSpecDirectorySegments($sourceFile);
        if ($segments === []) {
            return $this->run->baseOutputDirectory();
        }

        return rtrim($this->run->baseOutputDirectory(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . implode(DIRECTORY_SEPARATOR, $segments);
    }

    /**
     * The namespace segments — and directory names — of a document outside the root one: its directory
     * relative to the root document, `.`/`..` dropped, each segment normalized like a class name.
     *
     * @return array<int, string>
     */
    private function relativeSpecDirectorySegments(string $sourceFile): array
    {
        $relativeDirectory = $this->resolveRelativeSpecDirectory($sourceFile);
        if ($relativeDirectory === '') {
            return [];
        }

        $segments = array_filter(
            array: explode('/', $relativeDirectory),
            callback: static fn(string $segment): bool => $segment !== '' && $segment !== '.' && $segment !== '..',
        );

        return array_values(array_map(fn(string $segment): string => SchemaNames::normalizeClassName($segment), $segments));
    }

    private function resolveRelativeSpecDirectory(string $sourceFile): string
    {
        if ($this->run->rootSpecFile() === null || $this->run->rootSpecFile() === '') {
            return '';
        }

        // Relative path is calculated from root spec file path (not its directory),
        // so external refs naturally go one level up (../common, ../../test/common, etc.).
        $relativeFile = $this->makeRelativePath(fromDirectory: $this->run->rootSpecFile(), toPath: $sourceFile);
        $relativeDirectory = dirname($relativeFile);

        return $relativeDirectory === '.' ? '' : trim(str_replace('\\', '/', $relativeDirectory));
    }

    private function resolveCommonNamespaceForSourceFile(string $sourceFile): ?string
    {
        $relativeSegments = $this->resolveNormalizedRelativeDirectorySegments($sourceFile);
        if ($relativeSegments === [] || strtolower($relativeSegments[0]) !== 'common') {
            return null;
        }

        $baseNamespaceParts = array_values(
            array: array_filter(explode('\\', $this->run->baseNamespace()), static fn(string $part): bool => $part !== ''),
        );
        if ($baseNamespaceParts === []) {
            return null;
        }

        $rebasedNamespaceParts = $this->rebasePartsForCommonRoot(parts: $baseNamespaceParts, commonSegment: 'Common');
        if ($rebasedNamespaceParts === null) {
            return null;
        }

        $suffixParts = array_map(
            callback: fn(string $segment): string => SchemaNames::normalizeClassName($segment),
            array: array_slice($relativeSegments, 1),
        );

        return implode('\\', [...$rebasedNamespaceParts, ...$suffixParts]);
    }

    private function resolveCommonOutputDirectoryForSourceFile(string $sourceFile): ?string
    {
        $relativeSegments = $this->resolveNormalizedRelativeDirectorySegments($sourceFile);
        if ($relativeSegments === [] || strtolower($relativeSegments[0]) !== 'common') {
            return null;
        }

        $baseOutputParts = $this->splitPathSegments($this->run->baseOutputDirectory());
        if ($baseOutputParts === []) {
            return null;
        }

        $rebasedOutputParts = $this->rebasePartsForCommonRoot(parts: $baseOutputParts, commonSegment: 'Common');
        if ($rebasedOutputParts === null) {
            return null;
        }

        $targetParts = [...$rebasedOutputParts, ...array_slice($relativeSegments, 1)];
        if ($targetParts === []) {
            return $this->run->baseOutputDirectory();
        }

        $prefix = str_starts_with($this->run->baseOutputDirectory(), DIRECTORY_SEPARATOR) ? DIRECTORY_SEPARATOR : '';
        $target = $prefix . implode(DIRECTORY_SEPARATOR, $targetParts);
        $this->assertCommonTargetChosen(sourceFile: $sourceFile, target: $target);

        return $target;
    }

    /**
     * The `common` convention rebases the output segment named after the root document, and the
     * document's file name — not the user — chose that segment: `api.yaml` against
     * `src/Api/Generated/Petstore` rebased `Api`, two levels above `--directory`, and replaced another
     * tree's generated class. So the rebased directory has to lie inside one the user chose:
     * `--directory`, `--runtime-services-directory` or a `--ref` target. Otherwise the run stops before
     * anything is written, naming the `--ref` that places the classes exactly there.
     */
    private function assertCommonTargetChosen(string $sourceFile, string $target): void
    {
        $absoluteTarget = $this->lexicalAbsolutePath($target);
        $roots = [$this->run->baseOutputDirectory(), ...$this->config->extraOutputRoots];
        foreach ($this->config->refOutputDirectoryMap as $refTarget) {
            // A target with a `{n}` is filled per file; what it covers is not known here, so it
            // allows nothing it did not map itself.
            if (preg_match('/\{\d+\}/', $refTarget) === 0) {
                $roots[] = $refTarget;
            }
        }
        foreach ($roots as $root) {
            $absoluteRoot = $this->lexicalAbsolutePath($root);
            if ($absoluteTarget === $absoluteRoot || str_starts_with($absoluteTarget, $absoluteRoot . '/')) {
                return;
            }
        }

        throw new RuntimeException(message: sprintf(
            '%s would place its classes in %s by the `common` convention, outside --directory %s. '
            . "To write them there, map its directory with --ref='%s=%s=%s'.",
            $sourceFile,
            $target,
            $this->run->baseOutputDirectory(),
            dirname($sourceFile),
            $target,
            $this->resolveCommonNamespaceForSourceFile($sourceFile) ?? $this->run->baseNamespace(),
        ));
    }

    /**
     * An absolute path with `.` and `..` folded, without touching the filesystem — the directories a
     * run writes to need not exist yet.
     */
    private function lexicalAbsolutePath(string $path): string
    {
        $segments = [];
        foreach (explode('/', self::resolveOutputDirectory($path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return '/' . implode('/', $segments);
    }

    /**
     * @return array<int, string>
     */
    private function resolveNormalizedRelativeDirectorySegments(string $sourceFile): array
    {
        $relativeDirectory = $this->resolveRelativeSpecDirectory($sourceFile);
        if ($relativeDirectory === '') {
            return [];
        }

        return array_values(
            array: array_filter(
                array: explode('/', $relativeDirectory),
                callback: static fn(string $segment): bool => $segment !== '' && $segment !== '.' && $segment !== '..',
            ),
        );
    }

    /**
     * @param array<int, string> $parts
     * @return array<int, string>|null
     */
    private function rebasePartsForCommonRoot(array $parts, string $commonSegment): ?array
    {
        $rootSpecSegment = $this->getRootSpecSegmentName();
        if ($rootSpecSegment === null) {
            return null;
        }

        for ($index = count($parts) - 1; $index >= 0; $index--) {
            if (SchemaNames::normalizeClassName($parts[$index]) !== $rootSpecSegment) {
                continue;
            }

            $parts[$index] = $commonSegment;
            return $parts;
        }

        return null;
    }

    private function getRootSpecSegmentName(): ?string
    {
        if ($this->run->rootSpecFile() === null || $this->run->rootSpecFile() === '') {
            return null;
        }

        $rootSpecName = pathinfo($this->run->rootSpecFile(), PATHINFO_FILENAME);
        if ($rootSpecName === '') {
            return null;
        }

        return SchemaNames::normalizeClassName($rootSpecName);
    }

    /**
     * @return array<int, string>
     */
    private function splitPathSegments(string $path): array
    {
        return array_values(
            array: array_filter(
                array: explode('/', str_replace('\\', '/', $path)),
                callback: static fn(string $part): bool => $part !== '',
            ),
        );
    }

    private function makeRelativePath(string $fromDirectory, string $toPath): string
    {
        $fromParts = array_values(
            array: array_filter(
                array: explode('/', str_replace('\\', '/', rtrim($fromDirectory, '/'))),
                callback: static fn(string $part): bool => $part !== '',
            ),
        );
        $toParts = array_values(
            array: array_filter(explode('/', str_replace('\\', '/', $toPath)), static fn(string $part): bool => $part !== ''),
        );

        $length = min(count($fromParts), count($toParts));
        $commonLength = 0;
        while ($commonLength < $length && $fromParts[$commonLength] === $toParts[$commonLength]) {
            $commonLength++;
        }

        $up = array_fill(0, count($fromParts) - $commonLength, '..');
        $down = array_slice($toParts, $commonLength);
        $relativeParts = array_merge($up, $down);

        return $relativeParts === [] ? basename($toPath) : implode('/', $relativeParts);
    }

    /**
     * Whether the class is written where other documents write it too: a component of another file
     * that a `--ref` maps, or that the `common` convention places beside the document's own
     * directory. A component of another file without either lands below the document's own
     * directory, which is its own.
     */
    public function isGeneratedIntoASharedPlace(string $className): bool
    {
        $sourceFile = $this->run->schemaSourceFiles()[$className] ?? null;
        if ($sourceFile === null || $sourceFile === $this->run->rootSpecFile()) {
            return false;
        }

        return $this->documents->matchRefMapping(sourceFile: $sourceFile, map: $this->config->refOutputDirectoryMap, separator: '/') !== null
            || $this->resolveCommonOutputDirectoryForSourceFile($sourceFile) !== null;
    }

    /**
     * Spec path for a DTO's `Spec:` doc line, as a PhpStorm-navigable `@link` target relative to the
     * generated file's own directory (so Ctrl+B / Ctrl+Click opens the source yaml). The relative
     * geometry between the output directory and the spec file is stable across machines, so
     * generated output stays deterministic. Returns null when no source file is known (e.g.
     * generateFromArray).
     */
    public function resolveSpecLink(string $className): ?string
    {
        $specFile = $this->run->schemaSourceFiles()[$className] ?? $this->run->enumSourceFiles()[$className] ?? null;
        if ($specFile === null) {
            return null;
        }

        $outputDirectory = $this->run->schemaOutputDirectories()[$className]
            ?? $this->run->enumOutputDirectories()[$className]
            ?? $this->run->baseOutputDirectory();
        if ($outputDirectory === '') {
            return null;
        }

        return $this->makeRelativePath(
            fromDirectory: $this->toAbsolutePath($outputDirectory),
            toPath: $this->toAbsolutePath($specFile),
        );
    }

    /**
     * Resolves a path to absolute form for relative-path math. An already-absolute path is returned
     * unchanged; a relative one is anchored at the current working directory. The shared CWD prefix
     * cancels out in makeRelativePath, so the resulting relative link is independent of where the
     * generator ran.
     */
    private function toAbsolutePath(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }

        $cwd = getcwd();

        return $cwd === false ? $path : rtrim($cwd, '/') . '/' . $path;
    }

    public function getClassNamespace(string $className): ?string
    {
        return $this->run->schemaNamespaces()[$className] ?? $this->run->enumNamespaces()[$className] ?? null;
    }

    public static function resolveOutputDirectory(string $directory): string
    {
        $normalized = str_replace('\\', '/', $directory);

        if (str_starts_with($normalized, '/')) {
            return rtrim($normalized, '/');
        }

        $cwd = getcwd();
        $workingDirectory = $cwd !== false ? $cwd : '.';
        return rtrim($workingDirectory . '/' . ltrim($normalized, '/'), '/');
    }
}
