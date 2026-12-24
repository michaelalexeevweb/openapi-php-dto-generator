<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use RuntimeException;

/**
 * The PHP enums of a run: which schemas become one (`isEnumSchema()`) and with what backing type, their
 * registration with case names and descriptions, the case a value is spelled as, and the enum file.
 *
 * Made per run with the run's config, state, placement and emission (`DtoGenerator::beginRun()`);
 * the registered enums are kept in the run (`enumSchemas`, `enumNamespaces`, …).
 *
 * @internal
 */
final class EnumRegistry
{
    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly SchemaPlacement $placement,
        private readonly PhpEmission $emission,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function isEnumSchema(array $schema): bool
    {
        $schema = $this->enumClassSpelling($schema);

        return array_key_exists('enum', $schema)
            && is_array($schema['enum'])
            && $schema['enum'] !== []
            && array_key_exists('type', $schema)
            && in_array($schema['type'], ['string', 'integer'], true)
            && $this->canGenerateBackedEnumFromSchema($schema, true);
    }

    /**
     * Backed enums can represent only string/int values. Enums containing bool/null/objects
     * stay inline on the property and are validated via constraints instead of enum synthesis.
     *
     * @param array<string, mixed> $schema
     */
    public function canGenerateBackedEnumFromSchema(array $schema, bool $requireExplicitType = false): bool
    {
        $schema = $this->enumClassSpelling($schema);
        $enum = $schema['enum'] ?? null;
        if (!is_array($enum) || $enum === []) {
            return false;
        }

        foreach ($enum as $value) {
            if (!is_string($value) && !is_int($value)) {
                return false;
            }
        }

        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            return false;
        }
        if ($type !== null && !is_string($type)) {
            return false;
        }

        if ($requireExplicitType && !in_array($type, ['string', 'integer'], true)) {
            return false;
        }

        if ($type === 'integer') {
            foreach ($enum as $value) {
                if (!is_int($value)) {
                    return false;
                }
            }
        }

        if ($type !== null && !in_array($type, ['string', 'integer'], true)) {
            return false;
        }

        // Without a `type`, the members ARE the type — and a backed enum has room for one kind only. `[1,
        // "a"]` used to become a STRING-backed enum, which hydrates `1` as `"1"` and refuses the integer
        // the document lists; with no shared kind there is no PHP enum to make, and the members stay an
        // inline constraint compared as JSON values.
        return $type !== null || self::untypedEnumBackingType($enum) !== null;
    }

    /**
     * A nullable enum as the enum class reads it: its members without null, its one non-null `type`.
     *
     * The canonical spelling of a nullable enum lists null among the members — the normalizer adds it
     * beside a 3.0 `nullable: true`, and 3.1 writes `type: [string, "null"], enum: [red, green, null]`
     * (also what `oneOf: [{enum: …}, {type: null}]` becomes). A backed enum carries strings or integers
     * only, so the null member made every such schema "not an enum class": the property, item, map value
     * and component lost their class and fell back to the scalar. The null belongs to the NULLABILITY,
     * which the schema declares on its own (`declaresNull()`) and the PHP type carries as `?Enum`; the
     * class is made of the rest. The schema itself is left as written — its validation still reads the
     * null member.
     *
     * Unchanged where nothing but the member admits null (`enum: [red, null]` under `type: string`
     * refuses null by its type), or where null is the only member.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function enumClassSpelling(array $schema): array
    {
        $enum = $schema['enum'] ?? null;
        if (!is_array($enum) || !in_array(null, $enum, true) || !$this->schemaClassifier->declaresNull($schema)) {
            return $schema;
        }
        $members = array_values(array_filter($enum, static fn(mixed $member): bool => $member !== null));
        if ($members === []) {
            return $schema;
        }
        $schema['enum'] = $members;
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $nonNullTypes = array_values(array_filter($type, static fn(mixed $name): bool => $name !== 'null'));
            if (count($nonNullTypes) === 1) {
                $schema['type'] = $nonNullTypes[0];
            }
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function resolveEnumBackingType(array $schema): string
    {
        $schema = $this->enumClassSpelling($schema);
        $type = $schema['type'] ?? null;
        if ($type === null && is_array($schema['enum'] ?? null)) {
            return self::untypedEnumBackingType($schema['enum']) ?? 'string';
        }

        return $type === 'integer' ? 'int' : 'string';
    }

    /**
     * The backing type an enum with no `type` gets from its members: `int` when every member is an
     * integer, `string` when every member is a string, otherwise none.
     *
     * An untyped all-integer enum was backed by STRING — `enum: [1, 2, 3]` became `case VALUE_1 = '1'`
     * — so runtime refused `1` ("expects enum ProbeF, got 1") and laravel died in `ProbeF::from()` with a
     * TypeError, string expected, int given. A component reads the same members the same way already
     * (normalizeEnumSpelling()); a property now agrees with it.
     *
     * @param array<mixed> $members
     */
    private static function untypedEnumBackingType(array $members): ?string
    {
        if ($members === []) {
            return null;
        }
        if (array_filter($members, is_int(...)) === $members) {
            return 'int';
        }
        if (array_filter($members, is_string(...)) === $members) {
            return 'string';
        }

        return null;
    }

    /**
     * A named `type: string`/`type: integer` schema whose `enum` holds a member of another type
     * cannot become a backed enum, and the fall-through is worse than a refusal: the schema is
     * synthesized into a DTO class with no properties, so generation "succeeds" and then EVERY
     * request carrying the field dies with `Cannot deserialize nested DTO X from non-array value`.
     * The message here names the schema and the offending value instead.
     *
     * A `null` member of a `nullable` enum is not such a member — that is the ordinary way to spell
     * an optional enum, and the property is rendered nullable.
     *
     * @param array<string, mixed> $schemaDefinition
     */
    public function assertEnumMembersMatchDeclaredType(string $className, array $schemaDefinition): void
    {
        $enum = $schemaDefinition['enum'] ?? null;
        $type = $schemaDefinition['type'] ?? null;
        if (!is_array($enum) || $enum === [] || !in_array($type, ['string', 'integer'], true)) {
            return;
        }

        $nullable = $this->schemaClassifier->honoursNullable($schemaDefinition);

        foreach ($enum as $value) {
            if ($value === null && $nullable) {
                continue;
            }
            if ($type === 'integer' ? is_int($value) : is_string($value) || is_int($value)) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'Enum schema %s declares type %s but contains the %s value %s. '
                . 'A backed enum cannot represent it: fix the spec, or drop the `type` so the '
                . 'values are validated as a plain enum constraint.',
                $className,
                $type,
                get_debug_type($value),
                json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ));
        }
    }

    /**
     * Registers an enum the generator names itself (a property's, an item's) under the first free name:
     * `$enumName`, else `$enumName` 2, 3, … — a name a class or a different enum already holds is taken
     * by that one, and the same enum under it is this one.
     *
     * @param array<int, string|int> $values
     * @param array<int, string>|null $varnames
     * @param array<int, ?string>|null $descriptions
     * @return string the name it is registered under
     */
    public function registerSynthesizedEnum(
        string $enumName,
        string $type,
        array $values,
        ?string $sourceFile,
        ?array $varnames = null,
        ?array $descriptions = null,
    ): string {
        $distinct = [];
        foreach ($values as $value) {
            $distinct[(is_int($value) ? 'i:' : 's:') . $value] = $value;
        }
        $distinct = array_values($distinct);
        $candidate = $enumName;
        $suffix = 1;
        while (
            array_key_exists($candidate, $this->run->dtoSchemas())
            || array_key_exists($candidate, $this->run->enumSchemas()) && ($this->run->enumSchemas()[$candidate]['type'] !== $type || $this->run->enumSchemas()[$candidate]['values'] !== $distinct)
        ) {
            $suffix++;
            $candidate = $enumName . $suffix;
        }
        $this->registerEnum(enumName: $candidate, type: $type, values: $values, sourceFile: $sourceFile, varnames: $varnames, descriptions: $descriptions);

        return $candidate;
    }

    /**
     * @param array<int, string|int> $values
     * @param array<int, string>|null $varnames mapped positionally onto $values (x-enum-varnames)
     * @param array<int, ?string>|null $descriptions mapped positionally onto $values (x-enum-descriptions)
     */
    public function registerEnum(
        string $enumName,
        string $type,
        array $values,
        ?string $sourceFile,
        ?array $varnames = null,
        ?array $descriptions = null,
    ): void {
        $this->run->assertRegistryTakes($enumName);
        $namespace = $this->placement->resolveNamespaceForSourceFile($sourceFile);
        $outputDirectory = $this->placement->resolveOutputDirectoryForSourceFile($sourceFile);

        // A REPEATED member is a document repeating itself, and PHP will not have it: two cases
        // carrying one backed value make `from()` and `tryFrom()` throw `Duplicate value in enum` —
        // the two methods every generated hydration goes through. The class declares fine and
        // `cases()` answers, so nothing fails until a payload arrives, and then it fails as an `Error`
        // rather than as a validation message.
        //
        // JSON Schema says the members SHOULD be unique, not MUST, so the document is not wrong enough
        // to refuse. The repeat is dropped instead, and the FIRST occurrence keeps its name, its
        // `x-enum-varnames` entry and its description — all three are indexed together.
        $seen = [];
        $uniqueValues = [];
        $uniqueVarnames = $varnames === null ? null : [];
        $uniqueDescriptions = $descriptions === null ? null : [];

        foreach (array_values($values) as $index => $value) {
            // `1` and `"1"` are different members of a mixed-type document, so the kind is part of
            // the key rather than left to PHP's array-key juggling.
            $key = is_int($value) ? 'i:' . $value : 's:' . $value;
            if (array_key_exists($key, $seen)) {
                continue;
            }

            $seen[$key] = true;
            $uniqueValues[] = $value;
            if ($uniqueVarnames !== null) {
                $uniqueVarnames[] = $varnames[$index] ?? '';
            }
            if ($uniqueDescriptions !== null) {
                $uniqueDescriptions[] = $descriptions[$index] ?? null;
            }
        }

        $values = $uniqueValues;
        $varnames = $uniqueVarnames;
        $descriptions = $uniqueDescriptions;

        if (array_key_exists($enumName, $this->run->enumSchemas())) {
            $existing = $this->run->enumSchemas()[$enumName];
            if ($existing['type'] !== $type || $existing['values'] !== $values) {
                throw new RuntimeException(sprintf('Enum schema name collision for %s.', $enumName));
            }

            if (($this->run->enumNamespaces()[$enumName] ?? $namespace) !== $namespace) {
                throw new RuntimeException(sprintf('Enum schema namespace collision for %s.', $enumName));
            }
            return;
        }

        if (array_key_exists($enumName, $this->run->dtoSchemas())) {
            throw new RuntimeException(sprintf('Enum/DTO name collision for %s.', $enumName));
        }

        $caseNames = self::buildEnumCaseNames($values, $varnames);
        $normalizedDescriptions = [];
        foreach (array_keys($values) as $i) {
            $description = $descriptions[$i] ?? null;
            $normalizedDescriptions[$i] = is_string($description) && $description !== ''
                ? self::normalizeEnumCaseDescription($description)
                : null;
        }

        $this->run->registerEnum(
            enumName: $enumName,
            enum: [
                'type' => $type,
                'values' => $values,
                'caseNames' => $caseNames,
                'descriptions' => $normalizedDescriptions,
            ],
            sourceFile: $sourceFile,
            namespace: $namespace,
            outputDirectory: $outputDirectory,
        );
    }

    /**
     * Builds the final enum case names (deduplicated) for a value list. When $varnames is provided
     * (from x-enum-varnames) each name is sanitised into a valid identifier; otherwise names are
     * derived from the values. This is the single source of truth shared by enum rendering and
     * enum default-value resolution.
     *
     * @param array<int, string|int> $values
     * @param array<int, string>|null $varnames
     * @return array<int, string>
     */
    private static function buildEnumCaseNames(array $values, ?array $varnames): array
    {
        $usedCaseNames = [];
        $caseNames = [];

        foreach (array_values($values) as $index => $value) {
            $caseNames[] = $varnames !== null
                ? self::sanitizeEnumCaseName($varnames[$index], $usedCaseNames)
                : self::buildEnumCaseName($value, $usedCaseNames);
        }

        return $caseNames;
    }

    /**
     * @param array<string, true> $usedCaseNames
     */
    public static function buildEnumCaseName(string|int $value, array &$usedCaseNames): string
    {
        $base = (string)$value;
        $base = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $base) ?? $base;
        $base = preg_replace('/[^A-Za-z0-9]+/', '_', $base) ?? $base;
        $base = strtoupper(trim($base, '_'));

        if ($base === '') {
            $base = 'VALUE';
        }

        if (is_numeric($base[0])) {
            $base = 'VALUE_' . $base;
        }

        // `class` is the one name PHP refuses for a class constant, and it refuses it case-insensitively
        // — so a document whose enum member is "class" emitted `case CLASS = 'class';`, a file that does
        // not COMPILE. The digit rule above already owns the "prefix it" idiom, so this follows it.
        if (strcasecmp($base, 'CLASS') === 0) {
            $base = 'VALUE_' . $base;
        }

        $name = $base;
        $i = 2;

        while (array_key_exists($name, $usedCaseNames)) {
            $name = $base . '_' . $i;
            $i++;
        }

        $usedCaseNames[$name] = true;

        return $name;
    }

    /**
     * Turns an x-enum-varnames entry into a valid, unique PHP enum case identifier, preserving the
     * author's intended casing where possible.
     *
     * @param array<string, true> $usedCaseNames
     */
    private static function sanitizeEnumCaseName(string $varname, array &$usedCaseNames): string
    {
        $base = preg_replace('/[^A-Za-z0-9]+/', '_', $varname) ?? $varname;
        $base = trim($base, '_');

        if ($base === '') {
            $base = 'VALUE';
        }

        if (is_numeric($base[0])) {
            $base = 'VALUE_' . $base;
        }

        // `class` is the one name PHP refuses for a class constant, and it refuses it case-insensitively
        // — so a document whose enum member is "class" emitted `case CLASS = 'class';`, a file that does
        // not COMPILE. The digit rule above already owns the "prefix it" idiom, so this follows it.
        if (strcasecmp($base, 'CLASS') === 0) {
            $base = 'VALUE_' . $base;
        }

        $name = $base;
        $i = 2;

        while (array_key_exists($name, $usedCaseNames)) {
            $name = $base . '_' . $i;
            $i++;
        }

        $usedCaseNames[$name] = true;

        return $name;
    }

    /**
     * Collapses an x-enum-descriptions entry to a single docblock-safe line.
     */
    private static function normalizeEnumCaseDescription(string $description): string
    {
        $normalized = preg_replace('/\s+/', ' ', trim($description)) ?? $description;

        return str_replace('*/', '* /', $normalized);
    }

    /**
     * Reads the x-enum-varnames vendor extension. Returns positional case names only when the
     * extension is a list of non-empty strings matching the value count, otherwise null (fallback
     * to value-derived names). x-enum-varnames is not part of the OpenAPI spec; it is a de-facto
     * codegen convention.
     *
     * @param array<string, mixed> $schema
     * @param array<int, string|int> $values
     * @return array<int, string>|null
     */
    public static function extractEnumVarnames(array $schema, array $values): ?array
    {
        $varnames = $schema['x-enum-varnames'] ?? null;
        if (!is_array($varnames) || count($varnames) !== count($values)) {
            return null;
        }

        $result = [];
        foreach (array_values($varnames) as $name) {
            if (!is_string($name) || $name === '') {
                return null;
            }
            $result[] = $name;
        }

        return $result;
    }

    /**
     * Reads the x-enum-descriptions vendor extension. Returns a positional list aligned with the
     * value count (entries may be null), otherwise null.
     *
     * @param array<string, mixed> $schema
     * @param array<int, string|int> $values
     * @return array<int, ?string>|null
     */
    public static function extractEnumDescriptions(array $schema, array $values): ?array
    {
        $descriptions = $schema['x-enum-descriptions'] ?? null;
        if (!is_array($descriptions) || count($descriptions) !== count($values)) {
            return null;
        }

        $result = [];
        foreach (array_values($descriptions) as $description) {
            $result[] = is_string($description) ? $description : null;
        }

        return $result;
    }

    /**
     * Resolves the generated case name for an enum default value by matching it against the
     * registered enum's value list, so defaults reference the same case name the enum declares
     * (including any x-enum-varnames mapping). Returns null when the enum is not registered.
     */
    public function resolveEnumCaseNameForValue(string $enumName, string|int $value): ?string
    {
        $enum = $this->run->enumSchemas()[$enumName] ?? null;
        if ($enum === null) {
            return null;
        }

        $index = array_search($value, $enum['values'], true);
        if ($index === false) {
            return null;
        }

        return $enum['caseNames'][$index] ?? null;
    }

    /**
     * @param array<int, string|int> $values
     * @param array<int, string> $caseNames
     * @param array<int, ?string> $descriptions
     */
    public function renderEnum(
        string $namespace,
        string $enumName,
        string $backingType,
        array $values,
        array $caseNames,
        array $descriptions,
    ): string {
        $cases = [];

        foreach (array_values($values) as $index => $value) {
            $cases[] = [
                'name' => $caseNames[$index],
                'value' => $this->renderEnumValue($value, $backingType),
                'description' => $descriptions[$index] ?? null,
            ];
        }

        // There is ONE axis here, and it is not the framework: does the enum carry this package's
        // runtime interface and its methods, or is it a plain backed enum?
        //
        // Runtime mode needs the interface — `DtoNormalizer` reads it. The other four do not: the
        // Symfony serializer handles a backed enum natively through `BackedEnumNormalizer`, Laravel's
        // and laravel-data's generated hydration map the value themselves, and Yii3's `ObjectParser`
        // does too. So all four emit the same enum, byte for byte — which is why there are two
        // templates and not five.
        //
        // The old spelling of this was `$isSymfony` plus `enum.symfony.php.twig`, and both names were
        // false four times out of five: nothing about either is Symfony's.
        $rendersStandaloneEnum = $this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME;

        $imports = [];
        $generatedDtoInterfaceRef = 'GeneratedDtoInterface';
        $jsonExceptionRef = 'JsonException';
        if (!$rendersStandaloneEnum) {
            // Import the runtime interface only when it lives in another namespace (avoid a
            // self-import), and JsonException for the enum's toJson() (@throws + json_encode with
            // JSON_THROW_ON_ERROR). Sort so the output matches php-cs-fixer's ordered_imports.
            $fqcnNamespace = implode('\\', array_slice(explode('\\', $this->config->generatedDtoInterfaceImportFqcn), 0, -1));
            $generatedDtoInterfaceRef = $fqcnNamespace === $namespace
                ? 'GeneratedDtoInterface'
                : $this->emission->libraryClassRef($this->config->generatedDtoInterfaceImportFqcn, $namespace, $imports);
            $jsonExceptionRef = $this->emission->libraryClassRef('JsonException', $namespace, $imports);
            sort($imports);
        }

        return $this->emission->renderPhpTemplate(
            templateName: $rendersStandaloneEnum ? 'enum.standalone.php.twig' : 'enum.php.twig',
            context: [
                'namespace' => $namespace,
                'imports' => $imports,
                'enumName' => $enumName,
                'backingType' => $backingType,
                'cases' => $cases,
                'sourceEndpoint' => $this->run->endpointByClass()[$enumName] ?? null,
                'sourceSpecLink' => $this->placement->resolveSpecLink($enumName),
                'sourceRelated' => $this->run->relatedByClass()[$enumName] ?? null,
                'generatedDtoInterfaceRef' => $generatedDtoInterfaceRef,
                'jsonExceptionRef' => $jsonExceptionRef,
            ],
        );
    }

    private function renderEnumValue(string|int $value, string $backingType): string
    {
        if ($backingType === 'int') {
            if (!is_int($value)) {
                throw new RuntimeException('Integer enum contains non-integer value.');
            }

            return PhpEmission::numericLiteral($value);
        }

        $escaped = PhpEmission::escapeSingleQuoted((string)$value);
        return "'" . $escaped . "'";
    }
}
