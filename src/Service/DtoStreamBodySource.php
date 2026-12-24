<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

/**
 * A request whose stream body arrives as the blocks of its own reads rather than as a PHP stream: the request
 * `DtoDeserializerPsr7` builds of a PSR-7 body. {@see DtoDeserializer::deserializeStream()} reads the blocks of
 * such a request and splits them into records as it splits a PHP stream ({@see DtoStreamReader}).
 *
 * A type, not a request attribute: an attribute is a value anyone who fills the request can set — a router, a
 * listener, a client's own key — and the body would then be whatever was put there.
 *
 * @internal
 */
interface DtoStreamBodySource
{
    /**
     * The blocks of the body: data is yielded, a confirmed end ends them, and a read that fails throws.
     *
     * @return iterable<string>
     */
    public function blocks(): iterable;
}
