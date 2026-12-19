<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use GuzzleHttp\Psr7\PumpStream;
use Nyholm\Psr7\ServerRequest;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoDeserializerPsr7;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A stream body is either read whole or refused: a PSR-7 body with no PHP resource behind it is read,
 * a read that fails or a sequence cut short is not taken for the end, and a refusal of a list lists a
 * hundred failures at most however they group.
 */
final class StreamBodyIntegrityTest extends TestCase
{
    private static string $root;

    private static string $namespace;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/opg-stream-integrity-' . bin2hex(random_bytes(8));
        self::$namespace = 'StreamIntegrity' . bin2hex(random_bytes(8));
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

    public function testAPsr7BodyWithoutAResourceIsRead(): void
    {
        $chunks = ["1\n", "2\n", false];
        $body = new PumpStream(static function () use (&$chunks): string|false {
            return array_shift($chunks) ?? false;
        });

        self::assertSame([1 => 1, 2 => 2], $this->readPsr7($body));
    }

    public function testAPsr7BodyWithAResourceIsReadAndKeepsIt(): void
    {
        $request = $this->psr7Request("1\n2\n");

        self::assertSame([1 => 1, 2 => 2], iterator_to_array((new DtoDeserializerPsr7())->deserializeStreamPsr7($request, 'int')));
        self::assertIsResource($request->getBody()->detach(), 'the body was read, not detached');
    }

    public function testAnEmptyPsr7BodyYieldsNothing(): void
    {
        self::assertSame([], iterator_to_array((new DtoDeserializerPsr7())->deserializeStreamPsr7($this->psr7Request(''), 'int')));
    }

    public function testAPsr7BodyThatFailsToReadStopsTheRead(): void
    {
        $reads = 0;
        $body = new PumpStream(static function () use (&$reads): string {
            $reads++;
            if ($reads === 1) {
                return "1\n2";
            }

            throw new RuntimeException('connection reset');
        });

        $read = [];
        try {
            foreach ((new DtoDeserializerPsr7())->deserializeStreamPsr7($this->psr7Request($body), 'int') as $number => $value) {
                $read[$number] = $value;
            }
            self::fail('a body that failed to read was taken for a whole one');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('The stream body could not be read: connection reset', $failure->getMessage());
        }
        // PumpStream fills a read from as many calls of its source as it takes, so the failure comes
        // within the first read: nothing, and above all not the partial `2`, is handed over.
        self::assertSame([], $read);
    }

    public function testAReadThatFailsBeforeTheEndIsRefused(): void
    {
        $protocol = 'failingread' . bin2hex(random_bytes(4));
        stream_wrapper_register($protocol, FailingReadSource::class);
        try {
            $resource = fopen($protocol . '://body', 'rb');
            self::assertIsResource($resource);
            $request = new Request(server: ['CONTENT_TYPE' => 'application/x-ndjson'], content: $resource);

            $read = [];
            try {
                foreach ((new DtoDeserializer())->deserializeStream($request, 'int') as $number => $value) {
                    $read[$number] = $value;
                }
                self::fail('a read error was taken for the end of the body');
            } catch (RuntimeException $failure) {
                self::assertSame('The stream body could not be read: a read failed before its end.', $failure->getMessage());
            }
            self::assertSame([1 => 1], $read, 'the partial line read before the error is never a value');
        } finally {
            stream_wrapper_unregister($protocol);
        }
    }

    public function testARecordBeforeTheFirstSeparatorIsRefused(): void
    {
        $this->expectExceptionObject(new RuntimeException('Record 1 does not start with a record separator (0x1E).'));

        $this->readSequence("12\n\x1E34\n");
    }

    public function testALastNumberWithoutWhitespaceIsRefusedAsCutShort(): void
    {
        $read = [];
        try {
            foreach ((new DtoDeserializer())->deserializeStream($this->sequenceRequest("\x1E12\n\x1E34"), 'int') as $number => $value) {
                $read[$number] = $value;
            }
            self::fail('a sequence cut after a number was taken for a whole one');
        } catch (RuntimeException $failure) {
            self::assertSame('Record 2 may be cut short: a number, true, false or null must be followed by whitespace.', $failure->getMessage());
        }
        self::assertSame([1 => 12], $read);
    }

    public function testWholeRecordsAreReadWithRepeatedSeparatorsAndLeadingWhitespace(): void
    {
        self::assertSame(
            expected: [1 => 12, 2 => 34, 3 => 56, 4 => 78],
            actual: $this->readSequence("\n\x1E12\n\x1E\x1E34\n\x1E 56 \x1E78\r\n"),
        );
    }

    public function testAMultiLineObjectRecordNeedsNoTrailingWhitespace(): void
    {
        $records = iterator_to_array((new DtoDeserializer())->deserializeStream(
            request: $this->sequenceRequest("\x1E{\"color\":\"red\",\n\"size\":1,\"shape\":\"cube\"}"),
            itemType: $this->class('Gadget'),
        ));

        self::assertCount(1, $records);
    }

    public function testLinesAcrossBlockEdgesAreSplitWhereTheirDelimitersAre(): void
    {
        // 65536 bytes is one read: a line that ends on the edge, one that crosses it, one that spans
        // several blocks.
        $lengths = [65535, 65536, 65537, 300000];
        $body = '';
        foreach ($lengths as $length) {
            $body .= json_encode(str_repeat('a', $length - 3)) . "\n";
        }
        $request = new Request(server: ['CONTENT_TYPE' => 'application/x-ndjson'], content: $body);

        $read = [];
        foreach ((new DtoDeserializer())->deserializeStream($request, 'string') as $number => $value) {
            $read[$number] = is_string($value) ? strlen($value) + 3 : null;
        }

        self::assertSame([1 => 65535, 2 => 65536, 3 => 65537, 4 => 300000], $read);
    }

    #[DataProvider('collectionSizes')]
    public function testACollectionListsAHundredFailuresAtMost(int $elements, int $listed): void
    {
        $body = json_encode(array_fill(0, $elements, ['color' => 1, 'size' => 'large', 'shape' => 5]), JSON_THROW_ON_ERROR);
        $request = new Request(server: ['CONTENT_TYPE' => 'application/json'], content: $body);

        try {
            (new DtoDeserializer())->deserializeCollection($request, $this->class('Gadget'));
            self::fail('a list of wrong elements was accepted');
        } catch (RuntimeException $failure) {
            self::assertCount($listed, explode("\n", $failure->getMessage()));
        }
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function collectionSizes(): iterable
    {
        yield '33 elements, 99 failures' => [33, 99];
        yield '34 elements, the limit met inside one' => [34, 100];
        yield '35 elements' => [35, 100];
    }

    /**
     * @return array<int, mixed>
     */
    private function readPsr7(StreamInterface $body): array
    {
        return iterator_to_array((new DtoDeserializerPsr7())->deserializeStreamPsr7($this->psr7Request($body), 'int'));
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
     * @return array<int, mixed>
     */
    private function readSequence(string $body): array
    {
        return iterator_to_array((new DtoDeserializer())->deserializeStream($this->sequenceRequest($body), 'int'));
    }

    private function sequenceRequest(string $body): Request
    {
        return new Request(server: ['CONTENT_TYPE' => 'application/json-seq'], content: $body);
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
