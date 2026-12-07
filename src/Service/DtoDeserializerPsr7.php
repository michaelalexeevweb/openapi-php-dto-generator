<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use Generator;
use OpenapiPhpDtoGenerator\Contract\DtoDeserializerInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;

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
     * {@see DtoDeserializer::deserializeStream()}; the body is handed on as a stream, not read whole.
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
            request: $this->httpFoundationFactory->createRequest($request, true),
            itemType: $itemType,
            itemsNullable: $itemsNullable,
            itemTemporalFormat: $itemTemporalFormat,
        );
    }
}
