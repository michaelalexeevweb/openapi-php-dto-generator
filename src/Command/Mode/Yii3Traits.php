<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;

/**
 * The two traits yii3 mode generates per namespace: the wire-format trait (the data-set contract, the
 * wire form, and the raw checks a property's `#[Callback]` names) and the validation trait (the
 * interpreter entry and its result builder). The names of those raw checks are constants here, read by
 * `Yii3NativeRules` and `Yii3Emitter` where a rule names one.
 *
 * Asked by `Yii3Emitter` only; asks nothing back and keeps no state. Made with the emitter.
 *
 * @internal
 */
final class Yii3Traits
{
    /**
     * The public static check a list-of-objects property's raw `#[Validate]` calls — see
     * `validationAttributes()`.
     */
    public const string LIST_SHAPE_METHOD = 'validateOpenApiListShape';

    /**
     * The public static check the raw `Each` of a list-of-objects property runs on every item — see
     * `validationAttributes()`.
     */
    public const string OBJECT_ITEM_METHOD = 'validateOpenApiObjectItem';

    /**
     * The public static check the `Each` of a list of generated classes runs on every built item: the
     * item's own validation, as `Nested` runs it, while the validation's failures are below the cap — see
     * `nestedItemMethodBody()`.
     */
    public const string NESTED_ITEM_METHOD = 'validateOpenApiNestedItem';

    /**
     * The public static check the raw `Integer` of an integer property runs next: that the digits fit
     * an int — see `integerRangeMethodBody()`.
     */
    public const string INTEGER_RANGE_METHOD = 'validateOpenApiIntegerRange';

    /**
     * The public static check the raw rule of an integer or number property of a JSON class runs first:
     * that the value arrived as a JSON number, not as text — see `jsonNumberMethodBody()`.
     */
    public const string JSON_NUMBER_METHOD = 'validateOpenApiJsonNumber';

    /**
     * The public static check a query or path list runs on what its source read, before
     * `ToArrayOfStrings` flattens it — see `yii3ParameterListReader()`.
     */
    public const string PARAMETER_LIST_METHOD = 'validateOpenApiParameterList';

    /**
     * The same check for an exploded list whose items cannot be `''` (an integer, a number, an enum, a string
     * with a format, pattern or minimum length): it refuses an empty item as well, which `removeEmpty` would
     * drop unseen — see `yii3ParameterListReader()`.
     */
    public const string PARAMETER_LIST_FILLED_METHOD = 'validateOpenApiParameterListFilled';

    /**
     * The prefix of the public static `multipleOf` check a numeric union member's raw rule calls, the
     * divisor spelled after it — see `numericBranchKeywordRules()`.
     */
    public const string MULTIPLE_OF_METHOD = 'validateOpenApiMultipleOf';

    /**
     * How a divisor's literal is spelled inside its method name, and back.
     */
    public const array MULTIPLE_OF_NAME_SPELLING = ['.' => 'Dot', '-' => 'Minus', '+' => 'Plus'];

    /**
     * The class-level `#[Callback]` entry of a DTO whose schema points at the fold another DTO holds
     * (`x-openapi-fold-of`, 5.4.0): a trait older than those markers has no such method.
     */
    public const string FOLD_READING_ENTRY = 'validateOpenApiConstraintsReadingFolds';

    public function __construct(
        private readonly PhpEmission $emission,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly Yii3FileScope $scope,
    ) {
    }

    /**
     * The list-shape check `yii3ListShapeMethod()` emits.
     */
    private function listShapeMethodBody(): string
    {
        $method = self::LIST_SHAPE_METHOD;

        return <<<PHP
                /**
                 * Whether a list of objects arrived as a JSON array: the hydrator builds the members of a JSON
                 * object into the same list, and its keys are gone before any other check sees them.
                 */
                public static function {$method}(mixed \$value, {$this->scope->lib('Callback')} \$rule, {$this->scope->lib('ValidationContext')} \$context): {$this->scope->lib('Result')}
                {
                    \$result = new {$this->scope->lib('Result')}();
                    if (is_array(\$value) && !array_is_list(\$value)) {
                        \$result->addError('{Property} must be an array. Object given.', ['Property' => \$context->getCapitalizedTranslatedProperty()]);
                    }

                    return \$result;
                }
            PHP;
    }

    /**
     * The per-item check `yii3ListShapeMethod()` emits: an item of a list of objects is a JSON object.
     * `#[Collection]` drops an item it cannot build — `"x"`, a null, a list — before any rule sees the
     * hydrated list, so the raw item is asked here. An empty array is the decoded `{}`.
     */
    private function objectItemMethodBody(): string
    {
        $method = self::OBJECT_ITEM_METHOD;

        return <<<PHP
                /**
                 * Whether an item of a list of objects is one: the hydrator drops an item it cannot build
                 * before any other check sees the list.
                 */
                public static function {$method}(mixed \$value, {$this->scope->lib('Callback')} \$rule, {$this->scope->lib('ValidationContext')} \$context): {$this->scope->lib('Result')}
                {
                    \$result = new {$this->scope->lib('Result')}();
                    if (!is_object(\$value) && (!is_array(\$value) || (\$value !== [] && array_is_list(\$value)))) {
                        \$result->addError('{Property} must be an object.', ['Property' => \$context->getCapitalizedTranslatedProperty()]);
                    }

                    return \$result;
                }
            PHP;
    }

    /**
     * The item check of a list of generated classes: `Nested` validates the built item — its attributes, its
     * interpreter — while the failures the validation reported are fewer than a hundred, the cap the
     * interpreter keeps (`OPENAPI_MAX_VALIDATION_ERRORS`, counted in the context's `openApiValidationTally`).
     * The interpreter counted only its own: 20,000 items each refused by their own `Length` reported 20,000
     * failures in a megabyte, in 1.8 s (5.3.14). The item's failures the interpreter did not count are
     * counted here, and those past the cap dropped.
     */
    private function nestedItemMethodBody(): string
    {
        $method = self::NESTED_ITEM_METHOD;
        $result = $this->scope->lib('Result');
        $nested = $this->scope->lib('Nested', $this->scope->ruleClass('Nested'));
        $nestedHandler = $this->scope->lib('NestedHandler', $this->scope->ruleClass('NestedHandler'));

        return <<<PHP
                /**
                 * An item of a list of generated classes, validated as `Nested` validates it, until the validation
                 * has reported a hundred failures: the input is refused already, and the rest add nothing.
                 */
                public static function {$method}(mixed \$value, {$this->scope->lib('Callback')} \$rule, {$this->scope->lib('ValidationContext')} \$context): {$result}
                {
                    \$cap = 100;
                    \$tally = \$context->getParameter('openApiValidationTally');
                    if (!\$tally instanceof \\ArrayObject) {
                        \$tally = new \\ArrayObject();
                        \$context->setParameter('openApiValidationTally', \$tally);
                    }
                    \$before = count(\$tally);
                    if (\$before >= \$cap) {
                        return new {$result}();
                    }
                    \$handler = new {$nestedHandler}();
                    \$itemResult = \$handler->validate(\$value, new {$nested}(), \$context);
                    \$failures = count(\$itemResult->getErrors());
                    // The item's interpreter counted its own failures already; its rules did not.
                    for (\$uncounted = \$failures - (count(\$tally) - \$before); \$uncounted > 0; \$uncounted--) {
                        \$tally->append(true);
                    }

                    return self::openApiFirstFailures(\$itemResult, \$cap - \$before);
                }
            PHP;
    }

    /**
     * The JSON type check `yii3ListShapeMethod()` emits, run before the raw `Integer` or `Number` of a
     * class whose values arrive as JSON (`readsJsonScalars()`): both rules take a numeric string,
     * which a query or a form sends for a number and a JSON body never does — `{"size": "5"}` was stored
     * as 5. A boolean the rules refuse themselves.
     */
    private function jsonNumberMethodBody(): string
    {
        $method = self::JSON_NUMBER_METHOD;

        return <<<PHP
                /**
                 * Whether a number in a JSON body was sent as one: `"5"` is text there, which the hydrator's
                 * cast would read as the number 5.
                 */
                public static function {$method}(mixed \$value, {$this->scope->lib('Callback')} \$rule, {$this->scope->lib('ValidationContext')} \$context): {$this->scope->lib('Result')}
                {
                    \$result = new {$this->scope->lib('Result')}();
                    if (is_string(\$value)) {
                        \$result->addError('{Property} must be a number, not a string.', ['Property' => \$context->getCapitalizedTranslatedProperty()]);
                    }

                    return \$result;
                }
            PHP;
    }

    /**
     * The range check `yii3ListShapeMethod()` emits, run after the raw `Integer`: that rule takes any run
     * of digits, and the hydrator's `(int)` saturates one past the range — `?perPage=99999999999999999999`
     * was stored as PHP_INT_MAX and passed. A numeric string past the range reads as a float in
     * arithmetic, one inside it as an int. A number past it is a float the `Integer` rule refuses already.
     */
    private function integerRangeMethodBody(): string
    {
        $method = self::INTEGER_RANGE_METHOD;
        $message = $this->emission->phpStringLiteral('{Property} must be within the integer range (' . PHP_INT_MIN . ' to ' . PHP_INT_MAX . ').');

        return <<<PHP
                /**
                 * Whether an integer sent as text fits an int: the hydrator's cast turns one past the range
                 * into PHP_INT_MAX or PHP_INT_MIN, a value the client never sent.
                 */
                public static function {$method}(mixed \$value, {$this->scope->lib('Callback')} \$rule, {$this->scope->lib('ValidationContext')} \$context): {$this->scope->lib('Result')}
                {
                    \$result = new {$this->scope->lib('Result')}();
                    if (is_string(\$value) && is_numeric(\$value) && !is_int(\$value + 0)) {
                        \$result->addError({$message}, ['Property' => \$context->getCapitalizedTranslatedProperty()]);
                    }

                    return \$result;
                }
            PHP;
    }

    /**
     * The check `yii3ParameterListReader()` puts before the reader: a query or path list read as an array
     * holds text items, one per key; an item that is an array itself (`?labels[0][]=x`) is no item the
     * list's scalar schema admits, and `ToArrayOfStrings` would make it `''`. Refused under its index.
     */
    private function parameterListMethodBody(): string
    {
        $method = self::PARAMETER_LIST_METHOD;
        $filledMethod = self::PARAMETER_LIST_FILLED_METHOD;

        return <<<PHP
                /**
                 * Whether every item of a query or path list is text: one that is an array itself would be read
                 * as an empty string.
                 */
                public static function {$method}(mixed \$value, {$this->scope->lib('Callback')} \$rule, {$this->scope->lib('ValidationContext')} \$context): {$this->scope->lib('Result')}
                {
                    \$result = new {$this->scope->lib('Result')}();
                    foreach (is_array(\$value) ? \$value : [] as \$index => \$item) {
                        if (!is_scalar(\$item) && \$item !== null) {
                            \$result->addError('{Property} must be a scalar.', ['Property' => \$context->getCapitalizedTranslatedProperty()], [\$index]);
                        }
                    }

                    return \$result;
                }

                /**
                 * The same, for a list whose items cannot be empty: an empty item the URL sent (`?ids[]=`) is
                 * refused here, before the reader drops it. `?ids=`, the text, is no item and stays the empty list.
                 */
                public static function {$filledMethod}(mixed \$value, {$this->scope->lib('Callback')} \$rule, {$this->scope->lib('ValidationContext')} \$context): {$this->scope->lib('Result')}
                {
                    \$result = self::{$method}(\$value, \$rule, \$context);
                    foreach (is_array(\$value) ? \$value : [] as \$index => \$item) {
                        if (\$item === '' || \$item === null) {
                            \$result->addError('{Property} must not hold an empty item.', ['Property' => \$context->getCapitalizedTranslatedProperty()], [\$index]);
                        }
                    }

                    return \$result;
                }
            PHP;
    }

    /**
     * The `multipleOf` check a numeric union member's raw rule calls, one per divisor: the member is
     * checked before the hydrator reads an integer as a Unix timestamp date, after which nothing sees
     * the number again. A value of another type is the other members' business.
     */
    public function multipleOfMethodBody(string $spelledDivisor, string $divisor): string
    {
        $method = self::MULTIPLE_OF_METHOD . $spelledDivisor;
        $message = $this->emission->phpStringLiteral('{Property} must be a multiple of ' . $divisor . '.');

        return <<<PHP
                /**
                 * Whether a number is a multiple of {$divisor}, as JSON counts it: `10.0` and `10` are one
                 * number. A value of another type is left to the other members of its union.
                 */
                public static function {$method}(mixed \$value, {$this->scope->lib('Callback')} \$rule, {$this->scope->lib('ValidationContext')} \$context): {$this->scope->lib('Result')}
                {
                    \$result = new {$this->scope->lib('Result')}();
                    if ((is_int(\$value) || is_float(\$value)) && !self::isOpenApiRawMultiple(\$value, {$divisor})) {
                        \$result->addError({$message}, ['Property' => \$context->getCapitalizedTranslatedProperty()]);
                    }

                    return \$result;
                }
            PHP;
    }

    /**
     * The exact decimal `multipleOf` comparison behind `multipleOfMethodBody()`: static, since the
     * callback runs outside the object. Two integers are compared as integers; otherwise both numbers
     * are taken as the shortest decimal that reads back as them — see `DtoValidator::isDecimalMultiple()`.
     */
    private function rawMultipleHelperBody(): string
    {
        return <<<'PHP'
                private static function isOpenApiRawMultiple(int|float $value, int|float $of): bool
                {
                    if (is_int($value) && is_int($of)) {
                        return $value % $of === 0;
                    }
                    if (!is_finite((float)$value)) {
                        return false;
                    }
                    $parts = [];
                    foreach ([$value, $of] as $number) {
                        $number = abs((float)$number);
                        $rendered = sprintf('%.16e', $number);
                        for ($precision = 0; $precision < 17; $precision++) {
                            $candidate = sprintf('%.' . $precision . 'e', $number);
                            if ((float)$candidate === $number) {
                                $rendered = $candidate;
                                break;
                            }
                        }
                        [$mantissa, $exponent] = explode('e', $rendered);
                        $digits = ltrim(str_replace('.', '', $mantissa), '0');
                        $parts[] = [$digits === '' ? '0' : $digits, (int)$exponent - strlen(explode('.', $mantissa . '.')[1])];
                    }
                    [[$valueDigits, $valueExponent], [$ofDigits, $ofExponent]] = $parts;
                    if ($valueDigits === '0') {
                        return true;
                    }
                    $shift = $valueExponent - $ofExponent;
                    if ($shift < 0) {
                        // Scaling the value down must not cut off a non-zero digit.
                        if (strlen($valueDigits) <= -$shift || substr($valueDigits, $shift) !== str_repeat('0', -$shift)) {
                            return false;
                        }
                        $valueDigits = substr($valueDigits, 0, $shift);
                    } else {
                        $valueDigits .= str_repeat('0', $shift);
                    }
                    $divisor = (int)$ofDigits;
                    $remainder = 0;
                    foreach (str_split($valueDigits) as $digit) {
                        $remainder = ($remainder * 10 + (int)$digit) % $divisor;
                    }

                    return $remainder === 0;
                }
            PHP;
    }

    /**
     * The validation trait of yii3 mode: the interpreter every DTO of a namespace shares, plus the
     * result builder its `#[Callback]` entry returns.
     */
    public function renderValidationTrait(string $namespace, string $traitName): string
    {
        $reporter = <<<'PHP'
    /**
     * Entered once per object by the class-level #[Callback]: `$value` IS this DTO.
     *
     * The validation's own context carries two things from object to object. How many generated objects
     * this one is nested in: set here, read by each object validated below, and taken back by the
     * context when this object is done — an object nested `OPENAPI_MAX_VALIDATION_DEPTH` deep is not
     * walked, the first one there says so, once, and those nested in it say nothing more. And how many
     * failures the objects of this validation have reported between them: past
     * `OPENAPI_MAX_VALIDATION_ERRORS` the input is refused already, and no object adds to the list.
     * The object a validation was started with (the context's data set is the object itself, not a
     * wrapper around a nested one) begins both anew, whatever a context used before still holds.
     */
    private function validateOpenApiConstraints(mixed $value, \Yiisoft\Validator\Rule\Callback $rule, \Yiisoft\Validator\ValidationContext $context): \Yiisoft\Validator\Result
    {
        $startsHere = $context->getDataSet() === $this;
        $nesting = $startsHere ? 0 : $context->getParameter('openApiValidationNesting');
        $nesting = is_int($nesting) ? $nesting : 0;
        $context->setParameter('openApiValidationNesting', $nesting + 1);
        $tally = $startsHere ? null : $context->getParameter('openApiValidationTally');
        if (!$tally instanceof \ArrayObject) {
            $tally = new \ArrayObject();
            $context->setParameter('openApiValidationTally', $tally);
        }
        $remaining = self::OPENAPI_MAX_VALIDATION_ERRORS - count($tally);
        if ($remaining <= 0 || $nesting > self::OPENAPI_MAX_VALIDATION_DEPTH) {
            return new \Yiisoft\Validator\Result();
        }
        $errors = $nesting === self::OPENAPI_MAX_VALIDATION_DEPTH
            ? ['payload exceeds maximum validation depth.']
            : array_slice($this->validateOpenApiNode($this->toOpenApiValidationPayload(), self::OPENAPI_VALIDATION_CONSTRAINTS, 'payload', 0), 0, $remaining);
        foreach ($errors as $error) {
            $tally->append(true);
        }

        return $this->openApiValidationResult($errors);
    }

    /**
     * The entry of a DTO whose union branches point at the schema another generated DTO holds
     * (`x-openapi-fold-of`): the same check. Only a trait that reads those markers has it, so a DTO that
     * needs one is refused at once beside an older copy of this trait, instead of being judged by half its
     * schema.
     */
    private function validateOpenApiConstraintsReadingFolds(mixed $value, \Yiisoft\Validator\Rule\Callback $rule, \Yiisoft\Validator\ValidationContext $context): \Yiisoft\Validator\Result
    {
        return $this->validateOpenApiConstraints($value, $rule, $context);
    }

    /**
     * The interpreter's messages as a result; the paths are set by the interpreter rather than by a
     * property label.
     *
     * @param array<int, string> $errors
     */
    private function openApiValidationResult(array $errors): \Yiisoft\Validator\Result
    {
        $result = new \Yiisoft\Validator\Result();
        foreach ($errors as $error) {
            $path = self::openApiViolationPath($error);
            // `ids[0].name` is the keys `ids`, 0, `name` — the value path `Each` writes for an item.
            // The sentence is final text: it quotes the schema (`must equal {"a":1}`, a `^a{2}$`) and
            // the payload's own keys, and the validator's formatters read every `{…}` as a placeholder
            // — the one picked without ext-intl threw on it, mid-validation.
            $failure = self::openApiViolation($error);
            // `code` is the failure's (`type`, `required`, …), for an application that maps its own words.
            $result->addErrorWithoutPostProcessing(
                message: $failure['message'],
                parameters: ['code' => $failure['code']],
                valuePath: $path === null ? [] : array_map(
                    callback: static fn (string $key): int|string => ctype_digit($key) ? (int)$key : $key,
                    array: preg_split('/[.\[\]]+/', $path, -1, \PREG_SPLIT_NO_EMPTY) ?: [],
                ),
            );
        }

        return $result;
    }
PHP;

        return $this->interpreter->renderInterpreterTraitFile(
            namespace: $namespace,
            traitName: $traitName,
            purpose: ' * The OpenAPI schema interpreter of the yii3-mode DTOs: it checks what the rule attributes cannot'
                . "\n * say — `oneOf`, `not`, `if`, a discriminator — through the DTO's class-level `#[Callback]`.",
            reporter: $reporter,
            branches: $this->interpreter->renderEveryInterpreterBranch(
                // The payload view hands the interpreter what the object HOLDS — a generated backed enum,
                // a DateTimeImmutable — not the scalar the client sent.
                valueKinds: ['enum' => true, 'temporal' => true],
                payloadIsHydratedObject: true,
                // A self-referential schema nothing hydrates is folded once and re-entered (5.3.5).
                resolvesRecursiveRefs: true,
                // A union of classes is held as the decoded array here, and its native rules read the
                // keys the payload view does not hold.
                judgesUnionsAroundNestedDtos: false,
                readsDateTimeLeniently: false,
                readsRawJsonShapes: false,
            ),
        );
    }

    /**
     * The wire-format trait of yii3 mode: the data-set contract every input class meets the same way
     * (`getRules()`, `hasProperty()`, `getPropertyValue()`, `getData()`), its JSON form, the presence
     * copies, and the raw checks a property's `#[Callback]` names. The class keeps the constants they
     * read: `OPENAPI_PROPERTY_NAMES`, `OPENAPI_WRITE_ONLY`, `OPENAPI_TEMPORAL_FORMATS`, `OPENAPI_WIRE_SHAPES`.
     */
    public function renderWireFormatTrait(string $namespace): string
    {
        $methods = $this->scope->fullyQualified(fn(): string => rtrim($this->emission->renderTwig('trait.yii3.wire-format.php.twig', []))
            . "\n\n" . implode(separator: "\n\n", array: [
                $this->listShapeMethodBody(),
                $this->objectItemMethodBody(),
                $this->nestedItemMethodBody(),
                $this->jsonNumberMethodBody(),
                $this->integerRangeMethodBody(),
                $this->parameterListMethodBody(),
                $this->rawMultipleHelperBody(),
            ]));

        return $this->interpreter->renderGeneratedTraitFile(
            namespace: $namespace,
            traitName: $this->interpreter->wireFormatTraitName(),
            purpose: ' * What the yii3-mode input classes share around their data: the data-set contract the validator'
                . "\n * reads, the wire form `getData()` and `json_encode()` write, the presence copies, and the raw"
                . "\n * input checks a property's `#[Callback]` names. The class keeps the constants they read.",
            body: $methods,
        );
    }
}
