<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Two laravel-mode leftovers of 5.4.0, runtime the oracle:
 *
 *   - a union whose branches the quick reading cannot tell apart — a class beside a map of lists, a class beside a
 *     free object — wrote a `{}` inside the value as `[]`: the walk saw the branches write the value apart and
 *     fell back to the decoded body. The branches the value meets now decide;
 *   - a JSON body that is no object — `"x"`, `5`, `null` — reached the validator as the array PHP casts it to
 *     (`["x"]`, `[]`) and was built as an empty object. It is judged as sent now: `payload must be of type object.`
 */
final class UnionBranchTheValueMeetsParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, string> payload => what goes back */
    private const array WRITTEN_BACK = [
        '{"pick":{"a":1,"loose":{}}}' => '{"pick":{"a":1,"loose":{}}}',
        '{"pick":{"b":[],"c":[{}]}}' => '{"pick":{"b":[],"c":[{}]}}',
        '{"wide":{"a":"x","b":{}}}' => '{"wide":{"a":"x","b":{}}}',
        '{"wide":{"b":{"c":{}}}}' => '{"wide":{"b":{"c":{}}}}',
        '{"wide":{"a":1}}' => '{"wide":{"a":1}}',
    ];

    /** @var list<string> */
    private const array REFUSED = ['{"pick":{"b":{}}}', '{"pick":{"a":"x"}}', '{"wide":5}'];

    /** @var list<string> */
    private const array NOT_AN_OBJECT = ['"x"', '5', 'true', 'null'];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-union-branch-the-value-meets';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheBranchTheValueMeetsWritesItBack(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'union-branch-the-value-meets');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $written = [];
        foreach (array_keys(self::WRITTEN_BACK) as $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Kiosk', $json);
            $written[$json] = $outcome->verdict === PayloadVerdict::Accepted ? $this->writtenBack($outcome) : $outcome->verdict->name . ': ' . $outcome->detail;
        }
        $this->assertSame(self::WRITTEN_BACK, $written);

        foreach (self::REFUSED as $json) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Kiosk', $json);
            $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $json . ': ' . $outcome->detail);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach ([GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    public function testLaravelDataRefusesABodyThatIsNoObject(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::LaravelData, 'union-branch-the-value-meets');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: GenerationMode::LaravelData->value);
        LaravelDataContainer::boot();

        foreach (self::NOT_AN_OBJECT as $json) {
            $outcome = $this->payloadOutcome(GenerationMode::LaravelData, $namespace . '\Kiosk', $json);
            $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $json);
            $this->assertStringContainsString('payload must be of type object.', $outcome->detail, $json);
        }
        $this->assertSame(PayloadVerdict::Accepted, $this->payloadOutcome(GenerationMode::LaravelData, $namespace . '\Kiosk', '{}')->verdict);
    }

    /**
     * The generated FormRequest hands `withValidator()` the body as sent, and Laravel's validator the array PHP
     * casts the decoded body to: what a request with such a body runs.
     */
    public function testLaravelRefusesABodyThatIsNoObject(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::Laravel, 'union-branch-the-value-meets');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: GenerationMode::Laravel->value);
        $class = $namespace . '\Kiosk';

        foreach ([...self::NOT_AN_OBJECT, '{}'] as $json) {
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$class, 'rules']);
            $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make((array)json_decode($json, true), $rules);
            call_user_func([$class, 'withValidator'], $validator, $json);
            $errors = $validator->errors()->all();
            $this->assertSame($json === '{}' ? [] : ['payload must be of type object.'], $errors, $json);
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

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Ticket' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer'], 'loose' => new stdClass()]],
                'Stub' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]],
                'Kiosk' => ['type' => 'object', 'properties' => [
                    'pick' => ['anyOf' => [$ref('Ticket'), ['type' => 'object', 'additionalProperties' => ['type' => 'array']]]],
                    'wide' => ['anyOf' => [$ref('Stub'), ['type' => 'object']]],
                ]],
            ]],
        ];
    }
}
