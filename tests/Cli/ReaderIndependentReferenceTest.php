<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * A relative file `$ref` means the file beside the document it is WRITTEN in, and is resolved there while
 * the documents load (5.4.0): a referenced document's references are rooted then, so no later reader — an
 * `allOf` merged into a class of the root, a union branch, a check spelled out where it is used — resolves
 * them against the document IT is in. Before that, one of eight copy sites resolved a reference against the
 * reader, and the bytes of a shared class depended on who referenced it.
 *
 * The probe: every multi-document fixture is generated twice, once as it is and once with a decoy planted
 * at every place a reference would reach if read beside ANOTHER document of the fixture — a document of the
 * same component names, each a different schema. A resolution made against the wrong document reads a decoy
 * and changes the output; so the two outputs must be byte-identical, in every mode.
 */
final class ReaderIndependentReferenceTest extends TestCase
{
    private const array MODES = [
        GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
        GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY,
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL,
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA,
        GenerateDtoCommand::ATTRIBUTE_MODE_YII3,
    ];

    /**
     * The multi-document fixtures of the repository whose documents sit in more than one directory — a
     * place a reference could be misread against — each by its root documents.
     */
    private const array FIXTURES = [
        'external-ref' => ['root.yaml', 'root-nested.yaml'],
        'external-ref-allof' => ['root.yaml'],
        'external-ref-discriminator' => ['root.yaml'],
        'external-ref-samefile' => ['root.yaml'],
        'external-ref-temporal' => ['root.yml'],
        'scalar-alias-ref' => ['root.yaml'],
    ];

    /**
     * Written by this test: documents in two directories that read one another's schemas where the reader
     * is another document — composed in an `allOf`, a union branch, a container item, a discriminated
     * branch, a parent class, a map value, a reference back up to the root.
     */
    private const string CROSSING = 'crossing';

    private const string DECOY_PROPERTY = 'decoyReadBesideTheWrongDocument';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-reader-independent-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    #[DataProvider('fixturesInEveryMode')]
    public function testNoReferenceResolvesAgainstADocumentItIsNotWrittenIn(string $fixture, string $rootDocument, string $mode): void
    {
        $clean = $this->root . '/clean/fixture';
        $decoyed = $this->root . '/decoyed/fixture';
        self::materialize(fixture: $fixture, to: $clean);
        self::materialize(fixture: $fixture, to: $decoyed);
        $planted = self::plantDecoys($decoyed);
        $this->assertNotSame([], $planted, 'the fixture offers no place a wrong reader could reach');

        $cleanOutput = $this->generate(fixture: $clean, rootDocument: $rootDocument, mode: $mode);
        $decoyedOutput = $this->generate(fixture: $decoyed, rootDocument: $rootDocument, mode: $mode);

        foreach ($decoyedOutput as $file => $code) {
            $this->assertStringNotContainsString(self::DECOY_PROPERTY, $code, $file . ' read a decoy: ' . implode(', ', $planted));
        }
        $this->assertSame($cleanOutput, $decoyedOutput, 'a decoy beside another document changed the output: ' . implode(', ', $planted));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function fixturesInEveryMode(): iterable
    {
        foreach ([...self::FIXTURES, self::CROSSING => ['api.json']] as $fixture => $roots) {
            foreach ($roots as $rootDocument) {
                foreach (self::MODES as $mode) {
                    yield $fixture . '/' . $rootDocument . ' ' . $mode => [$fixture, $rootDocument, $mode];
                }
            }
        }
    }

    /**
     * Generates the fixture into a directory of its own and returns every file written, by its path below it.
     *
     * @return array<string, string>
     */
    private function generate(string $fixture, string $rootDocument, string $mode): array
    {
        $output = dirname($fixture) . '/out';
        $options = [
            '--file' => $fixture . '/' . $rootDocument,
            '--directory' => $output . '/Dto',
            '--namespace' => 'ReaderProbe\Dto',
            '--mode' => $mode,
        ];
        if ($mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
            $options['--runtime-services-directory'] = $output . '/Runtime';
            $options['--runtime-services-namespace'] = 'ReaderProbe\Runtime';
        } else {
            $options['--traits-directory'] = $output . '/Traits';
            $options['--traits-namespace'] = 'ReaderProbe\Traits';
        }
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        $this->assertSame(0, $tester->getStatusCode(), $rootDocument . ' ' . $mode . ': ' . $tester->getDisplay());

        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($output, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $files[substr($file->getPathname(), strlen($output) + 1)] = (string)file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /**
     * For every relative file reference of every document, a decoy beside every OTHER document of the fixture
     * where no file of that name is: the components the real target declares, each an object of one property
     * no real schema has.
     *
     * @return list<string> the decoys planted, below the fixture
     */
    private static function plantDecoys(string $fixture): array
    {
        $documents = self::documents($fixture);
        $directories = array_values(array_unique(array_map(dirname(...), $documents)));
        $decoys = [];
        foreach ($documents as $document) {
            foreach (self::fileReferences(self::parse($document)) as $filePart) {
                $target = realpath(dirname($document) . '/' . $filePart);
                if ($target === false) {
                    continue;
                }
                $names = array_keys(self::parse($target)['components']['schemas'] ?? []);
                foreach ($directories as $directory) {
                    $place = self::normalizedPath($directory . '/' . $filePart);
                    if ($place === null || !str_starts_with($place, $fixture . '/') || file_exists($place)) {
                        continue;
                    }
                    $decoys[$place] = [...$decoys[$place] ?? [], ...$names];
                }
            }
        }

        foreach ($decoys as $place => $names) {
            $schemas = [];
            foreach (array_unique($names) as $name) {
                $schemas[$name] = [
                    'type' => 'object',
                    'required' => [self::DECOY_PROPERTY],
                    'properties' => [self::DECOY_PROPERTY => ['type' => 'integer']],
                ];
            }
            if (!is_dir(dirname($place))) {
                mkdir(dirname($place), 0o775, true);
            }
            // JSON is YAML as well: one spelling serves a `.json`, a `.yaml` and a `.yml` decoy.
            file_put_contents($place, (string)json_encode([
                'openapi' => '3.0.3',
                'info' => ['title' => 'decoy', 'version' => '1'],
                'paths' => (object)[],
                'components' => ['schemas' => $schemas],
            ]));
        }

        return array_map(static fn(string $place): string => substr($place, strlen($fixture) + 1), array_keys($decoys));
    }

    /**
     * @return list<string>
     */
    private static function documents(string $fixture): array
    {
        $documents = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (in_array(strtolower($file->getExtension()), ['yaml', 'yml', 'json'], true)) {
                $documents[] = $file->getPathname();
            }
        }
        sort($documents);

        return $documents;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function parse(string $document): array
    {
        $parsed = str_ends_with(strtolower($document), '.json')
            ? json_decode((string)file_get_contents($document), true)
            : Yaml::parseFile($document);

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * The file part of every `$ref` that names another file by a relative path.
     *
     * @param array<array-key, mixed> $node
     * @return list<string>
     */
    private static function fileReferences(array $node): array
    {
        $found = [];
        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value)) {
                $filePart = rtrim(explode('#', $value, 2)[0], '/');
                if ($filePart !== '' && !str_starts_with($filePart, '/') && preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $filePart) !== 1) {
                    $found[] = $filePart;
                }
            } elseif (is_array($value)) {
                $found = [...$found, ...self::fileReferences($value)];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * `a/./b/../c` as `a/c`, without asking the filesystem: the place may not exist yet.
     */
    private static function normalizedPath(string $path): ?string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return '/' . implode('/', $segments);
    }

    private static function materialize(string $fixture, string $to): void
    {
        if ($fixture !== self::CROSSING) {
            self::copyDirectory(from: __DIR__ . '/../fixtures/' . $fixture, to: $to);

            return;
        }

        mkdir($to . '/common', 0o775, true);
        foreach (self::crossingDocuments() as $file => $schemas) {
            file_put_contents($to . '/' . $file . '.json', (string)json_encode([
                'openapi' => '3.0.3',
                'info' => ['title' => $file, 'version' => '1'],
                'paths' => $file !== 'api' ? (object)[] : ['/api/test/probe' => ['post' => [
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]]],
                'components' => ['schemas' => $schemas],
            ]));
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function crossingDocuments(): array
    {
        $cog = ['$ref' => 'common/gears.json#/components/schemas/Cog'];
        $withQ = static fn(array $schema): array => ['allOf' => [$schema, ['type' => 'object', 'properties' => ['q' => ['type' => 'integer']]]]];
        $nullableRef = static fn(string $ref): array => ['nullable' => true, 'allOf' => [['$ref' => $ref]]];

        return [
            'api' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'list' => ['type' => 'array', 'items' => $withQ($cog)],
                    'one' => $withQ($cog),
                    'map' => ['type' => 'object', 'additionalProperties' => $withQ($cog)],
                    'either' => ['oneOf' => [$withQ($cog), ['type' => 'string']]],
                    'any' => ['anyOf' => [$withQ($cog), ['type' => 'integer']]],
                    'tagged' => [
                        'oneOf' => [
                            ['allOf' => [$cog, ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['const' => 'one']]]]],
                            ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['const' => 'two']]],
                        ],
                        'discriminator' => ['propertyName' => 'kind'],
                    ],
                    'kid' => $withQ(['$ref' => 'common/kid.json#/components/schemas/Kid']),
                    'rack' => ['$ref' => 'common/rack.json#/components/schemas/Rack'],
                    'racks' => ['type' => 'array', 'items' => ['$ref' => 'common/rack.json#/components/schemas/Rack']],
                ]],
                'Whole' => $withQ($cog),
                'Base' => ['type' => 'object', 'properties' => ['v' => ['$ref' => 'common/gears.json#/components/schemas/Sprocket']]],
            ],
            'common/gears' => [
                'Sprocket' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'string', 'minLength' => 2]]],
                'Cog' => ['allOf' => [
                    ['$ref' => 'spot.json#/components/schemas/Peg'],
                    ['type' => 'object', 'properties' => ['zz' => ['type' => 'integer']]],
                ]],
            ],
            'common/spot' => [
                'Peg' => ['type' => 'object', 'required' => ['back'], 'properties' => [
                    'label' => ['type' => 'string', 'minLength' => 2],
                    'back' => ['$ref' => 'gears.json#/components/schemas/Sprocket'],
                    'many' => ['type' => 'array', 'items' => ['$ref' => 'gears.json#/components/schemas/Sprocket']],
                    'parent' => $nullableRef('#/components/schemas/Peg'),
                ]],
            ],
            'common/kid' => [
                'Kid' => ['allOf' => [
                    ['$ref' => '../api.json#/components/schemas/Base'],
                    ['type' => 'object', 'properties' => ['k' => ['type' => 'string']]],
                ]],
            ],
            'common/rack' => [
                'Rack' => ['type' => 'object', 'properties' => [
                    'members' => ['type' => 'array', 'items' => ['allOf' => [
                        ['$ref' => 'gears.json#/components/schemas/Sprocket'],
                        ['type' => 'object', 'properties' => ['chosen' => ['type' => 'boolean']]],
                    ]]],
                    'pegs' => ['type' => 'object', 'additionalProperties' => $nullableRef('spot.json#/components/schemas/Peg')],
                    'either' => ['type' => 'array', 'items' => ['anyOf' => [['$ref' => 'spot.json#/components/schemas/Peg'], ['$ref' => 'gears.json#/components/schemas/Sprocket']]]],
                    'peg' => $nullableRef('spot.json#/components/schemas/Peg'),
                ]],
            ],
        ];
    }

    private static function copyDirectory(string $from, string $to): void
    {
        mkdir($to, 0o775, true);
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $target = $to . substr($file->getPathname(), strlen($from));
            if ($file->isDir()) {
                mkdir($target, 0o775, true);
            } else {
                copy($file->getPathname(), $target);
            }
        }
    }
}
