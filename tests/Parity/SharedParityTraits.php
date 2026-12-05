<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

/**
 * Where the parity suites write the framework modes' shared traits, and what this process compiled of
 * them: one autoloader for every test class, which loads a trait from its namespace's current directory.
 */
final class SharedParityTraits
{
    /** @var array<string, string> traits namespace => the directory it is written in now */
    private static array $directories = [];

    /** @var array<string, array<string, string>> traits namespace => trait name => the bytes compiled */
    private static array $loaded = [];

    private static bool $autoloading = false;

    public static function place(string $namespace, string $directory): void
    {
        self::$directories[$namespace] = $directory;
        if (self::$autoloading) {
            return;
        }
        self::$autoloading = true;
        spl_autoload_register(static function (string $class): void {
            $separator = strrpos($class, '\\');
            if ($separator === false) {
                return;
            }
            $namespace = substr($class, 0, $separator);
            $directory = self::$directories[$namespace] ?? null;
            $file = $directory . '/' . substr($class, $separator + 1) . '.php';
            if ($directory === null || !is_file($file)) {
                return;
            }
            self::$loaded[$namespace][substr($class, $separator + 1)] = (string)file_get_contents($file);
            require_once $file;
        });
    }

    /**
     * The traits of `$namespace` this process compiled, by the path they are written at now.
     *
     * @return array<string, string>
     */
    public static function loadedIn(string $namespace): array
    {
        $files = [];
        foreach (self::$loaded[$namespace] ?? [] as $trait => $bytes) {
            $file = self::$directories[$namespace] . '/' . $trait . '.php';
            if (is_file($file)) {
                $files[$file] = $bytes;
            }
        }

        return $files;
    }
}
