<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A use site may require of a referenced class a key the class does not declare:
 * `hood: {allOf: [$ref Hood], required: [fin]}`. The payload that sends `fin` is valid, the one that
 * omits it is not — in every mode.
 *
 * Symfony refused both: the serializer leaves a key no property of `Hood` names behind while it
 * denormalizes, so the enclosing class's callback never saw `fin` and reported it missing. `Hood` now
 * takes such a name through a setter of its own and shows it in its payload view, as the runtime DTO
 * keeps it among its received undeclared keys.
 */
final class UndeclaredRequiredBesideAllOfParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string UNDER_GROUPS = 'under serialization groups';

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-undeclared-required-beside-all-of';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, string> $payloads JSON bodies by name
     * @param array<string, PayloadVerdict> $expected
     */
    #[DataProvider('shapes')]
    public function testAKeyRequiredOnlyAtTheUseSiteIsTakenWhenSentAndMissedWhenNot(
        string $mode,
        string $shape,
        array $properties,
        array $payloads,
        array $expected,
    ): void {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(
            spec: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [
                    'Probe' => ['type' => 'object', 'properties' => $properties],
                    'Hood' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
                    // A class with a check of its own: its payload view comes with the interpreter.
                    'Shell' => [
                        'type' => 'object',
                        'properties' => ['hue' => ['type' => 'string'], 'tone' => ['type' => 'string']],
                        'not' => ['required' => ['tone']],
                    ],
                ]],
            ],
            namespace: $this->namespaceFor($generationMode, $shape),
            mode: $mode,
        );
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        // A document with `writeOnly` gives every Symfony attribute a group, and the payload is read in `write`.
        $symfonyContext = $shape === self::UNDER_GROUPS
            ? [...self::SYMFONY_REQUEST_PAYLOAD_CONTEXT, 'groups' => ['write']]
            : self::SYMFONY_REQUEST_PAYLOAD_CONTEXT;
        $actual = [];
        foreach ($payloads as $name => $json) {
            $actual[$name] = $this->payloadOutcome($generationMode, $fqcn, $json, $symfonyContext)->verdict;
        }
        $this->assertSame(expected: $expected, actual: $actual);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, array<string, string>, array<string, PayloadVerdict>}>
     */
    public static function shapes(): iterable
    {
        $hood = ['$ref' => '#/components/schemas/Hood'];
        $shapes = [
            'one use site' => [
                ['hood' => ['allOf' => [$hood], 'required' => ['fin']]],
                [
                    'sent' => '{"hood":{"hue":"red","fin":1}}',
                    'sentNull' => '{"hood":{"hue":"red","fin":null}}',
                    'omitted' => '{"hood":{"hue":"red"}}',
                    'emptyHood' => '{"hood":{}}',
                    'noHood' => '{}',
                ],
                [
                    'sent' => PayloadVerdict::Accepted,
                    'sentNull' => PayloadVerdict::Accepted,
                    'omitted' => PayloadVerdict::Refused,
                    'emptyHood' => PayloadVerdict::Refused,
                    'noHood' => PayloadVerdict::Accepted,
                ],
            ],
            // Two use sites of one class, each requiring its own name; a wire name that is no PHP name.
            'two use sites' => [
                [
                    'hood' => ['allOf' => [$hood], 'required' => ['fin']],
                    'cowl' => ['allOf' => [$hood], 'required' => ['tail-tip', 'hue']],
                    'bare' => $hood,
                ],
                [
                    'both' => '{"hood":{"fin":true},"cowl":{"hue":"red","tail-tip":"x"},"bare":{}}',
                    'cowlMissesItsOwn' => '{"hood":{"fin":true},"cowl":{"hue":"red","fin":1}}',
                    'hoodMissesItsOwn' => '{"hood":{"tail-tip":"x"},"cowl":{"hue":"red","tail-tip":"x"}}',
                    'bareNeedsNothing' => '{"bare":{"hue":"red"}}',
                ],
                [
                    'both' => PayloadVerdict::Accepted,
                    'cowlMissesItsOwn' => PayloadVerdict::Refused,
                    'hoodMissesItsOwn' => PayloadVerdict::Refused,
                    'bareNeedsNothing' => PayloadVerdict::Accepted,
                ],
            ],
            'an item' => [
                ['hoods' => ['type' => 'array', 'items' => ['allOf' => [$hood], 'required' => ['fin']]]],
                [
                    'sent' => '{"hoods":[{"hue":"red","fin":1},{"fin":2}]}',
                    'oneOmits' => '{"hoods":[{"hue":"red","fin":1},{"hue":"red"}]}',
                ],
                [
                    'sent' => PayloadVerdict::Accepted,
                    'oneOmits' => PayloadVerdict::Refused,
                ],
            ],
            self::UNDER_GROUPS => [
                ['hood' => ['allOf' => [$hood], 'required' => ['fin']], 'secret' => ['type' => 'string', 'writeOnly' => true]],
                [
                    'sent' => '{"hood":{"hue":"red","fin":1},"secret":"s"}',
                    'omitted' => '{"hood":{"hue":"red"},"secret":"s"}',
                ],
                [
                    'sent' => PayloadVerdict::Accepted,
                    'omitted' => PayloadVerdict::Refused,
                ],
            ],
            'a class with checks of its own' => [
                ['shell' => ['allOf' => [['$ref' => '#/components/schemas/Shell']], 'required' => ['fin']]],
                [
                    'sent' => '{"shell":{"hue":"red","fin":1}}',
                    'omitted' => '{"shell":{"hue":"red"}}',
                    'sentButOwnCheckFails' => '{"shell":{"tone":"x","fin":1}}',
                ],
                [
                    'sent' => PayloadVerdict::Accepted,
                    'omitted' => PayloadVerdict::Refused,
                    'sentButOwnCheckFails' => PayloadVerdict::Refused,
                ],
            ],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($shapes as $shape => [$properties, $payloads, $expected]) {
                yield $mode->value . ', ' . $shape => [$mode->value, $shape, $properties, $payloads, $expected];
            }
        }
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
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
