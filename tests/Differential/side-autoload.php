<?php

declare(strict_types=1);

// The autoloader of one side of the differential, for a child process: the vendor packages of `$vendor`
// WITHOUT this package's own classes, then this package's namespace mapped to `$packageRoot/src` (the
// base checkout or the candidate) and whatever `$extra` maps (prefix => directory). Two versions of the
// package never share a process: their classes have the same names.

use Composer\Autoload\ClassLoader;

return static function (string $vendor, ?string $packageRoot, array $extra = []): void {
    $packagePrefix = 'OpenapiPhpDtoGenerator\\';
    $vendorPackageDirectory = dirname($vendor) . '/';

    require_once $vendor . '/composer/ClassLoader.php';
    $loader = new ClassLoader($vendor);
    foreach (require $vendor . '/composer/autoload_psr4.php' as $prefix => $paths) {
        if (!str_starts_with($prefix, $packagePrefix)) {
            $loader->setPsr4($prefix, $paths);
        }
    }
    foreach (require $vendor . '/composer/autoload_namespaces.php' as $prefix => $paths) {
        $loader->set($prefix, $paths);
    }
    $classMap = [];
    foreach (require $vendor . '/composer/autoload_classmap.php' as $class => $file) {
        if (!str_starts_with($class, $packagePrefix) && !str_starts_with($file, $vendorPackageDirectory . 'src/')) {
            $classMap[$class] = $file;
        }
    }
    $loader->addClassMap($classMap);
    if ($packageRoot !== null) {
        $loader->setPsr4($packagePrefix, [$packageRoot . '/src']);
    }
    foreach ($extra as $prefix => $directory) {
        $loader->setPsr4($prefix, [$directory]);
    }
    $loader->register();
    foreach (require $vendor . '/composer/autoload_files.php' as $file) {
        require_once $file;
    }
};
