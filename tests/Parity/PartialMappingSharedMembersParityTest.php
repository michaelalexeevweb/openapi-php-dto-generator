<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Cat and Dog members of two discriminated union components: `Strict` (`oneOf`, implicit map) and `Partial`
 * (`anyOf`, mapping only `c: Cat`). A property naming `Partial` is spelled as that union inline, since its
 * members do not belong to it alone; with the map leaving Dog out the constraints keep the `anyOf`.
 *
 * laravel built nothing there: the decoded array reached the constructor typed `Cat|Dog|null`, a TypeError
 * on every payload the validator had accepted. It builds the member the tag names now, as the other modes
 * do. laravel-data refuses the document at generation (a member of two morph bases), as before.
 */
final class PartialMappingSharedMembersParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /**
     * @var array<string, bool>
     */
    private const array PAYLOADS = [
        '{"p":{"k":"c","meow":false}}' => true,
        '{"p":{"k":"c","bark":1}}' => true,
        '{"p":{"k":"x"}}' => false,
        '{"p":{"k":"Dog","bark":1}}' => false,
        '{"p":{"k":"c","meow":"x"}}' => false,
        '{"p":{"meow":false}}' => false,
        '{"s":{"k":"Dog","bark":1}}' => true,
        '{"ps":[{"k":"c","meow":false}]}' => true,
        '{"ps":[{"k":"Dog"}]}' => false,
        '{"pm":{"a":{"k":"c","meow":false}}}' => true,
        '{"pn":{"k":"c","meow":false}}' => true,
        '{"pn":null}' => true,
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-partial-mapping-shared-members';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    public function testEveryModeJudgesAUnionWithAPartialMapAlike(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            if ($mode === GenerationMode::LaravelData) {
                continue;
            }
            $fqcn = $this->generate(spec: self::spec(), namespace: 'PartialMap' . $mode->tag(), mode: $mode->value);
            foreach (self::PAYLOADS as $json => $accepted) {
                $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                $this->assertSame($accepted, $outcome->isAccepted(), $mode->value . ' ' . $json . ' ' . $outcome->detail);
            }
        }
    }

    public function testLaravelBuildsTheMemberTheTagNames(): void
    {
        $fqcn = $this->generate(spec: self::spec(), namespace: 'PartialMapLvBuilt', mode: 'laravel');
        $outcome = $this->laravelOutcome($fqcn, '{"p":{"k":"c","meow":false},"pn":{"k":"c","meow":true}}');
        $this->assertNotNull($outcome->dto, $outcome->detail);
        $this->assertInstanceOf('PartialMapLvBuilt\Cat', $outcome->dto->getP());
        $this->assertInstanceOf('PartialMapLvBuilt\Cat', $outcome->dto->getPn());
        $this->assertSame('{"p":{"k":"c","meow":false},"pn":{"k":"c","meow":true}}', json_encode($outcome->dto));
    }

    public function testLaravelDataRefusesAMemberOfTwoMorphBases(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Laravel-data member Cat belongs to multiple morph bases: Partial, Strict.');
        $this->generate(spec: self::spec(), namespace: 'PartialMapLd', mode: 'laravel-data');
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $partial = ['$ref' => '#/components/schemas/Partial'];
        $members = [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/pets' => [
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
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => [
                            'p' => $partial,
                            's' => ['$ref' => '#/components/schemas/Strict'],
                            'ps' => ['type' => 'array', 'items' => $partial],
                            'pm' => ['type' => 'object', 'additionalProperties' => $partial],
                            'pn' => ['oneOf' => [$partial, ['type' => 'null']]],
                        ],
                    ],
                    'Partial' => [
                        'anyOf' => $members,
                        'discriminator' => ['propertyName' => 'k', 'mapping' => ['c' => '#/components/schemas/Cat']],
                    ],
                    'Strict' => ['oneOf' => $members, 'discriminator' => ['propertyName' => 'k']],
                    'Cat' => [
                        'type' => 'object',
                        'required' => ['k'],
                        'properties' => ['k' => ['type' => 'string'], 'meow' => ['type' => 'boolean']],
                    ],
                    'Dog' => [
                        'type' => 'object',
                        'required' => ['k'],
                        'properties' => ['k' => ['type' => 'string'], 'bark' => ['type' => 'integer']],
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
