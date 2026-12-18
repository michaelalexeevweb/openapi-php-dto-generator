<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// The suite loads generated classes the short way — `require_once` over a directory listing — where an
// application has Composer's PSR-4 autoloader. A DTO that `use`s its namespace's validation trait can
// then come before the trait in that listing. The generator writes each trait (validation, wire format)
// next to every DTO that uses it, so it is looked for exactly there: beside the file being loaded. The
// validation trait's two parts (`…KeywordChecks`, `…FormatChecks`) are found beside the trait the same way.
spl_autoload_register(static function (string $class): void {
    $separator = strrpos($class, '\\');
    $namespace = $separator === false ? '' : substr($class, 0, $separator);
    $shortName = $separator === false ? $class : substr($class, $separator + 1);
    if (preg_match('/^(?:OpenApi(?:Symfony|Laravel|LaravelData|Yii3)(?:Validation|KeywordChecks|FormatChecks|WireFormat)|OpenApiWireValidation)$/D', $shortName) !== 1) {
        return;
    }
    foreach (array_reverse(get_included_files()) as $included) {
        $candidate = dirname($included) . DIRECTORY_SEPARATOR . $shortName . '.php';
        // The suite regenerates one directory under many namespaces, so the file may have been loaded
        // before, for another one: it is read again when it now declares this namespace's trait.
        $source = is_file($candidate) ? (string)file_get_contents($candidate) : '';
        if (preg_match('/^namespace ' . preg_quote($namespace, '/') . ';$/m', $source) !== 1) {
            continue;
        }
        require $candidate;

        return;
    }
});
