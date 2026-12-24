<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use Closure;
use OpenapiPhpDtoGenerator\Command\GeneratedFilePublisher;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\RuntimeServiceCopies;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `generateFromFile()` / `generateFromArray()` given the runtime services' placement: the DTOs, the traits and
 * the service copies are ONE plan, checked once and written in one transaction — the files the console command
 * writes for the same options. Before 5.4.0 the PHP API published them as two transactions
 * (`generateFromFile()`, then `copyCommonServices()`): a failure in the second left the DTOs of the first.
 */
final class OneCallPublicationTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-one-call-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/api', 0o775, true);
        mkdir($this->root . '/cli', 0o775, true);
        file_put_contents($this->root . '/widgets.json', (string)json_encode(self::document()));
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    /**
     * @param array<string, mixed> $apiArguments the named arguments of the API call beyond file, output and namespace
     * @param array<string, mixed> $cliOptions the options of the console run beyond --file, --directory and --namespace
     * @param array{0: string, 1: string}|null $sharedTraits `useSharedTraits()` below the side's root: directory, namespace
     */
    #[DataProvider('optionSets')]
    public function testOneCallWritesWhatTheCommandWrites(array $apiArguments, array $cliOptions, ?array $sharedTraits, bool $fromArray): void
    {
        $api = new GenerateDtoCommand();
        if ($sharedTraits !== null) {
            $api->useSharedTraits(directory: $this->root . '/api/' . $sharedTraits[0], namespace: $sharedTraits[1]);
        }
        $this->inDirectory($this->root . '/api', function () use ($api, $apiArguments, $fromArray): void {
            $arguments = [...$apiArguments];
            foreach (['runtimeServicesDirectory'] as $name) {
                if (is_string($arguments[$name] ?? null) && str_starts_with($arguments[$name], '{root}')) {
                    $arguments[$name] = str_replace('{root}', $this->root . '/api', $arguments[$name]);
                }
            }
            if ($fromArray) {
                $api->generateFromArray(self::document(), $this->root . '/api/out', 'Shop\Dto', ...$arguments);
            } else {
                $api->generateFromFile($this->root . '/widgets.json', $this->root . '/api/out', 'Shop\Dto', ...$arguments);
            }
        });

        $tester = new CommandTester(new GenerateDtoCommand());
        $options = [];
        foreach ($cliOptions as $name => $value) {
            $options[$name] = is_string($value) ? str_replace('{root}', $this->root . '/cli', $value) : $value;
        }
        $this->inDirectory($this->root . '/cli', function () use ($tester, $options): void {
            $tester->execute([
                '--file' => $this->root . '/widgets.json',
                '--directory' => $this->root . '/cli/out',
                '--namespace' => 'Shop\Dto',
                ...$options,
            ]);
        });
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $written = $this->tree($this->root . '/api');
        $this->assertNotSame([], $written);
        $expected = $this->tree($this->root . '/cli');
        if ($fromArray) {
            // A document handed over as an array has no file for the header to link: all else is the same.
            $expected = array_map(
                static fn(string $content): string => str_replace("\n *\n */", "\n */", (string)preg_replace('~\n \* Spec: @see [^\n]*~', '', $content)),
                $expected,
            );
        }
        $this->assertSame($expected, $written);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array{0: string, 1: string}|null, 3: bool}>
     */
    public static function optionSets(): iterable
    {
        yield 'runtime, default Common' => [
            ['runtimeServicesDirectory' => 'Common'],
            ['--runtime-services-directory' => null],
            null,
            false,
        ];
        yield 'runtime, own directory and namespace, PSR-7' => [
            ['runtimeServicesDirectory' => '{root}/runtime', 'runtimeServicesNamespace' => 'Shop\Runtime', 'withPsr7' => true],
            ['--runtime-services-directory' => '{root}/runtime', '--runtime-services-namespace' => 'Shop\Runtime', '--with-psr7' => true],
            null,
            false,
        ];
        yield 'runtime, relative directory, namespace derived' => [
            ['runtimeServicesDirectory' => 'lib/Runtime'],
            ['--runtime-services-directory' => 'lib/Runtime'],
            null,
            false,
        ];
        yield 'runtime, document as an array' => [
            ['runtimeServicesDirectory' => '{root}/runtime', 'runtimeServicesNamespace' => 'Shop\Runtime'],
            ['--runtime-services-directory' => '{root}/runtime', '--runtime-services-namespace' => 'Shop\Runtime'],
            null,
            true,
        ];
        yield 'symfony, shared traits' => [
            ['mode' => 'symfony'],
            ['--mode' => 'symfony', '--traits-directory' => '{root}/traits', '--traits-namespace' => 'Shop\Traits'],
            ['traits', 'Shop\Traits'],
            false,
        ];
        yield 'symfony, shared traits, services ignored' => [
            ['mode' => 'symfony', 'runtimeServicesDirectory' => '{root}/runtime', 'runtimeServicesNamespace' => 'Shop\Runtime'],
            ['--mode' => 'symfony', '--traits-directory' => '{root}/traits', '--traits-namespace' => 'Shop\Traits', '--runtime-services-directory' => '{root}/runtime', '--runtime-services-namespace' => 'Shop\Runtime'],
            ['traits', 'Shop\Traits'],
            false,
        ];
    }

    /** A mode with no use for the services says so, as the command does. */
    public function testIgnoredServiceArgumentsAreWarnedAbout(): void
    {
        $api = new GenerateDtoCommand();
        $api->generateFromFile(
            filePath: $this->root . '/widgets.json',
            outputDirectory: $this->root . '/api/out',
            namespace: 'Shop\Dto',
            mode: 'laravel',
            runtimeServicesDirectory: $this->root . '/api/runtime',
        );

        $this->assertDirectoryDoesNotExist($this->root . '/api/runtime');
        $this->assertStringContainsString('ignored with mode laravel', implode("\n", $api->getGenerationWarnings()));
    }

    /**
     * An empty directory is refused, as `--traits-directory=` is: it read as the working directory and wrote
     * every service file there, under the namespace `Generated`.
     */
    #[DataProvider('emptyDirectories')]
    public function testAnEmptyServicesDirectoryIsRefused(string $directory): void
    {
        $this->inDirectory($this->root . '/api', function () use ($directory): void {
            $api = new GenerateDtoCommand();
            try {
                $api->generateFromArray(
                    openApi: self::document(),
                    outputDirectory: $this->root . '/api/out',
                    namespace: 'Shop\Dto',
                    runtimeServicesDirectory: $directory,
                );
                $this->fail('An empty runtimeServicesDirectory was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('runtimeServicesDirectory cannot be empty', $exception->getMessage());
            }
            try {
                $api->copyCommonServices(outputDirectory: $this->root . '/api/out', namespace: 'Shop\Dto', dtoGeneratorDirectory: $directory);
                $this->fail('An empty dtoGeneratorDirectory was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('dtoGeneratorDirectory cannot be empty', $exception->getMessage());
            }
        });
        $tester = new CommandTester(new GenerateDtoCommand());
        $this->inDirectory($this->root . '/cli', function () use ($tester, $directory): void {
            $tester->execute([
                '--file' => $this->root . '/widgets.json',
                '--directory' => $this->root . '/cli/out',
                '--namespace' => 'Shop\Dto',
                '--runtime-services-directory' => $directory,
            ]);
        });

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Option --runtime-services-directory cannot be empty', $tester->getDisplay());
        $this->assertSame([], $this->tree($this->root . '/api'));
        $this->assertSame([], $this->tree($this->root . '/cli'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyDirectories(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['  '];
    }

    /**
     * A failure while a service file is written, or moved into place, leaves no DTO and no service file:
     * the tree is as it was — on a first run (nothing there) and on a regeneration (the last run's output).
     */
    #[DataProvider('failures')]
    public function testAFailureWhileCopyingAServiceLeavesTheTreeAsItWas(string $step, bool $regenerate): void
    {
        $runtime = $this->root . '/api/runtime';
        if ($regenerate) {
            (new GenerateDtoCommand())->generateFromFile(
                filePath: $this->root . '/widgets.json',
                outputDirectory: $this->root . '/api/out',
                namespace: 'Shop\Dto',
                runtimeServicesDirectory: $runtime,
                runtimeServicesNamespace: 'Shop\Runtime',
            );
            $document = self::document();
            $document['components']['schemas']['Gadget'] = ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]];
            file_put_contents($this->root . '/widgets.json', (string)json_encode($document));
        }
        $before = $this->tree($this->root);

        $failed = false;
        // A staged service file sits beside its target, in the services directory.
        $isServiceFile = static fn(string $path): bool => dirname($path) === $runtime;
        $publisher = $step === 'write'
            ? new GeneratedFilePublisher(write: static function (string $path, string $content) use ($isServiceFile, &$failed): bool {
                if (!$failed && $isServiceFile($path)) {
                    $failed = true;

                    return false;
                }

                return @file_put_contents($path, $content) === strlen($content);
            })
            : new GeneratedFilePublisher(rename: static function (string $source, string $target) use ($runtime, &$failed): bool {
                // The install of a service file — after every DTO is in place.
                if (!$failed && $target === $runtime . '/DtoValidator.php') {
                    $failed = true;

                    return false;
                }

                return @rename($source, $target);
            });

        try {
            (new GenerateDtoCommand(publisher: $publisher))->generateFromFile(
                filePath: $this->root . '/widgets.json',
                outputDirectory: $this->root . '/api/out',
                namespace: 'Shop\Dto',
                runtimeServicesDirectory: $runtime,
                runtimeServicesNamespace: 'Shop\Runtime',
            );
            $this->fail('the injected failure did not fail the run');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('Rollback requires attention', $exception->getMessage());
        }

        $this->assertTrue($failed, 'the failure was injected');
        $this->assertSame($before, $this->tree($this->root));
        $this->assertSame([], glob($this->root . '/{,*/,*/*/,*/*/*/}.openapi-*', GLOB_BRACE) ?: []);
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function failures(): iterable
    {
        yield 'write, first run' => ['write', false];
        yield 'write, regeneration' => ['write', true];
        yield 'move, first run' => ['rename', false];
        yield 'move, regeneration' => ['rename', true];
    }

    /**
     * A service copy that would replace a hand-written file is refused by the plan's check, before anything is
     * written: no DTO either. Two calls wrote the DTOs first and only then refused the copy.
     */
    public function testTheCheckRefusesAServiceOverAHandWrittenFileBeforeAnyWrite(): void
    {
        $runtime = $this->root . '/api/runtime';
        mkdir($runtime, 0o775, true);
        file_put_contents($runtime . '/DtoValidator.php', "<?php\n\nnamespace Shop\\Runtime;\n\nfinal class DtoValidator\n{\n    // mine\n}\n");
        $before = $this->tree($this->root);

        try {
            (new GenerateDtoCommand())->generateFromFile(
                filePath: $this->root . '/widgets.json',
                outputDirectory: $this->root . '/api/out',
                namespace: 'Shop\Dto',
                runtimeServicesDirectory: $runtime,
                runtimeServicesNamespace: 'Shop\Runtime',
            );
            $this->fail('a hand-written file was replaced');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('DtoValidator.php', $exception->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->root . '/api/out');
        $this->assertSame($before, $this->tree($this->root));
    }

    /** The two calls stay supported: DTOs, then the services, the same service files as the one call. */
    public function testTheTwoCallPathStillCopiesTheServices(): void
    {
        $api = new GenerateDtoCommand();
        $api->generateFromFile(filePath: $this->root . '/widgets.json', outputDirectory: $this->root . '/api/out', namespace: 'Shop\Dto');
        $api->copyCommonServices(
            outputDirectory: $this->root . '/api/out',
            namespace: 'Shop\Dto',
            dtoGeneratorDirectory: $this->root . '/api/runtime',
            dtoGeneratorNamespace: 'Shop\Runtime',
        );
        (new GenerateDtoCommand())->generateFromFile(
            filePath: $this->root . '/widgets.json',
            outputDirectory: $this->root . '/cli/out',
            namespace: 'Shop\Dto',
            runtimeServicesDirectory: $this->root . '/cli/runtime',
            runtimeServicesNamespace: 'Shop\Runtime',
        );

        $this->assertFileExists($this->root . '/api/out/Widget.php');
        $copied = array_keys(array_filter(
            array: $this->tree($this->root . '/api/runtime'),
            callback: static fn(string $content): bool => $content !== '/',
        ));
        $expected = array_keys((new RuntimeServiceCopies())->render(targetNamespace: 'Shop\Runtime', withPsr7: false));
        sort($expected);
        $this->assertSame($expected, $copied);
        $this->assertSame($this->tree($this->root . '/cli/runtime'), $this->tree($this->root . '/api/runtime'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Widgets', 'version' => '1.0.0'],
            'paths' => ['/widgets' => ['post' => [
                'operationId' => 'createWidget',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]],
                'responses' => ['201' => ['description' => 'created', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]]],
            ]]],
            'components' => ['schemas' => [
                'Widget' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string', 'minLength' => 1],
                        'colour' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
            ]],
        ];
    }

    private function inDirectory(string $directory, Closure $run): void
    {
        $previous = (string)getcwd();
        chdir($directory);
        try {
            $run();
        } finally {
            chdir($previous);
        }
    }

    /**
     * Relative path => contents of every file, and `/` for every directory, sorted.
     *
     * @return array<string, string>
     */
    private function tree(string $directory, string $prefix = ''): array
    {
        $tree = [];
        foreach (is_dir($directory) ? (array)scandir($directory) : [] as $entry) {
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
