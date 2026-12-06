<?php

declare(strict_types=1);

/*
 * The child process of `InterpreterOracleTest::testWithoutIntlBothInterpretersReadAnIdnHostnameAlike()`:
 * run with `php -n` (no intl) and WITHOUT Composer's autoloader (no symfony/polyfill-intl-idn), so
 * `idn_to_ascii()` does not exist. Loads `src/` by its PSR-4 prefix and the generated traits and walkers
 * by file, runs every case through the runtime validator and each walker, and prints the messages as JSON.
 */

use OpenapiPhpDtoGenerator\Service\DtoValidator;

$input = json_decode((string)file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$source = $input['source'];

spl_autoload_register(static function (string $class) use ($source): void {
    $prefix = 'OpenapiPhpDtoGenerator\\';
    if (str_starts_with($class, $prefix)) {
        $file = $source . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$walkers = [];
foreach ($input['walkers'] as $mode => $walker) {
    foreach ($walker['files'] as $file) {
        require_once $file;
    }
    $walkers[$mode] = new $walker['class']();
}

$validator = new DtoValidator();
$outcomes = [];
foreach ($input['cases'] as $case) {
    $traits = [];
    foreach ($walkers as $mode => $walker) {
        $traits[$mode] = $walker->walk($case['value'], $case['schema']);
    }
    $outcomes[] = ['runtime' => $validator->validate('payload', $case['value'], $case['schema']), 'traits' => $traits];
}

echo json_encode(['idnToAscii' => function_exists('idn_to_ascii'), 'outcomes' => $outcomes], JSON_THROW_ON_ERROR);
