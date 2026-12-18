<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Closure;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The validation trait asked directly, at the edges no schema of the parity suites reaches on purpose:
 * the depth bound, the empty schema and a keyword it does not know. The framework-level parity suites
 * stay the main coverage; these pin what the walker itself answers. Symfony's trait walks with instance
 * methods, Laravel's with static ones, so both are asked.
 */
final class ValidationTraitEdgeCaseTest extends TestCase
{
    private const string OUTPUT_DIRECTORY = __DIR__ . '/output-validation-trait-edges';

    /** @var array<string, Closure(mixed, array<string, mixed>, int): array<int, string>> */
    private static array $walkers = [];

    public static function tearDownAfterClass(): void
    {
        self::deleteRecursively(self::OUTPUT_DIRECTORY);
        self::$walkers = [];
    }

    #[DataProvider('modes')]
    public function testAWalkPastTheDepthBoundIsReportedNotFollowed(string $mode): void
    {
        $walk = self::walker($mode);

        // 300 levels of `properties`, past the 256 the trait allows.
        $schema = ['type' => 'integer'];
        $value = 1;
        for ($level = 0; $level < 300; $level++) {
            $schema = ['type' => 'object', 'properties' => ['a' => $schema]];
            $value = ['a' => $value];
        }
        $errors = $walk($value, $schema, 0);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('exceeds maximum validation depth', $errors[0]);

        // Below the root the bound is not swallowed: it unwinds to the root walk, so no `not`, `if` or
        // `anyOf` on the way up can read an incomplete check as a mismatch.
        $thrown = null;
        try {
            $walk(['a' => 1], ['properties' => ['a' => ['type' => 'integer']]], 256);
        } catch (OverflowException $exception) {
            $thrown = $exception;
        }
        $this->assertInstanceOf(OverflowException::class, $thrown);

        // Well inside the bound the same shape is judged as usual: valid passes, invalid fails.
        $shallowSchema = ['type' => 'integer'];
        $shallowValue = 1;
        for ($level = 0; $level < 20; $level++) {
            $shallowSchema = ['type' => 'object', 'properties' => ['a' => $shallowSchema]];
            $shallowValue = ['a' => $shallowValue];
        }
        $this->assertSame([], $walk($shallowValue, $shallowSchema, 0));
        $this->assertNotSame([], $walk(self::replaceLeaf($shallowValue, 'x'), $shallowSchema, 0));
    }

    #[DataProvider('modes')]
    public function testTheEmptySchemaAcceptsEveryValue(string $mode): void
    {
        $walk = self::walker($mode);

        foreach ([null, true, 0, 1.5, '', 'text', [], [1, 2], ['k' => 'v']] as $value) {
            $this->assertSame([], $walk($value, [], 0), var_export($value, true));
        }
    }

    #[DataProvider('modes')]
    public function testAnUnknownKeywordIsIgnored(string $mode): void
    {
        $walk = self::walker($mode);

        $this->assertSame([], $walk(5, ['x-vendor' => ['type' => 'string'], 'frobnicate' => true], 0));
        // Beside a keyword it knows, only that keyword speaks.
        $this->assertSame([], $walk(5, ['type' => 'integer', 'frobnicate' => ['minimum' => 10]], 0));
        $this->assertCount(1, $walk('five', ['type' => 'integer', 'frobnicate' => ['minimum' => 10]], 0));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        yield 'symfony' => ['symfony'];
        yield 'laravel' => ['laravel'];
    }

    private static function replaceLeaf(mixed $value, mixed $leaf): mixed
    {
        return is_array($value) ? ['a' => self::replaceLeaf($value['a'], $leaf)] : $leaf;
    }

    /**
     * `validateOpenApiNode()` of the mode's generated trait, through a class that uses it and nothing else.
     * Generated once per mode: each namespace compiles its own copy of the trait.
     *
     * @return Closure(mixed, array<string, mixed>, int): array<int, string>
     */
    private static function walker(string $mode): Closure
    {
        if (array_key_exists($mode, self::$walkers)) {
            return self::$walkers[$mode];
        }

        $namespace = 'TraitEdges' . ucfirst(str_replace('-', '', $mode));
        $directory = self::OUTPUT_DIRECTORY . '/' . $mode;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1'],
                'paths' => [],
                'components' => ['schemas' => [
                    // A union of scalars: no framework spells `oneOf`, so the class needs the trait.
                    'Toy' => ['type' => 'object', 'properties' => ['size' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]]],
                ]],
            ],
            outputDirectory: $directory . '/out',
            namespace: $namespace,
            mode: $mode,
        );

        $trait = $mode === 'symfony' ? 'OpenApiSymfonyValidation' : 'OpenApiLaravelValidation';
        // Its two parts first: a trait's own `use` is resolved when it is declared.
        $prefix = substr($trait, 0, -strlen('Validation'));
        foreach ([$prefix . 'FormatChecks', $prefix . 'KeywordChecks', $trait] as $file) {
            require_once $directory . '/out/' . $file . '.php';
        }
        file_put_contents(filename: $directory . '/out/Walker.php', data: <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            final class Walker
            {
                use {$trait};

                /** @return array<string, mixed> */
                public function toOpenApiValidationPayload(): array
                {
                    return [];
                }
            }

            PHP);
        require_once $directory . '/out/Walker.php';
        $class = $namespace . '\Walker';

        $walk = $mode === 'symfony'
            ? Closure::bind(
                static fn(mixed $value, array $schema, int $depth): array => (new $class())->validateOpenApiNode($value, $schema, 'payload', $depth),
                null,
                $class,
            )
            : Closure::bind(
                static fn(mixed $value, array $schema, int $depth): array => $class::validateOpenApiNode($value, $schema, 'payload', $depth),
                null,
                $class,
            );
        self::$walkers[$mode] = $walk;

        return $walk;
    }

    private static function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? self::deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
