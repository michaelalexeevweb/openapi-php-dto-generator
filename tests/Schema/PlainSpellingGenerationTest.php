<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Schema;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Normalizer rule 6 seen from the generated code: a plain keyword written a second way generates the very
 * files the canonical spelling does, in every mode. Before the rule every pair below generated different
 * code — interpreter code that checked nothing (`required: []`, `items: {}`, `additionalProperties: true`,
 * a date format on an integer), `multiple_of:1` / `DivisibleBy(1)`, a PHP union in the order the list was
 * written, no `Example:` docblock for a one-value `examples`.
 */
final class PlainSpellingGenerationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = (string)realpath(sys_get_temp_dir()) . '/opg-plain-spelling-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $this->remove($this->directory);
    }

    /**
     * @param array<string, mixed> $canonical the Widget properties, canonical
     * @param array<string, mixed> $respelled the same properties written the other way
     */
    #[DataProvider('spellings')]
    public function testTheRespellingGeneratesTheCanonicalFiles(GenerationMode $mode, string $openApi, array $canonical, array $respelled): void
    {
        $expected = $this->generated(mode: $mode, openApi: $openApi, properties: $canonical, label: 'canonical');
        $actual = $this->generated(mode: $mode, openApi: $openApi, properties: $respelled, label: 'respelled');

        $this->assertNotSame([], $expected);
        $this->assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{GenerationMode, string, array<string, mixed>, array<string, mixed>}>
     */
    public static function spellings(): iterable
    {
        $hue = ['hue' => ['type' => 'string']];
        $pairs = [
            '3.1 keywords' => [
                '3.1.0',
                [
                    'alpha' => ['type' => 'string', 'example' => 'abc'],
                    'beta' => ['type' => 'integer', 'minimum' => 2, 'maximum' => 9],
                    'gamma' => ['type' => ['string', 'integer']],
                    'delta' => ['type' => 'boolean', 'enum' => [true]],
                    'epsilon' => ['type' => 'object', 'properties' => $hue],
                    'zeta' => ['type' => 'array'],
                    'eta' => ['type' => 'integer'],
                ],
                [
                    'alpha' => ['type' => ['string'], 'examples' => ['abc']],
                    'beta' => ['type' => 'integer', 'minimum' => 2.0, 'maximum' => 9.0, 'multipleOf' => 1],
                    'gamma' => ['type' => ['integer', 'string']],
                    'delta' => ['type' => 'boolean', 'const' => true],
                    'epsilon' => ['type' => 'object', 'properties' => $hue, 'required' => [], 'additionalProperties' => true],
                    'zeta' => ['type' => 'array', 'items' => []],
                    'eta' => ['type' => 'integer', 'format' => 'date-time'],
                ],
            ],
            '3.0 exclusive bounds' => [
                '3.0.3',
                [
                    'alpha' => ['type' => 'integer', 'exclusiveMinimum' => 2],
                    'beta' => ['type' => 'number', 'maximum' => 9],
                ],
                [
                    'alpha' => ['type' => 'integer', 'minimum' => 2, 'exclusiveMinimum' => true],
                    'beta' => ['type' => 'number', 'maximum' => 9, 'exclusiveMaximum' => false],
                ],
            ],
        ];
        foreach ($pairs as $key => [$openApi, $canonical, $respelled]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $openApi, $canonical, $respelled];
            }
        }
    }

    /**
     * Every generated file, by its path below the output directory.
     *
     * @param array<string, mixed> $properties
     * @return array<string, string>
     */
    private function generated(GenerationMode $mode, string $openApi, array $properties, string $label): array
    {
        $output = $this->directory . '/' . $label;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => $openApi,
                'info' => ['title' => 'Plain', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => ['Widget' => ['type' => 'object', 'required' => ['alpha'], 'properties' => $properties]]],
            ],
            outputDirectory: $output,
            namespace: 'App\Plain',
            mode: $mode->value,
        );
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($output, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[substr($file->getPathname(), strlen($output))] = (string)file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach ((array)scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_string($entry)) {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);

            return;
        }
        if (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
