<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * symfony and yii3 write the wire schema and `validateOpenApiBody()` only with `--wire-validation` (5.3):
 * without the recipe that calls it, it was code nothing ran — thousands of lines in a large document.
 */
final class WireValidationOptionTest extends TestCase
{
    private const array DOCUMENT = [
        'openapi' => '3.1.0',
        'info' => ['title' => 'T', 'version' => '1.0.0'],
        'paths' => ['/api/test/widgets' => ['post' => [
            'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]],
            'responses' => ['204' => ['description' => 'none']],
        ]]],
        'components' => ['schemas' => ['Widget' => [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'pc' => ['type' => 'object', 'properties' => ['comment' => ['type' => 'string']]],
                'pc.comment' => ['type' => 'string'],
                'q"x' => ['type' => 'integer'],
                'outer' => ['type' => 'object', 'properties' => [
                    'a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]],
                    'a.b' => ['type' => 'string'],
                ]],
            ],
        ]]],
    ];

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/wire-option-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    #[DataProvider('modes')]
    public function testWithoutTheOptionThereIsNoWireValidation(string $mode): void
    {
        $this->generate(generator: new GenerateDtoCommand(), mode: $mode, namespace: 'WireOff' . ucfirst($mode));

        $listed = scandir($this->root . '/out') ?: [];
        $this->assertNotContains('OpenApiWireValidation.php', $listed);
        $widget = (string)file_get_contents($this->root . '/out/Widget.php');
        $this->assertStringNotContainsString('OPENAPI_WIRE_SCHEMA', $widget);
        $this->assertStringNotContainsString('OpenApiWireValidation', $widget);
    }

    /**
     * With it, a body is judged as sent, and a refusal names the field that was wrong: a name holding a dot is
     * quoted in the sentence and read as one key in the path.
     */
    #[DataProvider('modes')]
    public function testWithTheOptionTheBodyIsJudgedAsSent(string $mode): void
    {
        $namespace = 'WireOn' . ucfirst($mode) . bin2hex(random_bytes(3));
        $this->generate(generator: (new GenerateDtoCommand())->withWireValidation(), mode: $mode, namespace: $namespace);
        foreach (glob($this->root . '/out/OpenApi*.php') ?: [] as $trait) {
            require_once $trait;
        }
        require_once $this->root . '/out/WidgetPc.php';
        require_once $this->root . '/out/WidgetOuter.php';
        require_once $this->root . '/out/WidgetOuterA.php';
        require_once $this->root . '/out/Widget.php';
        $widget = $namespace . '\Widget';

        $this->assertSame(
            [
                ['path' => ['pc', 'comment'], 'message' => 'field "pc".comment must be of type string.', 'code' => 'type'],
                ['path' => ['pc.comment'], 'message' => 'field "pc.comment" must be of type string.', 'code' => 'type'],
            ],
            [$widget, 'validateOpenApiBody']('{"pc":{"comment":1},"pc.comment":2}'),
        );
        $this->assertSame(
            [['path' => ['outer', 'a.b'], 'message' => 'field "outer"."a.b" must be of type string.', 'code' => 'type']],
            [$widget, 'validateOpenApiBody']('{"outer":{"a.b":1}}'),
        );
        $this->assertSame(
            [['path' => ['outer', 'a', 'b'], 'message' => 'field "outer".a.b must be of type string.', 'code' => 'type']],
            [$widget, 'validateOpenApiBody']('{"outer":{"a":{"b":1}}}'),
        );
        // A quote in a name is escaped at the top as below it (5.3.1), and read back whole.
        $this->assertSame(
            [['path' => ['q"x'], 'message' => 'field "q\"x" must be of type integer.', 'code' => 'type']],
            [$widget, 'validateOpenApiBody']('{"q\"x":"x"}'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        yield 'symfony' => ['symfony'];
        yield 'yii3' => ['yii3'];
    }

    public function testTheOptionIsIgnoredWithAWarningWhereTheBodyIsJudgedAnyway(): void
    {
        file_put_contents($this->root . '/spec.json', (string)json_encode(self::DOCUMENT));
        $command = new CommandTester(new GenerateDtoCommand());

        $exitCode = $command->execute([
            '--file' => $this->root . '/spec.json',
            '--directory' => $this->root . '/out',
            '--namespace' => 'WireLaravel',
            '--mode' => 'laravel',
            '--wire-validation' => true,
        ]);

        $this->assertSame(0, $exitCode, $command->getDisplay());
        $this->assertStringContainsString('Option --wire-validation is ignored with --mode=laravel', preg_replace('/\s+/', ' ', $command->getDisplay()) ?? '');
    }

    private function generate(GenerateDtoCommand $generator, string $mode, string $namespace): void
    {
        ob_start();
        try {
            $generator->generateFromArray(self::DOCUMENT, $this->root . '/out', $namespace, $mode);
        } finally {
            ob_end_clean();
        }
    }
}
