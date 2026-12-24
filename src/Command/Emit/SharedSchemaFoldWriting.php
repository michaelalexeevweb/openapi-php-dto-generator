<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

/**
 * One class being written by `SharedSchemaFoldPass`: what the classes below it hold, and what its schemas reach
 * and hold so far. Made per class written.
 *
 * What a subschema reaches and holds is kept apart until it is known to stay (`open()` / `close()`): a subschema
 * a class below holds whole is pointed at there, and nothing found inside it is held here.
 *
 * @internal
 */
final class SharedSchemaFoldWriting
{
    /**
     * Where a class below holds each node, by hash: the holder and the key. The first class below, by name, wins.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private array $nodesBelow = [];

    /**
     * Where a class below holds a fold of each equivalence class: the holder and the key.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private array $foldsBelow = [];

    /**
     * What the subschemas being written reached and held, innermost last.
     *
     * @var list<array{reached: array<string, true>, held: array<string, array{0: string, 1: array<array-key, mixed>}>}>
     */
    private array $frames = [];

    /**
     * The class's own folds reached, in the order they were, and whether each was handed out by `nextReached()`.
     *
     * @var array<string, bool>
     */
    private array $reached = [];

    /**
     * The subschemas the class holds, by key: the hash and the node written.
     *
     * @var array<string, array{0: string, 1: array<array-key, mixed>}>
     */
    private array $held = [];

    /**
     * @param array<string, string> $ownKeys the key the class keeps each equivalence class of its folds under
     */
    public function __construct(
        public readonly string $className,
        private readonly array $ownKeys,
    ) {
    }

    /**
     * What a class below holds: its nodes by hash and its folds by equivalence class, each by key.
     *
     * @param array<string, string> $nodes
     * @param array<string, string> $folds
     */
    public function offeredBelow(string $holder, array $nodes, array $folds): void
    {
        foreach ($nodes as $hash => $key) {
            $this->nodesBelow[$hash] ??= [$holder, $key];
        }
        foreach ($folds as $foldClass => $key) {
            $this->foldsBelow[$foldClass] ??= [$holder, $key];
        }
    }

    /** Starts a subschema: what it reaches and holds is kept apart until `close()`. */
    public function open(): void
    {
        $this->frames[] = ['reached' => [], 'held' => []];
    }

    /** Ends a subschema: what it reached and held stays (`$keep`), or goes with it to a class below. */
    public function close(bool $keep): void
    {
        $frame = array_pop($this->frames);
        if ($frame === null || !$keep) {
            return;
        }
        foreach (array_keys($frame['reached']) as $key) {
            $this->reach($key);
        }
        foreach ($frame['held'] as $key => $held) {
            $this->recordHeld(key: $key, held: $held);
        }
    }

    /**
     * Where a marker pointing at a fold of this equivalence class points: a class below holding one, or the class's
     * own fold of it, reached.
     *
     * @return array{0: string, 1: string}
     */
    public function foldPointer(string $foldClass): array
    {
        if (array_key_exists($foldClass, $this->foldsBelow)) {
            return $this->foldsBelow[$foldClass];
        }
        $key = $this->ownKeys[$foldClass];
        $this->reach($key);

        return [$this->className, $key];
    }

    /**
     * Where a class below holds a node of this hash, if one does.
     *
     * @return array{0: string, 1: string}|null
     */
    public function heldBelow(string $hash): ?array
    {
        return $this->nodesBelow[$hash] ?? null;
    }

    /**
     * Holds a subschema in the class, under a key its hash makes and no class name can spell.
     *
     * @param array<array-key, mixed> $node
     */
    public function hold(string $hash, array $node): string
    {
        $key = '@' . substr($hash, 0, 16);
        $this->recordHeld(key: $key, held: [$hash, $node]);

        return $key;
    }

    /**
     * The node held under `$key` when the subschema being written alone holds it — nothing written before reached
     * it — taken back to be written in place; null otherwise.
     *
     * @return array<array-key, mixed>|null
     */
    public function releasedFromThisNode(string $key): ?array
    {
        $frame = array_key_last($this->frames);
        if ($frame === null || !array_key_exists($key, $this->frames[$frame]['held']) || array_key_exists($key, $this->held)) {
            return null;
        }
        foreach ($this->frames as $index => $outer) {
            if ($index !== $frame && array_key_exists($key, $outer['held'])) {
                return null;
            }
        }
        $node = $this->frames[$frame]['held'][$key][1];
        $this->frames[$frame]['held'] = array_diff_key($this->frames[$frame]['held'], [$key => true]);

        return $node;
    }

    /** Notes that the class's schemas reach one of its own folds. */
    public function reach(string $key): void
    {
        $frame = array_key_last($this->frames);
        if ($frame !== null) {
            $this->frames[$frame]['reached'][$key] = true;

            return;
        }
        $this->reached[$key] ??= false;
    }

    /** The next of the class's own folds reached and not written yet, or null. */
    public function nextReached(): ?string
    {
        foreach ($this->reached as $key => $handedOut) {
            if (!$handedOut) {
                $this->reached[$key] = true;

                return $key;
            }
        }

        return null;
    }

    /**
     * The subschemas the class holds, by key: the hash and the node written.
     *
     * @return array<string, array{0: string, 1: array<array-key, mixed>}>
     */
    public function held(): array
    {
        return $this->held;
    }

    /**
     * @param array{0: string, 1: array<array-key, mixed>} $held
     */
    private function recordHeld(string $key, array $held): void
    {
        $frame = array_key_last($this->frames);
        if ($frame !== null) {
            $this->frames[$frame]['held'][$key] ??= $held;

            return;
        }
        $this->held[$key] ??= $held;
    }
}
