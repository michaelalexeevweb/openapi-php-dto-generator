<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Symfony;

use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Symfony-mode DTOs type their list items in phpdoc only (`list<Tone>`, `array<Line>`), and the serializer
 * reads phpdoc only through `PhpStanExtractor` (phpstan/phpdoc-parser + phpdocumentor/type-resolver) or
 * `PhpDocExtractor` (phpdocumentor/reflection-docblock), which framework-bundle registers only when the
 * packages are installed. Without one an enum item stays a string and fails its `Assert\Type`; the
 * generator says so, asking its own process — which usually is the application — whether they load.
 */
final class SymfonyPhpdocExtractorWarningTest extends TestCase
{
    private const string DOC_BLOCK = 'phpDocumentor\Reflection\DocBlockFactoryInterface';
    private const string PHPDOC_PARSER = 'PHPStan\PhpDocParser\Parser\PhpDocParser';
    private const string TYPE_RESOLVER = 'phpDocumentor\Reflection\Types\ContextFactory';

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('openapi_phpdoc_extractor_', true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('itemsTypedInPhpdoc')]
    public function testWarnsWhenNoPhpdocExtractorLoads(array $property): void
    {
        $warnings = $this->warnings(property: $property, installed: [], mode: 'symfony');

        $this->assertCount(1, $warnings, implode("\n", $warnings));
        $this->assertStringContainsString('symfony/serializer-pack', $warnings[0]);
        $this->assertStringContainsString('phpdocumentor/reflection-docblock', $warnings[0]);
        $this->assertStringContainsString('phpdocumentor/type-resolver', $warnings[0]);
        $this->assertStringContainsString('phpstan/phpdoc-parser', $warnings[0]);
        $this->assertStringContainsString('"require"', $warnings[0]);
        $this->assertStringContainsString('Serializer wiring the generated DTOs rely on', $warnings[0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function itemsTypedInPhpdoc(): iterable
    {
        yield 'list of enum cases' => [['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tone']]];
        yield 'list of DTOs' => [['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Line']]];
        yield 'map of DTOs' => [['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Line']]];
        yield 'list of dates' => [['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time']]];
    }

    public function testPhpdocParserWithoutTypeResolverStillWarns(): void
    {
        // framework-bundle registers PhpStanExtractor only when phpdocumentor/type-resolver loads too.
        $warnings = $this->warnings(property: self::toneList(), installed: [self::PHPDOC_PARSER], mode: 'symfony');

        $this->assertCount(1, $warnings, implode("\n", $warnings));
    }

    /**
     * @param list<string> $installed
     */
    #[DataProvider('extractorInstalled')]
    public function testSilentWhenAnExtractorLoads(array $installed): void
    {
        $this->assertSame([], $this->warnings(property: self::toneList(), installed: $installed, mode: 'symfony'));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function extractorInstalled(): iterable
    {
        yield 'PhpDocExtractor' => [[self::DOC_BLOCK]];
        yield 'PhpStanExtractor' => [[self::PHPDOC_PARSER, self::TYPE_RESOLVER]];
    }

    public function testSilentWhenItemsAreScalar(): void
    {
        $property = ['type' => 'array', 'items' => ['type' => 'string']];

        $this->assertSame([], $this->warnings(property: $property, installed: [], mode: 'symfony'));
    }

    public function testSilentOutsideSymfonyMode(): void
    {
        $this->assertSame([], $this->warnings(property: self::toneList(), installed: [], mode: 'runtime'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function toneList(): array
    {
        return ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tone']];
    }

    /**
     * @param array<string, mixed> $property
     * @param list<string> $installed
     * @return array<int, string>
     */
    private function warnings(array $property, array $installed, string $mode): array
    {
        $command = new GenerateDtoCommand(
            classExists: static fn(string $class): bool => in_array($class, $installed, true),
        );
        $command->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'Palette', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [
                    'Tone' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                    'Line' => ['type' => 'object', 'properties' => ['width' => ['type' => 'integer']]],
                    'Canvas' => ['type' => 'object', 'properties' => ['items' => $property]],
                ]],
            ],
            outputDirectory: $this->directory,
            namespace: 'PhpdocExtractorWarning',
            mode: $mode,
        );

        return array_values(array_filter(
            array: $command->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, 'phpdoc'),
        ));
    }
}
