<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use Closure;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * What one walk of the wire reading learns about an object is the walk's own: an acceptance kept past the call
 * answered for an object the caller changed since, and a level the list fast path passed without counting made
 * one object's verdict near the depth limit depend on whether a sibling branch had judged it first.
 */
final class WalkAcceptancesScopeTest extends TestCase
{
    private string $root;

    private string $namespace;

    /** @var Closure(string): void */
    private Closure $autoload;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-acceptances-' . bin2hex(random_bytes(6));
        $this->namespace = 'Acceptances' . bin2hex(random_bytes(6));
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [
                    'Branch' => ['type' => 'object', 'properties' => [
                        'size' => ['type' => 'integer'],
                        'marks' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'twigs' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Branch']],
                    ]],
                    'Garden' => ['type' => 'object', 'properties' => ['trunk' => ['$ref' => '#/components/schemas/Branch']]],
                ]],
            ],
            outputDirectory: $this->root,
            namespace: $this->namespace,
        );
        $this->autoload = function (string $class): void {
            $file = $this->root . '/' . substr($class, strlen($this->namespace) + 1) . '.php';
            if (str_starts_with($class, $this->namespace . '\\') && is_file($file)) {
                require_once $file;
            }
        };
        spl_autoload_register($this->autoload);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoload);
        foreach (glob($this->root . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root);
    }

    public function testAnObjectChangedAfterAValidationIsJudgedAgain(): void
    {
        $twigs = [];
        for ($index = 0; $index < 30; ++$index) {
            $twigs[] = ['size' => $index, 'twigs' => [['size' => 1]]];
        }
        $body = json_decode((string)json_encode(['trunk' => ['size' => 1, 'twigs' => $twigs]]));
        $this->assertInstanceOf(stdClass::class, $body);
        $schema = [$this->namespace . '\Garden', 'getOpenApiSchema']();
        $this->assertIsArray($schema);
        $validator = (new DtoValidator())->judgingTheWire();
        $this->assertSame([], $validator->validate('body', $body, $schema));

        $body->trunk->twigs[3]->size = 'not a number';

        $expected = ['body.trunk.twigs.3.size must be of type integer.'];
        $this->assertSame($expected, (new DtoValidator())->judgingTheWire()->validate('body', $body, $schema), 'a fresh validator');
        $this->assertSame($expected, $validator->validate('body', $body, $schema), 'the validator that accepted it before');
    }

    /**
     * A chain of `allOf` that leaves the class one level short of the limit for its plain list's items: the
     * object is refused there whether it is judged alone or after a branch that judged it shallowly and failed.
     */
    #[DataProvider('readings')]
    public function testTheSameObjectAgainstTheSameBranchGetsOneVerdict(bool $wire): void
    {
        $branch = ['x-php-schema-of' => $this->namespace . '\Branch'];
        for ($level = 0; $level < 251; ++$level) {
            $branch = ['allOf' => [$branch]];
        }
        $alone = ['anyOf' => [$branch]];
        $afterAShallowJudge = ['anyOf' => [['allOf' => [['x-php-schema-of' => $this->namespace . '\Branch'], ['required' => ['absent']]]], $branch]];

        $verdicts = [];
        foreach (['alone' => $alone, 'after a shallow judge' => $afterAShallowJudge] as $label => $schema) {
            $twigs = [];
            for ($index = 0; $index < 30; ++$index) {
                $twigs[] = ['size' => $index, 'marks' => [1, 2]];
            }
            $json = (string)json_encode(['size' => 1, 'twigs' => $twigs]);
            $value = $wire ? json_decode($json) : json_decode($json, true);
            $validator = $wire ? (new DtoValidator())->judgingTheWire() : new DtoValidator();
            $errors = array_values(array_filter(
                $validator->validate('value', $value, $schema),
                static fn(string $error): bool => !str_contains($error, 'absent'),
            ));
            $verdicts[$label] = $errors === [] ? [] : $errors[0];
        }

        $this->assertSame('value.twigs.0.marks.0 exceeds 256 levels of schema nesting.', $verdicts['alone']);
        $this->assertSame($verdicts['alone'], $verdicts['after a shallow judge']);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function readings(): iterable
    {
        yield 'decoded objects, wire reading' => [true];
        yield 'arrays, default reading' => [false];
    }
}
