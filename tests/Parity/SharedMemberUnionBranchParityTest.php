<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminated union whose members a second discriminated union maps too, written as one branch of a union
 * beside a scalar: `either: {oneOf: [$ref Den, {type: integer}]}`, `Den` and `Lair` both mapping `Lynx` and
 * `Otter`. The branch is spelled inline (a member has two bases), so the property is typed `Lynx|Otter|int`.
 *
 * Laravel built such an object as the first member whose schema took it, not the member its tag names:
 * `{"kind":"otter","dive":1}` became a `Lynx` (which does not close its object), and `dive` was lost — written
 * back `{"kind":"otter"}` (5.4.0). The tag dispatch the validation reads the branch as had dropped the
 * discriminator the hydrator needs. Runtime, the oracle, builds the member the tag names. laravel-data refuses
 * the document at generation — a class has one parent, and a member of two morph bases has none to share
 * (README.laravel-data, `PartialMappingSharedMembersParityTest`).
 *
 * With no `mapping` (the implicit one: each member named by its component) the branch kept no discriminator,
 * and `{"kind":"Otter","dive":1}` became a `Lynx` again (5.4.0).
 */
final class SharedMemberUnionBranchParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var list<string> */
    private const array PAYLOADS = [
        '{"either":{"kind":"otter","dive":1}}',
        '{"either":{"kind":"lynx","pounce":2}}',
        '{"either":5}',
        '{"eithers":[{"kind":"otter","dive":1},3]}',
        '{"eitherMap":{"a":{"kind":"otter","dive":1},"b":3}}',
        '{"den":{"kind":"otter","dive":1}}',
        '{"orList":{"kind":"otter","dive":1}}',
        '{"orList":[1,2]}',
        '{"implicit":{"kind":"Otter","dive":1}}',
        '{"implicit":{"kind":"Lynx","pounce":2}}',
        '{"implicit":"x"}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-shared-member-union-branch';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheMemberTheTagNamesIsBuiltWithEveryProperty(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'shared-member-union-branch');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);

        $written = [];
        foreach (self::PAYLOADS as $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Burrow', $json);
            $written[$json] = $outcome->verdict === PayloadVerdict::Accepted
                ? $this->writtenBack($outcome)
                : $outcome->verdict->name . ': ' . $outcome->detail;
        }

        $this->assertSame(array_combine(self::PAYLOADS, self::PAYLOADS), $written);

        // Beside a list (`array|Lynx|Otter`) the object was not built at all: held as the decoded array.
        if ($generationMode === GenerationMode::Laravel) {
            $dto = $this->payloadOutcome($generationMode, $namespace . '\Burrow', '{"orList":{"kind":"otter","dive":1}}')->dto;
            $this->assertIsObject($dto);
            $this->assertInstanceOf($namespace . '\Otter', $dto->getOrList());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([GenerationMode::Runtime, GenerationMode::Laravel] as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    private function writtenBack(PayloadOutcome $outcome): string
    {
        if ($outcome->encoded !== null) {
            return $outcome->encoded;
        }
        $this->assertInstanceOf(GeneratedDtoInterface::class, $outcome->dto);

        return (new DtoNormalizer())->toJson($outcome->dto);
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $either = ['oneOf' => [$ref('Den'), ['type' => 'integer']]];
        $union = static fn(string $lynx, string $otter): array => [
            'oneOf' => [$ref('Lynx'), $ref('Otter')],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => [$lynx => '#/components/schemas/Lynx', $otter => '#/components/schemas/Otter']],
        ];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Lynx' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'pounce' => ['type' => 'integer']]],
                'Otter' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 'dive' => ['type' => 'integer']]],
                'Den' => $union('lynx', 'otter'),
                'Lair' => $union('l', 'o'),
                'Sett' => ['oneOf' => [$ref('Lynx'), $ref('Otter')], 'discriminator' => ['propertyName' => 'kind']],
                'Burrow' => ['type' => 'object', 'properties' => [
                    'either' => $either,
                    'eithers' => ['type' => 'array', 'items' => $either],
                    'eitherMap' => ['type' => 'object', 'additionalProperties' => $either],
                    'den' => $ref('Den'),
                    // A list beside the classes (`array|Lynx|Otter`): typed by the members as well.
                    'orList' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], $ref('Den')]],
                    // The implicit mapping: the tag is the member's component name.
                    'implicit' => ['oneOf' => [$ref('Sett'), ['type' => 'string']]],
                ]],
                'Warren' => ['type' => 'object', 'properties' => ['lair' => $ref('Lair')]],
            ]],
        ];
    }
}
