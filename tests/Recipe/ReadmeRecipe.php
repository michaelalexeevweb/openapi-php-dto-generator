<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Recipe;

use RuntimeException;

use function preg_match;
use function preg_match_all;
use function sprintf;

/**
 * Loads a class a README section shows as a recipe — the code an application copies — so a test drives
 * THAT code through the real framework, not a copy of it kept beside the test. Editing the recipe
 * without keeping it working is what fails.
 *
 * The block is written to a scratch file and required, as the application would autoload its copy.
 */
final class ReadmeRecipe
{
    /**
     * @param string $readme file name in the repository root, e.g. `README.symfony.md`
     * @param string $heading the heading line of the section that shows the class, e.g. `## Absent optional fields in the response`
     * @param string $className the short name of the class the block declares
     * @return class-string the fully qualified name of the loaded class
     */
    public static function load(string $readme, string $heading, string $className): string
    {
        $text = (string)file_get_contents(dirname(__DIR__, 2) . '/' . $readme);
        $start = strpos($text, "\n" . $heading . "\n");
        if ($start === false) {
            throw new RuntimeException(sprintf('%s has no section "%s".', $readme, $heading));
        }
        $level = strlen((string)strstr($heading, ' ', true));
        $section = substr($text, $start + strlen($heading) + 2);
        if (preg_match('/\n#{1,' . $level . '} /', $section, $next, PREG_OFFSET_CAPTURE) === 1) {
            $section = substr($section, 0, $next[0][1]);
        }

        preg_match_all('/```php\n(.*?)```/s', $section, $blocks);
        foreach ($blocks[1] as $block) {
            if (preg_match('/^(?:(?:final|abstract) )?class ' . preg_quote($className, '/') . '\b/m', $block) !== 1) {
                continue;
            }
            if (preg_match('/^namespace ([\w\\\]+);/m', $block, $namespace) !== 1) {
                throw new RuntimeException(sprintf('The %s recipe in %s declares no namespace.', $className, $readme));
            }
            $fqcn = $namespace[1] . '\\' . $className;
            if (!class_exists($fqcn, false)) {
                $directory = sys_get_temp_dir() . '/openapi-dto-readme-recipes';
                if (!is_dir($directory)) {
                    mkdir($directory, 0o755, true);
                }
                $file = $directory . '/' . md5($block) . '.php';
                file_put_contents($file, $block);
                require_once $file;
            }
            if (!class_exists($fqcn, false)) {
                throw new RuntimeException(sprintf('The %s recipe in %s did not declare %s.', $className, $readme, $fqcn));
            }

            return $fqcn;
        }

        throw new RuntimeException(sprintf('%s no longer shows the %s recipe under "%s".', $readme, $className, $heading));
    }
}
