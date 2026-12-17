<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The Laravel modes build a union of classes by the member its fold matches, against `validated()`, which holds
 * `{}` and `[]` alike. Read so, `"x": []` matched `x: {$ref: Probe}` beside `$ref One` in a `oneOf`, the member
 * was refused as matching twice — though the validator, reading the raw body, had passed it as a list — and the
 * next member was built of the payload: `Two::__construct(): Argument #1 ($x) must be of type int, array given`
 * (5.3.8). The member is matched with every map an object and every `[]` a list as well, the body as sent.
 */
final class EmptyListPickingAUnionMemberParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'an empty list the self reference refuses' => ['{"f":{"b":[],"x":[]}}', PayloadVerdict::Accepted],
        'a number both members take' => ['{"f":{"x":5}}', PayloadVerdict::Accepted],
        'an empty object both oneOf branches take' => ['{"f":{"x":{}}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-empty-list-picking-a-union-member';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnEmptyListPicksTheMemberTheValidatorPassed(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'empty-list-picking-a-union-member');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
    }

    /**
     * Runtime and the modes that build a union of classes by its folds: symfony and yii3 read `[]` and `{}` as
     * one value (README.support-matrix, "an EMPTY JSON container").
     *
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $ref = '#/components/schemas/';

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Four' => ['type' => 'object', 'properties' => ['y' => ['enum' => [1, 'one', null]]], 'minProperties' => 1],
                'One' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                'Two' => ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'integer']]],
                'Probe' => [
                    'type' => 'object',
                    'properties' => ['f' => ['anyOf' => [
                        ['allOf' => [
                            ['$ref' => $ref . 'Four'],
                            [
                                'anyOf' => [['oneOf' => [
                                    ['properties' => ['x' => ['$ref' => $ref . 'Probe']]],
                                    ['$ref' => $ref . 'One'],
                                ]]],
                                'then' => ['properties' => new stdClass()],
                            ],
                        ]],
                        ['$ref' => $ref . 'Two'],
                    ]]],
                ],
            ]],
        ];
    }
}
