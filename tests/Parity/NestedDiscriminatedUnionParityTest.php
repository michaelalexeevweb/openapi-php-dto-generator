<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A discriminated union component two containers deep — a list of lists (`list<list<Animal>>`) and a map of
 * lists — through every mode's real framework: the same verdict on each payload, and a declaration that
 * names what the DTO holds.
 *
 * Symfony typed those items `mixed` and held the decoded arrays, though its serializer builds them through
 * `Animal`'s `#[DiscriminatorMap]` as it does one container up; they are `Animal` now. laravel-data builds
 * nothing below the first container and held arrays declared `array<array<Animal>>`; it declares
 * `Animal|array<string, mixed>` there now, as yii3 does.
 */
final class NestedDiscriminatedUnionParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string VALID = '{"herds":[[{"kind":"lion","mane":3},{"kind":"otter","whiskers":"ab"}]],'
        . '"packs":{"a":[{"kind":"lion","mane":1}]},"rows":[[{"kind":"lion","mane":2}]]}';

    /**
     * @var array<string, bool>
     */
    private const array PAYLOADS = [
        self::VALID => true,
        '{"herds":[[]],"packs":{"a":[]}}' => true,
        '{"herds":[[{"kind":"tiger","mane":3}]]}' => false,
        '{"herds":[[{"kind":"lion","mane":-1}]]}' => false,
        '{"herds":[[{"kind":"otter","mane":3}]]}' => false,
        '{"herds":[[{"mane":3}]]}' => false,
        '{"herds":[["cub"]]}' => false,
        '{"herds":[[null]]}' => false,
        '{"herds":[{"kind":"lion","mane":3}]}' => false,
        '{"packs":{"a":[{"kind":"tiger"}]}}' => false,
        '{"packs":{"a":[{"kind":"lion","mane":-1}]}}' => false,
        '{"packs":{"a":["cub"]}}' => false,
        '{"rows":[[{"kind":"lion","mane":-1}]]}' => false,
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-nested-discriminated-union';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    public function testEveryModeJudgesAUnionTwoContainersDeepAlike(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $fqcn = $this->generate(spec: self::spec(), namespace: 'NestedUnion' . $mode->tag(), mode: $mode->value);
            if ($mode === GenerationMode::LaravelData) {
                LaravelDataContainer::boot();
            }
            foreach (self::PAYLOADS as $json => $accepted) {
                $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                $this->assertSame($accepted, $outcome->isAccepted(), $mode->value . ' ' . $json . ' ' . $outcome->detail);
            }
        }
    }

    /**
     * symfony/serializer builds the members two containers deep (7.4 and 8.2 alike), and the getter says so.
     */
    public function testSymfonyBuildsTheMembersTwoContainersDeep(): void
    {
        $fqcn = $this->generate(spec: self::spec(), namespace: 'NestedUnionSyBuilt', mode: 'symfony');
        $source = (string)file_get_contents($this->outputDirectory . '/NestedUnionSyBuilt/Probe.php');
        $this->assertStringContainsString('@return ?array<array<Animal>>', $source);
        $this->assertStringContainsString('@return ?array<string, array<Animal>>', $source);

        $outcome = $this->symfonyOutcome($fqcn, self::VALID, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertNotNull($outcome->dto, $outcome->detail);
        $herds = $outcome->dto->getHerds();
        $this->assertInstanceOf('NestedUnionSyBuilt\Lion', $herds[0][0]);
        $this->assertInstanceOf('NestedUnionSyBuilt\Otter', $herds[0][1]);
        $this->assertInstanceOf('NestedUnionSyBuilt\Lion', $outcome->dto->getPacks()['a'][0]);
        $this->assertInstanceOf('NestedUnionSyBuilt\Lion', $outcome->dto->getRows()[0][0]);

        // A member's own constraint is the validator's, at the item's path.
        $member = $this->symfonyOutcome($fqcn, '{"herds":[[{"kind":"lion","mane":-1}]]}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertSame(PayloadVerdict::Refused, $member->verdict);
        $this->assertStringStartsWith('herds[0][0].mane: ', $member->detail);
    }

    /**
     * laravel-data holds the decoded arrays two containers deep and declares them; a member passed to the
     * constructor is still written out as one.
     */
    public function testLaravelDataDeclaresTheDecodedMembersTwoContainersDeep(): void
    {
        $fqcn = $this->generate(spec: self::spec(), namespace: 'NestedUnionLdHeld', mode: 'laravel-data');
        LaravelDataContainer::boot();
        $source = (string)file_get_contents($this->outputDirectory . '/NestedUnionLdHeld/Probe.php');
        $this->assertStringContainsString('@param array<array<Animal|array<string, mixed>>>|Optional $herds', $source);
        $this->assertStringContainsString('@param array<string, array<Animal|array<string, mixed>>>|Optional $packs', $source);
        $this->assertStringContainsString('@param array<array<Lion|array<string, mixed>>>|Optional $rows', $source);

        $outcome = $this->laravelDataOutcome($fqcn, self::VALID);
        $this->assertNotNull($outcome->dto, $outcome->detail);
        $this->assertSame(['kind' => 'lion', 'mane' => 3], $outcome->dto->herds[0][0]);
        $this->assertSame(['kind' => 'lion', 'mane' => 2], $outcome->dto->rows[0][0]);

        $lion = call_user_func(['NestedUnionLdHeld\Lion', 'from'], ['kind' => 'lion', 'mane' => 2]);
        $built = new $fqcn(herds: [[$lion]], rows: [[$lion]]);
        $this->assertSame('{"herds":[[{"kind":"lion","mane":2}]],"rows":[[{"kind":"lion","mane":2}]]}', $built->toJson());
    }

    /**
     * Runtime and laravel build them, as declared.
     */
    public function testRuntimeAndLaravelBuildTheMembersTwoContainersDeep(): void
    {
        $runtime = $this->generate(spec: self::spec(), namespace: 'NestedUnionRtBuilt', mode: 'runtime');
        $request = Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: self::VALID,
        );
        $dto = (new DtoDeserializer())->deserialize($request, $runtime);
        $this->assertInstanceOf('NestedUnionRtBuilt\Otter', $dto->getHerds()[0][1]);
        $this->assertInstanceOf('NestedUnionRtBuilt\Lion', $dto->getPacks()['a'][0]);

        $laravel = $this->generate(spec: self::spec(), namespace: 'NestedUnionLvBuilt', mode: 'laravel');
        $outcome = $this->laravelOutcome($laravel, self::VALID);
        $this->assertNotNull($outcome->dto, $outcome->detail);
        $this->assertInstanceOf('NestedUnionLvBuilt\Otter', $outcome->dto->getHerds()[0][1]);
        $this->assertInstanceOf('NestedUnionLvBuilt\Lion', $outcome->dto->getPacks()['a'][0]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $animal = ['$ref' => '#/components/schemas/Animal'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/zoo' => [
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
                            'herds' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $animal]],
                            'packs' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => $animal]],
                            'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Lion']]],
                        ],
                    ],
                    'Animal' => [
                        'oneOf' => [['$ref' => '#/components/schemas/Lion'], ['$ref' => '#/components/schemas/Otter']],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['lion' => '#/components/schemas/Lion', 'otter' => '#/components/schemas/Otter'],
                        ],
                    ],
                    'Lion' => [
                        'type' => 'object',
                        'required' => ['kind', 'mane'],
                        'properties' => ['kind' => ['type' => 'string'], 'mane' => ['type' => 'integer', 'minimum' => 0]],
                    ],
                    'Otter' => [
                        'type' => 'object',
                        'required' => ['kind', 'whiskers'],
                        'properties' => ['kind' => ['type' => 'string'], 'whiskers' => ['type' => 'string', 'minLength' => 2]],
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
