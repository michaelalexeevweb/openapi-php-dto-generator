<?php

declare(strict_types=1);

/*
 * Loads every class, interface, trait and enum under a directory in a fresh process, as an application's
 * autoloader would: `php load-generated-classes.php <project root> <directory> <mode>`. Prints `LOADED <n>`
 * when all of them load; a class that cannot — `extends` a class no file declares, a fatal error in its
 * body — ends the process with PHP's own message, which names the file.
 */

[, $root, $directory, $mode] = $argv;
require $root . '/vendor/autoload.php';
if ($mode === 'laravel' && !class_exists(Illuminate\Foundation\Http\FormRequest::class)) {
    require_once $root . '/tests/Laravel/Stub/form-request.php';
}

$classes = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
        continue;
    }
    $source = (string)file_get_contents($file->getPathname());
    if (
        preg_match('/^namespace ([^;]+);/m', $source, $namespace) !== 1
        || preg_match('/^(?:final |abstract |readonly )*(?:class|interface|trait|enum) (\w+)/m', $source, $declared) !== 1
    ) {
        fwrite(STDERR, 'UNPARSED ' . $file->getPathname() . "\n");
        exit(1);
    }
    $classes[strtolower($namespace[1] . '\\' . $declared[1])] = $file->getPathname();
}
spl_autoload_register(static function (string $class) use ($classes): void {
    $file = $classes[strtolower($class)] ?? null;
    if ($file !== null) {
        require_once $file;
    }
});
foreach ($classes as $class => $file) {
    require_once $file;
}
echo 'LOADED ' . count($classes) . "\n";
