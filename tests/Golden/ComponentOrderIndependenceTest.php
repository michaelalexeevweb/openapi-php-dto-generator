<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\GeneratedOutputInvariants;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The output of a document does not depend on the order its components are listed in.
 *
 * Several facts are decided lazily while classes render — a recursive class's fold is made the first time a
 * class names it (`ConstraintExtractor::recursiveFoldMarker()`), a union's members are registered as they are
 * met — so state one class leaves behind can change what the next one writes. Such a leak shows here as a
 * class whose bytes differ once the component list is reversed, before a payload ever finds it.
 */
final class ComponentOrderIndependenceTest extends TestCase
{
    private const array SPECS = [
        'openapi30' => __DIR__ . '/../../OpenApiExamples/example-3.0.yaml',
        'openapi31' => __DIR__ . '/../../OpenApiExamples/example-3.1.yaml',
    ];

    private string $outputDirectory = '';

    protected function tearDown(): void
    {
        if (getenv('KEEP_ORDER_OUTPUT')) {
            return;
        }
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('cases')]
    public function testReversedComponentsGenerateTheSameClasses(string $spec, GenerationMode $mode): void
    {
        $this->outputDirectory = __DIR__ . '/output-component-order-' . $mode->value;
        $this->deleteRecursively($this->outputDirectory);

        /** @var array<string, mixed> $document */
        $document = Yaml::parseFile(self::SPECS[$spec]);
        $schemas = $document['components']['schemas'] ?? [];
        self::assertIsArray($schemas);
        $reversed = $document;
        $reversed['components']['schemas'] = array_reverse($schemas, true);

        $asListed = $this->generate(document: $document, directory: $this->outputDirectory . '/listed', mode: $mode);
        $asReversed = $this->generate(document: $reversed, directory: $this->outputDirectory . '/reversed', mode: $mode);

        self::assertSame(array_keys($asListed), array_keys($asReversed), 'the same files');
        $differing = array_keys(array_filter($asListed, static fn(string $code, string $file): bool => $asReversed[$file] !== $code, ARRAY_FILTER_USE_BOTH));
        self::assertSame([], $differing, 'files whose content depends on the component order');
    }

    /**
     * @return iterable<string, array{string, GenerationMode}>
     */
    public static function cases(): iterable
    {
        foreach (array_keys(self::SPECS) as $spec) {
            foreach (GenerationMode::cases() as $mode) {
                yield $spec . ' ' . $mode->value => [$spec, $mode];
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, string> file name => content, by name
     */
    private function generate(array $document, string $directory, GenerationMode $mode): array
    {
        mkdir($directory, 0o755, true);
        (new GenerateDtoCommand())->generateFromArray(openApi: $document, outputDirectory: $directory, namespace: 'OrderCheck', mode: $mode->value);

        $files = [];
        foreach (glob($directory . '/*.php') ?: [] as $file) {
            $files[basename($file)] = GeneratedOutputInvariants::withDocumentOrderedListsSorted((string)file_get_contents($file));
        }
        ksort($files);

        return $files;
    }

    private function deleteRecursively(string $directory): void
    {
        if ($directory === '' || !is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : unlink($path);
        }
        rmdir($directory);
    }
}
