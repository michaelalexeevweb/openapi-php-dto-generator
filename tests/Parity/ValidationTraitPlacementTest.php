<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The interpreter a framework-mode DTO needs is one trait per namespace, written next to the DTOs that
 * `use` it; so is the mode's wire-format trait. A `--ref`'d document's directory is written by two runs — its own and the referring one's —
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

    #[DataProvider('traits')]
    public function testBothRunsWriteTheSameTraitIntoEveryNamespaceThatNeedsIt(string $mode, string $trait): void
    {
        $namespace = 'TraitPlacement' . substr(md5($mode . $trait), 0, 10);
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
            expected: str_replace('namespace ' . $namespace . '\Ext;', 'namespace ' . $namespace . '\Main;', $byMainFirst),
            actual: $ownCopy,
        );

        // The validation trait's two parts go wherever it goes, the same bytes from either run.
        if (str_ends_with($trait, 'Validation')) {
            $prefix = substr($trait, 0, -strlen('Validation'));
            $this->assertStringContainsString("\n    use {$prefix}KeywordChecks;\n    use {$prefix}FormatChecks;\n", $byMainFirst);
            foreach (['KeywordChecks', 'FormatChecks'] as $part) {
                $partByMainFirst = (string)file_get_contents($root . '/main-first/Ext/' . $prefix . $part . '.php');
                $this->assertStringContainsString('trait ' . $prefix . $part . "\n", $partByMainFirst);
                $this->assertSame($partByMainFirst, (string)file_get_contents($root . '/ext-first/Ext/' . $prefix . $part . '.php'));
                $this->assertSame(
                    expected: str_replace('namespace ' . $namespace . '\Ext;', 'namespace ' . $namespace . '\Main;', $partByMainFirst),
                    actual: (string)file_get_contents($root . '/main-first/Main/' . $prefix . $part . '.php'),
                );
            }
        }

        // A trait declares no static state: two DTOs sharing it would share that state too.
        $this->assertDoesNotMatchRegularExpression('/^\s*(?:(?:public|protected|private|readonly)\s+)*static\s+(?:\??[\w\\\|]+\s+)?\$/m', $byMainFirst);

        // A trait method may not be named like anything a DTO declares: every one carries `OpenApi`,
        // apart from the framework hooks a DTO implements through it.
        preg_match_all('/^    (?:public |private |protected )(?:static )?function (\w+)\(/m', $byMainFirst, $methods);
        $hooks = ['getRules', 'hasProperty', 'getPropertyValue', 'getData', 'jsonSerialize', 'withProvided', 'withoutProperty', 'toJson', 'toResponse', 'processValidationResult'];
        foreach (array_diff($methods[1], $hooks) as $method) {
            $this->assertStringContainsStringIgnoringCase('openapi', $method);
        }

        // Toy, a union and a date, needs both traits in every mode.
        $this->assertStringContainsString('use ' . $trait . ';', (string)file_get_contents($root . '/main-first/Ext/Toy.php'));
        // Mat, a required string, needs no interpreter — but yii3 judges an object's `type` and `required`
        // on the raw input through it. The wire-format trait: Symfony's Mat reads its payload view there,
        // laravel's rules go through its blank-string rule, yii3's data set lives there.
        // laravel judges every component's body by its wire schema (5.0), through the interpreter.
        $matUsesIt = in_array($mode, ['laravel', 'laravel-data'], true) && $trait === 'OpenApiLaravelValidation' || match ($trait) {
            'OpenApiYii3Validation', 'OpenApiSymfonyWireFormat', 'OpenApiLaravelWireFormat', 'OpenApiLaravelDataWireFormat', 'OpenApiYii3WireFormat' => true,
            default => false,
        };
        if ($matUsesIt) {
            $this->assertStringContainsString('use ' . $trait . ';', (string)file_get_contents($root . '/main-first/Ext/Mat.php'));
        } else {
            $this->assertStringNotContainsString('use ' . $trait . ';', (string)file_get_contents($root . '/main-first/Ext/Mat.php'));
        }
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

    #[DataProvider('traitsAndValidationParts')]
    public function testASchemaNamedLikeTheTraitFailsGenerationClearly(string $mode, string $trait): void
    {
        $directory = $this->outputDirectory . '/collision-' . $mode . '-' . $trait;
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

        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => $directory . '/api.json',
            '--directory' => $directory . '/out',
            '--namespace' => 'TraitCollision' . substr(md5($mode . $trait), 0, 10),
            '--mode' => $mode,
        ]);

        $this->assertNotSame(0, $tester->getStatusCode());
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString($trait, $display);
        $this->assertStringContainsString(preg_match('/(?:Validation|Checks)$/', $trait) === 1 ? 'validation trait' : 'wire-format trait', $display);
        $this->assertDirectoryDoesNotExist($directory . '/out');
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

    /** A date Symfony formats through the wire-format trait. */
    private const array DATE_TIME = ['type' => 'string', 'format' => 'date-time'];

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
