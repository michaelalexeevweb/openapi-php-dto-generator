<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use ReflectionClass;
use ReflectionClassConstant;

/**
 * Rules every generated document keeps, whatever schema it came from — checked over generated output as a whole
 * rather than one payload at a time, so that a whole family of bugs fails at once instead of one finding each:
 *
 * - no generated file is megabytes: unrolled cycles wrote one schema out to 79 MB before it stopped generating
 *   (5.3.8), a recursive class tens of megabytes in laravel (5.3.5);
 * - every `x-openapi-recurse` marker names a fold its class declares (`OPENAPI_RECURSIVE_SCHEMAS`): a marker
 *   with nothing behind it is judged by nothing;
 * - every `x-php-raw-object` is a schema: an empty one took any raw value as the class (5.3.8);
 * - every `x-php-instanceof` names a class, interface or enum that exists;
 * - symfony: inside a fold, where every value is the decoded array, and on a class's own `oneOf` / `anyOf` /
 *   `allOf`, which judge its payload view, a class branch carries the schema that array is judged by
 *   (`x-php-raw-object`) — bare, it refused every raw value (5.3.8, 5.3.9).
 *
 * The constants are read from the loaded classes; a file whose class does not load is not judged here.
 */
final class GeneratedOutputInvariants
{
    public const int MAX_FILE_BYTES = 2 * 1024 * 1024;

    private const array CONSTANTS = ['OPENAPI_VALIDATION_CONSTRAINTS', 'OPENAPI_RECURSIVE_SCHEMAS', 'OPENAPI_WIRE_SCHEMA', 'OPENAPI_WIRE_SCHEMAS'];

    /**
     * @return list<string> one line per broken rule, empty when the output keeps them all
     */
    public static function violations(string $directory, string $namespace, string $mode): array
    {
        $violations = [];
        foreach (glob($directory . '/*.php') ?: [] as $file) {
            $bytes = filesize($file);
            if ($bytes !== false && $bytes > self::MAX_FILE_BYTES) {
                $violations[] = sprintf('%s: %s is %.1f MB', $mode, basename($file), $bytes / 1048576);
            }
            $class = $namespace . '\\' . basename($file, '.php');
            if (!class_exists($class) && !trait_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            $folds = $reflection->hasConstant('OPENAPI_RECURSIVE_SCHEMAS') ? $reflection->getConstant('OPENAPI_RECURSIVE_SCHEMAS') : [];
            $foldNames = is_array($folds) ? array_keys($folds) : [];
            foreach (self::CONSTANTS as $constant) {
                if (!$reflection->hasConstant($constant) || $reflection->getReflectionConstant($constant)?->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach (self::nodeViolations(node: $reflection->getConstant($constant), foldNames: $foldNames, namespace: $namespace, path: $constant) as $violation) {
                    $violations[] = sprintf('%s: %s::%s', $mode, basename($file, '.php'), $violation);
                }
                if ($mode === 'symfony' && $constant === 'OPENAPI_RECURSIVE_SCHEMAS') {
                    foreach (self::bareClassBranches(node: $reflection->getConstant($constant), namespace: $namespace, path: $constant) as $violation) {
                        $violations[] = sprintf('%s: %s::%s', $mode, basename($file, '.php'), $violation);
                    }
                }
                // The class's own applicators judge its payload view, an array, as well.
                if ($mode === 'symfony' && $constant === 'OPENAPI_VALIDATION_CONSTRAINTS') {
                    foreach (self::bareClassBranches(node: self::ownApplicators($reflection->getConstant($constant)), namespace: $namespace, path: $constant) as $violation) {
                        $violations[] = sprintf('%s: %s::%s', $mode, basename($file, '.php'), $violation);
                    }
                    // A schema written out for the decoded array is all raw: a class branch inside it meets an array too.
                    foreach (self::rawObjectSchemas(node: $reflection->getConstant($constant), path: $constant) as $path => $rawObject) {
                        foreach (self::bareClassBranches(node: $rawObject, namespace: $namespace, path: $path) as $violation) {
                            $violations[] = sprintf('%s: %s::%s', $mode, basename($file, '.php'), $violation);
                        }
                    }
                }
            }
        }

        return $violations;
    }

    /**
     * The two lists that follow the document's order by design, sorted: the interfaces a class implements and
     * the members a union names. Subtypes of a discriminated base are found by walking the components, so
     * they are listed as the document lists them; nothing is decided by that order.
     */
    public static function withDocumentOrderedListsSorted(string $code): string
    {
        $sortedList = static function (string $list, string $separator): string {
            $names = array_map(trim(...), explode($separator, $list));
            sort($names);

            return implode($separator === ',' ? ', ' : $separator, $names);
        };

        $code = (string)preg_replace_callback(
            '/^((?:final )?(?:readonly )?class \w+(?: extends \w+)? implements )([^\n{]+)/m',
            static fn(array $match): string => $match[1] . $sortedList(rtrim($match[2]), ','),
            $code,
        );

        return (string)preg_replace_callback(
            '/^( \* Members: )(\S+)$/m',
            static fn(array $match): string => $match[1] . $sortedList($match[2], '|'),
            $code,
        );
    }

    /**
     * The applicator chain a class applies to its own object: `oneOf` / `anyOf` / `allOf` and their nested ones,
     * without what lies below a property or an item.
     *
     * @return array<string, mixed>
     */
    private static function ownApplicators(mixed $node, int $depth = 0): array
    {
        if (!is_array($node) || $depth > 16) {
            return [];
        }
        $chain = [];
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            foreach (is_array($node[$keyword] ?? null) ? $node[$keyword] : [] as $index => $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                $kept = array_intersect_key($branch, ['x-php-instanceof' => true, 'x-php-raw-object' => true]);
                $chain[$keyword][$index] = [...$kept, ...self::ownApplicators($branch, $depth + 1)];
            }
        }

        return $chain;
    }

    /**
     * Every `x-php-raw-object` in the tree, outermost only, by path.
     *
     * @return array<string, mixed>
     */
    private static function rawObjectSchemas(mixed $node, string $path): array
    {
        if (!is_array($node)) {
            return [];
        }
        if (array_key_exists('x-php-raw-object', $node)) {
            return [$path . '.x-php-raw-object' => $node['x-php-raw-object']];
        }
        $found = [];
        foreach ($node as $key => $child) {
            $found = [...$found, ...self::rawObjectSchemas(node: $child, path: $path . '.' . $key)];
        }

        return $found;
    }

    /**
     * Class branches without `x-php-raw-object` in a schema that only ever meets the decoded array. An enum is
     * a value, not an object, and needs none; nor does a branch the walk does not descend into (`x-php-raw-object`
     * itself is walked, being such a schema too).
     *
     * @return list<string>
     */
    private static function bareClassBranches(mixed $node, string $namespace, string $path): array
    {
        if (!is_array($node)) {
            return [];
        }
        $violations = [];
        $instanceOf = $node['x-php-instanceof'] ?? null;
        if (is_string($instanceOf) && $instanceOf !== '' && !array_key_exists('x-php-raw-object', $node)) {
            $name = str_contains($instanceOf, '\\') ? ltrim($instanceOf, '\\') : $namespace . '\\' . $instanceOf;
            if (!enum_exists($name)) {
                $violations[] = sprintf('%s: class branch "%s" with no x-php-raw-object where only raw values arrive', $path, $instanceOf);
            }
        }
        foreach ($node as $key => $child) {
            $violations = [...$violations, ...self::bareClassBranches(node: $child, namespace: $namespace, path: $path . '.' . $key)];
        }

        return $violations;
    }

    /**
     * @param list<int|string> $foldNames
     * @return list<string>
     */
    private static function nodeViolations(mixed $node, array $foldNames, string $namespace, string $path): array
    {
        if (!is_array($node)) {
            return [];
        }
        $violations = [];
        $recurse = $node['x-openapi-recurse'] ?? null;
        $holder = $node['x-openapi-fold-of'] ?? null;
        if (is_string($recurse) && $holder !== null) {
            // A fold another class holds (yii3, 5.4.0): that class must be a generated DTO holding it.
            $folds = is_string($holder) && class_exists($holder) && (new ReflectionClass($holder))->hasConstant('OPENAPI_RECURSIVE_SCHEMAS')
                ? (new ReflectionClassConstant($holder, 'OPENAPI_RECURSIVE_SCHEMAS'))->getValue()
                : null;
            if (!is_array($folds) || !is_array($folds[$recurse] ?? null)) {
                $violations[] = sprintf('%s: marker "%s" names %s, which holds no such fold', $path, $recurse, is_string($holder) ? $holder : get_debug_type($holder));
            }
        } elseif (is_string($recurse) && !in_array($recurse, $foldNames, true)) {
            $violations[] = sprintf('%s: marker "%s" names no fold of its class', $path, $recurse);
        }
        if (array_key_exists('x-php-raw-object', $node) && (!is_array($node['x-php-raw-object']) || $node['x-php-raw-object'] === [])) {
            $violations[] = sprintf('%s: empty x-php-raw-object', $path);
        }
        $instanceOf = $node['x-php-instanceof'] ?? null;
        if (is_string($instanceOf) && $instanceOf !== '') {
            $name = str_contains($instanceOf, '\\') ? ltrim($instanceOf, '\\') : $namespace . '\\' . $instanceOf;
            if (!class_exists($name) && !interface_exists($name) && !enum_exists($name)) {
                $violations[] = sprintf('%s: x-php-instanceof "%s" names nothing', $path, $instanceOf);
            }
        }
        foreach ($node as $key => $child) {
            $violations = [...$violations, ...self::nodeViolations(node: $child, foldNames: $foldNames, namespace: $namespace, path: $path . '.' . $key)];
        }

        return $violations;
    }
}
