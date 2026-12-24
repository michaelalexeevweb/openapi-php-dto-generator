<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use BackedEnum;
use DateTimeInterface;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadVerdict;
use OpenapiPhpDtoGenerator\Tests\Parity\RunsPayloadsThroughModes;
use ReflectionClass;
use ReflectionObject;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Random schemas through EVERY mode, runtime the reference: each mode must generate where runtime does and judge
 * each payload as runtime judges it, as a property (`Probe<i>.f`) and as a list item (`ProbeItem<i>.f[]`), through
 * the mode's own request entry — the documented framework readings of README.support-matrix excused. Shared by
 * {@see FrameworkCompositionSoakTest} and {@see FrameworkKeywordSoakTest}; the using class names the components
 * its schemas may reference.
 */
trait JudgesEveryModeAsRuntimeDoes
{
    use RunsPayloadsThroughModes;

    private const string REF_PREFIX = '#/components/schemas/';

    /** A schema's reference to the probe class holding it: `Probe<i>` as a property, `ProbeItem<i>` as an item. */
    private const string SELF_REFERENCE = self::REF_PREFIX . 'Self';

    /** The keywords whose value is one subschema, which the shrinking walks into. */
    private const array SUBSCHEMA_KEYWORDS = ['if', 'then', 'else', 'not', 'items', 'contains', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'propertyNames'];

    /** @var array<string, array<string, object>> symfony / yii3 class => body => what it built before its validation refused it */
    private array $built = [];

    /**
     * The components every document holds beside the probes, by name.
     *
     * @return array<string, mixed>
     */
    abstract private static function helperComponents(): array;

    /**
     * Every disagreement with runtime of each schema, as a property and as a list item, over each payload — the
     * documented framework readings excused.
     *
     * @param array<int, mixed> $schemas
     * @param array<int, list<string>> $payloads the payloads of each schema, by index
     * @return list<string>
     */
    private function findings(array $schemas, array $payloads, string $key): array
    {
        $findings = [];
        $outcomes = [];
        $runtimeClasses = [];
        $symfonyClasses = [];
        $yii3Classes = [];
        foreach (GenerationMode::cases() as $mode) {
            $generated = $this->generateBisecting(mode: $mode, schemas: $schemas, key: $key . '-' . $mode->value);
            if ($mode === GenerationMode::Runtime) {
                $runtimeClasses = $generated;
            }
            if ($mode === GenerationMode::Symfony) {
                $symfonyClasses = $generated;
            }
            if ($mode === GenerationMode::Yii3) {
                $yii3Classes = $generated;
            }
            if ($mode === GenerationMode::LaravelData) {
                LaravelDataContainer::boot();
            }
            // Rules the output keeps as a whole (`GeneratedOutputInvariants`), for every namespace it was written in.
            foreach (array_unique(array_values($generated)) as $namespace) {
                foreach (GeneratedOutputInvariants::violations(directory: $this->outputDirectory . '/' . $namespace, namespace: $namespace, mode: $mode->value) as $violation) {
                    $findings[] = $violation;
                }
            }
            foreach ($schemas as $index => $schema) {
                if (!array_key_exists($index, $generated)) {
                    // Where runtime refuses the document as well (a `required` name nothing declares), every
                    // mode does, by design: only a mode failing where runtime generates is a finding.
                    if ($mode !== GenerationMode::Runtime && array_key_exists($index, $runtimeClasses)) {
                        $findings[] = sprintf('%s: generation fails — %s', $mode->value, json_encode($schema, JSON_UNESCAPED_SLASHES));
                    }
                    continue;
                }
                foreach ($payloads[$index] ?? [] as $json) {
                    foreach (['Probe' => '{"f":%s}', 'ProbeItem' => '{"f":[%s]}'] as $probe => $body) {
                        $outcomes[$index][$probe][$json][$mode->value] = $this->verdict(mode: $mode, class: $generated[$index] . '\\' . $probe . $index, json: sprintf($body, $json));
                    }
                }
            }
        }

        foreach ($outcomes as $index => $byProbe) {
            foreach ($byProbe as $probe => $byPayload) {
                foreach ($byPayload as $json => $byMode) {
                    // A payload such as `1` is an integer key once it indexes an array.
                    $json = (string)$json;
                    $reference = $byMode[GenerationMode::Runtime->value] ?? null;
                    // A payload of a few levels is never too deep to judge: a depth refusal is the judge looping,
                    // in runtime as much as anywhere. Compared with runtime only, it hid as agreement — runtime,
                    // laravel and laravel-data all refused a valid subtype of a base it reached through an
                    // intermediate with it (5.3.8).
                    foreach ($byMode as $mode => $verdict) {
                        if (preg_match('/levels of schema nesting|schema nesting exceeds|maximum validation depth/', $verdict) === 1) {
                            $findings[] = sprintf('%s %s %s: a depth refusal — %s — %s', $mode, $probe, $json, $verdict, json_encode($schemas[$index], JSON_UNESCAPED_SLASHES));
                        }
                    }
                    foreach ($byMode as $mode => $verdict) {
                        if ($mode === GenerationMode::Runtime->value || $reference === null || self::kind($verdict) === self::kind($reference)) {
                            continue;
                        }
                        // yii3's hydrator, like Symfony's serializer, keeps only the keys a class declares; Symfony's serializer builds a union of classes as the class whose name sorts first and drops
                        // the keys no built class declares (README.support-matrix: "an object only a member whose class
                        // name does not sort first…", "minProperties … on a DTO-shaped schema: declared keys only"). The
                        // generated validation is faithful when runtime refuses what was BUILT as well.
                        $body = sprintf($probe === 'Probe' ? '{"f":%s}' : '{"f":[%s]}', $json);
                        $built = $this->built[($mode === GenerationMode::Yii3->value ? $yii3Classes : $symfonyClasses)[$index] . '\\' . $probe . $index][$body] ?? null;
                        if (
                            in_array($mode, [GenerationMode::Symfony->value, GenerationMode::Yii3->value], true)
                            && self::kind($reference) === PayloadVerdict::Accepted->name
                            && (
                                str_contains($verdict, 'class misses the')
                                || preg_match('/^Refused \(deserialize: The type of the "[^"]*" attribute for class /', $verdict) === 1
                                // The first sorted member, built whatever the payload, holds a date the value is not:
                                // the serializer's refusal of that member, not of the union (README.support-matrix).
                                || (
                                    $mode === GenerationMode::Symfony->value
                                    // …a date, an enum case, a typed slot of that member the value is not.
                                    && str_starts_with($verdict, 'Refused (deserialize: ')
                                    && self::holdsAUnionOfClasses($symfonyClasses[$index] . '\\' . $probe . $index)
                                )
                                || ($built !== null && self::builtIsRefusedByItsOwnSchema(dto: $built, runtimeNamespace: $runtimeClasses[$index]))
                                // Symfony built another member of a union than runtime did — the class whose name
                                // sorts first (README.support-matrix) — and judged what it built.
                                || (
                                    $mode === GenerationMode::Symfony->value
                                    && $built !== null
                                    && (
                                        self::builtClasses($built) !== self::builtClasses($this->built[$runtimeClasses[$index] . '\\' . $probe . $index][$body] ?? null)
                                        // …or the member whose class name sorts first among the property's classes, the one
                                        // the serializer builds whatever the payload, judged as that class…
                                        || self::builtAsTheFirstSortedMember($built)
                                        // …or the same member, holding less than was sent: the keys it does not declare
                                        // dropped ("a value that class also builds is held as it, the other member's
                                        // keys dropped"). What arrived whole and was refused is a finding.
                                        || self::canonical(self::builtView($built)) !== self::canonical(json_decode($body, true))
                                    )
                                )
                            )
                        ) {
                            continue;
                        }
                        // laravel builds a union member as the class whose own schema the value matches; a value only a
                        // branch of assertions alone takes has none, and is refused by name (README.support-matrix).
                        if ($mode === GenerationMode::Laravel->value && str_contains($verdict, 'that names no class takes')) {
                            continue;
                        }
                        // laravel-data's `#[DataCollectionOf]` builds the class out of every element and has no
                        // null case: the generated guard refuses a `null` item of a list or map of a class, a
                        // 422 rather than its 500 (README.support-matrix, "a `null` ITEM of a nullable list of DTOs").
                        if (
                            $mode === GenerationMode::LaravelData->value
                            && self::kind($reference) === PayloadVerdict::Accepted->name
                            && preg_match('/^Refused \(validate: \{("[^"]+":\["[^"]+ expects object, got null\."\],?)+\}\)$/', $verdict) === 1
                        ) {
                            continue;
                        }
                        // Both Laravel modes take an EMPTY `[]` where an object is asked for as the empty object
                        // `{}`, and symfony and yii3 read the two as one value once the framework decoded the body
                        // (README.support-matrix, "an EMPTY JSON container"): what runtime says of `{}` there.
                        $asEmptyObject = str_replace('[]', '{}', $json);
                        if (
                            $asEmptyObject !== $json
                            && self::kind($verdict) === self::kind($this->verdict(mode: GenerationMode::Runtime, class: $runtimeClasses[$index] . '\\' . $probe . $index, json: sprintf($probe === 'Probe' ? '{"f":%s}' : '{"f":[%s]}', $asEmptyObject)))
                        ) {
                            continue;
                        }
                        // …and an `[]` asked to be a list in one place and an object in another — `items` and
                        // `contains: {type: object}` of one value — is both there, as runtime reads a value
                        // handed over decoded (`DtoDeserializer::deserializeValue()`, README.support-matrix).
                        // symfony and yii3 receive the body decoded, `{}` and `[]` one empty array as well.
                        if (
                            (str_contains($json, '[]') || str_contains($json, '{}'))
                            && $mode !== GenerationMode::Runtime->value
                            && self::kind($verdict) === self::decodedRuntimeKind(class: $runtimeClasses[$index] . '\\' . $probe . $index, json: $body)
                        ) {
                            continue;
                        }
                        // The Laravel modes know which arrived, `{}` or `[]` (the FormRequest hands over the body's
                        // shapes): a `{}` stays the object, and only an empty `[]` is both the empty list and the
                        // empty object (README.laravel, "An EMPTY `[]`…") — runtime handed `[]` decoded, `{}` kept.
                        if (
                            str_contains($json, '[]')
                            && in_array($mode, [GenerationMode::Laravel->value, GenerationMode::LaravelData->value], true)
                            && self::kind($verdict) === self::decodedRuntimeKind(class: $runtimeClasses[$index] . '\\' . $probe . $index, json: $body, keepObjects: true)
                        ) {
                            continue;
                        }
                        // yii3 reads an integer beside a date member as a Unix timestamp (README.support-matrix, "an
                        // integer for a `oneOf` of `format: date`…": ❌), and the rest of the union then judges that date.
                        if (
                            $mode === GenerationMode::Yii3->value
                            && self::kind($reference) === PayloadVerdict::Accepted->name
                            && preg_match('/^-?\d+$/', $json) === 1
                            && self::holdsADateBesideANumber($yii3Classes[$index] . '\\' . $probe . $index)
                        ) {
                            continue;
                        }
                        // symfony and yii3 read `[]` and `{}` as one value (README.support-matrix, "an EMPTY JSON
                        // container": ❌) — the empty object, beside a list member the list — where a schema asks for
                        // both an array and an object of the same value, no reading answers as runtime does.
                        if (
                            in_array($mode, [GenerationMode::Symfony->value, GenerationMode::Yii3->value], true)
                            && (str_contains($json, '[]') || str_contains($json, '{}'))
                            && str_contains((string)json_encode($schemas[$index]), '"array"')
                            && str_contains((string)json_encode($schemas[$index]), '"object"')
                        ) {
                            continue;
                        }
                        // Laravel takes `[]` where an object is asked for as the empty object a PHP client sends
                        // (README.support-matrix, "an EMPTY JSON container"), item by item: `[[], {}, []]` for
                        // `prefixItems: [{type: array}, …]` beside `items: {type: object}` is `[[], {}, {}]`.
                        if (
                            in_array($mode, [GenerationMode::Laravel->value, GenerationMode::LaravelData->value], true)
                            && self::kind($verdict) === PayloadVerdict::Accepted->name
                            && str_contains($json, '[]')
                            && preg_match('/must be of type ([a-z|]+)\.\)?$/', $reference, $askedType) === 1
                            && in_array('object', explode('|', $askedType[1]), true)
                            && !in_array('array', explode('|', $askedType[1]), true)
                        ) {
                            continue;
                        }
                        // …and one `[]` both: the list a `prefixItems` / `items` asks for and the object a `contains`
                        // counts. Laravel reads it both ways at once (README.support-matrix); no JSON spells that value.
                        if (
                            in_array($mode, [GenerationMode::Laravel->value, GenerationMode::LaravelData->value], true)
                            && self::kind($verdict) === 'Accepted'
                            && str_contains($json, '[]')
                            && str_contains($reference, "matching the 'contains' schema")
                        ) {
                            continue;
                        }
                        $findings[] = sprintf('%s %s %s: runtime %s, %s %s — %s', $mode, $probe, $json, $reference, $mode, $verdict, json_encode($schemas[$index], JSON_UNESCAPED_SLASHES));
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * Shrinks one finding to the smallest schema that still shows it: `SOAK_SHRINK` names a file holding the
     * schema, `SOAK_SHRINK_PAYLOAD` the payload, `SOAK_SHRINK_MODE` the mode. Skipped otherwise; the result is
     * written beside the file, as `<file>.shrunk`.
     */
    private function shrinkOneFinding(): void
    {
        $file = getenv('SOAK_SHRINK');
        if (!is_string($file) || $file === '') {
            $this->markTestSkipped('SOAK_SHRINK names no finding to shrink.');
        }
        $schema = json_decode((string)file_get_contents($file), true);
        $payload = (string)getenv('SOAK_SHRINK_PAYLOAD');
        $mode = (string)getenv('SOAK_SHRINK_MODE');
        $round = 0;
        $shows = function (mixed $candidate) use ($payload, $mode, &$round): bool {
            $round++;
            foreach ($this->findings(schemas: [0 => $candidate], payloads: [0 => [$payload]], key: 'shrink' . $round) as $finding) {
                if (str_starts_with($finding, $mode . ' ') || str_starts_with($finding, $mode . ':')) {
                    return true;
                }
            }

            return false;
        };
        $this->assertTrue($shows($schema), 'the finding does not show on its own');
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach (self::smallerSchemas($schema) as $candidate) {
                if ($shows($candidate)) {
                    $schema = $candidate;
                    $changed = true;
                    break;
                }
            }
        }
        file_put_contents(
            $file . '.shrunk',
            json_encode($schema, JSON_UNESCAPED_SLASHES) . "\n" . implode("\n", $this->findings(schemas: [0 => $schema], payloads: [0 => [$payload]], key: 'shrunk')) . "\n",
        );
    }

    /**
     * One step smaller each: a member in place of its composition, a member or a keyword or a property left out,
     * the same one level down.
     *
     * @return iterable<mixed>
     */
    private static function smallerSchemas(mixed $node): iterable
    {
        if (!is_array($node)) {
            return;
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach (is_array($node[$keyword] ?? null) ? $node[$keyword] : [] as $member) {
                yield $member;
            }
        }
        foreach ($node as $key => $value) {
            if ($key === '$ref') {
                continue;
            }
            $composition = in_array($key, ['allOf', 'anyOf', 'oneOf'], true) && is_array($value);
            if ($composition && count($value) > 1) {
                foreach (array_keys($value) as $position) {
                    $fewer = $value;
                    array_splice($fewer, $position, 1);
                    yield [...$node, $key => $fewer];
                }
            }
            if (!$composition || count($node) > 1) {
                $without = array_filter($node, static fn(int|string $other): bool => $other !== $key, ARRAY_FILTER_USE_KEY);
                if ($without !== []) {
                    yield $without;
                }
            }
            if ($key === 'properties' && is_array($value)) {
                foreach (array_keys($value) as $name) {
                    $fewer = array_filter($value, static fn(int|string $other): bool => $other !== $name, ARRAY_FILTER_USE_KEY);
                    yield [...$node, 'properties' => $fewer === [] ? new stdClass() : $fewer];
                }
            }
            if ($composition || ($key === 'prefixItems' && is_array($value))) {
                foreach ($value as $position => $member) {
                    foreach (self::smallerSchemas($member) as $smaller) {
                        $copy = $value;
                        $copy[$position] = $smaller;
                        yield [...$node, $key => $copy];
                    }
                }
            }
            // One subschema smaller: what `if`, `not`, `items`, a property, … hold.
            if (in_array($key, self::SUBSCHEMA_KEYWORDS, true)) {
                foreach (self::smallerSchemas($value) as $smaller) {
                    yield [...$node, $key => $smaller];
                }
            }
            if (in_array($key, ['properties', 'patternProperties', 'dependentSchemas'], true) && is_array($value)) {
                foreach ($value as $name => $member) {
                    foreach (self::smallerSchemas($member) as $smaller) {
                        yield [...$node, $key => [...$value, $name => $smaller]];
                    }
                }
            }
        }
    }

    /**
     * A mode's answer for one body. symfony and yii3 are judged as an application with `--wire-validation` judges
     * them — `validateOpenApiBody()` on the body as sent, then the framework's own building and validation
     * (README.symfony, README.yii3): the three stages runtime runs, and the only way those modes see a body
     * before the framework decodes `{}` and `[]` into one PHP array.
     */
    private function verdict(GenerationMode $mode, string $class, string $json): string
    {
        if (in_array($mode, [GenerationMode::Symfony, GenerationMode::Yii3], true)) {
            try {
                if ([$class, 'validateOpenApiBody']($json) !== []) {
                    return PayloadVerdict::Refused->name;
                }
            } catch (Throwable $crash) {
                return 'crashed: validateOpenApiBody ' . $crash->getMessage();
            }
        }
        $outcome = $this->payloadOutcome($mode, $class, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        // Every runtime refusal met on the way keeps the shape of its violations (`ViolationShape`).
        if ($mode === GenerationMode::Runtime && $outcome->verdict === PayloadVerdict::Refused && $outcome->throwable !== null) {
            $problems = ViolationShape::problems(refusal: $outcome->throwable, class: $class);
            if ($problems !== []) {
                return 'crashed: violation shape: ' . implode('; ', $problems);
            }
        }
        if (in_array($mode, [GenerationMode::Symfony, GenerationMode::Yii3], true) && $outcome->verdict === PayloadVerdict::Refused && $outcome->dto !== null) {
            $this->built[$class][$json] = $outcome->dto;
        }
        if ($mode === GenerationMode::Runtime && $outcome->verdict === PayloadVerdict::Accepted && $outcome->dto !== null) {
            $this->built[$class][$json] = $outcome->dto;
        }

        return match ($outcome->verdict) {
            PayloadVerdict::Crashed => 'crashed: ' . $outcome->detail,
            PayloadVerdict::Refused => $outcome->verdict->name . ' (' . $outcome->stage . ': ' . mb_substr($outcome->detail, 0, 300) . ')',
            default => $outcome->verdict->name,
        };
    }

    /**
     * Whether some object the framework BUILT is refused by its own class's schema as runtime judges it: then
     * the framework's refusal is the generated validation judging faithfully what the building left — keys
     * no built class declares dropped, a union built as the class whose name sorts first — which
     * README.support-matrix documents, rather than a defect of the validation itself.
     */
    private static function builtIsRefusedByItsOwnSchema(object $dto, string $runtimeNamespace, int $depth = 0): bool
    {
        if ($depth > 8) {
            return false;
        }
        if (method_exists($dto, 'toOpenApiValidationPayload')) {
            try {
                $view = self::plainView((fn(): mixed => $this->toOpenApiValidationPayload())->call($dto));
                $runtimeClass = $runtimeNamespace . '\\' . substr(strrchr($dto::class, '\\') ?: $dto::class, 1);
                if (class_exists($runtimeClass) && method_exists($runtimeClass, 'getOpenApiSchema')) {
                    $decoded = json_decode((string)json_encode($view, JSON_PRESERVE_ZERO_FRACTION), false);
                    if ((new DtoValidator())->judgingTheWire()->validate('payload', $decoded, $runtimeClass::getOpenApiSchema()) !== []) {
                        return true;
                    }
                    // An empty array the built object holds is `{}` as much as `[]`: the framework decoded the
                    // two into one value, and written back as `[]` it is no object for the wire's judge — a closed
                    // `oneOf` branch naming a class then fails where the mode, reading `{}`, counts it. Judged
                    // decoded as well, each empty array read as what the schema asks for there (5.3.12).
                    if (self::holdsAnEmptyArray($view) && self::decodedRuntimeKind(class: $runtimeClass, json: (string)json_encode($view, JSON_PRESERVE_ZERO_FRACTION)) === PayloadVerdict::Refused->name) {
                        return true;
                    }
                }
            } catch (Throwable) {
            }
        }
        foreach ((new ReflectionObject($dto))->getProperties() as $property) {
            if (!$property->isInitialized($dto)) {
                continue;
            }
            $stack = [$property->getValue($dto)];
            while ($stack !== []) {
                $value = array_pop($stack);
                if (is_array($value)) {
                    array_push($stack, ...array_values($value));
                } elseif (is_object($value) && !$value instanceof BackedEnum && !$value instanceof DateTimeInterface && self::builtIsRefusedByItsOwnSchema($value, $runtimeNamespace, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function holdsAnEmptyArray(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        if ($value === []) {
            return true;
        }
        foreach ($value as $member) {
            if (self::holdsAnEmptyArray($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the probe's `f` — or its item — is typed as a date beside a number, which yii3's `#[ToDateTime]` reads as
     * a Unix timestamp.
     */
    private static function holdsADateBesideANumber(string $class): bool
    {
        if (!class_exists($class) || !(new ReflectionClass($class))->hasProperty('f')) {
            return false;
        }
        $property = new ReflectionProperty($class, 'f');
        $type = (string)$property->getType() . ' ' . (string)$property->getDocComment();

        return str_contains($type, 'DateTimeImmutable') && (str_contains($type, 'int') || str_contains($type, 'float'));
    }

    /**
     * Whether the class — the probe, or a class it holds, as deep as they nest — has a property typed as a union of
     * two or more classes, or of a class beside another member.
     */
    private static function holdsAUnionOfClasses(string $class, int $depth = 0): bool
    {
        if ($depth > 6 || !class_exists($class)) {
            return false;
        }
        $namespace = substr($class, 0, (int)strrpos($class, '\\'));
        // Any property of the class, or of a class it holds, typed as a union of two or more classes: Symfony builds
        // the member whose name sorts first wherever the union stands (README.support-matrix).
        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            $type = $property->getType();
            $names = $type instanceof ReflectionUnionType
                ? array_map(static fn(ReflectionType $member): string => (string)$member, $type->getTypes())
                : [...($type === null ? [] : [ltrim((string)$type, '?')]), ...(preg_match('/@var\s+\??array<([^>]+)>/', (string)$property->getDocComment(), $match) === 1 ? explode('|', $match[1]) : [])];
            $classes = array_values(array_filter(
                array_map(static fn(string $name): string => str_contains($name, '\\') ? ltrim(trim($name), '?\\') : $namespace . '\\' . ltrim(trim($name), '?'), $names),
                static fn(string $name): bool => class_exists($name) && str_starts_with($name, $namespace . '\\'),
            ));
            // Two classes, or a class beside another member (`ProbeFAnyOf1|array`): the class is built first and
            // what it cannot denormalize is reported, not handed to the member beside it.
            $members = array_values(array_filter(array_map('trim', $names), static fn(string $name): bool => !in_array($name, ['null', 'mixed', ''], true)));
            if (count($classes) >= 2 || ($classes !== [] && count($members) >= 2)) {
                return true;
            }
            foreach ($classes as $held) {
                if ($held !== $class && self::holdsAUnionOfClasses($held, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the probe's `f` holds the class Symfony's serializer tries first of a union of two or more classes —
     * the one whose fully-qualified name sorts first (README.support-matrix) — at the top or as a list item.
     */
    private static function builtAsTheFirstSortedMember(object $probe): bool
    {
        $property = (new ReflectionObject($probe))->hasProperty('f') ? new ReflectionProperty($probe, 'f') : null;
        $type = $property?->getType();
        $value = $property !== null && $property->isInitialized($probe) ? $property->getValue($probe) : null;
        if (is_array($value) && $value !== [] && array_is_list($value)) {
            // A list: its items' union is named in the docblock (`@var array<A|B>`).
            preg_match('/@var\s+\??array<([^>]+)>/', (string)$property?->getDocComment(), $match);
            $members = array_map(static fn(string $name): string => ltrim($name, '\\'), explode('|', $match[1] ?? ''));
            $namespace = substr($probe::class, 0, (int)strrpos($probe::class, '\\'));
            $classes = array_values(array_filter(
                array_map(static fn(string $name): string => str_contains($name, '\\') ? $name : $namespace . '\\' . $name, $members),
                static fn(string $name): bool => class_exists($name),
            ));
            $value = $value[0];
        } else {
            $classes = $type instanceof ReflectionUnionType
                ? array_values(array_filter(array_map(static fn(ReflectionType $member): string => (string)$member, $type->getTypes()), static fn(string $name): bool => class_exists($name)))
                : [];
        }
        if (count($classes) < 2 || !is_object($value)) {
            return false;
        }
        sort($classes);

        return $value::class === $classes[0];
    }

    /**
     * What a built probe holds, as JSON data: its own payload view, or `{"f": …}` read off its getter.
     */
    private static function builtView(object $dto): mixed
    {
        try {
            if (method_exists($dto, 'toOpenApiValidationPayload')) {
                return self::plainView((fn(): mixed => $this->toOpenApiValidationPayload())->call($dto));
            }
            if (method_exists($dto, 'getF')) {
                $f = $dto->getF();

                return ['f' => is_object($f) ? self::builtView($f) : self::plainView($f)];
            }
        } catch (Throwable) {
        }

        return null;
    }

    /**
     * JSON data with every object's keys sorted, to compare two readings of one value.
     */
    private static function canonical(mixed $value): string
    {
        $sorted = static function (mixed $node) use (&$sorted): mixed {
            if (!is_array($node)) {
                return $node;
            }
            if (!array_is_list($node)) {
                ksort($node);
            }

            return array_map($sorted, $node);
        };

        return (string)json_encode($sorted(json_decode((string)json_encode($value), true)));
    }

    /**
     * The short names of the generated classes a built DTO holds, at any depth, sorted.
     *
     * @return list<string>
     */
    private static function builtClasses(?object $dto): array
    {
        $names = [];
        $stack = $dto === null ? [] : [$dto];
        $seen = 0;
        while ($stack !== [] && $seen++ < 200) {
            $value = array_pop($stack);
            if (is_array($value)) {
                array_push($stack, ...array_values($value));
                continue;
            }
            if (!is_object($value) || $value instanceof BackedEnum || $value instanceof DateTimeInterface || $value instanceof stdClass) {
                continue;
            }
            $names[] = substr(strrchr($value::class, '\\') ?: $value::class, 1);
            foreach ((new ReflectionObject($value))->getProperties() as $property) {
                if ($property->isInitialized($value)) {
                    $stack[] = $property->getValue($value);
                }
            }
        }
        sort($names);

        return array_values(array_unique($names));
    }

    /**
     * A payload view with the generated objects it holds — what an `x-php-instanceof` check reads — written
     * out as their own views, so that runtime can judge it as JSON.
     */
    private static function plainView(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::plainView(...), $value);
        }
        if (is_object($value) && method_exists($value, 'toOpenApiValidationPayload')) {
            return self::plainView((fn(): mixed => $this->toOpenApiValidationPayload())->call($value));
        }

        return $value;
    }

    /**
     * Runtime's verdict on the body handed over already decoded, as `json_decode($json, true)` leaves it: `[]` and
     * `{}` one empty array, read as whichever the schema asks for there.
     */
    private static function decodedRuntimeKind(string $class, string $json, bool $keepObjects = false): string
    {
        try {
            (new DtoDeserializer())->deserializeValue(data: $keepObjects ? self::withEmptyObjectsKept(json_decode($json)) : json_decode($json, true), type: $class);
        } catch (RuntimeException) {
            return PayloadVerdict::Refused->name;
        } catch (Throwable $crash) {
            return 'crashed: ' . $crash->getMessage();
        }

        return PayloadVerdict::Accepted->name;
    }

    /**
     * A body decoded to arrays, each empty JSON object kept an `stdClass`: what the Laravel modes know of it.
     */
    private static function withEmptyObjectsKept(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);

            return $properties === [] ? $value : array_map(self::withEmptyObjectsKept(...), $properties);
        }

        return is_array($value) ? array_map(self::withEmptyObjectsKept(...), $value) : $value;
    }

    /**
     * A verdict without its detail: `Refused`, `Accepted`, or a crash as itself.
     */
    private static function kind(string $verdict): string
    {
        return str_starts_with($verdict, PayloadVerdict::Refused->name) ? PayloadVerdict::Refused->name : $verdict;
    }

    /**
     * Each schema as a property (`Probe<i>.f`) and as a list item (`ProbeItem<i>.f[]`), in one document per mode;
     * where that fails, each schema alone. The namespace each schema generated in, by index.
     *
     * @param array<int, array<string, mixed>> $schemas
     * @return array<int, string>
     */
    private function generateBisecting(GenerationMode $mode, array $schemas, string $key): array
    {
        $namespace = $this->namespaceFor($mode, 'fcs-' . $key);
        try {
            $this->generate(spec: self::document($schemas), namespace: $namespace, mode: $mode->value);

            return array_fill_keys(array_keys($schemas), $namespace);
        } catch (Throwable) {
        }
        $generated = [];
        foreach ($schemas as $index => $schema) {
            $alone = $this->namespaceFor($mode, 'fcs-' . $key . '-' . $index);
            try {
                $this->generate(spec: self::document([$index => $schema]), namespace: $alone, mode: $mode->value);
                $generated[$index] = $alone;
            } catch (Throwable) {
            }
        }

        return $generated;
    }

    /**
     * @param array<int, array<string, mixed>> $schemas
     * @return array<string, mixed>
     */
    private static function document(array $schemas): array
    {
        $components = self::helperComponents();
        $paths = [];
        foreach ($schemas as $index => $schema) {
            $components['Probe' . $index] = ['type' => 'object', 'properties' => ['f' => self::withSelfNamed(node: $schema, name: 'Probe' . $index)]];
            $components['ProbeItem' . $index] = ['type' => 'object', 'properties' => ['f' => ['type' => 'array', 'items' => self::withSelfNamed(node: $schema, name: 'ProbeItem' . $index)]]];
            // Request bodies, so that symfony and yii3 write `validateOpenApiBody()` for them.
            foreach (['Probe', 'ProbeItem'] as $probe) {
                $paths['/api/test/' . strtolower($probe) . $index] = ['post' => [
                    'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => self::REF_PREFIX . $probe . $index]]]],
                    'responses' => ['204' => ['description' => 'none']],
                ]];
            }
        }

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => $paths,
            'components' => ['schemas' => $components],
        ];
    }

    /**
     * The schema with each reference to {@see SELF_REFERENCE} naming the probe class that holds it: recursion
     * through the probe's own `f`.
     */
    private static function withSelfNamed(mixed $node, string $name): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (($node['$ref'] ?? null) === self::SELF_REFERENCE) {
            return ['$ref' => self::REF_PREFIX . $name] + $node;
        }

        return array_map(static fn(mixed $value): mixed => self::withSelfNamed(node: $value, name: $name), $node);
    }
}
