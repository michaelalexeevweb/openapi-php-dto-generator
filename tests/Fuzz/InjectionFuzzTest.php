<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * A document from outside never becomes code. Each payload of {@see InjectionCorpus} goes into each place a
 * document's text reaches generated code, in every mode, and the output is read as PHP tokens:
 *
 *   - the marker is never called, declared as a variable, written as a namespace segment or an attribute;
 *   - no file leaves PHP mode (`?>` in a line comment did once, in a hand-written check elsewhere);
 *   - no docblock line starts with a tag the document wrote (`@var PWNED`);
 *   - no file holds a character that changes what a reviewer sees ({@see EmittedTextSafety});
 *   - nothing is written outside the output directory;
 *   - a document the generator cannot take is refused with a message, never a crash.
 *
 * By default each place gets two payloads, rotating, so the run covers every payload and stays short. The
 * full sweep, every payload in every place, is opt-in:
 *
 *     INJECTION_FUZZ_FULL=1 vendor/bin/phpunit --filter InjectionFuzzTest
 */
#[Group('fuzz')]
final class InjectionFuzzTest extends TestCase
{
    /** Bytes {@see \OpenapiPhpDtoGenerator\Command\Emit\EmittedTextSafety} never leaves in a file. */
    private const string SUSPECT_BYTES = '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\x8B-\x8F\xA8-\xAE]|\xE2\x81[\xA0-\xA9]|\xEF\xBB\xBF/';

    private string $root;

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-injection-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/out', 0o775, true);
    }

    protected function tearDown(): void
    {
        self::deleteTree($this->root);
    }

    #[DataProvider('modeProvider')]
    public function testNoDocumentTextBecomesCode(GenerationMode $mode): void
    {
        $findings = [];
        $generated = 0;
        foreach (self::cases() as $case => [$location, $payload]) {
            $spec = (InjectionCorpus::locations()[$location])(InjectionCorpus::baseDocument(), $payload);
            $directory = $this->root . '/out/' . md5($case);
            try {
                (new GenerateDtoCommand())->generateFromArray(
                    openApi: $spec,
                    outputDirectory: $directory,
                    namespace: 'Injection' . $mode->tag(),
                    mode: $mode->value,
                );
                $generated++;
            } catch (RuntimeException $refusal) {
                // Refused with a message: the document was not taken, nothing was written. Output the
                // generator itself could not parse is no refusal of the document but text that broke out.
                if (str_contains($refusal->getMessage(), 'is not valid PHP')) {
                    $findings[] = $case . ' | ' . $refusal->getMessage();
                }
                continue;
            }
            foreach (self::phpFiles($directory) as $file) {
                foreach (self::findingsIn((string)file_get_contents($file)) as $finding) {
                    $findings[] = sprintf('%s | %s: %s', $case, substr($file, strlen($directory) + 1), $finding);
                }
            }
            self::deleteTree($directory);
        }

        foreach ([dirname($this->root), $this->root, '/tmp'] as $outside) {
            foreach (glob($outside . '/*' . InjectionCorpus::MARKER . '*') ?: [] as $escaped) {
                $findings[] = 'written outside the output directory: ' . $escaped;
            }
        }

        $this->assertGreaterThan(expected: 0, actual: $generated, message: 'every document was refused');
        $this->assertSame(expected: [], actual: $findings, message: implode("\n", $findings));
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
     * The (location, payload) pairs of this run: two payloads per location, rotating through the list, or
     * every pair under `INJECTION_FUZZ_FULL=1`.
     *
     * @return array<string, array{string, string}>
     */
    private static function cases(): array
    {
        $payloads = InjectionCorpus::payloads();
        $names = array_keys($payloads);
        $full = getenv('INJECTION_FUZZ_FULL') === '1';
        $cases = [];
        foreach (array_keys(InjectionCorpus::locations()) as $index => $location) {
            $picked = $full ? $names : [$names[(2 * $index) % count($names)], $names[(2 * $index + 1) % count($names)]];
            foreach ($picked as $name) {
                $cases[$location . ' <- ' . $name] = [$location, $payloads[$name]];
            }
        }

        return $cases;
    }

    /**
     * What is wrong with one generated file, read as tokens.
     *
     * @return list<string>
     */
    private static function findingsIn(string $php): array
    {
        $findings = [];
        $tokens = PhpToken::tokenize($php);
        foreach ($tokens as $index => $token) {
            $text = $token->text;
            $next = self::nextMeaningful($tokens, $index);
            switch ($token->id) {
                case T_INLINE_HTML:
                    $findings[] = 'leaves PHP mode: ' . json_encode(substr($text, 0, 60));
                    break;
                case T_STRING:
                    if ($text === InjectionCorpus::MARKER && ($next === '(' || self::previousMeaningful($tokens, $index) === '#[')) {
                        $findings[] = 'calls or applies the marker on line ' . $token->line;
                    }
                    break;
                case T_VARIABLE:
                    if ($text === '$' . InjectionCorpus::MARKER) {
                        $findings[] = 'declares the variable $' . InjectionCorpus::MARKER . ' on line ' . $token->line;
                    }
                    break;
                case T_NAME_QUALIFIED:
                case T_NAME_FULLY_QUALIFIED:
                case T_NAME_RELATIVE:
                    if (in_array(InjectionCorpus::MARKER, explode('\\', $text), true)) {
                        $findings[] = 'names the marker as a namespace segment: ' . $text;
                    }
                    break;
                case T_DOC_COMMENT:
                    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
                        if (preg_match('/^\s*\*?\s*@(var|method|param|return|property)\s+' . InjectionCorpus::MARKER . '\b/', $line) === 1) {
                            $findings[] = 'a docblock line is the injected tag: ' . trim($line);
                        }
                    }
                    break;
            }
        }
        if (preg_match(self::SUSPECT_BYTES, $php, $match) === 1) {
            $findings[] = 'holds the character ' . bin2hex($match[0]) . ' as it is';
        }
        if (preg_match('//u', $php) !== 1) {
            $findings[] = 'is not UTF-8';
        }

        return $findings;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function nextMeaningful(array $tokens, int $index): ?string
    {
        for ($i = $index + 1, $count = count($tokens); $i < $count; $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i]->text;
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function previousMeaningful(array $tokens, int $index): ?string
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i]->text;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private static function deleteTree(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry instanceof SplFileInfo && $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($path);
    }
}
