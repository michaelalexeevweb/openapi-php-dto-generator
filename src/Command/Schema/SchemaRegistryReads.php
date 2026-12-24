<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

/**
 * What rendering asks of the schema registry ({@see SchemaRegistry}): the class a `$ref` names and the
 * definitions the document wrote, and nothing the registry could be changed by. Render-time code (`Emit/`,
 * `Mode/`) takes this, the registered classes through `SchemaRegistryView` (5.4.0).
 *
 * A reference to a class the registry lacks is kept for the report that ends the run
 * (`SchemaRegistry::assertEveryLocalReferenceResolved()`): a diagnostic, not a class registered.
 *
 * @internal
 */
interface SchemaRegistryReads
{
    public function schemaRefToClassName(string $ref, ?string $currentSourceFile = null): string;

    /**
     * @return array<string, mixed>|null
     */
    public function arrayAliasDefinition(string $ref): ?array;

    /**
     * @param array<array-key, mixed> $schema
     */
    public function tagEnum(array $schema, string $tag): mixed;

    /**
     * @return array<string, mixed>|null
     */
    public function localComponentDefinition(string $ref): ?array;

    /**
     * @param array<string, mixed> $schema
     */
    public function isScalarAliasSchema(array $schema): bool;

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function objectReferencesWithTheirSiblings(array $schema, int $depth = 0): array;

    /**
     * @return array<string, mixed>|null
     */
    public function scalarAliasDefinition(string $ref, ?string $currentSourceFile = null): ?array;
}
