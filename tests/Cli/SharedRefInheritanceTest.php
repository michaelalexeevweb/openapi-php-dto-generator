<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * Runtime mode writes a class `final` unless another class extends it. A class shared through `--ref` is one
 * file for every document, and whether one of them extends it was the business of the run at hand: `Pin`
 * came out open in the run of a document that reached `Peg: allOf [$ref Pin, …]` and `final` in the run of
 * one that did not, so a mask run over both refused the shared file as written differently (5.4.0). Its own
 * document decides now: `Gear`, which a schema beside it extends, is open in every run; `Pin` is `final` in
 * every run, and `Peg` of another document merges it instead of extending it.
 */
final class SharedRefInheritanceTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-shared-inheritance-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/specs/common', 0o775, true);
        mkdir($this->root . '/specs/Orders', 0o775, true);
        mkdir($this->root . '/specs/Billing', 0o775, true);
        $teeth = ['type' => 'object', 'required' => ['teeth'], 'properties' => ['teeth' => ['type' => 'integer', 'minimum' => 3]]];
        $coloured = ['type' => 'object', 'properties' => ['colour' => ['type' => 'string', 'enum' => ['amber', 'teal']]]];
        file_put_contents($this->root . '/specs/common/parts.json', (string)json_encode(self::document([
            'Gear' => $teeth,
            'Sprocket' => ['allOf' => [['$ref' => '#/components/schemas/Gear'], $coloured]],
            'Pin' => $teeth,
        ])));
        // The subclasses live in another shared document than their parents.
        file_put_contents($this->root . '/specs/common/kinds.json', (string)json_encode(self::document([
            'Cog' => ['allOf' => [['$ref' => 'parts.json#/components/schemas/Gear'], $coloured]],
            'Peg' => ['allOf' => [['$ref' => 'parts.json#/components/schemas/Pin'], $coloured]],
        ])));
        file_put_contents($this->root . '/specs/Orders/api.json', (string)json_encode(self::document([
            'Probe' => ['type' => 'object', 'properties' => [
                'cog' => ['$ref' => '../common/kinds.json#/components/schemas/Cog'],
                'peg' => ['$ref' => '../common/kinds.json#/components/schemas/Peg'],
            ]],
            // A class of the document itself over the closed shared parent: merged as well.
            'Latch' => ['allOf' => [['$ref' => '../common/parts.json#/components/schemas/Pin'], $coloured]],
        ])));
        file_put_contents($this->root . '/specs/Billing/api.json', (string)json_encode(self::document([
            'Invoice' => ['type' => 'object', 'properties' => [
                'gear' => ['$ref' => '../common/parts.json#/components/schemas/Gear'],
                'pin' => ['$ref' => '../common/parts.json#/components/schemas/Pin'],
            ]],
        ])));
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    public function testASharedParentIsWrittenAlikeWhateverDocumentNamesIt(): void
    {
        $this->generate(variant: 'Mask', documents: ['*']);
        $this->generate(variant: 'OrdersFirst', documents: ['Orders', 'Billing']);
        $this->generate(variant: 'BillingFirst', documents: ['Billing', 'Orders']);
        $this->generate(variant: 'OrdersAlone', documents: ['Orders']);
        $this->generate(variant: 'BillingAlone', documents: ['Billing']);

        foreach (['Gear.php', 'Pin.php'] as $file) {
            $shared = $this->sharedClass(variant: 'Mask', file: $file);
            foreach (['OrdersFirst', 'BillingFirst', 'OrdersAlone', 'BillingAlone'] as $variant) {
                $this->assertSame($shared, $this->sharedClass(variant: $variant, file: $file), $variant . ' wrote ' . $file . ' otherwise');
            }
        }
        foreach (['Cog.php', 'Peg.php'] as $file) {
            $this->assertSame($this->sharedClass(variant: 'Mask', file: $file), $this->sharedClass(variant: 'OrdersAlone', file: $file));
        }
        $this->assertStringContainsString("\nclass Gear ", $this->sharedClass(variant: 'Mask', file: 'Gear.php'));
        $this->assertStringContainsString("\nfinal class Pin ", $this->sharedClass(variant: 'Mask', file: 'Pin.php'));

        // A subclass of an open parent still is one, a schema over a closed one holds its keys itself, and
        // both judge what the parent declares.
        $this->registerAutoloader('Mask');
        $this->assertTrue(is_subclass_of('InheritMask\Shared\Cog', 'InheritMask\Shared\Gear'));
        $this->assertFalse(is_subclass_of('InheritMask\Shared\Peg', 'InheritMask\Shared\Pin'));
        $this->assertFalse(is_subclass_of('InheritMask\Orders\Latch', 'InheritMask\Shared\Pin'));
        $latch = (new DtoDeserializer())->deserialize($this->request(['teeth' => 3, 'colour' => 'teal']), 'InheritMask\Orders\Latch');
        $this->assertSame('{"teeth":3,"colour":"teal"}', (string)json_encode($latch));
        $deserializer = new DtoDeserializer();
        $body = ['cog' => ['teeth' => 5, 'colour' => 'teal'], 'peg' => ['teeth' => 4, 'colour' => 'amber']];
        $probe = $deserializer->deserialize($this->request($body), 'InheritMask\Orders\Probe');
        $this->assertSame((string)json_encode($body), (string)json_encode($probe));
        $invoice = $deserializer->deserialize($this->request(['gear' => ['teeth' => 4], 'pin' => ['teeth' => 3]]), 'InheritMask\Billing\Invoice');
        $this->assertSame('{"gear":{"teeth":4},"pin":{"teeth":3}}', (string)json_encode($invoice));
        $refusals = 0;
        foreach ([['cog' => ['teeth' => 2]], ['peg' => ['teeth' => 2]], ['peg' => ['teeth' => 5, 'colour' => 'pink']], ['peg' => ['colour' => 'teal']]] as $payload) {
            try {
                $deserializer->deserialize($this->request($payload), 'InheritMask\Orders\Probe');
            } catch (ValidationFailedException) {
                $refusals++;
            }
        }
        $this->assertSame(4, $refusals);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function request(array $payload): Request
    {
        return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string)json_encode($payload));
    }

    /**
     * @param list<string> $documents one run each, in order; `*` is a mask run over both
     */
    private function generate(string $variant, array $documents): void
    {
        $target = $this->root . '/' . $variant;
        foreach ($documents as $document) {
            $placed = $document === '*' ? '{1}' : $document;
            $tester = new CommandTester(new GenerateDtoCommand());
            $tester->execute([
                '--file' => $this->root . '/specs/' . $document . '/api.json',
                '--directory' => $target . '/' . $placed,
                '--namespace' => 'Inherit' . $variant . '\\' . $placed,
                '--mode' => GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
                '--ref' => [$this->root . '/specs/common=' . $target . '/Shared=Inherit' . $variant . '\Shared'],
            ]);
            $this->assertSame(0, $tester->getStatusCode(), $variant . ' ' . $document . ': ' . $tester->getDisplay());
        }
    }

    /** A shared class, the variant's own name taken out of its namespace. */
    private function sharedClass(string $variant, string $file): string
    {
        $path = $this->root . '/' . $variant . '/Shared/' . $file;
        $this->assertFileExists($path);

        return str_replace('Inherit' . $variant . '\\', 'Inherit\\', (string)file_get_contents($path));
    }

    private function registerAutoloader(string $variant): void
    {
        $namespace = 'Inherit' . $variant . '\\';
        $directory = $this->root . '/' . $variant;
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace)) {
                $file = $directory . '/' . str_replace('\\', '/', substr($class, strlen($namespace))) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $schemas
     * @return array<string, mixed>
     */
    private static function document(array $schemas): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Shared inheritance', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
    }
}
