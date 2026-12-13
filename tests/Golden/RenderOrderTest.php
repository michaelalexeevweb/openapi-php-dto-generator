<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\Generation\DtoGenerator;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;
use OpenapiPhpDtoGenerator\Command\Target\Emission\EmitterProfileFactory;
use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The classes of a run come out the same whatever order they are rendered in.
 *
 * Rendering reads the registry: which classes exist, which short names a namespace already declares.
 * Every class is analysed — and everything analysis registers, an inline enum among it — before the
 * first one is rendered, so the registry is complete when rendering starts. Here each corpus is
 * generated twice per mode, the second time with the classes rendered last to first, and the two
 * runs must write the same files byte for byte and report the same warnings (in another order: a
 * warning is reported by the class that meets it).
 */
final class RenderOrderTest extends TestCase
{
    private const array SPECS = [
        '3.0' => __DIR__ . '/../../OpenApiExamples/example-3.0.yaml',
        '3.1' => __DIR__ . '/../../OpenApiExamples/example-3.1.yaml',
        'multi-file' => __DIR__ . '/../../OpenApiExamples/example-multi-file/api.yaml',
    ];
    /** A document whose classes only imply their enums: analysis registers them. */
    private const string INLINE_ENUMS = 'inline enums';
    private const string NAMESPACE = 'RenderOrderCorpus';

    private string $outputDirectory = '';

    protected function setUp(): void
    {
        $this->outputDirectory = sys_get_temp_dir() . '/openapi-dto-render-order-' . getmypid();
        $this->deleteRecursively($this->outputDirectory);
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testRenderingLastToFirstWritesWhatFirstToLastWrites(string $mode): void
    {
        foreach ([...array_keys(self::SPECS), self::INLINE_ENUMS] as $specName) {
            $inOrder = $this->generate(specName: $specName, mode: $mode, reversed: false);
            $reversed = $this->generate(specName: $specName, mode: $mode, reversed: true);

            self::assertSame($inOrder, $reversed, sprintf('%s in %s mode: rendering order changed the output.', $specName, $mode));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /**
     * Relative path => contents of every file the run writes, and its warnings, sorted, under a key
     * no path can take.
     *
     * @return array<string, string>
     */
    private function generate(string $specName, string $mode, bool $reversed): array
    {
        $this->deleteRecursively($this->outputDirectory);
        $capabilities = Capabilities::of(Target::minimum($mode));
        $generator = new DtoGenerator(
            config: new GenerationConfig(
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
            ),
            capabilities: $capabilities,
            renderInReverseOrder: $reversed,
        );
        if ($specName === self::INLINE_ENUMS) {
            $generated = $generator->generateFromArray(openApi: self::inlineEnumDocument(), outputDirectory: $this->outputDirectory, namespace: self::NAMESPACE);
        } else {
            $specFile = realpath(self::SPECS[$specName]);
            self::assertIsString($specFile);
            $generated = $generator->generateFromFile(filePath: $specFile, outputDirectory: $this->outputDirectory, namespace: self::NAMESPACE);
        }
        self::assertGreaterThan(0, $generated);

        $files = [];
        $walk = static function (string $directory, string $prefix) use (&$walk, &$files): void {
            $entries = scandir($directory) ?: [];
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
                $files[$prefix . $entry] = (string)file_get_contents($path);
            }
        };
        $walk($this->outputDirectory, '');
        $warnings = $generator->run()->warnings();
        sort($warnings, SORT_STRING);
        $files['(warnings)'] = implode("\n", $warnings);

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    private static function inlineEnumDocument(): array
    {
        $colour = ['type' => 'string', 'enum' => ['crimson', 'azure']];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Inline enums', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Alpha' => [
                        'type' => 'object',
                        'required' => ['shade'],
                        'properties' => [
                            'shade' => $colour,
                            'beta' => ['$ref' => '#/components/schemas/Beta'],
                        ],
                    ],
                    'Beta' => [
                        'type' => 'object',
                        'properties' => [
                            'size' => ['type' => 'string', 'enum' => ['small', 'large']],
                            'alpha' => ['$ref' => '#/components/schemas/Alpha'],
                            'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['round', 'square']]],
                        ],
                    ],
                ],
            ],
        ];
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
