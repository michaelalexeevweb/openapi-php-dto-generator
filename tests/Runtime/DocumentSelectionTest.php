<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What one run generates: every document a `--file` mask matches, and of those only the classes
 * `--only` / `--exclude` leave — always together with every class they need.
 */
final class DocumentSelectionTest extends TestCase
{
    private string $root;
    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('selection_', true);
        mkdir($this->root, 0o755, true);
        $workingDirectory = getcwd();
        $this->assertIsString($workingDirectory);
        $this->workingDirectory = $workingDirectory;
        chdir($this->root);
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        $this->deleteDirectory($this->root);
    }

    /**
     * One mask, two documents: `{1}` is the directory the wildcard matched, in class-name case in both
     * the directory and the namespace.
     */
    public function testFileMaskGeneratesEveryMatchingDocument(): void
    {
        $this->writeServiceDocument('specs/alpha/api.json', 'Widget');
        $this->writeServiceDocument('specs/user_reports/api.json', 'Gadget');

        $tester = $this->generate([
            '--file' => 'specs/*/api.json',
            '--directory' => 'src/Generated/{1}',
            '--namespace' => 'App\Generated\{1}',
        ]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('from 2 document(s)', $tester->getDisplay());
        $this->assertContains('Widget.php', (array)scandir('src/Generated/Alpha'));
        $this->assertContains('Gadget.php', (array)scandir('src/Generated/UserReports'));
        $this->assertStringContainsString(
            needle: 'namespace App\Generated\UserReports;',
            haystack: (string)file_get_contents('src/Generated/UserReports/Gadget.php'),
        );
    }

    /**
     * `**` matches any number of directories, none included; `{n}` of it is each matched directory in
     * class-name case — joined by `/` in the directory and `\` in the namespace — and nothing at all
     * when it matched none.
     */
    public function testDoubleStarFileMaskSpansDirectories(): void
    {
        $this->writeServiceDocument('specs/api.json', 'Root');
        $this->writeServiceDocument('specs/alpha/api.json', 'Widget');
        $this->writeServiceDocument('specs/billing/user_invoices/api.json', 'Invoice');
        $this->writeServiceDocument('specs/alpha/other.json', 'Ignored');

        $tester = $this->generate([
            '--file' => 'specs/**/api.json',
            '--directory' => 'out/{1}/Dto',
            '--namespace' => 'Acme\{1}\Dto',
        ]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('from 3 document(s)', $tester->getDisplay());
        $this->assertStringContainsString('namespace Acme\Dto;', (string)file_get_contents('out/Dto/Root.php'));
        $this->assertStringContainsString('namespace Acme\Alpha\Dto;', (string)file_get_contents('out/Alpha/Dto/Widget.php'));
        $this->assertContains('UserInvoices', (array)scandir('out/Billing'));
        $this->assertStringContainsString(
            needle: 'namespace Acme\Billing\UserInvoices\Dto;',
            haystack: (string)file_get_contents('out/Billing/UserInvoices/Dto/Invoice.php'),
        );
        $this->assertFileDoesNotExist('out/Alpha/Dto/Ignored.php');
    }

    /**
     * The same `**` in a --ref key: every `common` directory at any depth, the module path carried
     * into both the directory and the namespace; the first `common` on the way down is the one used.
     */
    public function testDoubleStarRefMaskSpansDirectories(): void
    {
        $references = [];
        foreach (['common' => 'Shared', 'alpha/common' => 'AlphaBadge', 'billing/user_invoices/common' => 'InvoiceBadge'] as $directory => $schemaName) {
            $this->writeServiceDocument('specs/' . $directory . '/shapes.json', $schemaName);
            $references[$schemaName] = ['$ref' => $directory . '/shapes.json#/components/schemas/' . $schemaName];
        }
        file_put_contents(filename: 'specs/root.json', data: json_encode(value: ['openapi' => '3.1.0', 'components' => ['schemas' => [
            'Holder' => ['type' => 'object', 'properties' => $references],
        ]]], flags: JSON_THROW_ON_ERROR));

        $tester = $this->generate([
            '--file' => 'specs/root.json',
            '--directory' => 'out/Root',
            '--namespace' => 'Acme\Root',
            '--ref' => ['specs/**/common=out/{1}/Common=Acme\{1}\Common'],
        ]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('namespace Acme\Common;', (string)file_get_contents('out/Common/Shared.php'));
        $this->assertStringContainsString(
            needle: 'namespace Acme\Alpha\Common;',
            haystack: (string)file_get_contents('out/Alpha/Common/AlphaBadge.php'),
        );
        $this->assertContains('UserInvoices', (array)scandir('out/Billing'));
        $this->assertStringContainsString(
            needle: 'namespace Acme\Billing\UserInvoices\Common;',
            haystack: (string)file_get_contents('out/Billing/UserInvoices/Common/InvoiceBadge.php'),
        );
    }

    /**
     * A wildcard in the file name stands for the name without its extension; without --namespace the
     * namespace follows the filled directory, as it does for a plain --file.
     */
    public function testFileNameWildcardFillsWithoutTheExtension(): void
    {
        $this->writeServiceDocument('specs/billing.json', 'Invoice');
        $this->writeServiceDocument('specs/shipping.json', 'Parcel');

        $tester = $this->generate(['--file' => 'specs/*.json', '--directory' => 'out/{1}']);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertContains('Invoice.php', (array)scandir('out/Billing'));
        $this->assertStringContainsString('namespace Out\Shipping;', (string)file_get_contents('out/Shipping/Parcel.php'));
    }

    /**
     * The point of one run for many documents is that it is the same as one run per document: no
     * schema, cache or warning of one document reaches the next. A document --ref'd by both is one
     * file, generated identically twice.
     */
    #[DataProvider('modes')]
    public function testFileMaskOutputEqualsOneRunPerDocument(GenerationMode $mode): void
    {
        $this->writeSharedDocuments();

        $masked = $this->generate([
            '--file' => 'specs/*/api.json',
            '--directory' => 'masked/{1}',
            '--namespace' => 'Acme\{1}',
            '--mode' => $mode->value,
            '--ref' => ['specs/common=masked/Common=Acme\Common'],
        ]);
        $this->assertSame(0, $masked->getStatusCode(), $masked->getDisplay());

        foreach (['alpha' => 'Alpha', 'beta' => 'Beta'] as $service => $segment) {
            $single = $this->generate([
                '--file' => 'specs/' . $service . '/api.json',
                '--directory' => 'single/' . $segment,
                '--namespace' => 'Acme\\' . $segment,
                '--mode' => $mode->value,
                '--ref' => ['specs/common=single/Common=Acme\Common'],
            ]);
            $this->assertSame(0, $single->getStatusCode(), $single->getDisplay());
        }

        $this->assertNotSame([], $this->tree('masked'));
        $this->assertSame($this->tree('single'), $this->tree('masked'));
    }

    /**
     * @param array<string, string|list<string>> $options
     */
    #[DataProvider('refusedDocumentSelections')]
    public function testRefusedDocumentSelectionWritesNothing(array $options, string $message): void
    {
        $this->writeServiceDocument('specs/alpha/api.json', 'Widget', label: 'alpha');
        $this->writeServiceDocument('specs/beta/api.json', 'Widget', label: 'beta');

        $tester = $this->generate($options + ['--directory' => 'out/{1}']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString($message, $this->flatDisplay($tester));
        $this->assertDirectoryDoesNotExist('out');
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>, string}>
     */
    public static function refusedDocumentSelections(): iterable
    {
        yield 'mask matching nothing' => [['--file' => 'specs/*/missing.json'], '--file "specs/*/missing.json" matches no file.'];
        yield 'placeholder past the wildcards' => [
            ['--file' => 'specs/*/api.json', '--directory' => 'out/{2}'],
            '--directory "out/{2}" uses {2}, but --file "specs/*/api.json" has 1 wildcard segment(s)',
        ];
        yield 'placeholder without a mask' => [
            ['--file' => 'specs/alpha/api.json', '--directory' => 'out', '--namespace' => 'Acme\{1}'],
            '--namespace "Acme\{1}" uses {1}, but --file "specs/alpha/api.json" has 0 wildcard segment(s)',
        ];
        yield 'one class per mask directory' => [
            ['--file' => 'specs/*/api.json', '--directory' => 'out/Same', '--namespace' => 'Acme\Same'],
            'specs/beta/api.json: generates',
        ];
    }

    /**
     * One broken document stops the whole run before a byte is written, and the error names it.
     */
    public function testOneBrokenDocumentPublishesNothing(): void
    {
        $this->writeServiceDocument('specs/alpha/api.json', 'Widget');
        mkdir('specs/beta', 0o755, true);
        file_put_contents('specs/beta/api.json', '[1, 2]');

        $tester = $this->generate(['--file' => 'specs/*/api.json', '--directory' => 'out/{1}']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('specs/beta/api.json: OpenAPI root must be an object/array.', $this->flatDisplay($tester));
        $this->assertDirectoryDoesNotExist('out');
    }

    /**
     * `--only=Holder` keeps Holder and everything it reaches — the list's item class, the enum, the
     * union and its members, Laravel's FormRequest — and nothing else; `--exclude='Unrelated*'` lands
     * on the same set from the other side. The expected set is the unfiltered run minus the unrelated
     * classes, so it holds whatever a mode names its interfaces.
     */
    #[DataProvider('modes')]
    public function testOnlyKeepsWhatTheSelectedClassesNeed(GenerationMode $mode): void
    {
        $this->writeSelectionDocument();
        $everything = $this->generatedFiles(['--mode' => $mode->value]);
        $needed = array_values(array_filter(
            array: $everything,
            callback: static fn(string $file): bool => !str_starts_with($file, 'Unrelated'),
        ));
        $this->assertContains('Item.php', $needed);
        $this->assertContains('Unrelated.php', $everything);

        $this->assertSame($needed, $this->generatedFiles(['--mode' => $mode->value, '--only' => ['Holder']]));
        foreach ($needed as $file) {
            $this->assertSame('', $this->lintError('out/' . $file), $file);
        }
        $this->assertSame($needed, $this->generatedFiles(['--mode' => $mode->value, '--exclude' => ['unrelated*']]));
        $this->assertSame(
            expected: ['Unrelated.php', 'UnrelatedChild.php'],
            // The validation trait goes wherever a kept DTO uses it; it is no class of the document.
            actual: array_values(array_filter(
                array: $this->generatedFiles(['--mode' => $mode->value, '--only' => ['Unrelated']]),
                callback: static fn(string $file): bool => preg_match('/^OpenApi\w+(?:Validation|KeywordChecks|FormatChecks|WireFormat|Validator)\.php$/', $file) !== 1,
            )),
        );
    }

    /**
     * Excluding a class something kept still needs is refused — a DTO pointing at a class that is not
     * there fatals at its first use — and so is a mask that matches nothing.
     */
    public function testRefusedClassSelectionWritesNothing(): void
    {
        $this->writeSelectionDocument();

        $needed = $this->generate(['--file' => 'spec.json', '--directory' => 'out', '--exclude' => ['Item']]);
        $this->assertSame(1, $needed->getStatusCode());
        $this->assertStringContainsString('Out\Holder needs Out\Item, which --exclude removes.', $this->flatDisplay($needed));

        $typo = $this->generate(['--file' => 'spec.json', '--directory' => 'out', '--only' => ['Holder', 'Hodler']]);
        $this->assertSame(1, $typo->getStatusCode());
        $this->assertStringContainsString('--only "Hodler" matches no generated class.', $this->flatDisplay($typo));

        $this->assertDirectoryDoesNotExist('out');
    }

    /**
     * The filter spans the whole mask run: a mask has to match in some document, not in every one,
     * and a class --ref'd into another namespace is followed through its `use` line.
     */
    public function testOnlyAcrossAMaskRunFollowsImportedClasses(): void
    {
        $this->writeSharedDocuments();

        $tester = $this->generate([
            '--file' => 'specs/*/api.json',
            '--directory' => 'out/{1}',
            '--namespace' => 'Acme\{1}',
            '--ref' => ['specs/common=out/Common=Acme\Common'],
            '--only' => ['Widget'],
        ]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame(['Widget.php'], array_values(array_diff((array)scandir('out/Alpha'), ['.', '..'])));
        $this->assertSame([], array_values(array_diff((array)scandir('out/Beta'), ['.', '..'])));
        $this->assertContains('Badge.php', (array)scandir('out/Common'));
        $this->assertCount(2, array_diff((array)scandir('out/Common'), ['.', '..']), 'Badge and its enum');
    }

    /**
     * The run owns its directory as before: a class the filter leaves out is not left behind from an
     * earlier, unfiltered run.
     */
    public function testFilteredRunRemovesClassesItNoLongerGenerates(): void
    {
        $this->writeSelectionDocument();
        $this->generatedFiles([]);

        $this->assertNotContains('Unrelated.php', $this->generatedFiles(['--only' => ['Holder']]));
    }

    /**
     * A schema of the document whose name ends in `FormRequest` is a class of its own, in every mode:
     * `--only` and `--exclude` name it like any other, and it does not follow `Widget` around.
     */
    #[DataProvider('modes')]
    public function testASchemaNamedLikeAFormRequestIsAClassOfItsOwn(GenerationMode $mode): void
    {
        $this->writeFormRequestNamesDocument();
        $withoutTraits = static fn(array $files): array => array_values(array_filter(
            array: $files,
            callback: static fn(string $file): bool => !str_starts_with($file, 'OpenApi'),
        ));

        $this->assertSame(['WidgetFormRequest.php'], $withoutTraits($this->generatedFiles(['--mode' => $mode->value, '--only' => ['WidgetFormRequest']])));
        $this->assertSame(['Widget.php'], $withoutTraits($this->generatedFiles(['--mode' => $mode->value, '--only' => ['Widget']])));
        $this->assertNotContains('WidgetFormRequest.php', $this->generatedFiles(['--mode' => $mode->value, '--exclude' => ['WidgetFormRequest']]));
        $this->assertContains('WidgetFormRequest.php', $this->generatedFiles(['--mode' => $mode->value, '--exclude' => ['Widget']]));
    }

    /**
     * @return iterable<string, array{GenerationMode}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    /** Laravel's own FormRequest still goes with its DTO, matched by the DTO's name. */
    public function testLaravelsFormRequestGoesWithItsDto(): void
    {
        $this->writeFormRequestNamesDocument();

        $kept = $this->generatedFiles(['--mode' => 'laravel', '--only' => ['Gadget']]);
        $this->assertSame(
            expected: ['Gadget.php', 'GadgetFormRequest.php'],
            // The traits go wherever a kept DTO uses them; they are no class of the document.
            actual: array_values(array_filter(array: $kept, callback: static fn(string $file): bool => !str_starts_with($file, 'OpenApi'))),
        );
        $excluded = $this->generatedFiles(['--mode' => 'laravel', '--exclude' => ['Gadget']]);
        $this->assertNotContains('Gadget.php', $excluded);
        $this->assertNotContains('GadgetFormRequest.php', $excluded);
        $this->assertContains('WidgetFormRequest.php', $excluded);
    }

    /**
     * Two documents of one mask, one explicit namespace, a directory each: both declare `Review\Widget`, and
     * PHP loads one class of a name. Refused before anything is written, naming both files; with `{1}` in
     * the namespace too, the same documents generate.
     */
    public function testOneClassDeclaredByTwoDocumentsIsRefused(): void
    {
        $this->writeServiceDocument('specs/alpha.json', 'Widget', 'color');
        $this->writeServiceDocument('specs/beta.json', 'Widget', 'count');

        $refused = $this->generate(['--file' => 'specs/*.json', '--directory' => 'generated/{1}', '--namespace' => 'Review']);

        $this->assertSame(1, $refused->getStatusCode());
        // The console wraps a long path inside a word at its width (80 columns without a terminal): compared
        // without whitespace.
        $display = (string)preg_replace('/\s+/', '', str_replace(' ! ', ' ', $refused->getDisplay()));
        $this->assertStringContainsString('Review\Widgetisdeclaredbyboth', $display);
        $this->assertStringContainsString('generated/Alpha/Widget.php', $display);
        $this->assertStringContainsString('generated/Beta/Widget.php', $display);
        $this->assertStringContainsString('{1}', $display);
        $this->assertDirectoryDoesNotExist('generated');

        $tester = $this->generate(['--file' => 'specs/*.json', '--directory' => 'generated/{1}', '--namespace' => 'Review\{1}']);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * @param array<string, string|list<string>> $options
     */
    private function generate(array $options): CommandTester
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);

        return $tester;
    }

    /**
     * @param array<string, string|list<string>> $options
     * @return list<string>
     */
    private function generatedFiles(array $options): array
    {
        $tester = $this->generate($options + ['--file' => 'spec.json', '--directory' => 'out']);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        return array_values(array_diff((array)scandir('out'), ['.', '..']));
    }

    private function flatDisplay(CommandTester $tester): string
    {
        return (string)preg_replace('/\s+/', ' ', str_replace(' ! ', ' ', $tester->getDisplay()));
    }

    private function writeServiceDocument(string $path, string $schemaName, string $label = 'label'): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }
        file_put_contents(filename: $path, data: json_encode(value: ['openapi' => '3.1.0', 'components' => ['schemas' => [
            $schemaName => ['type' => 'object', 'properties' => [$label => ['type' => 'string']]],
        ]]], flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Two services that both use a shared `common` document, each with schemas of its own.
     */
    private function writeSharedDocuments(): void
    {
        mkdir('specs/common', 0o755, true);
        file_put_contents(filename: 'specs/common/shapes.json', data: json_encode(value: ['openapi' => '3.1.0', 'components' => ['schemas' => [
            'Badge' => ['type' => 'object', 'properties' => [
                'label' => ['type' => 'string'],
                'tone' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
            ]],
        ]]], flags: JSON_THROW_ON_ERROR));
        foreach (['alpha' => 'Widget', 'beta' => 'Gadget'] as $service => $schemaName) {
            mkdir('specs/' . $service, 0o755, true);
            file_put_contents(filename: 'specs/' . $service . '/api.json', data: json_encode(value: [
                'openapi' => '3.1.0',
                'paths' => ['/api/test/' . $service => ['post' => [
                    'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schemaName]]]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]]],
                'components' => ['schemas' => [
                    $schemaName => ['type' => 'object', 'required' => ['badge'], 'properties' => [
                        'badge' => ['$ref' => '../common/shapes.json#/components/schemas/Badge'],
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ]],
                ]],
            ], flags: JSON_THROW_ON_ERROR));
        }
    }

    /**
     * `Widget` and `WidgetFormRequest`, two schemas of their own, and `Gadget`, the body of an operation —
     * the one laravel writes a FormRequest for.
     */
    private function writeFormRequestNamesDocument(): void
    {
        file_put_contents(filename: 'spec.json', data: json_encode(value: [
            'openapi' => '3.1.0',
            'paths' => ['/api/test/gadgets' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Gadget']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                'Widget' => ['type' => 'object', 'properties' => ['color' => ['type' => 'string']]],
                'WidgetFormRequest' => ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']]],
                'Gadget' => ['type' => 'object', 'properties' => ['shape' => ['type' => 'string']]],
            ]],
        ], flags: JSON_THROW_ON_ERROR));
    }

    private function writeSelectionDocument(): void
    {
        file_put_contents(filename: 'spec.json', data: json_encode(value: [
            'openapi' => '3.1.0',
            'paths' => ['/api/test/holders' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Holder']]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => [
                'Holder' => ['type' => 'object', 'properties' => [
                    'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Item']],
                    'color' => ['$ref' => '#/components/schemas/Color'],
                    'shape' => ['$ref' => '#/components/schemas/Shape'],
                    // The document's own words land next to the type in `@var`/`@param`; a class name
                    // among them is not a reference, so `--exclude='Unrelated*'` must still pass.
                    'note' => ['type' => 'string', 'description' => 'Copied from an Unrelated record'],
                ]],
                'Item' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string']]],
                'Color' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                'Shape' => ['oneOf' => [
                    ['$ref' => '#/components/schemas/Circle'],
                    ['$ref' => '#/components/schemas/Square'],
                ]],
                'Circle' => ['type' => 'object', 'required' => ['radius'], 'properties' => ['radius' => ['type' => 'number']]],
                'Square' => ['type' => 'object', 'required' => ['side'], 'properties' => ['side' => ['type' => 'number']]],
                'Unrelated' => ['type' => 'object', 'properties' => ['child' => ['$ref' => '#/components/schemas/UnrelatedChild']]],
                'UnrelatedChild' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            ]],
        ], flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, string> relative path => contents
     */
    private function tree(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = (string)$file;
            $files[substr($path, strlen($directory) + 1)] = (string)file_get_contents($path);
        }
        ksort($files);

        return $files;
    }

    private function lintError(string $file): string
    {
        exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)), $output, $status);

        return $status === 0 ? '' : implode("\n", $output);
    }

    private function deleteDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            iterator: new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            mode: RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir((string)$entry) : unlink((string)$entry);
        }
        rmdir($directory);
    }
}
