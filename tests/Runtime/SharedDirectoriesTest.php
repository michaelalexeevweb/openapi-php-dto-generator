<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The directories a run shares with others: `--runtime-services-directory`, which may hold the application's
 * own classes, and `--traits-directory`, which the DTOs of several runs use. A run replaces or removes a
 * file there only when it is provably its own, and never one another run may still need.
 */
final class SharedDirectoriesTest extends TestCase
{
    private const string HAND_WRITTEN = "<?php\n\nnamespace Shared;\n\nfinal class %s\n{\n    public const string ORIGIN = 'existing';\n}\n";

    private string $root = '';

    private string $workingDirectory = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-shared-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/shared', 0o775, true);
        file_put_contents(filename: $this->root . '/widgets.json', data: (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Widgets', 'version' => '1.0.0'],
            'paths' => ['/api/test/widgets' => ['post' => [
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                'Widget' => ['type' => 'object', 'required' => ['color'], 'properties' => ['color' => ['type' => 'string', 'minLength' => 1]]],
            ]],
        ]));
        $this->workingDirectory = (string)getcwd();
        chdir($this->root);
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        SoakHarness::deleteRecursively($this->root);
    }

    /**
     * A class of the application's own under a service's name is not replaced: the run is refused, naming
     * the file, and nothing is written — neither the services nor the DTOs.
     */
    public function testAHandWrittenServiceIsNotReplaced(): void
    {
        $handWritten = sprintf(self::HAND_WRITTEN, 'DtoValidator');
        file_put_contents($this->root . '/shared/DtoValidator.php', $handWritten);

        $tester = $this->generateServices();

        $this->assertSame(1, $tester->getStatusCode());
        $display = (string)preg_replace('/\s+/', '', $tester->getDisplay());
        $this->assertStringContainsString('Refusingtoreplace', $display);
        $this->assertStringContainsString('DtoValidator.php', $display);
        $this->assertSame($handWritten, file_get_contents($this->root . '/shared/DtoValidator.php'));
        $this->assertSame(['.', '..', 'DtoValidator.php'], scandir($this->root . '/shared'));
        $this->assertDirectoryDoesNotExist($this->root . '/gen');
    }

    /** The PHP API's copy refuses the same file. */
    public function testThePhpApiDoesNotReplaceAHandWrittenServiceEither(): void
    {
        $handWritten = sprintf(self::HAND_WRITTEN, 'DtoNormalizer');
        file_put_contents($this->root . '/shared/DtoNormalizer.php', $handWritten);

        try {
            (new GenerateDtoCommand())->copyCommonServices(
                outputDirectory: $this->root . '/gen',
                namespace: 'Review',
                dtoGeneratorDirectory: $this->root . '/shared',
                dtoGeneratorNamespace: 'Shared',
            );
            $this->fail('a hand-written service is refused');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Refusing to replace', $exception->getMessage());
        }
        $this->assertSame($handWritten, file_get_contents($this->root . '/shared/DtoNormalizer.php'));
    }

    /**
     * Without `--with-psr7` the PSR-7 deserializer is not copied, and a copy an earlier run left goes — but a
     * file of that name that is no copy of the package's stays, and the run names it.
     */
    public function testAHandWrittenPsr7DeserializerIsNotDeleted(): void
    {
        $handWritten = sprintf(self::HAND_WRITTEN, 'DtoDeserializerPsr7');
        file_put_contents($this->root . '/shared/DtoDeserializerPsr7.php', $handWritten);

        $tester = $this->generateServices();

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($handWritten, file_get_contents($this->root . '/shared/DtoDeserializerPsr7.php'));
        // The console wraps a long temp path mid-word, so the display is compared without any whitespace.
        $this->assertStringContainsString('DtoDeserializerPsr7.phpstays', (string)preg_replace('/\s+/', '', $tester->getDisplay()));
        $this->assertFileExists($this->root . '/shared/DtoValidator.php');
    }

    /**
     * The copies an earlier release wrote carry no marker. Their text is the package's, most of it this
     * version's too: they are replaced, and an unused one removed. So is this release's own copy.
     */
    public function testCopiesOfAnEarlierReleaseAreReplacedAndRemoved(): void
    {
        $earlierValidator = $this->earlierReleaseCopy('Service/DtoValidator.php');
        file_put_contents($this->root . '/shared/DtoValidator.php', $earlierValidator);
        file_put_contents($this->root . '/shared/DtoDeserializerPsr7.php', $this->earlierReleaseCopy('Service/DtoDeserializerPsr7.php'));

        $tester = $this->generateServices();

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $validator = (string)file_get_contents($this->root . '/shared/DtoValidator.php');
        $this->assertNotSame($earlierValidator, $validator);
        $this->assertStringContainsString('copy of a runtime service', $validator);
        $this->assertStringContainsString('namespace Shared;', $validator);
        $this->assertFileDoesNotExist($this->root . '/shared/DtoDeserializerPsr7.php');

        file_put_contents($this->root . '/shared/DtoValidator.php', $validator . "\n// edited\n");
        $this->assertSame(0, $this->generateServices()->getStatusCode(), 'the marked copy, edited or not, is the package\'s');
        $this->assertSame($validator, file_get_contents($this->root . '/shared/DtoValidator.php'));
    }

    /**
     * A copy written before a service was split in several (5.4.0: DtoValidator into its walk and keyword
     * services) holds the lines now spread over the new files. Compared with the new façade alone it would
     * share almost nothing and be kept as hand-written, refusing the run; it is recognised as ours.
     */
    public function testACopyFromBeforeAServiceWasSplitIsStillOurs(): void
    {
        $body = '';
        foreach (['DtoValidationWalk', 'DtoCompositionKeywords', 'DtoObjectKeywords', 'DtoArrayKeywords', 'DtoClassRules'] as $part) {
            $source = $this->earlierReleaseCopy('Service/' . $part . '.php');
            $body .= substr($source, (int)strpos($source, "\n", (int)strpos($source, 'final ')));
        }
        $unsplit = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Shared;\n\nfinal class DtoValidator\n{" . $body . "\n}\n";
        file_put_contents($this->root . '/shared/DtoValidator.php', $unsplit);

        $tester = $this->generateServices();

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('copy of a runtime service', (string)file_get_contents($this->root . '/shared/DtoValidator.php'));
    }

    /**
     * Two runs of different documents share `--traits-directory`; one validates the wire, the other does
     * not. Neither removes a trait the other's DTOs use — whichever runs last — and the DTOs of both load
     * in a fresh PHP process. The run that leaves a trait it does not use names it.
     */
    #[DataProvider('runOrders')]
    public function testRunsSharingATraitsDirectoryKeepEachOthersTraits(bool $wireValidationFirst): void
    {
        file_put_contents(filename: $this->root . '/gadgets.json', data: str_replace(
            search: ['Widget', 'widgets'],
            replace: ['Gadget', 'gadgets'],
            subject: (string)file_get_contents($this->root . '/widgets.json'),
        ));
        $runs = [
            ['--file' => 'widgets.json', '--directory' => 'first', '--namespace' => 'First', '--wire-validation' => true],
            ['--file' => 'gadgets.json', '--directory' => 'second', '--namespace' => 'Second'],
        ];
        if (!$wireValidationFirst) {
            $runs = array_reverse($runs);
        }
        $last = null;
        foreach ($runs as $options) {
            $last = new CommandTester(new GenerateDtoCommand());
            $last->execute($options + ['--mode' => 'symfony', '--traits-directory' => 'traits', '--traits-namespace' => 'CommonTraits']);
            $this->assertSame(0, $last->getStatusCode(), $last->getDisplay());
        }
        $this->assertStringContainsString('use OpenApiWireValidation;', (string)file_get_contents($this->root . '/first/Widget.php'));
        $this->assertFileExists($this->root . '/traits/OpenApiWireValidation.php');
        if ($wireValidationFirst) {
            $this->assertNotNull($last);
            $this->assertStringContainsString('OpenApiWireValidation.phpstaysin--traits-directory', (string)preg_replace('/\s+/', '', $last->getDisplay()));
        }

        file_put_contents($this->root . '/load.php', sprintf(
            <<<'PHP'
                <?php
                require %s;
                spl_autoload_register(static function (string $class): void {
                    $directories = ['CommonTraits' => 'traits', 'First' => 'first', 'Second' => 'second'];
                    [$namespace, $name] = explode('\\', $class, 2) + [1 => ''];
                    if (array_key_exists($namespace, $directories) && is_file(__DIR__ . '/' . $directories[$namespace] . '/' . $name . '.php')) {
                        require __DIR__ . '/' . $directories[$namespace] . '/' . $name . '.php';
                    }
                });
                echo var_export(class_exists(First\Widget::class), true), ' ', var_export(class_exists(Second\Gadget::class), true);
                PHP,
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
        ));
        exec(sprintf('%s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($this->root . '/load.php')), $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame('true true', implode("\n", $output));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function runOrders(): iterable
    {
        yield 'wire validation first' => [true];
        yield 'wire validation last' => [false];
    }

    private function generateServices(): CommandTester
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute([
            '--file' => 'widgets.json',
            '--directory' => 'gen',
            '--namespace' => 'Review',
            '--runtime-services-directory' => $this->root . '/shared',
            '--runtime-services-namespace' => 'Shared',
        ]);

        return $tester;
    }

    /**
     * A copy as an earlier release wrote it: the package's file in the target namespace, without the marker,
     * and with every second line of substance spelled otherwise — releases change the services' text.
     */
    private function earlierReleaseCopy(string $relativePath): string
    {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/src/' . $relativePath);
        $source = (string)preg_replace('/^namespace OpenapiPhpDtoGenerator\\\(?:Service|Contract);/m', 'namespace Shared;', $source);
        $lines = explode("\n", $source);
        $changed = 0;
        foreach ($lines as $index => $line) {
            if (strlen(trim($line)) >= 20 && str_starts_with(trim($line), '*') && $changed++ % 2 === 0) {
                $lines[$index] = $line . ' (as an earlier release said it)';
            }
        }

        return implode("\n", $lines);
    }
}
