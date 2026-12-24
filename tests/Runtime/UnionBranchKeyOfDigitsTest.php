<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A key only a class-level `anyOf` branch names becomes a property of the class, so hydration keeps it
 * for the union to judge. A name that reads as an integer (`'7'`) is an int key of the branch's
 * `properties`, and an `is_string()` filter dropped it in every mode: written back, `{"7":"abcd"}` lost
 * its key.
 */
final class UnionBranchKeyOfDigitsTest extends TestCase
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => ['s' => ['type' => 'string']],
        'anyOf' => [
            ['properties' => ['7' => ['type' => 'string', 'minLength' => 3]]],
            ['required' => ['z']],
        ],
    ];

    private string $directory = '';

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            SoakHarness::deleteRecursively($this->directory);
        }
    }

    #[DataProvider('modes')]
    public function testTheClassDeclaresTheKeyOfDigits(string $mode): void
    {
        $source = (string)file_get_contents($this->generate(mode: $mode, namespace: 'UnionDigits' . bin2hex(random_bytes(4))) . '/Probe.php');

        $this->assertStringContainsString('$value7', $source);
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

    public function testRuntimeWritesTheKeyBack(): void
    {
        $namespace = 'UnionDigitsRuntime' . bin2hex(random_bytes(4));
        foreach (glob($this->generate(mode: GenerationMode::Runtime->value, namespace: $namespace) . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        $json = '{"s":"x","7":"abcd"}';

        $dto = (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json),
            dtoClass: $namespace . '\Probe',
        );

        $this->assertSame($json, (new DtoNormalizer())->toJson($dto));
    }

    private function generate(string $mode, string $namespace): string
    {
        $this->directory = sys_get_temp_dir() . '/' . $namespace;
        mkdir($this->directory);
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => [],
                    'components' => ['schemas' => ['Probe' => self::SCHEMA]],
                ],
                outputDirectory: $this->directory,
                namespace: $namespace,
                mode: $mode,
            );
        } finally {
            ob_end_clean();
        }

        return $this->directory;
    }
}
