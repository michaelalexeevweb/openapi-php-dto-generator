<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A runtime class whose schema judges keys it does not declare — `{properties: {a}, minProperties: 1}` —
 * while `additionalProperties` is not set admits `{"z": 1}` and keeps none of it: the DTO writes back `{}`,
 * which its own response check refuses. The generator says so once per class; an `additionalProperties`
 * schema (kept in `undeclaredProperties()`), `additionalProperties: false` or `unevaluatedProperties: false`
 * settles the keys, and a free-form object declares nothing to keep.
 */
final class UndeclaredKeysCountedWarningTest extends TestCase
{
    private const string WARNED = ' keys the class does not declare (additionalProperties is not set, so any key is admitted).';

    /** Either first sentence: `additionalProperties` absent, or `true`. */
    private const string ANY_FORM = ' keys the class does not declare (';

    private string $directory = '';

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            SoakHarness::deleteRecursively($this->directory);
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('warnedSchemas')]
    public function testAKeywordJudgingUndeclaredKeysIsWarnedOnce(array $schema, string $named): void
    {
        $warnings = $this->warningsFor(schemas: ['Widget' => $schema]);

        $this->assertSame(
            expected: ['Widget: ' . $named . self::WARNED],
            actual: array_values(array_map(
                static fn(string $warning): string => substr($warning, 0, strlen('Widget: ' . $named . self::WARNED)),
                array_filter($warnings, static fn(string $warning): bool => str_contains($warning, self::ANY_FORM)),
            )),
            message: implode("\n", $warnings),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function warnedSchemas(): iterable
    {
        $declared = ['type' => 'object', 'properties' => ['alpha' => ['type' => 'integer'], 'beta' => ['type' => 'string']]];

        yield 'minProperties' => [[...$declared, 'minProperties' => 1], 'minProperties: 1 counts'];
        yield 'maxProperties' => [[...$declared, 'maxProperties' => 1], 'maxProperties: 1 counts'];
        yield 'both bounds' => [[...$declared, 'minProperties' => 1, 'maxProperties' => 1], 'minProperties: 1, maxProperties: 1 count'];
        yield 'propertyNames' => [[...$declared, 'propertyNames' => ['maxLength' => 5]], 'propertyNames judges'];
        yield 'object enum with an undeclared key' => [[...$declared, 'enum' => [['alpha' => 1], ['gamma' => 1]]], 'enum judges'];
        yield 'object const with an undeclared key' => [[...$declared, 'const' => ['gamma' => 1]], 'const judges'];
        yield 'dependentSchemas counting keys' => [[...$declared, 'dependentSchemas' => ['alpha' => ['minProperties' => 2]]], 'dependentSchemas judges'];
        yield 'dependentSchemas naming an undeclared key' => [[...$declared, 'dependentSchemas' => ['alpha' => ['required' => ['gamma']]]], 'dependentSchemas judges'];
        yield 'patternProperties beside a bound' => [[...$declared, 'patternProperties' => ['^x-' => true], 'minProperties' => 1], 'minProperties: 1 counts'];
        yield 'in an allOf member' => [['allOf' => [$declared, ['minProperties' => 1]]], 'minProperties: 1 counts'];
        yield 'minProperties past the required keys' => [[...$declared, 'required' => ['alpha'], 'minProperties' => 2], 'minProperties: 2 counts'];
        yield 'minProperties of a readOnly required key' => [[
            'type' => 'object',
            'required' => ['alpha'],
            'properties' => ['alpha' => ['type' => 'integer', 'readOnly' => true], 'beta' => ['type' => 'string']],
            'minProperties' => 1,
        ], 'minProperties: 1 counts'];
        yield 'maxProperties beside required keys' => [[...$declared, 'required' => ['alpha', 'beta'], 'maxProperties' => 2], 'maxProperties: 2 counts'];
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('quietSchemas')]
    public function testUndeclaredKeysSettledOrNeverJudgedAreNotWarned(array $schema): void
    {
        $warnings = $this->warningsFor(schemas: ['Widget' => $schema]);

        $this->assertSame(
            expected: [],
            actual: array_values(array_filter($warnings, static fn(string $warning): bool => str_contains($warning, self::ANY_FORM))),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function quietSchemas(): iterable
    {
        $declared = ['type' => 'object', 'properties' => ['alpha' => ['type' => 'integer'], 'beta' => ['type' => 'string']]];

        yield 'additionalProperties schema' => [[...$declared, 'minProperties' => 1, 'additionalProperties' => ['type' => 'integer']]];
        yield 'additionalProperties false' => [[...$declared, 'minProperties' => 1, 'additionalProperties' => false]];
        yield 'unevaluatedProperties false' => [[...$declared, 'minProperties' => 1, 'unevaluatedProperties' => false]];
        yield 'closed in an allOf member' => [['allOf' => [[...$declared, 'additionalProperties' => false], ['minProperties' => 1]]]];
        yield 'patternProperties alone' => [[...$declared, 'patternProperties' => ['^x-' => true]]];
        yield 'minProperties 0' => [[...$declared, 'minProperties' => 0]];
        // Every payload carries `alpha`, so it has a key whatever else it sends, and so does the write-back.
        yield 'minProperties the required keys reach' => [[...$declared, 'required' => ['alpha'], 'minProperties' => 1]];
        yield 'minProperties the required keys of an allOf reach' => [['allOf' => [[...$declared, 'required' => ['alpha', 'beta']], ['minProperties' => 2]]]];
        yield 'dependentSchemas counting the required keys' => [[...$declared, 'required' => ['alpha', 'beta'], 'dependentSchemas' => ['alpha' => ['minProperties' => 2]]]];
        yield 'object const of declared keys' => [[...$declared, 'const' => ['alpha' => 1]]];
        yield 'dependentSchemas of declared keys' => [[...$declared, 'dependentSchemas' => ['alpha' => ['required' => ['beta']]]]];
        yield 'free-form object' => [['type' => 'object', 'minProperties' => 1, 'propertyNames' => ['maxLength' => 5]]];
        yield 'map' => [['type' => 'object', 'minProperties' => 1, 'additionalProperties' => ['type' => 'integer']]];
        yield 'map-shaped property' => [[
            'type' => 'object',
            'properties' => ['bag' => ['type' => 'object', 'minProperties' => 1, 'maxProperties' => 3]],
            'additionalProperties' => false,
        ]];
    }

    /** A class two bodies and a property reach, with three such keywords, is named in one warning. */
    public function testOneWarningPerClass(): void
    {
        $widget = ['$ref' => '#/components/schemas/Widget'];
        $warnings = $this->warningsFor(
            schemas: [
                'Widget' => [
                    'type' => 'object',
                    'properties' => ['alpha' => ['type' => 'integer']],
                    'minProperties' => 1,
                    'maxProperties' => 2,
                    'propertyNames' => ['maxLength' => 5],
                ],
                'Gadget' => ['type' => 'object', 'properties' => ['widget' => $widget, 'gamma' => ['type' => 'string']], 'minProperties' => 1],
            ],
            paths: [
                '/api/test/widgets' => ['post' => ['requestBody' => ['content' => ['application/json' => ['schema' => $widget]]], 'responses' => ['204' => ['description' => 'ok']]]],
                '/api/test/gadgets' => ['put' => ['requestBody' => ['content' => ['application/json' => ['schema' => $widget]]], 'responses' => ['204' => ['description' => 'ok']]]],
            ],
        );

        $warned = array_values(array_filter($warnings, static fn(string $warning): bool => str_contains($warning, self::ANY_FORM)));
        sort($warned);
        $this->assertCount(2, $warned, implode("\n", $warnings));
        $this->assertStringStartsWith('Gadget: minProperties: 1 counts' . self::WARNED, $warned[0]);
        $this->assertStringContainsString('the DTO writes back only "widget", "gamma";', $warned[0]);
        $this->assertStringStartsWith('Widget: minProperties: 1, maxProperties: 2, propertyNames judge' . self::WARNED, $warned[1]);
        $this->assertStringContainsString(
            'the DTO writes back only "alpha"; under minProperties: 1 its own response check can refuse that; under maxProperties: 2, '
                . 'propertyNames such a key can only get the request refused, the write-back never fails it.',
            $warned[1],
        );
    }

    /** `additionalProperties: true` admits any key and keeps none, as leaving it out does; the warning says which. */
    public function testAdditionalPropertiesTrueIsWarnedAsAdmittingAnyKey(): void
    {
        $warnings = $this->warningsFor(schemas: [
            'Widget' => ['type' => 'object', 'properties' => ['alpha' => ['type' => 'integer']], 'minProperties' => 1, 'additionalProperties' => true],
            'Gadget' => ['allOf' => [
                ['type' => 'object', 'properties' => ['beta' => ['type' => 'string']], 'additionalProperties' => true],
                ['maxProperties' => 1],
            ]],
        ]);

        $warned = array_values(array_filter($warnings, static fn(string $warning): bool => str_contains($warning, self::ANY_FORM)));
        sort($warned);
        $this->assertCount(2, $warned, implode("\n", $warnings));
        $this->assertStringStartsWith('Gadget: maxProperties: 1 counts keys the class does not declare (additionalProperties: true admits any key). Such a key is not kept', $warned[0]);
        $this->assertStringStartsWith('Widget: minProperties: 1 counts keys the class does not declare (additionalProperties: true admits any key). Such a key is not kept', $warned[1]);
    }

    /** The framework modes keep their own account of these keywords (README.support-matrix.md, divergences). */
    public function testTheFrameworkModesAreNotWarned(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            if ($mode === GenerationMode::Runtime) {
                continue;
            }
            $warnings = $this->warningsFor(
                schemas: ['Widget' => ['type' => 'object', 'properties' => ['alpha' => ['type' => 'integer']], 'minProperties' => 1]],
                mode: $mode->value,
            );
            $this->assertSame(
                expected: [],
                actual: array_values(array_filter($warnings, static fn(string $warning): bool => str_contains($warning, self::ANY_FORM))),
                message: $mode->value,
            );
            SoakHarness::deleteRecursively($this->directory);
            $this->directory = '';
        }
    }

    /** What the warning says, on the real services: `{"z": 1}` is accepted, written back as `{}` and refused there. */
    public function testTheWarnedKeyIsAcceptedButNotKept(): void
    {
        $namespace = 'KeysCounted' . bin2hex(random_bytes(4));
        $this->warningsFor(
            schemas: ['Widget' => ['type' => 'object', 'properties' => ['alpha' => ['type' => 'integer']], 'minProperties' => 1]],
            namespace: $namespace,
        );
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        $dto = (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"z":1}'),
            dtoClass: $namespace . '\Widget',
        );
        $this->assertSame([], (new DtoNormalizer())->toArray($dto));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('at least 1 property');
        (new DtoNormalizer())->validateAndNormalizeToArray($dto);
    }

    /**
     * @param array<string, mixed> $schemas
     * @param array<string, mixed> $paths
     * @return list<string>
     */
    private function warningsFor(array $schemas, array $paths = [], string $mode = 'runtime', ?string $namespace = null): array
    {
        $namespace ??= 'KeysCounted' . bin2hex(random_bytes(4));
        $this->directory = sys_get_temp_dir() . '/' . $namespace;
        $command = new GenerateDtoCommand();
        ob_start();
        try {
            $command->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => $paths,
                    'components' => ['schemas' => $schemas],
                ],
                outputDirectory: $this->directory,
                namespace: $namespace,
                mode: $mode,
            );
        } finally {
            ob_end_clean();
        }

        return array_values($command->getGenerationWarnings());
    }
}
