<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

/**
 * A class shared through `--ref` is one file for every document that names it, so its bytes depend on its own
 * schema alone (5.4.0). yii3 wrote the fold a `$ref` union branch points at (`x-openapi-fold-of`) into the
 * shared class only when the document at hand named it as a branch: a mask run over a document that does and
 * one that does not refused the shared file as written differently, and two separate runs left it as the last
 * one wrote it — without the fold, every validation of the first document's DTO threw.
 */
final class SharedRefFoldTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-shared-fold-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/specs/Orders', 0o775, true);
        mkdir($this->root . '/specs/Billing', 0o775, true);
        $common = static fn(string $name): array => ['$ref' => '../common.json#/components/schemas/' . $name];
        // Each large enough for its file to hold its fold, and a small one written out at the branch.
        $traits = [
            'colour' => ['type' => 'string', 'enum' => ['amber', 'slate', 'teal']],
            'weight' => ['type' => 'number', 'minimum' => 0.5, 'maximum' => 90],
            'nickname' => ['type' => 'string', 'maxLength' => 12, 'pattern' => '^[a-z]+$'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1], 'maxItems' => 4],
        ];
        file_put_contents($this->root . '/specs/common.json', (string)json_encode(self::document([
            'Cat' => ['type' => 'object', 'required' => ['meow'], 'properties' => ['meow' => ['type' => 'string', 'minLength' => 2], ...$traits]],
            'Dog' => ['type' => 'object', 'required' => ['bark'], 'properties' => ['bark' => ['type' => 'integer', 'minimum' => 3], ...$traits]],
            'Hen' => ['type' => 'object', 'required' => ['cluck'], 'properties' => ['cluck' => ['type' => 'boolean']]],
            // A holder whose fold points at the fold a class it names holds, in the same document.
            'Kennel' => ['type' => 'object', 'required' => ['dog'], 'properties' => ['dog' => ['$ref' => '#/components/schemas/Dog'], ...$traits]],
        ])));
        // One document names the shared classes as union branches, the other as plain properties.
        file_put_contents($this->root . '/specs/Orders/api.json', (string)json_encode(self::document([
            'Probe' => ['type' => 'object', 'properties' => [
                'pet' => ['oneOf' => [$common('Cat'), $common('Dog')]],
                'any' => ['anyOf' => [$common('Cat'), $common('Dog')]],
                'bird' => ['oneOf' => [$common('Hen'), ['type' => 'string']]],
                'home' => ['oneOf' => [['$ref' => '#/components/schemas/Yard'], $common('Kennel')]],
            ]],
            // A holder whose fold points at the fold a class of the shared document holds, in its namespace.
            'Yard' => ['type' => 'object', 'required' => ['cat'], 'properties' => ['cat' => $common('Cat'), ...$traits]],
        ])));
        file_put_contents($this->root . '/specs/Billing/api.json', (string)json_encode(self::document([
            'Invoice' => ['type' => 'object', 'properties' => ['cat' => $common('Cat'), 'dog' => $common('Dog'), 'hen' => $common('Hen'), 'kennel' => $common('Kennel')]],
        ])));
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    #[DataProvider('modes')]
    public function testASharedClassIsWrittenAlikeWhateverDocumentNamesIt(string $mode): void
    {
        $this->generate(variant: 'Mask', mode: $mode, documents: ['*']);
        $this->generate(variant: 'OrdersFirst', mode: $mode, documents: ['Orders', 'Billing']);
        $this->generate(variant: 'BillingFirst', mode: $mode, documents: ['Billing', 'Orders']);
        $this->generate(variant: 'OrdersAlone', mode: $mode, documents: ['Orders']);
        $this->generate(variant: 'BillingAlone', mode: $mode, documents: ['Billing']);

        $shared = $this->sharedTree('Mask');
        $this->assertNotSame([], $shared);
        foreach (['OrdersFirst', 'BillingFirst', 'OrdersAlone', 'BillingAlone'] as $variant) {
            $this->assertSame($shared, $this->sharedTree($variant), $variant . ' wrote the shared classes otherwise');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([
            GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
            GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY,
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL,
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA,
            GenerateDtoCommand::ATTRIBUTE_MODE_YII3,
        ] as $mode) {
            yield $mode => [$mode];
        }
    }

    /** Every way of generating the two documents judges a body as the document generated alone does. */
    public function testYii3JudgesAlikeWhateverWroteTheSharedClassLast(): void
    {
        $variants = [
            'Mask' => ['*'],
            'OrdersFirst' => ['Orders', 'Billing'],
            'BillingFirst' => ['Billing', 'Orders'],
            'OrdersAlone' => ['Orders'],
        ];
        $verdicts = [];
        foreach ($variants as $variant => $documents) {
            $this->generate(variant: $variant, mode: GenerateDtoCommand::ATTRIBUTE_MODE_YII3, documents: $documents);
            $this->registerAutoloader($variant);
            foreach (self::payloads() as $case => $payload) {
                $verdicts[$variant][$case] = self::verdict(class: 'Fold' . $variant . '\Orders\Probe', payload: $payload);
            }
        }

        $probe = (string)file_get_contents($this->root . '/OrdersAlone/Orders/Probe.php');
        $this->assertStringContainsString("'x-openapi-fold-of' => 'FoldOrdersAlone\\\\Shared\\\\Cat'", $probe, 'no branch points at a fold');
        $this->assertStringNotContainsString("'x-openapi-recurse' => 'Hen'", $probe, 'a small class was pointed at, not written out');
        $yard = (string)file_get_contents($this->root . '/OrdersAlone/Orders/Yard.php');
        $this->assertStringContainsString("'x-openapi-fold-of' => 'FoldOrdersAlone\\\\Shared\\\\Cat'", $yard, 'the fold repeats the shared class');
        $kennel = (string)file_get_contents($this->root . '/OrdersAlone/Shared/Kennel.php');
        $this->assertStringContainsString("'x-openapi-fold-of' => 'FoldOrdersAlone\\\\Shared\\\\Dog'", $kennel, 'the fold repeats the class it names');
        foreach (['Mask', 'OrdersFirst', 'BillingFirst'] as $variant) {
            $this->assertSame($verdicts['OrdersAlone'], $verdicts[$variant], $variant);
        }
        $this->assertSame('valid', $verdicts['OrdersAlone']['a cat']);
        $this->assertSame('valid', $verdicts['OrdersAlone']['any dog']);
        $this->assertNotSame('valid', $verdicts['OrdersAlone']['a short meow']);
        $this->assertNotSame('valid', $verdicts['OrdersAlone']['any low bark']);
        $this->assertNotSame('valid', $verdicts['OrdersAlone']['both']);
        $this->assertNotSame('valid', $verdicts['OrdersAlone']['a heavy cat']);
        $this->assertSame('valid', $verdicts['OrdersAlone']['a teal dog']);
        $this->assertNotSame('valid', $verdicts['OrdersAlone']['any odd colour']);
        $this->assertSame('valid', $verdicts['OrdersAlone']['a hen']);
        $this->assertSame('valid', $verdicts['OrdersAlone']['a yard']);
        $this->assertSame('valid', $verdicts['OrdersAlone']['a kennel']);
        $this->assertStringContainsString('home.cat.meow', $verdicts['OrdersAlone']['a yard of a short meow']);
        $this->assertStringContainsString('home.dog.bark', $verdicts['OrdersAlone']['a kennel of a low bark']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function payloads(): array
    {
        return [
            'a cat' => ['pet' => ['meow' => 'ab']],
            'a dog' => ['pet' => ['bark' => 5]],
            'a short meow' => ['pet' => ['meow' => 'a']],
            'a low bark' => ['pet' => ['bark' => 1]],
            'neither' => ['pet' => ['other' => 1]],
            'both' => ['pet' => ['meow' => 'ab', 'bark' => 5]],
            'any dog' => ['any' => ['bark' => 4]],
            'any low bark' => ['any' => ['bark' => 2]],
            'any short meow' => ['any' => ['meow' => 'x']],
            'a heavy cat' => ['pet' => ['meow' => 'ab', 'weight' => 91]],
            'a teal dog' => ['pet' => ['bark' => 5, 'colour' => 'teal', 'tags' => ['a']]],
            'any odd colour' => ['any' => ['bark' => 5, 'colour' => 'pink']],
            'a hen' => ['bird' => ['cluck' => true]],
            'a mute hen' => ['bird' => ['cluck' => 'no']],
            'a yard' => ['home' => ['cat' => ['meow' => 'ab']]],
            'a kennel' => ['home' => ['dog' => ['bark' => 5]]],
            'a yard of a short meow' => ['home' => ['cat' => ['meow' => 'a']]],
            'a kennel of a low bark' => ['home' => ['dog' => ['bark' => 1]]],
        ];
    }

    /**
     * @param list<string> $documents one run each, in order; `*` is a mask run over both
     */
    private function generate(string $variant, string $mode, array $documents): void
    {
        $target = $this->root . '/' . $variant;
        foreach ($documents as $document) {
            $placed = $document === '*' ? '{1}' : $document;
            $options = [
                '--file' => $this->root . '/specs/' . $document . '/api.json',
                '--directory' => $target . '/' . $placed,
                '--namespace' => 'Fold' . $variant . '\\' . $placed,
                '--mode' => $mode,
                '--ref' => [$this->root . '/specs/common.json=' . $target . '/Shared=Fold' . $variant . '\Shared'],
            ];
            if ($mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
                $options['--traits-directory'] = $target . '/Traits';
                $options['--traits-namespace'] = 'Fold' . $variant . '\Traits';
            }
            $tester = new CommandTester(new GenerateDtoCommand());
            $tester->execute($options);
            $this->assertSame(0, $tester->getStatusCode(), $variant . ' ' . $document . ': ' . $tester->getDisplay());
        }
    }

    /**
     * The shared classes, the variant's own name taken out of their namespaces.
     *
     * @return array<string, string>
     */
    private function sharedTree(string $variant): array
    {
        $tree = [];
        foreach (glob($this->root . '/' . $variant . '/Shared/*.php') ?: [] as $file) {
            $tree[basename($file)] = str_replace('Fold' . $variant . '\\', 'Fold\\', (string)file_get_contents($file));
        }
        ksort($tree);

        return $tree;
    }

    private function registerAutoloader(string $variant): void
    {
        $namespace = 'Fold' . $variant . '\\';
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
     * @param array<string, mixed> $payload
     */
    private static function verdict(string $class, array $payload): string
    {
        try {
            $result = (new Yii3Container())->hydrateValidatedInput(class: $class, payload: $payload)->getValidationResult();
        } catch (Throwable $crash) {
            return 'crash ' . $crash::class . ': ' . $crash->getMessage();
        }
        if ($result === null) {
            return 'no verdict';
        }

        return $result->isValid() ? 'valid' : (string)preg_replace('/Fold\w+\\\/', 'Fold\\', (string)json_encode($result->getErrorMessagesIndexedByPath()));
    }

    /**
     * @param array<string, mixed> $schemas
     * @return array<string, mixed>
     */
    private static function document(array $schemas): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Shared fold', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
    }
}
