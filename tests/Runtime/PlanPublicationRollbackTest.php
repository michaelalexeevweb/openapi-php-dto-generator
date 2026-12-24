<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GeneratedFilePublisher;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationPlan;
use OpenapiPhpDtoGenerator\Command\Generation\OwnershipProof;
use OpenapiPhpDtoGenerator\Command\Generation\PlannedDeletion;
use OpenapiPhpDtoGenerator\Command\Generation\PlannedFile;
use OpenapiPhpDtoGenerator\Command\Generation\PlannedFileKind;
use OpenapiPhpDtoGenerator\Command\Generation\RuntimeServiceCopies;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * One plan — an owned directory regenerated, a generated file outside it replaced, a new file in a new
 * directory, a stale service copy removed — carried out by the one executor. A failure injected at any
 * write or move (a removal is a move aside) leaves the tree exactly as it was.
 */
final class PlanPublicationRollbackTest extends TestCase
{
    private const string NOTE = '// auto-generated from an OpenAPI schema';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-rollback-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/out/old', 0o775, true);
        mkdir($this->root . '/mapped', 0o775, true);
        mkdir($this->root . '/shared', 0o775, true);
        file_put_contents($this->root . '/out/Old.php', "<?php\n" . self::NOTE . "\nfinal class Old {}\n");
        file_put_contents($this->root . '/out/old/Nested.php', "<?php\n" . self::NOTE . "\nfinal class Nested {}\n");
        file_put_contents($this->root . '/mapped/Mapped.php', "<?php\n" . self::NOTE . "\nfinal class Mapped { /* old */ }\n");
        file_put_contents($this->root . '/mapped/unrelated.txt', 'keep');
        file_put_contents(
            $this->root . '/shared/DtoDeserializerPsr7.php',
            (new RuntimeServiceCopies())->render(targetNamespace: 'Shared', withPsr7: true)['DtoDeserializerPsr7.php'],
        );
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    public function testThePlanIsCarriedOutWhole(): void
    {
        $counts = ['write' => 0, 'rename' => 0];
        $this->publisher(step: 'none', failAt: 0, counts: $counts)->publishPlan($this->plan());

        $tree = $this->tree($this->root);
        $this->assertSame(['mapped/', 'mapped/Mapped.php', 'mapped/deeper/', 'mapped/deeper/Fresh.php', 'mapped/unrelated.txt', 'out/', 'out/Widget.php', 'out/sub/', 'out/sub/Gadget.php', 'shared/'], array_keys($tree));
        $this->assertStringContainsString('new', $tree['mapped/Mapped.php']);
        $this->assertGreaterThan(0, $counts['write']);
        $this->assertGreaterThan(0, $counts['rename']);
    }

    #[DataProvider('steps')]
    public function testAFailureAtAnyStepLeavesTheTreeAsItWas(string $step): void
    {
        $counts = ['write' => 0, 'rename' => 0];
        $probe = $this->root . '-probe';
        SoakHarness::deleteRecursively($probe);
        // Count the steps on a copy: the plan is the same, only the root differs.
        $this->copyTree($this->root, $probe);
        $this->publisher(step: 'none', failAt: 0, counts: $counts)->publishPlan($this->plan($probe));
        SoakHarness::deleteRecursively($probe);
        $this->assertGreaterThan(0, $counts[$step]);

        $before = $this->tree($this->root);
        for ($failAt = 1; $failAt <= $counts[$step]; $failAt++) {
            $seen = ['write' => 0, 'rename' => 0];
            try {
                $this->publisher(step: $step, failAt: $failAt, counts: $seen)->publishPlan($this->plan());
                $this->fail(sprintf('%s %d of %d did not fail', $step, $failAt, $counts[$step]));
            } catch (RuntimeException $exception) {
                $this->assertStringNotContainsString('Rollback requires attention', $exception->getMessage());
            }
            $this->assertSame($before, $this->tree($this->root), sprintf('after a failed %s %d of %d', $step, $failAt, $counts[$step]));
            $this->assertSame([], glob($this->root . '/{,*/,*/*/}.openapi-*', GLOB_BRACE) ?: []);
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function steps(): iterable
    {
        yield 'write' => ['write'];
        yield 'rename' => ['rename'];
    }

    /**
     * A file outside every owned directory that did not exist before is removed again when a later step fails:
     * there is no backup to put back over it, so only its own removal undoes it.
     */
    public function testANewFileOutsideAnOwnedDirectoryIsRemovedWhenALaterStepFails(): void
    {
        $fresh = $this->root . '/mapped/Fresh.php';
        $mapped = $this->root . '/mapped/Mapped.php';
        $files = [];
        // Planned first, so it is installed before the move that fails.
        foreach ([$fresh => 'Fresh', $mapped => 'Mapped'] as $path => $class) {
            $files[$path] = new PlannedFile(
                path: $path,
                content: "<?php\n" . self::NOTE . "\nfinal class " . $class . " { /* new */ }\n",
                kind: PlannedFileKind::Dto,
                fqcn: 'Review\\' . $class,
            );
        }
        $before = $this->tree($this->root);
        // The first move onto the existing file fails — its install; putting its backup back succeeds.
        $failed = false;
        $publisher = new GeneratedFilePublisher(
            rename: static function (string $source, string $target) use ($mapped, &$failed): bool {
                if ($target === $mapped && !$failed) {
                    $failed = true;

                    return false;
                }

                return @rename($source, $target);
            },
        );

        try {
            $publisher->publishPlan(new GenerationPlan(inputDocuments: [], files: $files, ownedDirectories: []));
            $this->fail('the failing move did not fail');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Cannot move generated output', $exception->getMessage());
            $this->assertStringNotContainsString('Rollback requires attention', $exception->getMessage());
        }

        $this->assertFileDoesNotExist($fresh);
        $this->assertSame($before, $this->tree($this->root));
        $this->assertSame([], glob($this->root . '/{,*/,*/*/}.openapi-*', GLOB_BRACE) ?: []);
    }

    /** A removal the plan cannot prove is refused before anything changes. */
    public function testAnUnprovenRemovalIsRefusedBeforeAnythingChanges(): void
    {
        file_put_contents($this->root . '/shared/DtoDeserializerPsr7.php', "<?php\n\nnamespace Shared;\n\nfinal class DtoDeserializerPsr7\n{\n}\n");
        $before = $this->tree($this->root);

        try {
            (new GeneratedFilePublisher())->publishPlan($this->plan());
            $this->fail('an unproven removal was carried out');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Refusing to remove', $exception->getMessage());
        }
        $this->assertSame($before, $this->tree($this->root));
    }

    /**
     * @param array{write: int, rename: int} $counts
     */
    private function publisher(string $step, int $failAt, array &$counts): GeneratedFilePublisher
    {
        $failing = static function (string $kind) use ($step, $failAt, &$counts): bool {
            $counts[$kind]++;

            return $kind === $step && $counts[$kind] === $failAt;
        };

        return new GeneratedFilePublisher(
            rename: static fn(string $source, string $target): bool => !$failing('rename') && @rename($source, $target),
            write: static fn(string $path, string $content): bool => !$failing('write') && @file_put_contents($path, $content) === strlen($content),
        );
    }

    private function plan(?string $root = null): GenerationPlan
    {
        $root ??= $this->root;
        $files = [];
        foreach (
            [
                $root . '/out/Widget.php' => 'Widget',
                $root . '/out/sub/Gadget.php' => 'Gadget',
                $root . '/mapped/Mapped.php' => 'Mapped',
                $root . '/mapped/deeper/Fresh.php' => 'Fresh',
            ] as $path => $class
        ) {
            $files[$path] = new PlannedFile(
                path: $path,
                content: "<?php\n" . self::NOTE . "\nfinal class " . $class . " { /* new */ }\n",
                kind: PlannedFileKind::Dto,
                fqcn: 'Review\\' . $class,
            );
        }
        $stale = $root . '/shared/DtoDeserializerPsr7.php';

        return new GenerationPlan(
            inputDocuments: [],
            files: $files,
            ownedDirectories: [$root . '/out'],
            deletions: [$stale => new PlannedDeletion(path: $stale, reason: 'a runtime service this version no longer copies', proof: OwnershipProof::PackageCopy, namespace: 'Shared')],
        );
    }

    private function copyTree(string $from, string $to): void
    {
        mkdir($to, 0o775, true);
        foreach ($this->tree($from) as $relative => $content) {
            if ($content === '/' && str_ends_with($relative, '/')) {
                @mkdir($to . '/' . $relative, 0o775, true);
                continue;
            }
            @mkdir(dirname($to . '/' . $relative), 0o775, true);
            file_put_contents($to . '/' . $relative, $content);
        }
    }

    /**
     * Relative path => contents of every file, and `/` for every directory, sorted.
     *
     * @return array<string, string>
     */
    private function tree(string $directory, string $prefix = ''): array
    {
        $tree = [];
        foreach ((array)scandir($directory) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path)) {
                $tree[$prefix . $entry . '/'] = '/';
                $tree = [...$tree, ...$this->tree($path, $prefix . $entry . '/')];
            } else {
                $tree[$prefix . $entry] = (string)file_get_contents($path);
            }
        }
        ksort($tree);

        return $tree;
    }
}
