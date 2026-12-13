<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\Emit\KernelSource;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use RuntimeException;

/**
 * `DtoSchemaKeywords` is copied into every framework mode's validation trait (`KernelSource`), and that
 * trait may depend on nothing but PHP and its framework. So each copied method is read back here as the
 * trait gets it: every class it names is one of PHP's own, every function it calls is internal, and it
 * calls no kernel method the trait does not have. A kernel method nobody classified fails too — a new
 * check has to say whether the trait copies it, brings its own (a hook) or never needs it.
 */
final class SchemaKeywordsKernelTest extends TestCase
{
    public function testEveryKernelMethodIsCopiedHookedOrRuntimeOnly(): void
    {
        $classified = [...array_keys(KernelSource::TRAIT_NAMES), ...array_keys(KernelSource::HOST_HOOKS), ...KernelSource::RUNTIME_ONLY];
        $declared = array_map(
            callback: static fn(ReflectionMethod $method): string => $method->getName(),
            array: (new ReflectionClass(DtoSchemaKeywords::class))->getMethods(),
        );
        sort($classified);
        sort($declared);

        $this->assertSame($declared, $classified);
        foreach ((new ReflectionClass(DtoSchemaKeywords::class))->getMethods() as $method) {
            $this->assertTrue($method->isStatic() && $method->isPublic(), $method->getName() . ' is not public static');
        }
    }

    public function testACopiedMethodNamesOnlyPhpItselfAndTheTrait(): void
    {
        $kernel = new KernelSource();
        $traitMethods = [...array_values(KernelSource::TRAIT_NAMES), ...array_values(KernelSource::HOST_HOOKS)];
        foreach (array_keys(KernelSource::TRAIT_NAMES) as $method) {
            $copy = $kernel->method($method);
            $this->assertStringContainsString('private function ' . KernelSource::TRAIT_NAMES[$method] . '(', $copy);
            $this->assertDoesNotMatchRegularExpression('/^\s*public /m', $copy);
            $this->assertStringNotContainsString('static function', $copy);

            $tokens = array_values(array_filter(
                array: token_get_all("<?php\n" . $copy),
                callback: static fn(mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));
            foreach ($tokens as $index => $token) {
                if (!is_array($token)) {
                    continue;
                }
                if ($token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_NAME_QUALIFIED) {
                    $class = ltrim($token[1], '\\');
                    $this->assertTrue(
                        condition: (class_exists($class) || interface_exists($class)) && (new ReflectionClass($class))->isInternal(),
                        message: sprintf('%s() names %s, which is not a class of PHP itself', $method, $class),
                    );
                }
                if ($token[0] !== T_STRING || ($tokens[$index + 1] ?? null) !== '(') {
                    continue;
                }
                $before = $tokens[$index - 1] ?? null;
                if (is_array($before) && $before[0] === T_OBJECT_OPERATOR) {
                    $this->assertContains($token[1], [...$traitMethods, 'format'], sprintf('%s() calls ->%s()', $method, $token[1]));

                    continue;
                }
                if (is_array($before) && in_array($before[0], [T_FUNCTION, T_DOUBLE_COLON], true)) {
                    continue;
                }
                $this->assertTrue(
                    condition: function_exists($token[1]) && (new ReflectionFunction($token[1]))->isInternal(),
                    message: sprintf('%s() calls %s(), which is not a function of PHP itself', $method, $token[1]),
                );
            }
        }
    }

    /**
     * Only `ValidationError::Case->template()` is written out as text in the copy; any other use of the class
     * names one the trait cannot see, and is refused when the trait is written, not when that path runs.
     */
    public function testTheCopyTakesAMessageFormatOnlyAsItsTemplate(): void
    {
        $rewrite = new ReflectionMethod(KernelSource::class, 'rewrite');
        $kernel = new KernelSource();
        $method = "    public static function typeError(): string\n    {\n        return %s;\n    }";

        $copy = $rewrite->invoke($kernel, sprintf($method, 'ValidationError::Type->template()'), 'typeError');
        $this->assertIsString($copy);
        $this->assertStringContainsString('ValidationError::Type->template()', $copy);

        foreach (['ValidationError::Type->value', '$value instanceof ValidationError'] as $use) {
            $refused = null;
            try {
                $rewrite->invoke($kernel, sprintf($method, $use), 'typeError');
            } catch (RuntimeException $exception) {
                $refused = $exception->getMessage();
            }
            $this->assertIsString($refused, $use . ' must be refused');
            $this->assertMatchesRegularExpression('/ValidationError.*which the trait cannot see/', $refused);
        }
    }
}
