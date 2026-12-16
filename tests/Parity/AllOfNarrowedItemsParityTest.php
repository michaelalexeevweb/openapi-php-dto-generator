<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An `allOf` branch that restates a property with a narrower item class — `items: WidgetRead` over the
 * parent's `items: Widget`, where `WidgetRead` is `allOf: [Widget, {required: [tint]}]` — narrows it: every
 * WidgetRead is a Widget. Before 5.3.4 the four framework modes stopped generation with "Property merge
 * conflict … array<Widget> vs array<WidgetRead>", and nothing was written; 2.x took the narrower type.
 */
final class AllOfNarrowedItemsParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'items of the narrower class' => ['{"items":[{"name":"a","tint":"red"}]}', PayloadVerdict::Accepted],
        'an item the narrower class refuses' => ['{"items":[{"name":"a"}]}', PayloadVerdict::Refused],
        'an item of the wrong type' => ['{"items":[{"name":"a","tint":5}]}', PayloadVerdict::Refused],
        'no items' => ['{"items":[]}', PayloadVerdict::Accepted],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-allof-narrowed-items';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheNarrowerItemClassIsTheOneJudged(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor($generationMode, 'allof-narrowed'), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Crashed ? ': ' . $outcome->detail : '');
            $expected[$name] = $verdict->name;
        }

        $this->assertSame($expected, $verdicts);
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
     * Two item classes neither includes: no item is both, so the list can only be empty — generated in every
     * mode as a slot judged by both declarations (5.3.4; a "merge conflict" that stopped generation before).
     */
    #[DataProvider('modes')]
    public function testUnrelatedItemClassesLeaveOnlyTheEmptyList(string $mode): void
    {
        $spec = self::spec();
        $spec['components']['schemas']['WidgetRead'] = ['type' => 'object', 'required' => ['tint'], 'properties' => ['tint' => ['type' => 'integer']]];
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(spec: $spec, namespace: $this->namespaceFor($generationMode, 'allof-unrelated'), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        foreach (['{"items":[]}', '{"items":[{"name":"a","tint":"red"}]}', '{"items":[{"tint":5}]}'] as $json) {
            $verdicts[$json] = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict->name;
        }

        $this->assertSame(
            ['{"items":[]}' => 'Accepted', '{"items":[{"name":"a","tint":"red"}]}' => 'Refused', '{"items":[{"tint":5}]}' => 'Refused'],
            $verdicts,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Shelf' => [
                    'type' => 'object',
                    'required' => ['items'],
                    'properties' => ['items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Widget']]],
                ],
                'Probe' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Shelf'],
                    [
                        'type' => 'object',
                        'required' => ['items'],
                        'properties' => ['items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/WidgetRead']]],
                    ],
                ]],
                'Widget' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'tint' => ['type' => 'string']]],
                'WidgetRead' => ['allOf' => [['$ref' => '#/components/schemas/Widget'], ['required' => ['tint']]]],
            ]],
        ];
    }
}
