<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Target;

use Closure;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Command\Target\Version;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadOutcome;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadVerdict;
use OpenapiPhpDtoGenerator\Tests\Parity\RunsPayloadsThroughModes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * `--php=8.5` writes shorter syntax — `clone($this, [...])`, `array_last()` — and marks the methods that
 * return a changed copy `#[NoDiscard]`, and nothing else: the same payload gets the same verdict, the same
 * message and the same DTO from the 8.3 and the 8.5 output of every mode it touches, and a copy method
 * returns the same copy. Dropping that copy warns on the 8.5 output only. The spec reaches every rewritten
 * construct, which the test checks first, so a construct that stops being emitted here cannot leave the
 * comparison silently empty.
 */
final class Php85SyntaxParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /**
     * Each payload's verdict, the same in both profiles; null where the modes disagree among themselves
     * (only the 8.3 / 8.5 agreement is the point): an undeclared key, and a JSON array for an object,
     * which yii3's hydrator takes (README.yii3).
     *
     * @var array<string, bool|null>
     */
    private const array PAYLOADS = [
        '{"shade":"red"}' => true,
        '{"shade":"ab"}' => false,
        '{"shade":"red","rank":2,"note":null}' => true,
        '{"shade":"red","note":"plain"}' => true,
        '{"shade":"red","extra":5}' => null,
        '{"shade":"red","extra":"x"}' => null,
        '{"shade":"red","bag":{"a":1}}' => true,
        '{"shade":"red","bag":[1,2]}' => true,
        '{"shade":"red","bag":["x"]}' => false,
        '{"shade":"red","bag":{"a":"1"}}' => false,
        '{"shade":"red","nested":{"inner":{"x":1}}}' => true,
        '{"shade":"red","nested":{"inner":[]}}' => null,
        '{"shade":"red","nested":{"inner":[1]}}' => null,
        '{"shade":"red","nested":{"inner":{"x":"1"}}}' => false,
        '{}' => false,
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-php85-syntax-parity';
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
    public function testThePhp85OutputBehavesLikeThePhp83Output(GenerationMode $mode): void
    {
        if (PHP_VERSION_ID < 80500) {
            self::markTestSkipped('The 8.5 output needs PHP 8.5; this suite runs on ' . PHP_VERSION . '.');
        }
        // Namespaces of one length, so a message or a dump that names a class differs only in the name.
        $php83 = $this->generate(spec: self::spec(), namespace: 'Lower85' . $mode->tag(), mode: $mode->value);
        $php85 = $this->generate(
            spec: self::spec(),
            namespace: 'Upper85' . $mode->tag(),
            mode: $mode->value,
            profileTarget: new Target(mode: $mode->value, php: Version::fromString('8.5'), framework: null),
        );
        if ($mode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $emitted = $this->emitted('Upper85' . $mode->tag());
        $this->assertSame(0, substr_count($this->emitted('Lower85' . $mode->tag()), 'NoDiscard'), 'the 8.3 output carries no attribute');
        if ($mode === GenerationMode::Laravel || $mode === GenerationMode::LaravelData) {
            // Emitted only by a class the wire schema does not judge (5.0): wherever the 8.3 output reads the last
            // segment by its key, the 8.5 output reads it with array_last(), and imports it.
            $lastByKey = substr_count($this->emitted('Lower85' . $mode->tag()), '$segments[array_key_last($segments)]');
            $this->assertSame($lastByKey, substr_count($emitted, 'array_last($segments)'), 'the last segment is read with array_last()');
            $this->assertSame($lastByKey > 0, str_contains($emitted, 'use function array_last;'), 'array_last() is imported where it is read');
        }
        if ($mode === GenerationMode::Laravel || $mode === GenerationMode::Runtime) {
            $this->assertMatchesRegularExpression('/return clone\(\$this, \[\'\w+\' => /', $emitted, 'the copy is cloned with its change');
        }
        if ($mode !== GenerationMode::LaravelData) {
            $this->assertStringContainsString("\nuse NoDiscard;\n", $emitted, 'the attribute is imported');
            $this->assertStringContainsString("    #[NoDiscard]\n    public function with", $emitted, 'a copy method carries it');
            $this->assertStringNotContainsString('#[\NoDiscard]', $emitted, 'never written fully qualified');
        }

        foreach (self::PAYLOADS as $json => $accepted) {
            $before = $this->payloadOutcome($mode, $php83, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $after = $this->payloadOutcome($mode, $php85, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);

            if ($accepted !== null) {
                $this->assertSame($accepted, $before->isAccepted(), '8.3 ' . $json . ': ' . $before->detail);
            }
            $this->assertNotSame(PayloadVerdict::Crashed, $before->verdict, '8.3 ' . $json . ': ' . $before->detail);
            $this->assertNotSame(PayloadVerdict::Crashed, $after->verdict, '8.5 ' . $json . ': ' . $after->detail);
            $this->assertSame(
                expected: self::comparable(outcome: $before, namespace: 'Lower85' . $mode->tag()),
                actual: self::comparable(outcome: $after, namespace: 'Upper85' . $mode->tag()),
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
            if ($mode !== GenerationMode::Symfony) {
                $provided[$mode->value] = [$mode];
            }
        }

        return $provided;
    }

    /**
     * A copy method returns the same copy from both outputs, and leaves the DTO it is called on alone.
     * Its result dropped, the 8.5 output warns — once, naming the method — and the 8.3 output does not;
     * its result used, neither warns.
     */
    #[DataProvider('copyMethodProvider')]
    public function testACopyMethodWarnsOnlyWhenItsResultIsDropped(GenerationMode $mode, string $method): void
    {
        if (PHP_VERSION_ID < 80500) {
            self::markTestSkipped('#[NoDiscard] is enforced from PHP 8.5; this suite runs on ' . PHP_VERSION . '.');
        }
        $php83 = $this->generate(spec: self::spec(), namespace: 'Copy83' . $mode->tag(), mode: $mode->value);
        $php85 = $this->generate(
            spec: self::spec(),
            namespace: 'Copy85' . $mode->tag(),
            mode: $mode->value,
            profileTarget: new Target(mode: $mode->value, php: Version::fromString('8.5'), framework: null),
        );

        $copies = [];
        foreach (['8.3' => $php83, '8.5' => $php85] as $profile => $fqcn) {
            $dto = self::built(mode: $mode, fqcn: $fqcn);
            $original = self::dump(mode: $mode, dto: $dto);
            $call = self::copyCall(method: $method);

            $dropped = self::warningsOf(static function () use ($dto, $call): void {
                $call($dto, false);
            });
            $kept = null;
            $used = self::warningsOf(static function () use ($dto, $call, &$kept): void {
                $kept = $call($dto, true);
            });

            $this->assertSame([], $used, $profile . ': a used result warns about nothing');
            if ($profile === '8.5') {
                $this->assertCount(1, $dropped, '8.5: a dropped result warns');
                $this->assertStringContainsString('::' . $method . '()', $dropped[0]);
            } else {
                $this->assertSame([], $dropped, '8.3: no attribute, no warning');
            }
            $this->assertIsObject($kept);
            $this->assertNotSame($dto, $kept, $profile . ': a copy');
            $this->assertSame($original, self::dump(mode: $mode, dto: $dto), $profile . ': the original is unchanged');
            $copies[$profile] = self::dump(mode: $mode, dto: $kept);
        }

        $this->assertNotSame($copies['8.3'], self::dump(mode: $mode, dto: self::built(mode: $mode, fqcn: $php83)), 'the copy differs');
        $this->assertSame($copies['8.3'], $copies['8.5']);
    }

    /**
     * @return array<string, array{GenerationMode, string}>
     */
    public static function copyMethodProvider(): array
    {
        return [
            'runtime withUndeclaredProperties' => [GenerationMode::Runtime, 'withUndeclaredProperties'],
            'laravel withProvided' => [GenerationMode::Laravel, 'withProvided'],
            'yii3 withProvided' => [GenerationMode::Yii3, 'withProvided'],
            'yii3 withoutProperty' => [GenerationMode::Yii3, 'withoutProperty'],
        ];
    }

    /**
     * A generator older than the target's syntax writes the same files: on 8.3 or 8.4 its own parser
     * refuses `clone($this, [...])`, so it cannot check them, but it must not refuse them either. Runs
     * on every PHP; below 8.5 it is the case that was a "not valid PHP" error.
     */
    public function testAGeneratorBelow85WritesThe85Output(): void
    {
        // Not loaded: below 8.5 the class does not compile, which is the point.
        $generator = new GenerateDtoCommand();
        $generator->useTarget(new Target(mode: GenerationMode::Laravel->value, php: Version::fromString('8.5'), framework: null));
        $generator->generateFromArray(self::spec(), $this->outputDirectory . '/Older85', 'Older85', GenerationMode::Laravel->value);

        $this->assertStringContainsString("return clone(\$this, ['providedOpenApiKeys' => ", $this->emitted('Older85'));
    }

    /**
     * symfony has neither a copy method nor a construct 8.5 shortens: its 8.5 output is its 8.4 output.
     */
    public function testSymfonyIsUntouchedAbove84(): void
    {
        $outputs = [];
        foreach (['8.4', '8.5'] as $version) {
            $namespace = 'Sf' . str_replace('.', '', $version);
            $this->generate(
                spec: self::spec(),
                namespace: $namespace,
                mode: GenerationMode::Symfony->value,
                profileTarget: new Target(mode: GenerationMode::Symfony->value, php: Version::fromString($version), framework: null),
            );
            $outputs[$version] = str_replace($namespace, 'Generated', $this->emitted($namespace));
        }

        $this->assertNotSame('', $outputs['8.5']);
        $this->assertSame($outputs['8.4'], $outputs['8.5']);
    }

    /**
     * The call under test, its result dropped as a statement of its own or returned. Spelled out per
     * method: `#[NoDiscard]` judges the call site, so the drop must be a plain statement.
     *
     * @return Closure(object, bool): mixed
     */
    private static function copyCall(string $method): Closure
    {
        return match ($method) {
            'withUndeclaredProperties' => static function (object $dto, bool $use): mixed {
                if ($use) {
                    return $dto->withUndeclaredProperties(['more' => 7]);
                }
                $dto->withUndeclaredProperties(['more' => 7]);

                return null;
            },
            'withProvided' => static function (object $dto, bool $use): mixed {
                if ($use) {
                    return $dto->withProvided('note');
                }
                $dto->withProvided('note');

                return null;
            },
            'withoutProperty' => static function (object $dto, bool $use): mixed {
                if ($use) {
                    return $dto->withoutProperty('rank');
                }
                $dto->withoutProperty('rank');

                return null;
            },
        };
    }

    /**
     * A DTO as an application has one: deserialized from a request (runtime), built from validated data
     * (laravel) or by `create()` (yii3).
     *
     * @param class-string $fqcn
     */
    private static function built(GenerationMode $mode, string $fqcn): object
    {
        return match ($mode) {
            GenerationMode::Runtime => (new DtoDeserializer())->deserialize(
                request: Request::create(
                    uri: '/',
                    method: 'POST',
                    server: ['CONTENT_TYPE' => 'application/json'],
                    content: '{"shade":"red","extra":5}',
                ),
                dtoClass: $fqcn,
            ),
            GenerationMode::Laravel => call_user_func([$fqcn, 'fromValidated'], ['shade' => 'red']),
            GenerationMode::Yii3 => call_user_func([$fqcn, 'create'], shade: 'red', rank: 3),
            default => self::fail('No copy method in ' . $mode->value . ' mode.'),
        };
    }

    private static function dump(GenerationMode $mode, object $dto): string
    {
        $data = $mode === GenerationMode::Yii3 ? $dto->getData() : $dto->toArray();

        return (string)json_encode($data, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private static function warningsOf(Closure $work): array
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $work();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }

    private function emitted(string $namespace): string
    {
        $emitted = '';
        foreach (glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [] as $file) {
            $emitted .= (string)file_get_contents($file);
        }

        return $emitted;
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
     * Every construct the 8.5 output changes: optional properties a copy method reports as provided or
     * drops, undeclared properties a runtime DTO keeps, and a union with an object branch whose JSON shape
     * the laravel interpreter reads off the raw body.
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
                        'additionalProperties' => ['type' => 'integer'],
                        'properties' => [
                            'shade' => ['type' => 'string', 'minLength' => 3],
                            'rank' => ['type' => 'integer', 'default' => 1],
                            'note' => ['type' => ['string', 'null']],
                            'bag' => [
                                'oneOf' => [
                                    ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']],
                                    ['type' => 'array', 'items' => ['type' => 'integer']],
                                ],
                            ],
                            'nested' => [
                                'type' => 'object',
                                'properties' => [
                                    'inner' => ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]],
                                ],
                            ],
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
