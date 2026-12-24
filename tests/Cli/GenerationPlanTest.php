<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GeneratedClassFilter;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DtoGenerator;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationPlan;
use OpenapiPhpDtoGenerator\Command\Generation\OwnershipProof;
use OpenapiPhpDtoGenerator\Command\Generation\PlannedDeletion;
use OpenapiPhpDtoGenerator\Command\Generation\PlannedFile;
use OpenapiPhpDtoGenerator\Command\Generation\PlannedFileKind;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;
use OpenapiPhpDtoGenerator\Command\Target\Emission\EmitterProfileFactory;
use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The CLI and the PHP API build one kind of plan and hand it to one check and one executor: the same
 * inputs give the same files and the same refusals either way, a second identical run changes no byte,
 * and a plan-only run writes nothing.
 */
final class GenerationPlanTest extends TestCase
{
    private const string HAND_WRITTEN = "<?php\n\nnamespace Shared;\n\nfinal class DtoValidator\n{\n}\n";

    private string $root = '';

    private string $workingDirectory = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-plan-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/specs', 0o775, true);
        file_put_contents($this->root . '/specs/Alpha.json', (string)json_encode(self::document('Widget')));
        file_put_contents($this->root . '/specs/Beta.json', (string)json_encode(self::document('Gadget')));
        $this->workingDirectory = (string)getcwd();
        chdir($this->root);
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        SoakHarness::deleteRecursively($this->root);
    }

    /**
     * @param array<string, string|bool> $cliOptions
     * @param callable(GenerateDtoCommand, string): void $api
     */
    #[DataProvider('setups')]
    public function testTheCliAndTheApiWriteTheSameTree(array $cliOptions, callable $api): void
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute(self::absoluteOptions($cliOptions, $this->root));
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $cli = $this->outputTree();
        $this->assertNotSame([], $cli);

        $this->removeOutput();
        $api(new GenerateDtoCommand(), $this->root);

        $this->assertSame($cli, $this->outputTree());
    }

    /**
     * @return iterable<string, array{0: array<string, string|bool>, 1: callable(GenerateDtoCommand, string): void}>
     */
    public static function setups(): iterable
    {
        yield 'one document' => [
            ['--file' => 'specs/Alpha.json', '--directory' => 'gen', '--namespace' => 'Review'],
            static function (GenerateDtoCommand $command, string $root): void {
                $command->generateFromFile(filePath: $root . '/specs/Alpha.json', outputDirectory: $root . '/gen', namespace: 'Review');
            },
        ];
        yield 'laravel with its FormRequest' => [
            ['--file' => 'specs/Alpha.json', '--directory' => 'gen', '--namespace' => 'Review', '--mode' => 'laravel'],
            static function (GenerateDtoCommand $command, string $root): void {
                $command->generateFromFile(filePath: $root . '/specs/Alpha.json', outputDirectory: $root . '/gen', namespace: 'Review', mode: 'laravel');
            },
        ];
        yield 'symfony with a traits directory' => [
            ['--file' => 'specs/Alpha.json', '--directory' => 'gen', '--namespace' => 'Review', '--mode' => 'symfony', '--traits-directory' => 'shared', '--traits-namespace' => 'Shared'],
            static function (GenerateDtoCommand $command, string $root): void {
                $command->useSharedTraits(directory: $root . '/shared', namespace: 'Shared');
                $command->generateFromFile(filePath: $root . '/specs/Alpha.json', outputDirectory: $root . '/gen', namespace: 'Review', mode: 'symfony');
            },
        ];
        yield 'a services directory' => [
            ['--file' => 'specs/Alpha.json', '--directory' => 'gen', '--namespace' => 'Review', '--runtime-services-directory' => 'shared', '--runtime-services-namespace' => 'Shared'],
            static function (GenerateDtoCommand $command, string $root): void {
                $command->generatedDtoInterfaceImportFqcn = 'Shared\GeneratedDtoInterface';
                $command->unsetValueImportFqcn = 'Shared\UnsetValue';
                $command->generateFromFile(filePath: $root . '/specs/Alpha.json', outputDirectory: $root . '/gen', namespace: 'Review');
                $command->copyCommonServices(outputDirectory: $root . '/gen', namespace: 'Review', dtoGeneratorDirectory: $root . '/shared', dtoGeneratorNamespace: 'Shared');
            },
        ];
        yield 'a mask run' => [
            ['--file' => 'specs/*.json', '--directory' => 'gen/{1}', '--namespace' => 'Review\{1}'],
            static function (GenerateDtoCommand $command, string $root): void {
                foreach (['Alpha', 'Beta'] as $name) {
                    $command->generateFromFile(filePath: $root . '/specs/' . $name . '.json', outputDirectory: $root . '/gen/' . $name, namespace: 'Review\\' . $name);
                }
            },
        ];
    }

    /**
     * @param callable(GenerateDtoCommand, string): void $api
     * @param array<string, string|bool> $cliOptions
     */
    #[DataProvider('refusals')]
    public function testTheCliAndTheApiRefuseAlike(callable $arrange, array $cliOptions, callable $api): void
    {
        $arrange($this->root);
        $before = $this->tree($this->root);

        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute(self::absoluteOptions($cliOptions, $this->root));
        $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($before, $this->tree($this->root), 'the refused CLI run changed nothing');

        try {
            $api(new GenerateDtoCommand(), $this->root);
            $this->fail('the API takes what the CLI refuses');
        } catch (RuntimeException $exception) {
            $display = (string)preg_replace('/\s+|\[ERROR\]/', '', $tester->getDisplay());
            $this->assertStringContainsString((string)preg_replace('/\s+/', '', $exception->getMessage()), $display);
        }
        $this->assertSame(
            array_intersect_key($before, $this->tree($this->root)),
            array_intersect_key($this->tree($this->root), $before),
            'no file there before is changed by the refused API run',
        );
    }

    /**
     * @return iterable<string, array{0: callable(string): void, 1: array<string, string|bool>, 2: callable(GenerateDtoCommand, string): void}>
     */
    public static function refusals(): iterable
    {
        yield 'the output directory holds the document' => [
            static function (string $root): void {
                mkdir($root . '/gen');
                copy($root . '/specs/Alpha.json', $root . '/gen/Alpha.json');
            },
            ['--file' => 'gen/Alpha.json', '--directory' => 'gen', '--namespace' => 'Review'],
            static function (GenerateDtoCommand $command, string $root): void {
                $command->generateFromFile(filePath: $root . '/gen/Alpha.json', outputDirectory: $root . '/gen', namespace: 'Review');
            },
        ];
        yield 'a hand-written class in the services directory' => [
            static function (string $root): void {
                mkdir($root . '/shared');
                file_put_contents($root . '/shared/DtoValidator.php', self::HAND_WRITTEN);
            },
            ['--file' => 'specs/Alpha.json', '--directory' => 'gen', '--namespace' => 'Review', '--runtime-services-directory' => 'shared', '--runtime-services-namespace' => 'Shared'],
            static function (GenerateDtoCommand $command, string $root): void {
                $command->copyCommonServices(outputDirectory: $root . '/gen', namespace: 'Review', dtoGeneratorDirectory: $root . '/shared', dtoGeneratorNamespace: 'Shared');
            },
        ];
        yield 'a hand-written class where a mapped class goes' => [
            static function (string $root): void {
                mkdir($root . '/mapped');
                file_put_contents($root . '/specs/Alpha.json', (string)json_encode(self::referencingDocument()));
                file_put_contents($root . '/specs/common.json', (string)json_encode(['components' => ['schemas' => [
                    'Shade' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
                ]]]));
                file_put_contents($root . '/mapped/Shade.php', "<?php\n\nnamespace Mapped;\n\nfinal class Shade\n{\n}\n");
            },
            ['--file' => 'specs/Alpha.json', '--directory' => 'gen', '--namespace' => 'Review', '--ref' => ['specs/common.json=mapped=Mapped']],
            static function (GenerateDtoCommand $command, string $root): void {
                $command->setExternalRefMappings(refDirectoryPairs: [$root . '/specs/common.json=' . $root . '/mapped=Mapped'], refNamespacePairs: []);
                $command->generateFromFile(filePath: $root . '/specs/Alpha.json', outputDirectory: $root . '/gen', namespace: 'Review');
            },
        ];
    }

    /** Run twice with the same options — services and traits in shared directories included — not a byte moves. */
    public function testASecondIdenticalRunChangesNoBytes(): void
    {
        $runs = [
            ['--file' => 'specs/*.json', '--directory' => 'gen/{1}', '--namespace' => 'Review\{1}', '--runtime-services-directory' => 'services', '--runtime-services-namespace' => 'Shared'],
            ['--file' => 'specs/*.json', '--directory' => 'sym/{1}', '--namespace' => 'Sym\{1}', '--mode' => 'symfony', '--traits-directory' => 'traits', '--traits-namespace' => 'Traits'],
        ];
        foreach ($runs as $options) {
            $this->assertSame(0, $this->execute($options)->getStatusCode());
        }
        $first = $this->tree($this->root);
        foreach ($runs as $options) {
            $this->assertSame(0, $this->execute($options)->getStatusCode());
        }

        $this->assertSame($first, $this->tree($this->root));
        $this->assertSame([], glob($this->root . '/*/.openapi-*') ?: []);
    }

    /**
     * The plan-only run computes and checks everything the run would publish, and writes nothing; what it
     * plans is exactly what the real run then writes.
     */
    public function testAPlanOnlyRunWritesNothing(): void
    {
        $before = $this->tree($this->root);
        $plan = $this->planOnly(mode: 'laravel', file: $this->root . '/specs/Alpha.json');

        $this->assertSame($before, $this->tree($this->root));
        $kinds = [];
        foreach ($plan->files as $file) {
            $kinds[$file->fqcn] = [$file->kind, $file->owner];
        }
        $this->assertSame([PlannedFileKind::Dto, null], $kinds['Review\Widget'] ?? null);
        $this->assertSame([PlannedFileKind::Companion, 'Review\Widget'], $kinds['Review\WidgetFormRequest'] ?? null);
        $this->assertContains((string)realpath($this->root . '/specs/Alpha.json'), $plan->inputDocuments);

        $this->assertSame(0, $this->execute(['--file' => 'specs/Alpha.json', '--directory' => 'gen', '--namespace' => 'Review', '--mode' => 'laravel', '--no-generator-version' => true])->getStatusCode());
        $written = [];
        foreach ($plan->files as $path => $file) {
            $written[$path] = (string)file_get_contents($path);
        }
        $this->assertSame($plan->contents(), $written);
        $this->assertCount(count($plan->files), array_filter($this->outputTree(), static fn(string $content): bool => $content !== '/'));
    }

    /** A plan-only run refuses what the real one refuses — before anything is written, as the real one does. */
    public function testAPlanOnlyRunRefusesWhatThePublicationWould(): void
    {
        mkdir($this->root . '/gen');
        copy($this->root . '/specs/Alpha.json', $this->root . '/gen/Alpha.json');
        $before = $this->tree($this->root);

        try {
            $this->planOnly(mode: 'runtime', file: $this->root . '/gen/Alpha.json');
            $this->fail('the plan holds the input document');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('contains the input document', $exception->getMessage());
        }
        $this->assertSame($before, $this->tree($this->root));
    }

    /** The plan the PHP API publishes is the plan the CLI publishes for the same document. */
    #[DataProvider('modes')]
    public function testTheApiAndTheCliPlanAlike(string $mode): void
    {
        $file = $this->root . '/specs/Alpha.json';
        $generator = new DtoGenerator(config: self::config($mode), capabilities: Capabilities::of(Target::minimum($mode)), deferOutputPublication: true);
        $generator->generateFromFile(filePath: $file, outputDirectory: $this->root . '/gen', namespace: 'Review');

        $this->assertEquals(self::described($generator->plan()), self::described($this->planOnly(mode: $mode, file: $file)));
        $this->assertSame([], $this->outputTree());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function modes(): iterable
    {
        foreach (GenerateDtoCommand::ATTRIBUTE_MODES as $mode) {
            yield $mode => [$mode];
        }
    }

    /**
     * `--only` keeps a companion with its DTO because the plan says whose it is; a schema that only has
     * a companion's name is a class of its own.
     */
    public function testTheFilterReadsCompanionsFromThePlan(): void
    {
        $plan = new GenerationPlan(inputDocuments: [], files: [
            '/x/Widget.php' => new PlannedFile(path: '/x/Widget.php', content: "<?php\nnamespace R;\nfinal class Widget {}\n", kind: PlannedFileKind::Dto, fqcn: 'R\Widget'),
            '/x/WidgetFormRequest.php' => new PlannedFile(path: '/x/WidgetFormRequest.php', content: "<?php\nnamespace R;\nfinal class WidgetFormRequest {}\n", kind: PlannedFileKind::Companion, fqcn: 'R\WidgetFormRequest', owner: 'R\Widget'),
            '/x/GadgetFormRequest.php' => new PlannedFile(path: '/x/GadgetFormRequest.php', content: "<?php\nnamespace R;\nfinal class GadgetFormRequest {}\n", kind: PlannedFileKind::Dto, fqcn: 'R\GadgetFormRequest'),
            '/s/DtoValidator.php' => new PlannedFile(path: '/s/DtoValidator.php', content: "<?php\nnamespace S;\nfinal class DtoValidator {}\n", kind: PlannedFileKind::ServiceCopy, fqcn: 'S\DtoValidator', owner: PlannedFile::PACKAGE_OWNER),
        ], ownedDirectories: ['/x']);

        $kept = (new GeneratedClassFilter(only: ['Widget'], exclude: []))->filter($plan);
        $this->assertSame(['/x/Widget.php', '/x/WidgetFormRequest.php', '/s/DtoValidator.php'], array_keys($kept->files));

        $kept = (new GeneratedClassFilter(only: ['GadgetFormRequest'], exclude: []))->filter($plan);
        $this->assertSame(['/x/GadgetFormRequest.php', '/s/DtoValidator.php'], array_keys($kept->files));
    }

    /**
     * Two documents of one mask run that write one path with different bytes are refused, and nothing is
     * written: whichever came last would have won.
     */
    public function testAMaskRunWhoseDocumentsWriteOnePathDifferentlyIsRefused(): void
    {
        $other = self::document('Widget');
        $other['components']['schemas']['Widget']['properties']['size'] = ['type' => 'integer'];
        file_put_contents($this->root . '/specs/Beta.json', (string)json_encode($other));
        $before = $this->tree($this->root);

        $tester = $this->execute(['--file' => 'specs/*.json', '--directory' => 'gen', '--namespace' => 'Review']);

        $this->assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString('Widget.php differently from a document before it', $display);
        $this->assertSame($before, $this->tree($this->root), 'the refused run wrote nothing');
    }

    /** The same bytes planned by two documents are one file, and merging keeps it once. */
    public function testAMergeOfTheSameBytesKeepsOneFile(): void
    {
        $file = new PlannedFile(path: '/x/Widget.php', content: "<?php\n", kind: PlannedFileKind::Dto, fqcn: 'R\Widget');
        $first = new GenerationPlan(inputDocuments: ['/a.json'], files: ['/x/Widget.php' => $file], ownedDirectories: ['/x']);
        $merged = $first->merge(next: new GenerationPlan(inputDocuments: ['/b.json'], files: ['/x/Widget.php' => $file], ownedDirectories: ['/x']), nextDocument: '/b.json');

        $this->assertSame(['/x/Widget.php'], array_keys($merged->files));
        $this->assertSame(['/a.json', '/b.json'], $merged->inputDocuments);

        $differs = new PlannedFile(path: '/x/Widget.php', content: "<?php\n// other\n", kind: PlannedFileKind::Dto, fqcn: 'R\Widget');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/b.json: generates /x/Widget.php differently from a document before it.');
        $first->merge(next: new GenerationPlan(inputDocuments: ['/b.json'], files: ['/x/Widget.php' => $differs], ownedDirectories: ['/x']), nextDocument: '/b.json');
    }

    /**
     * A file one document of the run finds stale is not removed when another document writes it again: the
     * plan never deletes a path it writes, however the deletion and the file came together.
     */
    public function testAPlanNeverDeletesAPathItWrites(): void
    {
        $deletion = static fn(string $path): PlannedDeletion => new PlannedDeletion(path: $path, reason: 'stale', proof: OwnershipProof::GeneratedNote, namespace: 'R');
        $file = new PlannedFile(path: '/x/Widget.php', content: "<?php\n", kind: PlannedFileKind::Dto, fqcn: 'R\Widget');

        $plan = new GenerationPlan(
            inputDocuments: [],
            files: ['/x/Widget.php' => $file],
            ownedDirectories: ['/x'],
            deletions: ['/x/Widget.php' => $deletion('/x/Widget.php'), '/x/Gadget.php' => $deletion('/x/Gadget.php')],
        );
        $this->assertSame(['/x/Gadget.php'], array_keys($plan->deletions));

        // One document finds the file stale, the next one writes it.
        $stale = new GenerationPlan(inputDocuments: [], files: [], ownedDirectories: ['/x'], deletions: ['/x/Widget.php' => $deletion('/x/Widget.php')]);
        $merged = $stale->merge(next: new GenerationPlan(inputDocuments: [], files: ['/x/Widget.php' => $file], ownedDirectories: ['/x']), nextDocument: '/b.json');
        $this->assertSame([], $merged->deletions);
        $this->assertSame(['/x/Widget.php'], array_keys($merged->files));
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $schema): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => $schema, 'version' => '1.0.0'],
            'paths' => ['/api/test/' . strtolower($schema) => ['post' => [
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                $schema => ['type' => 'object', 'required' => ['color'], 'properties' => [
                    'color' => ['type' => 'string', 'minLength' => 1],
                    'shape' => ['type' => 'string', 'enum' => ['round', 'square']],
                ]],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function referencingDocument(): array
    {
        $document = self::document('Widget');
        $document['components']['schemas']['Widget']['properties']['shade'] = ['$ref' => 'common.json#/components/schemas/Shade'];

        return $document;
    }

    private static function config(string $mode): GenerationConfig
    {
        $capabilities = Capabilities::of(Target::minimum($mode));

        return new GenerationConfig(
            mode: $mode,
            emitterProfile: EmitterProfileFactory::create($capabilities),
            refOutputDirectoryMap: [],
            refNamespaceMap: [],
            symfonyPathParams: false,
            wireValidation: false,
            laravelFormRequest: true,
            traitsPlacement: null,
            extraOutputRoots: [],
            generatedDtoInterfaceImportFqcn: 'OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface',
            unsetValueImportFqcn: 'OpenapiPhpDtoGenerator\Contract\UnsetValue',
            classExists: static fn(string $class): bool => class_exists($class) || interface_exists($class),
        );
    }

    private function planOnly(string $mode, string $file): GenerationPlan
    {
        $config = self::config($mode);
        $generator = new DtoGenerator(config: $config, capabilities: Capabilities::of(Target::minimum($mode)));

        return DtoGenerator::generateDocuments(
            config: $config,
            capabilities: Capabilities::of(Target::minimum($mode)),
            documents: $generator->resolveDocuments(file: $file, directory: $this->root . '/gen', namespace: 'Review'),
            namesDocumentInErrors: false,
            filter: new GeneratedClassFilter(only: [], exclude: []),
            dtoGeneratorDirectory: null,
            dtoGeneratorNamespace: null,
            withPsr7: false,
            traitsPlacement: null,
            planOnly: true,
        )['plan'];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function described(GenerationPlan $plan): array
    {
        $files = [];
        foreach ($plan->files as $path => $file) {
            $files[$path] = [
                'kind' => $file->kind,
                'fqcn' => $file->fqcn,
                'source' => $file->sourceDocument,
                'owner' => $file->owner,
                'traits' => $file->traits,
                'replaces' => $file->replaces,
                'content' => $file->content,
            ];
        }

        return ['files' => $files, 'owned' => $plan->ownedDirectories, 'deletions' => $plan->deletions, 'inputs' => $plan->inputDocuments, 'warnings' => $plan->warnings];
    }

    /**
     * Relative paths of the CLI options turned absolute, as the API is called — both read one tree.
     *
     * @param array<string, string|bool|list<string>> $options
     * @return array<string, string|bool|list<string>>
     */
    private static function absoluteOptions(array $options, string $root): array
    {
        foreach (['--file', '--directory', '--traits-directory', '--runtime-services-directory'] as $option) {
            if (is_string($options[$option] ?? null)) {
                $options[$option] = $root . '/' . $options[$option];
            }
        }
        if (is_array($options['--ref'] ?? null)) {
            $options['--ref'] = array_map(static fn(string $mapping): string => (string)preg_replace('~^([^=]+)=([^=]+)=~', $root . '/$1=' . $root . '/$2=', $mapping), $options['--ref']);
        }

        return $options;
    }

    /**
     * @param array<string, string|bool|list<string>> $options
     */
    private function execute(array $options): CommandTester
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute(self::absoluteOptions($options, $this->root));

        return $tester;
    }

    /**
     * Everything but the documents: relative path => contents.
     *
     * @return array<string, string>
     */
    private function outputTree(): array
    {
        return array_filter(
            array: $this->tree($this->root),
            callback: static fn(string $path): bool => !str_starts_with($path, 'specs/'),
            mode: ARRAY_FILTER_USE_KEY,
        );
    }

    private function removeOutput(): void
    {
        foreach ((array)scandir($this->root) as $entry) {
            if (is_string($entry) && !in_array($entry, ['.', '..', 'specs'], true)) {
                SoakHarness::deleteRecursively($this->root . '/' . $entry);
            }
        }
    }

    /**
     * Relative path => contents of every file, and `/` for every directory, below `$directory`, sorted.
     *
     * @return array<string, string>
     */
    private function tree(string $directory, string $prefix = ''): array
    {
        $tree = [];
        foreach ((array)scandir($directory) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path)) {
                $tree[$prefix . $entry . '/'] = '/';
                $tree = [...$tree, ...$this->tree($path, $prefix . $entry . '/')];
            } else {
                $tree[$prefix . $entry] = (string)file_get_contents($path);
            }
        }
        ksort($tree);

        return $tree;
    }
}
