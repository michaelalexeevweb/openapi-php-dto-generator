<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

/**
 * What a soak finding may be that is NOT a defect: a reading the generator documents, matched NARROWLY by the
 * message (or the verdict) and a fact about the schema. Every defect the 5.0 soaks found is fixed, so no
 * defect is excused here — a soak run fails on any finding this does not name. A defect found later is fixed,
 * not listed; only a documented reading belongs here, with the README section that documents it.
 */
final class OpenSoakFindings
{
    /**
     * The documented reading a finding is an instance of, or null when it is a defect.
     *
     * @param string $spelling where the value sat (`inline`, `component`, `nested`, `item`) or `generation`
     * @param string $message the deserializer's refusal, or the generator's error
     * @param array<string, mixed>|bool|null $schema
     */
    public static function explain(string $spelling, string $message, array|bool|null $schema): ?string
    {
        // The generator refuses, on purpose, a schema no value can satisfy — bounds that leave nothing between
        // them, or an `enum` member its declared scalar `type` cannot carry (an `allOf` of `{type: string}` and
        // `{enum: [null]}` merges into one): a document mistake it names (README.validation).
        if ($spelling === 'generation' && preg_match('/no value is valid|declares type \w+ but contains the /', $message) === 1) {
            return 'deliberate: the schema admits no value';
        }

        return null;
    }

    /**
     * The documented reading a 3.0 / 3.1 verdict difference is an instance of, or null when it is a defect.
     * None today: the 3.1 spelling the version soak writes says what the 3.0 one means, documented readings
     * included (`VersionSpellingSoakTest::render()`).
     *
     * @param array<string, mixed> $older the schema in its 3.0 spelling
     * @param array<string, mixed> $newer the schema in its 3.1 spelling
     */
    public static function explainVersionDifference(string $spelling, string $json, bool $olderAccepts, array $older, array $newer): ?string
    {
        return null;
    }
}
