<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Service\DtoStreamReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * `DtoStreamReader` asked directly: how a record decodes, which top-level scalars of a JSON text sequence
 * must be followed by whitespace, and how loosely the media type may be spelled. Each case pins a decision
 * that mutation testing (`infection.json5`) found no other test holding.
 */
final class StreamRecordEdgesTest extends TestCase
{
    public function testAnObjectRecordDecodesAsAnObject(): void
    {
        $values = iterator_to_array(DtoStreamReader::values(["{\"a\":1}\n[1]\n"], 'application/x-ndjson'));

        $this->assertInstanceOf(stdClass::class, $values[1]);
        $this->assertSame([1], $values[2]);
    }

    #[DataProvider('scalarsCutShort')]
    public function testASequenceScalarWithoutTrailingWhitespaceMayBeCutShort(string $body): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Record 1 may be cut short');

        iterator_to_array(DtoStreamReader::values([$body], 'application/json-seq'));
    }

    #[DataProvider('scalarsCutShort')]
    public function testASequenceScalarFollowedByWhitespaceIsWhole(string $body): void
    {
        $this->assertCount(1, iterator_to_array(DtoStreamReader::values([$body . "\n"], 'application/json-seq')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scalarsCutShort(): iterable
    {
        yield 'integer' => ["\x1E12"];
        yield 'float' => ["\x1E1.5"];
        yield 'true' => ["\x1Etrue"];
        yield 'false' => ["\x1Efalse"];
        yield 'null' => ["\x1Enull"];
    }

    #[DataProvider('mediaTypeSpellings')]
    public function testTheMediaTypeIsReadWithoutCaseOrPadding(string $contentType, string $body): void
    {
        $this->assertCount(1, iterator_to_array(DtoStreamReader::values([$body], $contentType)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mediaTypeSpellings(): iterable
    {
        yield 'json lines, capitals and parameters' => [' Application/X-NDJSON ; charset=utf-8', "{\"a\":1}\n"];
        yield 'json lines, padded' => ["application/jsonl\t;q=1", "{\"a\":1}\n"];
        yield 'sequence, capitals' => ['APPLICATION/JSON-SEQ', "\x1E{\"a\":1}\n"];
        yield 'sequence, padded' => [' application/json-seq ; x=y', "\x1E{\"a\":1}\n"];
    }

    public function testPiecesSplitAcrossBlocks(): void
    {
        $this->assertSame(['ab', 'cd', 'e'], iterator_to_array(DtoStreamReader::pieces(['a', "b\nc", "d\ne"], "\n"), false));
    }
}
