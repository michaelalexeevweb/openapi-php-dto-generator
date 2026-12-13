<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\TestCase;

/**
 * A numeric keyword the document writes as a numeric string is reported once, at the JSON pointer of
 * the keyword, and read as the number (every mode enforces it since 3.2). A keyword that is no number at
 * all is a generation error since 3.2 — see `SpecDiagnosticsTest`. A document writing its numbers as
 * numbers gets no such warning.
 */
final class NumberSpellingWarningTest extends TestCase
{
    private string $output;

    protected function setUp(): void
    {
        $this->output = sys_get_temp_dir() . '/number-spelling-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->output . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->output);
    }

    public function testANumberWrittenOtherwiseIsReportedOnceWhereItStands(): void
    {
        $warnings = $this->warningsFor([
            'size' => ['type' => 'integer', 'minimum' => '5', 'maximum' => '9'],
            'label' => ['type' => 'string', 'maxLength' => '8', 'minLength' => '2'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => '8'], 'minItems' => '1'],
        ]);

        $this->assertSame(expected: [
            '"minimum" at #/components/schemas/Widget/properties/size/minimum is the string "5"; read as the number 5 — write it as a number.',
            '"maximum" at #/components/schemas/Widget/properties/size/maximum is the string "9"; read as the number 9 — write it as a number.',
            '"minLength" at #/components/schemas/Widget/properties/label/minLength is the string "2"; read as the number 2 — write it as a number.',
            '"maxLength" at #/components/schemas/Widget/properties/label/maxLength is the string "8"; read as the number 8 — write it as a number.',
            '"minItems" at #/components/schemas/Widget/properties/tags/minItems is the string "1"; read as the number 1 — write it as a number.',
            '"maxLength" at #/components/schemas/Widget/properties/tags/items/maxLength is the string "8"; read as the number 8 — write it as a number.',
        ], actual: $warnings);
    }

    public function testNumbersWrittenAsNumbersAndA30FlagAreNotReported(): void
    {
        $warnings = $this->warningsFor([
            'size' => ['type' => 'number', 'minimum' => 5, 'exclusiveMinimum' => true, 'maximum' => 9.5, 'multipleOf' => 0.5],
            // A property NAMED like a keyword is a name, and an example is data.
            'minimum' => ['type' => 'object', 'example' => ['maxLength' => 'x']],
        ]);

        $this->assertSame([], $warnings);
    }

    /**
     * @param array<string, mixed> $properties
     * @return list<string> the warnings about numbers
     */
    private function warningsFor(array $properties): array
    {
        $generator = new GenerateDtoCommand();
        $generator->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'Numbers', 'version' => '1'],
                'paths' => [],
                'components' => ['schemas' => ['Widget' => ['type' => 'object', 'properties' => $properties]]],
            ],
            outputDirectory: $this->output,
            namespace: 'Zoo\Numbers',
            mode: GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
        );

        return array_values(array_filter(
            array: $generator->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, 'number'),
        ));
    }
}
