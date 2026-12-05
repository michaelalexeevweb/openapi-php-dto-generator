<?php

declare(strict_types=1);

/**
 * Serves ONE request of {@see LongRunningScenario} in a process that has served nothing else, and prints
 * its outcome as JSON: the reference a long-lived worker must reproduce.
 *
 * Usage: php fresh-request.php <generated root> <mode:name>
 */

use OpenapiPhpDtoGenerator\Tests\Runtime\LongRunning\LongRunningScenario;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $root, $key] = $argv;
LongRunningScenario::registerAutoloader($root);

echo json_encode(LongRunningScenario::outcome($key, LongRunningScenario::services()), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
