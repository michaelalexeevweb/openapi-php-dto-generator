<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use Closure;

/**
 * How large the components of a document become once the generator reads their compositions (5.3.14).
 *
 * The generator reads a component a composition names INTO the schema that names it — its properties merged
 * into an `allOf`, its checks into a union, a condition into `if`/`then`/`else` — and several of its walks do
 * it again for every place a component is reached. `S0: allOf [S1, S1]`, `S1: allOf [S2, S2]`, … is 2^N
 * readings of the last one: 1.8 KB of document held the generator for hours, a `oneOf` of the same shape ran it
 * out of memory. Counted here first, once per component, a document whose compositions read more schema
 * nodes than the budget allows stops generation before anything is read.
 *
 * A `$ref` as a property, an item, a map value or an `allOf` of that one reference alone names a class and is
 * read once, however many places name it. Everything else a reference reaches is read where it stands:
 *
 * - a reference in any spelling — `#/components/schemas/X`, the file's own name before it (`spec.yaml#/…`),
 *   another file, a pointer deeper into a component — is counted as the component (or the place) it reaches;
 * - the applicators no class is written for (`patternProperties`, `propertyNames`, `dependentSchemas`,
 *   `contains`, `prefixItems`, `unevaluatedItems`, `not`, `if`/`then`/`else`) are inlined into the class's
 *   checks, and so are the `items` and `additionalProperties` below them;
 * - the run as a whole is held to {@see DOCUMENT_BUDGET}, every file it reads together: forty one-line
 *   components each naming the same deep diamond fit the budget of one component each.
 *
 * @internal
 */
final class CompositionSize
{
    /**
     * The schema nodes one component may read through its compositions. The largest component of the demo
     * corpus reads 65; a diamond of compositions 12 deep reads about 30 000.
     */
    public const int BUDGET = 20_000;

    /**
     * The schema nodes all the components of a run may read together, every file it reads included — or
     * {@see READS_PER_NODE} times the nodes its components are written in, when that is more: a document of
     * two thousand classes reads more than one of forty, and is that much larger too. The demo corpus reads
     * 601 nodes for its 102 classes, about one per node written.
     */
    public const int DOCUMENT_BUDGET = 40_000;

    /** How many schema nodes a run may read for each one its components are written in. */
    public const int READS_PER_NODE = 20;

    private const array MEMBER_LISTS = ['allOf', 'anyOf', 'oneOf'];

    /** Applicators of one schema that no class is written for: their schema is inlined into the checks. */
    private const array INLINED_SCHEMAS = ['not', 'if', 'then', 'else', 'propertyNames', 'contains', 'unevaluatedItems'];

    /** The same, with a map or a list of schemas. */
    private const array INLINED_SCHEMA_GROUPS = ['patternProperties', 'dependentSchemas', 'prefixItems'];

    /** Containers whose value names a class at a class's top, and is inlined below an inlined applicator. */
    private const array CONTAINERS = ['items', 'additionalProperties', 'unevaluatedProperties'];

    /** Keys whose value is a map of schemas by a name the document chose. */
    private const array SCHEMA_MAPS = ['properties', '$defs', 'definitions'];

    /** What may stand beside a `$ref` that only names its target. */
    private const array NAMING_KEYS = ['$ref', 'description', 'summary', 'title', 'nullable', 'readOnly', 'writeOnly', 'deprecated', 'example', 'examples', 'default'];

    /** Keys whose value is data, not schema. */
    private const array DATA_KEYWORDS = ['example', 'examples', 'default', 'enum', 'const'];

    /** @var array<string, int> by target key, and whether it was read inlined */
    private array $sizes = [];

    /** @var array<string, true> */
    private array $inProgress = [];

    /** @var array<string, true> the components counted towards {@see DOCUMENT_BUDGET} */
    private array $counted = [];

    private int $documentSize = 0;

    /** The schema nodes the components of the files counted so far are written in. */
    private int $writtenSize = 0;

    /** @var array<string, true> */
    private array $countedFiles = [];

    /**
     * @param Closure(string, string): ?array{key: string, file: string, node: mixed, namesClass: bool} $resolve
     *        where a `$ref` read in a file leads: the place's key (its file and pointer), the file it is in,
     *        the schema there, and whether the reference names a component (and so, alone, a class)
     */
    public function __construct(
        private readonly Closure $resolve,
    ) {
    }

    /**
     * The first component of `$schemas` (the components of `$file`) whose compositions read more than
     * {@see BUDGET} nodes, or that takes the run past {@see DOCUMENT_BUDGET}; null when all fit.
     *
     * @param array<array-key, mixed> $schemas
     * @return array{component: string, documentWide: bool}|null
     */
    public function overBudget(string $file, array $schemas): ?array
    {
        if (!array_key_exists($file, $this->countedFiles)) {
            $this->countedFiles[$file] = true;
            $this->writtenSize += self::writtenSize($schemas);
        }
        $documentBudget = max(self::DOCUMENT_BUDGET, self::READS_PER_NODE * $this->writtenSize);
        foreach ($schemas as $name => $schema) {
            $name = (string)$name;
            $key = $file . '#/components/schemas/' . strtr($name, ['~' => '~0', '/' => '~1']);
            $size = $this->sizeOf(key: $key, file: $file, node: $schema, inlined: false);
            if ($size > self::BUDGET) {
                return ['component' => $name, 'documentWide' => false];
            }
            if (array_key_exists($key, $this->counted)) {
                continue;
            }
            $this->counted[$key] = true;
            $this->documentSize += $size;
            if ($this->documentSize > $documentBudget) {
                return ['component' => $name, 'documentWide' => true];
            }
        }

        return null;
    }

    /**
     * The array nodes a value is written in.
     */
    private static function writtenSize(mixed $node): int
    {
        if (!is_array($node)) {
            return 0;
        }
        $size = 1;
        foreach ($node as $value) {
            $size += self::writtenSize($value);
        }

        return $size;
    }

    /**
     * @param bool $inlined whether the place is read into a check, where every container below it is read too
     */
    private function sizeOf(string $key, string $file, mixed $node, bool $inlined): int
    {
        $memo = $key . ($inlined ? ' inlined' : '');
        if (array_key_exists($memo, $this->sizes)) {
            return $this->sizes[$memo];
        }
        // A cycle is read once: the generator folds it.
        if (array_key_exists($memo, $this->inProgress)) {
            return 1;
        }
        $this->inProgress[$memo] = true;
        // A component that only names another is that other.
        $size = $this->nodeSize(node: $node, file: $file, merged: true, inlined: $inlined);
        $this->inProgress = array_diff_key($this->inProgress, [$memo => true]);

        return $this->sizes[$memo] = $size;
    }

    /**
     * @param bool $merged whether a reference here is read into the schema that holds it: a composition's
     *                     member, a component that only names another, a `$ref` with keywords beside it
     * @param bool $inlined whether the node is inlined into a check (see {@see sizeOf()})
     */
    private function nodeSize(mixed $node, string $file, bool $merged, bool $inlined): int
    {
        if (!is_array($node)) {
            return 1;
        }
        $size = 1 + $this->referenceSize(node: $node, file: $file, merged: $merged, inlined: $inlined);
        foreach ($node as $keyword => $value) {
            $keyword = (string)$keyword;
            if (!is_array($value) || in_array($keyword, self::DATA_KEYWORDS, true) || str_starts_with($keyword, 'x-')) {
                continue;
            }
            $size += match (true) {
                // `allOf: [{$ref: X}]` alone names X, as a `$ref` does.
                in_array($keyword, self::MEMBER_LISTS, true) => $this->membersSize(members: $value, file: $file, merged: $keyword !== 'allOf' || count($value) > 1, inlined: $inlined),
                in_array($keyword, self::INLINED_SCHEMAS, true) => $this->nodeSize(node: $value, file: $file, merged: true, inlined: true),
                in_array($keyword, self::INLINED_SCHEMA_GROUPS, true) => $this->membersSize(members: $value, file: $file, merged: true, inlined: true),
                in_array($keyword, self::CONTAINERS, true) => $this->nodeSize(node: $value, file: $file, merged: $inlined, inlined: $inlined),
                in_array($keyword, self::SCHEMA_MAPS, true) => $this->membersSize(members: $value, file: $file, merged: false, inlined: $inlined),
                default => $this->nodeSize(node: $value, file: $file, merged: false, inlined: $inlined),
            };
            if ($size > self::BUDGET) {
                return $size;
            }
        }

        return $size;
    }

    /**
     * What the node's `$ref` reads: its target where it is read into the node — merged, or a pointer that
     * names no component — and nothing where it only names a class.
     *
     * @param array<array-key, mixed> $node
     */
    private function referenceSize(array $node, string $file, bool $merged, bool $inlined): int
    {
        $ref = $node['$ref'] ?? null;
        if (!is_string($ref)) {
            return 0;
        }
        $target = ($this->resolve)($ref, $file);
        if ($target === null) {
            return 0;
        }
        $names = $target['namesClass'] && !$merged && array_diff(array_keys($node), self::NAMING_KEYS) === [];

        return $names ? 0 : $this->sizeOf(key: $target['key'], file: $target['file'], node: $target['node'], inlined: $inlined);
    }

    /**
     * @param array<array-key, mixed> $members
     */
    private function membersSize(array $members, string $file, bool $merged, bool $inlined): int
    {
        $size = 0;
        foreach ($members as $member) {
            $size += $this->nodeSize(node: $member, file: $file, merged: $merged, inlined: $inlined);
            if ($size > self::BUDGET) {
                break;
            }
        }

        return $size;
    }
}
