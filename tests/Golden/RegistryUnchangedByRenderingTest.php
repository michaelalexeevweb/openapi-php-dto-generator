<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DtoGenerator;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Rendering only reads the registry.
 *
 * Every class is analysed before the first is rendered (`registryComplete`): the run keeps the registry
 * as analysis left it, and once every class, enum and trait is rendered the registry is compared with
 * it — every class, its namespace and output directory, its schema, its discriminator, its parent and
 * union relations. A class or a fact registered while rendering would be seen by the classes rendered
 * after it and not by those before, so the output would depend on the order of rendering.
 */
final class RegistryUnchangedByRenderingTest extends TestCase
{
    private const array SPECS = [
        '3.0' => __DIR__ . '/../../OpenApiExamples/example-3.0.yaml',
        '3.1' => __DIR__ . '/../../OpenApiExamples/example-3.1.yaml',
        'multi-file' => __DIR__ . '/../../OpenApiExamples/example-multi-file/api.yaml',
    ];

    private string $outputDirectory = '';

    protected function setUp(): void
    {
        $this->outputDirectory = sys_get_temp_dir() . '/openapi-dto-registry-' . getmypid();
        $this->deleteRecursively($this->outputDirectory);
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('corpusAndModeProvider')]
    public function testRenderingLeavesTheRegistryAsAnalysisLeftIt(string $specName, string $mode): void
    {
        $specFile = realpath(self::SPECS[$specName]);
        self::assertIsString($specFile);
        $command = new GenerateDtoCommand();
        $generated = $command->generateFromFile(filePath: $specFile, outputDirectory: $this->outputDirectory, namespace: 'RegistryCorpus', mode: $mode);
        self::assertGreaterThan(0, $generated);

        $generator = (new ReflectionProperty($command, 'generator'))->getValue($command);
        self::assertInstanceOf(DtoGenerator::class, $generator);
        $run = $generator->run();
        $analysed = $run->registryAtCompletion();
        self::assertNotNull($analysed, 'the run never completed its registry');
        self::assertNotSame([], $analysed->classes);

        $rendered = $run->registrySnapshot();
        self::assertSame(array_keys($analysed->classes), array_keys($rendered->classes), 'rendering registered or dropped a class');
        foreach ($analysed->classes as $className => $facts) {
            self::assertSame($facts, $rendered->classes[$className], sprintf('rendering changed what is registered for %s', $className));
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function corpusAndModeProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::SPECS) as $specName) {
            foreach (GenerationMode::cases() as $mode) {
                $cases[$specName . ' ' . $mode->value] = [$specName, $mode->value];
            }
        }

        return $cases;
    }

    private function deleteRecursively(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->deleteRecursively($path . DIRECTORY_SEPARATOR . $entry);
        }
        rmdir($path);
    }
}
