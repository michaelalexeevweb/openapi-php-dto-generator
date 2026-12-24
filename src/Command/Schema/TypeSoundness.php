<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Schema\SchemaKinds;

/**
 * The last word on a property's PHP type: it may be WIDER than its schema, never narrower. The body is
 * judged by the class's wire schema first and built after; a value the wire schema admits that the PHP type
 * cannot hold was refused after it had been judged valid — the spelling-dependent defect the soaks kept
 * finding wherever one more keyword (a `nullable`, a boolean union member, a `patternProperties`) met a
 * reading that did not know it.
 *
 * So, once every class is analysed, each body property's type is held against what can reach it: the
 * values its class's wire schema lets through under that key ({@see propertyShape()} — the JSON types, and
 * for a list or a map those of its items or values), read soundly, the way {@see SchemaKinds} reads a
 * schema. Where the type falls short it is widened — first by null, then to `array`, then to `mixed` — and
 * the wire schema, which judged the value already, stays its check.
 *
 * A generated class is trusted for the objects it is given (its own properties are held the same way), an
 * enum class for its scalar, a date for its string; this check is about the TYPE a value lands in.
 *
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-type ValueShape array{kinds: list<string>, items: mixed, values: mixed, enum: array<string, list<mixed>>, free: bool, objects: int, strings: list<array{dates: bool, enum: list<mixed>|null}>}
 *
 * @internal
 */
final class TypeSoundness
{
    /** How many separately read kinds of string a shape keeps before it reads them as any string. */
    private const int MAX_STRING_PARTS = 16;

    /** How many classes deep a property's shape follows the wire schemas it names. */
    private const int MAX_DEPTH = 8;

    /** Property keys a widened type no longer carries: they describe the narrower one. */
    private const array NARROW_TYPE_DETAILS = ['isMap', 'isShapeUnion', 'temporalFormat', 'unionTemporalFormats', 'itemsTemporalFormat'];

    /**
     * The keywords that say what an object's keys hold — or may, through a condition this pass does not
     * read (a discriminated union is written as `if` / `then` naming its members): an object schema with
     * none of them is any object.
     */
    private const array OBJECT_KEYWORDS = [
        'properties' => true, 'required' => true, 'additionalProperties' => true, 'patternProperties' => true,
        'propertyNames' => true, 'minProperties' => true, 'maxProperties' => true, 'dependentRequired' => true,
        'dependentSchemas' => true, 'unevaluatedProperties' => true, 'dependencies' => true,
        'if' => true, 'then' => true, 'else' => true, 'not' => true,
    ];

    /** @var array<string, string>|null the class name of each generated class's FQCN */
    private ?array $classNamesByFqcn = null;

    /** @var array<string, array<array-key, mixed>|bool> */
    private array $wireSchemas = [];

    /** Whether the item schema of the property being checked lets a JSON object through, see `memberHolds()`. */
    private bool $itemsTakeAnObject = false;

    /**
     * Whether the constraints of the property being checked let a JSON object through other than as a class
     * (`x-php-instanceof`): only then does the deserializer read an object into an `array` member of a union.
     */
    private bool $constraintsTakeAnObject = false;

    /** @var array<string, true>|null the classes that are written, see `writes()` */
    private ?array $written = null;

    public function __construct(
        private readonly SchemaRegistryView $view,
        private readonly WireSchema $wire,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
    ) {
    }

    /**
     * The classes the run writes — every analysed class. A type naming any other class of this run (an
     * alias that writes no class, a union nobody renders) holds nothing: the value it names cannot be built.
     *
     * @param list<string> $classNames
     */
    public function writes(array $classNames): void
    {
        $this->written = array_fill_keys($classNames, true);
    }

    /**
     * The class's metadata with every body property typed at least as wide as what can reach it.
     *
     * @param SchemaMetadata $metadata
     * @return SchemaMetadata
     */
    public function widened(string $className, array $metadata): array
    {
        if ($metadata['properties'] === [] || array_key_exists($className, $this->view->parameterPayloadClasses())) {
            return $metadata;
        }
        $wire = $this->wireSchemaOf($className);
        foreach ($metadata['properties'] as $position => $property) {
            if (self::isParameter($property)) {
                continue;
            }
            $constraints = $property['constraints'] ?? [];
            $this->constraintsTakeAnObject = in_array('object', SchemaKinds::admitted(schema: self::withClassesAsNothing($constraints), convention: false), true);
            $itemSchema = $constraints['items'] ?? $constraints['additionalProperties'] ?? null;
            $this->itemsTakeAnObject = (is_array($itemSchema) || is_bool($itemSchema)) && in_array('object', SchemaKinds::admitted(schema: $itemSchema, convention: false), true);
            $metadata['properties'][$position] = $this->widenedProperty(
                property: $property,
                shape: $this->propertyShape(schema: $wire, name: $property['openApiName'], depth: 0),
            );
        }

        return $metadata;
    }

    /**
     * @param SchemaProperty $property
     * @param ValueShape $shape
     * @return SchemaProperty
     */
    private function widenedProperty(array $property, array $shape): array
    {
        $type = $property['type'];
        if ($this->holds(type: $type, nullable: $property['nullable'], shape: $shape)) {
            return $property;
        }
        if ($this->holds(type: $type, nullable: true, shape: $shape)) {
            $property['nullable'] = true;

            return $property;
        }
        $nullable = in_array('null', $shape['kinds'], true);
        $widened = array_diff($shape['kinds'], ['null']) !== [] && array_values(array_diff($shape['kinds'], ['null', 'array'])) === [] ? 'array' : 'mixed';
        $kept = [];
        foreach ($property as $key => $value) {
            if (!in_array($key, self::NARROW_TYPE_DETAILS, true)) {
                $kept[$key] = $value;
            }
        }
        /** @var SchemaProperty $kept */
        $kept['type'] = $widened;
        $kept['nullable'] = $widened === 'mixed' || $nullable || $property['nullable'];

        return $kept;
    }

    /**
     * Whether a value of every kind the shape admits lands in the PHP type.
     *
     * @param ValueShape $shape
     */
    private function holds(string $type, bool $nullable, array $shape, bool $nested = false): bool
    {
        $type = trim($type);
        if (str_starts_with($type, '?')) {
            $nullable = true;
            $type = substr($type, 1);
        }
        $members = self::topLevelMembers($type);
        if (in_array('mixed', $members, true)) {
            return true;
        }
        if (in_array('null', $members, true)) {
            $nullable = true;
        }
        foreach ($shape['kinds'] as $kind) {
            if ($kind === 'null') {
                if (!$nullable) {
                    return false;
                }
                continue;
            }
            if ($kind === 'string') {
                // Each kind of string the shape admits (a union's date branch, its enum branch) is held by
                // some member: `DateTime|Tone` holds `anyOf: [{format: date}, {enum: [crimson]}]`.
                foreach ($shape['strings'] as $strings) {
                    $held = false;
                    foreach ($members as $member) {
                        if ($this->memberHoldsStrings(member: $member, strings: $strings)) {
                            $held = true;
                            break;
                        }
                    }
                    if (!$held) {
                        return false;
                    }
                }
                continue;
            }
            if ($kind === 'object') {
                if (!$this->objectsHeld(members: $members, shape: $shape, nested: $nested)) {
                    return false;
                }
                continue;
            }
            $held = false;
            foreach ($members as $member) {
                if ($this->memberHolds(member: $member, kind: $kind, shape: $shape, nested: $nested)) {
                    $held = true;
                    break;
                }
            }
            if (!$held) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param ValueShape $shape
     */
    private function memberHolds(string $member, string $kind, array $shape, bool $nested): bool
    {
        $arguments = null;
        $name = $member;
        $open = strpos($member, '<');
        if ($open !== false && str_ends_with($member, '>')) {
            $name = substr($member, 0, $open);
            $arguments = self::topLevelMembers(substr($member, $open + 1, -1), ',');
        }
        $name = ltrim($name, '\\');
        // `array<mixed>` is the generic container the deserializer reads a JSON array or object into, as `array`
        // — for the property itself. An item or a map value typed so is read as a list, or as either
        // container where the item schema the property's constraints give (`items`, else
        // `additionalProperties`) lets an object through.
        if ($name === 'array' && in_array($arguments, [['mixed'], ['array-key', 'mixed'], ['int|string', 'mixed']], true) && (!$nested || $arguments !== ['mixed'] || $this->itemsTakeAnObject)) {
            $arguments = null;
        }

        $count = $arguments === null ? 0 : count($arguments);
        $valueType = $arguments === null || $arguments === [] ? 'mixed' : $arguments[$count - 1];

        return match ($kind) {
            'boolean' => in_array($name, ['bool', 'true', 'false'], true),
            'integer' => in_array($name, ['int', 'float'], true) || $this->enumHolds(name: $name, kind: $kind, shape: $shape) || $this->isUnknownClass($name),
            'number' => $name === 'float' || $this->enumHolds(name: $name, kind: $kind, shape: $shape) || $this->isUnknownClass($name),
            'string' => $this->memberHoldsStrings(member: $member, strings: ['dates' => false, 'enum' => null]),
            'array' => match (true) {
                $name === 'iterable', $name === 'array' && $arguments === null => true,
                $name === 'array' && $count === 1, $name === 'list' => $this->holds(type: $valueType, nullable: false, shape: self::shapeOrAll($shape['items']), nested: true),
                default => $this->isUnknownClass($name),
            },
            'object' => match (true) {
                in_array($name, ['object', 'stdClass'], true), $name === 'array' && $arguments === null => true,
                $name === 'array' && $count === 2 && trim($arguments[0]) === 'string' => $this->holds(type: $valueType, nullable: false, shape: self::shapeOrAll($shape['values']), nested: true),
                // A generated class reads the objects its schema admits, not any object: one a free-form branch
                // (`true`, `{type: object}`) lets through is not held.
                default => $this->isUnknownClass($name) || !$shape['free'] && $this->isObjectClass($name),
            },
            default => false,
        };
    }

    /**
     * Whether the members hold every object the shape admits: one container (`array`, `object`, a map) holds
     * them all; generated classes hold one branch each — a union interface as many as its written classes —
     * and there must be one for every branch an object can arrive by (`anyOf: [<object A>, <object B>]`
     * typed `A` alone refused what only B admits).
     *
     * @param list<string> $members
     * @param ValueShape $shape
     */
    private function objectsHeld(array $members, array $shape, bool $nested): bool
    {
        $classes = 0;
        foreach ($members as $member) {
            if (!$this->memberHolds(member: $member, kind: 'object', shape: $shape, nested: $nested)) {
                continue;
            }
            $name = ltrim($member, '\\');
            $short = self::shortName($name);
            $definition = $this->view->dtoSchemas()[$short] ?? null;
            if (!is_array($definition) || array_key_exists($short, $this->view->enumSchemas())) {
                // A bare `array` beside other members holds an object only where the constraints say an
                // object is one: the deserializer reads it so then, and tries the classes otherwise.
                if (!$nested && count($members) > 1 && in_array($member, ['array', 'array<mixed>'], true) && !$this->constraintsTakeAnObject) {
                    continue;
                }

                return true;
            }
            if ($this->shapes->rendersAsUnion($definition)) {
                $classes += max(1, $this->implementationCount($short));
                continue;
            }
            // A class written for the union itself (a mode that writes no interface for it) reads every
            // branch: it is the union.
            if (is_array($definition['oneOf'] ?? null) || is_array($definition['anyOf'] ?? null)) {
                return true;
            }
            $classes++;
        }

        return $classes >= max(1, $shape['objects']);
    }

    /**
     * The schema with every class marker (`x-php-instanceof`) read as admitting nothing: what is left is what
     * the schema lets through other than as a class.
     */
    private static function withClassesAsNothing(mixed $schema): mixed
    {
        if (!is_array($schema)) {
            return $schema;
        }
        if (array_key_exists('x-php-instanceof', $schema)) {
            return false;
        }
        foreach ($schema as $keyword => $value) {
            if (in_array($keyword, ['allOf', 'anyOf', 'oneOf'], true) && is_array($value)) {
                $schema[$keyword] = array_map(self::withClassesAsNothing(...), $value);
            }
        }

        return $schema;
    }

    /**
     * How many written classes implement the union interface — through a nested union interface, as many as
     * that one's own.
     *
     * @param array<string, true> $seen
     */
    private function implementationCount(string $interface, array $seen = []): int
    {
        $count = 0;
        foreach ($this->view->unionInterfacesByClass() as $class => $interfaces) {
            if (!in_array($interface, $interfaces, true) || $class === $interface || array_key_exists($class, $seen) || !$this->isObjectClass($class)) {
                continue;
            }
            $definition = $this->view->dtoSchemas()[$class] ?? null;
            $count += is_array($definition) && $this->shapes->rendersAsUnion($definition)
                ? max(1, $this->implementationCount(interface: $class, seen: [...$seen, $interface => true]))
                : 1;
        }

        return $count;
    }

    /**
     * Whether the member holds the strings one part of a shape admits: `string` any, a date class those
     * that are all `format: date` / `date-time` (a free branch beside lets any string through), an enum
     * class those an `enum` lists when it has a case for each.
     *
     * @param array{dates: bool, enum: list<mixed>|null} $strings
     */
    private function memberHoldsStrings(string $member, array $strings): bool
    {
        $open = strpos($member, '<');
        $name = ltrim($open === false ? $member : substr($member, 0, $open), '\\');
        if ($name === 'string' || $this->isUnknownClass($name)) {
            return true;
        }
        if (str_contains($name, 'DateTime')) {
            return $strings['dates'];
        }
        $enum = $this->view->enumSchemas()[self::shortName($name)] ?? null;
        if ($enum === null || $strings['enum'] === null) {
            return false;
        }
        foreach ($strings['enum'] as $value) {
            if (!in_array($value, $enum['values'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the enum class holds every value of the kind the shape admits: only when the shape lists the
     * values of that kind (`enum` / `const`) and the enum has a case for each one.
     *
     * @param ValueShape $shape
     */
    private function enumHolds(string $name, string $kind, array $shape): bool
    {
        $enum = $this->view->enumSchemas()[self::shortName($name)] ?? null;
        $listed = $shape['enum'][$kind] ?? null;
        if ($enum === null || $listed === null) {
            return false;
        }
        foreach ($listed as $value) {
            $case = is_float($value) && floor($value) === $value ? (int)$value : $value;
            if (!in_array($case, $enum['values'], true)) {
                return false;
            }
        }

        return true;
    }

    private function isObjectClass(string $name): bool
    {
        $short = self::shortName($name);
        $definition = $this->view->dtoSchemas()[$short] ?? null;
        if (!is_array($definition) || array_key_exists($short, $this->view->enumSchemas())) {
            return false;
        }
        if ($this->written !== null && !array_key_exists($short, $this->written)) {
            return false;
        }

        // A union written as an interface holds an object only through a class that implements it: one
        // whose every branch was dropped (no branch named a class) is a type nothing can be built as.
        // A discriminated union builds the member its tag names (`discriminatorSchemas`).
        return !$this->shapes->rendersAsUnion($definition)
            || array_key_exists($short, $this->view->discriminatorSchemas())
            || is_array($definition['discriminator'] ?? null)
            || $this->hasImplementation(interface: $short, seen: []) && $this->everyObjectBranchHasAClass(interface: $short, definition: $definition);
    }

    /**
     * Whether each branch of the union that admits an object stands for a class implementing it. A branch
     * spelled as a free-form object (`{type: [object, null]}`) or by keys alone gets no class: a value only it
     * accepts was built as another member, or refused.
     *
     * @param array<array-key, mixed> $definition
     */
    private function everyObjectBranchHasAClass(string $interface, array $definition): bool
    {
        $objectBranches = 0;
        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($definition[$keyword] ?? null) ? $definition[$keyword] : [] as $branch) {
                if (in_array('object', $this->registry->admittedKinds($branch), true)) {
                    $objectBranches++;
                }
            }
        }
        // A member counts when it is written, and — a nested union — holds an object itself.
        $implementations = 0;
        foreach ($this->view->unionInterfacesByClass() as $class => $interfaces) {
            if (in_array($interface, $interfaces, true) && $class !== $interface && $this->isObjectClass($class)) {
                $implementations++;
            }
        }

        return $implementations >= $objectBranches;
    }

    /**
     * Whether a concrete class implements the interface, directly or through a union nested in it.
     *
     * @param array<string, true> $seen
     */
    private function hasImplementation(string $interface, array $seen): bool
    {
        foreach ($this->view->unionInterfacesByClass() as $class => $interfaces) {
            if (!in_array($interface, $interfaces, true) || array_key_exists($class, $seen)) {
                continue;
            }
            $definition = $this->view->dtoSchemas()[$class] ?? null;
            if (!is_array($definition) || !$this->shapes->rendersAsUnion($definition)) {
                return true;
            }
            if ($this->hasImplementation(interface: $class, seen: [...$seen, $class => true])) {
                return true;
            }
        }

        return false;
    }

    /** A class this run does not generate — an uploaded file, a framework type: trusted. */
    private function isUnknownClass(string $name): bool
    {
        if (in_array($name, ['int', 'float', 'string', 'bool', 'true', 'false', 'array', 'list', 'iterable', 'object', 'mixed', 'null', 'stdClass'], true) || str_contains($name, 'DateTime')) {
            return false;
        }
        $short = self::shortName($name);

        return !array_key_exists($short, $this->view->dtoSchemas()) && !array_key_exists($short, $this->view->enumSchemas());
    }

    /**
     * What can reach the property `$name` of an object the schema admits: the intersection of what every
     * part of it says about that key — its own `properties` entry and the `patternProperties` it matches,
     * or else `additionalProperties` — across `allOf`, and the union across `anyOf` / `oneOf` members an
     * object can take. A member no object can take adds nothing.
     *
     * @return ValueShape
     */
    private function propertyShape(mixed $schema, string $name, int $depth): array
    {
        if (is_bool($schema)) {
            return $schema ? self::all() : self::none();
        }
        if (!is_array($schema) || $depth > self::MAX_DEPTH) {
            return self::unknown();
        }
        $target = $schema['x-php-schema-of'] ?? null;
        if (is_string($target)) {
            $className = $this->classNameOf($target);

            return $className === null ? self::unknown() : $this->propertyShape(schema: $this->wireSchemaOf($className), name: $name, depth: $depth + 1);
        }
        if (!in_array('object', $this->shapeOf(schema: $schema, depth: $depth)['kinds'], true)) {
            return self::none();
        }

        $shape = self::all();
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $named = array_key_exists($name, $properties);
        if ($named) {
            $shape = self::intersect($shape, $this->shapeOf(schema: $properties[$name], depth: $depth));
        }
        $matched = false;
        foreach (is_array($schema['patternProperties'] ?? null) ? $schema['patternProperties'] : [] as $pattern => $subschema) {
            if (@preg_match('/' . str_replace('/', '\/', (string)$pattern) . '/u', $name) === 1) {
                $matched = true;
                $shape = self::intersect($shape, $this->shapeOf(schema: $subschema, depth: $depth));
            }
        }
        if (!$named && !$matched && array_key_exists('additionalProperties', $schema)) {
            $shape = self::intersect($shape, $this->shapeOf(schema: $schema['additionalProperties'], depth: $depth));
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            $shape = self::intersect($shape, $this->propertyShape(schema: $member, name: $name, depth: $depth + 1));
        }
        foreach (['anyOf', 'oneOf'] as $union) {
            $members = $schema[$union] ?? null;
            if (!is_array($members) || $members === []) {
                continue;
            }
            $either = self::none();
            foreach ($members as $member) {
                $either = self::union($either, $this->propertyShape(schema: $member, name: $name, depth: $depth + 1));
            }
            $shape = self::intersect($shape, $either);
        }

        return $shape;
    }

    /**
     * What a wire schema node admits: the JSON types, and for a list its items, for a map its values.
     *
     * @return ValueShape
     */
    private function shapeOf(mixed $schema, int $depth): array
    {
        if (is_bool($schema)) {
            return $schema ? self::all() : self::none();
        }
        if (!is_array($schema) || $depth > self::MAX_DEPTH || array_key_exists('x-php-def', $schema)) {
            return self::unknown();
        }
        $target = $schema['x-php-schema-of'] ?? null;
        if (is_string($target)) {
            $className = $this->classNameOf($target);

            // An object reaching through a class is one that class reads.
            // An object reaching through a class is one that class reads — one holder, however many
            // branches its own schema has.
            return ['free' => false, 'objects' => 1] + ($className === null ? self::unknown() : $this->shapeOf(schema: $this->wireSchemaOf($className), depth: $depth + 1));
        }

        $shape = self::all();
        // An object only a schema that says nothing of its keys lets through is any object; one whose keys
        // it describes is the object a class built from it reads. Beside a union the class is a branch's,
        // and the keys said here are no class of their own: the branches decide.
        $shape['free'] = array_intersect_key($schema, self::OBJECT_KEYWORDS) === []
            || is_array($schema['anyOf'] ?? null) && $schema['anyOf'] !== []
            || is_array($schema['oneOf'] ?? null) && $schema['oneOf'] !== [];
        $shape['strings'] = [[
            // The formats a string is read as a date in (`PropertyDetails::mapStringFormatType()`).
            'dates' => in_array($schema['format'] ?? null, ['date', 'date-time', 'datetime'], true),
            'enum' => null,
        ]];
        $type = $schema['type'] ?? null;
        if (is_string($type) || is_array($type)) {
            $types = is_string($type) ? [$type] : array_values(array_filter($type, is_string(...)));
            if (in_array('number', $types, true)) {
                $types[] = 'integer';
            }
            $shape['kinds'] = SchemaKinds::intersect($shape['kinds'], $types);
        }
        foreach (['enum' => $schema['enum'] ?? null, 'const' => array_key_exists('const', $schema) ? [$schema['const']] : null] as $values) {
            if (is_array($values)) {
                $shape['kinds'] = SchemaKinds::intersect($shape['kinds'], SchemaKinds::ofValues($values));
                $shape['enum'] = self::intersectValues($shape['enum'], self::listedByKind(array_values($values)));
                $shape['strings'] = self::intersectStrings($shape['strings'], [['dates' => false, 'enum' => self::listedByKind(array_values($values))['string']]]);
            }
        }
        if (array_key_exists('prefixItems', $schema) && is_array($schema['prefixItems'])) {
            $items = array_key_exists('items', $schema) ? $this->shapeOf(schema: $schema['items'], depth: $depth + 1) : self::all();
            foreach ($schema['prefixItems'] as $positional) {
                $items = self::union($items, $this->shapeOf(schema: $positional, depth: $depth + 1));
            }
            $shape['items'] = $items;
        } elseif (array_key_exists('items', $schema)) {
            $shape['items'] = $this->shapeOf(schema: $schema['items'], depth: $depth + 1);
        }
        if (array_key_exists('additionalProperties', $schema)) {
            $values = $this->shapeOf(schema: $schema['additionalProperties'], depth: $depth + 1);
            foreach (['properties', 'patternProperties'] as $keyword) {
                foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $subschema) {
                    $values = self::union($values, $this->shapeOf(schema: $subschema, depth: $depth + 1));
                }
            }
            $shape['values'] = $values;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            $shape = self::intersect($shape, $this->shapeOf(schema: $member, depth: $depth + 1));
        }
        foreach (['anyOf', 'oneOf'] as $union) {
            $members = $schema[$union] ?? null;
            if (!is_array($members) || $members === []) {
                continue;
            }
            $either = self::none();
            foreach ($members as $member) {
                $either = self::union($either, $this->shapeOf(schema: $member, depth: $depth + 1));
            }
            $shape = self::intersect($shape, $either);
        }

        return $shape;
    }

    /**
     * @return array<array-key, mixed>|bool
     */
    private function wireSchemaOf(string $className): array|bool
    {
        return $this->wireSchemas[$className] ??= $this->wire->of($className);
    }

    private function classNameOf(string $fqcn): ?string
    {
        if ($this->classNamesByFqcn === null) {
            $this->classNamesByFqcn = [];
            foreach (array_keys($this->view->dtoSchemas()) as $className) {
                $this->classNamesByFqcn[ltrim(($this->view->schemaNamespaces()[$className] ?? $this->view->baseNamespace()) . '\\' . $className, '\\')] = $className;
            }
        }

        return $this->classNamesByFqcn[ltrim($fqcn, '\\')] ?? null;
    }

    /**
     * @param SchemaProperty $property
     */
    private static function isParameter(array $property): bool
    {
        foreach (['inPath', 'inQuery', 'inHeader', 'inCookie', 'inQueryString'] as $location) {
            if (($property[$location] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The members of a PHP type written as text, split at top-level separators (not inside `<…>`).
     *
     * @return list<string>
     */
    private static function topLevelMembers(string $type, string $separator = '|'): array
    {
        $members = [];
        $depth = 0;
        $current = '';
        foreach (str_split($type) as $character) {
            if ($character === '<') {
                $depth++;
            } elseif ($character === '>') {
                $depth--;
            }
            if ($character === $separator && $depth === 0) {
                $members[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $character;
        }
        $members[] = trim($current);

        return array_values(array_filter($members, static fn(string $member): bool => $member !== ''));
    }

    private static function shortName(string $name): string
    {
        $position = strrpos($name, '\\');

        return $position === false ? $name : substr($name, $position + 1);
    }

    /**
     * @return ValueShape
     */
    private static function all(): array
    {
        return ['kinds' => SchemaKinds::ALL, 'items' => null, 'values' => null, 'enum' => [], 'free' => true, 'objects' => 1, 'strings' => [['dates' => false, 'enum' => null]]];
    }

    /**
     * A node this pass does not read (too deep, a `$defs` cycle): any value, an object of it trusted.
     *
     * @return ValueShape
     */
    private static function unknown(): array
    {
        return ['free' => false, 'strings' => [['dates' => true, 'enum' => null]]] + self::all();
    }

    /**
     * @return ValueShape
     */
    private static function none(): array
    {
        return ['kinds' => [], 'items' => null, 'values' => null, 'enum' => array_fill_keys(SchemaKinds::ALL, []), 'free' => false, 'objects' => 0, 'strings' => []];
    }

    /**
     * @return ValueShape
     */
    private static function shapeOrAll(mixed $shape): array
    {
        if (!is_array($shape)) {
            return self::all();
        }
        /** @var ValueShape $shape */
        return $shape;
    }

    /**
     * @param ValueShape $left
     * @param ValueShape $right
     * @return ValueShape
     */
    private static function intersect(array $left, array $right): array
    {
        return [
            'kinds' => SchemaKinds::intersect($left['kinds'], $right['kinds']),
            'items' => $left['items'] === null ? $right['items'] : ($right['items'] === null ? $left['items'] : self::intersect(self::shapeOrAll($left['items']), self::shapeOrAll($right['items']))),
            'values' => $left['values'] === null ? $right['values'] : ($right['values'] === null ? $left['values'] : self::intersect(self::shapeOrAll($left['values']), self::shapeOrAll($right['values']))),
            'enum' => self::intersectValues($left['enum'], $right['enum']),
            'free' => $left['free'] && $right['free'],
            'objects' => max($left['objects'], $right['objects']),
            'strings' => self::intersectStrings($left['strings'], $right['strings']),
        ];
    }

    /**
     * The values of each kind both sides list; a kind a side does not list is any value of it.
     *
     * @param array<string, list<mixed>> $left
     * @param array<string, list<mixed>> $right
     * @return array<string, list<mixed>>
     */
    private static function intersectValues(array $left, array $right): array
    {
        $listed = $left + $right;
        foreach (array_intersect_key($left, $right) as $kind => $values) {
            $listed[$kind] = array_values(array_filter($values, static fn(mixed $value): bool => in_array($value, $right[$kind], true)));
        }

        return $listed;
    }

    /**
     * The strings both sides admit, part by part: a string is a date when either side says so, and among
     * the values both list. Past a few parts it is read as any string — wider, never narrower.
     *
     * @param list<array{dates: bool, enum: list<mixed>|null}> $left
     * @param list<array{dates: bool, enum: list<mixed>|null}> $right
     * @return list<array{dates: bool, enum: list<mixed>|null}>
     */
    private static function intersectStrings(array $left, array $right): array
    {
        $strings = [];
        foreach ($left as $one) {
            foreach ($right as $other) {
                $strings[] = [
                    'dates' => $one['dates'] || $other['dates'],
                    'enum' => $one['enum'] === null || $other['enum'] === null
                        ? $one['enum'] ?? $other['enum']
                        : array_values(array_filter($one['enum'], static fn(mixed $value): bool => in_array($value, $other['enum'], true))),
                ];
            }
        }

        return count($strings) > self::MAX_STRING_PARTS ? [['dates' => false, 'enum' => null]] : $strings;
    }

    /**
     * The listed values, by every kind they count as; a kind no value is of lists none.
     *
     * @param list<mixed> $values
     * @return array<string, list<mixed>>
     */
    private static function listedByKind(array $values): array
    {
        $listed = array_fill_keys(SchemaKinds::ALL, []);
        foreach ($values as $value) {
            foreach (SchemaKinds::ofValues([$value]) as $kind) {
                $listed[$kind][] = $value;
            }
        }

        return $listed;
    }

    /**
     * What either shape admits. The items of a side that admits no list add nothing; nor do the values of
     * a side that admits no object.
     *
     * @param ValueShape $left
     * @param ValueShape $right
     * @return ValueShape
     */
    private static function union(array $left, array $right): array
    {
        return [
            'kinds' => array_values(array_filter(SchemaKinds::ALL, static fn(string $kind): bool => in_array($kind, $left['kinds'], true) || in_array($kind, $right['kinds'], true))),
            'items' => self::unionPart(left: $left, right: $right, part: 'items', kind: 'array'),
            'values' => self::unionPart(left: $left, right: $right, part: 'values', kind: 'object'),
            'enum' => self::unionValues($left, $right),
            'free' => in_array('object', $left['kinds'], true) && $left['free'] || in_array('object', $right['kinds'], true) && $right['free'],
            // The branches an object can arrive by: each needs a member of the type to hold it.
            'objects' => (in_array('object', $left['kinds'], true) ? $left['objects'] : 0) + (in_array('object', $right['kinds'], true) ? $right['objects'] : 0),
            'strings' => [
                ...(in_array('string', $left['kinds'], true) ? $left['strings'] : []),
                ...(in_array('string', $right['kinds'], true) ? $right['strings'] : []),
            ],
        ];
    }

    /**
     * The values of each kind either side lists: a side that admits no value of the kind adds none, one that
     * admits any value of it lists them all.
     *
     * @param ValueShape $left
     * @param ValueShape $right
     * @return array<string, list<mixed>>
     */
    private static function unionValues(array $left, array $right): array
    {
        $listed = [];
        foreach (SchemaKinds::ALL as $kind) {
            $leftCounts = in_array($kind, $left['kinds'], true);
            $rightCounts = in_array($kind, $right['kinds'], true);
            $leftValues = $leftCounts ? $left['enum'][$kind] ?? null : [];
            $rightValues = $rightCounts ? $right['enum'][$kind] ?? null : [];
            if ($leftValues !== null && $rightValues !== null) {
                $listed[$kind] = [...$leftValues, ...$rightValues];
            }
        }

        return $listed;
    }

    /**
     * @param ValueShape $left
     * @param ValueShape $right
     */
    private static function unionPart(array $left, array $right, string $part, string $kind): mixed
    {
        $leftCounts = in_array($kind, $left['kinds'], true);
        $rightCounts = in_array($kind, $right['kinds'], true);
        if (!$leftCounts) {
            return $rightCounts ? $right[$part] : null;
        }
        if (!$rightCounts) {
            return $left[$part];
        }
        if ($left[$part] === null || $right[$part] === null) {
            return null;
        }

        return self::union(self::shapeOrAll($left[$part]), self::shapeOrAll($right[$part]));
    }
}
