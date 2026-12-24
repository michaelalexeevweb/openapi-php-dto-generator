<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\TestCase;

/**
 * A component named like a number (`"123"`) is an integer key once PHP decodes the document. Beside a `$ref`
 * into a component's subschema — which hoists that subschema into a component of its own — every component
 * name was handed to the class namer as it came, and the run ended in an uncaught `TypeError`.
 */
final class NumericComponentNameTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-numeric-component-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0o755, true);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    public function testANumericComponentNameBesideAHoistedSubschemaGenerates(): void
    {
        $document = [
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                '123' => ['type' => 'string'],
                'Widget' => ['type' => 'object', 'properties' => [
                    'a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'integer']]],
                    'c' => ['$ref' => '#/components/schemas/Widget/properties/a'],
                ]],
            ]],
        ];
        foreach (GenerationMode::cases() as $mode) {
            $out = $this->root . '/' . $mode->tag();
            mkdir($out, 0o755, true);
            $generated = (new GenerateDtoCommand())->generateFromArray(openApi: $document, outputDirectory: $out, namespace: 'Numeric\\' . $mode->tag(), mode: $mode->value);

            $this->assertGreaterThan(0, $generated, $mode->value);
            $listed = scandir($out);
            $this->assertIsArray($listed);
            $this->assertContains('Widget.php', $listed, $mode->value);
        }
    }
}
