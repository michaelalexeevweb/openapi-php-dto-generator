<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A union inside an `allOf` member whose branch names a class that reaches itself: `allOf: [{anyOf: [{$ref:
 * Branch}], minProperties: 1}, {$ref: Leaf}]`, `Branch` holding a `Branch`.
 *
 * The value is built as the class the `allOf` makes, never as `Branch`. Symfony writes any other class out in
 * such a branch; a class that reaches itself is folded instead, and was left as "is that class" — which no built
 * value is, so every payload was refused as matching no branch, as a property and as a list item alike (5.3.12).
 * The branch re-enters the class's fold now, which judges the built object by its payload view. A union component
 * that reaches itself (`Vine`) the same: no built value is that interface either.
 */
final class RecursiveClassBranchInsideAllOfParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'anyOf: the branch matches' => ['{"shade":{"colour":"green"}}', PayloadVerdict::Accepted],
        'anyOf: the branch matches one level down' => ['{"shade":{"colour":"green","twig":{"colour":"amber"}}}', PayloadVerdict::Accepted],
        'anyOf: no branch matches' => ['{"shade":{"size":1}}', PayloadVerdict::Refused],
        'anyOf: the other allOf member refuses' => ['{"shade":{"colour":"mauve"}}', PayloadVerdict::Refused],
        'oneOf: the class branch alone' => ['{"tint":{"colour":"green"}}', PayloadVerdict::Accepted],
        'oneOf: the inline branch alone' => ['{"tint":{"size":1}}', PayloadVerdict::Accepted],
        'oneOf: both branches' => ['{"tint":{"colour":"green","size":1}}', PayloadVerdict::Refused],
        'oneOf: no branch' => ['{"tint":{}}', PayloadVerdict::Refused],
        'anyOf item: the branch matches' => ['{"shades":[{"colour":"green"}]}', PayloadVerdict::Accepted],
        'anyOf item: no branch matches' => ['{"shades":[{"colour":"green"},{"size":1}]}', PayloadVerdict::Refused],
        'oneOf item: one branch each' => ['{"tints":[{"colour":"amber"},{"size":2}]}', PayloadVerdict::Accepted],
        'oneOf item: both branches' => ['{"tints":[{"colour":"green","size":1}]}', PayloadVerdict::Refused],
        'oneOf item: no branch' => ['{"tints":[{}]}', PayloadVerdict::Refused],
        'union component: a member matches' => ['{"hue":{"colour":"green"}}', PayloadVerdict::Accepted],
        'union component: no member matches' => ['{"hue":{"colour":"amber"}}', PayloadVerdict::Refused],
        'union component: a key the closed member refuses' => ['{"hue":{"colour":"green","size":1}}', PayloadVerdict::Refused],
        'union component item: a member matches' => ['{"hues":[{"colour":"green"}]}', PayloadVerdict::Accepted],
        'union component item: no member matches' => ['{"hues":[{"colour":"green"},{"colour":"amber"}]}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-recursive-class-branch-inside-all-of';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheBranchJudgesTheValueTheAllOfBuilds(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'recursive-class-branch-inside-all-of');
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
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $ref = '#/components/schemas/';
        // With a keyword beside the union: a member holding the union alone was judged right before as well.
        $shade = ['allOf' => [['anyOf' => [['$ref' => $ref . 'Branch']], 'minProperties' => 1], ['$ref' => $ref . 'Leaf']]];
        $tint = ['allOf' => [
            ['oneOf' => [['$ref' => $ref . 'Branch'], ['type' => 'object', 'required' => ['size']]], 'minProperties' => 1],
            ['$ref' => $ref . 'Leaf'],
        ]];
        $hue = ['allOf' => [['anyOf' => [['$ref' => $ref . 'Vine']], 'minProperties' => 1], ['$ref' => $ref . 'Leaf']]];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/probe' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => $ref . 'Probe']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                'Branch' => ['type' => 'object', 'required' => ['colour'], 'properties' => ['colour' => ['type' => 'string'], 'twig' => ['$ref' => $ref . 'Branch']]],
                // A union component that reaches itself: "is that interface" is as untrue of the built value.
                'Vine' => ['oneOf' => [
                    ['type' => 'object', 'required' => ['stem'], 'properties' => ['stem' => ['$ref' => $ref . 'Vine']]],
                    ['type' => 'object', 'properties' => ['colour' => ['enum' => ['green']]], 'additionalProperties' => false],
                ]],
                'Leaf' => ['type' => 'object', 'properties' => ['colour' => ['enum' => ['green', 'amber']], 'size' => ['type' => 'integer']]],
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'shade' => $shade,
                        'tint' => $tint,
                        'shades' => ['type' => 'array', 'items' => $shade],
                        'tints' => ['type' => 'array', 'items' => $tint],
                        'hue' => $hue,
                        'hues' => ['type' => 'array', 'items' => $hue],
                    ],
                ],
            ]],
        ];
    }
}
