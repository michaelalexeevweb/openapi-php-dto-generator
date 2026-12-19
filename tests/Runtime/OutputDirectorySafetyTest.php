<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A regenerated directory loses everything in it, so the generator must only ever regenerate one
 * that holds nothing but its own output. `--runtime-services-directory=.` once deleted a whole project
 * and reported success.
 */
final class OutputDirectorySafetyTest extends TestCase
{
    private string $project;

    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->project = (string)realpath(sys_get_temp_dir()) . '/opg-safety-' . bin2hex(random_bytes(8));
        mkdir($this->project . '/src/Domain', 0o775, true);
        file_put_contents($this->project . '/composer.json', '{"name": "acme/zoo"}');
        file_put_contents($this->project . '/src/Domain/Zebra.php', '<?php final class Zebra {}');
        file_put_contents(filename: $this->project . '/spec.json', data: (string)json_encode([
            'openapi' => '3.0.0',
            'info' => ['title' => 'Zoo', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Widget' => ['type' => 'object', 'properties' => ['color' => ['type' => 'string']]],
            ]],
        ]));
        $this->workingDirectory = (string)getcwd();
        chdir($this->project);
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        $this->remove($this->project);
    }

    public function testServicesCopiedIntoTheProjectRootLeaveTheProjectAlone(): void
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => 'spec.json',
            '--directory' => 'gen',
            '--namespace' => 'Zoo\Gen',
            '--runtime-services-directory' => '.',
            '--runtime-services-namespace' => 'Zoo\Shared',
        ]);

        $this->assertSame(0, $exitCode, $tester->getDisplay());
        $this->assertFileExists($this->project . '/composer.json');
        $this->assertFileExists($this->project . '/spec.json');
        $this->assertFileExists($this->project . '/src/Domain/Zebra.php');
        $this->assertFileExists($this->project . '/DtoDeserializer.php');
        $this->assertFileExists($this->project . '/gen/Widget.php');
    }

    public function testServicesDirectoryKeepsTheConsumersOwnClasses(): void
    {
        mkdir($this->project . '/shared');
        file_put_contents($this->project . '/shared/ColorHelper.php', '<?php final class ColorHelper {}');
        // The copy an earlier release wrote: the package's source in the target namespace, without the marker.
        $earlierCopy = str_replace(
            search: 'namespace OpenapiPhpDtoGenerator\Service;',
            replace: 'namespace Zoo\Shared;',
            subject: (string)file_get_contents(dirname(__DIR__, 2) . '/src/Service/DtoNormalizer.php'),
        );
        file_put_contents($this->project . '/shared/DtoNormalizer.php', $earlierCopy);

        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => 'spec.json',
            '--directory' => 'gen',
            '--namespace' => 'Zoo\Gen',
            '--runtime-services-directory' => $this->project . '/shared',
            '--runtime-services-namespace' => 'Zoo\Shared',
        ]);

        $this->assertSame(0, $exitCode, $tester->getDisplay());
        $this->assertSame('<?php final class ColorHelper {}', file_get_contents($this->project . '/shared/ColorHelper.php'));
        $this->assertStringContainsString('namespace Zoo\Shared;', (string)file_get_contents($this->project . '/shared/DtoNormalizer.php'));
        $this->assertStringContainsString('copy of a runtime service', (string)file_get_contents($this->project . '/shared/DtoNormalizer.php'));
        $this->assertFileExists($this->project . '/shared/DtoValidator.php');
    }

    public function testWorkingDirectoryIsRefusedAsOutput(): void
    {
        $this->assertRefused(directory: '.', message: 'contains the working directory');
    }

    public function testDirectoryAboveTheWorkingDirectoryIsRefusedAsOutput(): void
    {
        chdir($this->project . '/src');

        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => '../spec.json',
            '--directory' => '..',
            '--namespace' => 'Zoo\Gen',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('contains the working directory', $this->display($tester));
        $this->assertProjectIntact();
    }

    public function testProjectRootIsRefusedAsOutput(): void
    {
        chdir(sys_get_temp_dir());

        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => $this->project . '/spec.json',
            '--directory' => $this->project,
            '--namespace' => 'Zoo\Gen',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('looks like a project root (it has composer.json)', $this->display($tester));
        $this->assertProjectIntact();
    }

    public function testDirectoryHoldingTheDocumentIsRefusedAsOutput(): void
    {
        mkdir($this->project . '/specs');
        rename($this->project . '/spec.json', $this->project . '/specs/spec.json');
        file_put_contents($this->project . '/specs/notes.md', 'colors');

        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => 'specs/spec.json',
            '--directory' => 'specs',
            '--namespace' => 'Zoo\Gen',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('contains the input document specs/spec.json', $this->display($tester));
        $this->assertFileExists($this->project . '/specs/spec.json');
        $this->assertFileExists($this->project . '/specs/notes.md');
    }

    public function testDirectoryHoldingAReferencedDocumentIsRefusedAsOutput(): void
    {
        mkdir($this->project . '/shared');
        file_put_contents(filename: $this->project . '/shared/common.json', data: (string)json_encode([
            'openapi' => '3.0.0',
            'info' => ['title' => 'Common', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Shape' => ['type' => 'object', 'properties' => ['sides' => ['type' => 'integer']]]]],
        ]));
        file_put_contents(filename: $this->project . '/main.json', data: (string)json_encode([
            'openapi' => '3.0.0',
            'info' => ['title' => 'Main', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Widget' => ['type' => 'object', 'properties' => ['shape' => ['$ref' => './shared/common.json#/components/schemas/Shape']]],
            ]],
        ]));

        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => 'main.json',
            '--directory' => 'shared',
            '--namespace' => 'Zoo\Gen',
        ]);

        $this->assertSame(1, $exitCode, $tester->getDisplay());
        $this->assertStringContainsString('common.json', $this->display($tester));
        $this->assertFileExists($this->project . '/shared/common.json');
    }

    public function testCaseVariantOfTheDocumentsDirectoryIsRefusedAsOutput(): void
    {
        mkdir($this->project . '/specs');
        rename($this->project . '/spec.json', $this->project . '/specs/spec.json');
        // Where the filesystem tells case apart (Linux CI), SPECS is another directory: generating into it
        // is allowed and leaves the document alone. Where it folds case (macOS), it is the documents'
        // directory and refused. Both are asserted, so neither runner skips the case.
        $foldsCase = is_dir($this->project . '/SPECS');

        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => 'specs/spec.json',
            '--directory' => 'SPECS',
            '--namespace' => 'Zoo\Gen',
        ]);

        $this->assertFileExists($this->project . '/specs/spec.json');
        if (!$foldsCase) {
            $this->assertSame(0, $exitCode, $tester->getDisplay());
            $this->assertFileExists($this->project . '/SPECS/Widget.php');

            return;
        }
        $this->assertSame(1, $exitCode, $tester->getDisplay());
        $this->assertStringContainsString('contains the input document', $this->display($tester));
    }

    /**
     * The PHP API publishes at once, the CLI after every document: both refuse an output directory that
     * holds the document being read — the root, or one a `$ref` led to — before anything is written. The
     * API once deleted the YAML it was handed and returned the class count.
     */
    public function testThePhpApiRefusesAnOutputDirectoryHoldingTheDocument(): void
    {
        mkdir($this->project . '/docs');
        $document = (string)file_get_contents($this->project . '/spec.json');
        file_put_contents($this->project . '/docs/spec.json', $document);
        file_put_contents($this->project . '/docs/Earlier.php', '<?php final class Earlier {}');

        try {
            (new GenerateDtoCommand())->generateFromFile($this->project . '/docs/spec.json', $this->project . '/docs', 'Zoo\Gen');
            $this->fail('generating into the document\'s directory is refused');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('contains the input document', $exception->getMessage());
        }

        $this->assertSame($document, file_get_contents($this->project . '/docs/spec.json'));
        $this->assertSame('<?php final class Earlier {}', file_get_contents($this->project . '/docs/Earlier.php'));
        $this->assertFileDoesNotExist($this->project . '/docs/Widget.php');
    }

    /**
     * The same for a document a `$ref` of the root leads to, through the CLI and through the API alike: the
     * list of the documents read is the run's, whichever way it publishes.
     */
    public function testBothWaysRefuseAnOutputDirectoryHoldingAReferencedDocument(): void
    {
        mkdir($this->project . '/gen');
        $shapes = (string)json_encode([
            'openapi' => '3.0.0',
            'info' => ['title' => 'Shapes', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Shape' => ['type' => 'object', 'properties' => ['side' => ['type' => 'number']]]]],
        ]);
        file_put_contents($this->project . '/gen/shapes.json', $shapes);
        file_put_contents($this->project . '/gen/Earlier.php', '<?php final class Earlier {}');
        file_put_contents(filename: $this->project . '/main.json', data: (string)json_encode([
            'openapi' => '3.0.0',
            'info' => ['title' => 'Zoo', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Gadget' => ['type' => 'object', 'properties' => ['shape' => ['$ref' => 'gen/shapes.json#/components/schemas/Shape']]],
            ]],
        ]));

        $tester = new CommandTester(new GenerateDtoCommand());
        $this->assertSame(1, $tester->execute(['--file' => 'main.json', '--directory' => 'gen', '--namespace' => 'Zoo\Gen']));
        $this->assertStringContainsString('contains the input document', $this->display($tester));

        try {
            (new GenerateDtoCommand())->generateFromFile($this->project . '/main.json', $this->project . '/gen', 'Zoo\Gen');
            $this->fail('generating into the referenced document\'s directory is refused');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('shapes.json', $exception->getMessage());
        }

        $this->assertSame($shapes, file_get_contents($this->project . '/gen/shapes.json'));
        $this->assertSame('<?php final class Earlier {}', file_get_contents($this->project . '/gen/Earlier.php'));
        $this->assertFileDoesNotExist($this->project . '/gen/Gadget.php');
    }

    /** The PHP API still generates into a directory of its own, and over its own earlier output. */
    public function testThePhpApiStillGeneratesIntoADirectoryOfItsOwn(): void
    {
        $command = new GenerateDtoCommand();
        $this->assertSame(1, $command->generateFromFile($this->project . '/spec.json', $this->project . '/gen', 'Zoo\Gen'));
        $this->assertSame(1, $command->generateFromFile($this->project . '/spec.json', $this->project . '/gen', 'Zoo\Gen'));
        $this->assertFileExists($this->project . '/gen/Widget.php');
        $this->assertProjectIntact();
    }

    public function testOwnOutputDirectoryIsStillRegeneratedWhole(): void
    {
        mkdir($this->project . '/gen');
        file_put_contents($this->project . '/gen/Removed.php', '<?php final class Removed {}');

        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => 'spec.json',
            '--directory' => 'gen',
            '--namespace' => 'Zoo\Gen',
        ]);

        $this->assertSame(0, $exitCode, $tester->getDisplay());
        $this->assertFileDoesNotExist($this->project . '/gen/Removed.php');
        $this->assertFileExists($this->project . '/gen/Widget.php');
    }

    private function assertRefused(string $directory, string $message): void
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $tester->execute([
            '--file' => 'spec.json',
            '--directory' => $directory,
            '--namespace' => 'Zoo\Gen',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString($message, $this->display($tester));
        $this->assertProjectIntact();
    }

    /** The console wraps long errors; the message is checked as one line. */
    private function display(CommandTester $tester): string
    {
        return (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function assertProjectIntact(): void
    {
        $this->assertFileExists($this->project . '/composer.json');
        $this->assertFileExists($this->project . '/spec.json');
        $this->assertFileExists($this->project . '/src/Domain/Zebra.php');
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach ((array)scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
