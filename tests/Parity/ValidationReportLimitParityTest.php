<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;

/**
 * What a hostile payload costs: a refusal lists a hundred failures at most, and nesting is paid for once.
 *
 * Every wrong member of a list or a map used to be reported, each with its message and its path: a megabyte
 * of `"x"` where integers were asked for took half a minute to refuse, in every mode (5.3.14). A container
 * now stops walking its members once it holds a hundred failures, the objects of one symfony or yii3
 * validation share that limit, and below it nothing changed — every failure, in the order it always had.
 *
 * A class reaching itself (`child: $ref Probe`) was walked again from every object of the chain in symfony
 * and yii3: quadratic in the nesting, a failure once per ancestor, and past the depth limit a refusal per
 * level, each with its full path — a 4 KB body ran yii3 out of memory. Each object checks itself now, a
 * chain nested past the limit is refused with ONE failure, and yii3 builds an object's data once per
 * validation rather than once per ancestor.
 *
 * The time and memory bounds are an order of magnitude above what the fixed code needs and an order
 * below what the broken code took, so a slow runner does not trip them.
 */
final class ValidationReportLimitParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** The limit every mode shares: `DtoValidator::MAX_REPORTED_ERRORS`, the traits' `OPENAPI_MAX_VALIDATION_ERRORS`. */
    private const int REPORT_LIMIT = 100;

    /**
     * symfony/serializer 8.2 checks the items of a typed list itself and stops collecting denormalization
     * errors at 50 (`Serializer::denormalize()`): such a body is refused by the serializer before the
     * generated constraints see it, with the serializer's own words.
     */
    private const int SYMFONY_SERIALIZER_COLLECTED_ERRORS = 50;

    /** Whether the last refusal was the serializer's own report, not the generated constraints'. */
    private bool $serializerRefused = false;

    private const int MEGABYTE = 1024 * 1024;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-validation-report-limit';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAHundredThousandWrongMembersAreRefusedWithAHundredFailures(string $mode): void
    {
        $fqcn = $this->generated($mode, 'many-wrong-members');
        $payloads = [
            'list' => '{"list":[' . implode(',', array_fill(0, 100_000, '"x"')) . ']}',
            'map' => '{"map":{' . implode(',', array_map(static fn(int $index): string => '"k' . $index . '":"x"', range(1, 100_000))) . '}}',
            'names' => '{"names":[' . implode(',', array_fill(0, 20_000, '"A1"')) . ']}',
        ];

        foreach ($payloads as $name => $json) {
            $startedAt = microtime(true);
            $messages = $this->refusalMessages($mode, $fqcn, $json);
            $seconds = microtime(true) - $startedAt;

            $this->assertCount($this->reported(self::REPORT_LIMIT), $messages, $name);
            $this->assertLessThan(10.0, $seconds, sprintf('%s: refused in %.2f s', $name, $seconds));
        }
    }

    #[DataProvider('modes')]
    public function testBelowTheLimitEveryFailureIsReportedInItsOrder(string $mode): void
    {
        $fqcn = $this->generated($mode, 'below-the-limit');

        foreach ([1, 99, 100] as $count) {
            $messages = $this->refusalMessages($mode, $fqcn, '{"list":[' . implode(',', array_fill(0, $count, '"x"')) . ']}');

            $this->assertCount($this->reported($count), $messages);
            foreach ($messages as $index => $message) {
                $this->assertMatchesRegularExpression($this->wrongItem($index), $message);
            }
        }

        // One more than the limit: the first hundred, and nothing said of the rest.
        $messages = $this->refusalMessages($mode, $fqcn, '{"list":[' . implode(',', array_fill(0, 101, '"x"')) . ']}');
        $this->assertCount($this->reported(self::REPORT_LIMIT), $messages);
        $last = count($messages) - 1;
        $this->assertMatchesRegularExpression($this->wrongItem($last), $messages[$last]);
    }

    #[DataProvider('modes')]
    public function testTheObjectsOfOneValidationShareTheLimit(string $mode): void
    {
        $fqcn = $this->generated($mode, 'objects-share-the-limit');

        $few = $this->refusalMessages($mode, $fqcn, '{"objs":[' . implode(',', array_fill(0, 7, '{"a":5}')) . ']}');
        $this->assertCount(7, $few);

        $many = $this->refusalMessages($mode, $fqcn, '{"objs":[' . implode(',', array_fill(0, 3_000, '{"a":5}')) . ']}');
        $this->assertCount(self::REPORT_LIMIT, $many);
    }

    /**
     * The failures a mode's own rules report for the items of a list of classes count too: yii3 validated
     * each item with a bare `Nested`, and its `Length` and its hydrator's `In` answered 20,000 items with
     * 20,000 failures in a megabyte. Symfony's own constraints and its serializer report for every item
     * they build; the listener README.symfony gives for a large body refuses it from its text first.
     */
    #[DataProvider('modes')]
    public function testTheItemsOfAListOfClassesShareTheLimit(string $mode): void
    {
        if ($mode === GenerationMode::Symfony->value) {
            $this->markTestSkipped('Symfony\'s constraints report per item; README.symfony: "Wire the listener where a body can be large".');
        }
        $fqcn = $this->generated($mode, 'class-items-share-the-limit');

        foreach (['{"s":"xx"}', '{"e":"z"}', '{"s":1}'] as $item) {
            $this->assertCount(3, $this->refusalMessages($mode, $fqcn, '{"kids":[' . implode(',', array_fill(0, 3, $item)) . ']}'), $item);
            $this->assertCount(self::REPORT_LIMIT, $this->refusalMessages($mode, $fqcn, '{"kids":[' . implode(',', array_fill(0, 3_000, $item)) . ']}'), $item);
        }
    }

    #[DataProvider('modes')]
    public function testAChainNestedPastTheLimitIsRefusedWithOneFailure(string $mode): void
    {
        $fqcn = $this->generated($mode, 'deep-chain');
        $chain = static fn(int $levels, string $leaf): string => str_repeat('{"child":', $levels) . $leaf . str_repeat('}', $levels);

        $this->assertSame(
            PayloadVerdict::Accepted,
            $this->payloadOutcome(GenerationMode::from($mode), $fqcn, $chain(100, '{}'), self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict,
        );

        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();
        $startedAt = microtime(true);
        $messages = $this->refusalMessages($mode, $fqcn, $chain(505, '{}'));
        $seconds = microtime(true) - $startedAt;
        $megabytes = (memory_get_peak_usage() - $memoryBefore) / self::MEGABYTE;

        $this->assertCount(1, $messages, implode("\n", array_map(static fn(string $message): string => substr($message, -120), $messages)));
        $this->assertMatchesRegularExpression('/exceeds (maximum validation depth|256 levels of schema nesting)/', $messages[0]);
        $this->assertLessThan(64.0, $megabytes, sprintf('%.1f MB to refuse a 4 KB body', $megabytes));
        $this->assertLessThan(5.0, $seconds, sprintf('refused in %.2f s', $seconds));
    }

    #[DataProvider('modes')]
    public function testAFailureBelowNestedObjectsIsReportedOnce(string $mode): void
    {
        $fqcn = $this->generated($mode, 'failure-reported-once');

        $messages = $this->refusalMessages($mode, $fqcn, '{"child":{"child":{"child":{"a":5}}}}');

        $this->assertCount(1, $messages, implode("\n", $messages));
        $this->assertStringContainsString("must not match the 'not' schema", $messages[0]);
    }

    #[DataProvider('modes')]
    public function testNestingIsPaidForOnce(string $mode): void
    {
        $fqcn = $this->generated($mode, 'nesting-paid-once');
        // A comb: sixty levels, forty leaves on each — 2,400 objects. Walked again from every ancestor,
        // that was 73,000 object visits; the bound below is far under what those took.
        $json = '{}';
        for ($level = 0; $level < 60; $level++) {
            $json = '{"objs":[' . implode(',', array_fill(0, 40, '{}')) . '],"child":' . $json . '}';
        }

        $startedAt = microtime(true);
        $outcome = $this->payloadOutcome(GenerationMode::from($mode), $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $seconds = microtime(true) - $startedAt;

        $this->assertSame(PayloadVerdict::Accepted, $outcome->verdict, $outcome->detail);
        $this->assertLessThan(5.0, $seconds, sprintf('accepted in %.2f s', $seconds));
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
     * @return class-string
     */
    private function generated(string $mode, string $key): string
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(spec: self::spec(), namespace: $this->namespaceFor($generationMode, $key), mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        return $fqcn;
    }

    /**
     * The messages a refused payload was refused with, one per failure, as the mode lists them.
     *
     * @param class-string $fqcn
     * @return list<string>
     */
    private function refusalMessages(string $mode, string $fqcn, string $json): array
    {
        $outcome = $this->payloadOutcome(GenerationMode::from($mode), $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, substr($outcome->detail, 0, 500));
        $this->serializerRefused = $outcome->throwable instanceof PartialDenormalizationException;

        if ($mode === GenerationMode::Runtime->value) {
            return explode("\n", $outcome->detail);
        }
        if ($mode === GenerationMode::Symfony->value) {
            return explode('; ', $outcome->detail);
        }
        $byPath = json_decode($outcome->detail, true);
        $this->assertIsArray($byPath, substr($outcome->detail, 0, 500));
        $messages = [];
        foreach ($byPath as $atPath) {
            foreach ((array)$atPath as $message) {
                $this->assertIsString($message);
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /** How many failures the last refusal reports for `$failures` wrong values: fewer when the serializer judged. */
    private function reported(int $failures): int
    {
        return $this->serializerRefused ? min($failures, self::SYMFONY_SERIALIZER_COLLECTED_ERRORS) : $failures;
    }

    private function wrongItem(int $index): string
    {
        return $this->serializerRefused
            ? '/The type of the "list" attribute for class "[^"]+" must be one of "int" \("string" given\)/'
            : '/"list"[.\[]' . $index . '\]? must be of type integer/';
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
            'paths' => ['/api/test/probe' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => $ref . 'Probe']]]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
            'components' => ['schemas' => [
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'child' => ['$ref' => $ref . 'Probe'],
                        'a' => ['type' => 'integer', 'not' => ['const' => 5]],
                        'list' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'map' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                        'names' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^[a-z]+$']],
                        'objs' => ['type' => 'array', 'items' => ['$ref' => $ref . 'Item']],
                        'kids' => ['type' => 'array', 'items' => ['$ref' => $ref . 'Kid']],
                    ],
                ],
                'Item' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer', 'not' => ['const' => 5]]]],
                'Kid' => ['type' => 'object', 'properties' => ['s' => ['type' => 'string', 'maxLength' => 1], 'e' => ['type' => 'string', 'enum' => ['a']]]],
            ]],
        ];
    }
}
