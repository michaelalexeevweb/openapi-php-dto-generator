<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;

/**
 * A failure is read back off its sentence — its code, subject and values — where the check wrote no
 * record of it: the framework modes' trait for every interpreter failure (the error key, the violation
 * path, the sentence in the application's words), the runtime for a refusal it was thrown. The subject
 * was matched lazily, so a property whose name spells a template (`e length must be at most 3
 * characters`) was cut at the words it holds: subject `f."e`, value `3 characters" length must …`.
 * A name holding a space is always quoted, so the subject is read as the validators spell one.
 */
final class TemplateWordsInANameParityTest extends TestCase
{
    private string $directory = '';

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            SoakHarness::deleteRecursively($this->directory);
        }
    }

    /**
     * @param list<string> $params
     */
    #[DataProvider('sentencesAndModes')]
    public function testTheSubjectIsReadWhole(string $mode, string $sentence, ValidationError $error, string $subject, array $params): void
    {
        if ($mode === GenerationMode::Runtime->value) {
            $violation = DtoServiceSupport::violationReadOff($sentence);
            $actual = [$violation->error->value, $violation->subject, $violation->params];
        } else {
            $read = (new ReflectionMethod($this->generatedClass($mode), 'openApiViolation'))->invoke(null, $sentence);
            self::assertIsArray($read);
            $actual = [$read['code'], $read['subject'], $read['params']];
        }

        $this->assertSame([$error->value, $subject, $params], $actual);
    }

    /**
     * @return iterable<string, array{string, string, ValidationError, string, list<string>}>
     */
    public static function sentencesAndModes(): iterable
    {
        $cases = [
            'maxLength' => [ValidationError::MaxLength, '"e length must be at most 3 characters"', ['3']],
            'minLength' => [ValidationError::MinLength, '"e length must be at least 3 characters"', ['3']],
            'maximum' => [ValidationError::Maximum, '"e must be less than or equal to 3"', ['3']],
            'type' => [ValidationError::Type, '"b must be of type string"', ['string']],
            'required' => [ValidationError::Required, '"c is required"', []],
            'pattern' => [ValidationError::Pattern, '"e must match pattern x"', ['^z']],
            'additional property' => [ValidationError::AdditionalProperty, '"a has additional property \"x\" which is not allowed"', ['y']],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($cases as $name => [$error, $member, $params]) {
                foreach (['f.', 'field "f".'] as $head) {
                    $subject = $head . $member;
                    yield $mode->value . ' / ' . $name . ' / ' . $head => [
                        $mode->value,
                        sprintf($error->template(), $subject, ...$params),
                        $error,
                        $subject,
                        $params,
                    ];
                }
            }
            yield $mode->value . ' / property name key' => [
                $mode->value,
                sprintf(ValidationError::MaxLength->template(), 'field "f" key "e length must be at most 1 characters"', '1'),
                ValidationError::MaxLength,
                'field "f" key "e length must be at most 1 characters"',
                ['1'],
            ];
        }
    }

    /**
     * @return class-string
     */
    private function generatedClass(string $mode): string
    {
        $namespace = 'TemplateWords' . str_replace('-', '', ucwords($mode, '-')) . bin2hex(random_bytes(4));
        $this->directory = sys_get_temp_dir() . '/' . $namespace;
        mkdir($this->directory);
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => [],
                    'components' => ['schemas' => ['Probe' => [
                        'type' => 'object',
                        'properties' => ['f' => ['type' => 'array', 'uniqueItems' => true, 'items' => ['type' => 'string']]],
                    ]]],
                ],
                outputDirectory: $this->directory,
                namespace: $namespace,
                mode: $mode,
            );
        } finally {
            ob_end_clean();
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (str_ends_with((string)$file, '.php')) {
                require_once (string)$file;
            }
        }
        /** @var class-string $class */
        $class = $namespace . '\Probe';

        return $class;
    }
}
