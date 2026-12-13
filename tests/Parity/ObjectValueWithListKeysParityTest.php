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
 * An object in a `const` or an `enum` whose keys read as a list — `{}`, `{"0": "alpha"}` — is an object.
 * PHP arrays cannot tell it from the list `["alpha"]`, and through 5.1 the document was read as arrays:
 * generation stopped on a `const` the schema "refused", and had it not, the payload the document asks for
 * would have been refused as not equal to the list. Every mode accepts the object; the list is refused
 * wherever the raw body is judged.
 */
final class ObjectValueWithListKeysParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'the pinned object' => ['{"pinned":{"0":"alpha","1":"beta"}}', PayloadVerdict::Accepted],
        'the pinned keys as a list' => ['{"pinned":["alpha","beta"]}', PayloadVerdict::Refused],
        'another pinned object' => ['{"pinned":{"0":"beta","1":"alpha"}}', PayloadVerdict::Refused],
        'the picked object' => ['{"picked":{"0":"alpha"}}', PayloadVerdict::Accepted],
        'a picked object not listed' => ['{"picked":{"0":"gamma"}}', PayloadVerdict::Refused],
        'the empty object' => ['{"empty":{}}', PayloadVerdict::Accepted],
        'an object for the empty one' => ['{"empty":{"0":"alpha"}}', PayloadVerdict::Refused],
        'the marked member, as data' => ['{"marked":{"x-php-object":["alpha"]}}', PayloadVerdict::Accepted],
        'the marked member, unmarked' => ['{"marked":{"0":"alpha"}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-object-values-with-list-keys';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAnObjectWithListKeysIsAnObject(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor($generationMode, 'object-values'), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Crashed ? ': ' . $outcome->detail : '');
            $expected[$name] = $verdict->name;
            if ($name === 'the pinned keys as a list' && in_array($generationMode, [GenerationMode::Symfony, GenerationMode::Yii3], true)) {
                // Built from the decoded body, `{"0":"alpha","1":"beta"}` and the list are one PHP value
                // (README.support-matrix, "a JSON array for a `type: object` property").
                $expected[$name] = PayloadVerdict::Accepted->name;
            }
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
     * Handed over as PHP, the objects are `stdClass`, as `json_decode()` gives them.
     *
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $object = static fn(array $members): stdClass => (object)$members;

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'properties' => [
                    'pinned' => ['type' => 'object', 'const' => $object(['alpha', 'beta'])],
                    'picked' => ['type' => 'object', 'enum' => [$object(['alpha']), $object(['beta'])]],
                    'empty' => ['type' => 'object', 'const' => new stdClass()],
                    'marked' => ['type' => 'object', 'const' => $object(['x-php-object' => ['alpha']])],
                    'withDefault' => ['type' => 'object', 'default' => $object(['alpha'])],
                    'sample' => ['type' => 'object', 'example' => $object(['alpha', 'beta'])],
                ],
            ]]],
        ];
    }
}
