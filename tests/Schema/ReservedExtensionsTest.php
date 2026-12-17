<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Schema;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Schema\ReservedExtensions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** The generator's own `x-` keywords, written in a document, are not read as the generator's. */
final class ReservedExtensionsTest extends TestCase
{
    public function testAReservedKeywordIsTakenOutWhereAKeywordStands(): void
    {
        [$stripped, $found] = ReservedExtensions::stripped([
            'components' => ['schemas' => ['Widget' => [
                'type' => 'object',
                'x-php-instanceof' => 'Gadget',
                'properties' => [
                    'n' => ['type' => 'integer', 'x-openapi-recurse' => 'Gadget', 'x-opg-nullable' => true],
                    'm' => ['items' => ['x-discriminator-map' => [], 'x-parameter-in' => 'query']],
                ],
            ]]],
        ]);

        self::assertSame(
            ['components' => ['schemas' => ['Widget' => [
                'type' => 'object',
                'properties' => ['n' => ['type' => 'integer'], 'm' => ['items' => []]],
            ]]]],
            $stripped,
        );
        self::assertSame(
            [
                'x-php-instanceof' => '#/components/schemas/Widget/x-php-instanceof',
                'x-openapi-recurse' => '#/components/schemas/Widget/properties/n/x-openapi-recurse',
                'x-opg-nullable' => '#/components/schemas/Widget/properties/n/x-opg-nullable',
                'x-discriminator-map' => '#/components/schemas/Widget/properties/m/items/x-discriminator-map',
                'x-parameter-in' => '#/components/schemas/Widget/properties/m/items/x-parameter-in',
            ],
            $found,
        );
    }

    public function testANameDataAndAnotherExtensionStay(): void
    {
        $document = ['components' => ['schemas' => ['Widget' => [
            'type' => 'object',
            'properties' => ['x-php-a' => ['type' => 'string']],
            'required' => ['x-php-a'],
            'example' => ['x-php-a' => 'crimson'],
            'default' => ['x-php-a' => 'azure'],
            'enum' => [['x-php-a' => 'crimson']],
            'x-vendor' => ['x-php-a' => true],
            'x-nullable' => true,
        ]]]];

        self::assertSame([$document, []], ReservedExtensions::stripped($document));
    }

    public function testADocumentsMarkerJudgesNothingAndIsReported(): void
    {
        $directory = sys_get_temp_dir() . '/reserved-extensions-' . bin2hex(random_bytes(4));
        $spec = $directory . '.json';
        file_put_contents($spec, (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'reserved', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => [
                'Widget' => [
                    'type' => 'object',
                    'properties' => ['n' => ['type' => 'integer', 'x-openapi-recurse' => 'Gadget', 'x-php-loosened' => true]],
                ],
                'Gadget' => ['type' => 'object', 'properties' => ['z' => ['type' => 'string']]],
            ]],
        ]));
        try {
            foreach ([GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_YII3] as $mode) {
                $tester = new CommandTester(new GenerateDtoCommand());
                $exit = $tester->execute([
                    '--file' => $spec,
                    '--directory' => $directory . '/' . $mode,
                    '--namespace' => 'Reserved\Dto',
                    '--mode' => $mode,
                ]);

                self::assertSame(0, $exit, $mode);
                $output = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
                self::assertStringContainsString('`x-openapi-recurse` is a keyword the generator reserves', $output, $mode);
                self::assertStringContainsString('`x-php-loosened` is a keyword the generator reserves', $output, $mode);
                $widget = (string)file_get_contents($directory . '/' . $mode . '/Widget.php');
                self::assertStringNotContainsString("'x-openapi-recurse'", $widget, $mode);
                self::assertStringNotContainsString("'x-php-loosened'", $widget, $mode);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($directory) . ' ' . escapeshellarg($spec));
        }
    }
}
