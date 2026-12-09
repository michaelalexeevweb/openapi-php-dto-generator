<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Contract;

/**
 * The sentences failures are reported with — a `sprintf()` format per {@see ValidationError}, its subject
 * first (`param "f"`, `param "f".0.g`, `body`), then the failure's parameters in the order the default
 * template ({@see ValidationError::template()}) names them.
 *
 * Runtime mode asks an implementation passed to `DtoValidator` (or `DtoDeserializer`, `DtoNormalizer`);
 * the framework modes read one at generation time (`--messages-class`) and write its sentences into the
 * trait they emit, which depends on nothing. A `match` over the enum without a `default` arm makes a code
 * added in a later version an error in the implementation rather than a silent English fallback.
 */
interface ValidationMessageTemplatesInterface
{
    public function template(ValidationError $error): string;
}
