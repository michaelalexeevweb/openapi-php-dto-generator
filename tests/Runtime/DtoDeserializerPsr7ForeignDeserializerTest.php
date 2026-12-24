<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use Generator;
use GuzzleHttp\Psr7\PumpStream;
use LogicException;
use Nyholm\Psr7\ServerRequest;
use OpenapiPhpDtoGenerator\Contract\DtoDeserializerInterface;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoDeserializerPsr7;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use WeakReference;

/**
 * `deserializeStreamPsr7()` hands this package's deserializer the PSR-7 body as blocks beside the request, and
 * the request's own content stays unread. A deserializer of the application's own reads the body where a
 * Symfony request keeps it — `getContent()` — and gets it there too, as a string or as a resource, read only
 * when it asks; a body that cannot seek included.
 */
final class DtoDeserializerPsr7ForeignDeserializerTest extends TestCase
{
    public function testAForeignDeserializerReadsTheBodyAsAString(): void
    {
        $read = iterator_to_array((new DtoDeserializerPsr7(new ContentReadingDeserializer()))->deserializeStreamPsr7($this->psr7Request("1\n2\n"), 'int'));

        self::assertSame([1, 2], $read);
    }

    public function testAForeignDeserializerReadsTheBodyAsAResource(): void
    {
        $read = iterator_to_array((new DtoDeserializerPsr7(new ContentReadingDeserializer(asResource: true)))->deserializeStreamPsr7($this->psr7Request("3\n4\n"), 'int'));

        self::assertSame([3, 4], $read);
    }

    public function testAForeignDeserializerReadsABodyThatCannotSeek(): void
    {
        $read = iterator_to_array((new DtoDeserializerPsr7(new ContentReadingDeserializer()))->deserializeStreamPsr7($this->psr7Request($this->pump("5\n6\n")), 'int'));

        self::assertSame([5, 6], $read);
    }

    /**
     * A decorator that reads the content and hands the request on: this package's deserializer reads the
     * buffer the content was read into, so a body that cannot seek is not lost to it.
     */
    public function testADecoratorThatReadsTheContentFirstLeavesTheBodyToThePackagesDeserializer(): void
    {
        $decorator = new ContentReadingDeserializer(inner: new DtoDeserializer());

        $read = iterator_to_array((new DtoDeserializerPsr7($decorator))->deserializeStreamPsr7($this->psr7Request($this->pump("7\n8\n")), 'int'));

        self::assertSame([1 => 7, 2 => 8], $read);
        self::assertSame("7\n8\n", $decorator->contentSeen);
    }

    /**
     * This package's deserializer reads the blocks and never the content: the body is not buffered for it.
     */
    public function testThePackagesDeserializerLeavesTheContentUnread(): void
    {
        $recorder = new ContentReadingDeserializer(inner: new DtoDeserializer(), readsContent: false);

        $read = iterator_to_array((new DtoDeserializerPsr7($recorder))->deserializeStreamPsr7($this->psr7Request("9\n10\n"), 'int'));

        self::assertSame([1 => 9, 2 => 10], $read);
        self::assertInstanceOf(Request::class, $recorder->request);
        self::assertNull((new ReflectionProperty(Request::class, 'content'))->getValue($recorder->request), 'the body was not buffered');
    }

    /**
     * The request built of a PSR-7 body holds no reference back to itself: it is freed when the last holder lets
     * it go, not at the next run of the cycle collector — in a worker serving request after request, a body
     * each one kept alive until then. A deserializer of the application's own never reads the blocks this
     * package's would.
     */
    public function testTheBuiltRequestIsFreedWithoutTheCycleCollector(): void
    {
        $recorder = new ContentReadingDeserializer();
        $collecting = gc_enabled();
        gc_disable();
        try {
            $read = iterator_to_array((new DtoDeserializerPsr7($recorder))->deserializeStreamPsr7($this->psr7Request("11\n"), 'int'));
            self::assertSame([11], $read);
            self::assertInstanceOf(Request::class, $recorder->request);
            $built = WeakReference::create($recorder->request);
            $recorder->request = null;

            self::assertNull($built->get(), 'the request outlived its last holder');
        } finally {
            if ($collecting) {
                gc_enable();
            }
        }
    }

    private function pump(string $body): PumpStream
    {
        $sent = false;

        return new PumpStream(static function () use (&$sent, $body): ?string {
            if ($sent) {
                return null;
            }
            $sent = true;

            return $body;
        });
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
}

/**
 * A deserializer of an application's own, as a Symfony application writes one: the stream body read off
 * `getContent()`, one JSON value per line — or, given an inner deserializer, a decorator that reads the content
 * (when asked to) and hands the request on.
 */
final class ContentReadingDeserializer implements DtoDeserializerInterface
{
    public ?string $contentSeen = null;

    public ?Request $request = null;

    public function __construct(
        private readonly bool $asResource = false,
        private readonly ?DtoDeserializerInterface $inner = null,
        private readonly bool $readsContent = true,
    ) {
    }

    public function deserialize(Request $request, string $dtoClass): object
    {
        throw new LogicException('not used');
    }

    public function deserializeCollection(Request $request, string $itemType, bool $itemsNullable = false, ?string $itemTemporalFormat = null): array
    {
        throw new LogicException('not used');
    }

    public function deserializeStream(Request $request, string $itemType, bool $itemsNullable = false, ?string $itemTemporalFormat = null): Generator
    {
        $this->request = $request;
        if ($this->readsContent) {
            $content = $request->getContent($this->asResource);
            $this->contentSeen = is_string($content) ? $content : (string)stream_get_contents($content);
        }
        if ($this->inner !== null) {
            return $this->inner->deserializeStream(request: $request, itemType: $itemType, itemsNullable: $itemsNullable, itemTemporalFormat: $itemTemporalFormat);
        }

        return (function (): Generator {
            foreach (explode("\n", (string)$this->contentSeen) as $line) {
                if (trim($line) !== '') {
                    yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                }
            }
        })();
    }

    public function deserializeValue(mixed $data, string $type, string $path = 'value', bool $nullable = false, ?string $temporalFormat = null): mixed
    {
        throw new LogicException('not used');
    }
}
