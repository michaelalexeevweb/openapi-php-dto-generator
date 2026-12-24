<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;

/**
 * Which subschemas of a run's interpreter schemas a class holds as folds of its own, and which it reads off a
 * class below it (`SharedSchemaFolds`, 5.4.0).
 *
 * Every class spelled out the whole tail of inline classes nested below it, and stored a fold for each of them:
 * a chain of inline objects N deep wrote N^2 bytes. Now a large class holds each large subschema of its own as a
 * fold, and a class above it points at that fold instead of restating it (`x-openapi-fold-of`).
 *
 * Two rules keep a class file what its own schema makes it, whatever run writes it:
 *
 *  - a class points only at a class it depends on already — one its code names, directly or through others,
 *    and that does not depend on it in turn — so `--only` and `--exclude` see no new need, and a cycle of
 *    classes never points around itself;
 *  - what a class holds is decided by its own schema and those of the classes below it alone, never by what
 *    points at it: a second document's run, a mask run or a class asked for again writes the same bytes, and
 *    nothing pointing at it can dangle. Two unrelated classes holding the same subschema each keep it.
 *
 * Nothing the walk reads changes. A marker keeps the keywords of the node it replaces that hold no subschema
 * (`type`, `nullable`, `required`, `x-php-around-dto`, …), and the walk lays the stored node under them at its
 * single entry point. Inside a fold, which another class's walk may enter, every marker names the class holding
 * its fold; in the class's own schemas one naming no class is read off the class itself, as before.
 *
 * @internal
 */
final class SharedSchemaFoldPass
{
    private const string MARKER = 'x-openapi-recurse';

    private const string HELD_BY = ConstraintExtractor::FOLD_HELD_BY;

    /** Marks a holder this pass wrote: it goes again where the class's own schemas read their own fold. */
    private const string NAMED_HERE = "\0named-here";

    /**
     * How large a subschema is, serialized, before it is held as a fold of its own: large enough that the
     * walk's one extra lookup to read it costs nothing beside walking it, small enough that each class of a
     * nested chain restates the one below it only up to the first fold it can point at — about 25 markers.
     */
    private const int HELD_FROM_BYTES = 2048;

    /**
     * How large, serialized, the folds of a class with no large subschema may be together for it to be written
     * as rendered: those of a small recursive schema, which its walk reads in place. A class above that holds
     * the folds of the classes below it, the part that grows with the nesting depth.
     */
    private const int KEPT_AS_RENDERED_BYTES = 4096;

    /** The keywords below which a subschema may stand as a marker: those the walk enters through its entry point. */
    private const array HELD_BELOW = [
        'properties', 'patternProperties', 'dependentSchemas', 'items', 'prefixItems', 'additionalProperties',
        'unevaluatedProperties', 'unevaluatedItems', 'propertyNames', 'contains', 'not', 'if', 'then', 'else',
        'allOf', 'anyOf', 'oneOf',
    ];

    /** A node carrying one of these is read in place by the union around it: it stays where it is. */
    private const array READ_IN_PLACE = ['x-php-instanceof', 'x-php-checked-by-class', self::MARKER];

    /**
     * The classes taking part: every recorded class whose every marker names a fold some class holds.
     *
     * @var array<string, array{envelope: bool, constraints: array<array-key, mixed>, folds: array<array-key, mixed>}>
     */
    private array $active = [];

    /**
     * The equivalence class of each fold, by class and key: the same schema, its markers pointing at folds of
     * the same class.
     *
     * @var array<string, array<string, string>>
     */
    private array $foldClass = [];

    /**
     * What each class written holds for the classes above it: its folds by the hash of their node, and by
     * equivalence class.
     *
     * @var array<string, array{nodes: array<string, string>, folds: array<string, string>}>
     */
    private array $offers = [];

    /**
     * Every recorded class's schema and folds as they are written.
     *
     * @var array<string, array{constraints: array<array-key, mixed>, folds: array<array-key, mixed>}>
     */
    private array $resolved = [];

    /**
     * @param array<string, array{envelope: bool, constraints: array<array-key, mixed>, folds: array<array-key, mixed>}> $blocks
     * @param array<string, list<string>> $references the classes each generated class's code names, by class:
     *                                                the type graph the pass may point along
     * @param array<string, array<string, true>> $readByCode the folds each class's code names, by key
     */
    public function __construct(
        private readonly array $blocks,
        private readonly array $references,
        private readonly array $readByCode = [],
    ) {
    }

    /**
     * Every recorded class's schema and folds as they are written.
     *
     * @return array<string, array{constraints: array<array-key, mixed>, folds: array<array-key, mixed>}>
     */
    public function resolved(): array
    {
        foreach ($this->blocks as $className => $block) {
            $this->resolved[$className] = ['constraints' => $block['constraints'], 'folds' => $block['folds']];
            if (!self::pointsAtFoldsElsewhereUnheld($block)) {
                $this->active[$className] = $block;
            }
        }
        if ($this->active === []) {
            return $this->resolved;
        }
        $this->classifyFolds();
        $below = $this->classesBelow();
        $order = array_keys($this->active);
        sort($order);
        foreach ($order as $className) {
            $this->write(className: $className, below: $below);
        }

        return $this->resolved;
    }

    /**
     * Whether a marker of the class names a fold of its own it does not hold: read off whichever class walks it,
     * such a marker cannot move, nor can anything around it.
     *
     * @param array{envelope: bool, constraints: array<array-key, mixed>, folds: array<array-key, mixed>} $block
     */
    private static function pointsAtFoldsElsewhereUnheld(array $block): bool
    {
        $trees = array_values(self::rootsOf($block));
        foreach ($block['folds'] as $fold) {
            if (!is_array($fold)) {
                return true;
            }
            $trees[] = $fold;
        }
        foreach ($trees as $tree) {
            foreach (self::markersIn($tree) as $marker) {
                if (!array_key_exists(self::HELD_BY, $marker) && !array_key_exists((string)$marker[self::MARKER], $block['folds'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * For each class taking part, the classes taking part it may point at: those its code reaches, directly or
     * through other classes, that do not reach it back. Sorted, so a tie between two of them is broken alike in
     * every run.
     *
     * @return array<string, list<string>>
     */
    private function classesBelow(): array
    {
        // The code's own references, and the classes its constants name (`x-php-instanceof`, …): written into
        // the class file with them.
        $references = $this->references;
        foreach ($this->blocks as $className => $block) {
            $named = [];
            array_walk_recursive($block, function (mixed $value) use (&$named): void {
                if (is_string($value) && array_key_exists(ltrim($value, '\\'), $this->references)) {
                    $named[] = ltrim($value, '\\');
                }
            });
            $references[$className] = [...$references[$className] ?? [], ...$named];
        }
        $reach = [];
        foreach (array_keys($this->active) as $className) {
            $seen = [];
            $pending = $references[$className];
            while ($pending !== []) {
                $next = array_pop($pending);
                if (array_key_exists($next, $seen)) {
                    continue;
                }
                $seen[$next] = true;
                foreach ($references[$next] ?? [] as $further) {
                    $pending[] = $further;
                }
            }
            $reach[$className] = $seen;
        }
        $below = [];
        foreach ($reach as $className => $reached) {
            $classes = [];
            foreach (array_keys($reached) as $reachedClass) {
                if ($reachedClass !== $className && array_key_exists($reachedClass, $this->active) && !array_key_exists($className, $reach[$reachedClass] ?? [])) {
                    $classes[] = $reachedClass;
                }
            }
            sort($classes);
            $below[$className] = $classes;
        }

        return $below;
    }

    /**
     * Writes a class, the classes below it first: what they hold is what it may point at.
     *
     * @param array<string, list<string>> $below
     */
    private function write(string $className, array $below): void
    {
        if (array_key_exists($className, $this->offers)) {
            return;
        }
        $this->offers[$className] = ['nodes' => [], 'folds' => []];
        foreach ($below[$className] as $lower) {
            $this->write(className: $lower, below: $below);
        }
        $block = $this->active[$className];
        if (!$this->growsWithNesting(className: $className, block: $block)) {
            return;
        }

        $writing = new SharedSchemaFoldWriting(className: $className, ownKeys: $this->ownKeys($className));
        foreach ($below[$className] as $lower) {
            $writing->offeredBelow(holder: $lower, nodes: $this->offers[$lower]['nodes'], folds: $this->offers[$lower]['folds']);
        }
        $roots = [];
        foreach (self::rootsOf($block) as $slot => $root) {
            $written = $this->visit(node: $root, writing: $writing, className: $className, mayBeHeld: false)[4];
            $roots[$slot] = self::withNamesSettled(node: $written, className: $className, inFold: false);
        }
        foreach (array_keys($block['folds']) as $key) {
            if ($this->pinned(className: $className, key: (string)$key)) {
                $writing->reach((string)$key);
            }
        }
        // Each fold reached, then each one its markers reach in turn.
        $folds = [];
        $nodes = [];
        while (($key = $writing->nextReached()) !== null) {
            $fold = $block['folds'][$key];
            [$hash, , , , $written] = $this->visit(node: is_array($fold) ? $fold : [], writing: $writing, className: $className, mayBeHeld: false);
            $folds[$key] = self::withNamesSettled(node: $written, className: $className, inFold: true);
            $nodes[$hash] ??= $key;
            $this->offers[$className]['folds'][$this->foldClass[$className][$key]] = $key;
        }
        foreach ($writing->held() as $key => [$hash, $node]) {
            $folds[$key] = self::withNamesSettled(node: $node, className: $className, inFold: true);
            $nodes[$hash] = $key;
        }
        ksort($folds);
        $this->offers[$className]['nodes'] = $nodes;
        $this->resolved[$className] = [
            'constraints' => $block['envelope'] ? self::envelopeWith($block['constraints'], $roots) : ($roots['schema'] ?? []),
            'folds' => $folds,
        ];
    }

    /**
     * Whether the class is one a nesting makes large — a large subschema, or many folds — rather than written as
     * rendered: decided by its own schema alone.
     *
     * @param array{envelope: bool, constraints: array<array-key, mixed>, folds: array<array-key, mixed>} $block
     */
    private function growsWithNesting(string $className, array $block): bool
    {
        if (strlen(serialize($block['folds'])) > self::KEPT_AS_RENDERED_BYTES) {
            return true;
        }
        $trees = array_values(self::rootsOf($block));
        foreach ($block['folds'] as $fold) {
            $trees[] = is_array($fold) ? $fold : [];
        }
        foreach ($trees as $tree) {
            if ($this->visit(node: $tree, writing: null, className: $className, mayBeHeld: false)[2] >= self::HELD_FROM_BYTES) {
                return true;
            }
        }

        return false;
    }

    /**
     * The key a class keeps each equivalence class of its folds under: one its code or another class names when
     * there is one, the first otherwise.
     *
     * @return array<string, string>
     */
    private function ownKeys(string $className): array
    {
        $keys = array_map(strval(...), array_keys($this->active[$className]['folds']));
        usort($keys, fn(string $one, string $other): int => [$this->pinned($className, $one) ? 0 : 1, $one] <=> [$this->pinned($className, $other) ? 0 : 1, $other]);
        $own = [];
        foreach ($keys as $key) {
            $own[$this->foldClass[$className][$key]] ??= $key;
        }

        return $own;
    }

    /**
     * Whether a class keeps a fold under its key whatever reaches it: one its code names, or its own schema,
     * stored under its name for other classes to read (`x-openapi-fold-of`).
     */
    private function pinned(string $className, string $key): bool
    {
        $backslash = strrpos($className, '\\');

        return array_key_exists($key, $this->readByCode[$className] ?? [])
            || $key === ($backslash === false ? $className : substr($className, $backslash + 1));
    }

    /**
     * Hashes a node bottom up, from its own keywords and the hashes of its subschemas, a marker by the
     * equivalence class of the fold it points at, and writes it (`$writing` given): each marker pointing at the
     * fold kept for its class, here or below; a large subschema pointed at where a class below holds it, held
     * here otherwise. Only measured without `$writing`.
     *
     * @param array<array-key, mixed> $node
     * @return array{0: string, 1: int, 2: int, 3: bool, 4: array<array-key, mixed>} the hash, the serialized
     *                                                                             size, that of the largest
     *                                                                             subschema that may be held,
     *                                                                             whether a class branch stands
     *                                                                             in it, and the node written
     */
    private function visit(array $node, ?SharedSchemaFoldWriting $writing, string $className, bool $mayBeHeld): array
    {
        $writing?->open();
        $canonical = $node;
        $written = $node;
        $size = 0;
        $largest = 0;
        $classBranch = is_string($node['x-php-instanceof'] ?? null) && !array_key_exists('x-php-raw-object', $node);
        foreach (self::subschemasOf($node) as [$key, $index, $subschema]) {
            $heldBelow = is_string($key) && in_array($key, self::HELD_BELOW, true) && array_intersect_key($subschema, array_flip(self::READ_IN_PLACE)) === [];
            [$hash, $subSize, $subLargest, $branch, $subWritten] = $this->visit(node: $subschema, writing: $writing, className: $className, mayBeHeld: $heldBelow);
            // A subschema counts as its hash in the node around it, and with its own size beside.
            $size += $subSize - strlen(serialize($hash));
            $largest = max($largest, $subLargest);
            $classBranch = $classBranch || $branch;
            if ($index === null) {
                $canonical[$key] = $hash;
                $written[$key] = $subWritten;
            } elseif (is_array($canonical[$key]) && is_array($written[$key])) {
                $canonical[$key][$index] = $hash;
                $written[$key][$index] = $subWritten;
            }
        }
        $target = is_string($node[self::MARKER] ?? null) ? $this->foldIdOf($node, $className) : null;
        if ($target !== null) {
            [$holder, $key] = $target;
            $foldClass = $this->foldClass[$holder][$key];
            $canonical = ['#fold' => $foldClass, ...array_diff_key($canonical, [self::MARKER => true, self::HELD_BY => true])];
            if ($writing !== null && $holder === $className) {
                $written = self::pointingAt(node: $written, target: $writing->foldPointer($foldClass));
            }
        }
        $serialized = serialize($canonical);
        $hash = hash('xxh128', $serialized);
        $size += strlen($serialized);
        // Held, only the subschemas move: the keywords beside them stay on the pointer (`pointingAt()`), so a node
        // that is large for its own keywords — a long `enum` — would be written and checked twice.
        $held = $mayBeHeld && !$classBranch
            && $size - strlen(serialize(array_diff_key($node, array_flip(InlineBranchFolds::SUBSCHEMA_KEYWORDS)))) >= self::HELD_FROM_BYTES;
        if ($held) {
            $largest = max($largest, $size);
        }
        if ($writing === null) {
            return [$hash, $size, $largest, $classBranch, $written];
        }
        if (!$held) {
            $writing->close(keep: true);

            return [$hash, $size, $largest, $classBranch, $written];
        }
        // Held below: what this node reached and held goes with it.
        $below = $writing->heldBelow($hash);
        if ($below !== null) {
            $writing->close(keep: false);

            return [$hash, $size, $largest, $classBranch, self::pointingAt(node: $written, target: $below)];
        }
        $written = self::withOnlySubschemaInline(node: $written, writing: $writing);
        $key = $writing->hold(hash: $hash, node: $written);
        $writing->close(keep: true);

        return [$hash, $size, $largest, $classBranch, self::pointingAt(node: $written, target: [$className, $key])];
    }

    /**
     * A held node whose one subschema the node alone holds, with that subschema written in it again: a fold
     * entered only to enter another — once for each item of a list — costs a walk step and buys nothing.
     *
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function withOnlySubschemaInline(array $node, SharedSchemaFoldWriting $writing): array
    {
        $subschemas = self::subschemasOf($node);
        if (count($subschemas) !== 1) {
            return $node;
        }
        [[$keyword, $index, $subschema]] = $subschemas;
        if (($subschema[self::NAMED_HERE] ?? false) !== true || ($subschema[self::HELD_BY] ?? null) !== $writing->className || !is_string($subschema[self::MARKER] ?? null)) {
            return $node;
        }
        $inline = $writing->releasedFromThisNode($subschema[self::MARKER]);
        if ($inline === null) {
            return $node;
        }
        if ($index === null) {
            $node[$keyword] = $inline;
        } elseif (is_array($node[$keyword])) {
            $node[$keyword][$index] = $inline;
        }

        return $node;
    }

    /**
     * A node as a marker pointing at `$target`: a marker renamed in place, any other node with its keywords that
     * hold no subschema beside.
     *
     * @param array<array-key, mixed> $node
     * @param array{0: string, 1: string} $target the holder and the key
     * @return array<array-key, mixed>
     */
    private static function pointingAt(array $node, array $target): array
    {
        [$holder, $key] = $target;
        if (array_key_exists(self::MARKER, $node)) {
            // In place, the keys around it in the order they had.
            $marker = [];
            foreach ($node as $keyword => $value) {
                if ($keyword === self::MARKER) {
                    $marker[self::MARKER] = $key;
                    $marker[self::HELD_BY] = $holder;
                    $marker[self::NAMED_HERE] = true;
                } elseif ($keyword !== self::HELD_BY) {
                    $marker[$keyword] = $value;
                }
            }

            return $marker;
        }

        return [
            self::MARKER => $key,
            self::HELD_BY => $holder,
            self::NAMED_HERE => true,
            ...array_diff_key($node, array_flip(InlineBranchFolds::SUBSCHEMA_KEYWORDS)),
        ];
    }

    /**
     * The fold a marker points at, as class and key, when that class takes part and holds it.
     *
     * @param array<array-key, mixed> $marker
     * @return array{0: string, 1: string}|null
     */
    private function foldIdOf(array $marker, string $className): ?array
    {
        $key = (string)$marker[self::MARKER];
        $holder = $marker[self::HELD_BY] ?? $className;
        if (!is_string($holder) || !array_key_exists($holder, $this->active) || !array_key_exists($key, $this->active[$holder]['folds'])) {
            return null;
        }

        return [$holder, $key];
    }

    /**
     * Groups the folds of every class taking part into equivalence classes: the same schema, its markers pointing
     * at folds of the same class. Refined from the schema alone until no class splits any more — what makes two
     * folds one depends on them and what they reach alone, so every run groups them alike.
     */
    private function classifyFolds(): void
    {
        $shapes = [];
        $references = [];
        foreach ($this->active as $className => $block) {
            foreach ($block['folds'] as $key => $fold) {
                $id = $className . "\x1F" . $key;
                $found = [];
                $shapes[$id] = hash('xxh128', serialize($this->abstracted(node: is_array($fold) ? $fold : [], className: $className, references: $found)));
                $references[$id] = $found;
            }
        }
        $classes = $shapes;
        $distinct = count(array_unique($classes));
        while (true) {
            $refined = [];
            foreach ($shapes as $id => $shape) {
                $refined[$id] = hash('xxh128', $shape . '|' . implode(',', array_map(static fn(string $target): string => $classes[$target], $references[$id])));
            }
            $classes = $refined;
            $refinedCount = count(array_unique($classes));
            if ($refinedCount === $distinct) {
                break;
            }
            $distinct = $refinedCount;
        }
        foreach ($classes as $id => $foldClass) {
            [$className, $key] = explode("\x1F", $id, 2);
            $this->foldClass[$className][$key] = $foldClass;
        }
    }

    /**
     * A fold with each marker pointing into a class taking part reduced to its own keywords; the folds they point
     * at, in the order met, in `$references`.
     *
     * @param array<array-key, mixed> $node
     * @param list<string> $references
     * @return array<array-key, mixed>
     */
    private function abstracted(array $node, string $className, array &$references): array
    {
        $target = is_string($node[self::MARKER] ?? null) ? $this->foldIdOf($node, $className) : null;
        if ($target !== null) {
            $references[] = $target[0] . "\x1F" . $target[1];
            $node = ['#fold' => count($references), ...array_diff_key($node, [self::MARKER => true, self::HELD_BY => true])];
        }
        foreach (self::subschemasOf($node) as [$key, $index, $subschema]) {
            $reduced = $this->abstracted(node: $subschema, className: $className, references: $references);
            if ($index === null) {
                $node[$key] = $reduced;
            } elseif (is_array($node[$key])) {
                $node[$key][$index] = $reduced;
            }
        }

        return $node;
    }

    /**
     * The schemas of a class's constants the walk is entered with: the constant itself, or each slot of the
     * Laravel modes' envelope.
     *
     * @param array{envelope: bool, constraints: array<array-key, mixed>, folds: array<array-key, mixed>} $block
     * @return array<string, array<array-key, mixed>>
     */
    private static function rootsOf(array $block): array
    {
        if (!$block['envelope']) {
            return ['schema' => $block['constraints']];
        }
        $roots = [];
        foreach (is_array($block['constraints']['fields'] ?? null) ? $block['constraints']['fields'] : [] as $name => $schema) {
            if (is_array($schema)) {
                $roots['field:' . $name] = $schema;
            }
        }
        if (is_array($block['constraints']['object'] ?? null)) {
            $roots['object'] = $block['constraints']['object'];
        }

        return $roots;
    }

    /**
     * The envelope with its slots written.
     *
     * @param array<array-key, mixed> $constraints
     * @param array<string, array<array-key, mixed>> $roots
     * @return array<array-key, mixed>
     */
    private static function envelopeWith(array $constraints, array $roots): array
    {
        foreach ($roots as $slot => $schema) {
            if ($slot === 'object') {
                $constraints['object'] = $schema;

                continue;
            }
            $fields = is_array($constraints['fields'] ?? null) ? $constraints['fields'] : [];
            foreach (array_keys($fields) as $name) {
                if ('field:' . $name === $slot) {
                    $fields[$name] = $schema;
                }
            }
            $constraints['fields'] = $fields;
        }

        return $constraints;
    }

    /**
     * Every marker at a schema position of `$node`.
     *
     * @param array<array-key, mixed> $node
     * @return list<array<array-key, mixed>>
     */
    private static function markersIn(array $node): array
    {
        $markers = is_string($node[self::MARKER] ?? null) ? [$node] : [];
        foreach (self::subschemasOf($node) as [, , $subschema]) {
            array_push($markers, ...self::markersIn($subschema));
        }

        return $markers;
    }

    /**
     * The subschemas directly below a node: the key, the index inside a list or map (null for a lone subschema),
     * and the subschema.
     *
     * @param array<array-key, mixed> $node
     * @return list<array{0: array-key, 1: array-key|null, 2: array<array-key, mixed>}>
     */
    private static function subschemasOf(array $node): array
    {
        $found = [];
        foreach ($node as $key => $value) {
            if (!is_array($value) || $value === [] || $key === self::MARKER || $key === self::HELD_BY) {
                continue;
            }
            $holds = ConstraintExtractor::whatTheValueHolds(key: $key, inNameMap: false);
            if ($holds === null) {
                continue;
            }
            if ($holds || array_is_list($value)) {
                foreach ($value as $index => $member) {
                    if (is_array($member) && $member !== [] && !array_is_list($member)) {
                        $found[] = [$key, $index, $member];
                    }
                }

                continue;
            }
            $found[] = [$key, null, $value];
        }

        return $found;
    }

    /**
     * The schema as written into the class: a marker this pass named the holder of names none where that is the
     * class itself in the class's own schemas — the walking class is then that one. Inside a fold, which another
     * class's walk may enter, every marker names its holder.
     *
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function withNamesSettled(array $node, string $className, bool $inFold): array
    {
        if (array_key_exists(self::NAMED_HERE, $node)) {
            $node = array_diff_key(
                $node,
                !$inFold && ($node[self::HELD_BY] ?? null) === $className ? [self::NAMED_HERE => true, self::HELD_BY => true] : [self::NAMED_HERE => true],
            );
        }
        foreach (self::subschemasOf($node) as [$key, $index, $subschema]) {
            $settled = self::withNamesSettled(node: $subschema, className: $className, inFold: $inFold);
            if ($index === null) {
                $node[$key] = $settled;
            } elseif (is_array($node[$key])) {
                $node[$key][$index] = $settled;
            }
        }

        return $node;
    }
}
