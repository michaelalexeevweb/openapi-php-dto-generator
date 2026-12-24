<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * The emitted validation trait's copy of `DtoSchemaKeywords`, read from that class's own PHP source at
 * generation time. The runtime validator calls the kernel; each framework trait gets the same method
 * bodies as private methods of its own, so the trait still depends on nothing but PHP and its framework,
 * and the two cannot drift apart: there is one text.
 *
 * A method is copied token by token with exactly these rewrites:
 *
 * - `public static function isValidUuid(` → `private function isValidOpenApiUuid(` (the trait's name,
 *   {@see TRAIT_NAMES});
 * - `self::isValidUuid(` → `$this->isValidOpenApiUuid(`; a call to a HOOK goes to the method the trait
 *   brings itself ({@see HOST_HOOKS});
 * - `self::MAX_VALIDATION_DEPTH` → the trait's own constant;
 * - an imported class name → its fully qualified name (the trait file imports it again on its own).
 *
 * Anything else that refers outside the method — another class's member, `static::`, `$this`, a constant
 * of the kernel the trait does not have — stops generation with an exception rather than emit a trait
 * that cannot run.
 *
 * @internal
 */
final class KernelSource
{
    /**
     * Every kernel method the trait copies, by the name the trait gives it. The `OpenApi` infix keeps a
     * trait method from clashing with a method of the DTO that uses the trait.
     *
     * @var array<string, string>
     */
    public const array TRAIT_NAMES = [
        'isValidStringFormat' => 'isValidOpenApiStringFormat',
        'isValidDateFormat' => 'isValidOpenApiDateFormat',
        'isValidTimeFormat' => 'isValidOpenApiTimeFormat',
        'isValidUuid' => 'isValidOpenApiUuid',
        'isValidUri' => 'isValidOpenApiUri',
        'isValidIdnEmail' => 'isValidOpenApiIdnEmail',
        'isValidUriReference' => 'isValidOpenApiUriReference',
        'isValidUriTemplate' => 'isValidOpenApiUriTemplate',
        'isValidIri' => 'isValidOpenApiIri',
        'isValidIriReference' => 'isValidOpenApiIriReference',
        'isValidUriShape' => 'isValidOpenApiUriShape',
        'isValidDuration' => 'isValidOpenApiDuration',
        'isValidJsonPointer' => 'isValidOpenApiJsonPointer',
        'isValidRelativeJsonPointer' => 'isValidOpenApiRelativeJsonPointer',
        'isValidRegexFormat' => 'isValidOpenApiRegexFormat',
        'isValidHostname' => 'isValidOpenApiHostname',
        'isValidIdnHostname' => 'isValidOpenApiIdnHostname',
        'isValidIdnLabel' => 'isValidOpenApiIdnLabel',
        'isValidBase64' => 'isValidOpenApiBase64',
        'validateNumericFormat' => 'validateOpenApiNumericFormat',
        'validateIntegerFormat' => 'validateOpenApiIntegerFormat',
        'isDecimalMultiple' => 'isDecimalOpenApiMultiple',
        'decimalParts' => 'openApiDecimalParts',
        'stringifyNumber' => 'stringifyOpenApiNumber',
        'intConstraint' => 'openApiIntConstraint',
        'numericErrors' => 'openApiNumericErrors',
        'significantDigits' => 'openApiSignificantDigits',
        'lengthErrors' => 'openApiLengthErrors',
        'itemCountErrors' => 'openApiItemCountErrors',
        'propertyCountErrors' => 'openApiPropertyCountErrors',
        'containsCountErrors' => 'openApiContainsCountErrors',
        'uniqueItemsErrors' => 'openApiUniqueItemsErrors',
        'enumErrors' => 'openApiEnumErrors',
        'constErrors' => 'openApiConstErrors',
        'typeError' => 'openApiTypeError',
        'jsonTypeName' => 'openApiJsonTypeName',
        'unionMismatchError' => 'openApiUnionMismatchError',
        'notError' => 'openApiNotError',
        'contentDocument' => 'openApiContentDocument',
        'jsonValueFingerprint' => 'openApiJsonValueFingerprint',
        'schemaValue' => 'openApiSchemaValue',
        'memberSubject' => 'openApiMemberSubject',
        'equalsSchemaValue' => 'openApiEqualsSchemaValue',
        'decodeContent' => 'decodeOpenApiContent',
        'isJsonMediaType' => 'isOpenApiJsonMediaType',
        'contentShapeErrors' => 'openApiContentShapeErrors',
        'delimitPattern' => 'delimitOpenApiPattern',
    ];

    /**
     * Kernel methods whose answer is the host's: never copied. A copied method that calls one calls the
     * trait's own method of this name instead, which the interpreter renderer writes for its mode.
     *
     * @var array<string, string>
     */
    public const array HOST_HOOKS = [
        'isValidDateTimeFormat' => 'isValidOpenApiDateTimeFormat',
        'objectPayload' => 'normalizeOpenApiStructuralValue',
        'unicodePropertyName' => 'openApiUnicodePropertyName',
        'listStandsForObject' => 'openApiListStandsForObject',
    ];

    /**
     * Kernel methods only the runtime services call: neither copied nor called by a copied method.
     *
     * @var array<int, string>
     */
    public const array RUNTIME_ONLY = [
        'generatedDtoPayload', 'withCanonicalNumbers', 'canonicalNumber', 'withoutKeyword', 'constraintsAdmitNull',
        'schemaNullStance', 'compositionNullStance', 'allNullStances', 'typeAdmitsNull',
    ];

    /** @var array<string, string> */
    private const array TRAIT_CONSTANTS = [
        'MAX_VALIDATION_DEPTH' => 'OPENAPI_MAX_VALIDATION_DEPTH',
        'MAX_REPORTED_ERRORS' => 'OPENAPI_MAX_VALIDATION_ERRORS',
    ];

    /**
     * Copied method text by kernel method name, so a run renders each method once.
     *
     * @var array<string, string>
     */
    private array $rendered = [];

    /** @var array<string, string>|null short class name => fully qualified name, from the kernel's `use` lines */
    private ?array $imports = null;

    /**
     * The trait's copies of `$methods`, in the order given, each led by a blank line — the shape of a
     * section the interpreter renderer joins.
     */
    public function methods(string ...$methods): string
    {
        $rendered = '';
        foreach ($methods as $method) {
            $rendered .= "\n" . $this->method($method) . "\n";
        }

        return rtrim($rendered, "\n");
    }

    /**
     * One kernel method as the trait's private method, docblock included, indented as a class member.
     */
    public function method(string $method): string
    {
        if (array_key_exists($method, $this->rendered)) {
            return $this->rendered[$method];
        }
        if (!array_key_exists($method, self::TRAIT_NAMES)) {
            throw new RuntimeException(sprintf('DtoSchemaKeywords::%s() is not copied into the validation trait.', $method));
        }

        $reflection = new ReflectionMethod(DtoSchemaKeywords::class, $method);
        $file = (string)$reflection->getFileName();
        $lines = file($file);
        if ($lines === false) {
            throw new RuntimeException(sprintf('Cannot read %s.', $file));
        }
        $source = implode('', array_slice($lines, (int)$reflection->getStartLine() - 1, (int)$reflection->getEndLine() - (int)$reflection->getStartLine() + 1));
        $docComment = $reflection->getDocComment();

        $copied = ($docComment === false ? '' : '    ' . $docComment . "\n") . $this->rewrite(source: rtrim($source, "\n"), method: $method);

        // A message template is written in as its text: the copy names no class of this package.
        return $this->rendered[$method] = ValidationError::inline($copied);
    }

    private function rewrite(string $source, string $method): string
    {
        $tokens = token_get_all("<?php\n" . $source);
        array_shift($tokens);
        $significant = [];
        $positions = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $positions[$index] = count($significant);
                $significant[] = $index;
            }
        }
        $imports = $this->imports();

        $out = '';
        $inHeader = true;
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            $text = is_array($token) ? $token[1] : $token;
            $id = is_array($token) ? $token[0] : null;
            $position = $positions[$index] ?? null;
            $previous = is_int($position) && $position > 0 ? $tokens[$significant[$position - 1]] : null;
            $next = is_int($position) && array_key_exists($position + 1, $significant) ? $tokens[$significant[$position + 1]] : null;

            if ($inHeader) {
                // `public static function name(` → `private function traitName(`
                if ($id === T_PUBLIC) {
                    $out .= 'private';
                    continue;
                }
                if ($id === T_STATIC) {
                    // and the space after it
                    $index++;
                    continue;
                }
                if ($id === T_STRING && is_array($previous) && $previous[0] === T_FUNCTION) {
                    $out .= self::TRAIT_NAMES[$method];
                    $inHeader = false;
                    continue;
                }
                $out .= $text;
                continue;
            }

            if ($id === T_VARIABLE && $text === '$this') {
                throw new RuntimeException(sprintf('DtoSchemaKeywords::%s() uses $this; kernel methods are static.', $method));
            }
            if ($id === T_STATIC && is_array($next) && $next[0] === T_DOUBLE_COLON) {
                throw new RuntimeException(sprintf('DtoSchemaKeywords::%s() uses static::; use self::.', $method));
            }
            $globalImport = $id === T_STRING && array_key_exists($text, $imports) && !str_contains($imports[$text], '\\');
            // A message format is written in as its text when the trait file is (`ValidationError::inline()`) —
            // the `ValidationError::Case->template()` it replaces, and no other use of the class.
            $messageFormat = $id === T_STRING && $text === 'ValidationError' && self::readsATemplate(tokens: $tokens, significant: $significant, position: $position);
            if (($id === T_STRING || $id === T_NAME_QUALIFIED) && is_array($next) && $next[0] === T_DOUBLE_COLON && $text !== 'self' && !$globalImport && !$messageFormat) {
                throw new RuntimeException(sprintf('DtoSchemaKeywords::%s() refers to %s, which the trait cannot see.', $method, $text));
            }
            if ($id === T_STRING && $text === 'self' && is_array($next) && $next[0] === T_DOUBLE_COLON) {
                $memberPosition = $position + 2;
                $member = $tokens[$significant[$memberPosition]] ?? null;
                $afterMember = array_key_exists($memberPosition + 1, $significant) ? $tokens[$significant[$memberPosition + 1]] : null;
                if (!is_array($member) || $member[0] !== T_STRING) {
                    throw new RuntimeException(sprintf('DtoSchemaKeywords::%s() has an unexpected self:: reference.', $method));
                }
                $name = $member[1];
                if ($afterMember === '(') {
                    $target = self::TRAIT_NAMES[$name] ?? self::HOST_HOOKS[$name] ?? null;
                    if ($target === null) {
                        throw new RuntimeException(sprintf('DtoSchemaKeywords::%s() calls %s(), which the trait does not have.', $method, $name));
                    }
                    $out .= '$this->' . $target;
                } else {
                    $constant = self::TRAIT_CONSTANTS[$name] ?? null;
                    if ($constant === null) {
                        throw new RuntimeException(sprintf('DtoSchemaKeywords::%s() reads self::%s, which the trait does not have.', $method, $name));
                    }
                    $out .= 'self::' . $constant;
                }
                // Skip `::` and the member name: everything between was significant tokens only.
                $index = $significant[$memberPosition];
                continue;
            }
            if (
                $id === T_STRING
                && array_key_exists($text, $imports)
                && !(is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST], true))
            ) {
                $fullyQualified = $imports[$text];
                // `ValidationError` only as the template `inline()` writes out: a type or an `instanceof` would name
                // a class the trait cannot see.
                if (str_contains($fullyQualified, '\\') && ($fullyQualified !== ValidationError::class || !$messageFormat)) {
                    throw new RuntimeException(sprintf('DtoSchemaKeywords::%s() uses %s, which the trait cannot see.', $method, $fullyQualified));
                }
                $out .= '\\' . $fullyQualified;
                continue;
            }
            $out .= $text;
        }

        return $out;
    }

    /**
     * Whether the class name at `$position` opens `ValidationError::Case->template()`, the one use of it
     * `ValidationError::inline()` writes out; any other (`::from()`, `::Case->value`) would name a class the
     * trait cannot see, and fail only when that path runs.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     * @param list<int> $significant
     */
    private static function readsATemplate(array $tokens, array $significant, ?int $position): bool
    {
        if ($position === null) {
            return false;
        }
        $at = static function (int $offset) use ($tokens, $significant, $position): array|string|null {
            $index = $significant[$position + $offset] ?? null;

            return $index === null ? null : $tokens[$index];
        };
        $colons = $at(1);
        $case = $at(2);
        $arrow = $at(3);
        $member = $at(4);

        return is_array($colons) && $colons[0] === T_DOUBLE_COLON
            && is_array($case) && $case[0] === T_STRING
            && is_array($arrow) && $arrow[0] === T_OBJECT_OPERATOR
            && is_array($member) && $member[1] === 'template'
            && $at(5) === '(';
    }

    /**
     * @return array<string, string>
     */
    private function imports(): array
    {
        if ($this->imports !== null) {
            return $this->imports;
        }
        $source = (string)file_get_contents((string)(new ReflectionClass(DtoSchemaKeywords::class))->getFileName());
        preg_match_all('/^use ([A-Za-z0-9_\\\]+);$/m', $source, $matches);
        $imports = [];
        foreach ($matches[1] as $import) {
            $parts = explode('\\', $import);
            $imports[end($parts)] = $import;
        }

        return $this->imports = $imports;
    }
}
