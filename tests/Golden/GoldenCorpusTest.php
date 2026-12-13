<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Rendering\GlobalFunctionImports;
use OpenapiPhpDtoGenerator\Command\Rendering\QualifiedNameImports;
use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Command\Target\Version;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Byte-exact snapshot of the demo corpus, per mode.
 *
 * Every behavioural test in this repository asserts a fragment of one generated file. Nothing
 * asserted the corpus as a whole, so "the output changed" was measured by hand after each change
 * ("corpus delta: zero files", "2637 -> 2231 lines") and absences were invisible: a dead constant
 * that stopped being emitted, a `use` statement that went missing, a helper method that appeared in
 * 29 files instead of 10 — all three were caught by a human reading the output, not by a test.
 *
 * The snapshot fixes that. `OpenApiExamples/example-3.0.yaml` is generated in EVERY mode and compared
 * against a committed text file per mode, so any change to the emitted code shows up as a reviewable
 * diff of the snapshot instead of as silence.
 *
 * The alarm only covers what the spec exercises, so the spec carries a note wherever a schema is there
 * for coverage rather than for realism — `TestPostRequest.code` is a scalar `oneOf` because nothing else
 * in the corpus reaches the emitted branch type matcher or the union-mismatch sentence.
 *
 * Snapshots are text (`.snapshot.txt`), not PHP files: a `.php` snapshot named `Test.php` matches
 * PHPUnit's default test-file suffix and php-cs-fixer would rewrite the very formatting under test.
 *
 * To accept a deliberate change: `UPDATE_GOLDEN_CORPUS=1 vendor/bin/phpunit --filter GoldenCorpus`
 * then read the diff before committing it.
 */
final class GoldenCorpusTest extends TestCase
{
    private const string SPEC = __DIR__ . '/../../OpenApiExamples/example-3.0.yaml';

    /** The OpenAPI 3.1 spellings the demo corpus (3.0) cannot write. */
    private const string SPEC_31 = __DIR__ . '/../../OpenApiExamples/example-3.1.yaml';

    /**
     * A root document, a sibling file and a nested directory, generated through the console command
     * with `--file` naming the root, as README.cli.md runs a split spec.
     */
    private const string SPEC_MULTI_FILE = __DIR__ . '/../../OpenApiExamples/example-multi-file/api.yaml';
    private const string REPOSITORY_ROOT = __DIR__ . '/../../';

    /** Every corpus, by the name a data set gives it. */
    private const array CORPORA = [
        '3.0' => self::SPEC,
        '3.1' => self::SPEC_31,
        'multi-file' => self::SPEC_MULTI_FILE,
    ];
    private const string NAMESPACE = 'GoldenCorpus';
    private const string UPDATE_ENV = 'UPDATE_GOLDEN_CORPUS';

    private string $outputDirectory = '';

    protected function tearDown(): void
    {
        if ($this->outputDirectory === '') {
            return;
        }

        $this->deleteRecursively($this->outputDirectory);
        $this->outputDirectory = '';
    }

    /**
     * Every `example` the corpus states is valid against the schema that states it.
     *
     * The corpus is documentation as much as it is a fixture: each `example` is copied verbatim into
     * the generated docblocks, so a wrong one is printed to every reader of the generated code. One
     * was wrong — `00000000-1111-2222-3333-444455556666` under `format: uuid`, whose variant nibble
     * is `3` where RFC 4122 allows only 8/9/a/b, so the package's own `DtoValidator` refused the
     * value the package's own corpus advertised. It appeared six times.
     *
     * Checking it here rather than fixing the six lines and moving on: the corpus grows, and an
     * example is exactly the kind of value nobody runs through a validator by hand.
     */
    public function testEveryExampleInTheCorpusValidatesAgainstItsOwnSchema(): void
    {
        $spec = [];
        foreach (glob(dirname(self::SPEC) . '/{*,*/*,*/*/*}.yaml', GLOB_BRACE) ?: [] as $file) {
            $spec[substr($file, strlen(dirname(self::SPEC)) + 1)] = Yaml::parseFile($file);
        }
        $validator = new DtoValidator();
        $failures = [];
        $checked = 0;

        $walk = static function (mixed $node, string $path) use (&$walk, $validator, &$failures, &$checked): void {
            if (!is_array($node)) {
                return;
            }

            // A schema node that states its own example. `type`/`format` is what separates a schema
            // from the other places the word "example" appears in an OpenAPI document.
            if (
                array_key_exists('example', $node)
                && (array_key_exists('type', $node) || array_key_exists('format', $node))
            ) {
                $schema = $node;
                unset($schema['example'], $schema['examples'], $schema['description'], $schema['title']);

                $checked++;
                $errors = $validator->validate('example', $node['example'], $schema);
                if ($errors !== []) {
                    $failures[] = sprintf(
                        '%s: %s — %s',
                        $path,
                        json_encode($node['example'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        implode(' | ', $errors),
                    );
                }
            }

            foreach ($node as $key => $child) {
                $walk($child, $path . '/' . $key);
            }
        };

        $walk($spec, '');

        self::assertSame([], $failures, "An example in the corpus fails its own schema:\n" . implode("\n", $failures));
        self::assertGreaterThan(0, $checked, 'the walk found no examples at all — it stopped matching schemas');
    }

    #[DataProvider('modeProvider')]
    public function testCorpusMatchesItsSnapshot(string $mode): void
    {
        $this->assertSnapshot(snapshot: $this->generateCorpusSnapshot(mode: $mode, spec: self::SPEC), snapshotFile: $this->snapshotFile($mode), mode: $mode);
    }

    /**
     * The 3.1 corner (`example-3.1.yaml`): the "X or null" union of a `$ref`, as a property, a list item
     * and a map value — the same generated code as the 3.0 nullable reference.
     */
    #[DataProvider('modeProvider')]
    public function testTheOpenApi31CorpusMatchesItsSnapshot(string $mode): void
    {
        $this->assertSnapshot(
            snapshot: $this->generateCorpusSnapshot(mode: $mode, spec: self::SPEC_31),
            snapshotFile: __DIR__ . '/snapshots/' . $mode . '.openapi31.snapshot.txt',
            mode: $mode,
        );
    }

    /**
     * The multi-file corner (`example-multi-file/`): an object, a discriminated union, an enum and two
     * aliases reached across files and into a nested directory, as a property and as a list item.
     */
    #[DataProvider('modeProvider')]
    public function testTheMultiFileCorpusMatchesItsSnapshot(string $mode): void
    {
        $this->assertSnapshot(
            snapshot: $this->generateCorpusSnapshot(mode: $mode, spec: self::SPEC_MULTI_FILE),
            snapshotFile: __DIR__ . '/snapshots/' . $mode . '.multi-file.snapshot.txt',
            mode: $mode,
        );
    }

    /**
     * One spelling before generation: the 3.1 corner generates exactly what the same document generates
     * written in 3.0, every "X or null" as the idiom `{allOf: [{$ref: X}], nullable: true}`. laravel-data
     * too: a nullable DTO list item is held for the interpreter in either version (null admitted) — a 3.1
     * one stayed the `#[DataCollectionOf]` that has no null case.
     */
    #[DataProvider('modeProvider')]
    public function testTheOpenApi31NullUnionOfAReferenceIsGeneratedAsThe30NullableReference(string $mode): void
    {
        /** @var array<string, mixed> $spec */
        $spec = Yaml::parseFile(self::SPEC_31);
        $spec30 = self::withNullUnionsAsTheNullableIdiom($spec);
        $spec30['openapi'] = '3.0.3';

        $generated = [];
        foreach (['3.1' => $spec, '3.0' => $spec30] as $version => $document) {
            $this->outputDirectory = __DIR__ . '/output-golden-' . $mode . '-' . $version;
            $this->deleteRecursively($this->outputDirectory);
            mkdir($this->outputDirectory, 0o755, true);
            (new GenerateDtoCommand())->generateFromArray(openApi: $document, outputDirectory: $this->outputDirectory, namespace: self::NAMESPACE, mode: $mode);
            $generated[$version] = array_map(static fn(string $path): string => (string)file_get_contents($path), $this->corpusFiles());
            $this->deleteRecursively($this->outputDirectory);
        }

        self::assertNotSame([], $generated['3.1']);
        self::assertSame($generated['3.0'], $generated['3.1']);
    }

    /**
     * Every mode, from `GenerationMode` — so a mode added there gets its own snapshot column here
     * without this suite naming it. The snapshot file is `snapshots/<mode value>.snapshot.txt`, so the
     * enum value is also the file name.
     *
     * @return array<string, array{string}>
     */
    public static function modeProvider(): array
    {
        $provided = [];
        foreach (GenerationMode::cases() as $mode) {
            $provided[$mode->value . ' mode'] = [$mode->value];
        }

        return $provided;
    }

    private static function withNullUnionsAsTheNullableIdiom(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $members = $node[$keyword] ?? null;
            // 3.0 cannot name null: a member naming the corpus's null component is the null it names.
            $members = is_array($members)
                ? array_map(static fn(mixed $member): mixed => $member === ['$ref' => '#/components/schemas/Nothing'] ? ['type' => 'null'] : $member, $members)
                : $members;
            if (!is_array($members) || count($members) !== 2 || !in_array(['type' => 'null'], $members, true)) {
                continue;
            }
            $rest = [];
            foreach ($node as $key => $value) {
                if ($key !== $keyword) {
                    $rest[$key] = $value;
                }
            }
            $reference = array_values(array_filter($members, static fn(mixed $member): bool => $member !== ['type' => 'null']));

            return ['allOf' => $reference, 'nullable' => true] + $rest;
        }

        return array_map(self::withNullUnionsAsTheNullableIdiom(...), $node);
    }

    private function assertSnapshot(string $snapshot, string $snapshotFile, string $mode): void
    {
        if (getenv(self::UPDATE_ENV) !== false) {
            file_put_contents($snapshotFile, $snapshot);
            self::markTestSkipped(sprintf('%s written from the current output (%s mode).', basename($snapshotFile), $mode));
        }

        self::assertFileExists(
            filename: $snapshotFile,
            message: sprintf('Missing snapshot. Run: %s=1 vendor/bin/phpunit --filter GoldenCorpus', self::UPDATE_ENV),
        );

        self::assertSame(
            expected: (string)file_get_contents($snapshotFile),
            actual: $snapshot,
            message: sprintf(
                "Generated %s-mode output differs from %s.\nIf the change is intended: %s=1 vendor/bin/phpunit --filter GoldenCorpus",
                $mode,
                basename($snapshotFile),
                self::UPDATE_ENV,
            ),
        );
    }

    /**
     * The corpus is also the widest lint surface in the repository: one spec exercising most of the
     * emitter. A snapshot compares text and would happily pin unparsable PHP, so parse it too.
     */
    #[DataProvider('corpusModeProvider')]
    public function testEveryGeneratedCorpusFileParses(string $mode, string $spec): void
    {
        $this->generateCorpus(mode: $mode, spec: $spec);

        $errors = [];
        foreach ($this->corpusFiles() as $relativePath => $absolutePath) {
            $output = [];
            $status = 0;
            exec(sprintf('php -l %s 2>&1', escapeshellarg($absolutePath)), $output, $status);
            if ($status !== 0) {
                $errors[$relativePath] = implode("\n", $output);
            }
        }

        self::assertSame([], $errors, sprintf('%s-mode corpus does not parse.', $mode));
    }

    /**
     * A generated class names its OWN framework and no other.
     *
     * The rule is stated in the repository conventions — "the generated code must be dependency-free
     * per mode: runtime DTOs use this package's services, Symfony-mode DTOs use only `symfony/*`,
     * Laravel-mode DTOs use only what ships with the framework" — and until this test it was stated
     * and nothing more. A leak has a real cost: a Laravel application that installs neither
     * `symfony/validator` nor `spatie/laravel-data` gets a class that will not load, and the emitter
     * has four render paths, so a stray import can reach one of them without touching the others.
     *
     * Two imports look like leaks and are not, so they are allowed by name rather than by pattern:
     * `Symfony\Component\HttpFoundation\File\UploadedFile` ships WITH Laravel, and
     * `Psr\Http\Message\UploadedFileInterface` is what yiisoft builds on. Both are the framework the
     * mode already depends on, reached under another vendor's name.
     *
     * The package's own services are the mirror of the same rule: only runtime mode may name them.
     * Every other mode emits a class that validates itself with the framework's own machinery, and an
     * import of `OpenapiPhpDtoGenerator\Service\…` there would drag this package into a
     * runtime dependency it promises not to be.
     */
    #[DataProvider('corpusModeProvider')]
    public function testAGeneratedClassNamesNoForeignFramework(string $mode, string $spec): void
    {
        $foreignByMode = [
            'runtime' => ['Illuminate', 'Spatie', 'Yiisoft', 'Symfony\Component\Validator', 'Symfony\Component\Serializer'],
            'symfony' => ['Illuminate', 'Spatie', 'Yiisoft'],
            'laravel' => ['Spatie', 'Yiisoft', 'Symfony\Component\Validator', 'Symfony\Component\Serializer'],
            'laravel-data' => ['Yiisoft', 'Symfony\Component\Validator', 'Symfony\Component\Serializer'],
            'yii3' => ['Illuminate', 'Spatie', 'Symfony\Component\Validator', 'Symfony\Component\Serializer'],
        ];

        $this->generateCorpus(mode: $mode, spec: $spec);

        $problems = [];
        foreach ($this->corpusFiles() as $relativePath => $absolutePath) {
            $source = (string)file_get_contents($absolutePath);
            preg_match_all('/^use ([\w\\\]+);$/m', $source, $matches);
            /** @var list<string> $imports */
            $imports = $matches[1];

            foreach ($imports as $import) {
                foreach ($foreignByMode[$mode] as $foreign) {
                    if (str_starts_with($import, $foreign . '\\') || $import === $foreign) {
                        $problems[] = sprintf('%s imports %s', $relativePath, $import);
                    }
                }

                // Only runtime mode may name this package at run time.
                if ($mode !== 'runtime' && str_starts_with($import, 'OpenapiPhpDtoGenerator\\')) {
                    $problems[] = sprintf('%s imports %s', $relativePath, $import);
                }
            }
        }

        $this->assertSame([], $problems, $mode . ' mode emitted an import from a framework it does not depend on');
    }

    /**
     * Every global function the generated code calls is imported — none left bare, none written with
     * a leading backslash, and none imported without being called.
     *
     * The rule is not cosmetic. An unqualified call inside a namespace makes PHP look for a namespaced
     * twin that never exists before falling back to the global function; measured on this corpus that
     * costs roughly 29 ns a call, which the fast hydrator pays once per property. `use function`
     * resolves at compile time and measures the same as the backslash, so the import is both the
     * consistent spelling and the free one.
     *
     * This is asserted rather than left to the snapshot because the emitter has FOUR render paths —
     * two Twig call sites for DTOs, one for enums, and yii3's string builder — and the first attempt
     * at this wired up only one of them. A snapshot would have pinned the half-done output as "the
     * output": a missing import reads exactly like a file that never needed one.
     *
     * {@see GlobalFunctionImports::detect()} is what the emitter itself uses, so the test cannot
     * disagree with the emitter about what counts as a call to a global function. What it adds is the
     * other direction — that the group in the file matches that answer exactly.
     */
    #[DataProvider('corpusModeProvider')]
    public function testEveryGlobalFunctionCallIsImported(string $mode, string $spec): void
    {
        $this->generateCorpus(mode: $mode, spec: $spec);

        $problems = [];
        foreach ($this->corpusFiles() as $relativePath => $absolutePath) {
            $source = (string)file_get_contents($absolutePath);

            preg_match_all('/^use function (\w+);$/m', $source, $matches);
            /** @var list<string> $imported */
            $imported = $matches[1];
            $called = GlobalFunctionImports::detect($source);

            foreach (array_diff($called, $imported) as $function) {
                $problems[] = sprintf('%s calls %s() unqualified without importing it', $relativePath, $function);
            }

            foreach (array_diff($imported, $called) as $function) {
                $problems[] = sprintf('%s imports %s() without calling it', $relativePath, $function);
            }

            // A qualified call is the other way to spell the same thing, and it is the spelling this
            // rule replaces. Only a leading backslash counts: the separators inside `\Yiisoft\…\Number`
            // are part of a class name.
            preg_match_all('/(?<![\w\\\])\\\(\w+)\s*\(/', $source, $matches);
            /** @var list<string> $qualified */
            $qualified = $matches[1];
            foreach (array_unique($qualified) as $function) {
                if (!function_exists($function)) {
                    continue;
                }

                $problems[] = sprintf('%s calls \%s(); import it instead', $relativePath, $function);
            }
        }

        self::assertSame([], $problems, sprintf('%s-mode corpus names global functions inconsistently.', $mode));
    }

    /**
     * No class or global constant is spelled fully qualified in code: each is imported, as
     * {@see QualifiedNameImports} does on every render path. A file used to import
     * `Illuminate\Validation\Validator` and still write `\Illuminate\Validation\Validator` three times
     * below it. Strings and docblocks are not code and are not read.
     *
     * Both profiles, so that code only a capability writes is read too.
     */
    #[DataProvider('corpusModeProvider')]
    public function testNoClassOrConstantIsWrittenFullyQualified(string $mode, string $spec): void
    {
        $problems = [];
        foreach (['minimum' => null, 'maximum' => self::maximumTarget($mode)] as $profile => $target) {
            $this->generateCorpus(mode: $mode, spec: $spec, target: $target);
            foreach ($this->corpusFiles() as $relativePath => $absolutePath) {
                foreach (token_get_all((string)file_get_contents($absolutePath)) as $token) {
                    if (is_array($token) && $token[0] === T_NAME_FULLY_QUALIFIED) {
                        $problems[] = sprintf('%s profile, %s:%d writes %s; import it instead', $profile, $relativePath, $token[2], $token[1]);
                    }
                }
            }
        }

        self::assertSame([], $problems, sprintf('%s-mode corpus spells a name fully qualified.', $mode));
    }

    /**
     * The MAXIMUM profile — every PHP and framework capability on — per mode and corpus. A max snapshot
     * (`<mode>[.<corpus>].max.snapshot.txt`) exists only where that profile changes the output; where it
     * does not, the max output must equal the minimum snapshot, so a capability that starts touching a
     * corpus shows up here as a failure instead of as a silently missing snapshot.
     */
    #[DataProvider('corpusModeProvider')]
    public function testTheMaximumProfileMatchesItsSnapshot(string $mode, string $spec): void
    {
        $suffix = match ($spec) {
            self::SPEC_31 => '.openapi31',
            self::SPEC_MULTI_FILE => '.multi-file',
            default => '',
        };
        $minimumFile = __DIR__ . '/snapshots/' . $mode . $suffix . '.snapshot.txt';
        $maximumFile = __DIR__ . '/snapshots/' . $mode . $suffix . '.max.snapshot.txt';
        $snapshot = $this->generateCorpusSnapshot(mode: $mode, spec: $spec, target: self::maximumTarget($mode));
        $minimum = (string)file_get_contents($minimumFile);

        if (getenv(self::UPDATE_ENV) !== false) {
            if ($snapshot === $minimum) {
                if (is_file($maximumFile)) {
                    unlink($maximumFile);
                }
                self::markTestSkipped(sprintf('%s mode: the maximum profile changes nothing here, no max snapshot.', $mode));
            }
            $this->assertSnapshot(snapshot: $snapshot, snapshotFile: $maximumFile, mode: $mode);
        }

        if (!is_file($maximumFile)) {
            self::assertSame(
                expected: $minimum,
                actual: $snapshot,
                message: sprintf(
                    "The maximum profile changes %s-mode output, and %s does not exist.\nIf the change is intended: %s=1 vendor/bin/phpunit --filter GoldenCorpus",
                    $mode,
                    basename($maximumFile),
                    self::UPDATE_ENV,
                ),
            );

            return;
        }

        self::assertNotSame($minimum, $snapshot, sprintf('%s repeats the minimum snapshot: delete it.', basename($maximumFile)));
        $this->assertSnapshot(snapshot: $snapshot, snapshotFile: $maximumFile, mode: $mode);
    }

    /**
     * The maximum-profile output compiles on the PHP running the suite (`php -l`, which also refuses an
     * attribute on a target it does not allow). Only where a max snapshot exists: elsewhere the output is
     * the minimum one, linted above. The maximum profile's PHP is far above 8.5 and writes `clone($x, [...])`,
     * so a suite below 8.5 skips.
     */
    #[DataProvider('corpusModeProvider')]
    public function testEveryMaximumProfileCorpusFileCompiles(string $mode, string $spec): void
    {
        $maximumFiles = glob(__DIR__ . '/snapshots/' . $mode . '*.max.snapshot.txt') ?: [];
        if ($maximumFiles === []) {
            self::markTestSkipped(sprintf('%s mode: the maximum profile changes no corpus.', $mode));
        }
        if (PHP_VERSION_ID < 80500) {
            self::markTestSkipped('The maximum profile writes PHP 8.5 syntax; this suite runs on ' . PHP_VERSION . '.');
        }
        $this->generateCorpus(mode: $mode, spec: $spec, target: self::maximumTarget($mode));

        $errors = [];
        foreach ($this->corpusFiles() as $relativePath => $absolutePath) {
            $output = [];
            $status = 0;
            exec(sprintf('php -l %s 2>&1', escapeshellarg($absolutePath)), $output, $status);
            if ($status !== 0) {
                $errors[$relativePath] = implode("\n", $output);
            }
        }

        self::assertSame([], $errors, sprintf('%s-mode maximum-profile corpus does not compile.', $mode));
    }

    /**
     * Every mode over every corpus, for the checks that read the generated files rather than compare them.
     *
     * @return array<string, array{string, string}>
     */
    public static function corpusModeProvider(): array
    {
        $provided = [];
        foreach (self::CORPORA as $corpus => $spec) {
            foreach (GenerationMode::cases() as $mode) {
                $provided[sprintf('%s corpus, %s mode', $corpus, $mode->value)] = [$mode->value, $spec];
            }
        }

        return $provided;
    }

    private static function maximumTarget(string $mode): Target
    {
        return new Target(
            mode: $mode,
            php: new Version(major: 99, minor: 0),
            framework: $mode === GenerationMode::Runtime->value ? null : new Version(major: 99, minor: 0),
        );
    }

    /**
     * Two enum templates, and the axis that justifies them: does the enum carry this package's runtime
     * interface, or is it a plain backed enum?
     *
     * Runtime mode needs the interface, the other four do not — and the four then produce the SAME
     * file, byte for byte. Asserted rather than assumed, because the code that chooses the template
     * once called that answer `$isSymfony` and read it out of `enum.symfony.php.twig`: a name that was
     * false for Laravel, laravel-data and Yii3 alike. If a mode ever needs its own enum shape, this
     * fails and a third template becomes the honest answer.
     */
    public function testEveryModeWithoutTheRuntimeInterfaceEmitsTheSameEnum(): void
    {
        $enumsByMode = [];
        foreach (GenerationMode::cases() as $mode) {
            $this->generateCorpus($mode->value);

            $enums = [];
            foreach ($this->corpusFiles() as $relativePath => $absolutePath) {
                $source = (string)file_get_contents($absolutePath);
                if (preg_match('/^enum \w+/m', $source) === 1) {
                    $enums[$relativePath] = $source;
                }
            }
            $enumsByMode[$mode->value] = $enums;

            $this->deleteRecursively($this->outputDirectory);
        }

        self::assertNotSame([], $enumsByMode[GenerationMode::reference()->value], 'the corpus has no enum to compare');

        $standalone = array_diff_key($enumsByMode, [GenerationMode::reference()->value => true]);
        $first = array_key_first($standalone);
        foreach ($standalone as $mode => $enums) {
            self::assertSame(
                expected: $standalone[$first],
                actual: $enums,
                message: sprintf('%s mode emits a different enum from %s mode — the one axis has grown a second one', $mode, $first),
            );
        }

        self::assertNotSame(
            expected: $standalone[$first],
            actual: $enumsByMode[GenerationMode::reference()->value],
            message: 'runtime mode must differ: it is the only one that carries the runtime interface',
        );
    }

    private function generateCorpusSnapshot(string $mode, string $spec = self::SPEC, ?Target $target = null): string
    {
        $this->generateCorpus(mode: $mode, spec: $spec, target: $target);

        $files = $this->corpusFiles();
        $inventory = array_keys($files);

        $lines = 0;
        foreach ($files as $absolutePath) {
            $lines += count(explode("\n", rtrim((string)file_get_contents($absolutePath), "\n")));
        }

        // The header is the part a reviewer reads first: a file appearing, disappearing or growing
        // is visible in the diff without scrolling through the bodies.
        $snapshot = sprintf(
            "# %s mode — %d files, %d lines\n# spec: %s, namespace: %s\n#\n",
            $mode,
            count($files),
            $lines,
            self::repositoryPath($spec),
            self::NAMESPACE,
        );

        foreach ($inventory as $relativePath) {
            $snapshot .= '# ' . $relativePath . "\n";
        }

        foreach ($files as $relativePath => $absolutePath) {
            $snapshot .= sprintf(
                "\n===== %s =====\n%s\n",
                $relativePath,
                rtrim((string)file_get_contents($absolutePath), "\n"),
            );
        }

        return $snapshot;
    }

    private function generateCorpus(string $mode, string $spec = self::SPEC, ?Target $target = null): void
    {
        $this->outputDirectory = __DIR__ . '/output-golden-' . $mode;
        $this->deleteRecursively($this->outputDirectory);
        mkdir($this->outputDirectory, 0o755, true);

        $specFile = realpath($spec);
        self::assertIsString($specFile, 'Demo spec not found: ' . $spec);

        if ($spec === self::SPEC_MULTI_FILE) {
            $command = new CommandTester(new GenerateDtoCommand());
            $versions = $target === null ? [] : [
                '--php' => $target->php->toString(),
                '--mode' => $target->framework === null ? $mode : $mode . ':' . $target->framework->toString(),
                // The maximum profile turns every option on: the wire validation recipe of symfony and yii3 too.
                ...(in_array($mode, ['symfony', 'yii3'], true) ? ['--wire-validation' => true] : []),
            ];
            $exitCode = $command->execute([
                '--file' => $specFile,
                '--directory' => $this->outputDirectory,
                '--namespace' => self::NAMESPACE,
                '--mode' => $mode,
                ...$versions,
            ]);
            self::assertSame(0, $exitCode, $command->getDisplay());

            return;
        }

        /** @var array<string, mixed> $openApi */
        $openApi = Yaml::parseFile($specFile);

        $generator = new GenerateDtoCommand();
        if ($target !== null) {
            $generator->useTarget($target);
            $generator->withWireValidation();
        }
        // The return value is the number of generated classes, not an exit code.
        $generatedCount = $generator->generateFromArray(
            openApi: $openApi,
            outputDirectory: $this->outputDirectory,
            namespace: self::NAMESPACE,
            mode: $mode,
        );

        self::assertGreaterThan(0, $generatedCount, sprintf('Generation produced nothing in %s mode.', $mode));
    }

    /**
     * Relative path => absolute path, sorted, so the snapshot does not depend on directory order.
     *
     * @return array<string, string>
     */
    private function corpusFiles(): array
    {
        $files = [];
        $walk = static function (string $directory, string $prefix) use (&$walk, &$files): void {
            $entries = scandir($directory);
            if ($entries === false) {
                return;
            }
            sort($entries, SORT_STRING);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $directory . DIRECTORY_SEPARATOR . $entry;
                if (is_dir($path)) {
                    $walk($path, $prefix . $entry . '/');
                    continue;
                }
                $files[$prefix . $entry] = $path;
            }
        };
        $walk($this->outputDirectory, '');

        return $files;
    }

    /** The spec as the header names it: its path from the repository root. */
    private static function repositoryPath(string $spec): string
    {
        $root = realpath(self::REPOSITORY_ROOT);
        $file = realpath($spec);
        self::assertIsString($root);
        self::assertIsString($file);

        return substr($file, strlen($root) + 1);
    }

    private function snapshotFile(string $mode): string
    {
        return __DIR__ . '/snapshots/' . $mode . '.snapshot.txt';
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->deleteRecursively($path);
                continue;
            }
            @unlink($path);
        }
        @rmdir($directory);
    }
}
