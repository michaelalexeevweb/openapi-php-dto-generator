<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A validator built from `rules()` alone judges the payload by the wire schema through one rule, written under
 * a key of the class. It stepped aside for every payload in two classes: the first property's name held a dot
 * (the rule compared Laravel's `meta.version` with its own `meta\.version`), or the class had no property to
 * write it under (`rules()` was empty).
 */
final class LaravelWireJudgeKeyTest extends TestCase
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $invalid
     * @param array<string, mixed> $valid
     */
    #[DataProvider('judgedClasses')]
    public function testTheRulesAloneJudgeThePayload(string $mode, array $schema, array $invalid, array $valid): void
    {
        $namespace = 'LvJudgeKey' . bin2hex(random_bytes(4));
        $directory = sys_get_temp_dir() . '/' . $namespace;
        mkdir($directory);
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'components' => ['schemas' => ['Probe' => $schema]],
                ],
                outputDirectory: $directory,
                namespace: $namespace,
                mode: $mode,
            );
            foreach ([...glob($directory . '/*/*.php') ?: [], ...glob($directory . '/*.php') ?: []] as $file) {
                require_once $file;
            }
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$namespace . '\Probe', 'rules']);
            $factory = new Factory(new Translator(new ArrayLoader(), 'en'));

            $this->assertFalse($factory->make($invalid, $rules)->passes(), 'the payload the schema refuses');
            $this->assertTrue($factory->make($valid, $rules)->passes(), 'the payload the schema accepts');
        } finally {
            foreach ([...glob($directory . '/*/*') ?: [], ...glob($directory . '/*') ?: []] as $entry) {
                is_dir($entry) ? rmdir($entry) : unlink($entry);
            }
            rmdir($directory);
        }
    }
    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>, array<string, mixed>}>
     */
    public static function judgedClasses(): iterable
    {
        $dotted = [
            'type' => 'object',
            'required' => ['meta.version'],
            'properties' => ['meta.version' => ['type' => 'string', 'minLength' => 3]],
        ];
        $keyless = ['type' => 'object', 'minProperties' => 2, 'additionalProperties' => ['type' => 'integer']];

        yield 'laravel, a dotted first property' => ['laravel', $dotted, ['meta.version' => 'x'], ['meta.version' => 'xyz']];
        yield 'laravel, no property' => ['laravel', $keyless, ['a' => 1], ['a' => 1, 'b' => 2]];
        yield 'laravel-data, no property' => ['laravel-data', $keyless, ['a' => 1], ['a' => 1, 'b' => 2]];
    }
}
