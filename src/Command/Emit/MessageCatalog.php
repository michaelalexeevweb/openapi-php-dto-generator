<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use ArgumentCountError;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;
use RuntimeException;
use ValueError;

/**
 * The validation trait's catalogue of failures: every {@see ValidationError} as the pattern that reads its
 * default sentence back into a code, a subject and parameters, and the sentence it is REPORTED with — the
 * default one, or the one `--messages-class` gives it.
 *
 * The interpreter keeps writing the default sentences inside the trait: they are what it compares, removes
 * duplicates of, and what the error key or violation path is read from. Only at the exit, where a message
 * leaves for the framework, is it read off and written again in the application's words
 * (`openApiMessage()`), and its code handed on where the framework has a place for one
 * (`openApiViolation()`). The runtime validator does the same with an instance of the interface; the trait
 * cannot depend on this package, so the words are written into it here, at generation time.
 *
 * @internal
 */
final readonly class MessageCatalog
{
    public function __construct(
        private ?ValidationMessageTemplatesInterface $templates,
    ) {
    }

    /**
     * The trait's constant and its two methods, indented as class members.
     */
    public function traitSection(): string
    {
        // A value a parameter style could not decode is the runtime deserializer's to report, never the
        // interpreter's: the trait judges schemas only.
        $errors = array_filter(ValidationError::cases(), static fn(ValidationError $error): bool => $error !== ValidationError::Unreadable);
        // The longest template that matches wins, as in `DtoValidator::violationReadOff()`: `%s must be %s`
        // takes only what nothing more specific does.
        usort($errors, static fn(ValidationError $a, ValidationError $b): int => strlen($b->template()) <=> strlen($a->template()));

        $entries = '';
        foreach ($errors as $error) {
            // The subject as the interpreter spells it first, so a name that spells a template is read
            // whole; any other spelling by the lazy pattern.
            $entries .= sprintf(
                "        %s => [%s, %s, %s],\n",
                var_export($error->value, true),
                var_export(DtoServiceSupport::templatePattern(template: $error->template(), subject: DtoServiceSupport::SUBJECT_PATH_PATTERN), true),
                var_export('/^' . str_replace('%s', '(.+?)', preg_quote($error->template(), '/')) . '$/s', true),
                var_export($this->ownTemplate($error), true),
            );
        }

        return <<<PHP
    /**
     * Every failure the interpreter reports, by code: the patterns that read its sentence back — the
     * subject spelled as the interpreter spells one, then any subject — and the sentence it leaves the
     * trait with — `sprintf()` formats, the subject first.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const array OPENAPI_MESSAGE_TEMPLATES = [
{$entries}    ];

    /**
     * A failure the interpreter reported, as data: its code (`type`, `required`, …), its subject
     * (`field "f".radius`, `payload`), the values its sentence names, and the sentence in the words this
     * trait was generated with. A sentence no pattern reads keeps its words, under the code `not_allowed`.
     *
     * @return array{code: string, subject: string, params: list<string>, message: string}
     */
    private static function openApiViolation(string \$error): array
    {
        foreach ([0, 1] as \$kind) {
            foreach (self::OPENAPI_MESSAGE_TEMPLATES as \$code => \$entry) {
                if (preg_match(\$entry[\$kind], \$error, \$match) === 1) {
                    \$params = array_values(array_slice(\$match, 2));
                    \$message = sprintf(\$entry[2], \$match[1], ...\$params);

                    return ['code' => (string)\$code, 'subject' => \$match[1], 'params' => \$params, 'message' => str_ends_with(\$message, '.') ? \$message : \$message . '.'];
                }
            }
        }

        return ['code' => 'not_allowed', 'subject' => \$error, 'params' => [], 'message' => str_ends_with(\$error, '.') ? \$error : \$error . '.'];
    }

    /**
     * The sentence a failure leaves the trait with — see `openApiViolation()`.
     */
    private static function openApiMessage(string \$error): string
    {
        return self::openApiViolation(\$error)['message'];
    }
PHP;
    }

    /**
     * The sentence `$error` is reported with: the application's, once it is proved to take the default
     * template's arguments — a format asking for more would throw inside the trait, mid-request.
     */
    private function ownTemplate(ValidationError $error): string
    {
        if ($this->templates === null) {
            return $error->template();
        }

        $template = $this->templates->template($error);
        // As many as the default template reads: `%s` in turn, `%2$s` by position.
        preg_match_all('/%(?:(\d+)\$)?s/', $error->template(), $placeholders);
        $positions = array_map(intval(...), array_filter($placeholders[1], static fn(string $position): bool => $position !== ''));
        $arguments = array_fill(0, max(count($placeholders[1]) - count($positions), $positions === [] ? 0 : max($positions)), 'x');
        try {
            sprintf($template, ...$arguments);
        } catch (ArgumentCountError | ValueError $exception) {
            throw new RuntimeException(
                message: sprintf(
                    '%s::template(ValidationError::%s) must be a sprintf() format of at most %d arguments (%s), got %s: %s',
                    $this->templates::class,
                    $error->name,
                    count($arguments),
                    var_export($error->template(), true),
                    var_export($template, true),
                    $exception->getMessage(),
                ),
                previous: $exception,
            );
        }

        return $template;
    }
}
