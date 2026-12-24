<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\Violation;
use OpenapiPhpDtoGenerator\Service\DtoVerdict;
use PHPUnit\Framework\TestCase;

/**
 * Each place `DtoVerdict` cuts a report at `MAX_REPORTED_FAILURES`, pinned at the edge.
 *
 * The cuts are layered — a list stops collecting, the exception and the text cut again — so a cut off by
 * one in any single layer is hidden behind the next one: `ValidationReportLimitParityTest`, which counts the
 * messages a mode answers with, stayed green with each of these four comparisons loosened from `>=` to `>`
 * (and with the text cut one longer). Here every layer is measured on its own.
 */
final class DtoVerdictLimitTest extends TestCase
{
    private const int LIMIT = DtoVerdict::MAX_REPORTED_FAILURES;

    public function testAVerdictIsFullAtTheLimitAndNotBelow(): void
    {
        $this->assertFalse(DtoVerdict::ofJudge(refusals: self::refusals(self::LIMIT - 1), engineGaveUp: false)->full());
        $this->assertTrue(DtoVerdict::ofJudge(refusals: self::refusals(self::LIMIT), engineGaveUp: false)->full());
    }

    public function testCombiningVerdictsStopsAtTheLimit(): void
    {
        $call = DtoVerdict::ofJudge(refusals: self::refusals(self::LIMIT - 1), engineGaveUp: false);
        $combined = $call->with(DtoVerdict::ofJudge(refusals: self::refusals(5, from: 1000), engineGaveUp: false), prefix: 'element 3: ');

        $refusals = $combined->refusals();
        $this->assertCount(self::LIMIT, $refusals);
        $this->assertSame('element 3: field "f1000" is wrong', $refusals[self::LIMIT - 1]['message']);
        $this->assertTrue($combined->full());
    }

    public function testTheExceptionCarriesAtMostTheLimit(): void
    {
        $exception = DtoVerdict::exceptionOf(self::refusals(self::LIMIT + 1));

        $this->assertCount(self::LIMIT, $exception->violations());
        $this->assertCount(self::LIMIT, explode("\n", $exception->getMessage()));
    }

    public function testTheReportCarriesAtMostTheLimit(): void
    {
        $messages = array_column(self::refusals(self::LIMIT + 1), 'message');

        $this->assertCount(self::LIMIT, explode("\n", DtoVerdict::reportOf($messages)));
        $this->assertCount(self::LIMIT - 1, explode("\n", DtoVerdict::reportOf(array_slice($messages, 0, self::LIMIT - 1))));
    }

    /**
     * Distinct failures — the report keeps each sentence once, so repeated ones would not reach the limit.
     *
     * @return list<array{message: string, violation: Violation}>
     */
    private static function refusals(int $count, int $from = 0): array
    {
        $refusals = [];
        for ($index = $from; $index < $from + $count; $index++) {
            $refusals[] = [
                'message' => sprintf('field "f%d" is wrong', $index),
                'violation' => new Violation(error: ValidationError::Type, subject: 'f' . $index),
            ];
        }

        return $refusals;
    }
}
