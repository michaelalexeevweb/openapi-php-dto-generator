<?php

declare(strict_types=1);

// Run only in a child process, by PortableRuntimeServicesTest: the DTOs and the runtime services copied
// beside them, with the vendor packages they need and WITHOUT this package's own classes — as an
// application that generated once and then removed the generator from its dependencies.
//
// argv: 1 the generated root (Dto/, Services/), 2 the vendor directory.
// Prints one JSON line: what each request came out as, and which of this package's classes were asked for.

namespace {
    use Composer\Autoload\ClassLoader;
    use Portable\Dto\TestPostRequest;
    use Portable\Services\DtoDeserializer;
    use Portable\Services\DtoNormalizer;
    use Symfony\Component\HttpFoundation\Request;

    $root = $argv[1];
    $vendor = $argv[2];
    $packagePrefix = 'OpenapiPhpDtoGenerator\\';
    $packageDirectory = dirname($vendor) . '/';

    require $vendor . '/composer/ClassLoader.php';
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
        if (!str_starts_with($class, $packagePrefix) && !str_starts_with($file, $packageDirectory . 'src/')) {
            $classMap[$class] = $file;
        }
    }
    $loader->addClassMap($classMap);
    $loader->setPsr4('Portable\Dto\\', [$root . '/Dto']);
    $loader->setPsr4('Portable\Services\\', [$root . '/Services']);
    $loader->register();
    foreach (require $vendor . '/composer/autoload_files.php' as $file) {
        require_once $file;
    }

    // Last in line: anything of this package's that is asked for is a dependency the copy did not cut.
    $asked = [];
    spl_autoload_register(static function (string $class) use (&$asked, $packagePrefix): void {
        if (str_starts_with($class, $packagePrefix)) {
            $asked[] = $class;
        }
    });

    $answers = [];
    foreach (['valid' => '{"id":1,"name":"gear","code":42}', 'invalid' => '{"id":1,"name":"gear","code":5}'] as $name => $json) {
        $request = Request::create(
            uri: '/api/test',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $json,
        );
        try {
            $dto = (new DtoDeserializer())->deserialize($request, TestPostRequest::class);
            $answers[$name] = ['accepted', $dto::class, (new DtoNormalizer())->toArray($dto)];
        } catch (RuntimeException $refusal) {
            $answers[$name] = ['refused', $refusal::class, $refusal->getMessage()];
        }
    }

    $loaded = array_values(array_filter(
        array: [...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()],
        callback: static fn(string $class): bool => str_starts_with($class, $packagePrefix),
    ));
    echo json_encode(['answers' => $answers, 'asked' => $asked, 'loaded' => $loaded], JSON_THROW_ON_ERROR), "\n";
}
