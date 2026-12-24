<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\TestCase;

/**
 * Loose spellings 5.3.15 generated and the 5.4 diagnostics first refused: a blank (YAML `key:`) annotation or
 * shaping keyword, a number as a `description` or `title`, the strings `'true'` / `'false'` as a flag, YAML's
 * unquoted `type: null`, a blank property, Swagger 2's `discriminator: k`, a `$ref` with a trailing space and
 * a `$ref` into an extension of `components`. Each is read — with a warning — and every mode judges the
 * payloads alike, by the reading the warning names (laravel-data: generated).
 */
final class LooseSpellingParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /**
     * @var array<string, bool>
     */
    private const array PAYLOADS = [
        '{}' => true,
        '{"n":null}' => true,
        '{"n":"a"}' => true,
        '{"nf":null}' => false,
        '{"t":null}' => true,
        '{"t":1}' => false,
        '{"blank":[1,"a"]}' => true,
        '{"d":"x"}' => true,
        '{"d":1}' => false,
        '{"items":[1,"a"]}' => true,
        '{"items":"a"}' => false,
        '{"x":{"a":1}}' => true,
        '{"x":{"a":"s"}}' => false,
        '{"sp":3}' => true,
        '{"sp":"a"}' => false,
        '{"ao":{"any":1}}' => true,
        '{"u":{"k":"x","a":1}}' => true,
        '{"u":{"k":"x","a":"s"}}' => false,
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-loose-spelling';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    public function testEveryModeReadsALooseSpellingAlike(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $fqcn = $this->generate(spec: self::spec(), namespace: 'LooseSpelling' . $mode->tag(), mode: $mode->value);
            // laravel-data needs a booted application to judge a payload: generated, and its class loads.
            if ($mode === GenerationMode::LaravelData) {
                $this->assertTrue(class_exists($fqcn), $fqcn);

                continue;
            }
            foreach (self::PAYLOADS as $json => $accepted) {
                $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                $this->assertSame($accepted, $outcome->isAccepted(), $mode->value . ' ' . $json . ' ' . $outcome->detail);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/widgets' => [
                    'post' => [
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]],
                        ],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'x-schemas' => [
                    'Tile' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]],
                ],
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'description' => null,
                        'title' => 2.0,
                        'required' => null,
                        'properties' => [
                            'n' => ['type' => 'string', 'nullable' => 'true'],
                            'nf' => ['type' => 'string', 'nullable' => 'false', 'readOnly' => 'false'],
                            't' => ['type' => null],
                            'blank' => null,
                            'd' => ['type' => 'string', 'description' => 404, 'format' => null, 'deprecated' => 'true'],
                            'items' => ['type' => 'array', 'items' => null],
                            'x' => ['$ref' => '#/components/x-schemas/Tile'],
                            'sp' => ['$ref' => '#/components/schemas/Side '],
                            'ao' => ['anyOf' => null],
                            'u' => ['$ref' => '#/components/schemas/Shape'],
                        ],
                    ],
                    'Side' => ['type' => 'integer'],
                    'Shape' => [
                        'oneOf' => [['$ref' => '#/components/schemas/Square'], ['$ref' => '#/components/schemas/Circle']],
                        'discriminator' => 'k',
                    ],
                    'Square' => [
                        'type' => 'object',
                        'required' => ['k', 'a'],
                        'properties' => ['k' => ['type' => 'string'], 'a' => ['type' => 'integer']],
                        'additionalProperties' => false,
                    ],
                    'Circle' => [
                        'type' => 'object',
                        'required' => ['k', 'r'],
                        'properties' => ['k' => ['type' => 'string'], 'r' => ['type' => 'integer']],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];
    }

    private function deleteRecursively(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->deleteRecursively($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
