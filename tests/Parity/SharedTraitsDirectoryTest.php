<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `--traits-directory` writes the framework modes' traits once, and every DTO imports them from there,
 * where by default each namespace of DTOs gets a copy of its own. A consumer with sixty spec namespaces had
 * sixty identical copies per mode. The shared copy must be the bytes a per-namespace copy has (but for the
 * namespace line), whichever run writes it; the guards of the per-namespace copy still hold.
 */
final class SharedTraitsDirectoryTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-shared-traits';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('traits')]
    public function testEveryDocumentImportsTheOneSharedCopy(string $mode, string $trait): void
    {
        $namespace = 'SharedTraits' . substr(md5($mode . $trait), 0, 10);
        $root = $this->documents($namespace);
        $traits = $root . '/traits';

        $this->runDocument(root: $root, document: 'main', directory: $root . '/per-namespace', namespace: $namespace, mode: $mode);
        $perNamespace = (string)file_get_contents($root . '/per-namespace/Main/' . $trait . '.php');

        $this->runDocument(root: $root, document: 'main', directory: $root . '/shared', namespace: $namespace, mode: $mode, traits: $traits);
        $shared = (string)file_get_contents($traits . '/' . $trait . '.php');
        $this->assertSame(
            expected: str_replace('namespace ' . $namespace . '\Main;', 'namespace ' . $namespace . '\Traits;', $perNamespace),
            actual: $shared,
            message: 'the shared copy is the per-namespace one, in its own namespace',
        );

        // The other document writes the same bytes: whichever run is last decides nothing.
        $this->runDocument(root: $root, document: 'ext', directory: $root . '/shared', namespace: $namespace, mode: $mode, traits: $traits);
        $this->assertSame($shared, (string)file_get_contents($traits . '/' . $trait . '.php'));

        foreach (['Main', 'Ext'] as $directory) {
            $listed = scandir($root . '/shared/' . $directory);
            $this->assertIsArray($listed);
            $this->assertSame([], preg_grep('/^OpenApi\w+\.php$/', $listed), 'no copy next to the DTOs');
        }
        $toy = (string)file_get_contents($root . '/shared/Ext/Toy.php');
        $this->assertStringContainsString("\nuse " . $namespace . '\Traits\\' . $trait . ";\n", $toy);
        $this->assertStringContainsString("\n    use " . $trait . ";\n", $toy);

        // Loading a class resolves its traits: a wrong import is a fatal error here.
        $this->registerAutoloader(namespace: $namespace, root: $root . '/shared', traits: $traits);
        foreach (['Main\Holder', 'Ext\Toy', 'Ext\Mat'] as $class) {
            $this->assertTrue(class_exists($namespace . '\\' . $class), $class);
        }
        $this->assertTrue(trait_exists($namespace . '\Traits\\' . $trait, false));
        if (str_ends_with($trait, 'Validation')) {
            // Its two parts are written beside it and loaded with it.
            foreach (['KeywordChecks', 'FormatChecks'] as $part) {
                $partTrait = substr($trait, 0, -strlen('Validation')) . $part;
                $this->assertFileExists($traits . '/' . $partTrait . '.php');
                $this->assertTrue(trait_exists($namespace . '\Traits\\' . $partTrait, false));
            }
        }
    }

    #[DataProvider('traitsAndValidationParts')]
    public function testASchemaNamedLikeTheTraitInTheTraitsNamespaceFailsClearly(string $mode, string $trait): void
    {
        $namespace = 'SharedTraitCollision' . substr(md5($mode . $trait), 0, 10);
        $directory = $this->collisionDocument(name: $namespace, trait: $trait);

        $tester = $this->generate(directory: $directory, namespace: $namespace, mode: $mode, traitsNamespace: $namespace);

        $this->assertNotSame(0, $tester->getStatusCode());
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString($trait, $display);
        $this->assertStringContainsString(preg_match('/(?:Validation|Checks)$/', $trait) === 1 ? 'validation trait' : 'wire-format trait', $display);
        $this->assertDirectoryDoesNotExist($directory . '/out');
        $this->assertDirectoryDoesNotExist($directory . '/traits');
    }

    #[DataProvider('traitsAndValidationParts')]
    public function testASchemaNamedLikeTheTraitElsewhereLoadsBesideIt(string $mode, string $trait): void
    {
        $namespace = 'SharedTraitAlias' . substr(md5($mode . $trait), 0, 10);
        $directory = $this->collisionDocument(name: $namespace, trait: $trait);

        $tester = $this->generate(directory: $directory, namespace: $namespace, mode: $mode, traitsNamespace: $namespace . '\Traits');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->registerAutoloader(namespace: $namespace, root: $directory . '/out', traits: $directory . '/traits');
        $this->assertTrue(class_exists($namespace . '\Toy'));
        $this->assertTrue(class_exists($namespace . '\\' . $trait));
        $this->assertTrue(trait_exists($namespace . '\Traits\\' . $trait, false));
    }

    /**
     * The traits and the two parts the validation trait `use`s (`…KeywordChecks`, `…FormatChecks`):
     * a schema may be named like none of them.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function traitsAndValidationParts(): iterable
    {
        yield from self::traits();
        foreach (['symfony' => 'OpenApiSymfonyValidation', 'laravel' => 'OpenApiLaravelValidation', 'laravel-data' => 'OpenApiLaravelValidation', 'yii3' => 'OpenApiYii3Validation'] as $mode => $validation) {
            foreach (['KeywordChecks' => 'keyword checks', 'FormatChecks' => 'format checks'] as $part => $label) {
                yield $mode . ' ' . $label => [$mode, substr($validation, 0, -strlen('Validation')) . $part];
            }
        }
    }

    /**
     * A project that switches to `--traits-directory` keeps the copies an earlier run wrote into its `--ref`
     * targets — only `--directory` is regenerated whole — so the run names each one to delete.
     */
    #[DataProvider('traits')]
    public function testACopyLeftInARefTargetIsNamedWhenSwitchingToTheTraitsDirectory(string $mode, string $trait): void
    {
        $namespace = 'StaleTraits' . substr(md5($mode . $trait), 0, 10);
        $root = $this->documents($namespace);

        $this->runDocument(root: $root, document: 'main', directory: $root . '/out', namespace: $namespace, mode: $mode);
        $this->assertFileExists($root . '/out/Ext/' . $trait . '.php');

        $display = $this->runDocument(root: $root, document: 'main', directory: $root . '/out', namespace: $namespace, mode: $mode, traits: $root . '/traits');
        // The console wraps a long path anywhere: compared without whitespace.
        $display = (string)preg_replace('/\s+/', '', $display);
        $this->assertStringContainsString('/out/Ext/' . $trait . '.phpisacopyofasharedtrait', $display);
        $this->assertStringNotContainsString('/out/Main/', $display, 'the --directory copy is gone with the regeneration');

        // Deleted, nothing is said any more.
        unlink($root . '/out/Ext/' . $trait . '.php');
        $display = $this->runDocument(root: $root, document: 'main', directory: $root . '/out', namespace: $namespace, mode: $mode, traits: $root . '/traits');
        $this->assertStringNotContainsString('/' . $trait . '.phpisacopy', (string)preg_replace('/\s+/', '', $display));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function traits(): iterable
    {
        yield 'symfony validation' => ['symfony', 'OpenApiSymfonyValidation'];
        yield 'symfony wire format' => ['symfony', 'OpenApiSymfonyWireFormat'];
        yield 'laravel validation' => ['laravel', 'OpenApiLaravelValidation'];
        yield 'laravel wire format' => ['laravel', 'OpenApiLaravelWireFormat'];
        yield 'laravel-data validation' => ['laravel-data', 'OpenApiLaravelValidation'];
        yield 'laravel-data wire format' => ['laravel-data', 'OpenApiLaravelDataWireFormat'];
        yield 'yii3 validation' => ['yii3', 'OpenApiYii3Validation'];
        yield 'yii3 wire format' => ['yii3', 'OpenApiYii3WireFormat'];
    }

    public function testAHandWrittenFileInTheTraitsDirectoryIsNotReplaced(): void
    {
        $directory = $this->collisionDocument(name: 'SharedTraitHandWritten', trait: 'Spare');
        mkdir($directory . '/traits', 0o755, true);
        $mine = "<?php\n\n// Mine.\n";
        file_put_contents($directory . '/traits/OpenApiSymfonyValidation.php', $mine);

        $tester = $this->generate(directory: $directory, namespace: 'SharedTraitHandWritten', mode: 'symfony', traitsNamespace: 'SharedTraitHandWritten\Traits');

        $this->assertNotSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Refusing to replace', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->assertSame($mine, file_get_contents($directory . '/traits/OpenApiSymfonyValidation.php'));
    }

    public function testTheNamespaceIsDerivedFromTheDirectory(): void
    {
        $directory = $this->collisionDocument(name: 'SharedTraitDerived', trait: 'Spare');
        $cwd = (string)getcwd();
        chdir($directory);
        try {
            $tester = new CommandTester(new GenerateDtoCommand());
            $tester->execute([
                '--file' => $directory . '/api.json',
                '--directory' => $directory . '/out',
                '--namespace' => 'SharedTraitDerived',
                '--mode' => 'symfony',
                '--traits-directory' => 'shared-traits/symfony_mode',
            ]);
        } finally {
            chdir($cwd);
        }

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString(
            needle: "\nnamespace SharedTraits\\SymfonyMode;\n",
            haystack: (string)file_get_contents($directory . '/shared-traits/symfony_mode/OpenApiSymfonyValidation.php'),
        );
    }

    /** A date Symfony formats through the wire-format trait. */
    private const array DATE_TIME = ['type' => 'string', 'format' => 'date-time'];

    /** A union of scalars: no attribute or rule of any framework mode spells `oneOf`. */
    private const array UNION = ['oneOf' => [['type' => 'string', 'minLength' => 3], ['type' => 'integer', 'minimum' => 10]]];

    /**
     * `ext.json` holds `Toy`, which needs both traits in every mode, and `Mat`; `main.json` `--ref`s both
     * and has a class of its own. Returns the directory they are written in.
     */
    private function documents(string $namespace): string
    {
        $root = $this->outputDirectory . '/' . $namespace;
        mkdir($root . '/documents', 0o755, true);
        $document = static fn(array $schemas): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
        $documents = [
            'ext.json' => $document([
                'Toy' => ['type' => 'object', 'properties' => [
                    'size' => self::UNION,
                    'stamp' => self::DATE_TIME,
                    'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                ]],
                'Mat' => ['type' => 'object', 'required' => ['color'], 'properties' => ['color' => ['type' => 'string']]],
            ]),
            'main.json' => $document([
                'Holder' => ['type' => 'object', 'properties' => [
                    'toy' => ['$ref' => 'ext.json#/components/schemas/Toy'],
                    'mat' => ['$ref' => 'ext.json#/components/schemas/Mat'],
                    'tag' => self::UNION,
                    'stamp' => self::DATE_TIME,
                ]],
            ]),
        ];
        foreach ($documents as $fileName => $contents) {
            file_put_contents($root . '/documents/' . $fileName, json_encode($contents, JSON_THROW_ON_ERROR));
        }

        return $root;
    }

    /** A document with a schema named `$trait` beside `Toy`, which needs both traits. */
    private function collisionDocument(string $name, string $trait): string
    {
        $directory = $this->outputDirectory . '/' . $name;
        mkdir($directory, 0o755, true);
        file_put_contents(filename: $directory . '/api.json', data: json_encode(value: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                $trait => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                'Toy' => ['type' => 'object', 'properties' => ['size' => self::UNION, 'stamp' => self::DATE_TIME]],
            ]],
        ], flags: JSON_THROW_ON_ERROR));

        return $directory;
    }

    private function generate(string $directory, string $namespace, string $mode, string $traitsNamespace): CommandTester
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $directory . '/api.json',
            '--directory' => $directory . '/out',
            '--namespace' => $namespace,
            '--mode' => $mode,
            '--traits-directory' => $directory . '/traits',
            '--traits-namespace' => $traitsNamespace,
        ]);

        return $tester;
    }

    private function runDocument(
        string $root,
        string $document,
        string $directory,
        string $namespace,
        string $mode,
        ?string $traits = null,
    ): string {
        $options = [
            '--file' => $root . '/documents/' . $document . '.json',
            '--directory' => $directory . '/' . ucfirst($document),
            '--namespace' => $namespace . '\\' . ucfirst($document),
            '--mode' => $mode,
        ];
        if ($document === 'main') {
            $options['--ref'] = [$root . '/documents/ext.json=' . $directory . '/Ext=' . $namespace . '\Ext'];
        }
        if ($traits !== null) {
            $options['--traits-directory'] = $traits;
            $options['--traits-namespace'] = $namespace . '\Traits';
        }
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        return $tester->getDisplay();
    }

    private function registerAutoloader(string $namespace, string $root, string $traits): void
    {
        spl_autoload_register(static function (string $class) use ($namespace, $root, $traits): void {
            $prefix = $namespace . '\Traits\\';
            $file = match (true) {
                str_starts_with($class, $prefix) => $traits . '/' . substr($class, strlen($prefix)) . '.php',
                str_starts_with($class, $namespace . '\\') => $root . '/' . str_replace('\\', '/', substr($class, strlen($namespace) + 1)) . '.php',
                default => null,
            };
            if ($file !== null && is_file($file)) {
                require_once $file;
            }
        });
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
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
