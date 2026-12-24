<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationPlan;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadVerdict;
use OpenapiPhpDtoGenerator\Tests\Parity\RunsPayloadsThroughModes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Where a framework-mode class holds a subschema as a fold and where another class points at it
 * (`x-openapi-fold-of`, 5.4.0) follows the type graph alone: a class points only at a class it depends on
 * already, and holds what its own schema makes it hold, whatever run writes it.
 *
 * Chosen across the whole run, a fold was held by whichever of two unrelated classes sorted first: a second
 * document's run wrote that class again without it, and the first document's DTOs pointed at a fold no class
 * held — symfony and yii3 threw on every body, the Laravel modes wrote the same dangling marker. `--exclude`
 * refused to drop a class nothing needed, and `--only` wrote it beside the one asked for.
 */
final class SharedSchemaFoldPlacementTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** How deep the inline chain of the shared document nests: deep enough for its classes to point down it. */
    private const int CHAIN = 12;

    private string $root = '';

    /** What the namespaces of a test start with: the mode in it, as one process loads the classes of every mode. */
    private string $prefix = 'Fold';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-fold-placement-' . bin2hex(random_bytes(6));
        $this->outputDirectory = $this->root;
        mkdir($this->root . '/specs/Shared', 0o775, true);
        mkdir($this->root . '/specs/Parcels', 0o775, true);
        file_put_contents($this->root . '/specs/Shared/api.json', (string)json_encode(self::document(self::sharedSchemas())));
        // The other document names one of the unrelated classes and the head of the chain.
        $shared = static fn(string $name): array => ['$ref' => '../Shared/api.json#/components/schemas/' . $name];
        file_put_contents($this->root . '/specs/Parcels/api.json', (string)json_encode(self::document([
            'Parcel' => ['type' => 'object', 'properties' => ['kite' => $shared('Kite'), 'lantern' => $shared('Lantern'), 'spool' => $shared('Spool')]],
        ], bodies: ['Parcel'])));
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    #[DataProvider('modes')]
    public function testEveryRunWritesTheSharedDocumentAlikeAndNothingDangles(string $mode): void
    {
        $this->prefix = 'Fold' . GenerationMode::from($mode)->tag();
        $variants = [
            'Mask' => ['*'],
            'SharedFirst' => ['Shared', 'Parcels'],
            'ParcelsFirst' => ['Parcels', 'Shared'],
            'SharedAlone' => ['Shared'],
            'ParcelsAlone' => ['Parcels'],
        ];
        foreach ($variants as $variant => $documents) {
            $this->generateDocuments(variant: $variant, mode: $mode, documents: $documents);
            self::assertSame([], self::danglingMarkers($this->root . '/' . $variant), $variant);
        }

        $shared = $this->sharedTree('Mask');
        foreach (array_keys($variants) as $variant) {
            // A run of the other document alone writes only the shared classes it names, each as the mask run does.
            $tree = $this->sharedTree($variant);
            self::assertArrayHasKey('SpoolPP.php', $tree, $variant);
            self::assertSame(array_intersect_key($shared, $tree), $tree, $variant . ' wrote the shared classes otherwise');
        }
        // Two unrelated classes holding the same subschema each keep it; the chain points down itself.
        self::assertStringNotContainsString('Lantern', $shared['Kite.php']);
        self::assertStringNotContainsString('Kite', $shared['Lantern.php']);
        self::assertMatchesRegularExpression("/'x-openapi-fold-of' => 'Fold\\\\\\\\Shared\\\\\\\\SpoolP+'/", $shared['Spool.php'], 'the chain points at no class below it');
        self::assertDoesNotMatchRegularExpression("/'x-openapi-fold-of' => 'Fold\\\\\\\\Shared\\\\\\\\Spool'/", $shared['SpoolPP.php'], 'a class points at one above it');

        // A body holding the shared classes judges alike whichever run wrote them last. A class of a `--ref`'d
        // document is no request body of its own: the other document's body holds them.
        $generationMode = GenerationMode::from($mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        foreach (['ParcelsAlone', 'SharedFirst', 'ParcelsFirst', 'Mask'] as $variant) {
            $this->registerGeneratedAutoloader(namespace: $this->prefix . $variant, target: $this->root . '/' . $variant);
            foreach (self::payloads() as $case => [$json, $expected]) {
                $outcome = $this->payloadOutcome($generationMode, $this->prefix . $variant . '\Parcels\Parcel', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                self::assertSame($expected, $outcome->verdict, $variant . ', ' . $case . ': ' . $outcome->detail);
            }
        }
    }

    #[DataProvider('modes')]
    public function testMasksSeeNoNeedTheSchemaDoesNot(string $mode): void
    {
        $this->prefix = 'Fold' . GenerationMode::from($mode)->tag();
        $this->generateDocument(variant: 'All', mode: $mode, options: []);
        $this->generateDocument(variant: 'Excluded', mode: $mode, options: ['--exclude' => ['Lantern']]);
        $this->generateDocument(variant: 'Only', mode: $mode, options: ['--only' => ['Kite']]);

        self::assertSame(['Kite.php', 'Ribbon.php'], array_values(array_intersect(self::classFiles($this->root . '/Excluded'), ['Kite.php', 'Lantern.php', 'Ribbon.php'])));
        self::assertSame(['Kite.php'], self::classFiles($this->root . '/Only'));
        $kite = str_replace($this->prefix . 'All', 'Fold', (string)file_get_contents($this->root . '/All/Kite.php'));
        self::assertSame($kite, str_replace($this->prefix . 'Excluded', 'Fold', (string)file_get_contents($this->root . '/Excluded/Kite.php')));
        self::assertSame($kite, str_replace($this->prefix . 'Only', 'Fold', (string)file_get_contents($this->root . '/Only/Kite.php')));
    }

    /** A schema added beside a class leaves the class's file as it was: no fold moves to the newcomer. */
    #[DataProvider('modes')]
    public function testAnUnrelatedSchemaLeavesAClassAsItWas(string $mode): void
    {
        $this->prefix = 'Fold' . GenerationMode::from($mode)->tag();
        $this->generateDocument(variant: 'Before', mode: $mode, options: []);
        file_put_contents($this->root . '/specs/Shared/api.json', (string)json_encode(self::document([
            // Sorted first, and holding the same subschema at the same depth.
            'Albatross' => ['type' => 'object', 'properties' => ['swatches' => self::swatches()]],
            ...self::sharedSchemas(),
        ])));
        $this->generateDocument(variant: 'After', mode: $mode, options: []);

        foreach (self::classFiles($this->root . '/Before') as $file) {
            self::assertSame(
                str_replace($this->prefix . 'Before', 'Fold', (string)file_get_contents($this->root . '/Before/' . $file)),
                str_replace($this->prefix . 'After', 'Fold', (string)file_get_contents($this->root . '/After/' . $file)),
                $file,
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([GenerationMode::Symfony, GenerationMode::Laravel, GenerationMode::LaravelData, GenerationMode::Yii3] as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /** Two spellings of one path, a relative `--ref` directory beside the run's absolute one, are one file. */
    public function testOneFileGeneratedTwiceWithDifferentBytesIsRefused(): void
    {
        $plan = GenerationPlan::ofFiles(
            files: [$this->root . '/out/Kite.php' => "<?php\n// one\n", $this->root . '/out/../out/Kite.php' => "<?php\n// another\n"],
            ownedDirectories: [],
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('generated twice, with different contents');
        $plan->withPaths(static fn(string $path): string => str_replace('/out/../out/', '/out/', $path));
    }

    public function testOneFileGeneratedTwiceAlikeIsOneFile(): void
    {
        $plan = GenerationPlan::ofFiles(
            files: [$this->root . '/out/Kite.php' => "<?php\n", $this->root . '/out/../out/Kite.php' => "<?php\n"],
            ownedDirectories: [],
        );
        self::assertSame([$this->root . '/out/Kite.php'], array_keys($plan->withPaths(static fn(string $path): string => str_replace('/out/../out/', '/out/', $path))->files));
    }

    /**
     * Three unrelated classes holding one large subschema, and a chain of inline objects with a `oneOf` at every
     * other level.
     *
     * @return array<string, mixed>
     */
    private static function sharedSchemas(): array
    {
        $node = ['type' => 'object', 'properties' => ['p' => ['type' => 'string', 'maxLength' => 3]]];
        for ($level = 0; $level < self::CHAIN; $level++) {
            $node = ['type' => 'object', 'properties' => ['p' => ['type' => 'object', 'properties' => ['p' => ['oneOf' => [$node, ['type' => 'integer']]]]]]];
        }

        return [
            'Kite' => ['type' => 'object', 'properties' => ['swatches' => self::swatches(), 'tail' => ['type' => 'integer']]],
            'Lantern' => ['type' => 'object', 'properties' => ['swatches' => self::swatches(), 'glow' => ['type' => 'string']]],
            'Ribbon' => ['type' => 'object', 'properties' => ['bows' => self::swatches()]],
            'Spool' => ['type' => 'object', 'properties' => ['p' => $node]],
        ];
    }

    /**
     * A list of shades, small numbers or colour cards: large enough to be held as a fold.
     *
     * @return array<string, mixed>
     */
    private static function swatches(): array
    {
        $shades = [];
        for ($index = 0; $index < 150; $index++) {
            $shades[] = 'shade-' . $index;
        }

        return ['type' => 'array', 'items' => ['oneOf' => [
            ['type' => 'string', 'enum' => $shades],
            ['type' => 'integer', 'minimum' => 3, 'maximum' => 9],
            ['type' => 'object', 'properties' => ['card' => ['type' => 'string', 'minLength' => 2]], 'additionalProperties' => ['type' => 'integer']],
        ]]];
    }

    /**
     * @return array<string, array{string, PayloadVerdict}>
     */
    private static function payloads(): array
    {
        $chain = static function (int $depth, string $leaf) use (&$chain): string {
            return $depth === 0 ? '{"p":' . $leaf . '}' : '{"p":{"p":' . $chain($depth - 1, $leaf) . '}}';
        };

        return [
            'swatches' => ['{"kite":{"swatches":["shade-3",5,{"card":"ab","z":1}]}}', PayloadVerdict::Accepted],
            'an unknown shade' => ['{"kite":{"swatches":["shade-x"]}}', PayloadVerdict::Refused],
            'a short card' => ['{"lantern":{"swatches":[{"card":"a"}]}}', PayloadVerdict::Refused],
            'a number out of range' => ['{"lantern":{"swatches":[2]}}', PayloadVerdict::Refused],
            'the whole chain' => ['{"spool":{"p":' . $chain(self::CHAIN, '"abc"') . '}}', PayloadVerdict::Accepted],
            'the chain ends too long' => ['{"spool":{"p":' . $chain(self::CHAIN, '"abcd"') . '}}', PayloadVerdict::Refused],
            'a number at the first union' => ['{"spool":{"p":{"p":{"p":7}}}}', PayloadVerdict::Accepted],
            'a string at the first union' => ['{"spool":{"p":{"p":{"p":"x"}}}}', PayloadVerdict::Refused],
        ];
    }

    /**
     * @param list<string> $documents one run each, in order; `*` is a mask run over both
     */
    private function generateDocuments(string $variant, string $mode, array $documents): void
    {
        $target = $this->root . '/' . $variant;
        foreach ($documents as $document) {
            $placed = $document === '*' ? '{1}' : $document;
            $this->execute(variant: $variant . ' ' . $document, options: [
                '--file' => $this->root . '/specs/' . ($document === '*' ? '*' : $document) . '/api.json',
                '--directory' => $target . '/' . $placed,
                '--namespace' => $this->prefix . $variant . '\\' . $placed,
                '--mode' => $mode,
                '--ref' => [$this->root . '/specs/Shared/api.json=' . $target . '/Shared=' . $this->prefix . $variant . '\Shared'],
                '--traits-directory' => $target . '/Traits',
                '--traits-namespace' => $this->prefix . $variant . '\Traits',
            ]);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function generateDocument(string $variant, string $mode, array $options): void
    {
        $this->execute(variant: $variant, options: [
            '--file' => $this->root . '/specs/Shared/api.json',
            '--directory' => $this->root . '/' . $variant,
            '--namespace' => $this->prefix . $variant,
            '--mode' => $mode,
            '--traits-directory' => $this->root . '/' . $variant . '/Traits',
            '--traits-namespace' => $this->prefix . $variant . '\Traits',
            ...$options,
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function execute(string $variant, array $options): void
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        self::assertSame(0, $tester->getStatusCode(), $variant . ': ' . $tester->getDisplay());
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
            $tree[basename($file)] = str_replace($this->prefix . $variant, 'Fold', (string)file_get_contents($file));
        }
        ksort($tree);

        return $tree;
    }

    /**
     * The class files of a directory, traits aside, sorted.
     *
     * @return list<string>
     */
    private static function classFiles(string $directory): array
    {
        $files = array_map(basename(...), glob($directory . '/*.php') ?: []);
        sort($files);

        return array_values($files);
    }

    /**
     * Every `x-openapi-fold-of` marker under `$directory` that names no class file holding the fold it names, as
     * `<class> -> <holder> [<key>]`.
     *
     * @return list<string>
     */
    private static function danglingMarkers(string $directory): array
    {
        $sources = [];
        foreach (glob($directory . '/*/*.php') ?: [] as $file) {
            $code = (string)file_get_contents($file);
            if (preg_match('/^namespace ([^;]+);/m', $code, $namespace) === 1) {
                $sources[$namespace[1] . '\\' . basename($file, '.php')] = $code;
            }
        }
        $literal = "'((?:[^'\\\\]|\\\\.)*)'";
        $dangling = [];
        foreach ($sources as $className => $code) {
            preg_match_all('/\'x-openapi-recurse\' => ' . $literal . ',\s*\'x-openapi-fold-of\' => ' . $literal . '/', $code, $markers, PREG_SET_ORDER);
            foreach ($markers as [, $key, $holder]) {
                $holder = stripslashes($holder);
                $holderCode = $sources[$holder] ?? '';
                $folds = strstr($holderCode, 'OPENAPI_RECURSIVE_SCHEMAS = [');
                if ($folds === false || preg_match('/^        ' . preg_quote("'" . $key . "'", '/') . ' => /m', $folds) !== 1) {
                    $dangling[] = sprintf('%s -> %s [%s]', $className, $holder, stripslashes($key));
                }
            }
        }

        return $dangling;
    }

    /**
     * @param array<string, mixed> $schemas
     * @param list<string> $bodies the schemas an operation takes as its JSON body
     * @return array<string, mixed>
     */
    private static function document(array $schemas, array $bodies = []): array
    {
        $paths = [];
        foreach ($bodies as $name) {
            $paths['/api/test/' . strtolower($name)] = ['post' => [
                'operationId' => 'post' . $name,
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $name]]]],
                'responses' => ['204' => ['description' => 'Taken']],
            ]];
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Fold placement', 'version' => '1.0.0'],
            'paths' => $paths,
            'components' => ['schemas' => $schemas],
        ];
    }
}
