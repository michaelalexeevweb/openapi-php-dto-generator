<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A valid container `default` — `type: array, default: ["alpha", "beta"]`, a map of scalars — is the
 * value the property holds while the key is absent. Every mode wrote `= []`: the default was silently
 * lost. A container the property holds in another form (objects) keeps the empty default, since no
 * constant expression builds those.
 */
final class ContainerDefaultTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-container-default-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    #[DataProvider('modes')]
    public function testAContainerDefaultIsWrittenAsTheDocumentListsIt(GenerationMode $mode): void
    {
        $directory = $this->root . '/' . $mode->tag();
        (new GenerateDtoCommand())->generateFromArray(
            openApi: $this->document(),
            outputDirectory: $directory,
            namespace: 'ContainerDefault' . $mode->tag(),
            mode: $mode->value,
        );
        $source = (string)file_get_contents($directory . '/Widget.php');

        $this->assertStringContainsString("['alpha', 'beta']", $source);
        $this->assertStringContainsString("['k' => 2]", $source);
        $this->assertStringContainsString('[1.0, 2.5]', $source);
        // The wire schema (`getOpenApiSchema()`) restates the document, defaults and all: the constraints only.
        $this->assertStringNotContainsString("['side'", (string)preg_replace('/public static function getOpenApiSchema\(\).*?\n    }\n/s', '', $source));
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

    public function testTheRuntimeClassHoldsTheDefaultWhenTheKeyIsAbsent(): void
    {
        $namespace = 'ContainerDefault' . bin2hex(random_bytes(6));
        $directory = $this->root . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(openApi: $this->document(), outputDirectory: $directory, namespace: $namespace);
        foreach ((array)scandir($directory) as $file) {
            if (is_string($file) && str_ends_with($file, '.php')) {
                require_once $directory . '/' . $file;
            }
        }

        $widget = (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}'),
            dtoClass: $namespace . '\Widget',
        );

        $this->assertSame(['alpha', 'beta'], $widget->getTags());
        $this->assertSame(['k' => 2], $widget->getCounts());
        $this->assertSame([1.0, 2.5], $widget->getRatios());
        $this->assertSame([], $widget->getSquares());
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Defaults', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                'Square' => ['type' => 'object', 'properties' => ['side' => ['type' => 'number']]],
                'Widget' => ['type' => 'object', 'properties' => [
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => ['alpha', 'beta']],
                    'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'default' => ['k' => 2]],
                    'ratios' => ['type' => 'array', 'items' => ['type' => 'number'], 'default' => [1, 2.5]],
                    'squares' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Square'], 'default' => [['side' => 1]]],
                ]],
            ]],
        ];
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
