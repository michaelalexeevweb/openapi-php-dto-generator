<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use ParseError;
use RuntimeException;

/**
 * The one check a generation plan passes before anything on disk changes — whichever way the run was
 * started. It reads the disk and writes nothing:
 *
 * - a runtime service copy in a directory the user named replaces only a copy this package wrote;
 * - the output stays under the cap, and every PHP file parses;
 * - a directory replaced whole is a real directory that holds no input document, no project and not
 *   the working directory;
 * - no input document is written or removed;
 * - one class is declared at one path;
 * - a file outside the replaced directories replaces only a generated one;
 * - a removal is proven ours, again.
 *
 * @internal
 */
final readonly class GenerationPlanCheck
{
    /** The note every generated DTO and enum carries; a file without it was written by hand. */
    public const string GENERATED_NOTE = 'auto-generated from an OpenAPI schema';

    /**
     * @param int $maxOutputBytes the cap on the run's output, see `GeneratedFilePublisher::MAX_OUTPUT_BYTES`
     * @param bool $checksParse false where the PHP running the generator is older than the syntax the
     *        target writes (`--php=8.5` on 8.3): its parser would refuse correct output
     */
    public function __construct(
        private int $maxOutputBytes,
        private bool $checksParse = true,
    ) {
    }

    /**
     * The plan as the executor carries it out — absolute paths, the replaced directories without one
     * nested in another, shortest first — or the reason it may not be.
     */
    public function validated(GenerationPlan $plan): GenerationPlan
    {
        $this->assertServiceCopiesReplaceable($plan);
        $this->assertWithinOutputCap($plan);
        if ($this->checksParse) {
            $this->assertGeneratedPhpParses($plan);
        }

        $plan = $plan->withPaths(OutputPaths::absolute(...));
        $roots = $plan->ownedDirectories;
        usort($roots, static fn(string $a, string $b): int => strlen($a) <=> strlen($b));
        $owned = [];
        foreach ($roots as $root) {
            if (dirname($root) === $root || is_link($root) || (file_exists($root) && !is_dir($root))) {
                throw new RuntimeException(sprintf('Output must be a real directory, not a file or symlink: %s', $root));
            }
            $this->assertNotForeignDirectory(root: $root, inputFiles: $plan->inputDocuments);
            if (OutputPaths::containingRoot($root, $owned) === null) {
                $owned[] = $root;
            }
        }
        // A file below an output directory spelled another way — a `--ref` directory through a symlink, or in
        // another case — goes with that directory's contents, not beside them.
        $plan = $plan->withPaths(static fn(string $path): string => OutputPaths::spelledBelowRoot(path: $path, roots: $owned));
        $this->assertNoInputDocumentTouched($plan);
        $this->assertNoPathsApartByCaseOnly($plan);
        $this->assertOneFilePerClass($plan);
        foreach ($plan->files as $path => $file) {
            $root = OutputPaths::containingRoot($path, $owned);
            if ($root === $path) {
                throw new RuntimeException(sprintf('Output file collides with an output directory: %s', $path));
            }
            if ($root !== null) {
                continue;
            }
            // Never follow a mapped output directory symlink or overwrite a directory as a file.
            if (is_link(dirname($path)) || (is_dir($path) && !is_link($path))) {
                throw new RuntimeException(sprintf('Invalid output file destination: %s', $path));
            }
            $this->assertNotHandWritten(path: $path, content: $file->content);
        }
        foreach ($plan->deletions as $deletion) {
            $this->assertRemovable($deletion);
        }

        return new GenerationPlan(
            inputDocuments: $plan->inputDocuments,
            files: $plan->files,
            ownedDirectories: $owned,
            deletions: $plan->deletions,
            warnings: $plan->warnings,
        );
    }

    /**
     * A named `--runtime-services-directory` is shared with the application: a file there of a service's
     * name is replaced only when it is that service's copy this package wrote (or already the bytes it
     * writes). Anything else — a class of the application's own — refuses the run.
     */
    private function assertServiceCopiesReplaceable(GenerationPlan $plan): void
    {
        $copies = new RuntimeServiceCopies();
        /** @var array<string, list<string>> $foreign namespace => paths */
        $foreign = [];
        foreach ($plan->files as $path => $file) {
            if ($file->replaces !== OwnershipProof::PackageCopy || (!file_exists($path) && !is_link($path))) {
                continue;
            }
            if (is_file($path) && (file_get_contents($path) === $file->content || $copies->isPackageCopy(path: $path, targetNamespace: $file->namespace()))) {
                continue;
            }
            $foreign[$file->namespace()][] = $path;
        }
        foreach ($foreign as $namespace => $paths) {
            throw new RuntimeException(sprintf(
                'Refusing to replace %s in the runtime services directory: %s not a copy of this package\'s runtime '
                . 'services for namespace %s. Move %s, or give the services a directory or namespace of their own '
                . '(--runtime-services-directory, --runtime-services-namespace).',
                implode(', ', $paths),
                count($paths) === 1 ? 'it is' : 'they are',
                $namespace,
                count($paths) === 1 ? 'it' : 'them',
            ));
        }
    }

    private function assertWithinOutputCap(GenerationPlan $plan): void
    {
        $total = array_sum(array_map(strlen(...), $plan->contents()));
        if ($total > $this->maxOutputBytes) {
            throw new RuntimeException(message: sprintf(
                'The generated output totals %.1f MB, over the limit of %.1f MB — does the document expand to far more than it says? Nothing was written.',
                $total / 1048576,
                $this->maxOutputBytes / 1048576,
            ));
        }
    }

    /**
     * Every generated PHP file must parse before anything on disk changes.
     *
     * The same check as `php -l`, in process: `TOKEN_PARSE` runs the real parser and throws the real
     * ParseError. A broken file means a generator bug — a schema description once closed a docblock
     * and turned into code — and publishing it would replace working classes with ones that fatal
     * on the next autoload. Loading the classes is left out on purpose: the generator often runs
     * where the target framework is not installed.
     */
    private function assertGeneratedPhpParses(GenerationPlan $plan): void
    {
        foreach ($plan->files as $path => $file) {
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            try {
                if (token_get_all($file->content, TOKEN_PARSE) === []) {
                    continue; // an empty file: nothing to parse
                }
            } catch (ParseError $error) {
                throw new RuntimeException(
                    message: sprintf(
                        'Generated file %s is not valid PHP (%s on line %d). Nothing was written. This is a generator bug — please report it with a minimal document.',
                        $path,
                        $error->getMessage(),
                        $error->getLine(),
                    ),
                    previous: $error,
                );
            }
        }
    }

    /**
     * An owned directory loses everything in it, so it must be one that holds nothing but generated
     * code. `--directory=.` once took a whole project with it and reported success. Refused: the
     * working directory or a directory above it, a project root (`.git`, `composer.json`), and a
     * directory that holds a document being read.
     *
     * @param list<string> $inputFiles
     */
    private function assertNotForeignDirectory(string $root, array $inputFiles): void
    {
        $resolved = realpath($root);
        if ($resolved === false) {
            return; // not there yet: nothing in it to lose
        }
        $cwd = getcwd();
        if ($cwd !== false && OutputPaths::isWithin(path: $cwd, directory: $resolved)) {
            throw new RuntimeException(sprintf(
                'Output directory %s contains the working directory; regenerating it would delete everything in it. Give the generated code a directory of its own.',
                $root,
            ));
        }
        foreach (['.git', 'composer.json'] as $marker) {
            if (file_exists($resolved . DIRECTORY_SEPARATOR . $marker)) {
                throw new RuntimeException(sprintf(
                    'Output directory %s looks like a project root (it has %s); regenerating it would delete everything in it. Give the generated code a directory of its own.',
                    $root,
                    $marker,
                ));
            }
        }
        foreach ($inputFiles as $inputFile) {
            $resolvedInput = realpath($inputFile);
            if ($resolvedInput !== false && OutputPaths::isWithin(path: $resolvedInput, directory: $resolved)) {
                throw new RuntimeException(sprintf(
                    'Output directory %s contains the input document %s; regenerating it would delete it. Give the generated code a directory of its own.',
                    $root,
                    $inputFile,
                ));
            }
        }
    }

    /** A document being read is never a file the plan writes or removes — whatever its name. */
    private function assertNoInputDocumentTouched(GenerationPlan $plan): void
    {
        $inputs = [];
        foreach ($plan->inputDocuments as $inputFile) {
            $resolvedInput = realpath($inputFile);
            if ($resolvedInput !== false) {
                $inputs[$resolvedInput] = $inputFile;
            }
        }
        if ($inputs === []) {
            return;
        }
        foreach ([...array_keys($plan->files), ...array_keys($plan->deletions)] as $path) {
            $resolved = realpath($path);
            if ($resolved !== false && array_key_exists($resolved, $inputs)) {
                throw new RuntimeException(sprintf(
                    'Refusing to replace %s: it is the input document %s. Give the generated code a directory of its own.',
                    $path,
                    $inputs[$resolved],
                ));
            }
        }
    }

    /**
     * Two files whose paths differ only in letter case are one file on a filesystem that folds case (macOS,
     * Windows): the later one replaced the earlier, and the run reported success. A schema `dtodeserializer`
     * with the runtime services copied into the DTO directory lost its class `Dtodeserializer.php` to the
     * service `DtoDeserializer.php` that way (5.4.0). Refused whatever the filesystem here does, so a plan
     * means the same files on every machine it is published on.
     */
    private function assertNoPathsApartByCaseOnly(GenerationPlan $plan): void
    {
        $pathsFolded = [];
        foreach (array_keys($plan->files) as $path) {
            $key = strtolower($path);
            $first = $pathsFolded[$key] ?? $path;
            if ($first !== $path) {
                throw new RuntimeException(sprintf(
                    'Generated output file collision: %s and %s differ only in letter case, and a filesystem that '
                    . 'ignores case keeps one of them. Rename the schema, or put the runtime services (or the '
                    . 'other class) in a directory of their own.',
                    $first,
                    $path,
                ));
            }
            $pathsFolded[$key] = $path;
        }
    }

    /**
     * PHP names a class case-insensitively and loads one class of a name: two files declaring
     * `Review\Widget` — or `review\widget` — leave one of them dead or fatal. One path is one file, so
     * a declaration two documents share at the same path is one.
     */
    private function assertOneFilePerClass(GenerationPlan $plan): void
    {
        $declaredBy = [];
        foreach ($plan->files as $path => $file) {
            if ($file->fqcn === null) {
                continue;
            }
            $key = strtolower($file->fqcn);
            $first = $declaredBy[$key] ?? $path;
            if ($first !== $path) {
                throw new RuntimeException(sprintf(
                    '%s is declared by both %s and %s — the documents write one namespace into different '
                    . 'directories, and PHP loads only one class of a name. Give each document a namespace '
                    . 'of its own: put the placeholder of --directory into --namespace too (e.g. {1}).',
                    $file->fqcn,
                    $first,
                    $path,
                ));
            }
            $declaredBy[$key] = $path;
        }
    }

    /**
     * A file outside every owned directory — the `common` convention, a `--ref` mapping — replaces
     * only itself, and the document picks its name: a schema `Kernel` once replaced a hand-written
     * `Common/Kernel.php` without a word. A generated class may replace an earlier generated one,
     * never a file that lacks the generator's note.
     */
    private function assertNotHandWritten(string $path, string $content): void
    {
        if (!str_contains($content, self::GENERATED_NOTE) || is_link($path) || !is_file($path)) {
            return;
        }
        $existing = file_get_contents($path);
        if ($existing === false || $existing === $content || str_contains($existing, self::GENERATED_NOTE)) {
            return;
        }
        throw new RuntimeException(sprintf(
            'Refusing to replace %s: it was not generated (it lacks the "%s" note). Move it, or map the referenced document elsewhere with --ref.',
            $path,
            self::GENERATED_NOTE,
        ));
    }

    /** The proof a deletion was planned with still holds: the file is this package's, in its namespace. */
    private function assertRemovable(PlannedDeletion $deletion): void
    {
        if (!is_file($deletion->path)) {
            return; // gone already: nothing to remove
        }
        $content = file_get_contents($deletion->path);
        $proven = match ($deletion->proof) {
            OwnershipProof::PackageCopy => (new RuntimeServiceCopies())->isPackageCopy(path: $deletion->path, targetNamespace: $deletion->namespace),
            OwnershipProof::GeneratedNote => is_string($content)
                && str_contains($content, self::GENERATED_NOTE)
                && RuntimeServiceCopies::declaresIn(content: $content, className: basename($deletion->path, '.php'), namespace: $deletion->namespace),
        };
        if (!$proven) {
            throw new RuntimeException(sprintf(
                'Refusing to remove %s: it cannot be proven a file this package wrote (%s).',
                $deletion->path,
                $deletion->reason,
            ));
        }
    }
}
