<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;

/**
 * The validation trait's two families beside the walk (`SchemaInterpreterRenderer::interpreterFamilyTraitNames()`):
 * the keyword verdicts and the formats with `content*`. Almost all of it is `DtoSchemaKeywords` itself, copied
 * in by `KernelSource`; only the hooks the kernel leaves to its host (a Unicode property name, reading a
 * date-time) are written here. The walk calls these methods; they call nothing of it.
 *
 * Made by `SchemaInterpreterRenderer` for the run.
 *
 * @internal
 */
final readonly class InterpreterKernelSections
{
    /**
     * The RFC 3339 shape of a `format: date-time` string, as the interpreter checks it before its
     * patterns: an offset (`Z`, `z`, `+HH:MM` of a time of day) after an optional fraction, or one of
     * the two offset-less spellings every mode agrees on (`T` without a fraction, a space). yii3 also
     * checks a plain property's raw string against it.
     */
    public const string RFC3339_DATE_TIME_PATTERN = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}((\.\d+)?(Z|z|[+-]([01]\d|2[0-3]):[0-5]\d))?| \d{2}:\d{2}:\d{2})$/D';

    public function __construct(
        private KernelSource $kernel,
        private PhpEmission $emission,
    ) {
    }

    /**
     * The keyword verdicts, a trait of their own (`interpreterFamilyTraitNames()`): the walk calls them,
     * they call nothing of it.
     *
     * @return list<string>
     */
    public function keywordVerdictSections(): array
    {
        $sections = [];
        // The keyword verdicts themselves are the runtime validator's (`DtoSchemaKeywords`), copied in for the
        // keywords this interpreter can meet.
        $sections[] = $this->kernel->methods('constErrors');
        $sections[] = $this->kernel->methods('enumErrors');
        $sections[] = $this->kernel->methods('typeError');
        $sections[] = $this->kernel->methods('unionMismatchError', 'jsonTypeName');
        $sections[] = $this->kernel->methods('notError');
        $sections[] = $this->kernel->methods('itemCountErrors', 'propertyCountErrors', 'uniqueItemsErrors');
        $sections[] = $this->kernel->methods('containsCountErrors');
        $sections[] = $this->kernel->methods('jsonValueFingerprint');
        $sections[] = $this->kernel->methods('equalsSchemaValue', 'schemaValue');
        // Read helpers follow their own keywords: lengths/counts need the int reader, the numeric
        // bounds need the float one.
        $sections[] = $this->kernel->methods('intConstraint');

        $sections[] = $this->kernel->methods('lengthErrors');

        $sections[] = $this->kernel->methods('numericErrors', 'significantDigits');

        $sections[] = $this->kernel->methods('isDecimalMultiple', 'decimalParts');

        $sections[] = $this->kernel->methods('stringifyNumber');

        return $sections;
    }

    /**
     * The formats with `content*`, a trait of their own beside the keyword verdicts.
     *
     * @return list<string>
     */
    public function formatSections(InterpreterWalkOptions $options): array
    {
        $sections = [];
        $sections[] = $this->kernel->methods('contentDocument', 'decodeContent', 'isJsonMediaType');
        // `DtoSchemaKeywords::delimitPattern()` spells an ECMA-262 Unicode property name the way PCRE
        // reads it (`\p{Letter}` → `\p{L}`), and so does this copy.
        $sections[] = $this->kernel->methods('delimitPattern');
        $sections[] = $this->renderOpenApiUnicodePropertyNameMethod();
        // The checks are the runtime validator's own (`DtoSchemaKeywords`); only reading a date-time
        // is the mode's.
        $sections[] = $this->kernel->methods('isValidStringFormat', 'isValidDateFormat');
        $sections[] = $this->renderOpenApiDateTimeFormatMethod(readsDateTimeLeniently: $options->readsDateTimeLeniently, rendersWireTrait: $options->rendersWireTrait);
        $sections[] = $this->kernel->methods(
            'isValidTimeFormat',
            'isValidUuid',
            'isValidUri',
            'isValidIdnEmail',
            'isValidUriReference',
            'isValidUriTemplate',
            'isValidIri',
            'isValidIriReference',
            'isValidUriShape',
            'isValidDuration',
            'isValidJsonPointer',
            'isValidRelativeJsonPointer',
            'isValidRegexFormat',
            'isValidHostname',
            'isValidIdnHostname',
            'isValidIdnLabel',
            'isValidBase64',
        );

        $sections[] = $this->kernel->methods('validateNumericFormat', 'validateIntegerFormat');

        return $sections;
    }

    /**
     * The trait's side of the `DtoSchemaKeywords::unicodePropertyName()` hook: the kernel's
     * General_Category table written out as a `match`, so the two cannot drift apart.
     */
    private function renderOpenApiUnicodePropertyNameMethod(): string
    {
        $namesByShortName = [];
        foreach (DtoSchemaKeywords::UNICODE_GENERAL_CATEGORIES as $name => $shortName) {
            $namesByShortName[$shortName][] = var_export($name, true);
        }
        $arms = '';
        foreach ($namesByShortName as $shortName => $names) {
            $arms .= '            ' . implode(', ', $names) . ' => ' . var_export($shortName, true) . ",\n";
        }

        return <<<PHP

    private function openApiUnicodePropertyName(string \$name): string
    {
        // A General_Category value, alone or after `General_Category=` / `gc=`, by its short name; a
        // script after `Script=` / `sc=` by its bare name, which is how PCRE reads one; anything else
        // as written.
        \$parts = explode('=', \$name, 2);
        if (count(\$parts) === 2 && in_array(\$parts[0], ['Script', 'sc'], true)) {
            return \$parts[1];
        }
        if (count(\$parts) === 2 && !in_array(\$parts[0], ['General_Category', 'gc'], true)) {
            return \$name;
        }
        \$category = \$parts[count(\$parts) - 1];

        return match (\$category) {
{$arms}            default => \$category,
        };
    }
PHP;
    }

    /**
     * The trait's `isValidOpenApiDateTimeFormat()`: the one format check that is the mode's own rather
     * than `DtoSchemaKeywords`'s, because it follows how the mode reads a `DateTimeImmutable` property.
     *
     * @param bool $readsDateTimeLeniently whether the mode's own parser reads a `DateTimeImmutable`
     *                                     property loosely (Symfony), so a string date-time is judged by the
     *                                     shared patterns alone, with `t` and `z` in either case
     */
    private function renderOpenApiDateTimeFormatMethod(bool $readsDateTimeLeniently, bool $rendersWireTrait): string
    {
        return $readsDateTimeLeniently ? <<<'PHP'

    private function isValidOpenApiDateTimeFormat(string $value): bool
    {
        // This mode's serializer reads a date-time property with PHP's free-form parser, and RFC 3339
        // allows `t` and `z` in lower case: a value the interpreter meets as a string is held to the
        // shared patterns only, in either case, as loosely as the property beside it.
        // A fraction past the six digits PHP's `u` reads is cut, as the parser cuts it.
        $value = (string)preg_replace('/(\.\d{6})\d+/', '$1', strtoupper($value));
        foreach (['Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s.up', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) {
            if (\DateTimeImmutable::createFromFormat($format, $value) === false) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors === false) {
                return true;
            }
            if ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0) {
                return true;
            }
        }

        return false;
    }
PHP : <<<'PHP'

    private function isValidOpenApiDateTimeFormat(string $value): bool
    {
PHP . ($rendersWireTrait ? <<<'PHP'

        // A body judged as sent reads `t` and `z` in either case, as RFC 3339 and the runtime deserializer do.
        $value = strtoupper($value);
PHP : '') . <<<'PHP'

        // The shape first: PHP's `p` reads `+0200`, `+02`, `+25:00` and a zone name (`EST`) as offsets,
        // and the patterns below alone let all four through. An RFC 3339 offset (`Z`, `z`, `+HH:MM` of a
        // time of day) after an optional fraction, or one of the two offset-less spellings every mode
        // agrees on (`T` without a fraction, a space).
        if (preg_match(
PHP . $this->emission->phpStringLiteral(self::RFC3339_DATE_TIME_PATTERN) . <<<'PHP'
, $value) !== 1) {
            return false;
        }
        // The four shapes every mode agrees on, and a WARNING check per shape. `createFromFormat()`
        // alone is not a validator: it overflows silently, so `2026-13-45T99:99:99+00:00` parsed
        // clean and a payload the schema forbids was accepted. RFC 3339 sets no limit on the fraction
        // and PHP's `u` reads six digits: a longer one is cut to six first, as the reader cuts it.
        $value = (string)preg_replace('/(\.\d{6})\d+/', '$1', $value);
        foreach (['Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s.up', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) {
            if (\DateTimeImmutable::createFromFormat($format, $value) === false) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors === false) {
                return true;
            }
            if ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0) {
                return true;
            }
        }

        return false;
    }
PHP;
    }
}
