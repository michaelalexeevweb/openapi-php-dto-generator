<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;

/**
 * What a yii3 property's PHP type holds, asked of the type string the emitter writes: a generated class,
 * a union interface, a list of what, a wire boolean, the enum or class member of a union. The emitter,
 * `Yii3NativeRules` and `Yii3InterpreterSchema` all read a type this way.
 *
 * Asks nothing back: it reads the run's services and keeps no state. Made with `Yii3Emitter`.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class Yii3HeldTypes
{
    public function __construct(
        private readonly SchemaRegistryView $view,
        private readonly InheritanceModel $inheritance,
        private readonly UnionModel $unions,
        private readonly DtoParts $parts,
    ) {
    }

    /**
     * The members of a PHP type, `null` left out: `?DateTimeImmutable|int` is `DateTimeImmutable`, `int`.
     *
     * @return array<int, string>
     */
    public function typeMembers(string $type): array
    {
        return array_values(array_filter(
            array: explode('|', ltrim($type, '?')),
            callback: static fn(string $member): bool => $member !== 'null' && $member !== '',
        ));
    }

    /**
     * Every generated class that implements the union interface `$interface`, as its own class
     * declaration works it out — by the parent `analyzeSchema()` gives it.
     *
     * @return array<int, string>
     */
    public function classesImplementing(string $interface): array
    {
        $implementing = [];
        foreach (array_keys($this->view->dtoSchemas()) as $className) {
            if (in_array($interface, $this->parts->implementedUnionInterfaces($className, $this->parts->allOfParentOf($className)), true)) {
                $implementing[] = $className;
            }
        }

        return $implementing;
    }

    /**
     * A boolean parameter: a query, path, header or cookie value, so a STRING, and OpenAPI writes it
     * `true` / `false`. The hydrator casts to `bool` with `(bool)`, which made `?force=false` true — and
     * `BooleanValue` takes only `"1"` and `"0"`. Such a property is declared `bool|string|array`, which the
     * cast leaves alone; the getter and the validation payload read the string as the boolean it names,
     * and a list (`?flag[]=true`) stays one, for the check to refuse.
     *
     * @param SchemaProperty $property
     */
    public function isWireBoolean(array $property): bool
    {
        return ltrim($property['type'], '?') === 'bool'
            && (($property['inQuery'] ?? false) === true
                || ($property['inPath'] ?? false) === true
                || ($property['inHeader'] ?? false) === true
                || ($property['inCookie'] ?? false) === true);
    }

    /**
     * The item class of a list property, read from the generic in its TYPE (`array<Tag>`) — the
     * constraints array carries the items SCHEMA, which never names the generated class.
     *
     * @param SchemaProperty $property
     */
    public function arrayItemType(array $property): ?string
    {
        return $this->listItemTypeOf($property['type']);
    }

    /**
     * `arrayItemType()` for a bare type string.
     */
    public function listItemTypeOf(string $type): ?string
    {
        $type = ltrim($type, '?');
        if (!str_starts_with($type, 'array<') || !str_ends_with($type, '>')) {
            return null;
        }

        $item = substr($type, 6, -1);

        // A map (`array<string, V>`) has no single item class to nest into.
        return $item === '' || str_contains($item, ',') ? null : ltrim($item, '\\');
    }

    /**
     * Whether a union holds two or more generated classes — `Olive|Teal`, `ProbeBison|Teal|null` — the
     * shape an inline undiscriminated `oneOf` / `anyOf` of objects is typed with.
     */
    public function isUnionOfClasses(string $phpType): bool
    {
        $classes = 0;
        foreach ($this->unions->unionMembersBesideNull($phpType) as $member) {
            $short = PhpEmission::shortClassName($member);
            if (array_key_exists($short, $this->view->dtoSchemas()) && !array_key_exists($short, $this->view->enumSchemas()) && !$this->isUnionInterface($short)) {
                $classes++;
            }
        }

        return $classes >= 2;
    }

    /**
     * Whether a union holds a generated class beside a `bool` member — `Olive|bool`.
     */
    public function unionClassBesideBool(string $phpType): bool
    {
        return $this->parts->unionClassBesideScalars($phpType) !== null
            && in_array('bool', $this->unions->unionMembersBesideNull($phpType), true);
    }

    /**
     * The generated enum in a union with builtin members (`Scope|string|int`), or null. A union of
     * several enums is left alone: a value may name a case of more than one.
     */
    public function unionEnumMember(string $type): ?string
    {
        if (str_contains($type, '<') || !str_contains($type, '|')) {
            return null;
        }
        $enums = [];
        $hasScalar = false;
        foreach (explode('|', ltrim($type, '?')) as $member) {
            $member = ltrim($member, '\\');
            if (array_key_exists($member, $this->view->enumSchemas())) {
                $enums[] = $member;
            } elseif (in_array($member, ['string', 'int', 'float', 'bool'], true)) {
                $hasScalar = true;
            }
        }

        return $hasScalar && count($enums) === 1 ? $enums[0] : null;
    }

    /**
     * Whether a type names an interface this mode emits for a union: a `oneOf`/`anyOf` schema, or an
     * `allOf` discriminated base.
     */
    public function isUnionInterface(string $type): bool
    {
        $className = ltrim($type, '?\\');
        foreach ($this->view->unionInterfacesByClass() as $interfaces) {
            if (in_array($className, $interfaces, true)) {
                return true;
            }
        }

        // A DISCRIMINATED oneOf is not in that map — its members are linked through the discriminator —
        // yet it is rendered as an interface all the same, and a property typed by it was never filled.
        return $this->inheritance->isOneOfDiscriminatorBase($className) || $this->parts->isAllOfDiscriminatorBase($className);
    }

    public function isGeneratedDtoType(string $type): bool
    {
        return array_key_exists(ltrim($type, '\\'), $this->view->dtoSchemas());
    }
}
