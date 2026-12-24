<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command;

use OpenapiPhpDtoGenerator\Command\Generation\GenerationPlan;
use OpenapiPhpDtoGenerator\Command\Generation\PlannedFileKind;
use PhpToken;
use RuntimeException;

/**
 * Keeps the part of a generation `--only` asks for and drops what `--exclude` names, without ever
 * leaving a class that points at one that is not there.
 *
 * Masks are `fnmatch()` patterns matched against the generated class's short name, ignoring case.
 * `--only` picks the classes a run starts from and keeps everything they reach: a property's class,
 * an item class, a union interface, a parent. `--exclude` drops what it names, and a kept class that
 * still needs a dropped one is an error, not a broken file. A Laravel `<Dto>FormRequest` the mode wrote
 * belongs to its DTO: it is matched by the DTO's name and goes wherever the DTO goes. That is the mode's
 * word, never the name's — a schema of the document called `WidgetFormRequest` is a class of its own.
 *
 * What a class needs is read from the emitted code itself — every class name its tokens, strings and
 * docblock tags spell — because that is the only list that cannot miss a reference an emitter adds
 * later. A word that only happens to look like a class name keeps one class too many, never too few.
 *
 * @internal
 */
final class GeneratedClassFilter
{
    /** @var array<string, true> */
    private array $matchedMasks = [];

    /**
     * @param list<string> $only
     * @param list<string> $exclude
     */
    public function __construct(
        private readonly array $only,
        private readonly array $exclude,
    ) {
    }

    public function isActive(): bool
    {
        return $this->only !== [] || $this->exclude !== [];
    }

    /**
     * The plan with what the masks keep. What a file declares and whose companion it is are the plan's
     * word; only what a class needs is read from its code. A runtime service copy is not a generated
     * class of the document: it is never matched and always kept.
     */
    public function filter(GenerationPlan $plan): GenerationPlan
    {
        if (!$this->isActive()) {
            return $plan;
        }

        /** @var array<string, array{path: string, shortName: string, interface: bool}> $classes fqcn => declaration */
        $classes = [];
        /** @var array<string, string> $companions companion => owner, fully qualified */
        $companions = [];
        // Tokenized once per file, for the references.
        $tokensByPath = [];
        foreach ($plan->files as $path => $file) {
            if ($file->fqcn === null || $file->kind === PlannedFileKind::ServiceCopy) {
                continue;
            }
            $tokensByPath[$path] = PhpToken::tokenize($file->content);
            $shortName = basename(str_replace('\\', '/', $file->fqcn));
            $classes[$file->fqcn] = ['path' => $path, 'shortName' => $shortName, 'interface' => $file->kind === PlannedFileKind::Interface];
            if ($file->kind === PlannedFileKind::Companion && $file->owner !== null) {
                $companions[$file->fqcn] = $file->owner;
            }
        }

        // A union is an interface its members implement: the interface names none of them, yet a
        // property typed with it is useless without them, so a kept interface keeps its implementers.
        $needs = [];
        $implementers = [];
        foreach ($classes as $fqcn => $class) {
            ['all' => $needs[$fqcn], 'header' => $header] = GeneratedClassReferences::in(tokens: $tokensByPath[$class['path']], classes: $classes);
            foreach ($header as $parent) {
                if ($parent !== $fqcn && $classes[$parent]['interface']) {
                    $implementers[$parent][] = $fqcn;
                }
            }
        }

        $excluded = [];
        $roots = [];
        foreach ($classes as $fqcn => $class) {
            $owner = $companions[$fqcn] ?? null;
            $name = $owner !== null && array_key_exists($owner, $classes) ? $classes[$owner]['shortName'] : $class['shortName'];
            if ($this->matchesAny(option: '--exclude', masks: $this->exclude, name: $name)) {
                $excluded[$fqcn] = true;
                continue;
            }
            if ($this->only === [] || $this->matchesAny(option: '--only', masks: $this->only, name: $name)) {
                $roots[] = $fqcn;
            }
        }

        $kept = [];
        $queue = $roots;
        while ($queue !== []) {
            $fqcn = array_shift($queue);
            if (array_key_exists($fqcn, $kept)) {
                continue;
            }
            $kept[$fqcn] = true;
            foreach ([...$needs[$fqcn], ...$implementers[$fqcn] ?? []] as $needed) {
                if (array_key_exists($needed, $excluded)) {
                    throw new RuntimeException(message: sprintf(
                        '%s needs %s, which --exclude removes. Exclude %s as well, or narrow the --exclude mask.',
                        $fqcn,
                        $needed,
                        $classes[$fqcn]['shortName'],
                    ));
                }
                if (!array_key_exists($needed, $kept)) {
                    $queue[] = $needed;
                }
            }
        }

        $dropped = [];
        foreach ($classes as $fqcn => $class) {
            if (!array_key_exists($fqcn, $kept)) {
                $dropped[$class['path']] = true;
            }
        }

        return $plan->withFiles(array_filter(
            array: $plan->files,
            callback: static fn(string $path): bool => !array_key_exists($path, $dropped),
            mode: ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * A mask that matched no class in the whole run is a typo or a stale name; saying nothing would
     * leave the reader believing it did something.
     */
    public function assertEveryMaskMatched(): void
    {
        foreach (['--only' => $this->only, '--exclude' => $this->exclude] as $option => $masks) {
            foreach ($masks as $mask) {
                if (!array_key_exists($option . '=' . $mask, $this->matchedMasks)) {
                    throw new RuntimeException(sprintf('%s "%s" matches no generated class.', $option, $mask));
                }
            }
        }
    }

    /**
     * @param list<string> $masks
     */
    private function matchesAny(string $option, array $masks, string $name): bool
    {
        $matched = false;
        foreach ($masks as $mask) {
            if (fnmatch($mask, $name, FNM_CASEFOLD)) {
                $this->matchedMasks[$option . '=' . $mask] = true;
                $matched = true;
            }
        }

        return $matched;
    }
}
