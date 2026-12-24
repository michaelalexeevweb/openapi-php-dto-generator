<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Differential;

use Closure;
use InvalidArgumentException;

/**
 * The reviewed differences between the base and the candidate (`allowed.php`). A difference the list
 * does not explain fails the differential: either it is a regression, or an intended change nobody wrote
 * down yet — both need a person.
 *
 * An entry names the `side` (or list of sides) it is about and narrows with any of:
 *
 *   mode       a mode or a list of modes
 *   doc        a regex on the document id
 *   where      a regex on the file or the case/surface key
 *   base       a regex on what the base did (whole text: anchor it)
 *   candidate  a regex on what the candidate did
 *   check      fn(string $base, string $candidate): bool — what a regex cannot say, such as "the
 *              message is the same, only the exception class changed"
 *
 * plus an `id` and a `reason` a reviewer can read. Entries are tried in order; the first that matches
 * explains the record.
 *
 * `knownBug: true` marks an entry that is NOT an intended change but a regression already found and being
 * fixed: its records are grouped under it instead of flooding the report, and the gate still fails while
 * it matches anything (`knownBugs()`). A release ships with none matching.
 *
 * @phpstan-import-type DiffRecord from OutputDiff
 * @phpstan-type AllowEntry array{id: string, reason: string, side: string|list<string>, mode?: string|list<string>, doc?: string, where?: string, base?: string, candidate?: string, check?: Closure(string, string): bool, knownBug?: bool}
 */
final class AllowList
{
    /**
     * @param list<AllowEntry> $entries
     */
    public function __construct(
        private readonly array $entries,
    ) {
        foreach ($entries as $entry) {
            if (trim($entry['id'] ?? '') === '' || trim($entry['reason'] ?? '') === '' || ($entry['side'] ?? []) === [] || ($entry['side'] ?? '') === '') {
                throw new InvalidArgumentException('every allowed difference needs an id, a side and a reason: ' . json_encode($entry));
            }
        }
    }

    /**
     * @return list<string> the ids of the entries that mark a known bug
     */
    public function knownBugs(): array
    {
        return array_values(array: array_column(
            array: array_filter($this->entries, static fn(array $entry): bool => ($entry['knownBug'] ?? false) === true),
            column_key: 'id',
        ));
    }

    public static function fromFile(string $file): self
    {
        return new self(require $file);
    }

    /**
     * @param DiffRecord $record
     * @return string|null the id of the entry that explains the record
     */
    public function explain(array $record): ?string
    {
        foreach ($this->entries as $entry) {
            if ($this->matches(entry: $entry, record: $record)) {
                return $entry['id'];
            }
        }

        return null;
    }

    /**
     * @param iterable<DiffRecord> $records
     * @return array{explained: array<string, int>, unexplained: list<DiffRecord>}
     */
    public function classify(iterable $records): array
    {
        $explained = array_fill_keys(array_column($this->entries, 'id'), 0);
        $unexplained = [];
        foreach ($records as $record) {
            $id = $this->explain($record);
            if ($id === null) {
                $unexplained[] = $record;
            } else {
                $explained[$id]++;
            }
        }

        return ['explained' => $explained, 'unexplained' => $unexplained];
    }

    /**
     * @param AllowEntry $entry
     * @param DiffRecord $record
     */
    private function matches(array $entry, array $record): bool
    {
        if (!in_array($record['side'], (array)$entry['side'], true)) {
            return false;
        }
        if (array_key_exists('mode', $entry) && !in_array($record['mode'], (array)$entry['mode'], true)) {
            return false;
        }
        foreach (['doc', 'where', 'base', 'candidate'] as $field) {
            if (array_key_exists($field, $entry) && preg_match($entry[$field], $record[$field]) !== 1) {
                return false;
            }
        }

        return !array_key_exists('check', $entry) || ($entry['check'])($record['base'], $record['candidate']);
    }
}
