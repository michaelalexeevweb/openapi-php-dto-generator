<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use Generator;
use RuntimeException;

use function explode;
use function feof;
use function fread;
use function in_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_last_error;
use function json_last_error_msg;
use function sprintf;
use function stream_get_meta_data;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;

use const JSON_ERROR_NONE;

/**
 * The reading of a body that is a stream of JSON values, in three layers that know nothing of each other:
 *
 * - a SOURCE of blocks — {@see blocksOfResource()} for a PHP stream, a {@see DtoStreamBodySource} — the
 *   request `DtoDeserializerPsr7` builds — for a PSR-7 body. A source tells data, the end and a failure
 *   apart: it yields data, returns at a confirmed end and throws on anything else, so a body cut short is
 *   never taken for a whole one;
 * - the RECORD boundaries — {@see pieces()} cuts the blocks at a delimiter, wherever the blocks were cut,
 *   so how a body arrives never changes what it says;
 * - the FRAMING and decoding of each record — {@see values()}: JSON lines (`\n`) or a JSON text sequence
 *   (RFC 7464, `0x1E`), each value keyed by its position — the line number, blank lines counted, or the
 *   record number.
 *
 * Judging and building each value is {@see DtoDeserializer::deserializeStream()}'s. Every method is a
 * pure function of its arguments: nothing is kept between calls.
 *
 * @internal
 */
final class DtoStreamReader
{
    /** How much one read asks for. */
    public const int BLOCK_SIZE = 65536;

    /**
     * The blocks of a PHP stream, read until its confirmed end: a read that fails, a read that times out and
     * a read that returns nothing before the end all throw.
     *
     * @param resource $stream
     * @return Generator<int, string, mixed, void>
     */
    public static function blocksOfResource($stream): Generator
    {
        while (true) {
            $block = fread($stream, self::BLOCK_SIZE);
            if ($block === false) {
                throw new RuntimeException('The stream body could not be read: a read failed before its end.');
            }
            if ($block === '') {
                if (feof($stream)) {
                    return;
                }
                throw new RuntimeException(stream_get_meta_data($stream)['timed_out']
                    ? 'The stream body could not be read: a read timed out before its end.'
                    : 'The stream body could not be read: a read returned nothing before its end.');
            }
            yield $block;
        }
    }

    /**
     * The pieces of a stream between one delimiter and the next: never more than a block and the piece in
     * hand are held. The search for the next delimiter resumes where the last one ended, so a piece many
     * blocks long is scanned once, not once per block. The last piece, after the last delimiter, is handed
     * over only once the blocks have ended — a source that throws ends nothing.
     *
     * @param iterable<mixed> $blocks text; anything else is no block a source hands over, and refused
     * @param non-empty-string $delimiter one byte
     * @return Generator<int, string, mixed, void>
     */
    public static function pieces(iterable $blocks, string $delimiter): Generator
    {
        $buffer = '';
        foreach ($blocks as $block) {
            if (!is_string($block)) {
                throw new RuntimeException('The stream body could not be read: a block is not text.');
            }
            // The buffer held no delimiter before this block: the search starts at the block.
            $searchFrom = strlen($buffer);
            $buffer .= $block;
            $offset = 0;
            while (($at = strpos($buffer, $delimiter, $searchFrom)) !== false) {
                yield substr($buffer, $offset, $at - $offset);
                $offset = $at + 1;
                $searchFrom = $offset;
            }
            if ($offset > 0) {
                $buffer = substr($buffer, $offset);
            }
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }

    /**
     * The blocks of a stream without the UTF-8 byte order mark at its very start (see
     * {@see DtoServiceSupport::withoutByteOrderMark()}): the first line or record was refused as no JSON. The
     * mark may arrive split over the first blocks, so they are held until three bytes are in hand.
     *
     * @param iterable<mixed> $blocks
     * @return Generator<int, mixed, mixed, void>
     */
    private static function withoutLeadingByteOrderMark(iterable $blocks): Generator
    {
        $head = '';
        $started = false;
        foreach ($blocks as $block) {
            if ($started || !is_string($block)) {
                if (!$started && $head !== '') {
                    yield $head;
                }
                $started = true;
                yield $block;

                continue;
            }
            $head .= $block;
            if (strlen($head) < strlen(DtoServiceSupport::BYTE_ORDER_MARK)) {
                continue;
            }
            $started = true;
            yield DtoServiceSupport::withoutByteOrderMark($head);
        }
        if (!$started && $head !== '') {
            yield DtoServiceSupport::withoutByteOrderMark($head);
        }
    }

    /**
     * The decoded values of a stream body, keyed by position: the line number for JSON lines — blank lines
     * are skipped and still counted — and the record number for a sequence. Objects stay `\stdClass`.
     *
     * A record that is not JSON, a sequence whose first record lacks its separator and a top-level scalar
     * of a sequence not followed by whitespace stop the read with a RuntimeException naming the position.
     * Any other media type is refused at the first value: an empty body is empty whatever it is labelled.
     *
     * @param iterable<mixed> $blocks
     * @return Generator<int, mixed, mixed, void>
     */
    public static function values(iterable $blocks, string $contentType): Generator
    {
        $sequence = self::isJsonSequenceMediaType($contentType);
        $label = self::positionLabel($contentType);
        $position = 0;
        $checked = false;
        $beforeFirstSeparator = $sequence;
        foreach (self::pieces(self::withoutLeadingByteOrderMark($blocks), $sequence ? "\x1E" : "\n") as $piece) {
            // A sequence counts its records, and the text before its first separator is none;
            // JSON lines count every line, blank ones too, so the number is the line in the file.
            $text = trim($piece);
            if (!$sequence) {
                $position++;
            }
            if ($beforeFirstSeparator) {
                $beforeFirstSeparator = false;
                // RFC 7464 §2.1: every record opens with a separator. A value before the first one is
                // the tail of a record whose start is missing, not a record of its own.
                if ($text !== '') {
                    throw new RuntimeException('Record 1 does not start with a record separator (0x1E).');
                }

                continue;
            }
            if ($text === '') {
                continue;
            }
            if ($sequence) {
                $position++;
            }
            if (!$checked) {
                if (!$sequence && !self::isJsonLinesMediaType($contentType)) {
                    throw new RuntimeException('A stream body must be application/x-ndjson, application/jsonl or application/json-seq.');
                }
                $checked = true;
            }

            $decoded = json_decode($text, false);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new RuntimeException(sprintf('%s %d is not valid JSON: %s.', $label, $position, json_last_error_msg()));
            }
            // RFC 7464 §2.4: a top-level number, true, false or null is whole only when whitespace
            // follows it — `12` cut from `123` still decodes. An object, an array or a string cut
            // short does not decode, so it was refused above.
            if ($sequence && (is_int($decoded) || is_float($decoded) || is_bool($decoded) || $decoded === null) && !in_array(substr($piece, -1), [' ', "\t", "\n", "\r"], true)) {
                throw new RuntimeException(sprintf('Record %d may be cut short: a number, true, false or null must be followed by whitespace.', $position));
            }

            yield $position => $decoded;
        }
    }

    /**
     * What a position of a stream body is called in a failure: `Line` of JSON lines, `Record` of a sequence.
     */
    public static function positionLabel(string $contentType): string
    {
        return self::isJsonSequenceMediaType($contentType) ? 'Record' : 'Line';
    }

    /**
     * Whether a Content-Type is JSON lines: a value per line.
     */
    private static function isJsonLinesMediaType(string $contentType): bool
    {
        $normalized = strtolower(trim(explode(';', $contentType)[0]));

        return in_array($normalized, ['application/x-ndjson', 'application/jsonl', 'application/x-jsonlines'], true);
    }

    /**
     * Whether a Content-Type is a JSON text sequence (RFC 7464): a value after each `0x1E`.
     */
    private static function isJsonSequenceMediaType(string $contentType): bool
    {
        return strtolower(trim(explode(';', $contentType)[0])) === 'application/json-seq';
    }
}
