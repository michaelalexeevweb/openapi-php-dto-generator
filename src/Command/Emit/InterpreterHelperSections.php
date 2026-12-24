<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Target\Emission\Syntax;

/**
 * The helper methods the interpreter's walk calls, as the mode needs them: the two Laravel modes' wire
 * judge, the readings of a wire schema (`x-php-schema-of`), the type matchers, the views of a value, the
 * nested-DTO and path helpers, and the applicators that collect what an annotation evaluated. The walk's
 * own sections are `InterpreterWalkRenderer`'s; these are written next to them in the validation trait.
 *
 * Made by `SchemaInterpreterRenderer` for the run.
 *
 * @internal
 */
final readonly class InterpreterHelperSections
{
    public function __construct(
        private GenerationConfig $config,
        private KernelSource $kernel,
    ) {
    }

    /**
     * The methods the two Laravel modes judge a body with: the readings of `[]` and of a map, and the
     * wire judge with its rule.
     *
     * @return list<string>
     */
    public function wireJudgeMethods(): array
    {
        $sections = [];
        if (in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)) {
            $sections[] = <<<'PHP'
    /**
     * The validated data with every empty `[]` read as the `{}` it most likely was: the validator judged the raw
     * JSON, but `validated()` holds `{}` as `[]`, so a union member is matched against both readings — read as a
     * list alone, `{"b": {}}` failed a member's `b: {not: {type: array}}` and was built as the next one (5.3.4).
     *
     * @internal
     */
    public static function openApiEmptyArraysAsObjects(mixed $value): mixed
    {
        if ($value === []) {
            return new \stdClass();
        }
        if (!is_array($value)) {
            return $value;
        }
        $read = [];
        foreach ($value as $key => $item) {
            $read[$key] = self::openApiEmptyArraysAsObjects($item);
        }

        return $read;
    }

    /**
     * Whether the validated data matches `$schema` read with every map an object and every `[]` the empty list,
     * the shape the validator saw in the raw body: without it any array passed for an object, `"x": []` matched
     * `x: {$ref: Self}` beside another `oneOf` branch, the member was refused as matching twice and the next one
     * was built of the payload, a `TypeError` (5.3.8).
     *
     * @internal
     * @param array<string, mixed> $schema
     */
    public static function openApiMatchesWithMapsAsObjects(mixed $value, array $schema): bool
    {
        // A class that judges no raw body declares no flag, and reads every array as an object anyway.
        if (!property_exists(self::class, 'openApiJsonShapesKnown')) {
            return false;
        }
        $shapesKnown = self::$openApiJsonShapesKnown;
        self::$openApiJsonShapesKnown = true;
        // The member's own value is an object whatever it holds: `{}` too, which read as the empty list passed
        // every `required` of a member whose fold names no `type`.
        $read = self::openApiMapsAsObjects($value);
        try {
            return self::validateOpenApiNode(is_array($read) ? (object)$read : $read, $schema, '', 0) === [];
        } finally {
            self::$openApiJsonShapesKnown = $shapesKnown;
        }
    }

    private static function openApiMapsAsObjects(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $read = [];
        foreach ($value as $key => $item) {
            $read[$key] = self::openApiMapsAsObjects($item);
        }

        return $value === [] || array_is_list($value) ? $read : (object)$read;
    }

PHP;
            $sections[] = <<<'PHP'
    /**
     * The body's failures against the class's wire schema, each with the validator key it is reported under —
     * the one judge of a payload of this class (5.0).
     *
     * @internal called by `rules()` and `withValidator()`
     * @param mixed $body the raw body decoded with its objects as `\stdClass` — a string, a number or `null`
     *                   when it was no object nor array — or the validator's data where the raw body is not at hand
     * @return list<array{0: string, 1: string, 2: string}> the key, the sentence, and the failure's code (`type`,
     *                                                     `required`, … — `ValidationError` of the generator)
     */
    public static function openApiJudgeWire(mixed $body, bool $shapesKnown): array
    {
        self::$openApiJsonShapesKnown = $shapesKnown;
        self::$openApiScalarsFromStrings = !$shapesKnown;
        try {
            $errors = match (true) {
                is_array(self::OPENAPI_WIRE_SCHEMA) => self::validateOpenApiNode($body, self::OPENAPI_WIRE_SCHEMA, 'payload', 0),
                self::OPENAPI_WIRE_SCHEMA => [],
                default => ['payload must not be present'],
            };
        } finally {
            self::$openApiJsonShapesKnown = false;
            self::$openApiScalarsFromStrings = false;
        }

        return array_map(
            callback: static function (string $error): array {
                $violation = self::openApiViolation($error);

                return [self::openApiWireErrorKey($error), $violation['message'], $violation['code']];
            },
            array: array_values($errors),
        );
    }

    /**
     * The validator key a failure is reported under: the dotted path it names, as Laravel keys a rule's
     * failure — `field "roles"[0] …` under `roles.0`, `field "f".radius …` under `f.radius`; a key the body
     * should not have sent under its own name; the body as a whole under `payload`.
     */
    private static function openApiWireErrorKey(string $error): string
    {
        if (preg_match('/^(?:payload|field "(?:[^"\\\\]|\\\\.)*"(?:\.[^ .\[]+|\[\d+\])*) has (?:additional|unevaluated) property "(.*)" which is not allowed/s', $error, $match) === 1
            && str_starts_with($error, 'payload ')) {
            return $match[1];
        }
        if (preg_match('/^field "((?:[^"\\\\]|\\\\.)*)"((?:\.[^ .\[]+|\[\d+\])*)/s', $error, $match) !== 1) {
            return 'payload';
        }
        preg_match_all('/\.([^ .\[]+)|\[(\d+)\]/', $match[2], $segments, PREG_SET_ORDER);

        $key = implode('.', [stripslashes($match[1]), ...array_map(static fn(array $segment): string => ($segment[2] ?? '') !== '' ? $segment[2] : $segment[1], $segments)]);
        // A key the object below should not have sent is reported under its own path, as at the top.
        if (preg_match('/ has (?:additional|unevaluated) property "(.*)" which is not allowed/s', $error, $extra) === 1) {
            $key .= '.' . $extra[1];
        }

        return $key;
    }

    /**
     * The judge of a validator built from `rules()` alone: an implicit rule — it runs with its key absent too —
     * that asks `openApiJudgeWire()` of the whole payload, unless `withValidator()` judges it over the raw body.
     */
    public static function openApiWireJudgeRule(string $key): \Illuminate\Contracts\Validation\ValidationRule
    {
        return new class (self::class, $key) implements \Illuminate\Contracts\Validation\ValidationRule, \Illuminate\Contracts\Validation\ValidatorAwareRule {
            public bool $implicit = true;

            private ?\Illuminate\Validation\Validator $validator = null;

            /**
             * @param class-string $owner the DTO whose body this rule judges
             * @param string $key the payload key it is written under in the owner's `rules()`
             */
            public function __construct(private readonly string $owner, private readonly string $key)
            {
            }

            // `$self`, not the arrow on `$this`: the Laravel modes write this trait in static form, which turns
            // every such arrow into `self::` (`laravelStaticizeEmittedInterpreter()`).
            public function setValidator(\Illuminate\Contracts\Validation\Validator $validator): static
            {
                $self = $this;
                $self->validator = $validator instanceof \Illuminate\Validation\Validator ? $validator : null;

                return $self;
            }

            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                $self = $this;
                $validator = $self->validator;
                $owner = $self->owner;
                // laravel-data merges a nested class's rules into its parent's under the parent's path
                // (`logs.*.author`): the parent's own judge covers that value, so the copy steps aside.
                if ($attribute !== $self->key || $validator === null || ($validator->customValues[$owner::openApiJudgedByHookKey()] ?? false) === true) {
                    return;
                }
                /** @var array<string, mixed> $payload */
                $payload = (static function (\Illuminate\Validation\Validator $bound): array {
                    return (function (): array {
                        $validator = $this;

                        return $validator->replacePlaceholders($validator->getData());
                    })->call($bound);
                })($validator);
                foreach ($owner::openApiJudgeWire($payload, false) as [$key, $message]) {
                    $validator->errors()->add($key, $message);
                }
            }
        };
    }

    /** @internal the custom value `withValidator()` marks a validator with */
    public static function openApiJudgedByHookKey(): string
    {
        return "\0openapi-wire-judged-by-hook";
    }

    /** @internal the key the judge is written under in the `rules()` of a class with no property to carry it */
    public static function openApiWireJudgeKey(): string
    {
        return "\0openapi-wire-judge";
    }
PHP;
        }

        return $sections;
    }

    /**
     * What a walk over wire schemas asks of one: which kinds it admits, the class a reference names,
     * a string read as the scalar it stands for.
     *
     * @return list<string>
     */
    public function wireSchemaReadingMethods(InterpreterWalkOptions $options): array
    {
        $sections = [];
        if ($options->readsWireSchemas) {
            $sections[] = <<<'PHP'
    /**
     * Whether a node lets a value of `$kind` (`object`, `array`) through as far as its `type` and the `type`s of its
     * `allOf` members and `oneOf` / `anyOf` branches tell — every member, and one branch at least. A keyword it
     * cannot weigh this way lets it through.
     *
     * @param array<string, mixed> $schema
     */
    private static function openApiAdmitsKind(array $schema, string $kind, int $depth = 0): bool
    {
        if ($depth > 16) {
            return true;
        }
        $type = (array)($schema['type'] ?? []);
        if ($type !== [] && !in_array($kind, $type, true)) {
            return false;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            if ($member === false || (is_array($member) && !self::openApiAdmitsKind(self::openApiWithWireSchemaOf($member), $kind, $depth + 1))) {
                return false;
            }
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches) || $branches === []) {
                continue;
            }
            $admitted = false;
            foreach ($branches as $branch) {
                if ($branch === true || (is_array($branch) && self::openApiAdmitsKind(self::openApiWithWireSchemaOf($branch), $kind, $depth + 1))) {
                    $admitted = true;
                    break;
                }
            }
            if (!$admitted) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a node asks for an object alone — its `type`, or, where it states none, an `allOf` member's
     * or every branch of a `oneOf` / `anyOf`, a generated class named by `x-php-schema-of` included. There
     * `[]` is the empty object a PHP client sends (`json_encode([])`), and the node's own `minProperties` /
     * `required` judge it as one: beside `allOf: [$ref One]` the member took `[]` as the empty object while
     * `minProperties: 2` beside it read the list and let it through (5.3.4).
     *
     * @param array<string, mixed> $schema
     */
    private static function openApiPinsObjectAlone(array $schema, int $depth = 0): bool
    {
        $type = (array)($schema['type'] ?? []);
        if ($type !== []) {
            return in_array('object', $type, true) && !in_array('array', $type, true);
        }
        if ($depth > 16) {
            return false;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            if (is_array($member) && self::openApiPinsObjectAlone(self::openApiWithWireSchemaOf($member), $depth + 1)) {
                return true;
            }
        }
        // An `if` that asks for an object alone beside an `else` that does too: a value either matched the `if`, an
        // object, or must pass the `else`, an object as well. `if` read `[]` as the object and `then` judged it
        // as the list, so `then: {required: [b]}` passed (5.3.4).
        if (
            is_array($schema['if'] ?? null)
            && is_array($schema['else'] ?? null)
            && self::openApiPinsObjectAlone(self::openApiWithWireSchemaOf($schema['if']), $depth + 1)
            && self::openApiPinsObjectAlone(self::openApiWithWireSchemaOf($schema['else']), $depth + 1)
        ) {
            return true;
        }
        // A union every branch of which asks for an object alone asks for one too.
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches) || $branches === []) {
                continue;
            }
            $allObjects = true;
            foreach ($branches as $branch) {
                if (!is_array($branch) || !self::openApiPinsObjectAlone(self::openApiWithWireSchemaOf($branch), $depth + 1)) {
                    $allObjects = false;
                    break;
                }
            }
            if ($allObjects) {
                return true;
            }
        }

        return false;
    }

    /**
     * A node naming a generated class's wire schema (`x-php-schema-of`) as that schema joined, as one more
     * `allOf` member, to what stands beside it — for the validation walk and for the walk that collects
     * what an applicator evaluated alike, so an `unevaluated*` beside the reference sees its keys. A node
     * naming a definition (`x-php-def`, a cycle of schemas no class carries, written once under the `$defs`
     * of the wire schema of `x-php-def-of`) joins that definition the same way: each level of the data is
     * judged by it, and the walk ends where the data does.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function openApiWithWireSchemaOf(array $schema): array
    {
        $definition = $schema['x-php-def'] ?? null;
        $definitionOwner = $schema['x-php-def-of'] ?? null;
        if (is_string($definition) && is_string($definitionOwner)) {
            /** @var array<string, mixed>|bool $ownerWire */
            $ownerWire = constant(self::openApiClassName($definitionOwner) . '::OPENAPI_WIRE_SCHEMA');
            $definitions = is_array($ownerWire) && is_array($ownerWire['$defs'] ?? null) ? $ownerWire['$defs'] : [];
            if (!array_key_exists($definition, $definitions)) {
                // Named and not there: an owner generated by another run, or a generator defect. Never a silent pass.
                throw new \LogicException(sprintf('A wire schema names the definition %s of %s, which carries none: regenerate both.', $definition, $definitionOwner));
            }
            $defined = $definitions[$definition];
            $schema = array_diff_key($schema, ['x-php-def' => true, 'x-php-def-of' => true]);
            $schema['allOf'] = [...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []), is_array($defined) ? $defined : ($defined ? [] : ['not' => []])];
        }
        $wireClass = $schema['x-php-schema-of'] ?? null;
        if (!is_string($wireClass)) {
            return $schema;
        }
        /** @var array<string, mixed>|bool $wire */
        $wire = constant(self::openApiClassName($wireClass) . '::OPENAPI_WIRE_SCHEMA');
        $beside = array_diff_key($schema, ['x-php-schema-of' => true]);

        return [...$beside, 'allOf' => [...(is_array($beside['allOf'] ?? null) ? $beside['allOf'] : []), is_array($wire) ? $wire : ($wire ? [] : ['not' => []])]];
    }
PHP;
            $sections[] = <<<'PHP'
    /**
     * A scalar sent as a string — a form field, a query value — as the number or boolean the schema's type
     * reads it as: `"5"` an integer, `"1.5"` a number, `"0"`/`"1"` (and `0`/`1`) a boolean. Anything else
     * stays as it was, so it fails the type it does not spell.
     */
    private function openApiScalarFromString(mixed $value, mixed $type): mixed
    {
        $types = is_array($type) ? $type : [$type];
        if (is_string($value) && in_array('integer', $types, true) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int)$value;
        }
        if (is_string($value) && in_array('number', $types, true) && is_numeric($value)) {
            return $value + 0;
        }
        if (in_array('boolean', $types, true) && !in_array('integer', $types, true) && !in_array('number', $types, true) && in_array($value, [0, 1, '0', '1'], true)) {
            return (bool)(int)$value;
        }

        return $value;
    }
PHP;
        }

        return $sections;
    }

    /**
     * The methods that tell whether a value is of a `type`, and which branch of a union a list belongs to.
     *
     * @return list<string>
     */
    public function typeMatcherMethods(InterpreterWalkOptions $options): array
    {
        $sections = [];
        $typeTests = [
            // A JSON `42.0` is an integer per JSON Schema 2020-12 §6.1.1 — a number with a zero
            // fractional part — and PHP decodes it to a float. One past PHP's int range decodes to a
            // float too, and no int holds it: `[1e20]` was taken for a list of integers. `PHP_INT_MAX`
            // compares as the float 2^63, the first magnitude out of range.
            'integer' => 'is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < PHP_INT_MAX)',
            // A number past the float range decodes to INF, which no JSON encoder writes back.
            'number' => 'is_int($value) || (is_float($value) && is_finite($value))',
            'string' => 'is_string($value)',
            'boolean' => 'is_bool($value)',
            'array' => 'is_array($value) && array_is_list($value)',
            // A map is a PHP array by the time a constraint runs, and a dense-integer-key map is
            // indistinguishable from a list, so any array satisfies `object` here. Only the runtime
            // deserializer sees the raw JSON and can refuse an array for a `type: object` property —
            // and Laravel, once it has put every JSON object of the raw body back as a `\stdClass`.
            // There a non-empty array is the JSON array it was. `[]` still counts: it is how PHP encodes
            // an empty array, `json_encode([])`, so it is what every PHP client sends for `{}`.
            // The flag is the DTO's own (a trait declares no static state), and only a DTO that reads
            // the raw body declares it: without it no JSON object shape is known.
            'object' => $options->readsRawJsonShapes
                ? "is_object(\$value) || (is_array(\$value) && ((\$value === [] && !self::openApiListsAreArrays() && !(defined(self::class . '::OPENAPI_EMPTY_ARRAY_IS_A_LIST') && self::OPENAPI_EMPTY_ARRAY_IS_A_LIST)) || !(property_exists(self::class, 'openApiJsonShapesKnown') && self::\$openApiJsonShapesKnown)))"
                : ($options->readsListsBothWays
                    ? 'is_object($value) || (is_array($value) && ($value === [] || !array_is_list($value) || !self::openApiListsAreArrays()))'
                    : 'is_array($value) || is_object($value)'),
            'null' => '$value === null',
        ];
        $typeArms = '';
        foreach ($typeTests as $typeName => $test) {
            $typeArms .= sprintf("            '%s' => %s,\n", $typeName, $test);
        }
        $enumUnwrapInMatcher = $options->canHoldEnum
            ? <<<'PHP'
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

PHP
            : '';
        $listTypeRecursion = match (true) {
            $this->config->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES) => <<<'PHP'
        if (is_array($type)) {
            return $type === [] || array_any($type, fn(mixed $candidate): bool => is_string($candidate) && $candidate !== '' && $this->matchesOpenApiCallbackType($value, $candidate));
        }

PHP,
            default => <<<'PHP'
        if (is_array($type)) {
            if ($type === []) {
                return true;
            }
            foreach ($type as $candidate) {
                if (is_string($candidate) && $candidate !== '' && $this->matchesOpenApiCallbackType($value, $candidate)) {
                    return true;
                }
            }

            return false;
        }

PHP,
        };
        $sections[] = <<<PHP

    private function matchesOpenApiCallbackType(mixed \$value, mixed \$type): bool
    {
{$listTypeRecursion}        if (!is_string(\$type) || \$type === '') {
            return true;
        }

{$enumUnwrapInMatcher}        return match (\$type) {
{$typeArms}            default => true,
        };
    }
PHP;

        // Any PHP array satisfies `object` (a dense-key map is a list), so a union of a map and a list
        // let `[7]` through as a map of numbers, and counted `["ab"]` twice under `oneOf`. Beside a
        // branch that admits a list, a list is that list: an object-only branch is skipped for it.
        $siblingAdmitsList = $this->config->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES)
            ? <<<'PHP'
        return array_any($branches, fn(mixed $sibling): bool => in_array('array', self::openApiAssertedTypes($sibling), true));
PHP
            : <<<'PHP'
        foreach ($branches as $sibling) {
            if (in_array('array', self::openApiAssertedTypes($sibling), true)) {
                return true;
            }
        }

        return false;
PHP;
        $sections[] = <<<'PHP'

    /**
     * @param array<array-key, mixed> $branches
     * @param array<array-key, mixed> $branch
     */
    private function openApiListBelongsToArrayBranch(mixed $value, array $branches, array $branch): bool
    {
        $branchTypes = self::openApiAssertedTypes($branch);
        if (!is_array($value) || !array_is_list($value) || !in_array('object', $branchTypes, true) || in_array('array', $branchTypes, true)) {
            return false;
        }


PHP . $siblingAdmitsList . <<<'PHP'

    }

    /**
     * The types a schema admits through its own `type`, every `allOf` member's, and a nested `oneOf` /
     * `anyOf` whose members all say: an object branch spelled `allOf: [{type: object}]` or
     * `oneOf: [{type: object, required: [a]}, {type: object}]` is one as much as `type: object` is.
     * Empty when nothing says.
     *
     * @return array<array-key, mixed>
     */
    private static function openApiAssertedTypes(mixed $schema): array
    {
        if (!is_array($schema)) {
            return [];
        }
        $types = is_string($schema['type'] ?? null) ? [$schema['type']] : (is_array($schema['type'] ?? null) ? $schema['type'] : null);
        $asserted = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            $asserted[] = self::openApiAssertedTypes($member);
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($schema[$keyword] ?? null) || $schema[$keyword] === []) {
                continue;
            }
            // A union admits what any member does — and says nothing once one member says nothing.
            $unionTypes = [];
            foreach ($schema[$keyword] as $member) {
                $memberTypes = self::openApiAssertedTypes($member);
                if ($memberTypes === []) {
                    $unionTypes = [];

                    break;
                }
                $unionTypes = [...$unionTypes, ...$memberTypes];
            }
            $asserted[] = array_values(array_unique($unionTypes));
        }
        foreach ($asserted as $memberTypes) {
            if ($memberTypes !== []) {
                $types = $types === null ? $memberTypes : array_values(array_intersect($types, $memberTypes));
            }
        }

        return $types ?? [];
    }
PHP;

        return $sections;
    }

    /**
     * The methods a value is read through: a union branch a class checks, the enum and the date as
     * their wire values, the payload view of an object.
     *
     * @return list<string>
     */
    public function valueViewMethods(InterpreterWalkOptions $options): array
    {
        $sections = [];
        // A union branch a generated class checks: the interpreter can only ask whether the value
        // is of the branch's type. A non-empty list is an array and nothing else.
        $sections[] = <<<'PHP'

    /**
     * @param array<array-key, mixed> $branch
     */
    private function openApiValueFitsCheckedByClassBranch(mixed $value, array $branch, string $path, int $depth): bool
    {
        if (!array_key_exists('type', $branch)) {
            return true;
        }
        $types = is_array($branch['type']) ? $branch['type'] : [$branch['type']];
        if (is_array($value) && $value !== [] && array_is_list($value) && !in_array('array', $types, true)) {
            return false;
        }

        return $this->validateOpenApiNode($value, ['type' => $branch['type']], $path, $depth + 1) === [];
    }
PHP;

        if ($options->canHoldEnum || $options->canHoldTemporal) {
            $enumUnwrap = $options->canHoldEnum
                ? <<<'PHP'
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

PHP
                : '';
            $temporalUnwrap = $options->canHoldTemporal
                ? <<<'PHP'
        if (!$value instanceof \DateTimeInterface) {
            return $value;
        }

        $format = $schema['format'] ?? null;
        if (!is_string($format)) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        return match ($format) {
            'date' => $value->format('Y-m-d'),
            default => $value->format(\DateTimeInterface::ATOM),
        };
PHP
                : '        return $value;';
            $schemaParameter = $options->canHoldTemporal ? 'array $schema' : 'array $_schema';
            $sections[] = <<<PHP

    private function normalizeOpenApiCallbackValue(mixed \$value, {$schemaParameter}): mixed
    {
{$enumUnwrap}{$temporalUnwrap}
    }
PHP;
        }

        // The DTO branch belongs to the mode whose payload IS a DTO. Where the interpreter reads a
        // raw decoded payload, no value has a `toOpenApiValidationPayload()` to call — the method
        // is not even emitted there.
        $dtoPayloadView = $options->payloadIsHydratedObject
            ? <<<'PHP'

        // Generated DTOs expose their OpenAPI-named payload themselves.
        if (method_exists($value, 'toOpenApiValidationPayload')) {
            return $value->toOpenApiValidationPayload();
        }
PHP
            : '';
        $sections[] = <<<PHP

    private function normalizeOpenApiStructuralValue(mixed \$value): mixed
    {
        if (is_array(\$value) || !is_object(\$value)) {
            return \$value;
        }
        // An enum case or a date the DTO built from a string is that string on the wire, no object: read
        // as one, an enum's `name` and `value` were unevaluated properties of `"one"` (5.3.4).
        if (\$value instanceof \\UnitEnum || \$value instanceof \\DateTimeInterface) {
            return \$value instanceof \\BackedEnum ? \$value->value : \$value;
        }
{$dtoPayloadView}
        // Any other object: only its public state is visible, under PHP property names.
        return get_object_vars(\$value);
    }
PHP;

        if ($options->readsTwice) {
            $sections[] = <<<'PHP'

    /**
     * Whether a non-empty PHP list is read as the JSON array it most likely was rather than also as a map keyed
     * 0, 1, … — the second reading `validateOpenApiNode()` tries before it refuses. Per class, reset after use.
     */
    private static function openApiListsAreArrays(?bool $set = null): bool
    {
        // The flag is the DTO's own (a trait declares no static state); a class without it reads once.
        if (!property_exists(self::class, 'openApiListsAreArrays')) {
            return false;
        }
        if ($set !== null) {
            self::$openApiListsAreArrays = $set;
        }

        return self::$openApiListsAreArrays;
    }
PHP;
        }
        $sections[] = $this->renderOpenApiListStandsForObjectMethod($options->readsListsBothWays);

        return $sections;
    }

    /**
     * The trait's side of the `DtoSchemaKeywords::listStandsForObject()` hook. symfony and yii3 judge a
     * DTO's values as PHP built them, where `{"0": "a"}` is the list `["a"]` — the same reason they take
     * a list for a `type: object` (README.support-matrix). The Laravel modes judge the body as decoded.
     */
    private function renderOpenApiListStandsForObjectMethod(bool $readsListsBothWays): string
    {
        $answer = match (true) {
            $readsListsBothWays => 'is_array($value) && array_is_list($value) && !self::openApiListsAreArrays()',
            in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true) => 'is_array($value) && array_is_list($value)',
            default => 'false',
        };

        return <<<PHP

    private function openApiListStandsForObject(mixed \$value): bool
    {
        return {$answer};
    }
PHP;
    }

    /**
     * The methods around a nested DTO, and the ones that read a path or a schema key.
     *
     * @return list<string>
     */
    public function nestedDtoAndPathMethods(InterpreterWalkOptions $options): array
    {
        $sections = [];
        if ($options->needsGeneratedDtoSkip) {
            $sections[] = <<<'PHP'

    private function isGeneratedOpenApiDtoObject(mixed $value): bool
    {
        // Such a DTO validates its own schema through its own #[Assert\Callback], reached by the
        // #[Assert\Valid] cascade — the enclosing DTO must not report the same errors again.
        return is_object($value)
            && method_exists($value, 'validateOpenApiConstraints')
            && method_exists($value, 'toOpenApiValidationPayload');
    }
PHP;
        }

        if ($options->needsNestedDtoApplicators) {
            $sections[] = <<<'PHP'

    /**
     * The union a nested DTO is one branch of: the DTO checks its own keywords — a `not` or `allOf`
     * beside them included — the enclosing schema judges which of its branches the value matches.
     *
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    private function validateOpenApiApplicatorsAroundDto(mixed $value, array $schema, string $path, int $depth): array
    {
        $applicators = [];
        foreach (['oneOf', 'anyOf', 'x-discriminator-property', 'x-discriminator-php-property', 'x-discriminator-map', 'x-discriminator-branches'] as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                $applicators[$keyword] = $schema[$keyword];
            }
        }

        return $applicators === [] ? [] : $this->validateOpenApiNode($value, $applicators, $path, $depth);
    }
PHP;
        }

        // Gated exactly the way the ENTRY that calls it is gated, and for a reason worth saying: an
        // earlier version asked for properties as well, and a schema carrying only object-level
        // keywords (`minProperties`, `dependentRequired`, a nested `required`) then emitted the call
        // without the method — `Call to undefined method`, on the eight cases that have exactly that
        // shape.
        //
        // Only the two modes whose interpreter is entered once per OBJECT need to read a property name
        // back out of a message: laravel enters it once per PROPERTY and passes the name to
        // `errors()->add()` at the call site, so there is nothing to recover there.
        if ($options->payloadIsHydratedObject) {
            $sections[] = <<<'PHP'

    /**
     * The property a message is about, as a value path, or null when it is about the payload itself.
     *
     * The interpreter bakes the subject INTO the sentence — `field "tags" must …`, and one level down
     * `field "tags".id must …` — because the wording has to match the runtime validator's word for
     * word. Reading it back here is what lets the violation carry the FIELD as well as the sentence:
     * an error response groups by property, and every keyword this interpreter owns was landing at
     * the root instead, where a per-field renderer never shows it.
     */
    private static function openApiViolationPath(string $error): ?string
    {
        // The field, as quoted: a quote or a backslash in its name escaped (`field "q\"x"`).
        if (preg_match('/^field "((?:[^"\\\\]|\\\\.)*)"/s', $error, $field) !== 1 || $field[1] === '') {
            return null;
        }
        $property = (string)preg_replace('/\\\\(.)/s', '$1', $field[1]);

        // Anything after the closing quote up to the first space is the rest of the path, so
        // `field "tags".id must …` answers `tags.id` rather than just `tags`, and an item,
        // `field "ids"[0] must …`, answers `ids[0]` — the index Symfony's own constraints put there.
        $rest = substr($error, strlen($field[0]));
        $deeper = '';
        if (str_starts_with($rest, '.') || str_starts_with($rest, '[')) {
            $space = strpos($rest, ' ');
            $deeper = $space === false ? $rest : substr($rest, 0, $space);
        }

        return $property . $deeper;
    }
PHP;
        }

        $sections[] = <<<'PHP'

    private function openApiChildPath(string $path, string $propertyName): string
    {
        // The first level names the field the way the runtime validator's caller does, so both
        // modes report the same subject: `field "tags" must ...`. Below it a name holding a dot, a
        // bracket or a space is quoted, `field "pc"."a.b"`, as the runtime validator writes it.
        return $path === 'payload'
            ? 'field "' . str_replace(['\\', '"'], ['\\\\', '\\"'], $propertyName) . '"'
            : $this->openApiMemberSubject($path, $propertyName);
    }
PHP;

        return $sections;
    }

    /**
     * What the applicators evaluated: the reading `unevaluatedItems` and `unevaluatedProperties` ask for.
     *
     * @return list<string>
     */
    public function annotationApplicatorMethods(InterpreterWalkOptions $options): array
    {
        $sections = [];
        // The annotation half of the applicators — the same walk `DtoValidator` makes in
        // `collectEvaluatedItems()` / `collectEvaluatedProperties()`: every `allOf` branch, the
        // passing `anyOf` / `oneOf` branches, the arm of `if` that applied, the triggered
        // `dependentSchemas`. A branch carrying its own `unevaluated*` has evaluated everything.
        $patternArm = <<<'PHP'
        if (is_array($branch['patternProperties'] ?? null)) {
            foreach (array_keys($branch['patternProperties']) as $pattern) {
                // A pattern that reads as an integer ("1") is an int key: read as the string it is.
                $regex = $this->delimitOpenApiPattern((string)$pattern);
                // Matches no key when PCRE cannot compile it — asked once, without a warning, as the
                // validation walk asks it.
                set_error_handler(static fn(): bool => true);
                try {
                    $compiles = preg_match($regex, '') !== false;
                } finally {
                    restore_error_handler();
                }
                if (!$compiles) {
                    continue;
                }
                foreach (array_keys($object) as $key) {
                    $matched = preg_match($regex, (string)$key);
                    // Undecided marks nothing — an unevaluated key is the closed answer — and stops:
                    // the validation walk refuses this object on the same key.
                    if ($matched === false && preg_last_error() !== PREG_INTERNAL_ERROR && preg_last_error() !== PREG_BAD_UTF8_ERROR) {
                        break 2;
                    }
                    if ($matched === 1) {
                        $evaluated[(string)$key] = true;
                    }
                }
            }
        }

PHP;
        // Symfony: a class branch carrying its schema written out (`x-php-raw-object`) is that schema for
        // the decoded object the serializer left — as the `oneOf` / `anyOf` checks judge it. Read as the
        // wrapper, the branch evaluated no key, and a closed object refused the keys its matching
        // branch declares: `{oneOf: [{$ref: One}, …], unevaluatedProperties: false}` refused `{"b": 1}`.
        // With what is written beside the class, as the checks read it: the class's schema alone left out an
        // `anyOf` merged into the branch, and `{"y": -1}` was refused as unevaluated (5.3.10).
        $rawObjectArm = <<<'PHP'
                if (
                    is_array($branch) && is_array($branch['x-php-raw-object'] ?? null)
                    && ((is_array($value) && ($value === [] || !array_is_list($value))) || $value instanceof \stdClass)
                ) {
                    $branch = self::openApiRawObjectSchema($branch);
                }

PHP;
        $sections[] = sprintf(<<<'PHP'

    /**
     * @param array<string, mixed> $schema
     * @return array<int, array<string, mixed>>
     */
    private function openApiAppliedBranches(mixed $value, mixed $object, array $schema, string $path, int $depth): array
    {
        $branches = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            if (is_array($branch)) {
                $branches[] = $branch;
            }
        }
        foreach (['anyOf', 'oneOf'] as $unionKey) {
            foreach (is_array($schema[$unionKey] ?? null) ? $schema[$unionKey] : [] as $branch) {
%s                if (is_array($branch) && $this->validateOpenApiNode($value, $branch, $path, $depth + 1) === []) {
                    $branches[] = $branch;
                }
            }
        }
        if (is_array($schema['if'] ?? null) || is_bool($schema['if'] ?? null)) {
            if (is_bool($schema['if']) ? $schema['if'] : $this->validateOpenApiNode($value, $schema['if'], $path, $depth + 1) === []) {
                if (is_array($schema['if'])) {
                    $branches[] = $schema['if'];
                }
                if (is_array($schema['then'] ?? null)) {
                    $branches[] = $schema['then'];
                }
            } elseif (is_array($schema['else'] ?? null)) {
                $branches[] = $schema['else'];
            }
        }
        if (is_array($object) && is_array($schema['dependentSchemas'] ?? null)) {
            foreach ($schema['dependentSchemas'] as $trigger => $branch) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $trigger = (string)$trigger;
                if (array_key_exists($trigger, $object) && is_array($branch)) {
                    $branches[] = $branch;
                }
            }
        }
%s
        return %s;
    }
PHP, $rawObjectArm, $options->readsFoldsOfOtherClasses
            // A branch that is a recursive marker evaluated what its fold evaluates (5.3.5), wherever it is held.
            ? <<<'PHP'
        foreach ($branches as $index => $branch) {
            if (is_array($branch) && is_string($branch['x-openapi-recurse'] ?? null)) {
                $branches[$index] = $this->openApiFoldEntered($branch, '');
            }
        }

PHP
            : ($options->resolvesRecursiveRefs
            ? <<<'PHP'
        foreach ($branches as $index => $branch) {
            $recursiveRef = $branch['x-openapi-recurse'] ?? null;
            if (is_string($recursiveRef) && defined(self::class . '::OPENAPI_RECURSIVE_SCHEMAS') && array_key_exists($recursiveRef, self::OPENAPI_RECURSIVE_SCHEMAS)) {
                /** @var array<string, mixed> $resolved */
                $resolved = self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef];
                $branches[$index] = [...$resolved, ...array_diff_key($branch, ['x-openapi-recurse' => true])];
            }
        }

PHP
            : ''), $options->readsWireSchemas
            // A branch naming a class's wire schema evaluated what that schema evaluates.
            ? 'array_map(self::openApiWithWireSchemaOf(...), $branches)'
            : '$branches');
        $sections[] = <<<'PHP'

    /**
     * @param array<int, mixed> $value
     * @param array<string, mixed> $schema
     * @return array<int, true>
     */
    private function collectOpenApiApplicatorItems(array $value, array $schema, string $path, int $depth): array
    {
        if ($depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            return [];
        }
        $evaluated = [];
        foreach ($this->openApiAppliedBranches($value, null, $schema, $path, $depth) as $branch) {
            $prefixCount = is_array($branch['prefixItems'] ?? null) ? count($branch['prefixItems']) : 0;
            $coversAll = array_key_exists('unevaluatedItems', $branch) && $branch['unevaluatedItems'] !== false;
            foreach ($value as $index => $itemValue) {
                if (
                    $coversAll
                    || $index < $prefixCount
                    || (is_array($branch['items'] ?? null) && $index >= $prefixCount)
                    || (is_array($branch['contains'] ?? null) && $this->validateOpenApiNode($itemValue, $branch['contains'], $path . '[' . $index . ']', $depth + 2) === [])
                ) {
                    $evaluated[$index] = true;
                }
            }
            $evaluated += $this->collectOpenApiApplicatorItems($value, $branch, $path, $depth + 1);
        }

        return $evaluated;
    }
PHP;
        $sections[] = sprintf(<<<'PHP'

    /**
     * @param array<string, mixed> $schema
     * @return array<string, true>
     */
    private function collectOpenApiApplicatorProperties(mixed $value, mixed $object, array $schema, string $path, int $depth): array
    {
        if (!is_array($object) || $depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            return [];
        }
        $evaluated = [];
        foreach ($this->openApiAppliedBranches($value, $object, $schema, $path, $depth) as $branch) {
            $coversAll = (array_key_exists('unevaluatedProperties', $branch) && $branch['unevaluatedProperties'] !== false)
                || (array_key_exists('additionalProperties', $branch) && $branch['additionalProperties'] !== false);
            foreach (array_keys($object) as $key) {
                if ($coversAll || (is_array($branch['properties'] ?? null) && array_key_exists($key, $branch['properties']))) {
                    $evaluated[(string)$key] = true;
                }
            }
%s            $evaluated += $this->collectOpenApiApplicatorProperties($value, $object, $branch, $path, $depth + 1);
        }

        return $evaluated;
    }
PHP, preg_replace('/^(?=.)/m', '    ', $patternArm) ?? $patternArm);

        $sections[] = $this->kernel->methods('contentShapeErrors');
        // A member's subject, once for both readers: the child path and the content shape check.
        $sections[] = $this->kernel->methods('memberSubject');

        return $sections;
    }
}
