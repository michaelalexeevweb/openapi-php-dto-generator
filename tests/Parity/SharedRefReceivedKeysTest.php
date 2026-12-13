<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A class in a place two runs write — a `--ref`ed document's — is written as its OWN document reads it,
 * including the setters symfony gives it for the keys a use site requires and the class does not declare
 * (`hood: {allOf: [$ref Hood], required: [fin]}`, see `UndeclaredRequiredBesideAllOfParityTest`).
 *
 * Counted over the use sites of the run, the run of the shared document gave `Hood` a setter for its own
 * `fin`, and the referring run gave it one for its `ear` and none for `fin`, since it never builds the
 * class holding `fin`: the last run decided the file. Both runs now read the use sites off `Hood`'s own
 * document as written. The referring document's `ear` is therefore not kept — a declared boundary, warned
 * about by that run, and pinned below.
 */
final class SharedRefReceivedKeysTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-shared-ref-received-keys';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    public function testBothRunOrdersWriteTheSameSharedFiles(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $namespace = 'SharedKeys' . substr(md5('files ' . $mode->value), 0, 10);
            $root = $this->documents($namespace);
            foreach (['main first' => ['main', 'ext'], 'ext first' => ['ext', 'main']] as $order => $runs) {
                $directory = $root . '/' . str_replace(' ', '-', $order);
                foreach ($runs as $document) {
                    $this->runDocument(root: $root, document: $document, directory: $directory, namespace: $namespace, mode: $mode->value);
                }
            }

            $byMainFirst = $this->filesOf($root . '/main-first/Ext');
            $this->assertArrayHasKey('Hood.php', $byMainFirst, $mode->value);
            $this->assertSame($byMainFirst, $this->filesOf($root . '/ext-first/Ext'), $mode->value . ': the last run decides the shared files');
            if ($mode === GenerationMode::Symfony) {
                $this->assertStringContainsString("#[SerializedName('fin')]", $byMainFirst['Hood.php']);
                $this->assertStringNotContainsString("'ear'", $byMainFirst['Hood.php']);
            }
        }
    }

    /**
     * Symfony, the referring run alone: the shared document's own use site is honoured through the files
     * that run wrote, the referring one's is the declared boundary — `ear` is dropped by the serializer and
     * the payload that sends it is refused, as the run warns.
     */
    public function testTheOwnUseSiteIsKeptAndTheReferringOneIsTheDeclaredBoundary(): void
    {
        $namespace = 'SharedKeys' . substr(md5('verdicts'), 0, 10);
        $root = $this->documents($namespace);
        $directory = $root . '/out';
        $display = $this->runDocument(root: $root, document: 'main', directory: $directory, namespace: $namespace, mode: 'symfony');
        $this->runDocument(root: $root, document: 'ext', directory: $directory, namespace: $namespace, mode: 'symfony');
        $this->registerGeneratedAutoloader(namespace: $namespace . '\Main', target: $directory . '/Main');
        $this->registerGeneratedAutoloader(namespace: $namespace . '\Ext', target: $directory . '/Ext');

        $this->assertStringContainsString('requires ear of Hood', $display);

        $verdict = fn(string $class, string $json): PayloadVerdict => $this->payloadOutcome(
            mode: GenerationMode::Symfony,
            fqcn: $class,
            json: $json,
            symfonyContext: self::SYMFONY_REQUEST_PAYLOAD_CONTEXT,
        )->verdict;
        $this->assertSame(
            expected: [
                'crate sends fin' => PayloadVerdict::Accepted,
                'crate omits fin' => PayloadVerdict::Refused,
                'probe sends ear' => PayloadVerdict::Refused,
                'probe omits ear' => PayloadVerdict::Refused,
            ],
            actual: [
                'crate sends fin' => $verdict($namespace . '\Ext\Crate', '{"hood":{"hue":"red","fin":1}}'),
                'crate omits fin' => $verdict($namespace . '\Ext\Crate', '{"hood":{"hue":"red"}}'),
                'probe sends ear' => $verdict($namespace . '\Main\Probe', '{"lid":{"hue":"red","ear":1}}'),
                'probe omits ear' => $verdict($namespace . '\Main\Probe', '{"lid":{"hue":"red"}}'),
            ],
        );
    }

    /**
     * `ext.json` declares `Hood` and the class that requires `fin` of it; `main.json` names `Hood` only,
     * requiring `ear` of it, and never builds `Crate`.
     */
    private function documents(string $namespace): string
    {
        $root = $this->outputDirectory . '/' . $namespace;
        mkdir($root . '/documents', 0o755, true);
        $document = static fn(array $schemas): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
        $documents = [
            'ext.json' => $document([
                'Hood' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
                'Crate' => ['type' => 'object', 'properties' => [
                    'hood' => ['allOf' => [['$ref' => '#/components/schemas/Hood']], 'required' => ['fin']],
                ]],
            ]),
            'main.json' => $document([
                'Probe' => ['type' => 'object', 'properties' => [
                    'lid' => ['allOf' => [['$ref' => 'ext.json#/components/schemas/Hood']], 'required' => ['ear']],
                ]],
            ]),
        ];
        foreach ($documents as $fileName => $contents) {
            file_put_contents($root . '/documents/' . $fileName, json_encode($contents, JSON_THROW_ON_ERROR));
        }

        return $root;
    }

    private function runDocument(string $root, string $document, string $directory, string $namespace, string $mode): string
    {
        $options = [
            '--file' => $root . '/documents/' . $document . '.json',
            '--directory' => $directory . '/' . ucfirst($document),
            '--namespace' => $namespace . '\\' . ucfirst($document),
            '--mode' => $mode,
        ];
        if ($document === 'main') {
            $options['--ref'] = [$root . '/documents/ext.json=' . $directory . '/Ext=' . $namespace . '\Ext'];
        }
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        return $tester->getDisplay();
    }

    /**
     * @return array<string, string> file name => contents
     */
    private function filesOf(string $directory): array
    {
        $files = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if (str_ends_with($entry, '.php')) {
                $files[$entry] = (string)file_get_contents($directory . '/' . $entry);
            }
        }

        return $files;
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
