<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\InterpreterConstraintFilter;
use OpenapiPhpDtoGenerator\Command\Emit\KeywordCoverage;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\OperationSchemas;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaNames;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistryReads;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;

/**
 * The `yiisoft/validator` attributes of a yii3 property: which keywords a native rule (`Required`,
 * `Length`, `Number`, `Regex`, `In`, `Each`, `Nested`, …) or a raw-value `Callback` covers, and so which
 * keywords are left to the interpreter callback (`pruneNativelyCovered()`). Also the temporal formats a
 * property parses and which classes read their scalars as text.
 *
 * Asked by `Yii3Emitter` and `Yii3InterpreterSchema`; asks nothing back. The one state it keeps is the
 * run's string-wire class set, computed once. Made with the emitter.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class Yii3NativeRules
{
    /**
     * OpenAPI `format` values this mode enforces with a native rule, and the rule that does it.
     *
     * Everything absent from here is left to the interpreter — an unknown `format` is an annotation
     * rather than an assertion, and a format the validator has no rule for must not be silently
     * dropped. `uri` and `uuid` are the interpreter's on purpose: yiisoft's `Url` knows web schemes only,
     * and its `Uuid` pattern let a value with a trailing newline through. So is `url`, which reads as `uri`
     * in every mode (5.3.5): `Url` refused `""` on a property and nothing judged a list item. So are `email`,
     * `ipv4` and `ipv6` (5.4.0): `Email` refused `user@[127.0.0.1]` and `Ip` took the zone of `fe80::1%eth0`,
     * where the kernel every other mode asks reads them the other way round.
     *
     * @var array<string, string>
     */
    private const array FORMAT_RULES = [
        'date' => 'Date',
        'date-time' => 'DateTime',
        'time' => 'Time',
    ];

    /**
     * OpenAPI `type` → the rule that enforces it.
     *
     * `object` and `array` are absent on purpose: the first is a map or a nested DTO, both already
     * shaped by the PHP type, and the second is covered by `#[Each]`/`#[Count]`.
     *
     * @var array<string, string>
     */
    private const array TYPE_RULES = [
        'string' => 'StringValue',
        'integer' => 'Integer',
        'number' => 'Number',
        'boolean' => 'BooleanValue',
    ];

    /**
     * The wire patterns a temporal property is hydrated from, per OpenAPI `format`.
     *
     * `#[ToDateTime]` takes ONE format, so several are STACKED on the property: measured, the hydrator
     * tries each attribute in turn and the first that parses wins. One rigid pattern was the bug —
     * `2026-03-10T12:00:00.123456+03:00` failed to parse, the hydrator skipped the property, and a
     * value the client DID send came back as "field is required".
     *
     * `date-time` lists exactly `GeneratedDtoInterface::DATE_TIME_FORMATS`, so this mode accepts what
     * every other mode accepts — and, just as importantly, still refuses what they refuse: a loose
     * `"yesterday"` matches none of them and is rejected.
     *
     * Three more read a fraction of seven to nine digits (.NET writes seven, Go and Java nine): PHP's `u`
     * reads six at most, and each `?` takes one more digit, which is dropped — cut, not rounded, as every
     * other mode cuts it. The other modes cut any length before parsing; the attribute hands the string
     * to `createFromFormat()` as it came, so a tenth digit is refused here (README.yii3).
     *
     * @var array<string, array<int, string>>
     */
    public const array TEMPORAL_WIRE_FORMATS = [
        'date' => ['Y-m-d'],
        'time' => ['H:i:sP', 'H:i:s'],
        'date-time' => [
            'Y-m-d\TH:i:sP',
            'Y-m-d\TH:i:s.up',
            'Y-m-d H:i:s',
            'Y-m-d\TH:i:s',
            'Y-m-d\TH:i:s.u?p',
            'Y-m-d\TH:i:s.u??p',
            'Y-m-d\TH:i:s.u???p',
        ],
    ];

    /** The digits a `format: date` is written in: `createFromFormat('Y-m-d')` also takes `2020-1-2`. */
    private const string STRICT_DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    /**
     * The classes whose values may arrive as text, see `stringWireClasses()`; null until asked. New with
     * every run, as the emitter that makes this is.
     *
     * @var array<string, true>|null
     */
    private ?array $stringWireCache = null;

    public function __construct(
        private readonly SchemaRegistryView $view,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistryReads $references,
        private readonly UnionModel $unions,
        private readonly NestedContainerValidation $nested,
        private readonly TypeResolver $types,
        private readonly SchemaClassifier $schemaClassifier,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly InterpreterConstraintFilter $constraintFilter,
        private readonly DtoParts $parts,
        private readonly Yii3FileScope $scope,
        private readonly Yii3HeldTypes $heldTypes,
    ) {
    }

    /**
     * Whether a `format` rule can actually judge this property's value.
     *
     * The `Rule\Date\*` family needs a `DateTimeInterface` (or an `IntlDateFormatter` pattern to parse
     * with). Measured against the real validator: over a plain string every one of them fails — `Time`
     * rejected `13:45:00Z`, a value the document allows. Only `format: date` and `date-time` become a
     * `DateTimeImmutable` here, so `format: time` stays a string and its rule is not emitted at all.
     * The interpreter owns that format instead, and refuses `99:99` exactly as the other modes do.
     *
     * The others — `Email`, `Url`, `Ip` — refuse every value that is not a string, while a `format`
     * ignores one (JSON Schema 2020-12 §7.1): `{type: integer, format: email}` refused `5`. So they
     * judge a string property only, and the interpreter, which reads a format for strings alone,
     * takes the keyword anywhere else.
     *
     * @param SchemaProperty $property
     */
    private function formatRuleApplies(array $property, string $rule): bool
    {
        if (!in_array($rule, Yii3FileScope::DATE_NAMESPACE_RULES, true)) {
            return ltrim($property['type'], '?') === 'string';
        }

        return str_contains($property['type'], 'DateTimeImmutable');
    }

    /**
     * Whether the hydrator holds this property as a date (`format: date` / `date-time`, not in a container).
     *
     * @param SchemaProperty $property
     */
    private function isHeldAsDate(array $property): bool
    {
        return ltrim($property['type'], '?') === 'DateTimeImmutable';
    }

    /**
     * The value lists — `const` as a list of one, `enum` — a property held as a date is judged against
     * as the string it was sent, in its raw chain. Empty when it is no date, or a list names a value no
     * string can be (the interpreter keeps that list, and refuses every date as before).
     *
     * @param SchemaProperty $property
     * @return list<list<string|null>>
     */
    private function dateListedValues(array $property): array
    {
        if (!$this->isHeldAsDate($property)) {
            return [];
        }
        $constraints = $property['constraints'] ?? [];
        $lists = [];
        if (array_key_exists('const', $constraints)) {
            $lists[] = [$constraints['const']];
        }
        if (is_array($constraints['enum'] ?? null)) {
            $lists[] = array_values($constraints['enum']);
        }
        $stringLists = [];
        foreach ($lists as $list) {
            $strings = array_values(array_filter($list, static fn(mixed $value): bool => is_string($value) || $value === null));
            if (count($strings) !== count($list)) {
                return [];
            }
            $stringLists[] = $strings;
        }

        return $stringLists;
    }

    /**
     * Validation attributes for one property, native rules only.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $ruleImports
     * @return array<int, string>
     */
    public function validationAttributes(array $property, array &$ruleImports): array
    {
        $attributes = [];
        $constraints = $property['constraints'] ?? [];

        // NO `#[Required]`, ever. Yii's rule means "not blank", OpenAPI's keyword means "the key is
        // present", and the two disagree on every empty value: an explicit null was rejected with
        // "Name cannot be blank." and a legal `{}` for a free-form object with "F cannot be blank." —
        // payloads every other mode accepts. Presence needs no rule here: an absent required key
        // leaves its property uninitialised, and the interpreter reports that once.

        $typeRule = $this->declaredTypeRule($property, $constraints);
        if ($typeRule !== null && $this->typeRuleApplies($property)) {
            $attributes[] = $this->rule($typeRule, [], $ruleImports);
        }

        // The length, bound, pattern, format and count rules refuse a value of any other type, where the
        // keyword says nothing about it — `Length` refused `12` beside no `type`. Only what `type` pins
        // gets a rule; `nativelyCoveredKeywords()` reads the same view, so the rest stays with the
        // interpreter, which applies each keyword to its own type.
        $ruleConstraints = $this->parts->withoutKeywordsTheTypeDoesNotPin(schema: $constraints, phpType: $property['type']);
        // The scalar rules are collected first and rendered below: on a property the hydrator turns into
        // a generated backed enum they would judge the enum OBJECT, and `GreaterThanOrEqual(0)` or
        // `Length(min: 1)` refused every case of `{type: integer, minimum: 0, enum: [1, 2]}` — the
        // valid ones included. There they join the raw `In` check instead, which sees the scalar.
        $scalarRules = $this->scalarRules($property, $ruleConstraints);

        $enum = $this->view->enumSchemas()[ltrim($property['type'], '?')] ?? null;
        if ($enum === null) {
            foreach ($scalarRules as ['rule' => $rule, 'arguments' => $arguments]) {
                // A date's `minLength` / `pattern` judge the string it was sent as, in the raw check below:
                // on the `DateTimeImmutable` the hydrator built, `Length` and `Regex` refused every date
                // ("A must be a string. DateTimeImmutable given.").
                if ($this->isHeldAsDate($property) && in_array($rule, ['Length', 'Regex'], true)) {
                    continue;
                }
                $attributes[] = $this->rule($rule, $arguments, $ruleImports);
            }
        }

        ['conversions' => $conversions, 'readsIntegerAsTimestamp' => $readsIntegerAsTimestamp] = $this->temporalConversions($property, $constraints, $ruleImports);

        $minItems = $ruleConstraints['minItems'] ?? null;
        $maxItems = $ruleConstraints['maxItems'] ?? null;
        if (($minItems !== null || $maxItems !== null) && $this->limitsAreUsable($minItems, $maxItems)) {
            $attributes[] = $this->rule('Count', $this->limitArguments($minItems, $maxItems), $ruleImports);
        }

        // NO rule for `uniqueItems`. `#[UniqueIterable]` was emitted here and measured not to reject
        // duplicates at all — `['a','a']` on a plain `array $f` validated clean, scalars and objects
        // alike. It goes to the interpreter in full, exactly as in Laravel mode.

        foreach ($this->nestingAttributes($property, $ruleImports) as $attribute) {
            // `#[Collection]` CONVERTS, so it goes last with the other conversions: ahead of the raw
            // `#[Validate]` it handed that check the list it had built, and a JSON object's keys were
            // gone before the check could see them.
            if (str_starts_with($attribute, '#[' . $this->scope->lib('Collection'))) {
                $conversions[] = $attribute;

                continue;
            }
            $attributes[] = $attribute;
        }

        // An absent optional property is null, and every rule above would otherwise fire on it —
        // measured: `Count`, `Each`, `Nested` and the comparisons all reported errors for a property
        // the payload simply did not carry. `WhenNull` skips exactly null, unlike `skipOnEmpty: true`,
        // which would also skip an empty string and silently disable `minLength`.
        // EVERY property, required ones included. A missing required property is already reported once
        // by the interpreter as `field "name" is required`; without this the rules fire against it as
        // well and bury that message — measured, one absent property produced five extra lines
        // ("Name must be a string.", "… null given.", "The allowed types for age are …"). One mistake,
        // one message, which is the same rule the other modes follow.
        $attributes = $this->skipNullOnEach($attributes, $ruleImports);

        $rawAttributes = $this->rawValueAttributes(
            property: $property,
            constraints: $constraints,
            typeRule: $typeRule,
            enum: $enum,
            scalarRules: $scalarRules,
            readsIntegerAsTimestamp: $readsIntegerAsTimestamp,
            ruleImports: $ruleImports,
        );

        return [...$attributes, ...$rawAttributes, ...$conversions];
    }

    /**
     * The native type rule of the type the property is declared as, or null when it names none.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $constraints
     */
    private function declaredTypeRule(array $property, array $constraints): ?string
    {
        // The PHP type declaration is NOT a type check here: the hydrator's `PhpNativeTypeCaster`
        // COERCES, so `{"f":5}` filled a `string $f` with "5" and the payload was accepted. Measured
        // against the other modes, which all reject it. The type rule is what restores the verdict.
        // Only when the PHP type is the scalar the schema names. `type: string` also describes a
        // `format: date-time` (a `DateTimeImmutable`) and an `enum` (a generated backed enum), and
        // `#[StringValue]` on either fails against the very value the schema allows — measured on the
        // demo spec, where every payload was rejected with "Type must be a string." for a property
        // holding a perfectly valid enum member.
        // The lookup is guarded rather than defaulted: a schema with no `type` at all gives null, and
        // a UNION type gives an array — both are legal OpenAPI and both are an illegal array offset
        // ("Using null as an array offset is deprecated" on every schema without a `type`).
        // Read through the folded `allOf` too: `allOf: [{}, {type: number}]` types the property `float`
        // exactly as `type: number` does, and without the rule the caster turned "foo" into 0.0.
        // And through a `oneOf` / `anyOf` of ONE typed member and `{type: null}`, the 3.1 spelling of
        // `type: [string, "null"]`: it is declared `?string` the same way, and without the rule the cast
        // turned `7` into `"7"` and `true` into `"1"`.
        // And through an `allOf` whose parts disagree on `type`: no value satisfies it, and the part the
        // property is declared as is what lets the raw rule below refuse what the cast would drop.
        $declaredType = $constraints['type']
            ?? $this->constraintFilter->foldScalarAllOfConstraints($constraints)['type']
            ?? $this->typeBesideANullMember($constraints)
            ?? $this->typeOfAnAllOfPartDeclared(constraints: $constraints, phpType: $property['type']);

        return is_string($declaredType)
            ? (self::TYPE_RULES[$declaredType] ?? null)
            : null;
    }

    /**
     * The length, bound, pattern and format rules of a property, not yet rendered.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $ruleConstraints the keywords the property's type pins
     * @return array<int, array{rule: string, arguments: array<int, string>}>
     */
    private function scalarRules(array $property, array $ruleConstraints): array
    {
        $scalarRules = [];
        $min = $ruleConstraints['minLength'] ?? null;
        $max = $ruleConstraints['maxLength'] ?? null;
        if (($min !== null || $max !== null) && $this->limitsAreUsable($min, $max)) {
            $scalarRules[] = ['rule' => 'Length', 'arguments' => $this->limitArguments($min, $max)];
        }

        foreach (
            [
                'minimum' => 'GreaterThanOrEqual',
                'maximum' => 'LessThanOrEqual',
                'exclusiveMinimum' => 'GreaterThan',
                'exclusiveMaximum' => 'LessThan',
            ] as $keyword => $rule
        ) {
            $bound = $ruleConstraints[$keyword] ?? null;
            if (is_numeric($bound)) {
                $scalarRules[] = ['rule' => $rule, 'arguments' => [$this->numberLiteral($bound), "type: 'original'"]];
            }
        }

        $pattern = $ruleConstraints['pattern'] ?? null;
        if (is_string($pattern) && $pattern !== '' && $this->interpreter->patternCompiles($pattern)) {
            $scalarRules[] = ['rule' => 'Regex', 'arguments' => [$this->regexLiteral($pattern)]];
        }

        $format = $ruleConstraints['format'] ?? null;
        if (
            is_string($format)
            && array_key_exists($format, self::FORMAT_RULES)
            && $this->formatRuleApplies($property, self::FORMAT_RULES[$format])
        ) {
            $scalarRules[] = ['rule' => self::FORMAT_RULES[$format], 'arguments' => []];
        }
        return $scalarRules;
    }

    /**
     * The hydrator attributes that turn the wire string of a temporal property into a date.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $constraints
     * @param array<int, string> $ruleImports
     * @return array{conversions: array<int, string>, readsIntegerAsTimestamp: bool}
     */
    private function temporalConversions(array $property, array $constraints, array &$ruleImports): array
    {
        // Hydrator attributes that CONVERT the value, kept apart and emitted last: the hydrator runs its
        // parameter attributes in order, each seeing what the one before resolved, so a `#[Validate]`
        // after `#[ToDateTime]` judged the date object and not the string — an int had already become
        // a timestamp by then, and passed.
        $conversions = [];
        // Whether an integer member is read as a Unix timestamp: a date member beside it, and no
        // `#[ToString]` to keep it from `#[ToDateTime]`. The raw union check then carries the numeric
        // members' own keywords, as nothing after the hydration sees the integer any more.
        $readsIntegerAsTimestamp = false;

        // A `DateTimeImmutable` property needs a HYDRATOR attribute as well as a rule: without it the
        // string never becomes a date, the parameter falls back to its default and a value the client
        // DID send reads back as "not provided". Measured on the demo spec.
        // A CONTAINER of temporal values gets none: `ToDateTimeResolver::getParameterValue()` accepts
        // a `DateTimeInterface`, an int or a non-empty string and returns `Result::fail()` for
        // anything else, so on an `array` property every one of these attributes fails and the items
        // stay strings. Four attributes that cannot fire read like conversion that happens; they also
        // drag in the `ToDateTime` import, and with it ext-intl, for a schema that needs neither. The
        // items' `format` is still enforced — the emitted interpreter carries `items`/
        // `additionalProperties` and checks it there.
        if (str_contains($property['type'], 'DateTimeImmutable') && !str_contains($property['type'], '<')) {
            $ruleImports[] = 'Yiisoft\Hydrator\Attribute\Parameter\ToDateTime';
            // A `php:` format keeps this off ext-intl: a bare `#[ToDateTime]` goes through
            // `IntlDateFormatter`, and measured with the extension present it parses NONE of the
            // ISO-8601 shapes a document writes, so it is not an option either way.
            // A union carries the format in its branches, not beside them: `oneOf: [{format: date},
            // {type: null}]` got the date-time patterns alone, which left every date unparsed and took a
            // date-time in its place. A `date` and a `date-time` branch need both sets; the attributes
            // are tried in order, and a date never parses as a date-time.
            $wireFormats = [];
            foreach ($this->temporalFormats($constraints) as $temporalFormat) {
                $wireFormats = [...$wireFormats, ...self::TEMPORAL_WIRE_FORMATS[$temporalFormat]];
            }
            // `ToDateTime` reads an INT as a Unix timestamp, whatever its format says, so in a union with
            // an integer member `7` came back as 1970-01-01T00:00:07. Made a string first, it parses as
            // no date and is left to the cast, which turns it back into the int it was. Not where the
            // schema lets the union be null: `ToString` makes null `""`, and the cast reads that as 0 —
            // elsewhere the raw check below refuses the null before it gets that far. Nor beside an
            // `array` member: `ToString` makes every array `""`, and `oneOf: [{type: array}, {format:
            // date}]` refused `[]` as missing.
            // Nor where it cannot be undone: the cast only turns `"7"` back into 7 when the declared
            // type has no `string` to keep it as `"7"`, and never turns `"1"` back into `true` while
            // `string` is there — `true` was read back as `"1"` and refused by the enum and the date.
            // A boolean needs no protection (`ToDateTime` leaves it alone); an integer is then read
            // as a timestamp, the README.support-matrix row on an integer beside a date.
            // Nor beside two of `bool`, `int` and `float`: the cast tries the declared members in
            // PHP's fixed order, `int` before `float` before `bool`, so `"1"` from `true` became 1 or
            // 1.0 and `"2.5"` became 2 — refused by the integer's own bounds, or held truncated.
            // `ToDateTime` leaves a boolean and a float alone, so without `ToString` both are held
            // as sent, and only an integer beside them is read as a timestamp — checked on the raw
            // value first, see `$readsIntegerAsTimestamp`.
            $unionMembers = $this->heldTypes->typeMembers($property['type']);
            // An enum member declares `string` and `int` beside it too (see `renderYii3Parameter()`).
            $declaresString = in_array('string', $unionMembers, true) || $this->heldTypes->unionEnumMember($property['type']) !== null;
            $stringifiedScalarStaysAString = $declaresString
                && (in_array('bool', $unionMembers, true) || in_array('int', $unionMembers, true));
            $castCannotTellScalarsApart = count(array_intersect(['bool', 'int', 'float'], $unionMembers)) > 1;
            if (
                count($unionMembers) > 1
                && !$stringifiedScalarStaysAString
                && !$castCannotTellScalarsApart
                && !in_array('array', $unionMembers, true)
                // Nor beside a generated class — one or several — which arrives as an array `ToString`
                // would empty. The `array` the property declares beside two classes is added after
                // `$property['type']` was made, so the check above does not see it.
                && !$this->parts->unionHasGeneratedClassMember($property['type'])
                && !($property['schemaNullable'] ?? $property['nullable'])
            ) {
                $ruleImports[] = 'Yiisoft\Hydrator\Attribute\Parameter\ToString';
                $conversions[] = '#[' . $this->scope->lib('ToString', 'Yiisoft\Hydrator\Attribute\Parameter\ToString') . ']';
            } else {
                $readsIntegerAsTimestamp = count($unionMembers) > 1;
            }
            foreach ($wireFormats as $wireFormat) {
                $conversions[] = sprintf(
                    "#[%s(format: 'php:%s')]",
                    $this->scope->lib('ToDateTime'),
                    $wireFormat,
                );
            }
        }
        return ['conversions' => $conversions, 'readsIntegerAsTimestamp' => $readsIntegerAsTimestamp];
    }

    /**
     * The `#[Validate]` attributes of one property: the checks of the RAW value, before the hydrator's cast.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $constraints
     * @param array{values: array<int, string|int>}|null $enum the generated enum the property is held as
     * @param array<int, array{rule: string, arguments: array<int, string>}> $scalarRules
     * @param array<int, string> $ruleImports
     * @return array<int, string>
     */
    private function rawValueAttributes(
        array $property,
        array $constraints,
        ?string $typeRule,
        ?array $enum,
        array $scalarRules,
        bool $readsIntegerAsTimestamp,
        array &$ruleImports,
    ): array {
        $attributes = [];

        // The type rule above checks the property, which the hydrator has already CAST: `"abc"` reached
        // it as 0 and `2.5` as 2, so both validated and were stored. `#[Validate]` is hydrator-validator's
        // check of the RAW value, before the cast. The same lenient rule, so a numeric string from a
        // query, a form or a database row still passes; what it refuses is a value the cast would
        // corrupt. Not for a boolean parameter: `?active=true` is how OpenAPI writes one, and
        // `BooleanValue` takes only `"1"` and `"0"`.
        $isParameter = ($property['inQuery'] ?? false) === true
            || ($property['inPath'] ?? false) === true
            || ($property['inHeader'] ?? false) === true
            || ($property['inCookie'] ?? false) === true;
        // A JSON body says `true` and `5`: there `"1"`, `1` and `"0"` are no boolean and `"5"` no number,
        // and the lenient rules took them — the cast then stored true and 5. Strict where the class reads
        // JSON; a parameter, a form or multipart body and the classes they reach arrive as text.
        $readsJson = !$isParameter && $this->readsJsonScalars();
        ['memberRules' => $memberRules, 'skip' => $skip] = $this->rawNullPolicy(
            property: $property,
            constraints: $constraints,
            isParameter: $isParameter,
            readsJson: $readsJson,
            readsIntegerAsTimestamp: $readsIntegerAsTimestamp,
            ruleImports: $ruleImports,
        );
        // `allowEmptyValue: false`: `?q=` is a mistake, refused on the raw value as runtime refuses it — a
        // string and a list (read as `[]`) took it (5.3.3). A missing parameter is skipped.
        if (($property['inQuery'] ?? false) === true && ($property['allowEmptyValue'] ?? null) === false) {
            $ruleImports[] = $this->scope->ruleClass('Length');
            $ruleImports[] = $this->scope->ruleClass('Count');
            $attributes[] = $this->rawRuleChain(
                // A non-empty string, or a list (`?ids[]=…`): anything but the empty value.
                rules: [['rule' => 'AnyRule', 'arguments' => [sprintf('[new %s(min: 1), new %s(min: 0)]', $this->scope->lib('Length', $this->scope->ruleClass('Length')), $this->scope->lib('Count', $this->scope->ruleClass('Count')))]]],
                skip: 'WhenMissing',
                ruleImports: $ruleImports,
            );
        }
        if ($typeRule !== null && $this->typeRuleApplies($property) && !($isParameter && $typeRule === 'BooleanValue')) {
            $typeRules = [['rule' => $typeRule, 'arguments' => $readsJson && $typeRule === 'BooleanValue' ? ['trueValue: true', 'falseValue: false', 'strict: true'] : []]];
            if ($readsJson && in_array($typeRule, ['Integer', 'Number'], true)) {
                $ruleImports[] = $this->scope->ruleClass('Callback');
                array_unshift($typeRules, ['rule' => 'Callback', 'arguments' => [sprintf("callback: [self::class, '%s']", Yii3Traits::JSON_NUMBER_METHOD)]]);
            }
            if ($typeRule === 'Integer') {
                $ruleImports[] = $this->scope->ruleClass('Callback');
                $typeRules[] = ['rule' => 'Callback', 'arguments' => [sprintf("callback: [self::class, '%s']", Yii3Traits::INTEGER_RANGE_METHOD)]];
            }
            $attributes[] = $this->rawRuleChain(rules: $typeRules, skip: $skip, ruleImports: $ruleImports);
        }

        if ($memberRules !== null) {
            $memberNames = implode(' or ', array_unique(array_values($memberRules)));
            $message = sprintf('%s must be %s.', ucfirst($property['name']), $memberNames);
            $attributes[] = $this->rawRuleChain(
                rules: [[
                    'rule' => 'AnyRule',
                    'arguments' => [
                        '[' . implode(', ', array_keys($memberRules)) . ']',
                        'message: ' . $this->emission->phpStringLiteral($message),
                    ],
                ]],
                skip: $skip,
                ruleImports: $ruleImports,
            );
        }

        $enumAttributes = $this->rawEnumAttributes(
            property: $property,
            constraints: $constraints,
            enum: $enum,
            scalarRules: $scalarRules,
            readsJson: $readsJson,
            skip: $skip,
            ruleImports: $ruleImports,
        );
        foreach ($enumAttributes as $attribute) {
            $attributes[] = $attribute;
        }

        // The same loss for a date: `#[ToDateTime]` that parses nothing leaves the property uninitialised,
        // and `{"begin": "nonsense"}` read as "no filter". The raw string is checked against the formats
        // the hydrator is told to parse — one rule for `date`, any of them for the others. A STRING
        // first: the date rules and `ToDateTime` both read an int as a Unix timestamp, so `{"day": 5}`
        // was stored as 1970-01-01T00:00:05 where the schema asks for a string.
        if ($this->isHeldAsDate($property)) {
            // A `const` or `enum` judges the string as sent, as the runtime does: on the built date the
            // interpreter compared a DateTimeImmutable written as a timestamp, and `{"day": "2024-01-01"}`
            // failed `const: '2024-01-01'` — every value refused. A list without null refuses null too,
            // so the chain then steps aside for a missing key only.
            $listedValues = $this->dateListedValues($property);
            $dateListRules = [];
            foreach ($listedValues as $listed) {
                // A null the list names never reaches the rule: the chain steps aside for it, or `StringValue` refuses it.
                $strings = array_values(array_filter($listed, static fn(?string $value): bool => $value !== null));
                $dateListRules[] = ['rule' => 'In', 'arguments' => ['[' . implode(', ', $this->enumInValues(values: $strings, strict: false)) . ']', 'strict: true']];
            }
            $listRefusesNull = $listedValues !== [] && !in_array(null, array_merge(...$listedValues), true);
            $attributes[] = $this->rawRuleChain(
                rules: [
                    ['rule' => 'StringValue', 'arguments' => []],
                    ...array_values(array_filter(
                        array: $scalarRules,
                        callback: static fn(array $scalarRule): bool => in_array($scalarRule['rule'], ['Length', 'Regex'], true),
                    )),
                    ...$dateListRules,
                    $this->temporalParserRule(
                        temporalFormats: $this->temporalFormats($constraints),
                        propertyName: $property['name'],
                        ruleImports: $ruleImports,
                    ),
                ],
                skip: $listRefusesNull ? 'WhenMissing' : $skip,
                ruleImports: $ruleImports,
            );
        }

        $rawRules = $this->rawContainerRules($property, $isParameter, $ruleImports);

        // A `required` name the held class declares no property for — `{$ref: Shape, required: [bee]}` —
        // is never hydrated, so only the raw value can say whether it was sent: `{"owl": {"ant": false}}`
        // passed. Kept off a closed class, which can never carry such a key.
        $presence = $isParameter ? null : $this->undeclaredRequiredRule(
            names: $this->undeclaredRequiredNames(ltrim($property['type'], '?'), $constraints),
            ruleImports: $ruleImports,
        );
        if ($presence !== null) {
            $rawRules[] = $presence;
        }
        if ($rawRules !== []) {
            $attributes[] = $this->rawRuleChain(rules: $rawRules, skip: $skip, ruleImports: $ruleImports);
        }

        return $attributes;
    }

    /**
     * Whether the raw rules refuse a null or skip it, and the member rules of a union of scalars.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $constraints
     * @param array<int, string> $ruleImports
     * @return array{memberRules: array<string, string>|null, skip: string}
     */
    private function rawNullPolicy(
        array $property,
        array $constraints,
        bool $isParameter,
        bool $readsJson,
        bool $readsIntegerAsTimestamp,
        array &$ruleImports,
    ): array {
        // A REQUIRED property the schema does not let be null is declared non-nullable, and the cast
        // turns a null into `''` or 0 before anything else sees it — `{"name": null}` created a record
        // with an empty name, every rule having skipped the null. Here only a MISSING key is skipped
        // (the interpreter reports that one), so the raw null is refused. An optional property is
        // nullable in PHP and keeps its null, which the interpreter refuses itself.
        $schemaNullable = $property['schemaNullable'] ?? $property['nullable'];
        $refusesNull = $this->unions->propertyIsRequiredOnInput($property) && !$schemaNullable;
        // An OPTIONAL object or enum the schema does not let be null is the exception: the interpreter
        // leaves both to their class, so nothing refused `{"widget": null}` and it was written back as
        // null. The raw rule is the one check that sees it; a missing key is still skipped.
        // A union of scalars, or of a date and a scalar, has no single type rule, and the cast picks a
        // member for any value: `"x"` became 0.0 for `float|bool`, `[1]` became true, and a date became
        // the int 2024 for `DateTimeImmutable|int`. The raw value is checked against the members
        // instead — any one of them taking it is enough. Not for a parameter, which arrives as text
        // and is a different conversion.
        $heldClass = ltrim($property['type'], '?');
        $memberRules = !$isParameter && str_contains($heldClass, '|')
            ? $this->rawUnionMemberRules(
                type: $property['type'],
                temporalFormats: $this->temporalFormats($constraints),
                ruleImports: $ruleImports,
                numericKeywordsOf: $readsIntegerAsTimestamp ? $constraints : [],
                readsJson: $readsJson,
            )
            : null;
        // An OPTIONAL object, enum or such a union the schema does not let be null is the exception:
        // the interpreter leaves the first two to their class and the union to these members, so
        // nothing refused `{"widget": null}` — it was written back as null, and a union cast it to 0.
        // The raw rule is the one check that sees it; a missing key is still skipped.
        if (
            !$refusesNull
            && !$schemaNullable
            && !$isParameter
            && ($memberRules !== null
                || array_key_exists($heldClass, $this->view->enumSchemas())
                || (array_key_exists($heldClass, $this->view->dtoSchemas()) && !$this->heldTypes->isUnionInterface($heldClass))
                // An object held as an `array` — `properties: {}`, `anyOf: [$ref Closed]` — no less.
                || $this->schemaPinsObject($constraints))
        ) {
            $refusesNull = true;
        }
        $skip = $refusesNull ? 'WhenMissing' : 'WhenNull';

        return ['memberRules' => $memberRules, 'skip' => $skip];
    }

    /**
     * The raw checks against the listed values: of a generated enum, and of an inline numeric `enum`.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $constraints
     * @param array{values: array<int, string|int>}|null $enum the generated enum the property is held as
     * @param array<int, array{rule: string, arguments: array<int, string>}> $scalarRules
     * @param array<int, string> $ruleImports
     * @return array<int, string>
     */
    private function rawEnumAttributes(
        array $property,
        array $constraints,
        ?array $enum,
        array $scalarRules,
        bool $readsJson,
        string $skip,
        array &$ruleImports,
    ): array {
        $attributes = [];
        $heldClass = ltrim($property['type'], '?');

        // `EnumTypeCaster` cannot cast a value outside the list, so the hydrator skips the property and
        // it stays uninitialised — for an OPTIONAL one that reads as "not sent": `?level=nonsense`
        // answered as if the filter were absent. The raw value is checked against the cases instead.
        // Strict in a JSON body, which says `1`; a parameter or a form field arrives as text and says `"1"`.
        if ($enum !== null) {
            $arguments = ['[' . implode(', ', $this->enumInValues(values: $enum['values'], strict: $readsJson)) . ']'];
            if ($readsJson) {
                $arguments[] = 'strict: true';
            }
            // `?tint=` — the empty value of an optional query enum — is a parameter not sent (5.3.2), as in every
            // mode: the raw rule steps aside for it, the cast to the enum fails, and the property stays
            // uninitialised. A number or a boolean cannot follow: the hydrator casts `''` to 0 and false
            // before any of this class runs (README.support-matrix). Only where `allowEmptyValue` is not stated.
            $emptyIsAbsent = DtoParts::emptyQueryValueIsNotSent($property);
            $attributes[] = $this->rawRuleChain(
                rules: [['rule' => 'In', 'arguments' => $arguments], ...$scalarRules],
                skip: $emptyIsAbsent ? 'WhenEmpty' : $skip,
                ruleImports: $ruleImports,
            );
        }

        // An integer or number `enum` the PHP type does not name — `type: [integer, "null"], enum: [6, 9,
        // null]`, held as `?int` — is checked by the interpreter on the CAST value, and the lenient raw
        // type rule takes `"6"`: the string passed where the enum-class spelling refused it. The raw value
        // is checked against the listed values instead, strictly in a JSON body as for an enum class.
        $inlineEnum = $constraints['enum'] ?? null;
        if (
            $enum === null
            && $readsJson
            && is_array($inlineEnum)
            && in_array($heldClass, ['int', 'float'], true)
        ) {
            $listed = array_values(array_filter($inlineEnum, static fn(mixed $value): bool => is_int($value) || is_float($value)));
            if ($listed !== [] && count($listed) === count(array_filter($inlineEnum, static fn(mixed $value): bool => $value !== null))) {
                $attributes[] = $this->rawRuleChain(
                    rules: [['rule' => 'In', 'arguments' => ['[' . implode(', ', $this->enumInValues(values: $listed, strict: true)) . ']', 'strict: true']]],
                    skip: $skip,
                    ruleImports: $ruleImports,
                );
            }
        }
        return $attributes;
    }

    /**
     * The raw rules of a property held as an array: a container, or an object.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $ruleImports
     * @return array<int, array{rule: string, arguments: array<int, string>}>
     */
    private function rawContainerRules(array $property, bool $isParameter, array &$ruleImports): array
    {
        // And for a container or an object: nothing casts `"not-an-array"` to either, so the property was
        // skipped and an optional one read as "not sent". A body only — a query string spells a one-item
        // list `?ids=1`, which arrives as a string and is still a list to the document.
        $heldType = ltrim($property['type'], '?');
        // Not for a union of types (`string|array<int>`): a scalar is one of its members. The `|` is
        // looked for outside the generics only — `array<int, array<int, float|int>>` is one list.
        $holdsArray = count($this->unions->unionMembersBesideNull($heldType)) === 1 && (
            str_contains($heldType, '<')
            || $heldType === 'array'
            || array_key_exists($heldType, $this->view->dtoSchemas())
            || $this->heldTypes->isUnionInterface($heldType)
        );
        $rawRules = [];
        if ($holdsArray && !$isParameter) {
            $isList = str_contains($heldType, '<') && !$this->unions->isMapType($heldType);
            $itemType = $this->heldTypes->arrayItemType($property);
            $itemClass = $itemType === null ? null : ltrim($itemType, '?');
            $listOfObjects = $isList && $itemClass !== null && $this->heldTypes->isGeneratedDtoType($itemClass) && !$this->heldTypes->isUnionInterface($itemClass);
            // `#[Collection]` drops an item it cannot build (`"x"`, a null the items do not admit), so
            // `[{…}, "x"]` arrived as the valid `[{…}]`. Each raw item is asked whether it is an object,
            // as the interpreter asks the value of a map of them.
            $itemRules = '[]';
            if ($listOfObjects) {
                $ruleImports[] = $this->scope->ruleClass('Callback');
                $itemArguments = [sprintf("callback: [self::class, '%s']", Yii3Traits::OBJECT_ITEM_METHOD)];
                if ($itemType !== $itemClass) {
                    $ruleImports[] = 'Yiisoft\Validator\EmptyCondition\WhenNull';
                    $itemArguments[] = sprintf('skipOnEmpty: new %s()', $this->scope->lib('WhenNull'));
                }
                $itemRules = sprintf('[new %s(%s)]', $this->scope->lib('Callback'), implode(', ', $itemArguments));
            }
            $rawRules[] = [
                'rule' => 'Each',
                'arguments' => [$itemRules, sprintf("incorrectInputMessage: '{Property} must be %s. {type} given.'", $isList ? 'an array' : 'an object')],
            ];
            // A list of generated objects is built by `#[Collection]`, which takes the members of
            // `{"a": {…}}` as readily as those of `[{…}]` and keeps no key — the interpreter then saw a
            // list. The raw value is asked whether it is one.
            if ($listOfObjects && $itemType === $itemClass) {
                $rawRules[] = ['rule' => 'Callback', 'arguments' => [sprintf("callback: [self::class, '%s']", Yii3Traits::LIST_SHAPE_METHOD)]];
            }
        }
        return $rawRules;
    }

    /**
     * The raw check that an object carries the names its class declares no property for: `Nested` with
     * an empty `Composite` per name — `Nested` asks for a path only where it has a rule to run there,
     * and that one passes any value, so presence is the whole check. Null when there is no such name.
     *
     * @param list<string> $names
     * @param array<int, string> $ruleImports
     * @return array{rule: string, arguments: array<int, string>}|null
     */
    private function undeclaredRequiredRule(array $names, array &$ruleImports): ?array
    {
        if ($names === []) {
            return null;
        }
        $compositeFqcn = $this->scope->ruleClass('Composite');
        $ruleImports[] = $compositeFqcn;
        $anyValue = sprintf('new %s([])', $this->scope->lib('Composite', $compositeFqcn));

        return [
            'rule' => 'Nested',
            'arguments' => [
                '[' . implode(', ', array_map(fn(string $name): string => $this->emission->phpStringLiteral($name) . ' => ' . $anyValue, $names)) . ']',
                'requirePropertyPath: true',
                "noPropertyPathMessage: 'Property \"{path}\" is required in {property}.'",
            ],
        ];
    }

    /**
     * The names a property's value is required to carry that its class declares no property for, read
     * from the property's own `required` (and its `allOf` members') and from the class's. Empty for a
     * value that is no generated class, and for a closed one.
     *
     * @param array<string, mixed> $constraints
     * @return list<string>
     */
    public function undeclaredRequiredNames(string $heldType, array $constraints): array
    {
        if ($this->heldTypes->isUnionInterface(PhpEmission::shortClassName($heldType))) {
            return [];
        }

        return $this->parts->undeclaredRequiredNamesOfHeldClass(heldType: $heldType, constraints: $constraints);
    }

    /**
     * Whether a schema admits objects only: `type: object`, or a `oneOf` / `anyOf` whose every branch
     * but a `{type: null}` one is such a schema.
     *
     * @param array<array-key, mixed> $schema
     */
    private function schemaPinsObject(array $schema): bool
    {
        if (array_key_exists('type', $schema)) {
            return $schema['type'] === 'object';
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches) || $branches === []) {
                continue;
            }
            $objects = 0;
            foreach ($branches as $branch) {
                if (!is_array($branch)) {
                    return false;
                }
                if (($branch['type'] ?? null) === 'null') {
                    continue;
                }
                if (!$this->schemaPinsObject($branch)) {
                    return false;
                }
                $objects++;
            }

            return $objects > 0;
        }

        return false;
    }

    /**
     * One `#[Validate]` holding several rules, run in order. Every rule after the first carries
     * `skipOnError`, so one wrong value is reported once: `1.5` for a date is "not a string", not that
     * AND "not a date".
     *
     * @param array<int, array{rule: string, arguments: array<int, string>}> $rules
     * @param array<int, string> $ruleImports
     */
    private function rawRuleChain(array $rules, string $skip, array &$ruleImports): string
    {
        $ruleImports[] = 'Yiisoft\Hydrator\Validator\Attribute\Validate';
        $ruleImports[] = 'Yiisoft\Validator\EmptyCondition\\' . $skip;
        $skipCondition = sprintf('skipOnEmpty: new %s()', $this->scope->lib($skip, 'Yiisoft\Validator\EmptyCondition\\' . $skip));

        $rendered = [];
        foreach ($rules as $index => ['rule' => $rule, 'arguments' => $arguments]) {
            $fqcn = $this->scope->ruleClass($rule);
            $ruleImports[] = $fqcn;
            $arguments[] = $skipCondition;
            if ($index > 0) {
                $arguments[] = 'skipOnError: true';
            }
            $rendered[] = sprintf('new %s(%s)', $this->scope->lib($rule, $fqcn), implode(', ', $arguments));
        }

        return sprintf('#[%s(%s)]', $this->scope->lib('Validate'), implode(', ', $rendered));
    }

    /**
     * The temporal formats a property is written in, in the order the hydrator should try them: its
     * own `format`, or those of its `oneOf`/`anyOf`/`allOf` branches — a composition carries it there. `date-time`
     * when it names none.
     *
     * @param array<string, mixed> $constraints
     * @return non-empty-array<int, string>
     */
    public function temporalFormats(array $constraints): array
    {
        $named = $this->namedTemporalFormats(schema: $constraints, depth: 0);

        $formats = array_values(array_filter(
            array: array_keys(self::TEMPORAL_WIRE_FORMATS),
            callback: static fn(string $temporalFormat): bool => in_array($temporalFormat, $named, true),
        ));

        return $formats === [] ? ['date-time'] : $formats;
    }

    /**
     * The `format`s a schema names, itself or down its composition branches. An `allOf` carries it in
     * a branch too — `allOf: [{format: date}]` was parsed as a date-time — and so does an `allOf` inside
     * a `oneOf` branch: `oneOf: [{allOf: [{format: date}]}]` refused a valid `2012-03-26`.
     *
     * @param array<mixed> $schema
     * @return list<string>
     */
    private function namedTemporalFormats(array $schema, int $depth): array
    {
        $format = $schema['format'] ?? null;
        if (is_string($format)) {
            return [$format];
        }
        if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return [];
        }
        $named = [];
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            $branches = is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [];
            foreach ($branches as $branch) {
                if (is_array($branch)) {
                    $named = [...$named, ...$this->namedTemporalFormats(schema: $branch, depth: $depth + 1)];
                }
            }
        }

        return $named;
    }

    /**
     * The rule that parses a raw temporal string the way `#[ToDateTime]` will: one `Date`/`DateTime`/
     * `Time`, or `AnyRule` over each pattern. `AnyRule` hands its message to the result with no
     * parameters, so a `{Property}` placeholder reached the client unreplaced — the property is
     * named here instead, as the framework capitalizes it.
     *
     * A `date` is also matched against its digits (`STRICT_DATE_PATTERN`): the `Date` rule parses
     * with `createFromFormat()`, which takes a one-digit month or day, and `2020-1-2` passed.
     *
     * @param array<int, string> $temporalFormats
     * @param array<int, string> $ruleImports
     * @return array{rule: string, arguments: array<int, string>}
     */
    private function temporalParserRule(array $temporalFormats, string $propertyName, array &$ruleImports): array
    {
        $kind = $temporalFormats === ['time'] ? 'time' : 'date';
        $message = $this->emission->phpStringLiteral(sprintf('%s must be a %s.', ucfirst($propertyName), $kind));
        // Each alternative is a rule expression, or the rules of a `Composite` that must all pass.
        $alternatives = [];
        foreach ($temporalFormats as $temporalFormat) {
            $dateRule = self::FORMAT_RULES[$temporalFormat];
            $fqcn = $this->scope->ruleClass($dateRule);
            $parsers = [];
            foreach (self::TEMPORAL_WIRE_FORMATS[$temporalFormat] as $wireFormat) {
                $parsers[] = sprintf("new %s(format: 'php:%s')", $this->scope->lib($dateRule, $fqcn), $wireFormat);
            }
            $ruleImports[] = $fqcn;
            if ($temporalFormat === 'date') {
                // Its digits AND its calendar: the pattern first, then the parser.
                $alternatives[] = ['composite' => $this->patternThenRule(
                    pattern: self::STRICT_DATE_PATTERN,
                    message: $this->emission->phpStringLiteral(sprintf('%s must be a date.', ucfirst($propertyName))),
                    rule: $this->scope->lib($dateRule, $fqcn),
                    ruleArguments: [sprintf("format: 'php:%s'", self::TEMPORAL_WIRE_FORMATS[$temporalFormat][0])],
                    ruleImports: $ruleImports,
                )];

                continue;
            }
            if ($temporalFormat === 'date-time') {
                // The RFC 3339 shape the interpreter checks, then the parsers, which only the calendar is
                // left to: PHP's `P` reads `+0200`, `+02`, `+25:00` and a zone name (`EST`) as offsets,
                // and all four passed.
                $anyRuleFqcn = $this->scope->ruleClass('AnyRule');
                $ruleImports[] = $anyRuleFqcn;
                $alternatives[] = ['composite' => $this->patternThenRule(
                    pattern: SchemaInterpreterRenderer::RFC3339_DATE_TIME_PATTERN,
                    message: $message,
                    rule: $this->scope->lib('AnyRule', $anyRuleFqcn),
                    ruleArguments: ['[' . implode(', ', $parsers) . ']', 'message: ' . $message],
                    ruleImports: $ruleImports,
                )];

                continue;
            }
            foreach ($parsers as $parser) {
                $alternatives[] = ['rule' => $parser];
            }
        }
        if (count($alternatives) === 1 && array_key_exists('composite', $alternatives[0])) {
            return ['rule' => 'Composite', 'arguments' => [$alternatives[0]['composite']]];
        }

        $compositeFqcn = $this->scope->ruleClass('Composite');
        $rendered = [];
        foreach ($alternatives as $alternative) {
            if (array_key_exists('composite', $alternative)) {
                $ruleImports[] = $compositeFqcn;
                $rendered[] = sprintf('new %s(%s)', $this->scope->lib('Composite', $compositeFqcn), $alternative['composite']);

                continue;
            }
            $rendered[] = $alternative['rule'];
        }

        return [
            'rule' => 'AnyRule',
            'arguments' => [
                '[' . implode(', ', $rendered) . ']',
                'message: ' . $message,
            ],
        ];
    }

    /**
     * The rules of a `Composite` that matches a raw string against `$pattern` before `$rule` runs on it.
     *
     * `$rule` carries `skipOnError`: a `Composite` runs every rule it holds, and both answer with the
     * same message, so `"nonsense"` for a date was reported twice. The parser runs only on a string the
     * pattern took — `2024-02-30` is still refused, by the parser alone.
     *
     * @param array<int, string> $ruleArguments
     * @param array<int, string> $ruleImports
     */
    private function patternThenRule(string $pattern, string $message, string $rule, array $ruleArguments, array &$ruleImports): string
    {
        $regexFqcn = $this->scope->ruleClass('Regex');
        $ruleImports[] = $regexFqcn;

        return sprintf(
            '[new %s(%s, message: %s), new %s(%s)]',
            $this->scope->lib('Regex', $regexFqcn),
            $this->emission->phpStringLiteral($pattern),
            $message,
            $rule,
            implode(', ', [...$ruleArguments, 'skipOnError: true']),
        );
    }

    /**
     * The raw rule for each member of a union type, keyed by the rule expression, valued by how the
     * message names the member — or null when a member has none (a class, a container, `mixed`), in
     * which case the union is left to the interpreter as before.
     *
     * @param array<int, string> $temporalFormats
     * @param array<int, string> $ruleImports
     * @param array<string, mixed> $numericKeywordsOf the property's schema where its numeric members' own
     *                                                 keywords are checked here, its branches carrying them
     * @return array<string, string>|null
     */
    private function rawUnionMemberRules(string $type, array $temporalFormats, array &$ruleImports, array $numericKeywordsOf = [], bool $readsJson = false): ?array
    {
        $members = [];
        // Counted apart from the rules: a class and an `array` member share one `new Each()`, and
        // keyed by rule they collapsed into a single member — the union went unchecked as if it had
        // one, and `{"fox": 7}` passed `array|Fox`.
        $memberCount = 0;
        foreach ($this->heldTypes->typeMembers($type) as $member) {
            $memberCount++;
            if ($member === 'DateTimeImmutable') {
                $parser = $this->temporalParserRule(
                    temporalFormats: $temporalFormats,
                    propertyName: 'value',
                    ruleImports: $ruleImports,
                );
                // Inside `AnyRule` only whether a member passes matters, so the parser's own message
                // never reaches anyone; the date is a string AND one of the patterns.
                $parserFqcn = $this->scope->ruleClass($parser['rule']);
                $ruleImports[] = $parserFqcn;
                $ruleImports[] = $this->scope->ruleClass('Composite');
                $ruleImports[] = $this->scope->ruleClass('StringValue');
                $composite = $this->scope->lib('Composite', $this->scope->ruleClass('Composite'));
                $string = $this->scope->lib('StringValue', $this->scope->ruleClass('StringValue'));
                $parserRule = $this->scope->lib($parser['rule'], $parserFqcn);
                $parserArguments = implode(', ', $parser['arguments']);
                $members[sprintf('new %s([new %s(), new %s(%s)])', $composite, $string, $parserRule, $parserArguments)]
                    = $temporalFormats === ['time'] ? 'a time' : 'a date';
                continue;
            }

            // An enum member is one of its values, sent as the JSON scalar it is: without it the whole
            // union went unchecked and the cast turned `true` into the `"1"` a string branch accepts.
            $enum = $this->view->enumSchemas()[$member] ?? null;
            if ($enum !== null) {
                $inFqcn = $this->scope->ruleClass('In');
                $ruleImports[] = $inFqcn;
                $values = $this->enumInValues(values: $enum['values'], strict: true);
                $members[sprintf('new %s([%s], strict: true)', $this->scope->lib('In', $inFqcn), implode(', ', $values))] = 'one of ' . $member;
                continue;
            }

            // A class or a list member is an array on the wire, and nothing else is: a scalar the cast
            // would turn into the class, or into `true` for `array|bool`, is refused here. The class's own
            // keywords are `Nested`'s, the list's the interpreter's.
            $isGeneratedClass = array_key_exists(PhpEmission::shortClassName($member), $this->view->dtoSchemas()) && !$this->heldTypes->isUnionInterface($member);
            // A union interface member is held as the decoded object (`renderYii3Parameter()`): an
            // object on the wire as well, its members the interpreter's. Without a rule for it the
            // union went unchecked, and the cast made `7` the `"7"` a string member accepts.
            $isUnionInterface = array_key_exists(PhpEmission::shortClassName($member), $this->view->dtoSchemas()) && $this->heldTypes->isUnionInterface($member);
            $scalar = match (true) {
                $member === 'int' => ['Integer', 'an integer'],
                $member === 'float' => ['Number', 'a number'],
                $member === 'string' => ['StringValue', 'a string'],
                $member === 'bool' => ['BooleanValue', 'a boolean'],
                $isGeneratedClass, $isUnionInterface => ['Each', 'an object'],
                $member === 'array' => ['Each', 'an array'],
                default => null,
            };
            if ($scalar === null) {
                return null;
            }
            // A class carrying a `required` name it declares no property for asks the raw object for it.
            $presence = $isGeneratedClass
                ? $this->undeclaredRequiredRule(
                    names: $this->undeclaredRequiredNames($member, []),
                    ruleImports: $ruleImports,
                )
                : null;
            if ($presence !== null) {
                $nestedFqcn = $this->scope->ruleClass('Nested');
                $ruleImports[] = $nestedFqcn;
                $members[sprintf('new %s(%s)', $this->scope->lib('Nested', $nestedFqcn), implode(', ', $presence['arguments']))] = $scalar[1];

                continue;
            }
            $fqcn = $this->scope->ruleClass($scalar[0]);
            $ruleImports[] = $fqcn;
            // A boolean member takes the JSON `true` and `false` alone. The rule's defaults take `1`,
            // `0`, `"1"` and `"0"` as well: beside a date, an integer out of its branch's bounds
            // passed as a boolean, was held as a timestamp date, and nothing after the hydration
            // saw the integer again.
            $memberRule = $member === 'bool'
                ? 'new ' . $this->scope->lib($scalar[0], $fqcn) . '(trueValue: true, falseValue: false, strict: true)'
                : 'new ' . $this->scope->lib($scalar[0], $fqcn) . '()';
            // A numeric member of a JSON class takes a JSON number alone, as the property's own rule does:
            // `Integer` and `Number` take `"5"`. Beside a string member the string is that member's anyway.
            $jsonNumber = $readsJson && in_array($member, ['int', 'float'], true) && !in_array('string', $this->heldTypes->typeMembers($type), true)
                ? [sprintf("new %s(callback: [self::class, '%s'])", $this->scope->lib('Callback', $this->scope->ruleClass('Callback')), Yii3Traits::JSON_NUMBER_METHOD)]
                : [];
            if ($jsonNumber !== []) {
                $ruleImports[] = $this->scope->ruleClass('Callback');
            }
            // A numeric member carries its branch's enum and bounds: beside a date member and an
            // array-typed one no `#[ToString]` protects the int, `#[ToDateTime]` reads it as a Unix
            // timestamp, and `{"raven": 4}` was held as 1970-01-01T00:00:04 against `enum: [3]`.
            $keywordRules = in_array($member, ['int', 'float'], true)
                ? $this->numericBranchKeywordRules(
                    branchType: $member === 'int' ? 'integer' : 'number',
                    constraints: $numericKeywordsOf,
                    ruleImports: $ruleImports,
                )
                : [];
            if ($keywordRules !== [] || $jsonNumber !== []) {
                $compositeFqcn = $this->scope->ruleClass('Composite');
                $ruleImports[] = $compositeFqcn;
                $memberRule = sprintf('new %s([%s])', $this->scope->lib('Composite', $compositeFqcn), implode(', ', [...$jsonNumber, $memberRule, ...$keywordRules]));
            }
            $members[$memberRule] = $scalar[1];
        }

        return $memberCount > 1 ? $members : null;
    }

    /**
     * The enum, bound and `multipleOf` rules of the one `oneOf` / `anyOf` member of this numeric type, rendered for
     * a `Composite` beside the type rule — none when no member, or more than one, has the type.
     *
     * The member may sit one level down, as the PHP type flattens it: in a nested `oneOf` / `anyOf`, or
     * asserted through an `allOf`. Only a direct branch was looked at, so `{anyOf: [date, {anyOf: [{integer,
     * maximum: -30}, boolean]}]}` got a bare integer rule, and `#[ToDateTime]` read `-25` as a timestamp date.
     *
     * @param array<string, mixed> $constraints
     * @param array<int, string> $ruleImports
     * @return list<string>
     */
    private function numericBranchKeywordRules(string $branchType, array $constraints, array &$ruleImports): array
    {
        $matching = $this->numericUnionMembers(schema: $constraints, branchType: $branchType, depth: 0);
        if (count($matching) !== 1 || $matching[0] === null) {
            return [];
        }
        $branch = $matching[0];

        $rules = [];
        foreach (
            [
                'minimum' => 'GreaterThanOrEqual',
                'maximum' => 'LessThanOrEqual',
                'exclusiveMinimum' => 'GreaterThan',
                'exclusiveMaximum' => 'LessThan',
            ] as $keyword => $rule
        ) {
            $bound = $branch[$keyword] ?? null;
            if (is_numeric($bound)) {
                $fqcn = $this->scope->ruleClass($rule);
                $ruleImports[] = $fqcn;
                $rules[] = sprintf("new %s(%s, type: 'original')", $this->scope->lib($rule, $fqcn), $this->numberLiteral($bound));
            }
        }
        // `multipleOf` has no yiisoft rule: a static check of this class, one per divisor.
        $multipleOf = $branch['multipleOf'] ?? null;
        if ((is_int($multipleOf) || is_float($multipleOf)) && $multipleOf > 0) {
            $callbackFqcn = $this->scope->ruleClass('Callback');
            $ruleImports[] = $callbackFqcn;
            $method = Yii3Traits::MULTIPLE_OF_METHOD . strtr($this->numberLiteral($multipleOf), Yii3Traits::MULTIPLE_OF_NAME_SPELLING);
            $rules[] = sprintf("new %s(callback: [self::class, '%s'])", $this->scope->lib('Callback', $callbackFqcn), $method);
        }
        $enum = $branch['enum'] ?? null;
        $values = is_array($enum) ? array_values(array_filter(
            array: $enum,
            callback: static fn(mixed $value): bool => is_int($value) || is_float($value),
        )) : [];
        if ($values !== []) {
            $listed = [];
            foreach ($values as $value) {
                $listed[] = $this->numberLiteral($value);
                // JSON has one number type: `3.0` IS the 3 the enum lists, decoded to a float.
                if (is_int($value)) {
                    $listed[] = PhpEmission::numericLiteral((float)$value);
                }
            }
            $inFqcn = $this->scope->ruleClass('In');
            $ruleImports[] = $inFqcn;
            $rules[] = sprintf('new %s([%s], strict: true)', $this->scope->lib('In', $inFqcn), implode(', ', $listed));
        }

        return $rules;
    }

    /**
     * The `oneOf` / `anyOf` members of this schema that declare the numeric type, found through nested
     * `oneOf` / `anyOf` members and `allOf` assertions, each with the keywords it carries. A null entry is a
     * member of the type whose keywords cannot be read safely — an `allOf` naming one keyword twice, or a
     * member with keywords of its own around a nested union — and keeps the caller from carrying any.
     *
     * @param array<mixed> $schema
     * @return list<array<mixed>|null>
     */
    private function numericUnionMembers(array $schema, string $branchType, int $depth): array
    {
        if ($depth > 8) {
            return [null];
        }
        $found = [];
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                array_push($found, ...$this->numericMemberCandidates(branch: $branch, branchType: $branchType, depth: $depth));
            }
        }

        return $found;
    }

    /**
     * The numeric members of this one `oneOf` / `anyOf` branch — see `numericUnionMembers()`.
     *
     * @param array<mixed> $branch
     * @return list<array<mixed>|null>
     */
    private function numericMemberCandidates(array $branch, string $branchType, int $depth): array
    {
        $nestsUnion = is_array($branch['oneOf'] ?? null) || is_array($branch['anyOf'] ?? null);
        $asserts = is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [];
        if ($nestsUnion) {
            $nested = $this->numericUnionMembers(schema: $branch, branchType: $branchType, depth: $depth + 1);
            if ($nested === []) {
                return $this->declaresType(schema: $branch, branchType: $branchType) ? [$branch] : [];
            }
            // Keywords beside the nested union narrow every member of it; they are not merged in.
            foreach (array_keys($branch) as $key) {
                if (!in_array($key, ['oneOf', 'anyOf', 'title', 'description'], true)) {
                    return [null];
                }
            }

            return $nested;
        }
        if ($asserts === []) {
            return $this->declaresType(schema: $branch, branchType: $branchType) ? [$branch] : [];
        }
        // An `allOf` member asserts its type and keywords on the branch: merged into one schema, unless a
        // part cannot be read inline or two parts name one keyword.
        $merged = [];
        $readable = true;
        foreach ([$branch, ...$asserts] as $part) {
            if (!is_array($part) || array_key_exists('$ref', $part) || is_array($part['oneOf'] ?? null) || is_array($part['anyOf'] ?? null)) {
                $readable = false;

                continue;
            }
            foreach ($part as $key => $value) {
                if ($key === 'allOf') {
                    if ($part !== $branch) {
                        $readable = false;
                    }

                    continue;
                }
                if (array_key_exists($key, $merged) && $merged[$key] !== $value) {
                    $readable = false;
                }
                $merged[$key] = $value;
            }
        }
        if (!$this->declaresType(schema: $merged, branchType: $branchType)) {
            return [];
        }

        return $readable ? [$merged] : [null];
    }

    /**
     * Whether this schema's own `type` is, or lists, the given JSON type.
     *
     * @param array<mixed> $schema
     */
    private function declaresType(array $schema, string $branchType): bool
    {
        $declared = $schema['type'] ?? null;

        return $declared === $branchType || (is_array($declared) && in_array($branchType, $declared, true));
    }

    /**
     * Adds `skipOnEmpty: new WhenNull()` to every rule that is not `#[Required]`.
     *
     * @param array<int, string> $attributes
     * @param array<int, string> $ruleImports
     * @return array<int, string>
     */
    private function skipNullOnEach(array $attributes, array &$ruleImports): array
    {
        $skipped = [];
        foreach ($attributes as $attribute) {
            // `Required` is exempt by meaning; `ToDateTime` and `Collection` are HYDRATOR attributes
            // and have no such parameter at all — passing it to them killed every request with
            // "Unknown named parameter $skipOnEmpty".
            if (
                str_starts_with($attribute, '#[' . $this->scope->lib('Required', 'Yiisoft\Validator\Rule\Required'))
                || str_starts_with($attribute, '#[' . $this->scope->lib('ToDateTime'))
                || str_starts_with($attribute, '#[' . $this->scope->lib('ToString', 'Yiisoft\Hydrator\Attribute\Parameter\ToString'))
                || str_starts_with($attribute, '#[' . $this->scope->lib('Collection'))
            ) {
                $skipped[] = $attribute;
                continue;
            }

            // The FRAMEWORK's own condition, not one of ours — and `WhenNull` for every property,
            // nullable or not. `getPropertyValue()` returns null for a property the payload never
            // carried, so this one condition covers absence and an explicit null alike, and the
            // interpreter is left as the single judge of both. `WhenMissing` here instead let the
            // rules fire on an explicit null and report the same mistake twice more: an optional
            // `string` sent as null produced "must be of type string", "must be a string" and
            // "must be a string. null given." — one mistake, one message is the rule everywhere
            // else in this package.
            $ruleImports[] = 'Yiisoft\Validator\EmptyCondition\WhenNull';
            $condition = 'new ' . $this->scope->lib('WhenNull') . '()';
            $skipped[] = str_ends_with($attribute, ')]')
                ? substr($attribute, 0, -2) . ', skipOnEmpty: ' . $condition . ')]'
                : substr($attribute, 0, -1) . '(skipOnEmpty: ' . $condition . ')]';
        }

        return $skipped;
    }

    /**
     * `#[Nested]` for a nested DTO, `#[Each(new Nested())]` for a list of them.
     *
     * Both are argument-free on purpose: a bare `#[Nested]` reads the nested class's own attributes
     * (measured), so the rule set is never repeated and a self-recursive schema terminates on its own.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $ruleImports
     * @return array<int, string>
     */
    private function nestingAttributes(array $property, array &$ruleImports): array
    {
        // A union interface is held as the decoded array, which `Nested` refuses; the interpreter checks it.
        if ($this->heldTypes->isGeneratedDtoType($property['type'])) {
            return $this->heldTypes->isUnionInterface($property['type']) ? [] : [$this->rule('Nested', [], $ruleImports)];
        }

        // `Shade|string`: the class checks itself when it is what the property holds, and `Nested` alone
        // refused the string. Nothing checked the object before — `{}` passed a `required` of the class.
        // A `DateTimeImmutable` is an object without rules of its own, so `Nested` passes it as it is and
        // judges the class by its attributes; an enum member is held as its backing scalar, which `In`
        // takes; a plain `array` member is the list `Each` takes. Before, any of the three beside the
        // class left the class unchecked: `{"elk": {"cat": "ga"}}` passed a `maxLength: 1` of the class.
        $unionClass = $this->parts->unionClassBesideScalars($property['type']);
        // Beside `bool` the class is held as the decoded array (see `renderYii3Parameter()`), which
        // `Nested` refuses; the interpreter checks it against the class's branch.
        if ($unionClass !== null && $this->heldTypes->unionClassBesideBool($property['type'])) {
            return [];
        }
        if ($unionClass !== null && !$this->heldTypes->isUnionInterface($unionClass)) {
            $alternatives = [];
            foreach ($this->heldTypes->typeMembers($property['type']) as $member) {
                // The hydrator keeps an enum member as its backing scalar, which `Nested` refused:
                // `oneOf: [{type: string}, {type: integer, enum: [8]}, {type: object}]` turned `8` away.
                $enum = $this->view->enumSchemas()[$member] ?? null;
                if ($enum !== null) {
                    $inFqcn = $this->scope->ruleClass('In');
                    $ruleImports[] = $inFqcn;
                    $values = $this->enumInValues(values: $enum['values'], strict: true);
                    $alternatives[] = sprintf('new %s([%s], strict: true)', $this->scope->lib('In', $inFqcn), implode(', ', $values));
                    continue;
                }
                $rule = match ($member) {
                    'int' => 'Integer',
                    'float' => 'Number',
                    'string' => 'StringValue',
                    'bool' => 'BooleanValue',
                    'array' => 'Each',
                    default => 'Nested',
                };
                $fqcn = $this->scope->ruleClass($rule);
                $ruleImports[] = $fqcn;
                $alternatives[] = sprintf('new %s()', $this->scope->lib($rule, $fqcn));
            }
            $alternatives = array_values(array_unique($alternatives));
            if (count($alternatives) === 1) {
                return [$this->rule('Nested', [], $ruleImports)];
            }

            return [$this->rule('AnyRule', ['[' . implode(', ', $alternatives) . ']'], $ruleImports)];
        }

        $itemType = $this->heldTypes->arrayItemType($property);
        if ($itemType !== null && $this->heldTypes->isGeneratedDtoType($itemType) && !$this->heldTypes->isUnionInterface($itemType)) {
            // `#[Collection]` is a HYDRATOR attribute, not a rule, and without it the elements arrive
            // as plain arrays and the constructor is never satisfied: "cannot be instantiated because
            // it has 2 required parameters in constructor, but passed only 1". The docblock item type
            // is not read by the hydrator — only this attribute names the element class.
            $ruleImports[] = 'Yiisoft\Hydrator\Attribute\Parameter\Collection';

            return [
                '#[' . $this->scope->lib('Collection') . '(' . PhpEmission::shortClassName($itemType) . '::class)]',
                $this->rule('Each', [$this->nestedItemRule($ruleImports)], $ruleImports),
            ];
        }

        return [];
    }

    /**
     * The rule the `Each` of a list of generated classes runs on an item: `Nested`, through the check that
     * stops it once the validation reported its hundred failures ({@see nestedItemMethodBody()}).
     *
     * @param array<int, string> $ruleImports
     */
    private function nestedItemRule(array &$ruleImports): string
    {
        $fqcn = $this->scope->ruleClass('Callback');
        $ruleImports[] = $fqcn;

        return sprintf("new %s(callback: [self::class, '%s'])", $this->scope->lib('Callback', $fqcn), Yii3Traits::NESTED_ITEM_METHOD);
    }

    /**
     * The `min:`/`max:` arguments of a `Length` or `Count` rule, or `exactly:` when the two are equal.
     *
     * yiisoft refuses `min` equal to `max` with `InvalidArgumentException('Use $exactly instead.')`, and
     * it throws while VALIDATING, so `minItems: 2, maxItems: 2` refused every payload, valid ones too.
     *
     * @return array<int, string>
     */
    private function limitArguments(mixed $min, mixed $max): array
    {
        if ($min !== null && $max !== null && (int)$min === (int)$max) {
            return ['exactly: ' . (int)$min];
        }

        $arguments = [];
        if ($min !== null) {
            $arguments[] = 'min: ' . (int)$min;
        }
        if ($max !== null) {
            $arguments[] = 'max: ' . (int)$max;
        }

        return $arguments;
    }

    /**
     * Whether yiisoft accepts these bounds. It throws while VALIDATING on a negative bound or on `min`
     * above `max`, so such a pair gets no rule and stays with the interpreter, which reads it as written —
     * as does a pair with a limit that is no whole number.
     */
    private function limitsAreUsable(mixed $min, mixed $max): bool
    {
        // A limit that is no whole number (`maxLength: "short"`, `2.5`) is no count: every other mode
        // ignores it, and `(int)` read `"short"` as `max: 0`.
        foreach ([$min, $max] as $limit) {
            if ($limit !== null && DtoSchemaKeywords::intConstraint($limit) === null) {
                return false;
            }
        }
        if (($min !== null && (int)$min < 0) || ($max !== null && (int)$max < 0)) {
            return false;
        }

        return $min === null || $max === null || (int)$min <= (int)$max;
    }

    /**
     * Emits one rule attribute and records its import.
     *
     * @param array<int, string> $arguments
     * @param array<int, string> $ruleImports
     */
    private function rule(string $rule, array $arguments, array &$ruleImports): string
    {
        $fqcn = $this->scope->ruleClass($rule);
        $ruleImports[] = $fqcn;

        return '#[' . $this->scope->lib($rule, $fqcn)
            . ($arguments === [] ? '' : '(' . implode(', ', $arguments) . ')') . ']';
    }

    private function numberLiteral(mixed $value): string
    {
        return is_float($value) || str_contains((string)$value, '.')
            ? PhpEmission::numericLiteral((float)$value)
            : (string)(int)$value;
    }

    private function regexLiteral(string $pattern): string
    {
        return $this->emission->phpStringLiteral(DtoSchemaKeywords::delimitPattern($pattern));
    }

    /**
     * Drops the keywords the emitted RULES already enforce, so one mistake is reported once.
     *
     * The mirror of Laravel mode's pruning, and needed for the same reason: the interpreter now
     * receives every scalar keyword (Symfony mode can drop them because it has a constraint for each;
     * this mode cannot), so anything a native rule covers would otherwise produce two messages for
     * one payload — Yii's and ours.
     *
     * Only the keywords actually emitted are pruned. `uniqueItems` over OBJECTS, an unmapped `format`
     * and a `type` on a union all stay, because no rule was emitted for them.
     *
     * @param array<string, mixed> $constraints
     * @param array<int, SchemaProperty> $properties
     * @return array<string, mixed>
     */
    public function pruneNativelyCovered(array $constraints, array $properties): array
    {
        $propertyConstraints = $constraints['properties'] ?? null;
        if (!is_array($propertyConstraints)) {
            // No `properties` left at all when every one of them is a nested DTO — the names still
            // have to be listed beside `additionalProperties` (below).
            if (!array_key_exists('additionalProperties', $constraints) || $properties === []) {
                return $constraints;
            }
            $propertyConstraints = [];
        }

        foreach ($properties as $property) {
            $name = $property['openApiName'];
            if (!is_array($propertyConstraints[$name] ?? null)) {
                continue;
            }

            $kept = KeywordCoverage::withoutCovered(
                mode: KeywordCoverage::YII3,
                schema: $propertyConstraints[$name],
                covered: $this->nativelyCoveredKeywords($property),
            );

            // Put `nullable` BACK. The filter drops it because Symfony expresses nullability in the
            // PHP type and its interpreter never needs it; here the interpreter is the only thing
            // that sees the value, and without this a property the schema explicitly marks nullable
            // had its own null rejected — `field "f" must be of type array`.
            if ($this->schemaAllowsNull($property)) {
                $kept['nullable'] = true;
            }

            $propertyConstraints[$name] = $kept;
        }

        // A property the class holds as a nested DTO (or a `$ref` it otherwise materializes) leaves no
        // schema behind — its own class validates it — and with it went its NAME. Beside
        // `additionalProperties` the interpreter then read the key the payload carries as an
        // undeclared one: `{"leaf": {...}}` was refused as "additional property \"leaf\"" for every
        // value. Every declared name stays listed, with nothing to check where nothing is left.
        if (array_key_exists('additionalProperties', $constraints)) {
            foreach ($properties as $property) {
                if (!array_key_exists($property['openApiName'], $propertyConstraints)) {
                    $propertyConstraints[$property['openApiName']] = [];
                }
            }
        }

        $constraints['properties'] = $propertyConstraints;

        return $constraints;
    }

    /**
     * The keywords a rule was emitted for on this property.
     *
     * @param SchemaProperty $property
     * @return array<int, string>
     */
    private function nativelyCoveredKeywords(array $property): array
    {
        // The view `validationAttributes()` builds its rules from: a keyword `type` does not pin got
        // no rule, so it is not covered.
        $schema = $this->parts->withoutKeywordsTheTypeDoesNotPin(schema: $property['constraints'] ?? [], phpType: $property['type']);
        $covered = [];

        $unusableLimits = [];
        foreach ([['minLength', 'maxLength'], ['minItems', 'maxItems']] as [$minKey, $maxKey]) {
            if (!$this->limitsAreUsable($schema[$minKey] ?? null, $schema[$maxKey] ?? null)) {
                array_push($unusableLimits, $minKey, $maxKey);
            }
        }

        foreach (['minLength', 'maxLength', 'pattern', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'minItems', 'maxItems'] as $keyword) {
            if (in_array($keyword, $unusableLimits, true)) {
                continue;
            }
            if (array_key_exists($keyword, $schema)) {
                // An uncompilable pattern got no rule (see `patternCompiles()`): the interpreter keeps it.
                if ($keyword === 'pattern' && (!is_string($schema['pattern']) || $schema['pattern'] === '' || !$this->interpreter->patternCompiles($schema['pattern']))) {
                    continue;
                }
                $covered[] = $keyword;
            }
        }

        // A date's `const` / `enum` are judged in its raw chain (`dateListedValues()`).
        if ($this->dateListedValues($property) !== []) {
            array_push($covered, ...array_values(array_intersect(['const', 'enum'], array_keys($property['constraints'] ?? []))));
        }

        // Only when a rule was actually EMITTED for it. Marking `format` covered on the strength of
        // the table alone left `format: time` enforced nowhere: the rule is skipped for a string
        // property, and the interpreter had already had the keyword taken away from it.
        $format = $schema['format'] ?? null;
        if (
            is_string($format)
            && array_key_exists($format, self::FORMAT_RULES)
            && $this->formatRuleApplies($property, self::FORMAT_RULES[$format])
        ) {
            $covered[] = 'format';
        }

        // `type` stays in the interpreter unless the schema allows null. The rule alone cannot catch
        // an explicit null on a non-nullable property: it carries `WhenNull`, so it steps aside for
        // exactly that value. The interpreter has the wire shape and judges it once.
        // A `type` list got no rule (see the emission above), so it is not covered either: as an
        // array offset it was a TypeError that stopped the whole generation.
        if (
            is_string($schema['type'] ?? null)
            && array_key_exists($schema['type'], self::TYPE_RULES)
            && $this->typeRuleApplies($property)
            && ($this->unions->propertyIsRequiredOnInput($property) || $this->schemaAllowsNull($property))
        ) {
            $covered[] = 'type';
        }

        return $covered;
    }

    /**
     * Whether the SCHEMA allows null — not whether the PHP type happens to.
     *
     * `$property['nullable']` is true for every OPTIONAL property, because the generated PHP type has
     * to admit null for an unsent key. The document's own `nullable` is a different question, and
     * confusing the two let an explicit null through for a property whose schema forbids it.
     *
     * @param SchemaProperty $property
     */
    private function schemaAllowsNull(array $property): bool
    {
        $schema = $property['constraints'] ?? [];
        if ($this->schemaClassifier->honoursNullable($schema)) {
            return true;
        }

        $type = $schema['type'] ?? null;
        if (is_array($type) && in_array('null', $type, true)) {
            return true;
        }

        // For a REQUIRED property the generator's own flag is trustworthy — nothing else can have set
        // it — and it is the only place nullability declared through a `$ref` shows up, since the
        // property's own constraints carry the reference rather than the referenced keywords.
        return $this->unions->propertyIsRequiredOnInput($property) && $property['nullable'];
    }

    /**
     * The `type` of an `allOf` part that names the scalar the property is declared as, or null. Parts
     * that disagree on `type` do not fold, yet the property is still declared as one of them — `allOf:
     * [{type: object}, {type: string}]` is a `?string` — and every part applies to the value, so that
     * part's type rule refuses only what the schema refuses. Without it the hydrator dropped `{}` it
     * could not cast to a string, and the payload read as one without the key.
     *
     * @param array<string, mixed> $constraints
     */
    private function typeOfAnAllOfPartDeclared(array $constraints, string $phpType): ?string
    {
        $declared = match (ltrim($phpType, '?')) {
            'string' => 'string',
            'int' => 'integer',
            'float' => 'number',
            'bool' => 'boolean',
            default => null,
        };
        $parts = $constraints['allOf'] ?? null;
        if ($declared === null || !is_array($parts)) {
            return null;
        }
        foreach ($parts as $part) {
            if (is_array($part) && ($part['type'] ?? null) === $declared) {
                return $declared;
            }
        }

        return null;
    }

    /**
     * The `type` of the one member a `oneOf` / `anyOf` holds beside `{type: null}` members, or null.
     *
     * @param array<string, mixed> $constraints
     */
    private function typeBesideANullMember(array $constraints): ?string
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $members = $constraints[$keyword] ?? null;
            if (!is_array($members)) {
                continue;
            }
            $types = [];
            foreach ($members as $member) {
                $type = is_array($member) ? $this->memberScalarType($member) : null;
                if (!is_string($type)) {
                    return null;
                }
                if ($type !== 'null') {
                    $types[] = $type;
                }
            }

            // A lone member (`anyOf: [{type: string}]`) is that type as much as one beside `null` is — and so
            // are members that all name it (`oneOf: [{type: string, maxLength: 3}, {type: string, minLength: 5}]`):
            // declared `?string` alike, and without the rule the cast turned `1` into `"1"`, which one member took.
            return $types !== [] && count(array_unique($types)) === 1 ? $types[0] : null;
        }

        return null;
    }

    /**
     * The one `type` a union member names: its own, or the one it reaches through an `allOf` whose
     * parts agree on it or a `$ref` to a scalar alias. `anyOf: [{allOf: [{type: integer}]}]` is declared `?int`
     * like `anyOf: [{type: integer}]`, and without the type rule the caster turned `[2]` into `2`.
     *
     * @param array<mixed> $member
     */
    private function memberScalarType(array $member, int $depth = 0): ?string
    {
        $type = $member['type'] ?? null;
        if (is_string($type) || $depth > 8) {
            return is_string($type) ? $type : null;
        }
        $ref = $member['$ref'] ?? null;
        if (is_string($ref)) {
            $alias = $this->nested->nestedScalarRefDefinition($ref, $this->view->constraintSourceFile() ?? $this->view->rootSpecFile());

            return is_array($alias) ? $this->memberScalarType($alias, $depth + 1) : null;
        }
        $allOf = $member['allOf'] ?? null;

        return is_array($allOf) ? $this->allOfScalarType($allOf, $depth + 1) : null;
    }

    /**
     * The one `type` the parts of an `allOf` agree on. A part that names no type at all
     * (`{maxLength: 3}`, `{format: int64}`) narrows the value without changing its kind, so it is
     * skipped; a part that names one indirectly but resolves to no scalar makes the answer unknown.
     * `integer` beside `number` is the narrower `integer`.
     *
     * @param array<mixed> $allOf
     */
    private function allOfScalarType(array $allOf, int $depth): ?string
    {
        $agreed = null;
        foreach ($allOf as $part) {
            if (!is_array($part)) {
                return null;
            }
            $type = $this->memberScalarType($part, $depth);
            if ($type === null) {
                foreach (['type', '$ref', 'allOf', 'anyOf', 'oneOf', 'not', 'properties', 'items'] as $keyword) {
                    if (array_key_exists($keyword, $part)) {
                        return null;
                    }
                }

                continue;
            }
            if ($agreed === null || $agreed === $type) {
                $agreed = $type;

                continue;
            }
            $pair = [$agreed, $type];
            sort($pair);
            if ($pair !== ['integer', 'number']) {
                return null;
            }
            $agreed = 'integer';
        }

        return $agreed;
    }

    /**
     * Whether a `type` rule may be emitted for this property.
     *
     * Only when the PHP type IS the scalar the schema names. A union, a list, a temporal and a
     * generated enum all satisfy `type: string` or `type: integer` in the document while holding
     * something a scalar rule rejects — measured on the demo spec, where every payload came back
     * with "Type must be a string." for a property holding a perfectly valid enum member.
     *
     * @param SchemaProperty $property
     */
    private function typeRuleApplies(array $property): bool
    {
        $type = ltrim($property['type'], '?');

        return !$this->heldTypes->isWireBoolean($property)
            && !str_contains($type, '|')
            && !str_contains($type, '<')
            && $type !== 'DateTimeImmutable'
            && !array_key_exists($type, $this->view->enumSchemas())
            && !array_key_exists($type, $this->view->dtoSchemas());
    }

    /**
     * Whether the class being rendered reads its scalars as JSON: `true` and `5`, never `"1"` or `"5"`.
     * Not a class a value reaches as text — a parameters class, a form or multipart body and every class
     * they reach (`stringWireClasses()`) — where `"1"` IS the boolean and `"5"` the integer.
     *
     * The rules sit on the class itself, and a class of a document another one `--ref`s is written by
     * both runs. A raw rule cannot ask where its value came from — `ValidateResolver` hands it the one
     * value, never the request — so the reading is fixed when the file is written, by the class's OWN
     * document's operations, which both runs read alike. Another document's form body or parameter
     * reaching it reads it as its own document does (README.yii3, the JSON class boundary).
     */
    private function readsJsonScalars(): bool
    {
        return !array_key_exists($this->scope->rulesOwner(), $this->stringWireClasses());
    }

    /**
     * The classes a value reaches as text, each decided by its own document: the components its
     * operations send as text (`textWireComponentClasses()`), this run's own parameters classes and
     * inline form bodies, and every generated class of the SAME document the hydrator builds or checks
     * from them — a class a property's type names (alone, in a union, as a list or map item), the members
     * of a union interface, and the classes a `oneOf` / `anyOf` or a discriminator names.
     *
     * @return array<string, true>
     */
    private function stringWireClasses(): array
    {
        if ($this->stringWireCache !== null) {
            return $this->stringWireCache;
        }

        $queue = [];
        foreach (array_keys($this->view->dtoSchemas()) as $className) {
            if (array_key_exists($className, $this->parts->textWireComponentClasses($this->documentOf($className)))) {
                $queue[] = $className;
            }
        }
        // A parameters class and an inline body belong to an operation of this run's own document: no
        // other run writes them. A component sent as a body is among the document's own text wires above.
        $operationRoots = array_keys($this->view->parameterPayloadClasses());
        foreach (array_keys($this->view->requestPayloadClasses()) as $className) {
            $mediaTypes = $this->view->requestBodyMediaTypes()[$className] ?? [];
            $jsonOnly = $mediaTypes !== [];
            foreach ($mediaTypes as $mediaType) {
                $jsonOnly = $jsonOnly && OperationSchemas::isJsonMediaTypeName($mediaType);
            }
            if (!$jsonOnly) {
                $operationRoots[] = $className;
            }
        }
        foreach ($operationRoots as $className) {
            if (!array_key_exists($className, $this->documentComponentClasses($this->documentOf($className)))) {
                $queue[] = $className;
            }
        }

        $reached = [];
        while ($queue !== []) {
            $className = array_pop($queue);
            if (array_key_exists($className, $reached)) {
                continue;
            }
            $reached[$className] = true;
            $next = $this->heldTypes->classesImplementing($className);
            foreach ($this->view->discriminatorSchemas()[$className]['mapping'] ?? [] as $member) {
                $next[] = $member;
            }
            foreach ($this->types->getSchemaProperties($className) as $property) {
                preg_match_all('/[A-Za-z_][A-Za-z0-9_\\\]*/', $property['type'], $names);
                foreach ($names[0] as $name) {
                    $next[] = PhpEmission::shortClassName($name);
                }
            }
            $schema = $this->view->dtoSchemas()[$className] ?? null;
            foreach (['oneOf', 'anyOf'] as $keyword) {
                $branches = is_array($schema) && is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [];
                foreach ($branches as $branch) {
                    $ref = is_array($branch) ? $branch['$ref'] ?? null : null;
                    if (is_string($ref)) {
                        $next[] = $this->references->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
                    }
                }
            }
            foreach ($next as $nextClass) {
                if (
                    array_key_exists($nextClass, $this->view->dtoSchemas())
                    && !array_key_exists($nextClass, $reached)
                    && $this->documentOf($nextClass) === $this->documentOf($className)
                ) {
                    $queue[] = $nextClass;
                }
            }
        }

        return $this->stringWireCache = $reached;
    }

    /**
     * The document a class was declared in, as `$preparedDocuments` keys it: its file, `''` for an array
     * document.
     */
    private function documentOf(string $className): string
    {
        return $this->shapes->getSchemaSourceFile($className) ?? $this->view->rootSpecFile() ?? '';
    }

    /**
     * The classes a document's `components.schemas` declare.
     *
     * @return array<string, true>
     */
    private function documentComponentClasses(string $document): array
    {
        $components = $this->view->preparedDocuments()[$document]['components'] ?? null;
        $schemas = is_array($components) && is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
        $classes = [];
        foreach (array_keys($schemas) as $schemaName) {
            $classes[SchemaNames::schemaClassName((string)$schemaName)] = true;
        }

        return $classes;
    }

    /**
     * The values an `In` lists for an enum. A strict comparison holds `1` and `1.0` apart, yet JSON has
     * one number type and `1.0` IS the integer 1, decoded to a float: an int member is listed as both.
     * A lenient one (a parameter, sent as text) compares loosely and needs only the member.
     *
     * @param array<int, float|int|string> $values
     * @return list<string>
     */
    private function enumInValues(array $values, bool $strict): array
    {
        $listed = [];
        foreach ($values as $value) {
            $listed[] = var_export($value, true);
        }
        if ($strict) {
            foreach ($values as $value) {
                if (is_int($value)) {
                    $listed[] = var_export((float)$value, true);
                }
            }
        }

        return $listed;
    }
}
