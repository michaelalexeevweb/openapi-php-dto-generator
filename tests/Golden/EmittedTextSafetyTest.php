<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\Emit\EmittedTextSafety;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The last pass over a generated file on hand-written input: every spelling of a string the generator
 * may write keeps its value byte for byte once the invisible characters in it are escaped, and a file
 * without such characters is left as it was.
 */
final class EmittedTextSafetyTest extends TestCase
{
    /** The characters the pass rewrites, one of each family. */
    private const array HIDDEN = [
        '<RLO>' => "\u{202E}",
        '<LRI>' => "\u{2066}",
        '<LS>' => "\u{2028}",
        '<ZWSP>' => "\u{200B}",
        '<BOM>' => "\u{FEFF}",
        '<NEL>' => "\u{0085}",
        '<NUL>' => "\x00",
        '<CR>' => "\r",
        '<VT>' => "\x0B",
        '<FF>' => "\xFF",
    ];

    private const string SUSPECT = '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\x8B-\x8F\xA8-\xAE]|\xE2\x81[\xA0-\xA9]|\xEF\xBB\xBF/';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = (string)realpath(sys_get_temp_dir()) . '/opg-text-safety-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /**
     * The value a literal stands for is the same before and after: both files are loaded and their
     * values compared. A nowdoc has no escapes, so its text is the one place a character stays.
     */
    #[DataProvider('literalProvider')]
    public function testALiteralKeepsItsValue(string $literal): void
    {
        $source = '<?php return ' . strtr($literal, self::HIDDEN) . ";\n";
        $rewritten = EmittedTextSafety::apply($source);

        $this->assertSame(expected: $this->valueOf($source, 'before'), actual: $this->valueOf($rewritten, 'after'));
        if (!str_starts_with($literal, "<<<'")) {
            $this->assertDoesNotMatchRegularExpression(pattern: self::SUSPECT, string: $rewritten);
            $this->assertSame(expected: 1, actual: preg_match('//u', $rewritten), message: 'the rewritten file is UTF-8');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function literalProvider(): iterable
    {
        yield 'single-quoted, character inside' => ["'a<RLO>b'"];
        yield 'single-quoted, only the character' => ["'<NUL>'"];
        yield 'single-quoted, escaped quote before it' => ["'x\\'y<RLO>'"];
        yield 'single-quoted, escaped backslash before it' => ["'a<RLO>b\\\\'"];
        yield 'single-quoted, literal backslash before it' => ["'k\\<RLO>'"];
        yield 'single-quoted, every family' => ["'" . implode('-', array_keys(self::HIDDEN)) . "'"];
        yield 'double-quoted, escaped backslash before it' => ['"q\\\<LRI>"'];
        yield 'double-quoted, literal backslash before it' => ['"q\<LRI>"'];
        yield 'double-quoted, escape sequence beside it' => ['"\t<CR>\n"'];
        yield 'heredoc' => ["<<<EOT\nh<RLO>\\\nEOT"];
        yield 'nowdoc' => ["<<<'EOT'\nn<RLO>\\\nEOT"];
        yield 'array key and value' => ["['k<LS>' => 'v<NUL>']"];
        yield 'invalid UTF-8 only' => ["'a<FF>b'"];
    }

    /**
     * A split literal is a parenthesised constant expression, which PHP takes wherever a literal stands:
     * a class constant, a property and a parameter default, an enum case, an attribute argument.
     */
    public function testASplitLiteralIsAConstantExpression(): void
    {
        $namespace = 'OpgTextSafety' . bin2hex(random_bytes(4));
        $source = strtr(string: <<<PHP
            <?php

            namespace {$namespace};

            #[\\Attribute]
            final class Note
            {
                public function __construct(public string \$text = 'n<RLO>') {}
            }

            enum Tone: string
            {
                case Dusk = 'd<RLO>k';
            }

            #[Note('a<LS>')]
            final class Probe
            {
                public const string NAME = 'p<NUL>';

                public string \$label = 'l<BOM>';

                public function read(string \$value = 'v<ZWSP>'): string
                {
                    return \$value;
                }
            }

            return [Tone::Dusk->value, Probe::NAME, (new Probe())->label, (new Probe())->read(), (new Note())->text];

            PHP, from: self::HIDDEN);

        $rewritten = EmittedTextSafety::apply($source);

        $this->assertStringContainsString(needle: "case Dusk = ('d' . \"\\u{202E}\" . 'k');", haystack: $rewritten);
        $this->assertSame(
            expected: ["d\u{202E}k", "p\x00", "l\u{FEFF}", "v\u{200B}", "n\u{202E}"],
            actual: $this->valueOf($rewritten, 'classes'),
        );
    }

    /**
     * A comment only describes: its characters are written out as the escape text, and no U+2028 is left
     * to start a docblock line a phpDoc parser reads as a tag.
     */
    public function testACommentWritesTheEscapeOut(): void
    {
        $source = strtr("<?php\n/** about<LS>@var Other<RLO> */\n// line<NUL>end\nreturn 1;\n", self::HIDDEN);

        $this->assertSame(
            expected: "<?php\n/** about\\u{2028}@var Other\\u{202E} */\n// line\\x00end\nreturn 1;\n",
            actual: EmittedTextSafety::apply($source),
        );
    }

    /** The common case costs nothing: a file without such characters comes back byte for byte. */
    public function testAFileWithoutSuchCharactersIsUnchanged(): void
    {
        $source = "<?php\n\n/** Café — 名前 */\nreturn ['it\\'s', \"tab\\t\", 'имя' => 'x\\\\'];\n";

        $this->assertSame(expected: $source, actual: EmittedTextSafety::apply($source));
    }

    private function valueOf(string $source, string $name): mixed
    {
        $file = $this->directory . '/' . $name . '.php';
        file_put_contents($file, $source);

        return require $file;
    }
}
