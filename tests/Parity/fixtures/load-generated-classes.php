<?php

declare(strict_types=1);

/**
 * Loads every class of a generated directory in a process of its own — `php load-generated-classes.php
 * <directory> <namespace>` — and exits non-zero when one does not: a class that does not link with its
 * traits or its parent is a fatal error the test process would not survive.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $directory, $namespace] = $argv;

if (!class_exists(Illuminate\Foundation\Http\FormRequest::class)) {
    require_once dirname(__DIR__, 2) . '/Laravel/Stub/form-request.php';
}

spl_autoload_register(static function (string $class) use ($directory, $namespace): void {
    $file = $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
    if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
        require_once $file;
    }
});

foreach (glob($directory . '/*.php') ?: [] as $file) {
    $class = $namespace . '\\' . basename($file, '.php');
    if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
        fwrite(STDERR, $class . " did not load\n");
        exit(1);
    }
}
