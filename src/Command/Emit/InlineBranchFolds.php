<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;

/**
 * The union branches of a class's interpreter constraints that are a class of their own, written in place, each
 * written once in the class file (`OPENAPI_RECURSIVE_SCHEMAS`) and pointed at (`x-openapi-recurse`) where it stood.
 *
 * Spelled out, each class of `{p: {oneOf: [{type: object, properties: {p: …}}, string]}}` nested N deep wrote the
 * whole tail below it again, in every framework mode: N^3 bytes (5.4.0). The stored entry is the branch exactly as
 * it was, its own such branches pointed at in turn, so the walk — which puts the entry in place of the marker at its
 * single entry point — judges what it judged. The marker keeps the branch's keywords that hold no subschema
 * (`type`, `nullable`, `required`, …): what the walk reads of a branch before entering it reads the same.
 *
 * Which branches: those the registry records for each property (`SchemaRegistryView::inlineUnionBranchClasses()`)
 * that hold such a branch below them in turn — the head of a tail; a branch that ends the chain stays in place.
 *
 * @internal
 */
final readonly class InlineBranchFolds
{
    /** The keywords whose value is a subschema, or a list or map of them: what the stored entry alone holds. */
    public const array SUBSCHEMA_KEYWORDS = [
        'properties', 'patternProperties', 'additionalProperties', 'unevaluatedProperties', 'propertyNames', 'dependentSchemas',
        'items', 'prefixItems', 'unevaluatedItems', 'contains', 'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else',
        'x-php-raw-object', '$defs',
    ];

    /** How deep a chain of such branches is followed: as deep as the walk itself goes. */
    private const int MAX_DEPTH = 64;

    public function __construct(
        private SchemaRegistryView $view,
    ) {
    }

    /**
     * The properties' schemas with every inline class branch pointed at its entry, and the entries, by key.
     *
     * @param array<array-key, mixed> $properties OpenAPI name => the schema the interpreter judges it by
     * @param array<string, mixed> $entries the entries already in the class file, which a new key must not take
     * @return array{properties: array<array-key, mixed>, entries: array<string, mixed>}
     */
    public function factored(string $ownerClass, array $properties, array $entries = []): array
    {
        $state = new InlineBranchFoldState($entries);
        $factored = $this->factoredProperties(ownerClass: $ownerClass, properties: $properties, state: $state, depth: 0);

        return ['properties' => $factored, 'entries' => array_diff_key($state->entries, $entries)];
    }

    /**
     * @param array<array-key, mixed> $properties
     * @return array<array-key, mixed>
     */
    private function factoredProperties(string $ownerClass, array $properties, InlineBranchFoldState $state, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return $properties;
        }
        foreach ($this->view->inlineUnionBranchClasses()[$ownerClass] ?? [] as $name => $byKeyword) {
            $schema = $properties[$name] ?? null;
            if (!is_array($schema)) {
                continue;
            }
            foreach ($byKeyword as $unionKey => $classes) {
                $branches = $schema[$unionKey] ?? null;
                if (!is_array($branches) || !array_is_list($branches)) {
                    continue;
                }
                foreach ($classes as $index => $branchClass) {
                    $branch = $branches[$index] ?? null;
                    // A branch with no such branch below it repeats nothing: it stays where it is.
                    if (
                        !is_array($branch) || array_key_exists('x-openapi-recurse', $branch) || array_key_exists('x-php-instanceof', $branch)
                        || !is_array($branch['properties'] ?? null) || !$this->holdsInlineClassBranch(ownerClass: $branchClass, properties: $branch['properties'])
                    ) {
                        continue;
                    }
                    $branch['properties'] = $this->factoredProperties(ownerClass: $branchClass, properties: $branch['properties'], state: $state, depth: $depth + 1);
                    $key = $state->keyFor(className: $branchClass, entry: $branch);
                    $branches[$index] = ['x-openapi-recurse' => $key, ...array_diff_key($branch, array_flip(self::SUBSCHEMA_KEYWORDS))];
                }
                $schema[$unionKey] = $branches;
            }
            $properties[$name] = $schema;
        }

        return $properties;
    }

    /**
     * Whether a property of the class holds an inline class branch of its own: what makes the branch the class is
     * the head of a tail that every class above it would spell out again.
     *
     * @param array<array-key, mixed> $properties
     */
    private function holdsInlineClassBranch(string $ownerClass, array $properties): bool
    {
        foreach ($this->view->inlineUnionBranchClasses()[$ownerClass] ?? [] as $name => $byKeyword) {
            foreach ($byKeyword as $unionKey => $classes) {
                foreach (array_keys($classes) as $index) {
                    $schema = $properties[$name] ?? null;
                    if (is_array($schema) && is_array($schema[$unionKey] ?? null) && is_array($schema[$unionKey][$index] ?? null)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
