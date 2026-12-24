<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Target;

use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Command\Target\Version;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadOutcome;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadVerdict;
use OpenapiPhpDtoGenerator\Tests\Parity\RunsPayloadsThroughModes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `--php=8.4` writes shorter syntax — `new Foo($x)->bar()`, `array_any()` — and nothing else: the same
 * payload gets the same verdict, the same message and the same DTO from the 8.3 and the 8.4 output of
 * every mode. The spec reaches every rewritten construct, which the test checks first, so a construct that
 * stops being emitted here cannot leave the comparison silently empty.
 */
final class Php84SyntaxParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /**
     * Each payload's verdict, the same in both profiles.
     *
     * @var array<string, bool>
     */
    private const array PAYLOADS = [
        '{"shade":"red"}' => true,
        '{"shade":"blue"}' => false,
        '{"shade":3,"code":"ab"}' => true,
        '{"shade":-1}' => false,
        '{"shade":"red","code":"a"}' => false,
        '{"shade":"red","code":12}' => true,
        '{"shade":"red","code":true}' => false,
        '{"shade":"red","bag":{"a":1}}' => true,
        '{"shade":"red","bag":[1,2]}' => true,
        '{"shade":"red","bag":["x"]}' => false,
        '{"shade":"red","tag":"forbidden"}' => false,
        '{"shade":"red","tag":"plain","first_name":"Al"}' => true,
        '{"shade":"green","first_name":null,"nested":{"x":1}}' => true,
        '{"shade":"red","nested":{"x":"1"}}' => false,
        '{}' => false,
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-php84-syntax-parity';
        // The emitted code is read as a whole, traits included.
        $this->traitsBesideTheDtos = true;
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modeProvider')]
    public function testThePhp84OutputBehavesLikeThePhp83Output(GenerationMode $mode): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('The 8.4 output needs PHP 8.4; this suite runs on ' . PHP_VERSION . '.');
        }
        // Namespaces of one length, so a message or a dump that names a class differs only in the name.
        $php83 = $this->generate(spec: self::spec(), namespace: 'Syntax83' . $mode->tag(), mode: $mode->value);
        $php84 = $this->generate(
            spec: self::spec(),
            namespace: 'Syntax84' . $mode->tag(),
            mode: $mode->value,
            profileTarget: new Target(mode: $mode->value, php: Version::fromString('8.4'), framework: null),
        );
        if ($mode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $emitted = '';
        foreach (glob($this->outputDirectory . '/Syntax84' . $mode->tag() . '/*.php') ?: [] as $file) {
            $emitted .= (string)file_get_contents($file);
        }
        // Three predicates are the interpreter's own (a fourth, the keyword presence test, is written inline since
        // 5.4.0); the enum and type checks are copied from the runtime's `DtoSchemaKeywords` since 5.0, as the
        // runtime writes them.
        $this->assertGreaterThanOrEqual(3, substr_count($emitted, 'array_any('), 'every interpreter predicate is rewritten');
        if ($mode === GenerationMode::Yii3 || $mode === GenerationMode::LaravelData) {
            $this->assertMatchesRegularExpression('/[^(]new \w+\([^)]*\)->\w+\(/', $emitted, 'an instantiation is dereferenced directly');
        }

        foreach (self::PAYLOADS as $json => $accepted) {
            $before = $this->payloadOutcome($mode, $php83, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $after = $this->payloadOutcome($mode, $php84, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);

            $this->assertSame($accepted, $before->isAccepted(), '8.3 ' . $json . ': ' . $before->detail);
            $this->assertNotSame(PayloadVerdict::Crashed, $after->verdict, '8.4 ' . $json . ': ' . $after->detail);
            $this->assertSame(
                expected: self::comparable(outcome: $before, namespace: 'Syntax83' . $mode->tag()),
                actual: self::comparable(outcome: $after, namespace: 'Syntax84' . $mode->tag()),
                message: $json,
            );
        }
    }

    /**
     * @return array<string, array{GenerationMode}>
     */
    public static function modeProvider(): array
    {
        $provided = [];
        foreach (GenerationMode::cases() as $mode) {
            if ($mode !== GenerationMode::Runtime) {
                $provided[$mode->value] = [$mode];
            }
        }

        return $provided;
    }

    /**
     * @return array{verdict: string, stage: string, detail: string, encoded: string|null, dto: string}
     */
    private static function comparable(PayloadOutcome $outcome, string $namespace): array
    {
        $neutral = static fn(string $text): string => str_replace($namespace, 'Generated', $text);

        return [
            'verdict' => $outcome->verdict->name,
            'stage' => $outcome->stage,
            'detail' => $neutral($outcome->detail),
            'encoded' => $outcome->encoded === null ? null : $neutral($outcome->encoded),
            'dto' => $neutral(print_r($outcome->dto, true)),
        ];
    }

    /**
     * Every construct the 8.4 syntax rewrites: an enum and an integer bound inside a union branch, a type
     * list with a string keyword, a list beside an object branch, an enum under `not`, a wire name that
     * is not the property name, and an optional nullable property.
     *
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'syntax', 'version' => '1'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['shade'],
                        'properties' => [
                            'shade' => ['anyOf' => [['type' => 'string', 'enum' => ['red', 'green']], ['type' => 'integer', 'minimum' => 0]]],
                            'code' => ['type' => ['string', 'integer'], 'minLength' => 2],
                            'bag' => [
                                'oneOf' => [
                                    ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']],
                                    ['type' => 'array', 'items' => ['type' => 'integer']],
                                ],
                            ],
                            'tag' => ['type' => 'string', 'not' => ['enum' => ['forbidden']]],
                            'first_name' => ['type' => ['string', 'null']],
                            'nested' => ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]],
                        ],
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
