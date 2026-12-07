<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

/**
 * What a request body's media type name says about how it is read, shared by the generator and the
 * document checks.
 *
 * @internal
 */
final class MediaTypeNames
{
    private function __construct()
    {
    }

    /**
     * Whether a media type is a stream of JSON values whose OpenAPI 3.2 `itemSchema` describes one:
     * JSON lines ({@see isJsonLines()}) or a JSON text sequence ({@see isJsonSequence()}).
     */
    public static function isJsonStream(string $mediaType): bool
    {
        return self::isJsonLines($mediaType) || self::isJsonSequence($mediaType);
    }

    /**
     * Whether a media type is JSON one value per line: `application/x-ndjson`, `application/jsonl`
     * and the `application/x-jsonlines` some servers send.
     */
    public static function isJsonLines(string $mediaType): bool
    {
        return in_array(self::normalized($mediaType), ['application/x-ndjson', 'application/jsonl', 'application/x-jsonlines'], true);
    }

    /**
     * Whether a media type is a JSON text sequence (RFC 7464): `application/json-seq`.
     */
    public static function isJsonSequence(string $mediaType): bool
    {
        return self::normalized($mediaType) === 'application/json-seq';
    }

    private static function normalized(string $mediaType): string
    {
        return strtolower(trim(explode(';', $mediaType)[0]));
    }
}
