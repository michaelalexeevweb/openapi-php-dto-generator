<?php

declare(strict_types=1);

// The reviewed differences between the base release and the candidate — see README.md beside this file.
// Each entry is a change someone meant; a difference no entry explains fails `make differential`.
//
// For the `cross-*` sides, "base" is the DTOs on the services of their own version and "candidate" the
// same DTOs on the other version's services (README.md, "Cross-version copies").
//
// Written against 5.3.15 → 5.4.0. When the base moves to a 5.4 tag, drop what that tag already contains.

/**
 * A refusal whose message is unchanged and whose exception went from a plain `RuntimeException` to
 * `ValidationFailedException` (with its violations), in either direction (the `cross-*` sides run the old
 * services as "candidate"). The violations must be well formed: one per line of the message, each a code and
 * a subject that names what failed — never the sentence itself (`NotAllowed@element 0: param "0" expects
 * int, got array.:[]`, the shape the 5.4.0 review found and the fix replaced with `Unreadable@param "0"`).
 */
$refusalNowValidationFailed = static function (string $base, string $candidate): bool {
    $pattern = '/^EXC (?<class>[\w\\\]+): (?<message>.*?)(?: \|\| (?<violations>.*?))?(?: <- (?<previous>[\w\\\]+))?(?: AFTER (?<after>.*))?$/s';
    if (preg_match($pattern, $base, $left) !== 1 || preg_match($pattern, $candidate, $right) !== 1) {
        return false;
    }
    if ($left['message'] !== $right['message'] || ($left['after'] ?? '') !== ($right['after'] ?? '')) {
        return false;
    }
    $isPair = static fn(string $one, string $other): bool => ($one === 'RuntimeException' && str_ends_with($other, '\ValidationFailedException'))
        || ($other === 'RuntimeException' && str_ends_with($one, '\ValidationFailedException'));
    $previousSame = ($left['previous'] ?? '') === '' && ($right['previous'] ?? '') === '';
    if (!$isPair($left['class'], $right['class']) || (!$previousSame && !$isPair($left['previous'] ?? '', $right['previous'] ?? ''))) {
        return false;
    }
    $violations = ($left['class'] === 'RuntimeException' ? $right : $left)['violations'] ?? '';
    $sentences = substr_count($left['message'], '\n') + 1;
    $wellFormed = preg_match_all('/(?:^|\| )\w+@(?!(?:element|line|record) \d+: )[^:|]+:(?:\[|\{)/i', $violations) === $sentences;

    return $wellFormed;
};

/**
 * True when every line of a changed block (trimmed) is one of `$lines` — a block made of nothing but
 * lines of the given code. `@absent` (nothing on that side) passes.
 *
 * @param list<string> $lines
 */
$onlyLinesOf = static fn(string $block, array $lines): bool => $block === '@absent'
    || array_diff(array_map(trim(...), explode("\n", $block)), array_map(trim(...), $lines)) === [];

/**
 * True when a changed block is nothing but lines of a PHP array literal as the interpreter constants are written —
 * keys (a property named by digits is an integer key), scalars, brackets, an array written on one line — possibly running into the next docblock's opening line
 * or the walk-verdicts property a symfony or yii3 class declares right after them. `@absent` passes.
 */
$interpreterLiteralLine = '(\h+(\'(?:[^\'\\\]|\\\.)*\' => .*|-?[0-9]+ => .*|\'(?:[^\'\\\]|\\\.)*\',|-?[0-9.eE+]+,|true,|false,|NULL,|null,|\],|\[|\];|\[.*\],?)|)';
$onlyInterpreterLiteral = static fn(string $block): bool => $block === '@absent'
    || preg_match('/^' . $interpreterLiteralLine . '(\n' . $interpreterLiteralLine . ')*(\n\h+\/\*\*|\n\n\h+\/\*\* The verdicts of the walk running[^\n]*\*\/\n\h+private static array \$openApiWalkVerdicts = \[0, \[\], 0, 0, 0, \[\]\];)?$/', $block) === 1;

/**
 * True when a changed block is an `OPENAPI_RECURSIVE_SCHEMAS` constant coming or going — its docblock and
 * declaration line — with nothing but array literal lines around it.
 */
$foldsConstantBlock = static fn(string $block): bool => str_contains($block, '* The schemas a `x-openapi-recurse` marker re-enters')
    && $onlyInterpreterLiteral((string)preg_replace('/\n?(\h+\/\*\*\n)?\h+\* The schemas a `x-openapi-recurse` marker re-enters.*?private const array OPENAPI_RECURSIVE_SCHEMAS = \[/s', '', $block, 1));

/**
 * A line of kernel code as a framework trait and `DtoSchemaKeywords` both spell it: `KernelSource` copies each
 * kernel method into the trait with its name changed (`public static function isValidUuid(` → `private
 * function isValidOpenApiUuid(`, `self::typeError(` → `$this->openApiTypeError(`), so both sides are read
 * with the visibility, the receiver and the `OpenApi` infix taken off, and a name compared in lower case.
 */
$kernelLine = static fn(string $line): string => (string)preg_replace_callback(
    '/(?:\b(?:private|public|protected)\s+(?:static\s+)?function\s+|\$this->|self::)(\w+)\(/',
    static fn(array $match): string => (str_contains($match[0], 'function') ? 'function ' : 'call ') . strtolower(str_ireplace('openapi', '', $match[1])) . '(',
    trim($line),
);

/**
 * The lines of the kernel `DtoSchemaKeywords`, normalized as above: of the base release (`git show`) and of
 * this checkout (read from the source, so a kernel edit is followed as it is made).
 *
 * @return list<string>
 */
$kernelLines = static function (?string $tag) use ($kernelLine): array {
    $root = dirname(__DIR__, 2);
    $source = $tag === null
        ? (string)file_get_contents($root . '/src/Service/DtoSchemaKeywords.php')
        : (string)shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg($tag . ':src/Service/DtoSchemaKeywords.php') . ' 2>/dev/null');

    return $source === '' ? [] : array_values(array_unique(array_map($kernelLine, explode("\n", $source))));
};
$kernelBefore = $kernelLines('5.3.15');
$kernelNow = $kernelLines(null);

/** A changed block of a trait made only of kernel lines of one version, or of the imports they need. */
$onlyKernelLines = static function (string $block, array $kernel) use ($kernelLine): bool {
    if ($block === '@absent') {
        return true;
    }
    foreach (explode("\n", $block) as $line) {
        if (preg_match('/^use (function|const) \w+;$/', trim($line)) !== 1 && !in_array($kernelLine($line), $kernel, true)) {
            return false;
        }
    }

    return true;
};

/**
 * The generated toArray() of a list (or map) of maps: the item closure took `?array` and threw a TypeError at
 * an item a caller put in by hand; now it takes anything and writes a non-array item as it is. The same line
 * otherwise.
 */
$itemClosureWidened = static function (string $base, string $candidate): bool {
    if ($base === '@absent' || $candidate === '@absent') {
        return false;
    }
    $before = str_replace('static fn(?array $item): ?object => $item === null ? null : ', '@@', $base, $replacedBefore);
    $after = (string)preg_replace(
        '/static fn\(mixed \$item\): mixed => is_array\(\$item\) \? ((?:[^()]|\((?1)\))*?) : \$item(?=, )/',
        '@@$1',
        $candidate,
        -1,
        $replacedAfter,
    );

    return $replacedBefore > 0 && $replacedBefore === $replacedAfter && $before === $after;
};

/**
 * The generated laravel toArray() of a list or map of DTOs or enum cases, or of lists of DTOs: the item
 * closure was typed by the class (`static fn(?JsonSerializable $item): mixed => $item?->jsonSerialize()`,
 * `static fn(Shade $item): int|string => $item->value`, `static fn(array $row): array|object => …`) and threw a
 * TypeError at an item a caller put in by hand; now it takes anything, writes the class as before and any other
 * item as it is. Both sides are read with each closure reduced to a marker; the line must then be the same.
 */
$laravelItemClosureTotal = static function (string $base, string $candidate): bool {
    if ($base === '@absent' || $candidate === '@absent') {
        return false;
    }
    $before = (string)preg_replace(
        pattern: [
            '/static fn\(\??JsonSerializable \$item\): mixed => \$item\??->jsonSerialize\(\)/',
            '/static fn\(\??(\w+) \$item\): int\|string(?:\|null)? => \$item\??->value/',
            '/static fn\(\?array \$row\): array\|object\|null => \$row === null \? null : /',
            '/static fn\(array \$row\): array\|object => /',
        ],
        replacement: ['@@J', '@@E$1', '@@R', '@@R'],
        subject: $base,
        count: $replacedBefore,
    );
    $after = (string)preg_replace(
        pattern: [
            '/static fn\(mixed \$item\): mixed => \$item instanceof JsonSerializable \? \$item->jsonSerialize\(\) : \$item/',
            '/static fn\(mixed \$item\): mixed => \$item instanceof (\w+) \? \$item->value : \$item/',
            '/static fn\(mixed \$row\): mixed => is_array\(\$row\) \? ((?:[^()]|\((?1)\))*?) : \$row(?=, )/',
        ],
        replacement: ['@@J', '@@E$1', '@@R$1'],
        subject: $candidate,
        count: $replacedAfter,
    );

    return $replacedBefore > 0 && $replacedBefore === $replacedAfter && $before === $after;
};

/**
 * The laravel-data wire-format trait's `openApiTransformStrayItems()`, added whole: the one method of the block,
 * opened by its docblock and closed by its `return`.
 */
$strayItemsHelperAdded = static fn(string $base, string $candidate): bool => $base === '@absent'
    && preg_match('/^\h+\}\n\n\h+\/\*\*\n\h+\* What `transform\(\)` writes of an object whose list or map of `Data` \(`#\[DataCollectionOf\]`\) holds an\n/', $candidate) === 1
    && str_ends_with($candidate, "\n        return \$transformed;")
    && substr_count($candidate, 'function ') === 1
    && str_contains($candidate, 'private static function openApiTransformStrayItems(');

/**
 * True when the block reads exactly `$lines`, each line trimmed: a changed block of fixed code, whatever its indent.
 *
 * @param list<string> $lines
 */
$exactly = static fn(string $block, array $lines): bool => array_map(trim(...), explode("\n", $block)) === $lines;

/**
 * 5.4.0: the trait's `OPENAPI_MESSAGE_TEMPLATES` entries gained a first pattern that reads the subject as the
 * interpreter spells one. Every candidate line is its base line with that one pattern put first — the same
 * code, the same lazy pattern, the same template — and the pattern is the subject grammar of
 * `DtoServiceSupport::SUBJECT_PATH_PATTERN` before the base pattern's own tail.
 */
$messageTemplatesGainedASubjectPattern = static function (string $base, string $candidate): bool {
    $baseLines = explode("\n", $base);
    $candidateLines = explode("\n", $candidate);
    if (count($baseLines) !== count($candidateLines)) {
        return false;
    }
    $subject = var_export('/^' . OpenapiPhpDtoGenerator\Service\DtoServiceSupport::SUBJECT_PATH_PATTERN, true);
    $subject = substr($subject, 0, -1);
    foreach ($baseLines as $index => $baseLine) {
        if (preg_match("/^(\\h+'[a-z_0-9]+' => \\[)'\\/\\^\\(\\.\\+\\?\\)((?:[^'\\\\]|\\\\.)*)', (.*)$/", $baseLine, $parts) !== 1) {
            return false;
        }
        $expected = $parts[1] . $subject . $parts[2] . "', '/^(.+?)" . $parts[2] . "', " . $parts[3];
        if ($candidateLines[$index] !== $expected) {
            return false;
        }
    }

    return true;
};

/**
 * A changed block that reads as whole entries of a PHP array literal: what `return [<block>];` evaluates to,
 * or null where it is no such fragment (unbalanced, code, a half entry).
 *
 * @return array<array-key, mixed>|null
 */
$wholeArrayEntries = static function (string $block): ?array {
    if ($block === '@absent') {
        return null;
    }
    // Literals only, read by the tokenizer before anything is evaluated: strings, numbers, true/false/null, `=>`.
    $literal = [T_OPEN_TAG, T_WHITESPACE, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, T_DOUBLE_ARROW];
    foreach (token_get_all('<?php [' . $block . "\n];") as $token) {
        $allowed = is_string($token)
            ? in_array($token, ['[', ']', ',', '-', ';'], true)
            : in_array($token[0], $literal, true) || ($token[0] === T_STRING && in_array(strtolower($token[1]), ['true', 'false', 'null'], true));
        if (!$allowed) {
            return null;
        }
    }
    try {
        $entries = eval('return [' . $block . "\n];");
    } catch (ParseError) {
        return null;
    }

    return is_array($entries) ? $entries : null;
};

/**
 * A block whose boolean subschemas are spelled out as arrays and nothing else: `true` → `[]`, `false` →
 * `['not' => []]`, line for line, each line trimmed.
 */
$booleanSubschemasSpelledOut = static function (string $base, string $candidate): bool {
    if ($base === '@absent' || $candidate === '@absent') {
        return false;
    }
    $spelled = [];
    foreach (array_map(trim(...), explode("\n", $base)) as $line) {
        if (preg_match('/^((?:\'(?:[^\'\\\]|\\\.)*\'|\d+) => )?(true|false),$/', $line, $parts) !== 1) {
            return false;
        }
        array_push($spelled, ...($parts[2] === 'true' ? [$parts[1] . '[],'] : [$parts[1] . '[', "'not' => [],", '],']));
    }

    return array_map(trim(...), explode("\n", $candidate)) === $spelled;
};

/**
 * 5.4.0: laravel and laravel-data write an empty container by the class's wire schema wherever the class holds
 * it as the array it decoded to — a class three containers deep, a union branch of no class, a `prefixItems`
 * position, a `patternProperties` value — `EmptyContainerBySchemaWriteBackParityTest`. A changed block passes
 * when each of its lines, trimmed, is a fixed line of this checkout's laravel templates (the schema walker of
 * the shared trait, `toArray()`'s closing pass, `transform()`'s docblock and loop), a shape entry that names
 * its own property (`'tags' => '@tags',`), the transform context types, or an import; and the base side is
 * absent or made of such lines and shape entries of any shape (`'tags' => 'object',`).
 */
$laravelTemplateLines = (static function (): Closure {
    $fixed = [
        'foreach ([',
        '] as $wireName => $shape) {',
        'null|TransformationContextFactory|TransformationContext $transformationContext = null,',
        'use Spatie\LaravelData\Support\Transformation\TransformationContext;',
        'use Spatie\LaravelData\Support\Transformation\TransformationContextFactory;',
        'use JsonSerializable;',
        // The properties a class's walk reads (`OPENAPI_OPEN_OBJECT_KEYS`, `LaravelValidationRules`).
        '/**',
        '*/',
        '];',
        '* The properties whose value may hold a JSON object the wire schema leaves open, `object` where the value',
        '* itself may be one, `raw` where it builds no class: only these are read back off the request body, here',
        '* and where this class is held.',
        'public const array OPENAPI_OPEN_OBJECT_KEYS = [',
        // The `{% else %}` side of the free-form restore's loop (`withRawFreeFormObjects()`).
        'foreach (self::OPENAPI_FREE_FORM_PATHS as $path) {',
    ];
    // A template line with a value in it (`new class{% if … %}($rawObjects){% endif %} extends {{ ref }} {`) is
    // a pattern: each value any text.
    $patterns = [];
    foreach (['dto.laravel.php.twig', 'dto.laravel-data.php.twig', 'trait.laravel.shared-helpers.php.twig', 'trait.laravel.wire-format.php.twig', 'trait.laravel-data.wire-format.php.twig'] as $template) {
        foreach (explode("\n", (string)file_get_contents(dirname(__DIR__, 2) . '/templates/' . $template)) as $line) {
            if (!str_contains($line, '{{') && !str_contains($line, '{%') && !str_contains($line, '{#')) {
                // Code names `stdClass` through an import; a docblock keeps `\stdClass` as written.
                // Code names an imported class by its short name (`\Closure`, `\Illuminate\Validation\Validator`).
                array_push($fixed, trim($line), str_replace('\stdClass', 'stdClass', trim($line)), (string)preg_replace('/\\\(?:[A-Za-z_]\w*\\\)*([A-Za-z_]\w*)/', '$1', trim($line)));
            } elseif (preg_match('/^\{%[^%]*%\}$/', trim($line)) !== 1 && !str_contains($line, '{#')) {
                // An inline `{% if %}…{% endif %}` may as well have written nothing.
                foreach ([trim($line), (string)preg_replace('/\{%-? ?if .*?%\}.*?\{%-? ?endif ?-?%\}/', '', trim($line))] as $variant) {
                    $pieces = preg_split('/\{\{.*?\}\}|\{%.*?%\}/', $variant) ?: [];
                    // A line that is all value (`{{ body|raw }}`) would admit anything.
                    if (strlen(trim(implode('', $pieces))) >= 8) {
                        $patterns[] = '/^' . implode('.*?', array_map(static fn(string $piece): string => preg_quote($piece, '/'), $pieces)) . '$/';
                    }
                }
            }
        }
    }
    $fixed = array_fill_keys($fixed, true);
    // 5.3.15 lines the write of a class written empty, or keyed `0..n-1` (a property named `0`), replaced: the
    // base side only.
    $retired = array_fill_keys([
        'if (($restored[$wireName] ?? null) === [] && $this->{$propertyName} instanceof BaseData) {',
        '$restored[$wireName] = new stdClass();',
        'if ($item instanceof BaseData && ($restored[$wireName][$key] ?? null) === []) {',
        '$restored[$wireName][$key] = new stdClass();',
        '* What `json_encode()` and `response()->json()` write: `toArray()`, with an object that has nothing',
        '* to write as `{}` — the empty array `toArray()` returns would encode as `[]`.',
        'return $this->toArray() ?: (object)[];',
        'private static function openApiEmptyObjects(mixed $value, string $shape): mixed',
        'return $value === [] && !str_starts_with($shape, \'list\') ? new stdClass() : $value;',
        '$restored[$wireName] = self::openApiEmptyObjects($restored[$wireName], $shape);',
    ], true);
    $patterned = static function (string $line) use ($patterns): bool {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        return false;
    };
    // An entry of `OPENAPI_OPEN_OBJECT_KEYS`: what the property's own value may be (`DtoParts::openObjectKeyFlags()`).
    $isOpenKey = static fn(string $line): bool => preg_match('/^(?:\'[^\'\\\]*\'|\d+) => \'(?:raw )?(?:object|array)\',$/', $line) === 1;
    $isShape = static fn(string $line, bool $own): bool => preg_match('/^(?:\'(?<key>[^\'\\\]*)\'|(?<int>\d+)) => \'(?<shape>[^\'\\\]*)\',$/', $line, $entry) === 1
        && (!$own || $entry['shape'] === '@' . ($entry['key'] !== '' ? $entry['key'] : $entry['int']));
    $ours = static fn(string $block, bool $anyShape): bool => array_filter(
        array: explode("\n", $block),
        callback: static fn(string $line): bool => !array_key_exists(trim($line), $fixed)
            && !($anyShape && array_key_exists(trim($line), $retired))
            && !$isShape(trim($line), !$anyShape)
            && !$isOpenKey(trim($line))
            && preg_match('/^use (?:function \w+|Closure|stdClass|Illuminate\\\Http\\\Request|Spatie\\\LaravelData\\\[\w\\\]+);$/', trim($line)) !== 1
            && !$patterned(trim($line)),
    ) === [];

    return $ours;
})();
$emptyContainersBySchema = static fn(string $base, string $candidate): bool => $candidate !== '@absent'
    && ($base === '@absent' || $laravelTemplateLines($base, true))
    && $laravelTemplateLines($candidate, false);

/**
 * 5.4.0: where laravel walks the request body by the wire schema, the walk puts back every free-form object
 * too, and the free-form restore by paths (`withRawFreeFormObjects()`, its helpers, its call and imports) is
 * no longer written: read twice, it cost a request as much again. A changed block passes when its base side
 * is made of this checkout's laravel template lines and is that restore — its call, its methods, the imports
 * only it used, the close of the hook it alone opened — and its candidate side is absent or the walk's lines.
 */
$freeFormRestoreReadByTheWalk = static fn(string $base, string $candidate): bool => $base !== '@absent'
    && ($candidate === '@absent' || $laravelTemplateLines($candidate, false))
    && $laravelTemplateLines($base, true)
    && (str_contains($base, 'withRawFreeFormObjects') || str_contains($base, 'withRawObjects(')
        || preg_match('/^(?:\s*use function \w+;\n?)+$/', $base) === 1
        || ($candidate === '@absent' && array_diff(array_map(trim(...), explode("\n", $base)), ['});', '}', '']) === []));

/**
 * 5.4.0 (performance): the interpreter's own checks read the cheap case first — a scalar beside nothing but the
 * `x-php-around-dto` marker, a `type` that is one string, a value that is no object (nothing to normalize), a list
 * test before the list helper — and the keyword presence test is written inline. A block passes when the candidate,
 * with those rewrites taken back, is the base, or when it drops nothing but the presence helper.
 */
$interpreterCheapCaseFirst = (static function (): Closure {
    $keysOf = static fn(string $block): string => (string)preg_replace_callback(
        '/\((array_key_exists\(\'[A-Za-z]+\', \$schema\)(?: \|\| array_key_exists\(\'[A-Za-z]+\', \$schema\))+)\)/',
        static fn(array $match): string => 'KEYS[' . implode(', ', array_map(
            static fn(string $key): string => "'" . $key . "'",
            preg_match_all('/array_key_exists\(\'([A-Za-z]+)\', \$schema\)/', $match[1], $keys) > 0 ? $keys[1] : [],
        )) . ']',
        $block,
    );
    $taken = static fn(string $candidate): string => (string)preg_replace(
        [
            '/is_object\(\$value\) \? ((?:\$this->|self::)normalizeOpenApi(?:Callback|Structural)Value\(\$value(?:, \$schema)?\)) : \$value;/',
            '/is_array\(\$normalizedValue\) && array_is_list\(\$normalizedValue\) && /',
            '/&& \(is_string\(\$schema\[\'type\'\]\)\n\h+\? !(?:\$this->|self::)matchesOpenApiCallbackType\(\$normalizedValue, \$schema\[\'type\'\]\)\n\h+: (array_filter\(.*\) === \[\])\);/',
            '/^(\h*)if \(is_scalar\(\$value\) && is_string\(\$schema\[\'type\'\] \?\? null\) && \(count\(\$schema\) === 1 \|\| \(count\(\$schema\) === 2 && array_key_exists\(\'x-php-around-dto\', \$schema\)\)\)\) \{$/m',
        ],
        [
            '$1;',
            '',
            '&& $1;',
            '$1if (is_scalar($value) && count($schema) === 1 && is_string($schema[\'type\'] ?? null)) {',
        ],
        $keysOf($candidate),
    );
    $helperLines = [
        '* @param array<int, string> $keys',
        '*/',
        '/**',
        '',
        '{',
        '}',
        'private function schemaHasAnyOpenApiKey(array $schema, array $keys): bool',
        'private static function schemaHasAnyOpenApiKey(array $schema, array $keys): bool',
        'foreach ($keys as $key) {',
        'if (array_key_exists($key, $schema)) {',
        'return true;',
        'return false;',
        'return array_any($keys, fn(string $key): bool => array_key_exists($key, $schema));',
    ];

    return static fn(string $base, string $candidate): bool => ($candidate === '@absent'
        && str_contains($base, 'function schemaHasAnyOpenApiKey(')
        && array_diff(array_map(trim(...), explode("\n", $base)), $helperLines) === [])
        || ($base !== '@absent' && $candidate !== '@absent' && $base !== $candidate
            && (string)preg_replace('/(?:\$this->|self::)schemaHasAnyOpenApiKey\(\$schema, \[([^\]]*)\]\)/', 'KEYS[$1]', $base) === $taken($candidate));
})();

/**
 * 5.4.0: the verdicts a walk keeps carry no depth; each carries the levels its walk reached below ("reach"), counted
 * from 128 levels on, and is taken again at a depth only where those levels stay short of the limit there — a member
 * one composition level deeper judged the same value again at every level. Laravel's walks run while a class is built
 * (`openApiBuildScope()`) keep the subtrees they accepted, so a union of classes asks each level once. A block
 * passes when every code line of its base side is still there and every code line of its candidate side is one of
 * the walk's lines below; comments are free.
 */
$walkVerdictsWithReach = (static function (): Closure {
    $walkLines = array_fill_keys([
        'if (!is_string($schema[\'x-openapi-recurse\'] ?? null) || !property_exists(self::class, \'openApiWalkVerdicts\') || self::$openApiWalkVerdicts[0] === 0) {',
        'if (!is_string($schema[\'x-openapi-recurse\'] ?? $schema[\'x-php-def\'] ?? $schema[\'x-php-schema-of\'] ?? null) || !property_exists(self::class, \'openApiWalkVerdicts\') || self::$openApiWalkVerdicts[0] === 0) {',
        'return self::validateOpenApiNodeUnchecked($value, $schema, $path, $depth);',
        '}',
        '$verdicts = &self::$openApiWalkVerdicts;',
        '$verdicts = &self::openApiWalkVerdicts();',
        '$work = ++$verdicts[2];',
        '$key = null;',
        'if (array_key_exists($path, $verdicts[1])) {',
        '$key = self::openApiVerdictKey($schema);',
        '$known = $verdicts[1][$path][$key] ?? [];',
        '$knownCount = count($known);',
        'for ($index = 0; $index < $knownCount; $index += 3) {',
        '$reached = $depth + $known[$index + 2];',
        'if ($known[$index] === $value && $reached < self::OPENAPI_MAX_VALIDATION_DEPTH) {',
        'if ($reached > $verdicts[3] && $reached >= 128) {',
        '$verdicts[3] = $reached;',
        'return $known[$index + 1];',
        '$deepestOutside = $verdicts[3];',
        '$verdicts[3] = 0;',
        '$failures = self::validateOpenApiNodeUnchecked($value, $schema, $path, $depth);',
        '$reach = max($verdicts[3], 127) - $depth;',
        'if ($verdicts[3] < $deepestOutside) {',
        '$verdicts[3] = $deepestOutside;',
        'if ($verdicts[2] - $work >= 16) {',
        'if (!array_key_exists($path, $verdicts[1])) {',
        '$verdicts[1][$path] = [];',
        '} else {',
        '$key ??= self::openApiVerdictKey($schema);',
        'if (count($verdicts[1][$path][$key] ?? []) < 24) {',
        '$verdicts[1][$path][$key][] = $value;',
        '$verdicts[1][$path][$key][] = $failures;',
        '$verdicts[1][$path][$key][] = $reach;',
        'return $failures;',
        '} finally {',
        'if (--$verdicts[0] === 0) {',
        '$verdicts = [0, [], 0, 0, 0, []];',
        '} elseif ($verdicts[3] < $deepestOutside) {',
        'if ($depth >= 128) {',
        'if (property_exists(self::class, \'openApiWalkVerdicts\') && $depth > self::$openApiWalkVerdicts[3]) {',
        'self::$openApiWalkVerdicts[3] = $depth;',
        'if ($depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {',
        'throw new OverflowException($path . \' exceeds maximum validation depth.\');',
        'if ($failures === [] && $verdicts[4] > 0 && $verdicts[2] - $work >= 16 && is_string($schema[\'x-openapi-recurse\'] ?? null) && !array_key_exists(\'x-openapi-fold-of\', $schema) && defined(self::class . \'::OPENAPI_RECURSIVE_SCHEMAS\') && is_array(self::OPENAPI_RECURSIVE_SCHEMAS[$schema[\'x-openapi-recurse\']] ?? null)) {',
        '$fold = self::OPENAPI_RECURSIVE_SCHEMAS[$schema[\'x-openapi-recurse\']];',
        '$asItsFold = true;',
        'foreach ($schema as $keyword => $beside) {',
        '$asItsFold = $asItsFold && ($keyword === \'x-openapi-recurse\' || (array_key_exists($keyword, $fold) && $fold[$keyword] === $beside));',
        'if ($asItsFold) {',
        '$foldKey = self::openApiVerdictKey([\'x-openapi-recurse\' => $schema[\'x-openapi-recurse\']]);',
        '$verdicts[5][$foldKey][] = $value;',
        'if (count($verdicts[5][$foldKey]) > 64) {',
        'array_shift($verdicts[5][$foldKey]);',
        'if ($verdicts[4] > 0 && count($schema) === 1 && is_string($schema[\'x-openapi-recurse\'] ?? null)) {',
        // A build looks up what it accepted below the walk's entry too, and keeps a fold another class holds by its
        // marker (`RecursiveUnionMemberBuildParityTest`).
        'if ($verdicts[4] > 0 && is_string($schema[\'x-openapi-recurse\'] ?? null) && (count($schema) === 1 || (count($schema) === 2 && is_string($schema[\'x-openapi-fold-of\'] ?? null)))) {',
        'if ($failures === [] && $verdicts[4] > 0 && $verdicts[2] - $work >= 16 && is_string($schema[\'x-openapi-recurse\'] ?? null)) {',
        '$foldKey = null;',
        'if (count($schema) === 2 && is_string($schema[\'x-openapi-fold-of\'] ?? null)) {',
        '$foldKey = self::openApiVerdictKey($schema);',
        '} elseif (!array_key_exists(\'x-openapi-fold-of\', $schema) && defined(self::class . \'::OPENAPI_RECURSIVE_SCHEMAS\') && is_array(self::OPENAPI_RECURSIVE_SCHEMAS[$schema[\'x-openapi-recurse\']] ?? null)) {',
        '$foldKey = $asItsFold ? self::openApiVerdictKey([\'x-openapi-recurse\' => $schema[\'x-openapi-recurse\']]) : null;',
        'if ($foldKey !== null) {',
        '$accepted = $verdicts[5][self::openApiVerdictKey($schema)] ?? [];',
        'for ($index = count($accepted) - 1; $index >= 0; $index--) {',
        'if ($accepted[$index] === $value) {',
        'return [];',
        '++$verdicts[0];',
        'if ($verdicts[0] === $verdicts[4]) {',
        '$verdicts[1] = [];',
    ], true);
    $codeLines = static fn(string $block): array => array_values(array_filter(
        array: array_map(static fn(string $line): string => trim(str_replace('$this->', 'self::', $line)), explode("\n", $block)),
        callback: static fn(string $line): bool => $line !== '' && !str_starts_with($line, '//'),
    ));

    return static fn(string $base, string $candidate): bool => $candidate !== '@absent'
        && ($base === '@absent' || array_diff($codeLines($base), $codeLines($candidate)) === [])
        && $codeLines($candidate) !== []
        && array_filter($codeLines($candidate), static fn(string $line): bool => !array_key_exists($line, $walkLines)) === [];
})();

/**
 * 5.4.0: a laravel class whose hydration asks a walk which member of a union of classes to build runs that build in
 * `openApiBuildScope()`, so the walks keep the subtrees they accepted. Before it, `openApiArraysAt()` turns the empty
 * objects the members of a class hold into the arrays `fromValidated()` takes. A block passes when its candidate side,
 * that line and the scope's lines and comments taken out and indented one level less, is its base side.
 */
$withoutBuildScope = static function (string $candidate): string {
    $lines = explode("\n", $candidate);
    $kept = [];
    $inside = false;
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === 'self::openApiBuildScope(true);' || $trimmed === 'try {') {
            $inside = $inside || $trimmed === 'try {';
            continue;
        }
        if (str_starts_with($trimmed, '//') && !$inside) {
            continue;
        }
        if (!$inside && preg_match('/^\$data = self::openApiArraysAt\(\$data, \[(?:\'[^\']+\' => \d+(?:, )?)+\]\);$/', $trimmed) === 1) {
            continue;
        }
        if ($trimmed === '} finally {') {
            break;
        }
        $kept[] = str_starts_with($line, '    ') ? substr($line, 4) : $line;
    }

    return implode("\n", $kept);
};
$buildInItsScope = static fn(string $base, string $candidate): bool => str_starts_with(trim($base), '$dto = new self(')
    && str_contains($candidate, 'self::openApiBuildScope(true);')
    && str_contains($candidate, 'self::openApiBuildScope(false);')
    && $withoutBuildScope($candidate) === $base;

/**
 * 5.4.0: beside a map a laravel tag arm builds its member only where the member's schema accepts the object
 * (`'Kitten' => ((…) ? Kitten::fromValidated($data['p']) : $data['p'])`). A block passes when its candidate side,
 * out of `openApiBuildScope()` and with each such arm read as the plain build, is its base side or the tag dispatch
 * that replaced the base's `match (true)`.
 */
$taggedMemberWhereItFits = static function (string $base, string $candidate) use ($withoutBuildScope): bool {
    if (!str_starts_with(trim($base), '$dto = new self(') || !str_contains($candidate, 'self::openApiBuildScope(true);')) {
        return false;
    }
    $plain = preg_replace(
        '/(\'[^\']*\' => )\(\(.*?\) \? (\w+::fromValidated\((\$data\[\'[^\']+\'\])\)) : \3\)/',
        '$1$2',
        $withoutBuildScope($candidate),
    );
    if (!is_string($plain) || $plain === $withoutBuildScope($candidate)) {
        return false;
    }

    return $plain === $base
        || (str_contains($base, 'match (true) {')
            && preg_match('/match \(\$data\[\'[^\']+\'\]\[\'[^\']+\'\] \?\? null\) \{ (?:\'[^\']*\' => \w+::fromValidated\(\$data\[\'[^\']+\'\]\), )+default => \$data\[\'[^\']+\'\] \}/', $plain) === 1
            && substr_count($plain, "\n") === substr_count($base, "\n"));
};

return [
    [
        'id' => 'symfony-untyped-required-mixed',
        'side' => 'generator',
        'mode' => 'symfony',
        'reason' => '5.4.0: a required property of no fixed type is an untyped constructor parameter with '
            . '`@param mixed` — a native `mixed` let the Symfony serializer pass `null` for a missing key.',
        'base' => '/^(\h+mixed \$\w+,\n?)+$/',
        'candidate' => '/^(\h+\$\w+,\n?)+$/',
    ],
    [
        'id' => 'symfony-untyped-required-mixed-docblock',
        'side' => 'generator',
        'mode' => 'symfony',
        'reason' => 'the docblock that types the untyped parameters above as `mixed`.',
        'base' => '/^@absent$/',
        // a docblock of its own, or lines added to the constructor's existing one
        'candidate' => '/^(\h+\/\*\*\n)?\h+\* @param mixed \$\w+(\n\h+\* @param mixed \$\w+)*(\n\h+\*\/)?$/',
    ],
    [
        'id' => 'allof-single-ref-array-alias-is-a-list',
        'side' => 'generator',
        'mode' => ['symfony', 'laravel', 'laravel-data', 'yii3'],
        'doc' => '/^g-example-3\.0$/',
        'where' => '/^Pegboard\.php$/',
        'reason' => '5.4.0: `rows: {$ref: PegRow}` where PegRow is `allOf: [{$ref: PegHead}]` and PegHead an '
            . 'array was typed as a class PegHead no run writes; now the list it is. The demo corpus\'s case for '
            . 'it (Pegboard); the same shape drawn by a fuzz document is a new record to review.',
    ],
    [
        'id' => 'collection-stream-refusal-validation-failed',
        'side' => 'runtime',
        'where' => '/ (coll|collNull|ndjson|seq|psr7Stream|collection \w+)$/',
        'reason' => '5.4.0: a refused collection element or stream record throws ValidationFailedException '
            . '(violations as data) instead of a bare RuntimeException; the message is unchanged.',
        'check' => $refusalNowValidationFailed,
    ],
    [
        'id' => 'cross-collection-stream-refusal-validation-failed',
        'side' => ['cross-base-dtos', 'cross-candidate-dtos'],
        'where' => '/ (collection|stream)$/',
        'reason' => 'the same exception change, seen as DTOs of one version on the services of the other.',
        'check' => $refusalNowValidationFailed,
    ],
    [
        'id' => 'format-kernel-follows-the-kernel',
        'side' => 'generator',
        'mode' => ['symfony', 'laravel', 'laravel-data', 'yii3'],
        'where' => '/(^|\/)OpenApi(Symfony|Laravel|Yii3)(FormatChecks|Validation)\.php$/',
        'reason' => '5.4.0: the format checks of the kernel (`DtoSchemaKeywords`) were rewritten — uri, '
            . 'uri-reference, iri, iri-reference by RFC 3986/3987, uri-template by RFC 6570, hostname and '
            . 'idn-hostname by IDNA2008, time with a leap second and a lowercase z, idn-email — and every trait '
            . 'carries a copy of those methods. A changed block must be made of lines of the 5.3.15 kernel '
            . '(base side) and of the CURRENT kernel source (candidate side), or imports.',
        'check' => static fn(string $base, string $candidate): bool => $kernelBefore !== [] && $kernelNow !== []
            && $onlyKernelLines($base, $kernelBefore)
            && $onlyKernelLines($candidate, $kernelNow),
    ],
    [
        'id' => 'property-names-key-escaped',
        'side' => 'generator',
        'mode' => ['symfony', 'laravel', 'laravel-data', 'yii3'],
        'where' => '/(^|\/)OpenApi(Symfony|Laravel|Yii3)Validation\.php$/',
        'reason' => '5.4.0: a `propertyNames` failure names the key in quotes with a quote or backslash in it '
            . 'escaped, as a member name is — the subject stays a path for any key.',
        'base' => '/^\h+\$memberErrors = (\$this->|self::)validateOpenApiNode\(\$propertyName, \$schema\[\'propertyNames\'\], sprintf\(\'%s key "%s"\', \$path, \$propertyName\), \$depth \+ 1\);$/',
        'candidate' => '/^\h+\/\/ The key in quotes[^\n]*\n\h+\$keySubject = sprintf\(\'%s key "%s"\', \$path, str_replace\([^\n]*\$propertyName\)\);\n\h+\$memberErrors = (\$this->|self::)validateOpenApiNode\(\$propertyName, \$schema\[\'propertyNames\'\], \$keySubject, \$depth \+ 1\);$/',
    ],
    [
        'id' => 'hand-built-item-closure-widened',
        'side' => 'generator',
        'mode' => ['runtime', 'laravel', 'laravel-data'],
        'reason' => '5.4.0: toArray() of a list or map of maps no longer throws a TypeError on an item that '
            . 'is not an array (a DTO built by hand): the item goes out as it is and validation names it.',
        'check' => $itemClosureWidened,
    ],
    [
        'id' => 'hand-built-item-closure-import',
        'side' => 'generator',
        'mode' => ['runtime', 'laravel', 'laravel-data'],
        'reason' => 'the `is_array` the widened item closure above calls, imported.',
        'base' => '/^@absent$/',
        'candidate' => '/^use function is_array;$/',
    ],
    [
        'id' => 'hand-built-item-no-type-error',
        'side' => 'runtime',
        'where' => '/ hand (assoc|object) (toArray|json|validate)$/',
        'reason' => 'the runtime face of the change above: a probe DTO built by hand with a non-array item '
            . 'was a TypeError from the toArray() item closure; now it is a value or a validation verdict.',
        'base' => '/^EXC TypeError: \S+::\{closure:\S+::toArray\(\):\d+\}\(\): Argument #1 \(\$item\) must be of type \?array, \w+ given$/',
        'candidate' => '/^(?!EXC TypeError)/',
    ],
    [
        'id' => 'laravel-item-closure-total',
        'side' => 'generator',
        'mode' => 'laravel',
        'reason' => '5.4.0: toArray() of a list or map of DTOs or enum cases (or of lists of DTOs) no longer throws '
            . 'a TypeError on an item that is not the class (a DTO built by hand): the item goes out as it is.',
        'check' => $laravelItemClosureTotal,
    ],
    [
        'id' => 'laravel-data-stray-items-call',
        'side' => 'generator',
        'mode' => 'laravel-data',
        'reason' => '5.4.0: transform() of a class with a list or map of `Data` writes an item that is no `Data` (a '
            . 'DTO built by hand) as it is, where laravel-data threw a TypeError; the valid object takes the old path.',
        'base' => '/^@absent$/',
        'candidate' => '/^\h+\$withStrayItems = self::openApiTransformStrayItems\(\$this, \[\n(?:\h+\'(?:[^\'\\\\\n]|\\\.)*\' => \'(?:[^\'\\\\\n]|\\\.)*\',\n)+\h+\], \$transformationContext\);\n\h+if \(\$withStrayItems !== null\) \{\n\h+return \$withStrayItems;\n\h+\}\n*$/',
    ],
    [
        'id' => 'laravel-data-stray-items-docblock',
        'side' => 'generator',
        'mode' => 'laravel-data',
        'reason' => 'the transform() docblock lines that say so.',
        'base' => '/^@absent$/',
        'candidate' => '/^\h+\* An item of a list or map of `Data` that is no `Data` — put there by hand — goes out as it is:\n\h+\* laravel-data transforms each one as a `Data`, and threw a TypeError at it\.\n\h+\*$/',
    ],
    [
        'id' => 'laravel-data-stray-items-helper',
        'side' => 'generator',
        'mode' => 'laravel-data',
        'reason' => 'the wire-format trait method those transform() calls go through.',
        'where' => '/(^|\/)OpenApiLaravelDataWireFormat\.php$/',
        'check' => $strayItemsHelperAdded,
    ],
    [
        'id' => 'laravel-data-stray-items-imports',
        'side' => 'generator',
        'mode' => 'laravel-data',
        'reason' => 'the classes and functions that trait method names, imported.',
        'where' => '/(^|\/)OpenApiLaravelDataWireFormat\.php$/',
        'base' => '/^@absent$/',
        'candidate' => '/^(?:use ReflectionObject;\nuse Spatie\\\LaravelData\\\Contracts\\\BaseData;|use Spatie\\\LaravelData\\\Support\\\Transformation\\\TransformationContext;\nuse Spatie\\\LaravelData\\\Support\\\Transformation\\\TransformationContextFactory;|use function array_filter;|use function count;)$/',
    ],
    [
        'id' => 'yii3-same-type-union-typed',
        'side' => 'generator',
        'mode' => 'yii3',
        'reason' => '5.4.0: a union whose members all name one type (`anyOf: [{type: integer, …}, {type: '
            . 'integer}]`) gets that type\'s native rule, as a lone member did — without it the cast turned `1` '
            . 'into `"1"`, which a string member then took. Added lines only: the rule attributes and their imports.',
        'base' => '/^@absent$/',
        'candidate' => '/^(use Yiisoft\\\(Validator|Hydrator)\\\[\w\\\]+;\n?|\h+#\[(Integer|Number|StringValue|BooleanValue)\(skipOnEmpty: new WhenNull\(\)\)\]\n?|\h+#\[Validate\(.*\bnew (Integer|Number|StringValue|BooleanValue)\(.*\)\]\n?)+$/',
    ],
    [
        'id' => 'interpreter-digit-pattern-guard',
        'side' => 'generator',
        'reason' => '5.4.0: a `patternProperties` pattern that reads as an integer (`"1"`) is an int key once decoded; the interpreter skipped it as no string, so it matched no key — `additionalProperties: false` and `unevaluatedProperties: false` refused what it named. Now read as the string it is.',
        'check' => static fn(string $base, string $candidate): bool => $exactly($base, ['if (!is_string($pattern) || !is_array($propertySchema)) {'])
            && $exactly($candidate, ['if (!is_array($propertySchema)) {']),
    ],
    [
        'id' => 'interpreter-digit-pattern-cast',
        'side' => 'generator',
        'reason' => 'the same: the cast and its comment.',
        'check' => static fn(string $base, string $candidate): bool => $base === '@absent'
            && $exactly($candidate, ['// A pattern that reads as an integer ("1") is an int key: read as the string it is.', '$pattern = (string)$pattern;']),
    ],
    [
        'id' => 'interpreter-digit-pattern-annotation',
        'side' => 'generator',
        'reason' => 'the same, in the annotation walk `unevaluatedProperties` asks.',
        'check' => static fn(string $base, string $candidate): bool => (
            $exactly($base, ['if (!is_string($pattern)) {', 'continue;', '}', '$regex = $this->delimitOpenApiPattern($pattern);'])
                && $exactly($candidate, ['// A pattern that reads as an integer ("1") is an int key: read as the string it is.', '$regex = $this->delimitOpenApiPattern((string)$pattern);'])
        ) || (
            $exactly($base, ['if (!is_string($pattern)) {', 'continue;', '}', '$regex = self::delimitOpenApiPattern($pattern);'])
                && $exactly($candidate, ['// A pattern that reads as an integer ("1") is an int key: read as the string it is.', '$regex = self::delimitOpenApiPattern((string)$pattern);'])
        ),
    ],
    [
        'id' => 'interpreter-subject-read-whole-templates',
        'side' => 'generator',
        'reason' => '5.4.0: the trait reads a failure back off its sentence with the subject spelled as the interpreter spells one first, so a property whose name spells a template (`e length must be at most 3 characters`) is no longer cut at its words — the error key, violation path and own-words sentence named `f."e` before.',
        'check' => $messageTemplatesGainedASubjectPattern,
    ],
    [
        'id' => 'interpreter-subject-read-whole-reader',
        'side' => 'generator',
        'reason' => 'the same: openApiViolation() tries the subject pattern of every code, then the lazy one; its docblock says so.',
        'check' => static fn(string $base, string $candidate): bool => (
            $exactly($base, ['* Every failure the interpreter reports, by code: the pattern that reads its sentence back, and the', '* sentence it leaves the trait with — `sprintf()` formats, the subject first.'])
                && $exactly($candidate, ['* Every failure the interpreter reports, by code: the patterns that read its sentence back — the', '* subject spelled as the interpreter spells one, then any subject — and the sentence it leaves the', '* trait with — `sprintf()` formats, the subject first.'])
        ) || (
            $exactly($base, ['* @var array<string, array{0: string, 1: string}>'])
                && $exactly($candidate, ['* @var array<string, array{0: string, 1: string, 2: string}>'])
        ) || (
            $exactly($base, ['foreach (self::OPENAPI_MESSAGE_TEMPLATES as $code => [$pattern, $template]) {', 'if (preg_match($pattern, $error, $match) === 1) {', '$params = array_values(array_slice($match, 2));', '$message = sprintf($template, $match[1], ...$params);'])
                && $exactly($candidate, ['foreach ([0, 1] as $kind) {', 'foreach (self::OPENAPI_MESSAGE_TEMPLATES as $code => $entry) {', 'if (preg_match($entry[$kind], $error, $match) === 1) {', '$params = array_values(array_slice($match, 2));', '$message = sprintf($entry[2], $match[1], ...$params);'])
        ) || (
            $exactly($base, ['return [\'code\' => (string)$code, \'subject\' => $match[1], \'params\' => $params, \'message\' => str_ends_with($message, \'.\') ? $message : $message . \'.\'];'])
                && $exactly($candidate, ['return [\'code\' => (string)$code, \'subject\' => $match[1], \'params\' => $params, \'message\' => str_ends_with($message, \'.\') ? $message : $message . \'.\'];', '}'])
        ),
    ],
    [
        'id' => 'laravel-inline-class-fold-shared',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'reason' => '5.4.0: an inline object class whose property schema keeps a keyword its fold also states (`properties`, '
            . '`required`, `type`) points at its fold in `OPENAPI_RECURSIVE_SCHEMAS` (already written there) instead of '
            . 'writing it out again: a chain of N such classes wrote N^3 bytes. The base block is whole schema entries; '
            . 'the candidate the one marker line. Checked as equal, marker resolved, over every changed class of the '
            . 'corpus when written.',
        'check' => static fn(string $base, string $candidate): bool => preg_match('/^\h*\'x-openapi-recurse\' => \'[\w\\\]+(@rules)?\',$/', $candidate) === 1
            && ($base === '@absent' || $wholeArrayEntries($base) !== null),
    ],
    [
        'id' => 'laravel-inline-class-fold-shared-rest',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'reason' => 'the same: the rest of the written-out fold, whole entries the marker above stands for.',
        'check' => static fn(string $base, string $candidate): bool => $candidate === '@absent' && $wholeArrayEntries($base) !== null,
    ],
    [
        'id' => 'laravel-stored-fold-boolean-subschema-spelled-out',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'reason' => '5.4.0: `OPENAPI_RECURSIVE_SCHEMAS` spells a boolean subschema as the class\'s own constraints do '
            . '(`expandBooleanSubschemasForInterpreter()`): the walk skips a non-array `contains`, `dependentSchemas` or '
            . '`propertyNames`, so a stored `false` refused nothing there.',
        'check' => $booleanSubschemasSpelledOut,
    ],
    [
        'id' => 'laravel-stored-fold-boolean-subschema-spelled-out-split',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'reason' => 'the same, where the diff lays the new lines of a spelled-out `false` beside the old ones instead of '
            . 'over them: nothing but the lines of `[\'not\' => []]` and of `[]` added, or `true,`/`false,` taken away.',
        'check' => static fn(string $base, string $candidate): bool => ($base === '@absent' && $onlyLinesOf($candidate, ["'not' => [],", '],', '[', '[],']))
            || ($candidate === '@absent' && $onlyLinesOf($base, ['true,', 'false,'])),
    ],
    [
        'id' => 'yii3-email-ip-judged-by-the-kernel',
        'side' => 'generator',
        'mode' => ['yii3'],
        'reason' => '5.4.0: yii3 judges `email`, `ipv4` and `ipv6` by the kernel (`DtoSchemaKeywords`) as every other mode '
            . 'does, not by yiisoft\'s `Email`/`Ip`, which refused `user@[127.0.0.1]` and `fe80::1%eth0` the kernel takes '
            . '(KernelFormatParityTest): the attribute and its import go, the `format` comes into the interpreter '
            . 'constraints. Nothing else may change in such a block.',
        'check' => static fn(string $base, string $candidate): bool => ($candidate === '@absent' && preg_match('/^(\h+#\[(Email|Ip)\(skipOnEmpty: new When(Null|Empty)\(\)\)\]|use Yiisoft\\\Validator\\\Rule\\\(Email|Ip);)$/', $base) === 1)
            || ($base === '@absent' && preg_match('/^\h+\'format\' => \'(email|ipv4|ipv6)\',$/', $candidate) === 1)
            || (preg_match('/^(\h+)(\'[^\'\n]+\') => \[\],$/', $base, $was) === 1
                && preg_match('/^' . preg_quote($was[1] . $was[2], '/') . ' => \[\n\h+\'format\' => \'(email|ipv4|ipv6)\',\n' . preg_quote($was[1], '/') . '\],$/', $candidate) === 1),
    ],
    [
        'id' => 'symfony-anyof-format-judged-by-the-kernel',
        'side' => 'generator',
        'mode' => ['symfony'],
        'reason' => '5.4.0: inside an `anyOf` branch Symfony judged `hostname`, `uuid`, `ipv4`/`ipv6` with `Assert\Hostname`, '
            . '`Assert\Regex` and `Assert\Ip` under `Assert\AtLeastOneOf`: `r3---sn-abc.googlevideo.com` and `xn--ls8h.la` '
            . 'refused, `example.com.` taken, the kernel the other way round (KernelFormatParityTest). Such an `anyOf` goes '
            . 'to the interpreter as every other path does: the attribute goes, the `anyOf` comes into the constraints '
            . '(or the class\'s `anyOf`, already there, is read before its `type`).',
        'check' => static fn(string $base, string $candidate): bool => ($candidate === '@absent' && preg_match('/^\h+#\[Assert\\\AtLeastOneOf\(\[.*new Assert\\\(Hostname\(|Ip\(|Regex\(pattern: \'\/\^\[0-9a-fA-F\]\{8\}-).*\]\)\]$/', $base) === 1)
            || ($base === '@absent' && $candidate !== '@absent' && trim($candidate) === "'type' => 'object',")
            || ($candidate === '@absent' && trim($base) === "'type' => 'object',")
            || (($base === '@absent' || preg_match('/^\h+\'[^\'\n]+\' => \[\],$/', $base) === 1)
                && str_contains($candidate, "'anyOf' => [")
                && preg_match('/\'format\' => \'(hostname|idn-hostname|uuid|ipv4|ipv6|email|idn-email|uri|uri-reference|iri|iri-reference|url)\',/', $candidate) === 1),
    ],
    [
        'id' => 'yii3-ref-branch-points-at-its-fold',
        'side' => 'generator',
        'mode' => ['yii3'],
        'reason' => '5.4.0: a union branch naming a class by `$ref` was written out in yii3, the class\'s own branches '
            . 'inside it, so every class of a chain carried the whole tail (668 KB at 20 classes, 3224 KB at 40). The '
            . 'class now holds its fold once (`OPENAPI_RECURSIVE_SCHEMAS`) and the branch points at it '
            . '(`x-openapi-fold-of`) with the fold\'s own scalar keywords beside, which the walk reads before it '
            . 'enters a branch; the trait reads the fold off that class (`openApiFoldEntered()`). Verdicts and '
            . 'messages: identical on the whole differential corpus (59948 yii3 bodies, with and without folds). '
            . 'Whether a class holds its fold is decided by its own schema alone — a component whose fold is 512 '
            . 'serialized bytes or more — so a class shared through `--ref` is written alike for every document; a '
            . 'class pointing at a fold names the entry only the new trait has (`validateOpenApiConstraintsReadingFolds`), '
            . 'and an older trait copy beside it is refused instead of judging the branch by its `type` alone.',
        'check' => static fn(string $base, string $candidate): bool => ($base === '@absent' && preg_match('/^(use (LogicException|ReflectionClassConstant|ReflectionException);|use function get_debug_type;)(\n(use (LogicException|ReflectionClassConstant|ReflectionException);|use function get_debug_type;))*$/', $candidate) === 1)
            || ($base === '@absent' && str_contains($candidate, 'private function openApiFoldEntered(array $schema, string $path): array'))
            || ($base === '@absent' && str_contains($candidate, 'private function validateOpenApiConstraintsReadingFolds(mixed $value, Callback $rule, ValidationContext $context): Result')
                && str_contains($candidate, 'return $this->validateOpenApiConstraints($value, $rule, $context);'))
            || (trim($base) === "#[Callback(method: 'validateOpenApiConstraints')]" && trim($candidate) === "#[Callback(method: 'validateOpenApiConstraintsReadingFolds')]")
            || (preg_match('/\$recursiveRef = \$(schema|branch)\[\'x-openapi-recurse\'\] \?\? null;/', $base) === 1 && str_contains($candidate, '$this->openApiFoldEntered('))
            || (str_contains($candidate, "'x-openapi-fold-of' => '") && !str_contains($base, "'x-openapi-fold-of'"))
            // The class's own fold, after the constant before it (whose closing lines the hunk starts with).
            || ($base === '@absent' && preg_match('/^(\h+\],\n)*(\h+\];\n\n)?(\h+\/\*\*\n\h+\* The schemas a `x-openapi-recurse` marker re-enters|\h+\'[A-Za-z0-9_]+\' => \[\n)/', $candidate) === 1 && str_contains($candidate, "'x-php-around-dto' => true,"))
            // The class written out, where the marker now stands: its object keywords and their subschemas.
            || ($candidate === '@absent'
                && preg_match('/^\h+\'(required|properties|patternProperties|additionalProperties|minProperties|maxProperties|propertyNames|dependentRequired)\' => /', $base) === 1
                && str_contains($base, "'x-php-around-dto' => true,")
                && preg_match('/^(\h+(\'[^\'\n]*\' => .*|\'[^\'\n]*\',|-?[0-9.eE+]+,|true,|false,|NULL,|\],|\[))(\n\h+(\'[^\'\n]*\' => .*|\'[^\'\n]*\',|-?[0-9.eE+]+,|true,|false,|NULL,|\],|\[))*$/', $base) === 1),
    ],
    [
        'id' => 'framework-folds-held-once',
        'side' => 'generator',
        'mode' => ['symfony', 'laravel', 'laravel-data', 'yii3'],
        'reason' => '5.4.0: the interpreter constants of a run\'s framework classes are written once every class has '
            . 'rendered (`SharedSchemaFolds`), placed by the type graph alone (`SharedSchemaFoldPass`). A class whose '
            . 'folds grow with its nesting holds each large subschema once and points at a fold of a class it already '
            . 'reaches that holds the same schema (`x-openapi-fold-of`, `openApiFoldEntered()` now in every framework '
            . 'trait); unrelated classes never share a fold, and a class is written alike whichever run writes it. A '
            . 'class reaching only small folds keeps reading its own; a fold nothing reaches is no longer written; an '
            . 'array nested 16 deep is written on one line. A class that reads another\'s folds demands '
            . '`openApiFoldsReadable()` of its trait — symfony\'s class-level `Callback`, the first line of Laravel\'s '
            . '`withValidator()` — so a stale trait copy fails every body loudly instead of judging the pointed-at '
            . 'branch by its `type` alone. A chain of 40 inline objects wrote 22-25 MB in each framework mode, now '
            . '0.8-2.8 MB; a soak document whose classes no longer loaded in 128 MB loads. The generator side only: '
            . 'every verdict and message of the corpus is unchanged (the verdict sides have no entry for it).',
        'check' => static fn(string $base, string $candidate): bool => ($base === '@absent' && preg_match('/^(use (LogicException|ReflectionClassConstant|ReflectionException);|use function (get_debug_type|array_intersect_key);)(\n(use (LogicException|ReflectionClassConstant|ReflectionException);|use function (get_debug_type|array_intersect_key);))*$/', $candidate) === 1)
            || ($base === '@absent' && preg_match('/private (static )?function openApiFoldEntered\(array \$schema, string \$path\): array/', $candidate) === 1)
            || (preg_match('/\$recursiveRef = \$(schema|branch)\[\'x-openapi-recurse\'\] \?\? null;/', $base) === 1 && preg_match('/(\$this->|self::)openApiFoldEntered\(/', $candidate) === 1)
            || (trim($base) === "#[Callback(method: 'validateOpenApiConstraints')]" && trim($candidate) === "#[Callback(method: 'validateOpenApiConstraintsReadingFolds')]")
            || ($base === '@absent' && str_contains($candidate, 'private function validateOpenApiConstraintsReadingFolds('))
            || ($base === '@absent' && in_array(trim($candidate), ['self::openApiFoldsReadable();', "#[\\Symfony\\Component\\Validator\\Constraints\\Callback('openApiFoldsReadable')]"], true))
            || (($foldsConstantBlock($base) || $onlyInterpreterLiteral($base)) && ($foldsConstantBlock($candidate) || $onlyInterpreterLiteral($candidate))),
    ],
    [
        'id' => 'laravel-data-transform-finds-unmapped-names',
        'side' => 'generator',
        'mode' => ['laravel-data'],
        'reason' => '5.4.0: asked not to map the property names (`withPropertyNameMapping(false)`), laravel-data writes '
            . 'each value under its PHP name, and the class\'s own `transform()` looked for it under the wire name: an '
            . 'empty object went out as `[]`, a date-time lost its microseconds, a stray item of a `Data` list was lost '
            . '(HandBuiltDataItemTest). The class names its wire => PHP names once, and each step looks the key up there. '
            . 'With the mapping on the array is empty and nothing changes.',
        'check' => static fn(string $base, string $candidate): bool => $base === '@absent'
            && (trim($candidate) === '$wireName = $outputKeys[$wireName] ?? $wireName;'
                // The names, and where the class is new to the stray-item call as well, that call after them.
                || (preg_match('/^\h+\/\/ Asked not to map the property names, laravel-data writes each value under its PHP name: the\n\h+\/\/ steps below look for it there\.\n\h+\$outputKeys = \(\$transformationContext\?->mapPropertyNames \?\? true\) \? \[\] : \[(\n\h+(\'[^\'\n]*\'|-?\d+) => \'[A-Za-z0-9_]+\',)+\n\h+\];(?<rest>\n.*)?$/s', $candidate, $names) === 1
                    && (($names['rest'] ?? '') === ''
                        || preg_match('/^\n\h+\$withStrayItems = self::openApiTransformStrayItems\(\$this, \[\n(?:\h+\'(?:[^\'\\\\\n]|\\\.)*\' => \'(?:[^\'\\\\\n]|\\\.)*\',\n)+\h+\], \$transformationContext\);\n\h+if \(\$withStrayItems !== null\) \{\n\h+return \$withStrayItems;\n\h+\}\n*$/', $names['rest']) === 1))),
    ],
    [
        'id' => 'laravel-data-morph-tags-read-first',
        'side' => 'generator',
        'mode' => ['laravel-data'],
        'reason' => '5.4.0: laravel-data 4.24 resolves a discriminated union below the body while it builds its rules, '
            . 'before `validate()` / `withValidator()`, and cut a fractional tag (`2.5`) to an `int` in its '
            . '`DataMorphClassResolver` — a deprecation, a `TypeError` under a throwing handler. The holder refuses such '
            . 'a tag in `prepareForPipeline()` by a tags-only pass of its morph walk (`$tagsOnly`), and the tag check '
            . 'takes a whole float only. Nothing else of the walk changes: with `$tagsOnly` taken out, each changed '
            . 'line is the old one. The refusal names every other error beside the tag, by the wire judge on the payload '
            . 'as decoded, as 5.3.15 did through the rules — `FractionForAnIntegerParityTest`.',
        'check' => static function (string $base, string $candidate): bool {
            $withoutTagsOnly = str_replace([', bool $tagsOnly = false)', ', $tagsOnly)', '$tagsOnly || ', '!$tagsOnly && '], [')', ')', '', ''], $candidate);
            if ($base !== '@absent' && $withoutTagsOnly !== $candidate && $withoutTagsOnly === $base) {
                return true;
            }
            $newBlocks = [
                '/^use function floor;$/',
                '/^\h+\* With `\$tagsOnly`, only the discriminators are read, along every union below: what laravel-data itself\n\h+\* reads before any rule runs\.\n\h+\*$/',
                '/^\h+\* laravel-data 4\.24 resolves every discriminated union below this class while it builds the rules —\n(\h+\*.*\n)+\h+public static function prepareForPipeline\(array \$properties\): array\n\h+\{\n\h+if \(self::openApiMorphNodeErrors\(\$properties, \'\', true\) !== \[\]\) \{\n\h+\$messages = \[\];\n\h+foreach \(self::openApiMorphNodeErrors\(\$properties, \'\'\) as \$key => \$message\) \{\n\h+\$messages\[\$key\]\[\] = \$message;\n\h+\}\n(\h+\/\/ .*\n)*(\h+foreach \(self::openApiJudgeWire\(\$properties, false\) as \[\$key, \$message\]\) \{\n\h+\$messages\[\$key\]\[\] = \$message;\n\h+\}\n)?\h+throw \w+::withMessages\(\$messages\);\n\h+\}\n\n\h+return \$properties;\n\h+\}\n\n\h+\/\*\*$/',
            ];
            foreach ($newBlocks as $block) {
                if ($base === '@absent' && preg_match($block, $candidate) === 1) {
                    return true;
                }
            }
            $rewritten = [
                '/^\h+\* @internal called by `validate\(\)`, by `withValidator\(\)` and by the classes that hold this one$/'
                    => '/^\h+\* With `\$tagsOnly`, only the discriminators of the unions below are read \(`prepareForPipeline\(\)`\)\.\n\h+\*\n\h+\* @internal called by `prepareForPipeline\(\)`, `validate\(\)`, `withValidator\(\)` and the classes that hold this one$/',
                '/^\h+if \(\$discriminator !== null && !is_string\(\$discriminator\) && !is_int\(\$discriminator\) && !is_float\(\$discriminator\)\) \{$/'
                    => '/^\h+if \(\$discriminator !== null && !is_string\(\$discriminator\) && !is_int\(\$discriminator\) && !\(is_float\(\$discriminator\) && floor\(\$discriminator\) === \$discriminator\)\) \{$/',
                '/^\h+\* by the property\'s, and anything but a string or a number there — an object, a list, a boolean —\n\h+\* broke laravel-data\'s own `DataMorphClassResolver::normalizeValue\(\)` with a `TypeError`\.$/'
                    => '/^\h+\* by the property\'s, and anything but a string or a whole number there — an object, a list, a boolean,\n\h+\* a fraction \(`2\.5`, which it cuts to an `int`\) — broke laravel-data\'s own\n\h+\* `DataMorphClassResolver::normalizeValue\(\)` with a `TypeError` or a deprecation\.$/',
            ];
            foreach ($rewritten as $before => $after) {
                if (preg_match($before, $base) === 1 && preg_match($after, $candidate) === 1) {
                    return true;
                }
            }

            return false;
        },
    ],
    [
        'id' => 'union-of-values-with-key-keyword-no-class',
        'side' => 'generator',
        'mode' => ['runtime', 'symfony', 'laravel', 'laravel-data', 'yii3'],
        'doc' => '/^k54-021$/',
        'where' => '/^(PcomponentN0|Sx0)\.php$/',
        'reason' => '5.4.0: `Sx0: {anyOf: [{type: array, …}, {not: …}], unevaluatedProperties: false}` admits lists and '
            . 'scalars, yet the convention read its key keyword as "an object" and wrote a class: laravel and '
            . 'laravel-data validated a list or a scalar and died building it, symfony checked nothing. Such a union is '
            . 'a value now (`SchemaRegistry::isValueUnionWithKeyKeywords()`): no `Sx0` class, the property `mixed` '
            . 'judged by the union inline. Runtime held it as `mixed` already — no runtime verdict of this corpus '
            . 'changed — `ScalarAdmittingClosedSchemaParityTest`.',
        'check' => static fn(string $base, string $candidate): bool => ($base === '@file' && $candidate === '@absent')
            || !str_contains($candidate, 'Sx0'),
    ],
    [
        'id' => 'laravel-empty-objects-by-schema',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'where' => '/WireFormat\.php$/',
        'reason' => '5.4.0: an empty JSON object inside a class item laravel-data holds decoded two containers deep (laravel '
            . 'three deep) went out as `[]` (`{"rows":[[{"tags":{}}]]}`). The wire-format trait gains '
            . '`openApiEmptyObjectsBySchema()`, which writes `{}` where the class\'s wire schema says object, and '
            . 'laravel-data\'s `openApiEmptyObjects()` reads a `@<wire name>` shape through it — `HeldItemEmptyObjectParityTest`. '
            . 'Every added line is a line of the trait templates.',
        'check' => static function (string $base, string $candidate): bool {
            if ($base !== '@absent') {
                return false;
            }
            $templates = '';
            foreach (['trait.laravel.shared-helpers.php.twig', 'trait.laravel-data.wire-format.php.twig'] as $template) {
                $templates .= str_replace('\stdClass', 'stdClass', (string)file_get_contents(dirname(__DIR__, 2) . '/templates/' . $template)) . "\n";
            }
            $known = array_flip(array_map(trim(...), explode("\n", $templates)));
            foreach (explode("\n", $candidate) as $line) {
                $line = trim($line);
                if ($line !== '' && !array_key_exists($line, $known) && preg_match('/^use function (constant|count|defined);$/', $line) !== 1) {
                    return false;
                }
            }

            return true;
        },
    ],
    [
        'id' => 'laravel-data-held-items-by-wire-schema',
        'side' => 'generator',
        'mode' => ['laravel-data'],
        'reason' => '5.4.0: a property holding a class two containers deep (`array<array<Tag>>`), or a value three deep, names '
            . 'its empty-object shape `@<wire name>`: read by the wire schema, the held item\'s own `{}` stays `{}` '
            . '(`list<list<object>>` saw only the item). A class that had no shape to write before gets the `transform()` '
            . 'that writes it, with its imports — `HeldItemEmptyObjectParityTest`.',
        'check' => static function (string $base, string $candidate): bool {
            $shapeLines = '/^(\h+\'[^\'\n]+\' => \'@[^\'\n]+\',\n?)+$/';
            if (preg_match($shapeLines, $candidate) === 1) {
                return $base === '@absent' || preg_match('/^(\h+\'[^\'\n]+\' => \'(list|object)<[a-z<>]+>\',\n?)+$/', $base) === 1;
            }
            if ($base !== '@absent') {
                return false;
            }
            if (preg_match('/^(use Spatie\\\LaravelData\\\Support\\\Transformation\\\TransformationContext(Factory)?;\n?|use function array_key_exists;\n?)+$/', $candidate) === 1) {
                return true;
            }
            $template = array_flip(array_map(trim(...), explode("\n", (string)file_get_contents(dirname(__DIR__, 2) . '/templates/dto.laravel-data.php.twig'))));
            $sawShape = false;
            foreach (explode("\n", $candidate) as $line) {
                $line = trim($line);
                if (preg_match('/^\'[^\']+\' => \'@[^\']+\',$/', $line) === 1) {
                    $sawShape = true;

                    continue;
                }
                if ($line !== '' && !array_key_exists($line, $template) && !in_array($line, ['foreach ([', '] as $wireName => $shape) {', 'null|TransformationContextFactory|TransformationContext $transformationContext = null,'], true)) {
                    return false;
                }
            }

            return $sawShape;
        },
    ],
    [
        'id' => 'laravel-classless-object-union-held',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'doc' => '/^k54-0(50|64)$/',
        'where' => '/^PcomponentN[35]\.php$/',
        'reason' => '5.4.0: `f: {$ref: Sx3}` names a union with no discriminator one of whose branches admits an object no '
            . 'class is built for (a constant object, a map, a union of values): the validator accepts it, and laravel '
            . 'threw "a union with no discriminator" (or built it into the one class branch), laravel-data died on a '
            . 'TypeError. The property holds the value as sent now (`mixed`, its free-form JSON objects restored), as '
            . 'runtime holds it — `ClasslessObjectUnionBranchParityTest`.',
        'check' => static fn(string $base, string $candidate): bool => preg_match('/\bSx[35]\b/', $candidate) !== 1,
    ],
    [
        'id' => 'yii3-date-string-keywords-raw',
        'side' => 'generator',
        'mode' => ['yii3'],
        'reason' => '5.4.0: `minLength` / `maxLength` / `pattern` beside `format: date` / `date-time` were `#[Length]` / '
            . '`#[Regex]` on the property, which the hydrator holds as a `DateTimeImmutable`: every date was refused '
            . '("F must be a string. DateTimeImmutable given."). They move into the raw `#[Validate]` chain after '
            . '`StringValue`, which judges the string as sent — `DateStringKeywordsParityTest`.',
        'check' => static function (string $base, string $candidate): bool {
            if ($candidate === '@absent') {
                return preg_match('/^(\h+#\[(Length|Regex)\(.*skipOnEmpty: new WhenNull\(\)\)\]\n?)+$/', $base) === 1;
            }
            $moved = preg_replace('/(new StringValue\([^)]*\)\)?, )(?:new (?:Length|Regex)\((?:[^()]|\([^()]*\))*skipOnError: true\), )+/', '$1', $candidate);

            return $moved !== $candidate && $moved === $base;
        },
    ],
    [
        'id' => 'runtime-warns-of-undeclared-keys-counted',
        'side' => 'generator',
        'mode' => 'runtime',
        'where' => '/^_WARNINGS\.txt$/',
        'reason' => '5.4.0: a runtime class whose schema judges keys it does not declare (`minProperties`, `maxProperties`, '
            . '`propertyNames`, an object `enum` / `const`, `dependentSchemas`) with `additionalProperties` not set or `true` is '
            . 'warned once: such a key is not kept — `UndeclaredKeysCountedWarningTest`.',
        'base' => '/^(@absent)?$/',
        'candidate' => '/^(\w+: [^\n]+ (counts?|judges?) keys the class does not declare \((additionalProperties is not set, so any key is admitted|additionalProperties: true admits any key)\)\. '
            . 'Such a key is not kept: [^\n]+ or set additionalProperties: false to refuse them\.\n?)+$/',
    ],
    [
        'id' => 'cross-propertyless-class-reads-the-body',
        'side' => 'cross-base-dtos',
        'mode' => 'runtime',
        'doc' => '/^example-3\.[01]$/',
        'where' => '/ #\d+ body$/',
        'reason' => '5.4.0: a class of no property (a map component: CountMap, MedleyTally, ShortTally) was read as a class of parameters, which '
            . 'reads no body: `deserialize()` judged `{}`, took `null` or `5` and kept no key. The services read its body '
            . 'now: a non-object is refused, a value judged, a kept key written back — `FreeFormClassBodyTest`. The old '
            . 'services (base here) build it empty.',
        'base' => '/^OK \{"@class":"[\w\\\]+","@value":\[\]\}$/',
        'candidate' => '/^(EXC (RuntimeException: JSON body must be an object, got \w+|[\w\\\]+\\\ValidationFailedException: .+)|OK \{"@class":"[\w\\\]+","@value":\{.+\}\})$/s',
    ],
    [
        'id' => 'cross-propertyless-class-reads-the-body-on-old-services',
        'side' => 'cross-candidate-dtos',
        'mode' => 'runtime',
        'doc' => '/^example-3\.[01]$/',
        'where' => '/ #\d+ body$/',
        'reason' => 'the same, seen as the DTOs of this checkout on the old services (candidate here).',
        'base' => '/^(EXC (RuntimeException: JSON body must be an object, got \w+|[\w\\\]+\\\ValidationFailedException: .+)|OK \{"@class":"[\w\\\]+","@value":\{.+\}\})$/s',
        'candidate' => '/^OK \{"@class":"[\w\\\]+","@value":\[\]\}$/',
    ],
    [
        'id' => 'symfony-date-string-keywords-as-sent',
        'side' => 'generator',
        'mode' => ['symfony'],
        'reason' => '5.4.0: `minLength` / `maxLength` / `pattern` beside a `date-time` held as `DateTimeImmutable` were judged '
            . 'by the callback on the built value (`Z` as `+00:00`): they are left to `validateOpenApiBody()`, which judges '
            . 'the string as sent, and the run warns where `--wire-validation` is off; a class left with nothing to judge '
            . 'loses its callback. Beside a `date` the callback keeps `format: date`, so it judges the `Y-m-d` string, '
            . 'not a timestamp — `DateStringKeywordsParityTest`.',
        'check' => static function (string $base, string $candidate): bool {
            $spellingLine = '/^\h*\'(minLength|maxLength|pattern)\' => .*,$/';
            $onlyLines = static function (string $block, string $pattern): bool {
                foreach (explode("\n", $block) as $line) {
                    if (trim($line) !== '' && preg_match($pattern, $line) !== 1) {
                        return false;
                    }
                }

                return true;
            };
            if ($base === '@absent') {
                return $onlyLines($candidate, '/^\h*\'format\' => \'date\',$/')
                    || $onlyLines($candidate, '/beside format: date-time \(.*\) judge the string the client sent/');
            }
            if ($candidate !== '@absent') {
                return $base === '' && $onlyLines($candidate, '/beside format: date-time \(.*\) judge the string the client sent/');
            }
            if ($onlyLines($base, $spellingLine) || trim($base) === 'use OpenApiSymfonyValidation;') {
                return true;
            }
            // A whole callback schema that judged nothing but those keywords.
            $kept = preg_replace(['/\n\h*\'(minLength|maxLength|pattern)\' => [^\n]*,/', '/\n\h*\'\w+\' => \[\n\h*\],/'], '', $base) ?? $base;
            $kept = preg_replace('/\n\h*\'properties\' => \[\n\h*\],/', '', $kept) ?? $kept;

            return str_contains($base, 'OPENAPI_VALIDATION_CONSTRAINTS') && preg_match('/OPENAPI_VALIDATION_CONSTRAINTS = \[\n\h*\];/', $kept) === 1;
        },
    ],
    [
        'id' => 'laravel-empty-containers-by-wire-schema',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'reason' => '5.4.0: an empty container held as the decoded array (a class three containers deep, a union '
            . 'branch of no class, a `prefixItems` position, a `patternProperties` value) is written by the wire '
            . 'schema, `{}` or `[]` as sent; laravel-data refuses a non-object discriminated value with every other '
            . 'error; a JSON object the wire schema leaves open (free-form, object-or-list) is kept an object at '
            . 'any depth, the request body walked by the wire schema. Generated text only: the schema walkers, the '
            . 'passes that call them, their docblocks and imports.',
        'check' => $emptyContainersBySchema,
    ],
    [
        'id' => 'laravel-free-form-restore-read-by-the-walk',
        'side' => 'generator',
        'mode' => 'laravel',
        'reason' => '5.4.0: a class whose request body is walked by the wire schema (`withOpenApiRawObjectsBySchema()`, '
            . 'which keeps every free-form object an object, at any depth) no longer also restores free-form objects '
            . 'by paths (`withRawFreeFormObjects()`): the same objects read twice cost a request as much again. '
            . 'Generated text only: that restore, its call, the imports only it used.',
        'check' => $freeFormRestoreReadByTheWalk,
    ],
    [
        'id' => 'laravel-discriminated-union-branch-built-by-its-tag',
        'side' => 'generator',
        'mode' => 'laravel',
        'reason' => '5.4.0: the hydration of a property whose union holds a discriminated union inline beside scalars '
            . 'builds the member the tag names (`match ($data[…][tag] ?? null)`), not the first member whose schema '
            . 'took the value (`match (true)`, which built a Cat from a dog and dropped its keys); the import of the '
            . 'exception an unknown tag throws. Beside a map (the type holds `array`) an object whose tag names no member '
            . 'is the map\'s, kept as sent (`default => $data[…]`), not thrown on.',
        'check' => static fn(string $base, string $candidate): bool => ($base === '@absent' && trim($candidate) === 'use InvalidArgumentException;')
            || (str_contains($base, 'match (true) {')
                && preg_match('/match \(\$data\[\'[^\']+\'\]\[\'[^\']+\'\] \?\? null\) \{ (?:\'[^\']*\' => \w+::fromValidated\(\$data\[\'[^\']+\'\]\), )+default => (?:throw new InvalidArgumentException\(|\$data\[\'[^\']+\'\] \})/', $candidate) === 1
                && substr_count($candidate, "\n") === substr_count($base, "\n")),
    ],
    [
        'id' => 'laravel-tagged-member-built-where-it-fits',
        'side' => 'generator',
        'mode' => 'laravel',
        'reason' => '5.4.0: beside a map (the type holds `array`) the member a tag names is built only where its own schema '
            . 'accepts the object, else the object is held as sent: the validator accepted it as the map\'s, and built '
            . 'anyway it was a TypeError, a 500 — `TagBesideMapParityTest`. The condition asks a walk, so the build runs '
            . 'in `openApiBuildScope()`. Otherwise the tag dispatch of `laravel-discriminated-union-branch-built-by-its-tag`.',
        'check' => $taggedMemberWhereItFits,
    ],
    [
        'id' => 'laravel-data-discriminated-union-branch-built-by-its-tag',
        'side' => 'generator',
        'mode' => 'laravel-data',
        'reason' => '5.4.0: laravel-data reads the discriminator a discriminated union inlined as a branch of another union '
            . 'keeps (`laravel-discriminated-union-branch-keeps-its-tag`) and builds the member the tag names, as laravel '
            . 'does; the import of the exception an unknown tag throws.',
        'check' => static fn(string $base, string $candidate): bool => $base === '@absent' && trim($candidate) === 'use InvalidArgumentException;',
    ],
    [
        'id' => 'laravel-discriminated-union-branch-keeps-its-tag',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'reason' => '5.4.0: a discriminated union inlined as a branch of another union keeps its discriminator '
            . '(`x-discriminator-property` / `x-discriminator-map`) beside its tag dispatch, so laravel builds the '
            . 'member the tag names instead of the first member that took the value. Wire-schema lines only.',
        'check' => static fn(string $base, string $candidate): bool => $base === '@absent'
            && array_filter(
                array: explode("\n", $candidate),
                callback: static fn(string $line): bool => preg_match('/^(?:\'x-discriminator-property\' => \'[^\'\\\]+\',|\'x-discriminator-map\' => \[|\'[^\'\\\]*\' => \'[A-Za-z_][\w\\\]*\',|\],)$/', trim($line)) !== 1,
            ) === []
            && str_contains($candidate, "'x-discriminator-map' => ["),
    ],
    [
        'id' => 'framework-unknown-discriminator-tag-named',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3'],
        'where' => '/(^|\/)OpenApi(Symfony|Yii3)Validation\.php$/',
        'reason' => '5.4.0: a decoded object whose tag names no member of a discriminated union, matching two overlapping '
            . 'members, is refused as the discriminator value, not as "matches more than one allowed oneOf branch" — '
            . '`ImplicitDiscriminatorBesideScalarParityTest`.',
        'check' => static fn(string $base, string $candidate): bool => trim($base) === 'if ($matchingBranches > 1) {'
            && array_map(trim(...), explode("\n", $candidate)) === [
                'if (',
                '$matchingBranches > 1',
                '&& $routedBranchIndex === null',
                '&& is_array($schema[\'x-discriminator-branches\'] ?? null)',
                '&& is_array($schema[\'x-discriminator-map\'] ?? null)',
                '&& is_string($schema[\'x-discriminator-property\'] ?? null)',
                '&& ((is_array($value) && !array_is_list($value)) || $value instanceof stdClass)',
                ') {',
                '$errors[] = sprintf(',
                '\'%s discriminator %s must be one of: %s\',',
                '$path,',
                '$schema[\'x-discriminator-property\'],',
                'implode(\', \', array_keys($schema[\'x-discriminator-map\'])),',
                ');',
                '} elseif ($matchingBranches > 1) {',
            ],
    ],
    [
        'id' => 'framework-implicit-discriminator-map',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3'],
        'reason' => '5.4.0: a discriminated union that leaves `mapping` out carries the implicit map (each member named by '
            . 'its schema) in symfony and yii3 as in the other modes, so the tag routes the decoded object to its member: '
            . 'members overlapping apart from the tag were refused as matching twice — '
            . '`ImplicitDiscriminatorBesideScalarParityTest`. Discriminator marker lines only.',
        'check' => static fn(string $base, string $candidate): bool => $base === '@absent'
            && array_filter(
                array: explode("\n", $candidate),
                callback: static fn(string $line): bool => preg_match('/^(?:\'x-discriminator-(?:php-)?property\' => \'[^\'\\\]+\',|\'x-discriminator-(?:map|branches)\' => \[|\'[^\'\\\]*\' => (?:\'[A-Za-z_][\w\\\]*\'|\d+),|\],)$/', trim($line)) !== 1,
            ) === []
            && str_contains($candidate, "'x-discriminator-map' => ["),
    ],
    [
        'id' => 'framework-walk-verdicts',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
        'reason' => '5.4.0: the interpreter walk judges a node naming a stored schema (a fold, a definition, a class\'s wire '
            . 'schema) once per value, path and depth in one walk, kept in the class\'s `$openApiWalkVerdicts` and emptied '
            . 'when the walk returns: a union of overlapping members holding the same recursive schema walked a body N^depth '
            . 'times — `OverlappingUnionDepthParityTest`. Memo lines only; verdicts are unchanged.',
        'check' => static fn(string $base, string $candidate): bool => (
            $base === '@absent'
                || preg_match('/^return (?:\$this->|self::)validateOpenApi(?:Wire)?NodeUnchecked\(\$value, \$schema, \$path, \$depth\);$/', trim($base)) === 1
        )
            && (str_contains($candidate, 'erdict') || str_contains($candidate, 'serialize') || str_contains($candidate, 'A node naming a stored schema'))
            && array_filter(
                array: array_map('trim', explode("\n", $candidate)),
                callback: static fn(string $line): bool => preg_match(
                    '/erdict|\$failures|\$judged|serialize|^\*|^\/\*\*|^\*\/$|^[{}]?$|^\} finally \{$|NodeUnchecked\(|^\$none|^return \$none;$|^if \(!property_exists\(self::class, \'openApi(?:Wire)?WalkVerdicts\'\)\) \{$|^return is_string\(\$schema\[\'x-|^\/\/ A few values at most meet one node|^\$work = \+\+|^\$key = \$path \. |^\$known(?:Count)? = |^for \(\$index = 0; \$index < \$knownCount; \$index \+= 2\) \{$|^if \(\$known\[\$index\] === \$value\) \{$|^return \$known\[\$index \+ 1\];$|^\/\/ (?:Kept where the walk below|and a view of it\))/',
                    $line,
                ) !== 1,
            ) === [],
    ],
    [
        'id' => 'framework-walk-branch-paths',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
        'reason' => '5.4.0: the branches `unevaluatedProperties` / `unevaluatedItems` walk again to see what they evaluated '
            . 'are judged at the path of the value they judge (a `contains` item at its own index, a level deeper), not at '
            . "'': under the one path every branch re-walk shared, the per-node limit of kept verdicts filled up and a "
            . 'nested body was walked exponentially again — `RewalkedBranchDepthParityTest`. The path is passed along; '
            . 'verdicts are unchanged.',
        'check' => static function (string $base, string $candidate): bool {
            $normalized = static fn(string $line): string => str_replace(
                search: ['string $path, ', '$path, ', "'', "],
                replace: '',
                subject: str_replace("\$path . '[' . \$index . ']', \$depth + 2", "'', \$depth + 1", $line),
            );

            return $base !== '@absent' && $base !== $candidate && str_contains($candidate, '$path') && $normalized($base) === $normalized($candidate);
        },
    ],
    [
        'id' => 'framework-walk-verdicts-by-path',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
        'reason' => '5.4.0: the walk\'s kept verdicts are looked up by path first and kept the second time a path is walked; '
            . 'the key of a bare reference is built from its names, not serialized — a valid recursive body paid for a key '
            . 'and a store at every level. Memo lines only; verdicts are unchanged (`OverlappingUnionDepthParityTest`).',
        'check' => static fn(string $base, string $candidate): bool => $base === '@absent'
            && (str_contains($candidate, 'function openApiRememberedVerdict(') || str_contains($candidate, 'function openApiVerdictKey(')),
    ],
    [
        'id' => 'framework-fold-laid-over',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
        'reason' => '5.4.0: a fold marker alone is the fold itself, read in place; one with a keyword beside it the fold '
            . 'already holds is the fold too (`openApiFoldLaidOver()`): the pair was built again at every level of a '
            . 'recursive body. The merge is the one written before; verdicts are unchanged.',
        'check' => static fn(string $base, string $candidate): bool => ($base === '@absent' && str_contains($candidate, 'function openApiFoldLaidOver('))
            || (str_contains($base, 'OPENAPI_RECURSIVE_SCHEMAS') && (str_contains($candidate, 'self::openApiFoldLaidOver(') || str_contains($candidate, "The walking class's own fold, read in place"))),
    ],
    [
        'id' => 'framework-bare-reference-judged-as-its-member',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
        'reason' => '5.4.0: a bare `x-php-schema-of` or definition reference is judged as the one `allOf` member it stands '
            . 'for, one level down, as the wrapped node judged it: the wrapper was walked at every level of a recursive '
            . 'body. Same member, same depth; verdicts are unchanged.',
        'check' => static fn(string $base, string $candidate): bool => $base === '@absent'
            && str_contains($candidate, "self::openApiWithWireSchemaOf(\$schema)['allOf'][0]"),
    ],
    [
        'id' => 'framework-body-not-an-object-judged',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'reason' => '5.4.0: a JSON body that is a string, a number, a boolean or `null` reached the validator as the array PHP '
            . 'casts it to (`["x"]`, `[]`) and was built as an empty object; it is refused as runtime refuses it, whatever '
            . 'else the root schema admits — `UnionBranchTheValueMeetsParityTest`, `NonObjectBodyParityTest`.',
        'check' => static fn(string $base, string $candidate): bool => (str_contains($base, 'openApiJudgeWire($rawKnown ?') && (str_contains($candidate, '$rawScalar') || str_contains($candidate, "[['payload', 'payload must be of type object.']]")))
            || (str_contains($base, 'openApiJudgeWire(array|object $body') && str_contains($candidate, 'openApiJudgeWire(mixed $body'))
            || (str_contains($base, '@param array<array-key, mixed>|object $body') && str_contains($candidate, '@param mixed $body')),
    ],
    [
        'id' => 'framework-discriminator-class-where-a-branch',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
        'reason' => '5.4.0: a value built as a class other than the one its tag names is refused only where a branch of the '
            . 'union is that class: a tag naming the schema\'s own `allOf` part, or a class a use-site discriminator names '
            . 'beside the one class the property holds, refused every valid body — `TagOutsideItsMappingParityTest`.',
        'check' => static fn(string $base, string $candidate): bool => str_contains($base, 'if (!$value instanceof $expectedFqcn) {')
            && str_contains($candidate, '$expectedIsABranch'),
    ],
    [
        'id' => 'framework-interpreter-cheap-case-first',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
        'reason' => '5.4.0 (performance): the interpreter reads the cheap case first — a scalar beside nothing but the '
            . '`x-php-around-dto` marker, a `type` that is one string, a value that is no object, a list test before the '
            . 'list helper — and tests keyword presence inline instead of through `schemaHasAnyOpenApiKey()`. Same checks '
            . 'in the same order; verdicts are unchanged.',
        'check' => $interpreterCheapCaseFirst,
    ],
    [
        'id' => 'framework-walk-verdicts-with-reach',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
        'reason' => '5.4.0: a verdict a walk keeps carries no depth, only the levels its walk reached below (counted from 128 '
            . 'on), and is taken at another depth only where those stay short of the limit: a member one composition level '
            . 'deeper walked the same value again at every level — `CompositionDepthParityTest`. Laravel keeps what the walks '
            . 'of a build accepted, so a recursive union of classes asks each level once — below the walk\'s entry too, a fold '
            . 'another class holds by its marker (`RecursiveUnionMemberBuildParityTest`). Walk lines only; verdicts are '
            . 'unchanged.',
        'check' => $walkVerdictsWithReach,
    ],
    [
        'id' => 'laravel-build-in-its-scope',
        'side' => 'generator',
        'mode' => 'laravel',
        'reason' => '5.4.0: a class whose hydration asks a walk which member of a union of classes to build builds in '
            . '`openApiBuildScope()`: the walks of the build keep the subtrees they accepted, and a valid body under a '
            . 'recursive union of two classes is walked once per level, not depth × width — '
            . '`CompositionDepthParityTest`. The same construction, wrapped.',
        'check' => $buildInItsScope,
    ],
    [
        'id' => 'framework-own-condition-keys-received',
        'side' => 'generator',
        'mode' => ['symfony', 'yii3'],
        'reason' => '5.4.0: a key the class\'s own `if` / `then` / `else`, `not`, `dependentSchemas` or `dependentRequired` reads '
            . 'and no property declares is kept for the class\'s check (symfony: the received-keys setter; yii3: a private '
            . 'property the hydrator fills, `OPENAPI_RECEIVED_UNDECLARED`): `then: {required: [k]}` refused every body — '
            . '`ConditionReadsUndeclaredKeyParityTest`.',
        'check' => static fn(string $base, string $candidate): bool => str_contains($candidate, "the class's own")
            || str_contains($candidate, 'openApiReceivedUndeclared')
            || str_contains($candidate, 'OPENAPI_RECEIVED_UNDECLARED')
            || str_contains($candidate, 'array_key_exists($name, $received)')
            || ($base === '@absent' && $onlyLinesOf($candidate, ['use function array_replace;', 'use Symfony\Component\Serializer\Attribute\SerializedName;', ''])),
    ],
    [
        'id' => 'symfony-discriminator-tag-written-as-held',
        'side' => 'generator',
        'mode' => ['symfony'],
        'reason' => '5.4.0: the serializer wrote a `#[DiscriminatorMap]` member with the tag of the first map it takes part in, '
            . 'whatever its property held; the tag property writes what it holds through a `#[Context]` callback '
            . '(`writeOpenApiTag`) — `DiscriminatorTagWrittenAsHeldParityTest`.',
        'check' => static fn(string $base, string $candidate): bool => $base === '@absent'
            && (str_contains($candidate, 'writeOpenApiTag') || $onlyLinesOf($candidate, ['use Symfony\Component\Serializer\Attribute\Context;', 'use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;', ''])),
    ],
    [
        'id' => 'laravel-data-held-value-read-by-php-name',
        'side' => 'generator',
        'mode' => ['laravel-data'],
        'reason' => '5.4.0: the write-back read what a property holds by its wire name, which for a key named as a static of the '
            . 'class (`openApiScalarsFromStrings`) read that static: a PHP warning on every write — '
            . '`StaticNamedPropertyWriteParityTest`.',
        'check' => static fn(string $base, string $candidate): bool => str_contains($candidate, '$phpNames')
            || str_contains($candidate, '$propertyName = (string)$wireName;')
            || str_contains($candidate, 'read by its PHP name'),
    ],
    [
        'id' => 'framework-undeclared-member-put-back-where-held',
        'side' => 'generator',
        'mode' => ['laravel', 'laravel-data'],
        'reason' => '5.4.0: a member a class does not name is put back as sent only where the value is held as decoded: put '
            . 'back where the class is built, a union branch\'s `{}` reached the class the hydrator built instead, a '
            . 'TypeError — `FrameworkCompositionSoakTest` regression (seed 20261224090).',
        'check' => static fn(string $base, string $candidate): bool => str_contains($candidate, 'if ($declared === null || $built) {')
            || str_contains($candidate, 'held as decoded (`$built` false)'),
    ],
];
