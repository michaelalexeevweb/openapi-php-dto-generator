<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A union branch of classes whose rules sit six `$ref`s down or deeper: every mode judges them, and none warns of a
 * chain cut off. yii3 warned that the 5-hop inline limit left the component unchecked, while it pointed the reference
 * at the class's fold and judged it all the same — and symfony, laravel and laravel-data said nothing (5.4.0).
 */
final class DeepUnionBranchParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        LaravelDataContainer::boot();
        $this->outputDirectory = __DIR__ . '/output-deep-union-branch';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('chains')]
    public function testEveryModeJudgesTheRulesAtTheEndOfTheChain(int $extraHops): void
    {
        $spec = self::spec($extraHops);
        $generated = [];
        foreach (GenerationMode::cases() as $mode) {
            $generated[$mode->value] = $this->generate(spec: $spec, namespace: 'DeepUnionBranch' . $extraHops . $mode->tag(), mode: $mode->value);
        }
        $cases = [
            'valid' => [['id' => 1, 'key' => 'alpha'], true],
            'bad enum' => [['id' => 1, 'key' => 'gamma'], false],
            'missing id' => [['key' => 'beta'], false],
            'id not an integer' => [['id' => 'x', 'key' => 'beta'], false],
        ];
        foreach ($cases as $case => [$contactType, $accepted]) {
            $json = (string)json_encode(['payload' => self::payload($extraHops, $contactType)]);
            foreach (GenerationMode::cases() as $mode) {
                $outcome = $this->payloadOutcome($mode, $generated[$mode->value], $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                $this->assertSame($accepted, $outcome->isAccepted(), sprintf('%s, %d extra hops, %s: %s', $mode->value, $extraHops, $case, $outcome->detail));
            }
        }
        // The other branch still takes what it describes.
        foreach (GenerationMode::cases() as $mode) {
            $outcome = $this->payloadOutcome($mode, $generated[$mode->value], '{"payload":3}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertTrue($outcome->isAccepted(), sprintf('%s, %d extra hops, other branch: %s', $mode->value, $extraHops, $outcome->detail));
        }
    }

    #[DataProvider('chains')]
    public function testNoModeWarnsOfAChainItJudges(int $extraHops): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $target = $this->outputDirectory . '/warnings-' . $extraHops . '-' . $mode->tag();
            mkdir($target, 0o755, true);
            $generator = new GenerateDtoCommand();
            $generator->generateFromArray(self::spec($extraHops), $target, 'DeepUnionBranchWarnings' . $extraHops . $mode->tag(), $mode->value);
            $ceilingWarnings = array_filter($generator->getGenerationWarnings(), static fn(string $warning): bool => str_contains($warning, 'inline limit'));
            $this->assertSame([], array_values($ceilingWarnings), $mode->value);
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function chains(): iterable
    {
        yield 'six hops' => [0];
        yield 'nine hops' => [3];
    }

    /**
     * `Probe.payload: anyOf [ViewA, integer]`; ViewA = allOf [Base, {items: [Item]}]; Item.followUp = nullable allOf
     * [FollowUp]; FollowUp.owner → (Hop1.next → …) → Person; Person.contacts: [Granted]; Granted.contactType →
     * ContactType, the object whose rules are checked.
     *
     * @return array<string, mixed>
     */
    private static function spec(int $extraHops): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $schemas = [
            // The other branch a scalar: symfony builds the member of a union of classes it tries first (support matrix).
            'Probe' => ['type' => 'object', 'properties' => ['payload' => ['anyOf' => [$ref('ViewA'), ['type' => 'integer']]]]],
            'Base' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            'ViewA' => ['allOf' => [$ref('Base'), ['type' => 'object', 'required' => ['items'], 'properties' => ['items' => ['type' => 'array', 'items' => $ref('Item')]]]]],
            'Item' => ['type' => 'object', 'properties' => ['followUp' => ['nullable' => true, 'allOf' => [$ref('FollowUp')]]]],
            'FollowUp' => ['type' => 'object', 'properties' => ['owner' => $ref($extraHops === 0 ? 'Person' : 'Hop1')]],
            'Person' => ['type' => 'object', 'properties' => ['contacts' => ['type' => 'array', 'items' => $ref('Granted')]]],
            'Granted' => ['type' => 'object', 'required' => ['contactType'], 'properties' => ['contactType' => $ref('ContactType')]],
            'ContactType' => [
                'type' => 'object',
                'required' => ['id', 'key'],
                'properties' => ['id' => ['type' => 'integer'], 'key' => ['type' => 'string', 'enum' => ['alpha', 'beta']]],
            ],
        ];
        for ($hop = 1; $hop <= $extraHops; $hop++) {
            $schemas['Hop' . $hop] = ['type' => 'object', 'properties' => ['next' => $ref($hop === $extraHops ? 'Person' : 'Hop' . ($hop + 1))]];
        }

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/deep-union-branch' => [
                    'post' => [
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Probe')]]],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => ['schemas' => $schemas],
        ];
    }

    /**
     * @param array<string, mixed> $contactType
     * @return array<string, mixed>
     */
    private static function payload(int $extraHops, array $contactType): array
    {
        $owner = ['contacts' => [['contactType' => $contactType]]];
        for ($hop = $extraHops; $hop >= 1; $hop--) {
            $owner = ['next' => $owner];
        }

        return ['name' => 'n', 'items' => [['followUp' => ['owner' => $owner]]]];
    }
}
