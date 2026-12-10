<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

/**
 * The wire schema of a hand-written test DTO, read off the rules it declares — what the generator writes
 * as `getOpenApiSchema()` since 5.0, where the runtime services judge a class by that schema alone and
 * refuse one that declares rules without it.
 *
 * Each property's rules (`getConstraints()`) under the name the request carries it by (`getAliases()`),
 * beside the object's own (`getObjectConstraints()`). `required` is left out on purpose: a missing
 * property is still refused by building, in the words these tests were written against.
 */
trait JudgedByItsOwnRules
{
    /**
     * @return array<string, mixed>
     */
    public static function getOpenApiSchema(): array
    {
        $aliases = method_exists(static::class, 'getAliases') ? static::getAliases() : [];
        $properties = [];
        foreach (method_exists(static::class, 'getConstraints') ? static::getConstraints() : [] as $name => $rules) {
            $properties[is_array($aliases) && is_string($aliases[$name] ?? null) ? $aliases[$name] : $name] = $rules;
        }
        $schema = ['type' => 'object'];
        if ($properties !== []) {
            $schema['properties'] = $properties;
        }
        $objectRules = method_exists(static::class, 'getObjectConstraints') ? static::getObjectConstraints() : [];

        return $schema + (is_array($objectRules) ? $objectRules : []);
    }
}
