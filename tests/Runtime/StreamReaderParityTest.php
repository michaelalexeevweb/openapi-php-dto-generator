<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Utils;
use Nyholm\Psr7\ServerRequest;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoDeserializerPsr7;
use OpenapiPhpDtoGenerator\Service\DtoStreamBodySource;
use OpenapiPhpDtoGenerator\Service\DtoStreamReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * One value, one verdict, whichever way it comes in: `deserializeValue()`, an element of a collection body, a
 * line of JSON lines over a PHP stream and over a PSR-7 body give the same value or the same failures — each
 * path names the failure by its own position (`Element 0: `, `Line 1: `), the rest is the same sentence. How a
 * stream body is cut into blocks never changes what it says, a body that cannot be read, an empty one and a
 * record cut short are three different outcomes, and a refusal lists a hundred failures at most in every path,
 * also where the hundredth falls inside one value.
 */
final class StreamReaderParityTest extends TestCase
{
    private const int REPORT_LIMIT = 100;

    private static string $root;

    private static string $namespace;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/opg-stream-parity-' . bin2hex(random_bytes(8));
        self::$namespace = 'StreamParity' . bin2hex(random_bytes(8));
        $directory = self::$root . '/' . self::$namespace;
        (new GenerateDtoCommand())->generateFromArray(self::spec(), $directory, self::$namespace, 'runtime');
        $namespace = self::$namespace;
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace . '\\')) {
                require_once $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            }
        });
    }

    public static function tearDownAfterClass(): void
    {
        self::remove(self::$root);
    }

    /**
     * @param 'Gadget'|'int'|'string' $type
     */
    #[DataProvider('values')]
    public function testOneValueGivesOneVerdictOnEveryPath(string $json, string $type, bool $refused): void
    {
        $itemType = in_array($type, ['int', 'string'], true) ? $type : $this->class($type);
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        // A value's failures name it by its path: '0' for the first element, '1' for the first line.
        $asElement = $this->outcome(fn(): array => [(new DtoDeserializer())->deserializeValue(data: $decoded, type: $itemType, path: '0')]);
        $asLine = $this->outcome(fn(): array => [(new DtoDeserializer())->deserializeValue(data: $decoded, type: $itemType, path: '1')]);

        $collection = $this->outcome(fn(): array => (new DtoDeserializer())->deserializeCollection(
            request: new Request(server: ['CONTENT_TYPE' => 'application/json'], content: '[' . $json . ']'),
            itemType: $itemType,
        ));
        $resource = $this->outcome(fn(): array => array_values(iterator_to_array((new DtoDeserializer())->deserializeStream(
            request: new Request(server: ['CONTENT_TYPE' => 'application/x-ndjson'], content: $json . "\n"),
            itemType: $itemType,
        ))));
        $psr7 = $this->outcome(fn(): array => array_values(iterator_to_array((new DtoDeserializerPsr7())->deserializeStreamPsr7(
            request: $this->psr7Request($json . "\n"),
            itemType: $itemType,
        ))));

        self::assertSame($refused, is_string($asElement), 'the value is ' . ($refused ? 'refused' : 'accepted'));
        self::assertEquals($asElement, self::withoutPosition($collection, 'Element 0: '));
        self::assertEquals($asLine, self::withoutPosition($resource, 'Line 1: '));
        self::assertEquals($resource, $psr7);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function values(): iterable
    {
        yield 'a whole object' => ['{"color":"red","size":3,"shape":"cube"}', 'Gadget', false];
        yield 'an object with three wrong members' => ['{"color":1,"size":"large","shape":5}', 'Gadget', true];
        yield 'an object missing a member' => ['{"color":"red","size":3}', 'Gadget', true];
        yield 'a scalar for an object' => ['7', 'Gadget', true];
        yield 'an integer' => ['42', 'int', false];
        yield 'text for an integer' => ['"x"', 'int', true];
        yield 'a string' => ['"plain"', 'string', false];
    }

    #[DataProvider('shortBodies')]
    public function testEveryCutIntoBlocksReadsAsTheWholeBody(string $body, string $contentType): void
    {
        $whole = $this->streamOutcome([$body], $contentType);
        $length = strlen($body);
        for ($at = 0; $at <= $length; $at++) {
            self::assertSame($whole, $this->streamOutcome([substr($body, 0, $at), substr($body, $at)], $contentType), 'cut at byte ' . $at);
        }
        self::assertSame($whole, $this->streamOutcome(str_split($body), $contentType), 'a byte per block');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shortBodies(): iterable
    {
        yield 'lines' => ["1\n\n22\r\n333\n", 'application/x-ndjson'];
        yield 'lines without the last newline' => ["{\"color\":\"red\",\"size\":1,\"shape\":\"cube\"}\n4", 'application/x-ndjson'];
        yield 'a line that is not JSON' => ["1\n{\"a\":\n3\n", 'application/x-ndjson'];
        yield 'a sequence' => ["\x1E12\n\x1E\x1E34\n\x1E{\"a\":\n1}", 'application/json-seq'];
        yield 'a sequence cut after a number' => ["\x1E12\n\x1E34", 'application/json-seq'];
        yield 'a sequence without its first separator' => ["12\n\x1E34\n", 'application/json-seq'];
        yield 'another media type' => ["1\n", 'text/plain'];
    }

    public function testRecordsAroundTheBlockSizeReadAlikeHoweverTheyAreCut(): void
    {
        $body = '';
        foreach ([65535, 65536, 65537] as $length) {
            $body .= json_encode(str_repeat('a', $length - 3)) . "\n";
        }
        $whole = $this->streamOutcome([$body], 'application/x-ndjson', 'string');
        self::assertIsArray($whole);
        self::assertSame([1 => 65532, 2 => 65533, 3 => 65534], array_map(strlen(...), $whole));

        foreach ([65535, 65536, 65537, 131071, 131072, 131073] as $at) {
            self::assertSame($whole, $this->streamOutcome([substr($body, 0, $at), substr($body, $at)], 'application/x-ndjson', 'string'), 'cut at byte ' . $at);
        }
        self::assertSame($whole, $this->streamOutcome(str_split($body, 4096), 'application/x-ndjson', 'string'), 'blocks of 4 KiB');
        self::assertSame($whole, $this->psr7Outcome(Utils::streamFor($body), 'string'), 'a PSR-7 body read block by block');
    }

    public function testAnEmptyBodyAReadErrorAndATruncatedRecordAreThreeOutcomes(): void
    {
        self::assertSame([], $this->psr7Outcome(Utils::streamFor('')));
        self::assertSame([], $this->streamOutcome([], 'application/x-ndjson'));

        $failing = new PumpStream(static function (): string {
            throw new RuntimeException('connection reset');
        });
        self::assertSame('The stream body could not be read: connection reset', $this->psr7Outcome($failing));

        $stalled = FnStream::decorate(Utils::streamFor(''), [
            'read' => static fn(int $length): string => '',
            'eof' => static fn(): bool => false,
        ]);
        self::assertSame('The stream body could not be read: a read returned nothing before its end.', $this->psr7Outcome($stalled));

        self::assertSame('Line 2 is not valid JSON: Syntax error.', $this->psr7Outcome(Utils::streamFor("1\n{\"color\":")));
        self::assertSame(
            'Record 1 may be cut short: a number, true, false or null must be followed by whitespace.',
            $this->streamOutcome(["\x1E1", '2'], 'application/json-seq'),
        );
    }

    /**
     * The body is the request's own: a request attribute — anyone who fills the request may set one, under any
     * key — hands the reader no blocks, not even under the name the PSR-7 entry point once used for them.
     */
    public function testNoRequestAttributeStandsInForTheBody(): void
    {
        $request = Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/x-ndjson'], content: "2\n");
        $request->attributes->set('__opg_stream_body_blocks', ["1\n"]);

        $this->assertSame([1 => 2], iterator_to_array((new DtoDeserializer())->deserializeStream(request: $request, itemType: 'int')));
    }

    public function testAStalledPhpStreamIsNoEnd(): void
    {
        $protocol = 'stalledread' . bin2hex(random_bytes(4));
        stream_wrapper_register($protocol, StalledReadSource::class);
        try {
            $resource = fopen($protocol . '://body', 'rb');
            self::assertIsResource($resource);
            $this->expectExceptionObject(new RuntimeException('The stream body could not be read: a read returned nothing before its end.'));

            iterator_to_array(DtoStreamReader::blocksOfResource($resource));
        } finally {
            stream_wrapper_unregister($protocol);
        }
    }

    /**
     * One value with 34 wrong gadgets is 102 failures: the hundredth falls inside the 34th gadget.
     */
    public function testAHundredFailuresAtMostInEveryPathWhereTheLimitFallsInsideOneValue(): void
    {
        $crate = json_encode(['gadgets' => array_fill(0, 34, ['color' => 1, 'size' => 'large', 'shape' => 5])], JSON_THROW_ON_ERROR);
        $type = $this->class('Crate');

        $refusals = [
            'value' => $this->outcome(fn(): array => [(new DtoDeserializer())->deserializeValue(data: json_decode($crate, false), type: $type)]),
            'collection of one' => $this->outcome(fn(): array => (new DtoDeserializer())->deserializeCollection(
                request: new Request(server: ['CONTENT_TYPE' => 'application/json'], content: '[' . $crate . ']'),
                itemType: $type,
            )),
            'collection of 34' => $this->outcome(fn(): array => (new DtoDeserializer())->deserializeCollection(
                request: new Request(server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(array_fill(0, 34, ['color' => 1, 'size' => 'large', 'shape' => 5]), JSON_THROW_ON_ERROR)),
                itemType: $this->class('Gadget'),
            )),
            'lines' => $this->streamOutcome([$crate . "\n"], 'application/x-ndjson', $type),
            'PSR-7 lines' => $this->psr7Outcome(Utils::streamFor($crate . "\n"), $type),
        ];

        foreach ($refusals as $path => $refusal) {
            self::assertIsString($refusal, $path . ': a value with 102 failures was accepted');
            self::assertCount(self::REPORT_LIMIT, explode("\n", $refusal), $path);
        }
    }

    /**
     * The values a call returned, or the message it was refused with.
     *
     * @param callable(): array<mixed> $call
     * @return array<mixed>|string
     */
    private function outcome(callable $call): array|string
    {
        try {
            return $call();
        } catch (RuntimeException $failure) {
            return $failure->getMessage();
        }
    }

    /**
     * A refusal of one positioned value with the position's name taken off each line, so it reads as the
     * refusal of the value alone; values stay as they are.
     *
     * @param array<mixed>|string $outcome
     * @return array<mixed>|string
     */
    private static function withoutPosition(array|string $outcome, string $prefix): array|string
    {
        if (is_array($outcome)) {
            return $outcome;
        }

        return implode("\n", array_map(
            static function (string $line) use ($prefix): string {
                self::assertStringStartsWith($prefix, $line);

                return substr($line, strlen($prefix));
            },
            explode("\n", $outcome),
        ));
    }

    /**
     * What a stream body cut into `$blocks` comes to — the values by position, or the message it stopped with.
     *
     * @param list<string> $blocks
     * @return array<mixed>|string
     */
    private function streamOutcome(array $blocks, string $contentType, string $itemType = 'int'): array|string
    {
        $request = new class (server: ['CONTENT_TYPE' => $contentType]) extends Request implements DtoStreamBodySource {
            /** @var list<string> */
            public array $bodyBlocks = [];

            public function blocks(): iterable
            {
                return $this->bodyBlocks;
            }
        };
        $request->bodyBlocks = $blocks;

        return $this->outcome(fn(): array => iterator_to_array((new DtoDeserializer())->deserializeStream(request: $request, itemType: $itemType)));
    }

    /**
     * @return array<mixed>|string
     */
    private function psr7Outcome(StreamInterface $body, string $itemType = 'int'): array|string
    {
        return $this->outcome(fn(): array => iterator_to_array((new DtoDeserializerPsr7())->deserializeStreamPsr7($this->psr7Request($body), $itemType)));
    }

    private function psr7Request(StreamInterface|string $body): ServerRequest
    {
        return new ServerRequest(
            method: 'POST',
            uri: '/gadgets',
            headers: ['Content-Type' => 'application/x-ndjson'],
            body: $body,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.2.0',
            'info' => ['title' => 'Gadgets', 'version' => '1'],
            'paths' => [
                '/gadgets' => [
                    'post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Gadget']]]]],
                        'responses' => ['204' => ['description' => 'Kept']],
                    ],
                ],
                '/crates' => [
                    'post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Crate']]]],
                        'responses' => ['204' => ['description' => 'Kept']],
                    ],
                ],
            ],
            'components' => ['schemas' => [
                'Gadget' => [
                    'type' => 'object',
                    'required' => ['color', 'size', 'shape'],
                    'properties' => [
                        'color' => ['type' => 'string'],
                        'size' => ['type' => 'integer'],
                        'shape' => ['type' => 'string'],
                    ],
                ],
                'Crate' => [
                    'type' => 'object',
                    'required' => ['gadgets'],
                    'properties' => [
                        'gadgets' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Gadget']],
                    ],
                ],
            ]],
        ];
    }

    /**
     * @return class-string
     */
    private function class(string $name): string
    {
        /** @var class-string */
        return self::$namespace . '\\' . $name;
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach ((array)scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
