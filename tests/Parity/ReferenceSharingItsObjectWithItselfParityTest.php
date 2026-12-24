<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A reference with `unevaluatedProperties` beside it whose target reaches the reference again: `Fern:
 * {properties: {next: {$ref: Fern, unevaluatedProperties: false}}}`.
 *
 * Such a reference is a class of its own, holding its target's schema — and with it the property that holds
 * the reference. Each class built that property as one more class (`FernNext`, `FernNextNext`, …): the registry
 * never completed and the run ended when memory did, in every mode (5.3.12). Read in the class built for it,
 * or below it, the reference is that class now: directly, through two classes, below a map, a union branch, an
 * inline object and a list.
 *
 * Symfony and yii3 judged such a reference in its target's fold by the keyword alone, the target's keys
 * unevaluated: every key of `next` was refused.
 */
final class ReferenceSharingItsObjectWithItselfParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'direct: four levels' => ['{"fern":{"len":3,"next":{"len":4,"next":{"next":{"next":{"len":5}}}}}}', PayloadVerdict::Accepted],
        'direct: nine levels' => ['{"fern":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"len":5}}}}}}}}}}}', PayloadVerdict::Accepted],
        'direct: a bound broken at level nine' => ['{"fern":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"len":2}}}}}}}}}}}', PayloadVerdict::Refused],
        'direct: an undeclared key at level nine' => ['{"fern":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"next":{"spore":2}}}}}}}}}}}', PayloadVerdict::Refused],
        'direct: the component itself is open' => ['{"fern":{"spore":1,"next":{"len":3}}}', PayloadVerdict::Accepted],
        'direct: a bound broken at level four' => ['{"fern":{"next":{"next":{"next":{"next":{"len":2}}}}}}', PayloadVerdict::Refused],
        'direct: an undeclared key at level one' => ['{"fern":{"next":{"spore":1}}}', PayloadVerdict::Refused],
        'direct: an undeclared key at level four' => ['{"fern":{"next":{"next":{"next":{"next":{"len":3,"spore":1}}}}}}', PayloadVerdict::Refused],
        'two classes: three rounds' => ['{"moss":{"depth":3,"patch":{"tone":"grey","bed":{"depth":4,"patch":{"bed":{"patch":{"tone":"rust"}}}}}}}', PayloadVerdict::Accepted],
        'two classes: a bound broken in the third round' => ['{"moss":{"patch":{"bed":{"patch":{"bed":{"depth":2}}}}}}', PayloadVerdict::Refused],
        'two classes: a text too long in the third round' => ['{"moss":{"patch":{"bed":{"patch":{"bed":{"patch":{"tone":"crimson"}}}}}}}', PayloadVerdict::Refused],
        'two classes: an undeclared key in the second round' => ['{"moss":{"patch":{"bed":{"patch":{"tone":"grey","depth":3}}}}}', PayloadVerdict::Refused],
        'map value: four levels' => ['{"ivy":{"len":3,"shoots":{"a":{"shoots":{"b":{"shoots":{"c":{"shoots":{"d":{"len":3}}}}}}}}}}', PayloadVerdict::Accepted],
        'map value: a bound broken at level four' => ['{"ivy":{"shoots":{"a":{"shoots":{"b":{"shoots":{"c":{"shoots":{"d":{"len":2}}}}}}}}}}', PayloadVerdict::Refused],
        'map value: an undeclared key at level three' => ['{"ivy":{"shoots":{"a":{"shoots":{"b":{"shoots":{"c":{"spore":1}}}}}}}}', PayloadVerdict::Refused],
        'union branch: four levels' => ['{"kelp":{"len":3,"next":{"next":{"next":{"next":{"len":3,"next":"tip"}}}}}}', PayloadVerdict::Accepted],
        'union branch: a bound broken at level four' => ['{"kelp":{"next":{"next":{"next":{"next":{"len":2}}}}}}', PayloadVerdict::Refused],
        'union branch: an undeclared key at level three' => ['{"kelp":{"next":{"next":{"next":{"spore":1}}}}}', PayloadVerdict::Refused],
        'union branch: neither branch' => ['{"kelp":{"next":{"next":7}}}', PayloadVerdict::Refused],
        'inline object: four levels' => ['{"sedge":{"len":3,"tuft":{"inner":{"tuft":{"inner":{"tuft":{"inner":{"tuft":{"inner":{"len":3}}}}}}}}}}', PayloadVerdict::Accepted],
        'inline object: a bound broken at level four' => ['{"sedge":{"tuft":{"inner":{"tuft":{"inner":{"tuft":{"inner":{"tuft":{"inner":{"len":2}}}}}}}}}}', PayloadVerdict::Refused],
        'inline object: an undeclared key at level three' => ['{"sedge":{"tuft":{"inner":{"tuft":{"inner":{"tuft":{"inner":{"spore":1}}}}}}}}', PayloadVerdict::Refused],
        'list item: four levels' => ['{"reed":{"len":3,"stalks":[{"stalks":[{"stalks":[{"stalks":[{"len":3}]}]}]}]}}', PayloadVerdict::Accepted],
        'list item: a bound broken at level four' => ['{"reed":{"stalks":[{"stalks":[{"stalks":[{"stalks":[{"len":2}]}]}]}]}}', PayloadVerdict::Refused],
        'list item: an undeclared key at level three' => ['{"reed":{"stalks":[{"stalks":[{"stalks":[{"spore":1}]}]}]}}', PayloadVerdict::Refused],
        'list item or null: four levels' => ['{"rush":{"len":3,"stalks":[{"stalks":[{"stalks":[{"stalks":[{"len":3}]}]}]}]}}', PayloadVerdict::Accepted],
        'list item or null: a bound broken at level four' => ['{"rush":{"stalks":[{"stalks":[{"stalks":[{"stalks":[{"len":2}]}]}]}]}}', PayloadVerdict::Refused],
        'list item or null: an undeclared key at level three' => ['{"rush":{"stalks":[{"stalks":[{"stalks":[{"spore":1}]}]}]}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-reference-sharing-its-object-with-itself';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheReferenceBelowItsOwnClassIsThatClass(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'reference-sharing-its-object-with-itself');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        // One class per reference, however far the schema goes round.
        $listed = scandir($this->outputDirectory . '/' . $namespace);
        $this->assertIsArray($listed);
        $classes = array_values(array_filter(
            array: $listed,
            callback: static fn(string $file): bool => preg_match('/^(Fern|Moss|Lichen|Ivy|Kelp|Sedge|Reed|Rush)[A-Za-z0-9]*\.php$/', $file) === 1 && !str_ends_with($file, 'FormRequest.php'),
        ));
        $this->assertSame(
            [
                'Fern.php', 'FernNext.php',
                'Ivy.php', 'IvyShootsValue.php',
                'Kelp.php', 'KelpNext.php',
                'Lichen.php', 'LichenBed.php',
                'Moss.php', 'MossPatch.php',
                'Reed.php',
                'Rush.php', 'RushStalksItem.php',
                // Sedge's `tuft` met again inside SedgeTuftInner is the same inline object: SedgeTuft (5.4.0).
                'Sedge.php', 'SedgeTuft.php', 'SedgeTuftInner.php',
            ],
            $classes,
        );

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
            if (!in_array($generationMode, [GenerationMode::Symfony, GenerationMode::Yii3], true)) {
                continue;
            }
            // The recipe judges the body as sent, before the DTO is built, and must agree — and it alone refuses
            // an undeclared key: the serializer and the hydrator keep the keys a class declares and no other
            // (README.support-matrix).
            $problems = [$fqcn, 'validateOpenApiBody']($json);
            $this->assertIsArray($problems);
            if (($problems === []) !== ($verdict === PayloadVerdict::Accepted)) {
                $verdicts[$name] = ($problems === [] ? 'Accepted' : 'Refused') . ' by the recipe: ' . json_encode($problems);
            } elseif (str_contains($name, 'an undeclared key')) {
                $verdicts[$name] = PayloadVerdict::Refused->name . ': ' . json_encode($problems);
            }
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
    }

    /**
     * Three classes that each hold the other two: one class per class referred to, not one per way through them
     * — built per property, the Laravel modes wrote megabytes of rules for these three, and did not finish four.
     */
    #[DataProvider('modes')]
    public function testARoundThroughSeveralClassesBuildsOneClassPerTarget(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'reference-sharing-its-object-in-a-round');
        $ref = '#/components/schemas/';
        $names = ['Amber', 'Beige', 'Coral'];
        $schemas = ['Probe' => ['type' => 'object', 'properties' => ['amber' => ['$ref' => $ref . 'Amber']]]];
        foreach ($names as $name) {
            $properties = ['len' => ['type' => 'integer', 'minimum' => 3]];
            foreach (array_diff($names, [$name]) as $other) {
                $properties[strtolower($other)] = ['$ref' => $ref . $other, 'unevaluatedProperties' => false];
            }
            $schemas[$name] = ['type' => 'object', 'properties' => $properties];
        }
        // Each named where the document holds the reference first.
        $expected = ['Amber.php', 'AmberBeige.php', 'AmberCoral.php', 'Beige.php', 'BeigeAmber.php', 'Coral.php'];

        $fqcn = $this->generate(
            spec: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => ['/api/test/probe' => ['post' => [
                    'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => $ref . 'Probe']]]],
                    'responses' => ['204' => ['description' => 'none']],
                ]]],
                'components' => ['schemas' => $schemas],
            ],
            namespace: $namespace,
            mode: $mode,
        );
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $listed = scandir($this->outputDirectory . '/' . $namespace);
        $this->assertIsArray($listed);
        $this->assertSame($expected, array_values(array_filter(
            array: $listed,
            callback: static fn(string $file): bool => preg_match('/^(Amber|Beige|Coral)[A-Za-z]*\.php$/', $file) === 1 && !str_ends_with($file, 'FormRequest.php'),
        )));

        $context = self::SYMFONY_REQUEST_PAYLOAD_CONTEXT;
        $valid = '{"amber":{"beige":{"coral":{"amber":{"coral":{"beige":{"amber":{"len":3}}}}}}}}';
        $outcome = $this->payloadOutcome($generationMode, $fqcn, $valid, $context);
        $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $outcome->detail);
        $invalid = '{"amber":{"beige":{"coral":{"amber":{"coral":{"beige":{"amber":{"len":2}}}}}}}}';
        $this->assertSame(PayloadVerdict::Refused, $this->payloadOutcome($generationMode, $fqcn, $invalid, $context)->verdict);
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
        $len = ['type' => 'integer', 'minimum' => 3];
        $closed = static fn(string $name): array => ['$ref' => $ref . $name, 'unevaluatedProperties' => false];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/probe' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => $ref . 'Probe']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                'Fern' => ['type' => 'object', 'properties' => ['len' => $len, 'next' => $closed('Fern')]],
                // A round through two classes.
                'Moss' => ['type' => 'object', 'properties' => ['depth' => $len, 'patch' => $closed('Lichen')]],
                'Lichen' => ['type' => 'object', 'properties' => ['tone' => ['type' => 'string', 'maxLength' => 4], 'bed' => $closed('Moss')]],
                // Below a map, a union branch, an inline object and a list.
                'Ivy' => ['type' => 'object', 'properties' => ['len' => $len, 'shoots' => ['type' => 'object', 'additionalProperties' => $closed('Ivy')]]],
                'Kelp' => ['type' => 'object', 'properties' => ['len' => $len, 'next' => ['oneOf' => [$closed('Kelp'), ['type' => 'string']]]]],
                'Sedge' => ['type' => 'object', 'properties' => ['len' => $len, 'tuft' => ['type' => 'object', 'properties' => ['inner' => $closed('Sedge')]]]],
                'Reed' => ['type' => 'object', 'properties' => ['len' => $len, 'stalks' => ['type' => 'array', 'items' => $closed('Reed')]]],
                'Rush' => ['type' => 'object', 'properties' => ['len' => $len, 'stalks' => ['type' => 'array', 'items' => ['anyOf' => [$closed('Rush'), ['type' => 'null']]]]]],
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'fern' => ['$ref' => $ref . 'Fern'],
                        'moss' => ['$ref' => $ref . 'Moss'],
                        'ivy' => ['$ref' => $ref . 'Ivy'],
                        'kelp' => ['$ref' => $ref . 'Kelp'],
                        'sedge' => ['$ref' => $ref . 'Sedge'],
                        'reed' => ['$ref' => $ref . 'Reed'],
                        'rush' => ['$ref' => $ref . 'Rush'],
                    ],
                ],
            ]],
        ];
    }
}
