<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use Closure;
use Generator;
use OpenapiPhpDtoGenerator\Contract\DtoDeserializerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * PSR-7 entry point for the deserializer. Converts any PSR-7 ServerRequest (Slim, Mezzio,
 * Laminas, Yii3, …) into a Symfony Request via the official symfony/psr-http-message-bridge,
 * then delegates to {@see DtoDeserializer}. This keeps the core deserializer free of any PSR-7
 * coupling: the bridge dependency lives only in this optional class.
 *
 * Requires symfony/psr-http-message-bridge (a `suggest` dependency — not pulled in by default).
 *
 * There is deliberately NO `deserializeValuePsr7()`. Every method here exists to convert a PSR-7
 * request into a Symfony one; {@see DtoDeserializer::deserializeValue()} takes an already-decoded
 * value and no request at all, so there is nothing to convert and a delegate would only forward.
 * PSR-7 applications call that method on {@see DtoDeserializer} directly.
 */
final class DtoDeserializerPsr7
{
    private readonly HttpFoundationFactory $httpFoundationFactory;

    public function __construct(
        private readonly DtoDeserializerInterface $deserializer = new DtoDeserializer(),
    ) {
        // These four lines read as UNCOVERED and always will. The bridge is installed in this
        // repository (require-dev), so `class_exists()` is true in every in-process test; the guard
        // is proved instead by `DtoDeserializerPsr7MissingBridgeTest`, which starts a PHP process
        // with an autoloader that resolves this package and nothing else — the real condition rather
        // than a simulation of it — and a coverage driver in the parent process cannot see a line
        // executed in a child. Mutation-checked both ways: remove the guard and the reader gets
        // `Error: Class "…HttpFoundationFactory" not found` instead of a sentence naming the package
        // to install. Do not chase the number by reshaping this into something injectable.
        if (!class_exists(HttpFoundationFactory::class)) {
            throw new RuntimeException(
                message: 'PSR-7 support requires symfony/psr-http-message-bridge. '
                . 'Install it with: composer require symfony/psr-http-message-bridge',
            );
        }

        $this->httpFoundationFactory = new HttpFoundationFactory();
    }

    /**
     * Deserializes a PSR-7 ServerRequest into the given DTO. See {@see DtoDeserializer::deserialize()}.
     *
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return T
     */
    public function deserializePsr7(ServerRequestInterface $request, string $dtoClass): object
    {
        return $this->deserializer->deserialize(
            request: $this->httpFoundationFactory->createRequest($request),
            dtoClass: $dtoClass,
        );
    }

    /**
     * Deserializes a top-level JSON array PSR-7 ServerRequest body into a list of items.
     * See {@see DtoDeserializer::deserializeCollection()}, including why the two items-schema
     * facts are parameters rather than inference.
     *
     * The return type follows `$itemsNullable`, identically to the method this delegates to.
     *
     * @template T of object
     * @param class-string<T>|string $itemType
     * @return ($itemType is class-string<T>
     *     ? ($itemsNullable is true ? array<int, T|null> : array<int, T>)
     *     : array<int, mixed>)
     */
    public function deserializeCollectionPsr7(
        ServerRequestInterface $request,
        string $itemType,
        bool $itemsNullable = false,
        ?string $itemTemporalFormat = null,
    ): array {
        return $this->deserializer->deserializeCollection(
            request: $this->httpFoundationFactory->createRequest($request),
            itemType: $itemType,
            itemsNullable: $itemsNullable,
            itemTemporalFormat: $itemTemporalFormat,
        );
    }

    /**
     * Reads a PSR-7 ServerRequest body that is a stream of JSON values, one value at a time. See
     * {@see DtoDeserializer::deserializeStream()}; the body is handed on as a stream, not read whole:
     * block by block with `read()` until `eof()`, so a body with no PHP resource behind it — a Guzzle
     * `PumpStream`, a body generated on the fly — is read as well, and the body is never detached. A
     * `read()` that throws stops the read with a RuntimeException.
     *
     * @template T of object
     * @param class-string<T>|string $itemType
     * @return ($itemType is class-string<T>
     *     ? ($itemsNullable is true ? Generator<int, T|null, mixed, void> : Generator<int, T, mixed, void>)
     *     : Generator<int, mixed, mixed, void>)
     */
    public function deserializeStreamPsr7(
        ServerRequestInterface $request,
        string $itemType,
        bool $itemsNullable = false,
        ?string $itemTemporalFormat = null,
    ): Generator {
        return $this->deserializer->deserializeStream(
            request: self::streamedRequest($request),
            itemType: $itemType,
            itemsNullable: $itemsNullable,
            itemTemporalFormat: $itemTemporalFormat,
        );
    }

    /**
     * The Symfony request of a body read as a stream. The bridge's streamed conversion takes the body's
     * PHP resource with `detach()`, which PSR-7 lets return null where there is none — a `PumpStream` —
     * and the request then read php://input instead, empty: no value, and no error. So the request is
     * built here the way the bridge builds it (server values, query, attributes, cookies, headers), and
     * the body travels beside it as the blocks of its own reads ({@see blocksOf()}), which the
     * deserializer splits into records as it splits a PHP stream. A stream body is not a form: there
     * are no uploads or form fields to carry over.
     *
     * The request's own content is the body too, read only when it is asked for: a deserializer of the
     * application's own (any {@see DtoDeserializerInterface}) that reads `getContent()` — as a string or
     * as a resource — gets the body, which 5.3.15 and before handed it through a stream wrapper. The
     * first `getContent()` reads the body into a `php://temp` buffer (memory, then a file past 2 MB) and
     * every later read is that buffer; this package's deserializer never asks for it, so a large body is
     * never held whole for it. Blocks asked for after the content was read are read off the buffer, so a
     * decorator that reads the content and hands the request on to this package's deserializer loses
     * nothing of a body that cannot seek.
     */
    private static function streamedRequest(ServerRequestInterface $request): Request
    {
        $uri = $request->getUri();
        $server = [
            'SERVER_NAME' => $uri->getHost(),
            'SERVER_PORT' => $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80),
            'REQUEST_URI' => $uri->getPath() . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery()),
            'QUERY_STRING' => $uri->getQuery(),
            'REQUEST_METHOD' => $request->getMethod(),
        ];
        if ($uri->getScheme() === 'https') {
            $server['HTTPS'] = 'on';
        }

        $converted = new class (query: $request->getQueryParams(), attributes: $request->getAttributes(), cookies: $request->getCookieParams(), server: array_replace($request->getServerParams(), $server)) extends Request implements DtoStreamBodySource {
            /** @var (Closure(): iterable<string>)|null the blocks of the PSR-7 body, read when called */
            private ?Closure $bodyBlocks = null;

            /**
             * @param Closure(): iterable<string> $bodyBlocks
             */
            public function readingTheBodyFrom(Closure $bodyBlocks): void
            {
                $this->bodyBlocks = $bodyBlocks;
            }

            /**
             * The blocks of the body for this package's deserializer: the body's own reads, or the buffer
             * {@see getContent()} filled when the content was read first.
             *
             * @return Generator<int, string, mixed, void>
             */
            public function blocks(): Generator
            {
                if (is_resource($this->content)) {
                    rewind($this->content);

                    yield from DtoStreamReader::blocksOfResource($this->content);

                    return;
                }
                if ($this->bodyBlocks !== null) {
                    yield from ($this->bodyBlocks)();
                }
            }

            /**
             * @return ($asResource is true ? resource : string)
             */
            public function getContent(bool $asResource = false)
            {
                if ($this->content === null && $this->bodyBlocks !== null) {
                    $buffer = fopen('php://temp', 'r+b');
                    if ($buffer === false) {
                        throw new RuntimeException('The stream body could not be buffered.');
                    }
                    foreach (($this->bodyBlocks)() as $block) {
                        fwrite($buffer, $block);
                    }
                    $this->content = $buffer;
                }

                return parent::getContent($asResource);
            }
        };
        $body = $request->getBody();
        $converted->readingTheBodyFrom(static function () use ($body): Generator {
            return self::blocksOf($body);
        });
        $converted->headers->add($request->getHeaders());

        return $converted;
    }

    /**
     * The blocks of a PSR-7 body, read with `read()` until `eof()`: data is yielded, a confirmed end ends
     * the blocks, and a read that throws — or returns nothing before the end — throws, so a body cut short
     * is never taken for a whole one. A seekable body is rewound first, as Symfony rewinds a body it
     * hands out; one that cannot seek is read from where it stands.
     *
     * @return Generator<int, string, mixed, void>
     */
    private static function blocksOf(StreamInterface $body): Generator
    {
        if ($body->isSeekable()) {
            try {
                $body->rewind();
            } catch (Throwable) {
                // A body that refuses to rewind is read from where it stands, as an unseekable one is.
            }
        }
        while (true) {
            try {
                $block = $body->read(DtoStreamReader::BLOCK_SIZE);
            } catch (Throwable $failure) {
                throw new RuntimeException('The stream body could not be read: ' . $failure->getMessage(), previous: $failure);
            }
            $ended = $body->eof();
            if ($block === '') {
                if ($ended) {
                    return;
                }
                throw new RuntimeException('The stream body could not be read: a read returned nothing before its end.');
            }
            yield $block;
            if ($ended) {
                return;
            }
        }
    }
}
