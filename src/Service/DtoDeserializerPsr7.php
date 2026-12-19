<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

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
     * built here the way the bridge builds it (server values, query, attributes, cookies, headers),
     * with the body as a stream that reads the PSR-7 one. A stream body is not a form: there are no
     * uploads or form fields to carry over.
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

        $converted = new Request(
            query: $request->getQueryParams(),
            attributes: $request->getAttributes(),
            cookies: $request->getCookieParams(),
            server: array_replace($request->getServerParams(), $server),
            content: self::bodyResource($request->getBody()),
        );
        $converted->headers->add($request->getHeaders());

        return $converted;
    }

    /**
     * A PHP stream over a PSR-7 body: each `fread()` is a `read()` of the body, its end the body's
     * `eof()`. The stream wrapper is registered once per process under a name of this class, so a copy
     * of the runtime in another namespace registers its own; the body travels in the stream context of
     * each `fopen()`, never in the wrapper's class.
     *
     * @return resource
     */
    private static function bodyResource(StreamInterface $body)
    {
        $protocol = 'openapi-dto-psr7-' . hash('crc32b', self::class);
        if (!in_array($protocol, stream_get_wrappers(), true)) {
            stream_wrapper_register($protocol, self::bodyStreamWrapperClass());
        }
        $resource = fopen($protocol . '://body', 'rb', false, stream_context_create([$protocol => ['body' => $body]]));
        if ($resource === false) {
            throw new RuntimeException('The PSR-7 stream body could not be opened.');
        }

        return $resource;
    }

    /**
     * The class of the stream wrapper {@see bodyResource()} registers: written in place, so this
     * service stays one file to copy.
     *
     * @return class-string
     */
    private static function bodyStreamWrapperClass(): string
    {
        // PHP calls a stream wrapper's methods by these names; they cannot be camelCase.
        // phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps
        $wrapper = new class {
            /** @var resource|null set by PHP before stream_open() */
            public $context;

            private ?StreamInterface $body = null;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                $protocol = strstr($path, '://', true);
                $body = is_resource($this->context) && $protocol !== false
                    ? (stream_context_get_options($this->context)[$protocol]['body'] ?? null)
                    : null;
                if (!$body instanceof StreamInterface) {
                    return false;
                }
                $this->body = $body;

                return true;
            }

            public function stream_read(int $count): string
            {
                try {
                    return $this->openedBody()->read($count);
                } catch (Throwable $failure) {
                    throw new RuntimeException('The stream body could not be read: ' . $failure->getMessage(), previous: $failure);
                }
            }

            public function stream_eof(): bool
            {
                return $this->openedBody()->eof();
            }

            public function stream_tell(): int
            {
                return $this->openedBody()->tell();
            }

            /**
             * Symfony rewinds a request's body before it hands it out: a seekable body is rewound
             * with it, one that cannot seek is accepted only where it still stands at its start.
             */
            public function stream_seek(int $offset, int $whence): bool
            {
                $body = $this->openedBody();
                try {
                    if ($body->isSeekable()) {
                        $body->seek($offset, $whence);

                        return true;
                    }

                    return $offset === 0 && $whence === SEEK_SET && $body->tell() === 0;
                } catch (Throwable) {
                    return false;
                }
            }

            /**
             * @return array<string, int>
             */
            public function stream_stat(): array
            {
                return ['size' => $this->openedBody()->getSize() ?? 0];
            }

            private function openedBody(): StreamInterface
            {
                return $this->body ?? throw new RuntimeException('The PSR-7 stream body is not open.');
            }
        };
        // phpcs:enable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

        return $wrapper::class;
    }
}
