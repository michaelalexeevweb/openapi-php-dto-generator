<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use RuntimeException;

/**
 * The runtime services runtime mode copies into the application (`--runtime-services-directory`), moved
 * into one namespace, and the question whether a file found where a copy goes is one of them.
 *
 * A directory the user names is shared with the application's own classes, so a file there is replaced
 * or removed only when it is provably a copy this package wrote:
 *
 * - since 5.3.15 every copy carries {@see MARKER} in its header;
 * - a copy of an earlier release has no marker. It is recognised by its text: most of its distinctive
 *   lines — the docblocks, the signatures, the checks, at least {@see LEGACY_SHARE} of them — are the
 *   lines of this version's copy of the same file. Across every release since 2.15 the share is above a
 *   third; a class the application wrote under the same name shares next to none.
 *
 * Either way the file must also sit in the target namespace and declare the class its file is named after.
 *
 * @internal
 */
final class RuntimeServiceCopies
{
    /** The header line every copy carries: a file with it was written by this package. */
    public const string MARKER = 'This file is a copy of a runtime service of michaelalexeevweb/openapi-php-dto-generator';

    /** The PSR-7 entry point, copied only with `--with-psr7`: the default copy stays free of the bridge dependency. */
    public const string PSR7_FILE = 'Service/DtoDeserializerPsr7.php';

    /** The services every runtime-mode copy holds, relative to `src/`. */
    private const array FILES = [
        'Contract/GeneratedDtoInterface.php',
        'Contract/UnsetValue.php',
        'Contract/DtoNormalizerInterface.php',
        'Contract/DtoValidatorInterface.php',
        'Contract/DtoDeserializerInterface.php',
        'Contract/ValidationError.php',
        'Contract/Violation.php',
        'Contract/ValidationFailedException.php',
        'Contract/ValidationMessageTemplatesInterface.php',
        'Service/DtoNormalizer.php',
        'Service/DtoValidator.php',
        'Service/DtoDeserializer.php',
        'Service/DtoServiceSupport.php',
        'Service/DtoSchemaKeywords.php',
        'Service/DtoStreamReader.php',
        'Service/DtoStreamBodySource.php',
        'Service/DtoVerdict.php',
        'Service/DtoJudgedObjects.php',
        'Service/DtoValidationRecord.php',
        'Service/DtoValidationWalk.php',
        'Service/DtoCompositionKeywords.php',
        'Service/DtoObjectKeywords.php',
        'Service/DtoArrayKeywords.php',
        'Service/DtoEvaluatedLocations.php',
        'Service/DtoScalarKeywords.php',
        'Service/DtoClassRules.php',
        'Service/DtoWireSchemas.php',
        'Service/DtoClassMetadata.php',
        'Service/DtoScalarCasting.php',
        'Service/DtoRequestReader.php',
        'Service/DtoUnionSchema.php',
        'Service/DtoWireJudge.php',
        'Service/DtoUnionTrial.php',
    ];

    /** The least share of an unmarked file's distinctive lines this version's copy must hold for it to be an older copy. */
    private const float LEGACY_SHARE = 0.25;

    /** The fewest distinctive lines an unmarked file must share with this version's copy. */
    private const int LEGACY_SHARED_LINES = 3;

    /** A line shorter than this (`}`, `return $x;`) says nothing about who wrote the file. */
    private const int DISTINCTIVE_LINE_LENGTH = 20;

    /**
     * The copies a run writes: file name => contents.
     *
     * @return array<string, string>
     */
    public function render(string $targetNamespace, bool $withPsr7): array
    {
        $copies = [];
        foreach ([...self::FILES, ...($withPsr7 ? [self::PSR7_FILE] : [])] as $relativePath) {
            $copies[basename($relativePath)] = $this->copyOf(relativePath: $relativePath, targetNamespace: $targetNamespace);
        }

        return $copies;
    }

    /**
     * Whether the file at `$path` is a copy of a runtime service this package wrote into `$targetNamespace`,
     * this release's or an earlier one's. A file name this version does not copy any more has nothing to be
     * compared with: only its marker would tell, and no release that copied it wrote one.
     */
    public function isPackageCopy(string $path, string $targetNamespace): bool
    {
        $existing = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($existing) || !self::declaresIn(content: $existing, className: basename($path, '.php'), namespace: $targetNamespace)) {
            return false;
        }
        if (str_contains($existing, self::MARKER)) {
            return true;
        }
        $relativePath = $this->relativePathOf(basename($path));
        if ($relativePath === null) {
            return false;
        }
        $existingLines = self::distinctiveLines($existing);
        if ($existingLines === []) {
            return false;
        }
        // Measured against every copy this version writes, not the one of the same name: a service split
        // into several (5.4.0: DtoValidator, DtoDeserializer) keeps an older copy's lines in its new
        // collaborators, so the older copy is still recognised as ours.
        $currentLines = [];
        foreach ([...self::FILES, self::PSR7_FILE] as $file) {
            $currentLines += self::distinctiveLines($this->copyOf(relativePath: $file, targetNamespace: $targetNamespace));
        }
        $shared = count(array_intersect_key($existingLines, $currentLines));

        return $shared >= self::LEGACY_SHARED_LINES && $shared / count($existingLines) >= self::LEGACY_SHARE;
    }

    /**
     * Whether `$content` sits in `$namespace` and declares `$className` — what a copy of that service is
     * at the least. Says nothing about who wrote it.
     */
    public static function declaresIn(string $content, string $className, string $namespace): bool
    {
        if (preg_match('/^namespace ' . preg_quote($namespace, '/') . ';/m', $content) !== 1) {
            return false;
        }
        $declaration = '/^(?:final |abstract |readonly |final readonly )?(?:class|interface|enum|trait) ' . preg_quote($className, '/') . '\b/m';

        return preg_match($declaration, $content) === 1;
    }

    private function relativePathOf(string $fileName): ?string
    {
        foreach ([...self::FILES, self::PSR7_FILE] as $relativePath) {
            if (basename($relativePath) === $fileName) {
                return $relativePath;
            }
        }

        return null;
    }

    private function copyOf(string $relativePath, string $targetNamespace): string
    {
        $sourcePath = realpath(dirname(__DIR__, 2) . '/' . $relativePath);
        if ($sourcePath === false) {
            throw new RuntimeException(sprintf('Runtime service source not found: %s', $relativePath));
        }
        $content = file_get_contents($sourcePath);
        if ($content === false) {
            throw new RuntimeException(sprintf('Cannot read runtime service: %s', $sourcePath));
        }

        // Every file goes into the one target namespace: the Contract/Service split is not kept.
        $content = preg_replace_callback(
            pattern: '/namespace OpenapiPhpDtoGenerator\\\(Contract|Service);/',
            callback: static fn(): string => 'namespace ' . $targetNamespace . ';',
            subject: $content,
        ) ?? $content;
        $content = preg_replace_callback(
            pattern: '/use OpenapiPhpDtoGenerator\\\(Contract|Service)\\\/',
            callback: static fn(): string => 'use ' . $targetNamespace . '\\',
            subject: $content,
        ) ?? $content;
        // An import of the target namespace itself names a class of the same namespace: dropped.
        $content = preg_replace(
            pattern: '/^use ' . preg_quote($targetNamespace, '/') . '\\\[^;]+;\n/m',
            replacement: '',
            subject: $content,
        ) ?? $content;

        return (string)preg_replace(
            pattern: '/^<\?php\n/',
            replacement: "<?php\n\n// " . self::MARKER . ": every generation replaces it. Do not edit.\n",
            subject: $content,
            limit: 1,
        );
    }

    /**
     * The lines of a file that tell who wrote it, trimmed, as keys: not the namespace, the imports or
     * `declare` — those are the target's — and none too short to mean anything.
     *
     * @return array<string, true>
     */
    private static function distinctiveLines(string $content): array
    {
        $lines = [];
        foreach (explode("\n", $content) as $line) {
            $line = trim($line);
            if (strlen($line) < self::DISTINCTIVE_LINE_LENGTH || preg_match('/^(?:namespace|use|declare)\b/', $line) === 1) {
                continue;
            }
            $lines[$line] = true;
        }

        return $lines;
    }
}
