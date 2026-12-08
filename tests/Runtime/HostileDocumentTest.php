<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use BackedEnum;
use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GeneratedFilePublisher;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use stdClass;

/**
 * What an attacker-supplied document can do to the GENERATOR and to the code it writes: a document is
 * text from outside, and none of it may become a phpDoc tag, an identifier that reads differently from
 * what it is, a run that eats the machine, or a crash with nothing said.
 */
final class HostileDocumentTest extends TestCase
{
    private const string INJECTED_TAG = '@injected';

    private string $root;

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-hostile-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    /**
     * A line break in document text that lands in a docblock starts a new docblock line, and a line
     * that starts with `@` is a TAG to every static analyser and IDE: a `format` of
     * `x\n * @var \Other` rewrote the type a reviewer saw. Descriptions were folded onto one line; the
     * rest of the document text — `format` and `pattern` in the constructor's constraints line first —
     * was not. Every spelling of a line break is tried, because a phpDoc parser splits on all of them.
     */
    #[DataProvider('modeProvider')]
    public function testDocumentTextNeverStartsADocblockLine(GenerationMode $mode): void
    {
        $directory = $this->generate(spec: self::injectingSpec(mode: $mode), mode: $mode);

        $docLines = 0;
        foreach ($this->docCommentLines($directory) as $file => $line) {
            $docLines++;
            $this->assertStringStartsNotWith(
                prefix: self::INJECTED_TAG,
                string: $line,
                message: sprintf('%s mode: %s carries a docblock tag the document injected', $mode->value, $file),
            );
        }
        $this->assertGreaterThan(expected: 0, actual: $docLines);
    }

    /**
     * The fold is a docblock concern only: the constraint the runtime enforces is still the document's
     * pattern, line breaks and all, and a pattern without one reads in the docblock exactly as written.
     */
    public function testFoldingLeavesTheEnforcedPatternAlone(): void
    {
        $directory = $this->generate(
            spec: self::document(schemas: ['Widget' => [
                'type' => 'object',
                'properties' => [
                    'code' => ['type' => 'string', 'pattern' => "^a\n * @injected\n$"],
                    'name' => ['type' => 'string', 'pattern' => '^[a-z]+  [0-9]$'],
                ],
            ]]),
            mode: GenerationMode::Runtime,
        );

        $source = (string)file_get_contents($directory . '/Widget.php');
        $this->assertStringContainsString(needle: 'pattern=^[a-z]+  [0-9]$', haystack: $source);
        $this->assertStringContainsString(needle: 'pattern=^a * @injected $' . "\n", haystack: $source);

        require_once $directory . '/Widget.php';
        /** @var array<string, array<string, mixed>> $constraints */
        $constraints = call_user_func([$this->fqcn(directory: $directory, className: 'Widget'), 'getConstraints']);
        $this->assertSame(expected: "^a\n * @injected\n$", actual: $constraints['code']['pattern'] ?? null);
    }

    /**
     * Unicode format characters (category Cf) render as nothing or reorder the text around them, so an
     * identifier carrying one is two names that look like one — `$is<U+200B>admin` beside `$isAdmin` —
     * or a line that displays differently from what it does (U+202E). Class names were already ASCII;
     * property, accessor, parameter and flag names kept them. The wire name is data and keeps them.
     */
    #[DataProvider('modeProvider')]
    public function testNoIdentifierCarriesAFormatCharacter(GenerationMode $mode): void
    {
        $directory = $this->generate(
            spec: self::document(
                schemas: ['Widget' => [
                    'type' => 'object',
                    'required' => ["is\u{200B}Admin"],
                    'properties' => [
                        "is\u{200B}Admin" => ['type' => 'boolean'],
                        "role\u{202E}" => ['type' => 'string'],
                        "\u{FEFF}tone" => ['type' => 'string'],
                        "hue\u{2060}\u{200D}" => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                        // Letters outside ASCII are identifier characters and stay.
                        'имя' => ['type' => 'string'],
                    ],
                ]],
                paths: ['/widgets/{shape}' => ['get' => [
                    'operationId' => 'listWidgets',
                    'parameters' => [
                        ['name' => "shape\u{200C}", 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ['name' => "page\u{202A}Size", 'in' => 'query', 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]]],
                ]]],
            ),
            mode: $mode,
        );

        $identifiers = [];
        foreach ($this->phpFiles($directory) as $file) {
            foreach (token_get_all((string)file_get_contents($file)) as $token) {
                if (is_array($token) && in_array($token[0], [T_VARIABLE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    $this->assertDoesNotMatchRegularExpression(
                        pattern: '/\p{Cf}/u',
                        string: $token[1],
                        message: sprintf('%s mode: %s declares an identifier with a format character', $mode->value, basename($file)),
                    );
                    $identifiers[$token[1]] = true;
                }
            }
        }
        $this->assertArrayHasKey(key: '$isAdmin', array: $identifiers);
        $this->assertArrayHasKey(key: '$имя', array: $identifiers);
    }

    /**
     * Document text in a string literal or a comment was written byte for byte. A bidirectional control
     * reorders the rest of its line on screen (Trojan Source), so the generated code a pull request shows
     * is not the code that runs; a NUL makes git call the whole file binary and hides its diff; U+2028 in
     * a Laravel payload shape key started a docblock line of its own — `@var …` read as a tag. Every
     * generated file is now free of such characters, and every value still holds them: the literal spells
     * the character as an escape (`('a' . "\u{202E}")`), the comment writes the escape out.
     */
    #[DataProvider('modeProvider')]
    public function testInvisibleCharactersKeepTheirValueAndNeverReachTheFile(GenerationMode $mode): void
    {
        $hidden = "\u{202E}\u{2066}\u{2028}\u{200B}\u{FEFF}\r\x00\x0B\u{0085}";
        $directory = $this->generate(
            spec: self::document(schemas: [
                'Tone' => ['type' => 'string', 'enum' => ['plain', "dusk{$hidden}end", "it's\\{$hidden}"]],
                'Widget' => [
                    'type' => 'object',
                    'description' => "about{$hidden}" . self::INJECTED_TAG,
                    'properties' => [
                        "code\u{2028}" . self::INJECTED_TAG . "\u{2029}" => ['type' => 'string'],
                        "price\u{2212}tax" => ['type' => 'integer'],
                        "wide\u{00A0}name" => ['type' => 'string'],
                        'label' => [
                            'type' => 'string',
                            'pattern' => "^x(?:{$hidden})?y$",
                            'default' => "x{$hidden}y",
                            'description' => "label{$hidden}text",
                        ],
                        'tone' => ['$ref' => '#/components/schemas/Tone'],
                    ],
                ],
            ]),
            mode: $mode,
        );

        $identifiers = [];
        foreach ($this->phpFiles($directory) as $file) {
            $source = (string)file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression(
                pattern: '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\x8B-\x8F\xA8-\xAE]|\xE2\x81[\xA0-\xA9]|\xEF\xBB\xBF/',
                string: $source,
                message: sprintf('%s mode: %s carries an invisible or reordering character as it is', $mode->value, basename($file)),
            );
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_VARIABLE, T_STRING], true)) {
                    // Outside ASCII an identifier holds letters, digits and marks only: no separator,
                    // space or symbol that makes one name read as two, or as an expression.
                    $this->assertDoesNotMatchRegularExpression(
                        pattern: '/[^\x00-\x7F\p{L}\p{N}\p{M}]/u',
                        string: $token[1],
                        message: sprintf('%s mode: %s declares the identifier %s', $mode->value, basename($file), json_encode($token[1])),
                    );
                    $identifiers[$token[1]] = true;
                }
            }
        }
        $this->assertArrayHasKey(key: '$priceTax', array: $identifiers);
        foreach ($this->docCommentLines($directory) as $file => $line) {
            $this->assertStringStartsNotWith(
                prefix: self::INJECTED_TAG,
                string: $line,
                message: sprintf('%s mode: %s carries a docblock tag the document injected', $mode->value, $file),
            );
        }

        require_once $directory . '/Tone.php';
        /** @var class-string<BackedEnum> $tone */
        $tone = $this->fqcn(directory: $directory, className: 'Tone');
        $this->assertSame(
            expected: ['plain', "dusk{$hidden}end", "it's\\{$hidden}"],
            actual: array_map(static fn(BackedEnum $case): int|string => $case->value, $tone::cases()),
        );

        if ($mode === GenerationMode::Laravel) {
            // Escaped, the key would no longer be the wire name it types: the shape is the wider one.
            $this->assertStringContainsString(
                needle: '@phpstan-type WidgetPayload array<string, mixed>',
                haystack: (string)file_get_contents($directory . '/Widget.php'),
            );
        }
        if ($mode === GenerationMode::Runtime) {
            require_once $directory . '/Widget.php';
            $widget = $this->fqcn(directory: $directory, className: 'Widget');
            /** @var array<string, array<string, mixed>> $constraints */
            $constraints = call_user_func([$widget, 'getConstraints']);
            $this->assertSame(expected: "^x(?:{$hidden})?y$", actual: $constraints['label']['pattern'] ?? null);
            $this->assertSame(expected: "x{$hidden}y", actual: (new $widget())->getLabel());
        }
    }

    /**
     * @return iterable<string, array{GenerationMode}>
     */
    public static function modeProvider(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    /**
     * Stripping a format character can make two names one; that is the collision every other spelling
     * of the same name already hits, and it gets the same answer — `is_admin` beside `isAdmin` included.
     */
    public function testAStrippedNameCollidesLikeAnyOtherSpelling(): void
    {
        $outcome = function (string $spelling): string {
            try {
                $this->generate(
                    spec: self::document(schemas: ['Widget' => [
                        'type' => 'object',
                        'properties' => [$spelling => ['type' => 'boolean'], 'isAdmin' => ['type' => 'boolean']],
                    ]]),
                    mode: GenerationMode::Runtime,
                );
            } catch (RuntimeException $exception) {
                return str_replace($spelling, '<name>', $exception->getMessage());
            }

            return 'generated';
        };

        $this->assertSame(expected: $outcome('is_admin'), actual: $outcome("is\u{200B}Admin"));
        $this->assertStringContainsString(needle: 'collision', haystack: $outcome("is\u{200B}Admin"));
    }

    /**
     * Aliases share one parsed array between every place that names it, so 600 bytes of anchors stood
     * for 3.3 million nodes — under the old fixed budget — and took 16 s, 856 MB and wrote 15 MB of
     * DTOs. The expansion is now weighed against the text it came from, so the document is refused at
     * once, before anything is built.
     */
    public function testAliasAmplificationIsRefusedQuickly(): void
    {
        $yaml = "openapi: 3.0.3\ninfo: {title: t, version: '1'}\npaths: {}\nx-a0: &a0 [x, x, x, x, x, x, x, x, x, x]\n";
        for ($level = 1; $level <= 5; $level++) {
            $yaml .= sprintf("x-a%d: &a%d [%s]\n", $level, $level, implode(', ', array_fill(0, 10, '*a' . ($level - 1))));
        }
        $yaml .= "components:\n  schemas:\n";
        foreach (['Alpha', 'Beta', 'Gamma'] as $schema) {
            $yaml .= sprintf("    %s: {type: object, properties: {p: {type: string, enum: *a5}}}\n", $schema);
        }
        file_put_contents($this->root . '/api.yaml', $yaml);

        $started = microtime(true);
        try {
            (new GenerateDtoCommand())->generateFromFile($this->root . '/api.yaml', $this->root . '/out', 'Bomb');
            $this->fail('An alias bomb must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(needle: 'YAML aliases', haystack: $exception->getMessage());
        }
        $this->assertLessThan(expected: 2.0, actual: microtime(true) - $started);
        $this->assertDirectoryDoesNotExist($this->root . '/out');
    }

    /**
     * The budget must not cost an honest document its anchors: one shared enum and one shared object
     * named from forty places is what anchors are for.
     */
    public function testOrdinaryAnchorReuseStillGenerates(): void
    {
        $yaml = "openapi: 3.0.3\ninfo: {title: t, version: '1'}\npaths: {}\n"
            . "x-colors: &colors [crimson, azure, amber, jade, coral, slate, ivory, umber]\n"
            . "x-size: &size {type: object, properties: {width: {type: integer}, height: {type: integer}, depth: {type: integer}}}\n"
            . "components:\n  schemas:\n";
        for ($index = 1; $index <= 40; $index++) {
            $yaml .= sprintf("    Widget%d: {type: object, properties: {color: {type: string, enum: *colors}, size: *size}}\n", $index);
        }
        file_put_contents($this->root . '/api.yaml', $yaml);

        (new GenerateDtoCommand())->generateFromFile($this->root . '/api.yaml', $this->root . '/out', 'Anchors');

        $this->assertFileExists($this->root . '/out/Widget40.php');
    }

    /**
     * symfony/yaml lexes a flow collection by recursing once per bracket, before its own nesting limit
     * applies, so 100 000 `[` killed the process with SIGSEGV and said nothing. Run as a subprocess,
     * because on the old code it is the PROCESS that dies.
     */
    public function testDeepFlowNestingIsRefusedNotACrash(): void
    {
        file_put_contents(
            filename: $this->root . '/api.yaml',
            data: "openapi: 3.0.3\ninfo: {title: t, version: '1'}\npaths: {}\nx-deep: " . str_repeat('[', 100000) . str_repeat(']', 100000) . "\n",
        );

        [$exitCode, $output] = $this->runConsole(file: $this->root . '/api.yaml');

        // Where this PHP crashes on the depth (pcov's observer puts the recursion on the C stack), the
        // child-process probe reports the crash; where it survives, symfony/yaml refuses past 128 levels.
        // Either way a clean error, exit 1, nothing written — never the dead process of before.
        $this->assertSame(expected: 1, actual: $exitCode, message: $output);
        $this->assertMatchesRegularExpression(pattern: '/nests flow collections|Maximum nesting depth of \d+ exceeded/', string: $output);
        $this->assertDirectoryDoesNotExist($this->root . '/out');
    }

    /**
     * Spellings of deep flow nesting a scan of the text missed while the parser still read them as
     * flow values — a `#` inside a plain key (only ` #` starts a comment), and a key on the line after
     * `- key: |`, which ends that block scalar rather than continuing it. Each ends in a clean error:
     * the crash, where this PHP has one, reported — and where its parser survives the depth, the
     * parser's own refusal. Run as a subprocess, because on the old code it is the PROCESS that dies.
     */
    #[DataProvider('deepFlowSpellingProvider')]
    public function testDeepFlowNestingInAnySpellingEndsInACleanError(string $extension): void
    {
        file_put_contents(
            filename: $this->root . '/api.yaml',
            data: "openapi: 3.0.3\ninfo: {title: t, version: '1'}\npaths: {}\n" . $extension
            . "components:\n  schemas:\n    Widget: {type: object, properties: {name: {type: string}}}\n",
        );

        [$exitCode, $output] = $this->runConsole(file: $this->root . '/api.yaml');

        $this->assertSame(expected: 1, actual: $exitCode, message: $output);
        $this->assertMatchesRegularExpression(pattern: '/nests flow collections|Maximum nesting depth of \d+ exceeded/', string: $output);
        $this->assertDirectoryDoesNotExist($this->root . '/out');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deepFlowSpellingProvider(): iterable
    {
        $deep = str_repeat('[', 100000) . str_repeat(']', 100000);
        yield 'a # inside a plain key' => ['x-a#b: ' . $deep . "\n"];
        yield 'a key after a block scalar opened behind a dash' => ["x-list:\n  - key: |\n    other: " . $deep . "\n"];
        yield 'a mapping' => ['x-deep: ' . str_repeat('{a: ', 50000) . 'b' . str_repeat('}', 50000) . "\n"];
        yield 'a flow value on a continuation line' => ["x-deep:\n  " . $deep . "\n"];
    }

    #[DataProvider('bracketsThatAreNotNestingProvider')]
    public function testBracketsThatAreNotNestingStillGenerate(string $extension): void
    {
        file_put_contents(
            filename: $this->root . '/api.yaml',
            data: "openapi: 3.0.3\ninfo: {title: t, version: '1'}\npaths: {}\n" . $extension
            . "components:\n  schemas:\n    Widget: {type: object, properties: {name: {type: string}}}\n",
        );

        (new GenerateDtoCommand())->generateFromFile($this->root . '/api.yaml', $this->root . '/out', 'Brackets');

        $this->assertFileExists($this->root . '/out/Widget.php');
    }

    /**
     * What the depth guard must NOT refuse: brackets inside quoted strings, in block scalars, in
     * comments and in plain text (`[0, 1)` is a range, not a sequence, also on a continuation line),
     * keys a `#` or a block scalar sits beside, and an honest flow nesting a few levels deep. Each
     * document generates.
     *
     * @return iterable<string, array{string}>
     */
    public static function bracketsThatAreNotNestingProvider(): iterable
    {
        $deep = str_repeat('[', 600);
        yield 'double-quoted' => ['x-text: "' . $deep . "\"\n"];
        yield 'single-quoted with an escaped quote' => ["x-text: 'it''s " . $deep . "'\n"];
        yield 'quoted inside a flow sequence' => ["x-text: [a, '" . $deep . "', \"" . $deep . "\"]\n"];
        yield 'block scalar' => ["x-text: |\n  Don't " . $deep . "\n  'unclosed\nx-after: [a, [b]]\n"];
        yield 'comment' => ['x-text: a # ' . $deep . "\n"];
        yield 'plain scalars' => [implode(
            separator: '',
            array: array_map(
                callback: static fn(int $index): string => sprintf("x-range%d: values in [0, 1)\n", $index),
                array: range(1, 600),
            ),
        )];
        yield 'honest flow nesting' => ['x-matrix: ' . str_repeat('[', 40) . 'a' . str_repeat(']', 40) . "\n"];
        yield 'a plain scalar continued on a line that starts with [' => [
            "x-note: every ratio below lies in the half-open interval\n  [0, 1) unless noted.\n"
            . implode(
                separator: '',
                array: array_map(
                    callback: static fn(int $index): string => sprintf("x-ratio%d: share of channel %d, in [0, 1)\n", $index, $index),
                    array: range(1, 600),
                ),
            ),
        ];
        yield 'a # inside a plain key' => ["x-a#b: [[1, 2], [3]]\n"];
        yield 'a key after a block scalar opened behind a dash' => ["x-list:\n  - key: |\n    other: [[a]]\n"];
    }

    /**
     * The guard must cost an ordinary document nothing but time: the reported shape — a description
     * continued on a line that starts with `[0, 1)`, then hundreds of properties whose text holds an
     * unclosed `[` each — and a large document written in flow style throughout both generate.
     */
    #[DataProvider('validYamlWithManyBracketsProvider')]
    public function testValidYamlWithManyBracketsGenerates(string $schemas, string $expectedFile): void
    {
        file_put_contents(
            filename: $this->root . '/api.yaml',
            data: "openapi: 3.0.3\ninfo: {title: t, version: '1'}\npaths: {}\ncomponents:\n  schemas:\n" . $schemas,
        );

        [$exitCode, $output] = $this->runConsole(file: $this->root . '/api.yaml');

        $this->assertSame(expected: 0, actual: $exitCode, message: $output);
        $this->assertContains(needle: $expectedFile, haystack: (array)scandir($this->root . '/out'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validYamlWithManyBracketsProvider(): iterable
    {
        $reading = "    Reading:\n      type: object\n"
            . "      description: A sensor reading; every ratio below lies in the half-open interval\n"
            . "        [0, 1) unless noted.\n      properties:\n";
        foreach (range(0, 519) as $index) {
            $reading .= sprintf("        ratio%d:\n          type: number\n          description: Share of channel %d, in [0, 1)\n", $index, $index);
        }
        yield 'continuation line starting with [' => [$reading, 'Reading.php'];

        $flow = '';
        foreach (range(1, 300) as $index) {
            $flow .= sprintf(
                "    Widget%d: {type: object, required: [name, colors], properties: {name: {type: string}, colors: {type: array, items: {type: string, enum: [crimson, azure, amber]}}}}\n",
                $index,
            );
        }
        yield 'flow style throughout' => [$flow, 'Widget300.php'];
    }

    /**
     * Running out of memory on a large document ended in a bare PHP fatal; the run now says what
     * happened and how to give it more room, exits non-zero, and has written nothing.
     */
    public function testRunningOutOfMemoryIsExplained(): void
    {
        $schemas = [];
        foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
            $properties = [];
            foreach (['red', 'green', 'blue', 'cyan'] as $property) {
                $properties[$property] = ['type' => 'string', 'description' => str_repeat('word ', 100000)];
            }
            $schemas[$name] = ['type' => 'object', 'properties' => $properties];
        }
        file_put_contents($this->root . '/api.json', (string)json_encode(self::document($schemas)));

        [$exitCode, $output] = $this->runConsole(file: $this->root . '/api.json', memoryLimit: '40M');

        $this->assertNotSame(expected: 0, actual: $exitCode, message: $output);
        $this->assertStringContainsString(needle: 'ran out of memory', haystack: $output);
        $this->assertStringContainsString(needle: 'php -d memory_limit=1G', haystack: $output);
        $this->assertStringContainsString(needle: 'api.json', haystack: $output);
        $this->assertDirectoryDoesNotExist($this->root . '/out');
    }

    /**
     * A path long enough to make a class name past the 255-byte file-name limit is refused before
     * anything is written, with the cause named — it used to fail at the write as "Cannot write
     * generated file".
     */
    public function testAClassNameTooLongForAFileNameIsRefusedWithItsCause(): void
    {
        $directory = $this->root . '/long';
        try {
            $this->generate(
                spec: self::document(
                    schemas: ['Widget' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]],
                    paths: ['/' . str_repeat('gadget', 50) => ['get' => [
                        'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]]],
                ),
                mode: GenerationMode::Runtime,
            );
            $this->fail('A class name past the file-name limit was generated.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(needle: 'is too long for a file name', haystack: $exception->getMessage());
            $this->assertStringContainsString(needle: 'operationId', haystack: $exception->getMessage());
        }
        $this->assertDirectoryDoesNotExist($directory);
    }

    /**
     * The last line of defence: whatever the document did, a run that would write more than the cap is
     * refused before a single file lands.
     */
    public function testOutputOverTheCapIsRefusedBeforeWriting(): void
    {
        $publisher = new GeneratedFilePublisher(maxOutputBytes: 1000);
        $files = [
            $this->root . '/out/Alpha.php' => "<?php\n// auto-generated from an OpenAPI schema\n" . str_repeat('// x' . "\n", 150),
            $this->root . '/out/Beta.php' => "<?php\n// auto-generated from an OpenAPI schema\n" . str_repeat('// x' . "\n", 150),
        ];

        try {
            $publisher->publish(files: $files, ownedDirectories: [$this->root . '/out']);
            $this->fail('Output over the cap must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(needle: 'over the limit', haystack: $exception->getMessage());
        }
        $this->assertDirectoryDoesNotExist($this->root . '/out');

        (new GeneratedFilePublisher(maxOutputBytes: 2000))->publish(files: $files, ownedDirectories: [$this->root . '/out']);
        $this->assertFileExists($this->root . '/out/Beta.php');
    }

    /**
     * @return array<string, mixed>
     */
    private static function injectingSpec(GenerationMode $mode): array
    {
        $tag = static fn(string $where, string $break = "\n"): string => 'text' . $break . ' * ' . self::INJECTED_TAG . ' ' . $where . $break;

        // A line break in a WIRE name is refused outright by the Laravel modes — their validator reads
        // a rule key as a path — so the name travels only where it is accepted.
        $wireName = in_array($mode, [GenerationMode::Laravel, GenerationMode::LaravelData], true)
            ? []
            : [$tag('wire name') => ['type' => 'string']];

        return self::document(
            schemas: [
                'Widget' => [
                    'type' => 'object',
                    'title' => $tag('title'),
                    'description' => $tag('description', "\r\n"),
                    'required' => ['code'],
                    'properties' => [
                        'code' => [
                            'type' => 'string',
                            'format' => $tag('format'),
                            'pattern' => '^a' . $tag('pattern', "\r\n") . '$',
                            'description' => $tag('property description', "\r"),
                        ],
                        // Beside no pattern: an example its own pattern refuses would be a warning.
                        'note' => ['type' => 'string', 'example' => $tag('example', "\r")],
                        'shade' => [
                            'type' => 'string',
                            'enum' => ['crimson', 'azure'],
                            'x-enum-descriptions' => [$tag('enum description'), 'blue'],
                        ],
                        'count' => ['type' => 'integer', 'format' => $tag('integer format', "\r")],
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => $tag('item format'), 'pattern' => '^b' . $tag('item pattern')]],
                        ...$wireName,
                    ],
                ],
            ],
            paths: ['/widgets/{shape}' => [
                'post' => [
                    'operationId' => 'createWidget',
                    'summary' => $tag('summary'),
                    'description' => $tag('operation description'),
                    'parameters' => [
                        ['name' => 'shape', 'in' => 'path', 'required' => true, 'description' => $tag('parameter'), 'schema' => ['type' => 'string', 'format' => $tag('parameter format'), 'pattern' => '^c' . $tag('parameter pattern')]],
                        ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'format' => $tag('query format', "\r\n")]],
                    ],
                    'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]],
                    'responses' => ['200' => ['description' => $tag('response'), 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]]],
                ],
            ]],
        );
    }

    /**
     * @param array<string, mixed> $schemas
     * @param array<string, mixed> $paths
     * @return array<string, mixed>
     */
    private static function document(array $schemas, array $paths = []): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Widgets', 'version' => '1.0.0'],
            'paths' => $paths === [] ? new stdClass() : $paths,
            'components' => ['schemas' => $schemas],
        ];
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function generate(array $spec, GenerationMode $mode): string
    {
        $directory = $this->root . '/out-' . $mode->tag() . '-' . bin2hex(random_bytes(4));
        (new GenerateDtoCommand())->generateFromArray(
            openApi: (array)json_decode((string)json_encode($spec), true),
            outputDirectory: $directory,
            namespace: 'Hostile' . $mode->tag() . bin2hex(random_bytes(4)),
            mode: $mode->value,
        );

        return $directory;
    }

    /**
     * @return class-string
     */
    private function fqcn(string $directory, string $className): string
    {
        preg_match('/^namespace ([^;]+);/m', (string)file_get_contents($directory . '/' . $className . '.php'), $match);

        /** @var class-string $fqcn */
        $fqcn = ($match[1] ?? '') . '\\' . $className;

        return $fqcn;
    }

    /**
     * Every docblock line of every generated file, stripped of its comment markup.
     *
     * @return iterable<string, string> file name => line
     */
    private function docCommentLines(string $directory): iterable
    {
        foreach ($this->phpFiles($directory) as $file) {
            foreach (token_get_all((string)file_get_contents($file)) as $token) {
                if (!is_array($token) || $token[0] !== T_DOC_COMMENT) {
                    continue;
                }
                foreach (preg_split('/\R/u', $token[1]) ?: [] as $line) {
                    yield basename($file) => ltrim($line, " \t/*");
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        $this->assertNotSame(expected: [], actual: $files);

        return $files;
    }

    /**
     * @return array{int, string} exit code and everything the run printed
     */
    private function runConsole(string $file, string $memoryLimit = '256M'): array
    {
        $command = sprintf(
            '%s -d memory_limit=%s %s openapi:generate-dto --file=%s --directory=%s --namespace=Hostile 2>&1',
            escapeshellarg(PHP_BINARY),
            $memoryLimit,
            escapeshellarg(dirname(__DIR__, 2) . '/bin/console'),
            escapeshellarg($file),
            escapeshellarg($this->root . '/out'),
        );
        exec($command, $lines, $exitCode);

        return [$exitCode, implode("\n", $lines)];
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
