<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The interpreter a framework-mode DTO needs is one trait per namespace, written next to the DTOs that
 * `use` it. A `--ref`'d document's directory is written by two runs — its own and the referring one's —
 * so the trait there must be the same bytes whichever run wrote it last, and the referring document's own
 * namespace gets a copy of its own.
 */
final class ValidationTraitPlacementTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-validation-trait';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testBothRunsWriteTheSameTraitIntoEveryNamespaceThatNeedsIt(string $mode, string $trait): void
    {
        $namespace = 'TraitPlacement' . substr(md5($mode), 0, 10);
        $root = $this->documents($namespace);

        foreach (['main first' => ['main', 'ext'], 'ext first' => ['ext', 'main']] as $order => $runs) {
            $directory = $root . '/' . str_replace(' ', '-', $order);
            foreach ($runs as $document) {
                $this->runDocument(root: $root, document: $document, directory: $directory, namespace: $namespace, mode: $mode);
            }
        }

        $byMainFirst = (string)file_get_contents($root . '/main-first/Ext/' . $trait . '.php');
        $byExtFirst = (string)file_get_contents($root . '/ext-first/Ext/' . $trait . '.php');
        $this->assertNotSame('', $byMainFirst);
        $this->assertSame($byMainFirst, $byExtFirst, 'the last run decides the trait');
        $this->assertStringContainsString('auto-generated from an OpenAPI schema', $byMainFirst);

        // The referring namespace has its own copy: the same file but for the namespace line.
        $ownCopy = (string)file_get_contents($root . '/main-first/Main/' . $trait . '.php');
        $this->assertSame(
            str_replace('namespace ' . $namespace . '\Ext;', 'namespace ' . $namespace . '\Main;', $byMainFirst),
            $ownCopy,
        );

        // A trait declares no static state: two DTOs sharing it would share that state too.
        $this->assertDoesNotMatchRegularExpression('/^\s*(?:(?:public|protected|private|readonly)\s+)*static\s+(?:\??[\w\\\|]+\s+)?\$/m', $byMainFirst);

        // Only a DTO whose schema the framework cannot fully express carries the trait. yii3 judges an
        // object's `type` and `required` on the raw input through it, so every yii3 class with
        // properties does.
        $this->assertStringContainsString('use ' . $trait . ';', (string)file_get_contents($root . '/main-first/Ext/Toy.php'));
        if ($mode !== 'yii3') {
            $this->assertStringNotContainsString('use ' . $trait . ';', (string)file_get_contents($root . '/main-first/Ext/Mat.php'));
        }
    }

    #[DataProvider('modes')]
    public function testASchemaNamedLikeTheTraitFailsGenerationClearly(string $mode, string $trait): void
    {
        $directory = $this->outputDirectory . '/collision-' . $mode;
        mkdir($directory, 0o755, true);
        file_put_contents($directory . '/api.json', json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                $trait => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                'Toy' => ['type' => 'object', 'properties' => ['size' => self::UNION]],
            ]],
        ], JSON_THROW_ON_ERROR));

        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $directory . '/api.json',
            '--directory' => $directory . '/out',
            '--namespace' => 'TraitCollision' . substr(md5($mode), 0, 10),
            '--mode' => $mode,
        ]);

        $this->assertNotSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('validation trait', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->assertDirectoryDoesNotExist($directory . '/out');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function modes(): iterable
    {
        yield 'symfony' => ['symfony', 'OpenApiSymfonyValidation'];
        yield 'laravel' => ['laravel', 'OpenApiLaravelValidation'];
        yield 'laravel-data' => ['laravel-data', 'OpenApiLaravelValidation'];
        yield 'yii3' => ['yii3', 'OpenApiYii3Validation'];
    }

    /** A union of scalars: no attribute or rule of any framework mode spells `oneOf`. */
    private const array UNION = ['oneOf' => [['type' => 'string', 'minLength' => 3], ['type' => 'integer', 'minimum' => 10]]];

    /**
     * `ext.json` holds `Toy`, which needs the interpreter, and `Mat`, which does not; `main.json` `--ref`s
     * both and has an interpreter-needing class of its own. Returns the directory they are written in.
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
                'Toy' => ['type' => 'object', 'properties' => ['size' => self::UNION]],
                'Mat' => ['type' => 'object', 'required' => ['color'], 'properties' => ['color' => ['type' => 'string']]],
            ]),
            'main.json' => $document([
                'Holder' => ['type' => 'object', 'properties' => [
                    'toy' => ['$ref' => 'ext.json#/components/schemas/Toy'],
                    'mat' => ['$ref' => 'ext.json#/components/schemas/Mat'],
                    'tag' => self::UNION,
                ]],
            ]),
        ];
        foreach ($documents as $fileName => $contents) {
            file_put_contents($root . '/documents/' . $fileName, json_encode($contents, JSON_THROW_ON_ERROR));
        }

        return $root;
    }

    private function runDocument(string $root, string $document, string $directory, string $namespace, string $mode): void
    {
        $options = [
            '--file' => $root . '/documents/' . $document . '.json',
            '--directory' => $directory . '/' . ucfirst($document),
            '--namespace' => $namespace . '\\' . ucfirst($document),
            '--mode' => $mode,
        ];
        if ($document === 'main') {
            $options['--ref'] = [$root . '/documents/ext.json=' . $directory . '/Ext=' . $namespace . '\Ext'];
        }
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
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
