<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

/**
 * An integer-backed enum in a file of its own, so a test that names it loads it wherever it runs alone —
 * as Infection runs each test (`infection.json5`).
 */
enum IntBackedLevel: int
{
    case Low = 1;
    case High = 2;
}
