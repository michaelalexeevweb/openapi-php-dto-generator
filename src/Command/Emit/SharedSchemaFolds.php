<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use LogicException;

/**
 * The interpreter schemas of a run's framework-mode classes, gathered while the classes render and written once
 * every class has been rendered: a large class holds each large subschema of its own once, and a class above it
 * points at that fold instead of restating it (`x-openapi-recurse` with `x-openapi-fold-of`, 5.4.0).
 *
 * Written class by class, every class above an inline union restated the whole tail below it: a chain of nested
 * inline objects N deep wrote N^2 bytes in symfony, laravel, laravel-data and yii3, and a soak document's classes
 * no longer loaded in 128 MB together. Where a class may point is a question about the classes below it, known
 * once they have rendered, so a class renders a placeholder (`placeholderFor()`), answered at the end by
 * `SchemaInterpreterRenderer::withSharedFoldsWritten()` (`SharedSchemaFoldPass` holds the decision). The walk
 * reads what it read: a marker stands exactly where an identical subschema stood, and the walk puts the stored
 * one in its place at its single entry point.
 *
 * @internal
 */
final class SharedSchemaFolds
{
    private const string PLACEHOLDER_PREFIX = '@@openapi-shared-folds:';

    private const string PLACEHOLDER_SUFFIX = '@@';

    /** The placeholders of `placeholderFor()` and `choiceFor()`: the part, then the class. */
    private const string PLACEHOLDER_PATTERN = '/@@openapi-shared-folds:([a-z0-9]+):([^@]+)@@/';

    /**
     * The interpreter schemas recorded, by the qualified class they belong to.
     *
     * @var array<string, array{envelope: bool, constraints: array<array-key, mixed>, folds: array<array-key, mixed>}>
     */
    private array $blocks = [];

    /**
     * The classes each generated class's code names, by class: the type graph a class may point along.
     *
     * @var array<string, list<string>>
     */
    private array $references = [];

    /**
     * The folds a class's own code names (a union member's match in a Laravel `fromValidated()`), by class and
     * key: each stays in that class under its key.
     *
     * @var array<string, array<string, true>>
     */
    private array $readByCode = [];

    /**
     * The texts a choice placeholder may stand for, by number: the one written where the class's constants as
     * written name the class holding a fold (`x-openapi-fold-of`), and the one otherwise.
     *
     * @var list<array{0: string, 1: string}>
     */
    private array $choices = [];

    /**
     * What `SharedSchemaFoldPass` made of them, once asked.
     *
     * @var array<string, array{constraints: array<array-key, mixed>, folds: array<array-key, mixed>}>|null
     */
    private ?array $resolved = null;

    /**
     * Whether the run's classes have been written: a class rendered after that (a single class asked for again)
     * is written as the run wrote it, when it renders the same schema.
     */
    public function decided(): bool
    {
        return $this->resolved !== null;
    }

    /**
     * Records a class's interpreter schema and its folds. `$envelope`: the Laravel modes' `{fields, object}`,
     * whose slots are schemas, rather than one schema.
     *
     * @param array<array-key, mixed> $constraints
     * @param array<array-key, mixed> $folds
     */
    public function record(string $qualifiedClassName, bool $envelope, array $constraints, array $folds): void
    {
        if ($this->resolved !== null) {
            throw new LogicException(sprintf('The schema of %s was recorded after the shared folds were decided.', $qualifiedClassName));
        }
        if (array_key_exists($qualifiedClassName, $this->blocks)) {
            throw new LogicException(sprintf('The schema of %s was recorded twice.', $qualifiedClassName));
        }
        $this->blocks[$qualifiedClassName] = ['envelope' => $envelope, 'constraints' => $constraints, 'folds' => $folds];
    }

    /**
     * The schema and folds the run wrote for a class rendered again once the run's classes are written, when it
     * renders the same schema; null otherwise — it is then written as it renders.
     *
     * @param array<array-key, mixed> $constraints
     * @param array<array-key, mixed> $folds
     * @return array{constraints: array<array-key, mixed>, folds: array<array-key, mixed>}|null
     */
    public function writtenAgain(string $qualifiedClassName, bool $envelope, array $constraints, array $folds): ?array
    {
        $recorded = $this->blocks[$qualifiedClassName] ?? null;
        if ($recorded !== ['envelope' => $envelope, 'constraints' => $constraints, 'folds' => $folds]) {
            return null;
        }

        return $this->resolvedFor($qualifiedClassName);
    }

    /**
     * Notes what a rendered class file's code names: the generated classes it refers to, and the folds it reads
     * outside its interpreter constants (`'x-openapi-recurse' => '<key>'` written into a match), which stay in it.
     *
     * @param list<string> $referencedClasses
     */
    public function noteRenderedClass(string $qualifiedClassName, string $code, array $referencedClasses): void
    {
        if ($this->resolved !== null) {
            throw new LogicException('A class\'s code was read after the shared folds were decided.');
        }
        $this->references[$qualifiedClassName] = $referencedClasses;
        $outside = (string)preg_replace(self::PLACEHOLDER_PATTERN, '', $code);
        if ($outside === $code || preg_match_all("/'x-openapi-recurse' => '((?:[^'\\\\]|\\\\.)*)'/", $outside, $keys) === 0) {
            return;
        }
        foreach ($keys[1] as $key) {
            $this->readByCode[$qualifiedClassName][strtr($key, ['\\\\' => '\\', "\\'" => "'"])] = true;
        }
    }

    /**
     * The text a class file holds where its interpreter constants go, until they are answered.
     */
    public static function placeholderFor(string $qualifiedClassName): string
    {
        return self::PLACEHOLDER_PREFIX . 'constants:' . $qualifiedClassName . self::PLACEHOLDER_SUFFIX;
    }

    /**
     * The text a class file holds where `$reading` goes when its constants as written name the class holding a
     * fold (`x-openapi-fold-of`), and `$plain` otherwise, until it is answered.
     */
    public function choiceFor(string $qualifiedClassName, string $reading, string $plain): string
    {
        $this->choices[] = [$reading, $plain];

        return self::PLACEHOLDER_PREFIX . 'choice' . (count($this->choices) - 1) . ':' . $qualifiedClassName . self::PLACEHOLDER_SUFFIX;
    }

    /**
     * Whether `$code` still holds a placeholder: a class rendered and never answered.
     */
    public static function holdsPlaceholder(string $code): bool
    {
        return str_contains($code, self::PLACEHOLDER_PREFIX);
    }

    /**
     * `$code` with every placeholder answered: its constants written by `$constants`, a choice by whether `$names`
     * says the constants name a class holding a fold.
     *
     * @param callable(array<array-key, mixed>, array<array-key, mixed>): string $constants
     * @param callable(array<array-key, mixed>, array<array-key, mixed>): bool $names
     */
    public function answered(string $code, callable $constants, callable $names): string
    {
        if (!self::holdsPlaceholder($code)) {
            return $code;
        }
        $written = preg_replace_callback(
            pattern: self::PLACEHOLDER_PATTERN,
            callback: function (array $match) use ($constants, $names): string {
                ['constraints' => $constraints, 'folds' => $folds] = $this->resolvedFor($match[2]);
                if ($match[1] === 'constants') {
                    return $constants($constraints, $folds);
                }
                [$reading, $plain] = $this->choices[(int)substr($match[1], strlen('choice'))];

                return $names($constraints, $folds) ? $reading : $plain;
            },
            subject: $code,
        );
        if (!is_string($written) || self::holdsPlaceholder($written)) {
            throw new LogicException('A generated class kept a placeholder of its interpreter constants.');
        }

        return $written;
    }

    /**
     * A recorded class's schema and folds as they are written.
     *
     * @return array{constraints: array<array-key, mixed>, folds: array<array-key, mixed>}
     */
    public function resolvedFor(string $qualifiedClassName): array
    {
        $this->resolved ??= (new SharedSchemaFoldPass(blocks: $this->blocks, references: $this->references, readByCode: $this->readByCode))->resolved();
        $resolved = $this->resolved[$qualifiedClassName] ?? null;
        if ($resolved === null) {
            throw new LogicException(sprintf('No schema was recorded for %s.', $qualifiedClassName));
        }

        return $resolved;
    }
}
