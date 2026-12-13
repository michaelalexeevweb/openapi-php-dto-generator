<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Laravel;

use Composer\InstalledVersions;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * `fromValidated()` documents the array it takes as `@param <Dto>Payload`, an exact wire-form array shape
 * the class declares with `@phpstan-type`. Measured against PHPStan itself, as a consumer's CI would run
 * it: a correct call passes, a missing required key and a wrong type are reported at level max, and a
 * typo key once array shapes are sealed (bleedingEdge, the PHPStan 3 default). The generated files must
 * carry no broken alias either — a self-reference and a two-class cycle included, which PHPStan refuses
 * as a "circular definition" when spelled as aliases.
 */
final class LaravelPayloadShapeTest extends TestCase
{
    private const string NAMESPACE = 'LvPayloadShape';

    /** Line => what the call there gets wrong; every other call in the caller is correct. */
    private const array WRONG_CALLS = [
        10 => 'typo key',
        11 => 'missing required key',
        12 => 'wrong type',
        13 => 'wrong type in a nested shape',
        14 => 'wrong type in a union member',
        15 => 'null for a key the schema does not let be null',
    ];

    private const string CALLER = <<<'PHP'
        <?php

        declare(strict_types=1);

        use LvPayloadShape\Widget;

        Widget::fromValidated(['status' => 'red', 'first-name' => 'a']);
        Widget::fromValidated(['status' => 'red', 'first-name' => 'a', 'message' => null, 'count' => 2, 'ratio' => 1, 'createdAt' => '2026-01-02T03:04:05Z', 'part' => ['tint' => 'x', 'owner' => ['status' => 'green']], 'parts' => [['tint' => 'y']], 'byName' => ['k' => ['tint' => 'z'], '702' => ['tint' => 'n']], "it's" => 'q', 'shade' => ['teal' => true], 'parent' => ['any' => 1]]);
        Widget::fromValidated(['status' => 'red', 'first-name' => 'a', 'shade' => ['olive' => 3]]);
        Widget::fromValidated(['status' => 'red', 'first-name' => 'a', 'mesage' => 'x']);
        Widget::fromValidated(['first-name' => 'a']);
        Widget::fromValidated(['status' => 'red', 'first-name' => 'a', 'count' => 'many']);
        Widget::fromValidated(['status' => 'red', 'first-name' => 'a', 'part' => ['tint' => 5]]);
        Widget::fromValidated(['status' => 'red', 'first-name' => 'a', 'shade' => ['teal' => 1]]);
        Widget::fromValidated(['status' => 'red', 'first-name' => 'a', 'count' => null]);

        /** @param array{a: int} $value */
        function sealedShapeProbe(array $value): void {}
        sealedShapeProbe(['a' => 1, 'b' => 2]);

        PHP;

    /** The line of the probe that tells whether the PHPStan at hand seals an array shape at all. */
    private const int SEALED_PROBE_LINE = 19;

    /** The oldest PHPStan known to seal shapes under bleeding edge; 2.1.35 (the lowest set) does not. */
    private const string SEALING_PHPSTAN = '2.3.7';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/openapi-dto-laravel-payload-shape-' . getmypid();
        $this->removeDirectory();
        mkdir($this->directory . '/generated', 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory();
    }

    public function testPhpStanChecksTheArrayFromValidatedTakes(): void
    {
        (new GenerateDtoCommand())->generateFromArray(
            openApi: $this->spec(),
            outputDirectory: $this->directory . '/generated',
            namespace: self::NAMESPACE,
            mode: GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL,
        );
        file_put_contents($this->directory . '/caller.php', self::CALLER);

        $widget = (string)file_get_contents($this->directory . '/generated/Widget.php');
        // The two-class cycle keeps the shape on one edge and widens the other; the self-reference widens.
        $this->assertStringContainsString('part?: GadgetPayload', $widget);
        $this->assertStringContainsString('parent?: array<string, mixed>', $widget);
        $this->assertStringContainsString("'first-name': string", $widget);
        $this->assertStringContainsString('shade?: OlivePayload|TealPayload', $widget);
        $this->assertStringContainsString('@param WidgetPayload $data', $widget);
        $this->assertStringContainsString('owner?: array<string, mixed>', (string)file_get_contents($this->directory . '/generated/Gadget.php'));

        $sealed = $this->analyse(bleedingEdge: true);
        // A PHPStan that does not seal shapes even under bleeding edge cannot see the typo key, whatever the
        // generator writes: the probe beside the calls says which kind is installed.
        $seals = array_key_exists(self::SEALED_PROBE_LINE, $sealed['caller']);
        if (version_compare((string)InstalledVersions::getVersion('phpstan/phpstan'), self::SEALING_PHPSTAN, '>=')) {
            $this->assertTrue($seals, 'this PHPStan seals array shapes under bleeding edge: ' . json_encode($sealed['caller']));
        }
        $this->assertSame(
            expected: $seals ? [...array_keys(self::WRONG_CALLS), self::SEALED_PROBE_LINE] : array_values(array_diff(array_keys(self::WRONG_CALLS), [10])),
            actual: array_keys($sealed['caller']),
            message: 'reported caller lines (sealed shapes): ' . json_encode($sealed['caller']),
        );
        $this->assertSame([], $sealed['aliasErrors'], 'a generated alias PHPStan refuses');

        // Stable PHPStan 2 reads an array shape as unsealed: everything but the typo key is still caught.
        $stable = $this->analyse(bleedingEdge: false);
        $this->assertSame(
            expected: array_values(array_diff(array_keys(self::WRONG_CALLS), [10])),
            actual: array_values(array_diff(array_keys($stable['caller']), [10, self::SEALED_PROBE_LINE])),
            message: 'reported caller lines (stable): ' . json_encode($stable['caller']),
        );
    }

    /**
     * @return array{caller: array<int, string>, aliasErrors: list<string>}
     */
    private function analyse(bool $bleedingEdge): array
    {
        $root = dirname(__DIR__, 2);
        $config = $this->directory . '/phpstan.neon';
        file_put_contents(filename: $config, data: implode(separator: "\n", array: [
            ...($bleedingEdge ? ['includes:', '    - ' . $root . '/vendor/phpstan/phpstan/conf/bleedingEdge.neon'] : []),
            'parameters:',
            '    level: max',
            '    paths:',
            '        - ' . $this->directory . '/caller.php',
            '        - ' . $this->directory . '/generated',
            '',
        ]));
        exec(
            command: sprintf(
                '%s %s analyse -c %s --no-progress --error-format=json --memory-limit=1G 2>/dev/null',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($root . '/vendor/bin/phpstan'),
                escapeshellarg($config),
            ),
            output: $output,
        );
        $report = json_decode(implode("\n", $output), true);
        $this->assertIsArray($report, implode("\n", $output));

        $caller = [];
        $aliasErrors = [];
        foreach ($report['files'] ?? [] as $file => $result) {
            foreach ($result['messages'] as $message) {
                if (str_ends_with((string)$file, '/caller.php')) {
                    $caller[(int)$message['line']] = (string)$message['message'];
                } elseif (str_starts_with((string)($message['identifier'] ?? ''), 'typeAlias.') || str_contains((string)$message['message'], 'Payload:')) {
                    $aliasErrors[] = $file . ':' . $message['line'] . ' ' . $message['message'];
                }
            }
        }
        ksort($caller);

        return ['caller' => $caller, 'aliasErrors' => $aliasErrors];
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Widget' => [
                        'type' => 'object',
                        'required' => ['status', 'first-name'],
                        'properties' => [
                            'status' => ['type' => 'string', 'enum' => ['red', 'green']],
                            'first-name' => ['type' => 'string'],
                            'message' => ['type' => ['string', 'null']],
                            'count' => ['type' => 'integer'],
                            'ratio' => ['type' => 'number'],
                            'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                            'part' => ['$ref' => '#/components/schemas/Gadget'],
                            'parts' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Gadget']],
                            'byName' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Gadget']],
                            'parent' => ['$ref' => '#/components/schemas/Widget'],
                            "it's" => ['type' => 'string'],
                            'shade' => ['oneOf' => [['$ref' => '#/components/schemas/Olive'], ['$ref' => '#/components/schemas/Teal']]],
                        ],
                    ],
                    'Gadget' => [
                        'type' => 'object',
                        'required' => ['tint'],
                        'properties' => [
                            'tint' => ['type' => 'string'],
                            'owner' => ['$ref' => '#/components/schemas/Widget'],
                        ],
                    ],
                    'Olive' => ['type' => 'object', 'required' => ['olive'], 'properties' => ['olive' => ['type' => 'integer']]],
                    'Teal' => ['type' => 'object', 'required' => ['teal'], 'properties' => ['teal' => ['type' => 'boolean']]],
                ],
            ],
        ];
    }

    private function removeDirectory(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            iterator: new RecursiveDirectoryIterator($this->directory, RecursiveDirectoryIterator::SKIP_DOTS),
            mode: RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() ? rmdir((string)$entry) : unlink((string)$entry);
        }
        rmdir($this->directory);
    }
}
