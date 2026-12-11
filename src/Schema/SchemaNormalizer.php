<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

use Closure;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;

/**
 * Rewrites an OpenAPI document into its canonical spelling before anything classifies it: the same
 * schema written two equivalent ways comes out written ONE way, so the generator meets one spelling
 * instead of every wrapper a document may put around it. Pure: arrays in, arrays out, the OpenAPI
 * shape kept — the output is still a document the generator reads as before.
 *
 * Every rule is semantics-preserving under the reading this library documents (README.validation.md:
 * 3.0 `nullable` beside a `$ref` honoured, 3.0 `nullable` admitting null beside an `enum`); a site
 * where a rule is not equivalent — or where generation reads the two spellings differently (a class
 * name, an inheritance link, a discriminator match) — is left as written. The rules and what they must
 * not touch are listed in `.local/3.0-normalizer.md`.
 *
 * Applied bottom-up, each node to a fixpoint. Generation runs every rule ({@see GENERATION_RULES}):
 *
 * 1. `{allOf|oneOf|anyOf: [M]}` — one member — is M merged with its siblings when those only annotate
 *    (or are a 3.0 `nullable`), the two sides do not disagree on a keyword and no keyword reads one on
 *    the other side (`additionalProperties` reads `properties`, a 3.0 boolean `exclusiveMinimum` reads
 *    `minimum`, …). A bare `$ref` member — of an `allOf`, a `oneOf` or an `anyOf` — is the reference
 *    itself when nothing stands beside the wrapper. Kept: the wrapper around a `$ref` at the top of a component (inheritance or a union
 *    interface, a class of its own), beside a `discriminator`, and as a direct member of a discriminated
 *    union (matched by `$ref`);
 * 2. `{allOf: [F1, …, Fn]}` whose fragments only say scalar things (`type`, `enum`, bounds, `format`)
 *    is one flat scalar schema — unless a 3.0 `nullable` fragment meets an `enum` / `const` without null
 *    or a second `type` (the fragment without `nullable` refuses null);
 * 3. 3.1 `anyOf|oneOf: [S, {type: null}]` with S one plainly typed schema is `S` with `type: [T, "null"]`
 *    (and `null` added to its `enum`); a remaining two-member union with `{type: null}` whose other
 *    member cannot be null is spelled `anyOf`; a `type` list puts `"null"` last; a 3.1 `{$ref: N}` to a
 *    component that only admits null (`N: {type: null}`) is `{type: null}` below a property or a union member;
 * 4. 3.0 `{$ref: X, nullable: true}` is `{allOf: [{$ref: X}], nullable: true}`, the idiom the
 *    specification itself offers (not at the top of a component, where `allOf` is inheritance);
 *    `nullable: true` beside an `enum` lists null in the `enum` as well — the library reads both as
 *    admitting null. Every other spelling of a reference with annotations S (and a 3.0 `nullable`) at a
 *    use site comes out the same way: `{$ref: X, S}`, `{allOf: [{$ref: X, S}]}`,
 *    `{allOf: [{allOf: [{$ref: X}], S1}], S2}` and the 3.0 fragment `{allOf: [{$ref: X}, {nullable: true}]}`
 *    are `{allOf: [{$ref: X}], S}` — never as a member of a composition (a parent or a union member is
 *    found by its `$ref`); a reference with an asserting keyword beside it is left as written. Below a
 *    property, item or map value the annotation-only wrapper comes out bare, `{$ref: X, S}`; the 3.0
 *    nullable one (`nullable` in S) stays the wrapper;
 * 5. a `$ref` to a component that is nothing but another `$ref` (`A: {$ref: B}`, annotations, resource
 *    keywords or a `nullable: true` beside it) names the end of the chain — across files too, through the
 *    documents given or read by the loader. An alias that adds a `nullable` carries it onto the reference
 *    (spelled as a nullable reference is at that site). A discriminated member and the `mapping` value
 *    naming it are followed together, so the discriminator still names the member it lists. The alias
 *    component stays declared; it names no class;
 * 6. plain keywords say one thing one way: `type: [T]` is `type: T` and a `type` list is written once,
 *    in one order (`string integer number boolean array object`, `null` last); a 3.0 boolean
 *    `exclusiveMinimum: true` beside its `minimum` is the numeric `exclusiveMinimum` (a `false` or a lone
 *    flag says nothing — in a 3.1 document too, where the flag is no keyword but has one reading) and a
 *    number written as a string (`minimum: "5"`) is the number, both by `DtoSchemaKeywords::withCanonicalNumbers()`,
 *    the runtime validator's own canonical step — so is a `default`, `const`, `example`, `enum` or `examples`
 *    member written as a numeric string where the `type` admits numbers and no string; an `integer`'s bounds written as whole floats are integers and its
 *    `multipleOf: 1` says nothing; a 3.1 `const` whose value no enum class can carry (boolean, null, a
 *    fraction) is the one-value `enum`; `additionalProperties: true` beside named `properties`,
 *    `items: true|{}` and `required: []` say nothing (unless the documents use `unevaluated*`, which reads
 *    what `additionalProperties` / `items` evaluated, or `minProperties`, which Symfony counts differently
 *    beside `additionalProperties: true`); a string format (`date`, `email`, …) on a schema
 *    whose `type` admits no string says nothing; a 3.1 one-value `examples` is `example`, the keyword
 *    docblocks read. A `const` that could be an enum class stays: `enum` emits a class, `const` a scalar;
 * 7. `{allOf: [U, F…], S}` — one union U and members F that only constrain — at a value site is U with F
 *    and S beside it;
 * 8. at a component's top, `{allOf: [{$ref: X}], S}` with X a value (a scalar, an enum, a list, a map) is
 *    `{$ref: X, S}` — around an object it is inheritance and stays; `{$ref: X, B}` over a plain scalar X
 *    with value bounds B, or over a plain list or map X with count bounds B, is X's body narrowed by B
 *    (a bound X sets itself as well leaves a list or map as written); below a property, `{allOf: [{$ref: X}], B}` with X a
 *    list or a map and container bounds B is `{$ref: X, B}`;
 * 9. a 3.1 null pair of a reference, `anyOf|oneOf: [{$ref: X}, {type: null}]`, is the nullable reference
 *    `{$ref: X, nullable: true}` marked honoured — below a property; at a component's top, where X is
 *    a scalar, in 3.0 as well (there it is the nullable alias of X, which the generator always read so);
 * 10. `{allOf: [O…, {oneOf|anyOf: [B…]}], S}` — an object member O beside one union of objects — at a value
 *    site is `{allOf: [O…], oneOf|anyOf: [B…], S}`: the object meets O and one of B either way, and a
 *    union beside the `allOf` is where every step reads the keys of its branches. A component's top does
 *    the same in `SchemaRegistry::hoistUnionMembersOfComponentAllOf()`, which also follows a `$ref` member.
 *
 * @internal
 */
final class SchemaNormalizer
{
    private const string LOCAL_PREFIX = '#/components/schemas/';

    /** A data value: never a schema, kept byte for byte. */
    private const array DATA_VALUED_KEYWORDS = ['enum', 'const', 'default', 'example', 'examples'];

    /** Keywords and OpenAPI containers whose value maps NAMES to schemas or objects. */
    private const array NAME_KEYED_KEYWORDS = [
        'properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions', 'schemas', 'responses',
        'content', 'headers', 'requestBodies', 'securitySchemes', 'links', 'callbacks', 'encoding', 'paths',
        'pathItems', 'webhooks',
    ];

    /** Keywords that assert nothing about a value. */
    private const array ANNOTATION_KEYWORDS = [
        'description', 'title', 'deprecated', 'default', 'example', 'examples', '$comment', 'externalDocs',
        'readOnly', 'writeOnly', 'xml',
    ];

    /** Annotations that are prose for the reader: two that disagree merge, the outer one kept. */
    private const array PROSE_KEYWORDS = ['description', 'title', '$comment', 'externalDocs', 'example', 'examples', 'deprecated'];

    private const array COMPOSITIONS = ['allOf', 'oneOf', 'anyOf'];

    private const array UNIONS = ['oneOf', 'anyOf'];

    /**
     * Beside an inline union, what keeps "one of M, or null" in its own spelling: a keyword judging null
     * itself under a 3.0 `nullable`, a composition, a reference, a `nullable` already there.
     */
    private const array NULL_JUDGING_UNION_SIBLINGS = ['not', 'if', 'then', 'else', 'allOf', '$ref', 'nullable'];

    private const array SCALAR_TYPES = ['string', 'integer', 'number', 'boolean'];

    /** What a scalar `allOf` fragment may say and still be folded into its siblings. */
    private const array SCALAR_FRAGMENT_KEYWORDS = [
        'type', 'format', 'enum', 'const', 'minLength', 'maxLength', 'pattern', 'minimum', 'maximum',
        'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'nullable',
    ];

    /** Keywords whose meaning depends on a neighbour: a merge never puts them on two sides. */
    private const array INTERACTING_GROUPS = [
        ['properties', 'additionalProperties', 'patternProperties'],
        ['items', 'prefixItems', 'additionalItems'],
        ['contains', 'minContains', 'maxContains'],
        ['if', 'then', 'else'],
        ['contentEncoding', 'contentMediaType', 'contentSchema'],
    ];

    /** Keywords a merge never moves: they name, scope or read the whole schema. */
    private const array UNMERGEABLE_KEYWORDS = [
        '$ref', 'discriminator', 'unevaluatedProperties', 'unevaluatedItems', '$id', '$anchor',
        '$dynamicAnchor', '$dynamicRef', '$defs', '$schema',
    ];

    /** Rule 1: one-member compositions collapse. */
    public const string RULE_SINGLE_MEMBER = 'singleMember';

    /** Rule 2: scalar `allOf` fragments fold. */
    public const string RULE_SCALAR_FRAGMENTS = 'scalarFragments';

    /** Rule 3, the fold: a 3.1 null union of a plain schema is a `type` list. */
    public const string RULE_NULL_UNION = 'nullUnion';

    /** Rule 4, the reference half: 3.0 `{$ref, nullable}` is the `allOf` idiom. */
    public const string RULE_NULLABLE_REFERENCE = 'nullableReference';

    /** Rules 3 and 4, the spelling: null last, `anyOf` for a null pair, null listed in a 3.0 nullable `enum`. */
    public const string RULE_NULL_SPELLING = 'nullSpelling';

    /** Rule 4, the sibling half: a `$ref` with keywords beside it is the `allOf` wrapper with them. */
    public const string RULE_REFERENCE_SIBLINGS = 'referenceSiblings';

    /**
     * Internal key on a normalized use-site `{$ref: X, nullable: true}`: the `nullable` there is the 3.0
     * keyword (the reference or null), not a 3.1 unknown annotation. The normalized document is internal;
     * the key never reaches generated code.
     */
    public const string HONOURED_NULLABLE = 'x-opg-nullable';

    /** Rule 5: alias chains followed. */
    public const string RULE_ALIAS_CHAINS = 'aliasChains';

    /** Rule 6: one spelling of what plain (non-composing) keywords say. */
    public const string RULE_PLAIN_SPELLINGS = 'plainSpellings';

    /** Rule 7: an `allOf` of one union and members that only constrain is that union with them beside it. */
    public const string RULE_UNION_FRAGMENTS = 'unionFragments';

    /**
     * Rule 8: a component whose top only names a VALUE component (a scalar, an enum, a list, a map) is that
     * value, not a class: `{allOf: [{$ref: X}], S}` is `{$ref: X, S}`, and `{$ref: X, B}` over a plain
     * scalar X is X's body with the bounds B.
     */
    public const string RULE_VALUE_COMPONENT_TOPS = 'valueComponentTops';

    /**
     * Rules 3 and 4, one nullable reference: a 3.1 null pair of a reference, `anyOf|oneOf: [{$ref: X}, {type:
     * null}]`, at a use site is the marked bare reference `{$ref: X, nullable: true}` — the 3.0 idiom's spelling.
     * 3.0 defines no `{type: null}`: a 3.0 document that writes one keeps its 2.x reading. The null pair of an
     * inline union is that union with the marked `nullable` beside it, which a 3.0 union is marked with too.
     */
    public const string RULE_NULL_PAIRED_REFERENCE = 'nullPairedReference';

    /** Rule 10: an inline union of objects inside a value site's `allOf`, beside an object member, written beside it. */
    public const string RULE_OBJECT_UNION_MEMBER = 'objectUnionMember';

    public const array ALL_RULES = [
        self::RULE_SINGLE_MEMBER,
        self::RULE_SCALAR_FRAGMENTS,
        self::RULE_NULL_UNION,
        self::RULE_NULLABLE_REFERENCE,
        self::RULE_NULL_SPELLING,
        self::RULE_REFERENCE_SIBLINGS,
        self::RULE_ALIAS_CHAINS,
        self::RULE_PLAIN_SPELLINGS,
        self::RULE_UNION_FRAGMENTS,
        self::RULE_VALUE_COMPONENT_TOPS,
        self::RULE_NULL_PAIRED_REFERENCE,
        self::RULE_OBJECT_UNION_MEMBER,
    ];

    /**
     * The rules generation runs: all of them. Kept apart from {@see ALL_RULES} so a rule added later can be
     * proved on its own before the generator reads its canonical spelling.
     */
    public const array GENERATION_RULES = [
        self::RULE_SINGLE_MEMBER,
        self::RULE_SCALAR_FRAGMENTS,
        self::RULE_NULL_UNION,
        self::RULE_NULLABLE_REFERENCE,
        self::RULE_NULL_SPELLING,
        self::RULE_REFERENCE_SIBLINGS,
        self::RULE_ALIAS_CHAINS,
        self::RULE_PLAIN_SPELLINGS,
        self::RULE_UNION_FRAGMENTS,
        self::RULE_VALUE_COMPONENT_TOPS,
        self::RULE_NULL_PAIRED_REFERENCE,
        self::RULE_OBJECT_UNION_MEMBER,
    ];

    /** Rule 6: the order a `type` list is written in; a type not listed keeps its place after these. */
    private const array TYPE_ORDER = ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'];

    /** Rule 6: formats that apply to strings only — beside a `type` without `string` they say nothing. */
    private const array STRING_FORMATS = [
        'date', 'date-time', 'time', 'duration', 'email', 'idn-email', 'hostname', 'idn-hostname', 'ipv4', 'ipv6',
        'uri', 'uri-reference', 'iri', 'iri-reference', 'uri-template', 'uuid', 'json-pointer',
        'relative-json-pointer', 'regex', 'byte', 'binary', 'password',
    ];

    /** Rule 6: the numeric keywords an `integer` may write as a whole float. */
    private const array NUMERIC_BOUNDS = ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'];

    private const int MAX_ALIAS_HOPS = 32;

    /** What may bound a wrapped `$ref` and still be read as the bare reference: a value or container bound. */
    private const array REFERENCE_BOUND_KEYWORDS = [
        'enum', 'const', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength',
        'maxLength', 'pattern', 'format', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties',
    ];

    /** Rule 8: what a component may say beside a `$ref` to a plain scalar and be read as that scalar, narrowed. */
    private const array SCALAR_NARROWING_KEYWORDS = [
        'enum', 'const', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength',
        'maxLength', 'pattern', 'format',
    ];

    /** Rule 8: what stands beside a narrowing without asserting — it stays on top of the merged scalar. */
    private const array NARROWING_ANNOTATIONS = [
        'description', 'title', 'example', 'examples', 'deprecated', 'externalDocs', 'nullable', 'default',
        'readOnly', 'writeOnly', '$comment', '$id', '$anchor', '$schema',
    ];

    /** Rule 8: what may bound a wrapped list or map at a component's top beside its annotations. */
    private const array CONTAINER_TOP_KEYWORDS = [
        'type', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties',
    ];

    /** Rule 8: the bounds a `{$ref: X, B}` component top may lay over a plain list or map X. */
    private const array CONTAINER_BOUND_KEYWORDS = [
        'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties',
    ];

    /** Keywords that make a schema shape, compose or name more than one value kind. */
    private const array SHAPING_KEYWORDS = [
        'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'discriminator', 'propertyNames', 'dependentSchemas',
        'dependentRequired', 'unevaluatedProperties', 'required',
    ];

    private const string KIND_SCALAR = 'scalar';

    private const string KIND_LIST = 'list';

    private const string KIND_MAP = 'map';

    /** Rule 5: what makes a body a resource without asserting anything — an alias may carry them. */
    private const array ALIAS_RESOURCE_KEYWORDS = ['$id', '$anchor', '$schema', '$defs'];

    private const string POSITION_COMPONENT = 'component';

    private const string POSITION_DISCRIMINATED_MEMBER = 'discriminatedMember';

    /** A member of an `allOf`. */
    private const string POSITION_MEMBER = 'member';

    /** A member of a `oneOf` / `anyOf` without a discriminator. */
    private const string POSITION_UNION_MEMBER = 'unionMember';

    private const string POSITION_OTHER = 'other';

    /**
     * Rule 7: what an `allOf` member beside the one union may not say — a member that names, shapes or
     * composes a schema of its own is no constraint on the union's value.
     */
    private const array UNION_FRAGMENT_REFUSED_KEYWORDS = [
        '$ref', 'properties', 'allOf', 'oneOf', 'anyOf', 'discriminator', 'unevaluatedProperties', 'unevaluatedItems',
    ];

    private bool $openApi30 = false;

    /**
     * The documents as given — the root under '' — for reading what a `$ref` names.
     *
     * @var array<array-key, array<array-key, mixed>>
     */
    private array $documents = [];

    /** The document being shaped: '' for the root, else its file as a `$ref` spells it. */
    private string $currentFile = '';

    /**
     * Whether any document says `unevaluatedProperties` (it reads what `additionalProperties: true`
     * evaluated) or `minProperties` (Symfony mode counts the declared keys unless extra keys are given a
     * place): then `additionalProperties: true` stays.
     */
    private bool $readsEvaluatedProperties = false;

    /**
     * Rule 8: the components whose narrowing is being read right now, against a cycle of narrowings.
     *
     * @var list<string>
     */
    private array $narrowing = [];

    /**
     * Documents read through the loader, by their path from the root document's directory (`filePath()`).
     *
     * @var array<string, array<array-key, mixed>|null>
     */
    private array $loadedDocuments = [];

    /** Whether any document says `unevaluatedItems`: then `items: true` is not vacuous. */
    private bool $readsEvaluatedItems = false;

    /**
     * @param list<string> $rules the rules applied, of {@see ALL_RULES}
     * @param (Closure(string, ?string): (array<array-key, mixed>|null))|null $documentLoader a document not
     *        given in `$externals`, by its path from the root document's directory (`./shared/colours.yaml`
     *        and `../widgets.yaml` read in it are `shared/colours.yaml` and `widgets.yaml`) and the file that
     *        spells it, always null — the root — now; null when it cannot be read. Rule 5 reads the components it declares, to follow an alias
     *        chain through it.
     */
    public function __construct(
        private readonly array $rules = self::ALL_RULES,
        private readonly ?Closure $documentLoader = null,
    ) {
    }

    /**
     * The document in its canonical spelling. `$externals` (file as a `$ref` spells it => document) lets
     * an alias chain be followed into another file; a document without its own `openapi` reads as
     * `$assumedVersion` (the root's, for a referenced file), else as 3.1.
     *
     * @param array<array-key, mixed> $document
     * @param array<string, array<array-key, mixed>> $externals
     * @return array<array-key, mixed>
     */
    public function normalize(array $document, array $externals = [], ?string $assumedVersion = null): array
    {
        return $this->normalizeDocuments(document: $document, externals: $externals, assumedVersion: $assumedVersion)['document'];
    }

    /**
     * The root document and every external one in canonical spelling.
     *
     * @param array<array-key, mixed> $document
     * @param array<string, array<array-key, mixed>> $externals
     * @return array{document: array<array-key, mixed>, externals: array<string, array<array-key, mixed>>}
     */
    public function normalizeDocuments(array $document, array $externals = [], ?string $assumedVersion = null): array
    {
        $version = $document['openapi'] ?? null;
        $version = is_string($version) ? $version : ($assumedVersion ?? '3.1.0');
        $this->documents = ['' => $document] + $externals;
        $this->currentFile = '';
        $this->readsEvaluatedProperties = $this->mentions(node: $this->documents, keyword: 'unevaluatedProperties')
            || $this->mentions(node: $this->documents, keyword: 'minProperties');
        $this->readsEvaluatedItems = $this->mentions(node: $this->documents, keyword: 'unevaluatedItems');
        $shaped = $this->shaped(document: $document, version: $version);
        $versions = ['' => $version];
        $shapedExternals = [];
        foreach ($externals as $file => $external) {
            $this->currentFile = $file;
            $own = $external['openapi'] ?? null;
            $versions[$file] = is_string($own) ? $own : $version;
            $shapedExternals[$file] = $this->shaped(document: $external, version: $versions[$file]);
        }

        $retargeted = [];
        foreach ($shapedExternals as $file => $external) {
            $this->currentFile = $file;
            $this->openApi30 = str_starts_with($versions[$file], '3.0');
            $retargeted[$file] = (array)$this->withAliasesFollowed(node: $external, file: $file, root: $shaped, externals: $shapedExternals);
        }
        $this->currentFile = '';
        $this->openApi30 = str_starts_with($version, '3.0');
        $followed = (array)$this->withAliasesFollowed(node: $shaped, file: null, root: $shaped, externals: $shapedExternals);
        $this->documents = [];

        return [
            'document' => $followed,
            'externals' => $retargeted,
        ];
    }

    /**
     * Rules 1–4 over one document.
     *
     * @param array<array-key, mixed> $document
     * @return array<array-key, mixed>
     */
    private function shaped(array $document, string $version): array
    {
        $this->openApi30 = str_starts_with($version, '3.0');

        return (array)$this->walk(node: $document, namesKeys: false, position: self::POSITION_OTHER, path: []);
    }

    /**
     * @param list<int|string> $path the keys from the document root, for knowing a component's top
     */
    private function walk(mixed $node, bool $namesKeys, string $position, array $path): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $discriminated = !$namesKeys && is_array($node['discriminator'] ?? null);
        $result = [];
        foreach ($node as $key => $value) {
            if (!$namesKeys && (in_array($key, self::DATA_VALUED_KEYWORDS, true) || str_starts_with((string)$key, 'x-') || $key === 'discriminator')) {
                $result[$key] = $value;

                continue;
            }
            $childPath = [...$path, $key];
            $result[$key] = $this->walkChild(
                key: $key,
                value: $value,
                parentNamesKeys: $namesKeys,
                discriminated: $discriminated,
                path: $childPath,
            );
        }
        if ($namesKeys) {
            return $result;
        }

        return $this->canonical(schema: $result, position: $position, path: $path);
    }

    /**
     * @param list<int|string> $path
     */
    private function walkChild(int|string $key, mixed $value, bool $parentNamesKeys, bool $discriminated, array $path): mixed
    {
        if (!$parentNamesKeys && in_array($key, self::COMPOSITIONS, true) && is_array($value) && array_is_list($value)) {
            $members = [];
            foreach ($value as $index => $member) {
                $members[$index] = $this->walk(
                    node: $member,
                    namesKeys: false,
                    position: match (true) {
                        $key === 'allOf' => self::POSITION_MEMBER,
                        $discriminated => self::POSITION_DISCRIMINATED_MEMBER,
                        default => self::POSITION_UNION_MEMBER,
                    },
                    path: [...$path, $index],
                );
            }

            return $members;
        }
        $isComponent = count($path) === 3 && $path[0] === 'components' && $path[1] === 'schemas';

        return $this->walk(
            node: $value,
            namesKeys: !$parentNamesKeys && in_array($key, self::NAME_KEYED_KEYWORDS, true),
            position: $isComponent ? self::POSITION_COMPONENT : self::POSITION_OTHER,
            path: $path,
        );
    }

    /**
     * One schema node, its children already canonical, to a fixpoint of rules 1–4.
     *
     * @param array<array-key, mixed> $schema
     * @param list<int|string> $path the keys from the document root
     * @return array<array-key, mixed>
     */
    private function canonical(array $schema, string $position, array $path): array
    {
        for ($round = 0; $round < 64; $round++) {
            $next = ($this->applies(self::RULE_PLAIN_SPELLINGS) ? $this->plainSpelled($schema) : null)
                ?? ($this->applies(self::RULE_SINGLE_MEMBER) ? $this->collapsedSingleMember(schema: $schema, position: $position) : null)
                ?? ($this->applies(self::RULE_SCALAR_FRAGMENTS) ? $this->foldedScalarFragments($schema) : null)
                ?? ($this->applies(self::RULE_NULL_UNION) ? $this->foldedNullUnion($schema) : null)
                ?? ($this->applies(self::RULE_NULL_UNION) && $this->isBareReferenceSite($position) ? $this->nullComponentInlined($schema) : null)
                ?? ($this->applies(self::RULE_NULLABLE_REFERENCE) ? $this->nullableReferenceWrapped(schema: $schema, position: $position) : null)
                ?? ($this->applies(self::RULE_REFERENCE_SIBLINGS) ? $this->referenceSiblingsWrapped(schema: $schema, position: $position) : null)
                ?? ($this->applies(self::RULE_REFERENCE_SIBLINGS) ? $this->nullableBranchLifted(schema: $schema, position: $position) : null)
                ?? ($this->applies(self::RULE_REFERENCE_SIBLINGS) ? $this->boundReferenceUnwrapped(schema: $schema, position: $position) : null)
                ?? ($this->applies(self::RULE_UNION_FRAGMENTS) && $this->isValueSite(position: $position, path: $path) ? $this->foldedUnionFragments($schema) : null)
                ?? ($this->applies(self::RULE_OBJECT_UNION_MEMBER) && $this->isValueSite(position: $position, path: $path) ? $this->hoistedObjectUnionMember($schema) : null)
                ?? ($this->applies(self::RULE_VALUE_COMPONENT_TOPS) && $position === self::POSITION_COMPONENT ? $this->valueComponentTop(schema: $schema, path: $path) : null)
                ?? ($this->applies(self::RULE_VALUE_COMPONENT_TOPS) && $this->isBareReferenceSite($position) ? $this->boundContainerReferenceBared($schema) : null)
                ?? ($this->applies(self::RULE_NULL_PAIRED_REFERENCE) && !$this->openApi30 && $position === self::POSITION_OTHER ? $this->nullPairedReferenceBared($schema) : null)
                ?? ($this->applies(self::RULE_NULL_PAIRED_REFERENCE) && $position === self::POSITION_OTHER ? $this->nullableUnionMarked($schema) : null)
                ?? ($this->applies(self::RULE_NULL_PAIRED_REFERENCE) && $position === self::POSITION_COMPONENT ? $this->nullPairedScalarAlias($schema) : null);
            if ($next === null) {
                break;
            }
            $schema = $next;
        }

        $schema = $this->applies(self::RULE_NULL_SPELLING) ? $this->withNullSpelledOnce($schema) : $schema;

        if (!$this->isBareReferenceSite($position) || !$this->applies(self::RULE_REFERENCE_SIBLINGS)) {
            return $schema;
        }
        $bared = $this->bareReference(schema: $schema, position: $position);

        // A wrapper bared here may name a null: rule 3's named null, once more.
        return ($this->applies(self::RULE_NULL_UNION) ? $this->nullComponentInlined($bared) : null) ?? $bared;
    }

    /**
     * The reference wrapper the rules above reach at a use site, `{allOf: [{$ref: X}], A}` (A annotations
     * only), as the bare reference `{$ref: X, A}` — the one spelling of "X, annotated", which the generator
     * reads without unwrapping (beside a `$ref` an annotation is honoured in both versions, README.validation).
     * Only below a property, item or map value: a composition member keeps the wrapper (a union member with
     * siblings is a class of its own, an `allOf` parent is found by its bare `$ref`).
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function bareReference(array $schema, string $position): array
    {
        $reference = $this->wrappedReference($schema);
        if ($reference === null) {
            return $schema;
        }
        $siblings = $this->without(schema: $schema, keyword: 'allOf');
        if ($siblings === []) {
            return $schema;
        }
        if (!$this->onlyReferenceAnnotations($siblings)) {
            // A 3.1 `nullable` beside a union member's wrapper is bared all the same, unmarked: kept
            // wrapped, the member was a member of no class and the union lost it.
            return $position === self::POSITION_UNION_MEMBER && $this->onlyAnnotations($siblings) ? $reference + $siblings : $schema;
        }
        if (($siblings['nullable'] ?? null) === true) {
            // Only a 3.0 `nullable` reaches here (`onlyReferenceAnnotations()`): the honoured keyword is
            // marked, so a reader tells it from a 3.1 `{$ref, nullable}`, which is no keyword and refuses null.
            $siblings[self::HONOURED_NULLABLE] = true;
        }

        return $reference + $siblings;
    }

    /**
     * Rule 6: the node with its plain keywords spelled once; null when it already is. Each step fires on
     * schema keywords only, so an OpenAPI object (a parameter's boolean `required`, a media type's map of
     * `examples`) passes through.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function plainSpelled(array $schema): ?array
    {
        $spelled = $this->withTypeListSpelledOnce($schema);
        $spelled = DtoSchemaKeywords::withCanonicalNumbers($spelled);
        $spelled = $this->withNumericDataAsNumbers($spelled);
        $spelled = $this->withIntegerBoundsAsIntegers($spelled);
        $spelled = $this->openApi30 ? $spelled : $this->withScalarConstAsEnum($spelled);
        $spelled = $this->withoutVacuousKeywords($spelled);
        $spelled = $this->withoutEmptyAllOfMembers($spelled);
        $spelled = $this->openApi30 ? $spelled : $this->withSingleExampleAsExample($spelled);

        return $spelled === $schema ? null : $spelled;
    }

    /**
     * `type: [T]` as `type: T`; a longer list without repeats, in {@see TYPE_ORDER}.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withTypeListSpelledOnce(array $schema): array
    {
        $type = $schema['type'] ?? null;
        if (!is_array($type) || $type === [] || !array_is_list($type)) {
            return $schema;
        }
        $names = [];
        foreach ($type as $name) {
            if (!is_string($name)) {
                return $schema;
            }
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        $rank = static function (string $name): int {
            $position = array_search($name, self::TYPE_ORDER, true);

            return $position === false ? count(self::TYPE_ORDER) - 1 : $position;
        };
        usort($names, static fn(string $left, string $right): int => $rank($left) <=> $rank($right));

        return $this->withKeyword(schema: $schema, keyword: 'type', value: count($names) === 1 ? $names[0] : $names);
    }

    /**
     * Where the `type` admits numbers and no string: a `default`, `const`, `example` and an `enum` or
     * `examples` member written as a numeric string (`default: "5"`) is the number — of the type, or it is
     * left as written (`"2.5"` on an `integer`, which `SpecDiagnostics` refuses). The one conversion of a
     * data value; `SpecDiagnostics` warns about each.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withNumericDataAsNumbers(array $schema): array
    {
        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);
        $integerOnly = in_array('integer', $types, true) && !in_array('number', $types, true);
        if ((!$integerOnly && !in_array('number', $types, true)) || in_array('string', $types, true)) {
            return $schema;
        }
        $asNumber = static function (mixed $value) use ($integerOnly): mixed {
            $number = DtoSchemaKeywords::canonicalNumber($value);

            if (!$integerOnly || !is_float($number)) {
                return $number;
            }

            return is_finite($number) && floor($number) === $number && abs($number) < 2 ** 52 ? (int)$number : $value;
        };
        foreach (['default', 'const', 'example'] as $keyword) {
            if (array_key_exists($keyword, $schema) && is_string($schema[$keyword])) {
                $schema = $this->withKeyword(schema: $schema, keyword: $keyword, value: $asNumber($schema[$keyword]));
            }
        }
        foreach (['enum', 'examples'] as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (is_array($members) && array_is_list($members)) {
                $schema = $this->withKeyword(schema: $schema, keyword: $keyword, value: array_map($asNumber, $members));
            }
        }

        return $schema;
    }

    /**
     * Where `integer` is the only numeric type: a bound written as a whole float (`1.0`) is the integer,
     * and `multipleOf: 1` (every integer is one) goes.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withIntegerBoundsAsIntegers(array $schema): array
    {
        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);
        if (!in_array('integer', $types, true) || in_array('number', $types, true)) {
            return $schema;
        }
        foreach (self::NUMERIC_BOUNDS as $keyword) {
            $value = $schema[$keyword] ?? null;
            if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 2 ** 52) {
                $schema = $this->withKeyword(schema: $schema, keyword: $keyword, value: (int)$value);
            }
        }
        if (($schema['multipleOf'] ?? null) === 1) {
            $schema = $this->without(schema: $schema, keyword: 'multipleOf');
        }

        return $schema;
    }

    /**
     * 3.1: `const: v` as `enum: [v]` where v is a value no enum class carries — a boolean, null or a
     * fraction. A string or integer `const` stays: as an `enum` it would become a PHP enum class, as a
     * `const` it is a scalar. An array or object `const` stays too: the Laravel modes hand an object `enum`
     * to the framework's own rule, whose message does not quote the member the `const` message quotes.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withScalarConstAsEnum(array $schema): array
    {
        if (!array_key_exists('const', $schema) || array_key_exists('enum', $schema)) {
            return $schema;
        }
        $value = $schema['const'];
        if (!is_bool($value) && $value !== null && !(is_float($value) && floor($value) !== $value)) {
            return $schema;
        }
        $spelled = [];
        foreach ($schema as $keyword => $existing) {
            if ($keyword === 'const') {
                $spelled['enum'] = [$value];

                continue;
            }
            $spelled[$keyword] = $existing;
        }

        return $spelled;
    }

    /**
     * `additionalProperties: true` beside named properties, `items: true|{}`, `required: []` and a
     * string-only `format` beside a `type` that admits no string: each says nothing, and goes.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withoutVacuousKeywords(array $schema): array
    {
        $vacuous = [];
        // Only beside named properties, where the object is a class either way: on an object without
        // them `additionalProperties: true` is what makes the generator hold a map (an array) instead of
        // a class of its own, and `{}` reads as "extra keys have a schema" — a different PHP API each.
        $named = is_array($schema['properties'] ?? null) && $schema['properties'] !== [];
        if (!$this->readsEvaluatedProperties && $named && ($schema['additionalProperties'] ?? null) === true) {
            $vacuous[] = 'additionalProperties';
        }
        if (!$this->readsEvaluatedItems && in_array($schema['items'] ?? null, [true, []], true)) {
            $vacuous[] = 'items';
        }
        if (($schema['required'] ?? null) === []) {
            $vacuous[] = 'required';
        }
        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);
        $types = array_values(array_filter($types, static fn(mixed $name): bool => $name !== 'null'));
        if ($types !== [] && !in_array('string', $types, true) && in_array($schema['format'] ?? null, self::STRING_FORMATS, true)) {
            $vacuous[] = 'format';
        }
        if ($vacuous === []) {
            return $schema;
        }
        $kept = [];
        foreach ($schema as $keyword => $value) {
            if (!in_array($keyword, $vacuous, true)) {
                $kept[$keyword] = $value;
            }
        }

        return $kept;
    }

    /**
     * An `allOf` member `{}` asserts nothing: it goes, as long as another member stays (a lone `{}` is
     * rule 1's). A union keeps its `{}`: there it is a member that takes everything.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withoutEmptyAllOfMembers(array $schema): array
    {
        $members = $schema['allOf'] ?? null;
        if (!is_array($members) || !array_is_list($members) || !in_array([], $members, true)) {
            return $schema;
        }
        $kept = array_values(array_filter($members, static fn(mixed $member): bool => $member !== []));

        return $kept === [] ? $schema : $this->withKeyword(schema: $schema, keyword: 'allOf', value: $kept);
    }

    /**
     * 3.1: a schema's `examples: [x]` (one value, no `example` beside it) as `example: x` — both annotate, and
     * `example` is the keyword docblocks read. Not on a parameter, header or media type, whose `examples` is
     * a map of Example Objects.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withSingleExampleAsExample(array $schema): array
    {
        $examples = $schema['examples'] ?? null;
        if (
            !is_array($examples)
            || count($examples) !== 1
            || !array_is_list($examples)
            || array_key_exists('example', $schema)
            || array_intersect(array_keys($schema), ['schema', 'content', 'in']) !== []
        ) {
            return $schema;
        }
        $spelled = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword === 'examples') {
                $spelled['example'] = $examples[0];

                continue;
            }
            $spelled[$keyword] = $value;
        }

        return $spelled;
    }

    /**
     * The schema with `$keyword` set to `$value`, in its place when it is there already.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withKeyword(array $schema, string $keyword, mixed $value): array
    {
        $schema[$keyword] = $value;

        return $schema;
    }

    /**
     * Whether `$keyword` is a key anywhere in the node.
     */
    private function mentions(mixed $node, string $keyword): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (array_key_exists($keyword, $node)) {
            return true;
        }
        foreach ($node as $value) {
            if ($this->mentions(node: $value, keyword: $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function applies(string $rule): bool
    {
        return in_array($rule, $this->rules, true);
    }

    /**
     * Rule 1.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function collapsedSingleMember(array $schema, string $position): ?array
    {
        foreach (self::COMPOSITIONS as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (!is_array($members) || count($members) !== 1 || !array_is_list($members) || !is_array($members[0])) {
                continue;
            }
            if (array_key_exists('discriminator', $schema)) {
                return null;
            }
            $member = $members[0];
            $siblings = $this->without(schema: $schema, keyword: $keyword);
            if (array_key_exists('$ref', $member)) {
                // A bare wrapper around a reference is the reference — `oneOf: [$ref X]` too: a union of
                // one class is that class. But at a component's top it is a class of its own (`allOf` =
                // inheritance, a union = an interface), and a discriminated member is matched by its `$ref`.
                if (!$this->isUseSite($position)) {
                    return null;
                }
                if ($siblings === []) {
                    return $member;
                }

                return $keyword === 'allOf' && $this->applies(self::RULE_REFERENCE_SIBLINGS)
                    ? $this->referenceSiblingsMerged(member: $member, siblings: $siblings)
                    : null;
            }
            if ($keyword === 'allOf' && $this->applies(self::RULE_REFERENCE_SIBLINGS) && $this->isUseSite($position) && $this->wrappedReference($member) !== null) {
                // `{allOf: [{allOf: [$ref X], A}], S}` is `{allOf: [$ref X], A, S}`: both say X and A and S.
                return $this->referenceSiblingsMerged(member: $member, siblings: $siblings);
            }

            // Beside asserting siblings the wrapper stays: `{allOf: [{properties}], oneOf: [...]}` flattened
            // to `{properties, oneOf}` is the same schema, but the generator writes it back without the
            // properties (`.local/3.0-normalizer.md`, "Wiring").
            if (!$this->onlyAnnotations($siblings)) {
                return null;
            }

            return $this->merged(first: $member, second: $siblings);
        }

        return null;
    }

    /**
     * Rule 2.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function foldedScalarFragments(array $schema): ?array
    {
        $fragments = $schema['allOf'] ?? null;
        if (!is_array($fragments) || count($fragments) < 2 || !array_is_list($fragments)) {
            return null;
        }
        $siblings = $this->without(schema: $schema, keyword: 'allOf');
        foreach (array_keys($siblings) as $keyword) {
            if (!$this->annotates($keyword)) {
                return null;
            }
        }
        $typed = 0;
        $nullableFragment = null;
        foreach ($fragments as $index => $fragment) {
            if (!is_array($fragment) || $fragment === [] || array_is_list($fragment)) {
                return null;
            }
            foreach (array_keys($fragment) as $keyword) {
                if (!in_array($keyword, self::SCALAR_FRAGMENT_KEYWORDS, true) && !$this->annotates($keyword)) {
                    return null;
                }
            }
            if (array_key_exists('type', $fragment)) {
                $typed++;
                if (!$this->isScalarType($fragment['type'])) {
                    return null;
                }
            }
            if (array_key_exists('nullable', $fragment)) {
                if ($fragment['nullable'] !== true || !array_key_exists('type', $fragment) || $nullableFragment !== null) {
                    return null;
                }
                $nullableFragment = $index;
            }
        }
        if ($typed === 0) {
            return null;
        }
        if ($nullableFragment !== null) {
            // The fragments without `nullable` refuse null wherever they say a `type`, an `enum` or a
            // `const` that does not list it: folded beside `nullable`, they would take it.
            foreach ($fragments as $index => $fragment) {
                if ($index !== $nullableFragment && ($this->refusesNull($fragment) || array_key_exists('type', $fragment))) {
                    return null;
                }
            }
        }

        $folded = [];
        foreach ($fragments as $fragment) {
            // Which fragment may carry `nullable` is settled above.
            $next = $this->merged(first: $folded, second: $fragment, nullableChecked: false);
            if ($next === null) {
                return null;
            }
            $folded = $next;
        }

        return $this->merged(first: $folded, second: $siblings);
    }

    /**
     * Rule 10: `{allOf: [O…, U], S}` — U an inline `oneOf` / `anyOf` whose every branch is an object (a
     * `$ref`, or `properties`, `required` or `type: object`), at least one other member O naming an object
     * (a `$ref` or `properties`) — as `{allOf: [O…], <U's keyword>: <U's branches>, S}`, U's discriminator
     * beside it as well. What else U says stays a member. Refused when the keyword (or a discriminator) is
     * already beside the `allOf`, or when two members are unions of the same keyword.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function hoistedObjectUnionMember(array $schema): ?array
    {
        $members = $schema['allOf'] ?? null;
        if (!is_array($members) || !array_is_list($members)) {
            return null;
        }
        $union = null;
        $kept = [];
        $namesAnObject = false;
        foreach ($members as $index => $member) {
            if (!is_array($member)) {
                $kept[] = $member;

                continue;
            }
            $keywords = array_values(array_filter(['oneOf', 'anyOf'], static fn(string $keyword): bool => is_array($member[$keyword] ?? null)));
            // Not with an `unevaluated*` beside the union: it reads what the union evaluated, and left behind
            // as a member of its own it would evaluate nothing.
            if (
                count($keywords) === 1
                && !array_key_exists('$ref', $member)
                && !array_key_exists('unevaluatedProperties', $member)
                && !array_key_exists('unevaluatedItems', $member)
                && $this->branchesAreObjects($member[$keywords[0]])
            ) {
                if ($union !== null) {
                    return null;
                }
                $union = ['index' => $index, 'keyword' => $keywords[0], 'member' => $member];

                continue;
            }
            $namesAnObject = $namesAnObject || is_string($member['$ref'] ?? null) || is_array($member['properties'] ?? null);
            $kept[] = $member;
        }
        if ($union === null || !$namesAnObject || array_key_exists($union['keyword'], $schema)) {
            return null;
        }
        $member = $union['member'];
        $moved = [$union['keyword'] => $member[$union['keyword']]];
        if (array_key_exists('discriminator', $member)) {
            if (array_key_exists('discriminator', $schema)) {
                return null;
            }
            $moved['discriminator'] = $member['discriminator'];
        }
        $remainder = array_diff_key($member, [$union['keyword'] => true, 'discriminator' => true, 'description' => true, 'title' => true]);
        if ($remainder !== []) {
            $kept[] = $remainder;
        }

        return [...$schema, 'allOf' => $kept, ...$moved];
    }

    /**
     * Rule 10: whether every branch of a union is an object schema.
     *
     * @param array<array-key, mixed> $branches
     */
    private function branchesAreObjects(array $branches): bool
    {
        if ($branches === [] || !array_is_list($branches)) {
            return false;
        }
        foreach ($branches as $branch) {
            $isObject = is_array($branch) && (
                is_string($branch['$ref'] ?? null)
                || is_array($branch['properties'] ?? null)
                || is_array($branch['required'] ?? null)
                || ($branch['type'] ?? null) === 'object'
            );
            if (!$isObject) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rule 7: `{allOf: [U, F…], S}` — exactly one member U a `oneOf` / `anyOf` (no `$ref` beside it), every
     * other member F only constraining (none of {@see UNION_FRAGMENT_REFUSED_KEYWORDS}; a `true` member says
     * nothing) — as U with F and S beside it: the value is one of U's members and meets F and S either way.
     * Refused when a keyword would come from two sides, or when U reads what its members evaluated
     * (`unevaluated*`) and an F would add to it. A 3.0 `nullable` in S stands beside the union then, which
     * is how the generator read it beside the wrapper (`.local/3.0-normalizer.md`, rule 7).
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function foldedUnionFragments(array $schema): ?array
    {
        $members = $schema['allOf'] ?? null;
        if (!is_array($members) || $members === [] || !array_is_list($members)) {
            return null;
        }
        $union = null;
        $fragments = [];
        foreach ($members as $member) {
            if ($member === true) {
                continue;
            }
            if (!is_array($member)) {
                return null;
            }
            if (is_array($member['oneOf'] ?? null) || is_array($member['anyOf'] ?? null)) {
                if ($union !== null || array_key_exists('$ref', $member)) {
                    return null;
                }
                $union = $member;

                continue;
            }
            foreach (self::UNION_FRAGMENT_REFUSED_KEYWORDS as $keyword) {
                if (array_key_exists($keyword, $member)) {
                    return null;
                }
            }
            // A 3.0 `nullable` adds null to ITS fragment's type only. Beside the union it would read "the
            // union, or null" — null passed a union that refuses it (README.validation: folding must not
            // spread `nullable` into another branch).
            if (array_key_exists('nullable', $member)) {
                return null;
            }
            $fragments[] = $member;
        }
        if ($union === null) {
            return null;
        }
        if ($fragments !== [] && (array_key_exists('unevaluatedProperties', $union) || array_key_exists('unevaluatedItems', $union))) {
            return null;
        }
        $folded = $union;
        foreach ([...$fragments, $this->without(schema: $schema, keyword: 'allOf')] as $part) {
            foreach ($part as $keyword => $value) {
                if (array_key_exists($keyword, $folded)) {
                    return null;
                }
                $folded[$keyword] = $value;
            }
        }

        return $folded;
    }

    /**
     * Rule 7's sites: a property's value, a list's `items`, a map's `additionalProperties` and a member of
     * an undiscriminated union — where the value is read as one of the union's members. Not a component's
     * or a request body's top (there an `allOf` around a union of classes is a class of its own), not an
     * `allOf` member, not a discriminated member.
     *
     * @param list<int|string> $path
     */
    private function isValueSite(string $position, array $path): bool
    {
        if ($position === self::POSITION_UNION_MEMBER) {
            return true;
        }
        if ($position !== self::POSITION_OTHER || $path === []) {
            return false;
        }
        $key = $path[array_key_last($path)];

        return in_array($key, ['items', 'additionalProperties'], true) || (count($path) >= 2 && $path[count($path) - 2] === 'properties');
    }

    /**
     * Rule 3, the fold: 3.1 `anyOf|oneOf: [S, {type: null}]` as `S` with `"null"` in its `type`.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function foldedNullUnion(array $schema): ?array
    {
        if ($this->openApi30) {
            return null;
        }
        $pair = $this->nullPair($schema);
        if ($pair === null) {
            return null;
        }
        $other = $pair['other'];
        $type = $other['type'] ?? null;
        if (
            !is_string($type)
            || $type === 'null'
            || array_key_exists('const', $other)
            || array_key_exists('nullable', $other)
            || array_intersect(array_keys($other), [...self::COMPOSITIONS, 'not', '$ref', 'discriminator', 'if']) !== []
        ) {
            return null;
        }
        $other['type'] = [$type, 'null'];
        if (is_array($other['enum'] ?? null) && !in_array(null, $other['enum'], true)) {
            $other['enum'] = [...$other['enum'], null];
        }

        return $this->merged(first: $other, second: $this->without(schema: $schema, keyword: $pair['op']));
    }

    /**
     * Rule 4, the 3.0 half: `{$ref: X, nullable: true}` as `{allOf: [{$ref: X}], nullable: true}`.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function nullableReferenceWrapped(array $schema, string $position): ?array
    {
        if (!$this->openApi30 || !$this->isUseSite($position) || !is_string($schema['$ref'] ?? null) || ($schema['nullable'] ?? null) !== true) {
            return null;
        }
        $wrapped = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword === '$ref') {
                continue;
            }
            if (!$this->annotates($keyword) && $keyword !== 'nullable') {
                return null;
            }
            $wrapped[$keyword] = $value;
        }

        return ['allOf' => [['$ref' => $schema['$ref']]]] + $wrapped;
    }

    /**
     * Rule 4, the sibling half: `{$ref: X, S…}` as `{allOf: [{$ref: X}], S…}` — one spelling of "X, and
     * also S", the one 3.0 offers and rule 4's nullable reference already uses. Equal in 3.1, and in 3.0
     * under the reading this library documents (README.validation: a keyword beside a 3.0 `$ref` is
     * honoured). Only where the `$ref` is the schema of a use site — a property, an item, a map value —
     * not at a component's top (`allOf` = inheritance there) and not as a member of a composition (an
     * `allOf` parent is found by its `$ref`; a union member with siblings is a class of its own).
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function referenceSiblingsWrapped(array $schema, string $position): ?array
    {
        if ($position !== self::POSITION_OTHER || !$this->isSchemaReference($schema['$ref'] ?? null)) {
            return null;
        }
        $siblings = $this->without(schema: $schema, keyword: '$ref');
        if ($siblings === [] || !$this->onlyReferenceAnnotations($siblings)) {
            return null;
        }

        return ['allOf' => [['$ref' => $schema['$ref']]]] + $siblings;
    }

    /**
     * Rule 4, the 3.0 `nullable` fragment: `{allOf: [{$ref: X}, {nullable: true}]}` (either order) as the
     * nullable reference `{allOf: [{$ref: X}], nullable: true}` — the generator reads a lone `nullable`
     * fragment as nullability of the whole, so the two are one. Beside several references the same:
     * `{allOf: [{$ref: Cat}, {$ref: Dog}, {nullable: true}]}` is the merged class or null, `{allOf: [{$ref:
     * Cat}, {$ref: Dog}], nullable: true}` — below a property, list item or map value only (a composition
     * member keeps its fragment).
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function nullableBranchLifted(array $schema, string $position): ?array
    {
        $members = $schema['allOf'] ?? null;
        if (!$this->openApi30 || !$this->isUseSite($position) || !is_array($members) || count($members) < 2 || !array_is_list($members)) {
            return null;
        }
        if (count($members) > 2 && $position !== self::POSITION_OTHER) {
            return null;
        }
        if (array_key_exists('nullable', $schema) && $schema['nullable'] !== true) {
            return null;
        }
        $references = [];
        $fragments = 0;
        foreach ($members as $member) {
            if ($member === ['nullable' => true]) {
                $fragments++;

                continue;
            }
            if (!is_array($member) || array_keys($member) !== ['$ref'] || !$this->isSchemaReference($member['$ref'])) {
                return null;
            }
            $references[] = $member;
        }
        if ($fragments !== 1) {
            return null;
        }

        return ['allOf' => $references] + $this->without(schema: $schema, keyword: 'allOf') + ['nullable' => true];
    }

    /**
     * Rule 4, the bounded half: `{allOf: [{$ref: X, B}], A}` — one reference wrapped with bounds B beside
     * it (`enum`, `const`, a bound of a value or of a container) and annotations A (a 3.0 `nullable`
     * included) beside the wrapper — as the bare `{$ref: X, B, A}`, the spelling the generator reads such a
     * reference in (README.validation: a keyword beside a `$ref` is honoured). Below a property, item or
     * map value, as an undiscriminated union member, and at a component's top: `Kiwi: {allOf: [{$ref:
     * Coral, maxItems: 1}]}` bounds the list Coral names and is no class of its own. Not as an `allOf`
     * member (a parent is found by its `$ref`) and not as a discriminated member.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function boundReferenceUnwrapped(array $schema, string $position): ?array
    {
        if (!in_array($position, [self::POSITION_OTHER, self::POSITION_UNION_MEMBER, self::POSITION_COMPONENT], true)) {
            return null;
        }
        $members = $schema['allOf'] ?? null;
        if (!is_array($members) || count($members) !== 1 || !array_is_list($members) || !is_array($members[0])) {
            return null;
        }
        $reference = $members[0];
        if (!$this->isSchemaReference($reference['$ref'] ?? null)) {
            return null;
        }
        $bounded = false;
        foreach (array_keys($reference) as $keyword) {
            if ($keyword === '$ref' || $this->annotates($keyword)) {
                continue;
            }
            if (!in_array($keyword, self::REFERENCE_BOUND_KEYWORDS, true)) {
                return null;
            }
            $bounded = true;
        }
        $siblings = $this->without(schema: $schema, keyword: 'allOf');
        if (!$bounded || !$this->onlyReferenceAnnotations($siblings) || array_intersect_key($reference, $siblings) !== []) {
            return null;
        }
        if (array_key_exists('nullable', $siblings) && ($siblings['nullable'] !== true || array_key_exists('enum', $reference) || array_key_exists('const', $reference))) {
            // A 3.0 `nullable` beside the wrapper widens the reference (rule 4), and a bound of a value or
            // a container refuses no null; an `enum` or `const` does, and moved beside it would take null.
            return null;
        }

        return $reference + $siblings;
    }

    /**
     * `{allOf: [{$ref: X}], <A>}` read out of a one-member wrapper's member (`{$ref: X, <A>}` or the
     * wrapper itself) and merged with what stands beside the outer wrapper, as one wrapper; null when
     * the two sides disagree or the merge is unsound.
     *
     * @param array<array-key, mixed> $member
     * @param array<array-key, mixed> $siblings
     * @return array<array-key, mixed>|null
     */
    private function referenceSiblingsMerged(array $member, array $siblings): ?array
    {
        $reference = $this->wrappedReference($member);
        if ($reference === null) {
            if (!$this->isSchemaReference($member['$ref'] ?? null)) {
                return null;
            }
            $reference = ['$ref' => $member['$ref']];
            $own = $this->without(schema: $member, keyword: '$ref');
        } else {
            // A 3.0 `nullable` beside an `allOf` widens what it wraps only where that is a `$ref`.
            if (array_key_exists('nullable', $siblings)) {
                return null;
            }
            $own = $this->without(schema: $member, keyword: 'allOf');
        }
        if ($own === [] || array_key_exists('allOf', $siblings)) {
            return null;
        }
        // A 3.0 `nullable` beside the outer wrapper reaches the reference only: merged beside the
        // member's own assertions it would widen them too.
        if ($this->openApi30 && array_key_exists('nullable', $siblings) && !$this->onlyAnnotations($own)) {
            return null;
        }
        $merged = $this->merged(first: $own, second: $siblings);

        return $merged === null || !$this->onlyReferenceAnnotations($merged) ? null : ['allOf' => [$reference]] + $merged;
    }

    /**
     * Rules 3 and 4, 3.1: `{anyOf|oneOf: [{$ref: X}, {type: null}], S}` (either order, S annotations) below a
     * property, item or map value as `{$ref: X, nullable: true, S}`, the `nullable` marked honoured
     * ({@see HONOURED_NULLABLE}) — one spelling of "X or null" with the 3.0 idiom's. The
     * member may carry annotations beside its `$ref`; they join S unless S says the same keyword.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function nullPairedReferenceBared(array $schema): ?array
    {
        $pair = $this->nullPair($schema);
        $other = $pair['other'] ?? null;
        if ($pair === null || !is_array($other) || !$this->isSchemaReference($other['$ref'] ?? null)) {
            return null;
        }
        $own = $this->without(schema: $other, keyword: '$ref');
        $siblings = $this->without(schema: $schema, keyword: $pair['op']);
        foreach (array_keys($own) as $keyword) {
            if (!$this->annotates($keyword) || array_key_exists($keyword, $siblings)) {
                return null;
            }
        }
        // `oneOf` takes null only where X cannot: X admitting null too, the pair refuses it.
        if (array_key_exists('nullable', $siblings) || ($pair['op'] === 'oneOf' && !$this->cannotBeNull(schema: $other, file: $this->currentFile, unions: true))) {
            return null;
        }

        return ['$ref' => $other['$ref'], 'nullable' => true] + $siblings + $own + [self::HONOURED_NULLABLE => true];
    }

    /**
     * Rules 3 and 4, an inline union: "one of M, or null" has one spelling below a property, item or map
     * value, `{oneOf|anyOf: M, nullable: true, S}` with the `nullable` marked honoured ({@see
     * HONOURED_NULLABLE}) — as a reference gets it. 3.1 writes it as the null pair of the union,
     * `{anyOf|oneOf: [{oneOf|anyOf: M, D}, {type: null}], S}` (D the union's discriminator, annotations and
     * the keywords asserting on its value that null passes, `minProperties: 1`), 3.0 as `{allOf: [{oneOf|anyOf:
     * M, D}], nullable: true}`, which rule 1 has already merged to the unmarked `{oneOf|anyOf: M, D, nullable:
     * true}`. D stays on the union. Only a union none of whose members can be null: one that can takes null
     * itself, and `oneOf` then refuses it where `anyOf` admits it.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function nullableUnionMarked(array $schema): ?array
    {
        if ($this->openApi30) {
            $core = $this->without(schema: $schema, keyword: 'nullable');

            return ($schema['nullable'] ?? null) === true && !array_key_exists(self::HONOURED_NULLABLE, $schema) && $this->isNullFreeUnion($core)
                ? $schema + [self::HONOURED_NULLABLE => true]
                : null;
        }
        $pair = $this->nullPair($schema);
        $other = $pair['other'] ?? null;
        if ($pair === null || !is_array($other) || !$this->isNullFreeUnion($other)) {
            return null;
        }
        $siblings = $this->without(schema: $schema, keyword: $pair['op']);
        if (array_key_exists('nullable', $siblings) || array_intersect_key($other, $siblings) !== []) {
            return null;
        }

        return $other + ['nullable' => true] + $siblings + [self::HONOURED_NULLABLE => true];
    }

    /**
     * See `nullableUnionMarked()`: an inline `oneOf` or `anyOf` of two or more members, none of which can be
     * null. Beside it a `discriminator`, annotations and keywords asserting on the union's value that null
     * passes under either spelling: what speaks of one type only (`minProperties`, `required`, `maxItems`,
     * `minimum`, …), a non-null `type` and an `enum` / `const` (a 3.0 `nullable` admits null beside them,
     * README.validation). They stay on the union. Not beside `not` or a conditional: a 3.0 `nullable`
     * leaves them to judge null (README.validation), the 3.1 null member does not — two schemas, each
     * kept as written. Nor beside an `allOf` or a `$ref`.
     *
     * @param array<array-key, mixed> $schema
     */
    private function isNullFreeUnion(array $schema): bool
    {
        $unions = array_values(array_intersect(self::UNIONS, array_keys($schema)));
        $members = count($unions) === 1 ? $schema[$unions[0]] : null;
        if (!is_array($members) || !array_is_list($members) || count($members) < 2) {
            return false;
        }
        if (array_intersect(array_keys($schema), self::NULL_JUDGING_UNION_SIBLINGS) !== []) {
            return false;
        }
        $type = $schema['type'] ?? null;
        if (DtoSchemaKeywords::typeAdmitsNull($type)) {
            return false;
        }
        // Each member on its own: a keyword beside the union (`type: object`) refusing null says nothing
        // about a member that admits it, where `oneOf` and `anyOf` differ.
        foreach ($members as $member) {
            if (!is_array($member) || !$this->cannotBeNull(schema: $member, file: $this->currentFile, unions: true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rules 3 and 4 at a component's top: "a scalar or null" — the null pair of a reference to a scalar
     * component — is the nullable alias of that scalar, `{$ref: X, nullable: true}`; around an object the
     * pair stays a union of its own.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function nullPairedScalarAlias(array $schema): ?array
    {
        $ref = $this->nullPair($schema)['other']['$ref'] ?? null;

        return is_string($ref) && $this->valueKind(ref: $ref, hops: 0) === self::KIND_SCALAR ? $this->nullPairedReferenceBared($schema) : null;
    }

    /**
     * Rule 3, a named null: a 3.1 `{$ref: N}` (annotations beside) to a component that only admits null —
     * `N: {type: null}` — is `{type: null}`, so a union beside it is the null pair rule 3 and rule 9 read.
     * Left a reference, `anyOf: [{$ref: Shape}, {$ref: N}]` was a union of two classes, and yii3 took a
     * list for it. Below a property, item, map value or undiscriminated union member only: no class is
     * named by it there. 3.0 defines no `{type: null}` and keeps its reading.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function nullComponentInlined(array $schema): ?array
    {
        $ref = $schema['$ref'] ?? null;
        if ($this->openApi30 || !is_string($ref)) {
            return null;
        }
        $siblings = $this->without(schema: $schema, keyword: '$ref');
        // Through aliases (rule 5 follows them only after this walk): `{$ref: Gap}`, `Gap: {$ref: Nothing}`.
        $file = $this->currentFile === '' ? null : $this->currentFile;
        $body = $this->componentBody($this->aliasEnd(ref: $ref, file: $file, root: $this->documents[''] ?? [], externals: $this->documents)['ref']);
        if ($body === null || !$this->onlyReferenceAnnotations($siblings) || !in_array($body['type'] ?? null, ['null', ['null']], true)) {
            return null;
        }
        foreach (array_keys($body) as $keyword) {
            if ($keyword !== 'type' && !$this->annotates($keyword)) {
                return null;
            }
        }

        return ['type' => 'null'] + $siblings;
    }

    /**
     * Rule 8 at a component's top, null when it does not fire:
     * - `{allOf: [{$ref: X}], S}` with X a value component (`valueKind()`) is `{$ref: X, S}` — around an
     *   OBJECT that wrapper is inheritance, around a value it only names the value. S annotations (a
     *   `nullable` too, marked when it is the 3.0 keyword), and beside a list or a map also a `type` and
     *   the container bounds;
     * - `{$ref: X, B}` with X a plain scalar (a scalar `type`, nothing that names, composes or shapes)
     *   and B only `enum`, `const`, value bounds and annotations is X's body narrowed by B: B and X merged,
     *   or both as `allOf` members where they share a keyword. The component stays; X keeps its own;
     * - `{$ref: X, B}` with X a plain list or map and B only count bounds and annotations is X's body with
     *   B — kept as a class of its own holding B alone, it checked none of X's items or values. A bound X
     *   sets itself leaves it as written.
     *
     * @param array<array-key, mixed> $schema
     * @param list<int|string> $path
     * @return array<array-key, mixed>|null
     */
    private function valueComponentTop(array $schema, array $path): ?array
    {
        $reference = $this->wrappedReference($schema);
        if ($reference !== null) {
            return $this->valueReferenceBared(reference: $reference, siblings: $this->without(schema: $schema, keyword: 'allOf'));
        }
        $ref = $schema['$ref'] ?? null;
        $own = $this->without(schema: $schema, keyword: '$ref');
        if (!is_string($ref) || !str_starts_with($ref, self::LOCAL_PREFIX) || $own === []) {
            return null;
        }
        $asserting = [];
        $bounds = [];
        $top = [];
        foreach ($own as $keyword => $value) {
            if (in_array($keyword, self::SCALAR_NARROWING_KEYWORDS, true)) {
                $asserting[$keyword] = $value;
            } elseif (in_array($keyword, self::CONTAINER_BOUND_KEYWORDS, true)) {
                $bounds[$keyword] = $value;
            } elseif (in_array($keyword, self::NARROWING_ANNOTATIONS, true) || str_starts_with((string)$keyword, 'x-')) {
                $top[$keyword] = $value;
            } else {
                return null;
            }
        }
        $name = (string)($path[2] ?? '');
        if ($asserting !== [] && $bounds !== []) {
            return null;
        }
        if ($bounds !== []) {
            $target = $this->plainValueBody(ref: $ref, visited: [$name], container: true);
            $asserting = $bounds;
        } else {
            $target = $asserting === [] ? null : $this->plainValueBody(ref: $ref, visited: [$name], container: false);
        }
        if ($target === null) {
            return null;
        }
        if (array_intersect_key($asserting, $target) === []) {
            return $own + $target;
        }

        // A bound the list or map sets itself as well holds together with it; no fragment pair says that
        // at a component's top without making it a class.
        return $bounds !== [] ? null : $top + ['allOf' => [$asserting, $target]];
    }

    /**
     * Rule 8 at a use site: `{allOf: [{$ref: X}], S}` with X a list or a map and S more than annotations (a
     * container bound, a `type`, a 3.1 `nullable`) is `{$ref: X, S}` — the spelling the bare reference with
     * keywords beside it already has. An object X keeps its wrapper: beside a class the generator reads
     * the two spellings apart. Annotations alone are rule 4's (`bareReference()`).
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>|null
     */
    private function boundContainerReferenceBared(array $schema): ?array
    {
        $reference = $this->wrappedReference($schema);
        $siblings = $this->without(schema: $schema, keyword: 'allOf');
        if ($reference === null || $this->onlyReferenceAnnotations($siblings) || !in_array($this->valueKind(ref: $reference['$ref'], hops: 0), [self::KIND_LIST, self::KIND_MAP], true)) {
            return null;
        }

        return $this->valueReferenceBared(reference: $reference, siblings: $siblings);
    }

    /**
     * See `valueComponentTop()`: the wrapped reference bare, or null when X is no value or S says more.
     *
     * @param array{'$ref': string} $reference
     * @param array<array-key, mixed> $siblings
     * @return array<array-key, mixed>|null
     */
    private function valueReferenceBared(array $reference, array $siblings): ?array
    {
        $kind = $this->valueKind(ref: $reference['$ref'], hops: 0);
        if ($kind === null) {
            return null;
        }
        foreach (array_keys($siblings) as $keyword) {
            if ($this->annotates($keyword) || $keyword === 'nullable') {
                continue;
            }
            if ($kind === self::KIND_SCALAR || !in_array($keyword, self::CONTAINER_TOP_KEYWORDS, true)) {
                return null;
            }
        }
        if ($this->openApi30 && ($siblings['nullable'] ?? null) === true) {
            $siblings[self::HONOURED_NULLABLE] = true;
        }

        return $reference + $siblings;
    }

    /**
     * The kind of value a schema reference names — a scalar (an enum included), a list or a map — read
     * through aliases; null for an object class, a union of objects, anything not plainly a value, a
     * reference that leaves the documents given, or a cycle.
     */
    private function valueKind(string $ref, int $hops): ?string
    {
        $body = $hops < self::MAX_ALIAS_HOPS ? $this->componentBody($ref) : null;
        if ($body === null) {
            return null;
        }
        $next = $body['$ref'] ?? $this->wrappedReference($body)['$ref'] ?? null;
        if (is_string($next)) {
            $siblings = $this->without(schema: $body, keyword: array_key_exists('$ref', $body) ? '$ref' : 'allOf');

            return $this->onlyAnnotations($siblings) ? $this->valueKind(ref: $next, hops: $hops + 1) : null;
        }
        foreach (self::UNIONS as $keyword) {
            $members = $body[$keyword] ?? null;
            if (is_array($members) && $members !== [] && $this->onlyAnnotations($this->without(schema: $body, keyword: $keyword))) {
                // A union of values — scalars, lists, maps, inline or named (a wrapped name too) — is a value
                // as a scalar is: no class, annotations only beside it.
                foreach ($members as $member) {
                    if (!in_array($this->memberValueKind(member: $member, hops: $hops), [self::KIND_SCALAR, self::KIND_LIST, self::KIND_MAP], true)) {
                        return null;
                    }
                }

                return self::KIND_SCALAR;
            }
        }

        return $this->ownValueKind($body);
    }

    /**
     * See `valueKind()`, for a member of a union: a reference (bare or wrapped, annotations beside) read
     * through it, an inline schema as it is.
     */
    private function memberValueKind(mixed $member, int $hops): ?string
    {
        if (!is_array($member)) {
            return null;
        }
        $ref = $member['$ref'] ?? $this->wrappedReference($member)['$ref'] ?? null;
        if (!is_string($ref)) {
            return $this->ownValueKind($member);
        }
        $siblings = $this->without(schema: $member, keyword: array_key_exists('$ref', $member) ? '$ref' : 'allOf');

        return $this->onlyAnnotations($siblings) ? $this->valueKind(ref: $ref, hops: $hops + 1) : null;
    }

    /**
     * See `valueKind()`, for a body that names nothing.
     *
     * @param array<array-key, mixed> $body
     */
    private function ownValueKind(array $body): ?string
    {
        if (array_key_exists('$ref', $body) || (is_array($body['properties'] ?? null) && $body['properties'] !== [])) {
            return null;
        }
        foreach (self::SHAPING_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $body)) {
                return null;
            }
        }
        $types = $body['type'] ?? null;
        $types = array_values(array_filter(is_array($types) ? $types : [$types], static fn(mixed $type): bool => $type !== 'null'));
        if (count($types) > 1) {
            return array_diff($types, self::SCALAR_TYPES) === [] ? self::KIND_SCALAR : null;
        }
        $type = $types[0] ?? null;
        if (in_array($type, self::SCALAR_TYPES, true)) {
            return array_key_exists('items', $body) || array_key_exists('additionalProperties', $body) ? null : self::KIND_SCALAR;
        }
        if ($type === 'array' || ($type === null && (array_key_exists('items', $body) || array_key_exists('prefixItems', $body)))) {
            return self::KIND_LIST;
        }
        if ($type === 'object') {
            return ($body['additionalProperties'] ?? null) === false ? null : self::KIND_MAP;
        }
        if ($type === null && array_key_exists('additionalProperties', $body)) {
            return in_array($body['additionalProperties'], [false, null], true) ? null : self::KIND_MAP;
        }
        if ($type === null && (array_key_exists('enum', $body) || array_key_exists('const', $body))) {
            return self::KIND_SCALAR;
        }

        return null;
    }

    /**
     * The canonical body of the plain scalar component a local reference names — itself narrowed if it is
     * a narrowing (`valueComponentTop()`); null when it is no plain scalar or the chain cycles. With
     * `container`, the same for a plain list or map instead (a `type: array` / free-form `object` whose
     * top names, composes and requires nothing).
     *
     * @param list<string> $visited
     * @return array<array-key, mixed>|null
     */
    private function plainValueBody(string $ref, array $visited, bool $container): ?array
    {
        $name = substr($ref, strlen(self::LOCAL_PREFIX));
        $body = in_array($name, [...$visited, ...$this->narrowing], true) ? null : $this->componentBody($ref);
        if ($body === null) {
            return null;
        }
        $outer = $this->narrowing;
        $this->narrowing = [...$outer, ...$visited, $name];
        try {
            $canonical = (array)$this->walk(node: $body, namesKeys: false, position: self::POSITION_COMPONENT, path: ['components', 'schemas', $name]);
        } finally {
            $this->narrowing = $outer;
        }
        $innerRef = $canonical['$ref'] ?? null;
        if (is_string($innerRef)) {
            // Still a reference: a narrowing whose own target is no plain scalar, or a cycle.
            return null;
        }
        if ($container) {
            return $this->isPlainContainer($canonical) ? $canonical : null;
        }
        $types = $canonical['type'] ?? null;
        foreach (is_array($types) ? $types : [$types] as $type) {
            if (!in_array($type, [...self::SCALAR_TYPES, 'null'], true)) {
                return null;
            }
        }
        if (array_key_exists('properties', $canonical) || array_key_exists('items', $canonical) || array_key_exists('patternProperties', $canonical)) {
            return null;
        }
        foreach (self::SHAPING_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $canonical)) {
                return null;
            }
        }

        return $canonical;
    }

    /**
     * See `plainValueBody()`: a list or a map that names, composes and requires nothing at its top — its
     * items or values may be anything.
     *
     * @param array<array-key, mixed> $canonical
     */
    private function isPlainContainer(array $canonical): bool
    {
        if (array_key_exists('properties', $canonical) || array_key_exists('patternProperties', $canonical)) {
            return false;
        }
        foreach (self::SHAPING_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $canonical)) {
                return false;
            }
        }

        return in_array($this->ownValueKind($canonical), [self::KIND_LIST, self::KIND_MAP], true);
    }

    /**
     * The body of the component a schema reference names in the document being shaped (or the one it
     * points into), as given; null when it is not among the documents.
     *
     * @return array<array-key, mixed>|null
     */
    private function componentBody(string $ref): ?array
    {
        $root = $this->documents[''] ?? [];
        $located = $this->located(ref: $ref, file: $this->currentFile === '' ? null : $this->currentFile, root: $root, externals: $this->documents);
        $body = $located['body'] ?? null;

        return is_array($body) ? $body : null;
    }

    /**
     * The reference of a canonical reference wrapper `{allOf: [{$ref: X}], …}`; null for anything else.
     *
     * @param array<array-key, mixed> $schema
     * @return array{'$ref': string}|null
     */
    private function wrappedReference(array $schema): ?array
    {
        $members = $schema['allOf'] ?? null;
        if (!is_array($members) || count($members) !== 1 || !array_is_list($members) || !is_array($members[0])) {
            return null;
        }
        $reference = $members[0];
        if (array_keys($reference) !== ['$ref'] || !is_string($reference['$ref'])) {
            return null;
        }

        return ['$ref' => $reference['$ref']];
    }

    /**
     * A reference to a schema component — never to a parameter, a response or another OpenAPI object,
     * whose Reference Object may carry a `description` of its own.
     */
    private function isSchemaReference(mixed $ref): bool
    {
        return is_string($ref) && str_contains($ref, '#/components/schemas/');
    }

    /**
     * Where a one-member wrapper around a `$ref` is not a class of its own and not matched by its `$ref`.
     */
    private function isUseSite(string $position): bool
    {
        return in_array($position, [self::POSITION_OTHER, self::POSITION_MEMBER, self::POSITION_UNION_MEMBER], true);
    }

    /**
     * Where "X, annotated" is the bare reference `{$ref: X, A}`: below a property, item or map value, and
     * as a member of an undiscriminated union, whose member is X either way. Not an `allOf` member (an
     * `allOf` parent is found by its bare `$ref`, and the wrapper beside it is how its annotations stay
     * its own), not a component's top, not a discriminated member.
     */
    private function isBareReferenceSite(string $position): bool
    {
        return $position === self::POSITION_OTHER || $position === self::POSITION_UNION_MEMBER;
    }

    /**
     * Rules 3 and 4, the spelling of what is already one null: a `type` list puts `"null"` last; a 3.1
     * two-member union with `{type: null}` whose other member cannot be null is an `anyOf`; a 3.0 (or a
     * marked) `nullable: true` beside an `enum` lists null in the `enum`.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function withNullSpelledOnce(array $schema): array
    {
        $type = $schema['type'] ?? null;
        if (is_array($type) && array_is_list($type) && in_array('null', $type, true) && end($type) !== 'null') {
            $schema['type'] = [...array_values(array_filter($type, static fn(mixed $member): bool => $member !== 'null')), 'null'];
        }
        // The 3.0 keyword, or the one the normalizer marked honoured: a 3.1 union's null pair written so.
        $honoured = $this->openApi30 || ($schema[self::HONOURED_NULLABLE] ?? null) === true;
        if ($honoured && ($schema['nullable'] ?? null) === true && is_array($schema['enum'] ?? null) && !in_array(null, $schema['enum'], true)) {
            $schema['enum'] = [...$schema['enum'], null];
        }
        $pair = $this->openApi30 ? null : $this->nullPair($schema);
        if ($pair !== null) {
            // The null member matches null alone, so where it stands decides nothing: it stands last.
            $op = $pair['op'] === 'oneOf' && $this->cannotBeNull(schema: $pair['other'], file: $this->currentFile) ? 'anyOf' : $pair['op'];
            $renamed = [];
            foreach ($schema as $keyword => $value) {
                $renamed[$keyword === $pair['op'] ? $op : $keyword] = $keyword === $pair['op'] ? [$pair['other'], ['type' => 'null']] : $value;
            }
            $schema = $renamed;
        }

        return $schema;
    }

    /**
     * Rule 5: every schema `$ref` to an alias component names the end of its chain — a discriminated
     * member and a `mapping` value too, both the same way, so the discriminator still names the member
     * it lists. An alias that adds a `nullable` (`A: {$ref: B, nullable: true}`) carries it onto the
     * reference, which is then spelled as that reference with `nullable` beside it is at its site.
     *
     * @param array<array-key, mixed> $root
     * @param array<string, array<array-key, mixed>> $externals
     * @param list<int|string> $path
     */
    private function withAliasesFollowed(
        mixed $node,
        ?string $file,
        array $root,
        array $externals,
        bool $namesKeys = false,
        string $position = self::POSITION_OTHER,
        array $path = [],
    ): mixed {
        if (!is_array($node)) {
            return $node;
        }
        $follows = !$namesKeys && $this->applies(self::RULE_ALIAS_CHAINS);
        $discriminated = !$namesKeys && is_array($node['discriminator'] ?? null);
        $result = [];
        $nullable = false;
        $honoured = false;
        foreach ($node as $key => $value) {
            if ($follows && $key === 'discriminator' && is_array($value) && is_array($value['mapping'] ?? null)) {
                $mapping = [];
                foreach ($value['mapping'] as $tag => $target) {
                    $mapping[$tag] = is_string($target) ? $this->aliasEnd(ref: $target, file: $file, root: $root, externals: $externals)['ref'] : $target;
                }
                $value['mapping'] = $mapping;
                $result[$key] = $value;

                continue;
            }
            if (!$namesKeys && (in_array($key, self::DATA_VALUED_KEYWORDS, true) || str_starts_with((string)$key, 'x-') || $key === 'discriminator')) {
                $result[$key] = $value;

                continue;
            }
            if ($follows && $key === '$ref' && is_string($value)) {
                $end = $this->aliasEnd(ref: $value, file: $file, root: $root, externals: $externals);
                $result[$key] = $end['ref'];
                $nullable = $end['nullable'];
                $honoured = $end['honoured'];

                continue;
            }
            if (!$namesKeys && in_array($key, self::COMPOSITIONS, true) && is_array($value) && array_is_list($value)) {
                $members = [];
                foreach ($value as $index => $member) {
                    $members[$index] = $this->withAliasesFollowed(
                        node: $member,
                        file: $file,
                        root: $root,
                        externals: $externals,
                        position: match (true) {
                            $key === 'allOf' => self::POSITION_MEMBER,
                            $discriminated => self::POSITION_DISCRIMINATED_MEMBER,
                            default => self::POSITION_UNION_MEMBER,
                        },
                        path: [...$path, $key, $index],
                    );
                }
                $result[$key] = $members;

                continue;
            }
            $childPath = [...$path, $key];
            $result[$key] = $this->withAliasesFollowed(
                node: $value,
                file: $file,
                root: $root,
                externals: $externals,
                namesKeys: !$namesKeys && in_array($key, self::NAME_KEYED_KEYWORDS, true),
                position: count($childPath) === 3 && $childPath[0] === 'components' && $childPath[1] === 'schemas' ? self::POSITION_COMPONENT : self::POSITION_OTHER,
                path: $childPath,
            );
        }
        if (!$nullable || array_key_exists('nullable', $result)) {
            return $result;
        }
        $result['nullable'] = true;
        if ($honoured) {
            $result[self::HONOURED_NULLABLE] = true;
        }

        return $this->canonical(schema: $result, position: $position, path: $path);
    }

    /**
     * The reference at the end of a chain of aliases, spelled from the document `$file` (null: the
     * root), whether an alias on the way adds a `nullable`, and whether one marks it honoured (a 3.1 "X
     * or null" the normalizer wrote); the reference itself when it names no alias.
     *
     * @param array<array-key, mixed> $root
     * @param array<string, array<array-key, mixed>> $externals
     * @return array{ref: string, nullable: bool, honoured: bool}
     */
    private function aliasEnd(string $ref, ?string $file, array $root, array $externals): array
    {
        $current = $ref;
        $nullable = false;
        $honoured = false;
        $seen = [];
        for ($hop = 0; $hop < self::MAX_ALIAS_HOPS; $hop++) {
            $located = $this->located(ref: $current, file: $file, root: $root, externals: $externals);
            if ($located === null || in_array($located['key'], $seen, true)) {
                break;
            }
            $seen[] = $located['key'];
            $body = $located['body'];
            $addsNull = is_array($body) && ($body['nullable'] ?? null) === true;
            $honoured = $honoured || ($addsNull && ($body[self::HONOURED_NULLABLE] ?? null) === true);
            if (!$this->isAlias($body)) {
                break;
            }
            $next = $this->spelledFrom(ref: $body['$ref'], holder: $located['file'], reader: $file);
            if ($next === null) {
                break;
            }
            $current = $next;
            $nullable = $nullable || $addsNull;
        }

        return ['ref' => $current, 'nullable' => $nullable, 'honoured' => $honoured];
    }

    /**
     * A component body that only names another one: `{$ref: B}` with annotations, resource keywords or a
     * `nullable: true` beside it at most — what names no class of its own. The `nullable` is read in
     * either version, as the generator has always read it beside an alias's `$ref`.
     *
     * @phpstan-assert-if-true array{'$ref': string} $body
     */
    private function isAlias(mixed $body): bool
    {
        if (!is_array($body) || !is_string($body['$ref'] ?? null)) {
            return false;
        }
        foreach ($body as $keyword => $value) {
            if (
                $keyword !== '$ref'
                && !$this->annotates($keyword)
                && !in_array($keyword, self::ALIAS_RESOURCE_KEYWORDS, true)
                && !($keyword === 'nullable' && $value === true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The component a schema reference names, read from `$file`.
     *
     * @param array<array-key, mixed> $root
     * @param array<string, array<array-key, mixed>> $externals
     * @return array{key: string, file: string|null, body: mixed}|null
     */
    private function located(string $ref, ?string $file, array $root, array $externals): ?array
    {
        $hash = strpos($ref, '#');
        if ($hash === false) {
            return null;
        }
        $spelled = $hash === 0 ? null : substr($ref, 0, $hash);
        $target = $spelled === null ? $file : $this->filePath(spelled: $spelled, reader: $file);
        $pointer = substr($ref, $hash);
        if (!str_starts_with($pointer, self::LOCAL_PREFIX)) {
            return null;
        }
        $name = substr($pointer, strlen(self::LOCAL_PREFIX));
        if ($name === '' || str_contains($name, '/')) {
            return null;
        }
        $document = $target === null ? $root : ($externals[$target] ?? $externals[(string)$spelled] ?? $this->loaded($target));
        if (!is_array($document)) {
            return null;
        }
        $schemas = $document['components']['schemas'] ?? null;
        if (!is_array($schemas) || !array_key_exists($name, $schemas)) {
            return null;
        }

        return ['key' => ($target ?? '') . '#' . $name, 'file' => $target, 'body' => $schemas[$name]];
    }

    /**
     * A document no `$externals` gave, from the loader — once per file, named by its path from the root
     * document's directory (`filePath()`); null without a loader or for a file it cannot read.
     *
     * @return array<array-key, mixed>|null
     */
    private function loaded(string $target): ?array
    {
        if ($this->documentLoader === null) {
            return null;
        }
        if (!array_key_exists($target, $this->loadedDocuments)) {
            $this->loadedDocuments[$target] = ($this->documentLoader)($target, null);
        }

        return $this->loadedDocuments[$target];
    }

    /**
     * A reference written in document `$holder`, spelled as document `$reader` would write it; null
     * when the reader cannot name it (a reference back into the root from another file).
     */
    private function spelledFrom(string $ref, ?string $holder, ?string $reader): ?string
    {
        $hash = strpos($ref, '#');
        if ($hash === false) {
            return null;
        }
        $target = $hash === 0 ? $holder : $this->filePath(spelled: substr($ref, 0, $hash), reader: $holder);
        $pointer = substr($ref, $hash);
        if ($target === $reader) {
            return $pointer;
        }

        return $target === null ? null : $this->spelledRelativeTo(file: $target, reader: $reader) . $pointer;
    }

    /**
     * A file a document `$reader` (null: the root) spells, as its path from the root document's directory:
     * `../widgets.yaml` read in `shared/colours.yaml` is `widgets.yaml`, `./shared/colours.yaml` read in
     * the root is `shared/colours.yaml`. Two documents in different directories spell one file apart, and
     * a chain of aliases through them is followed by that one path. A spelling without a directory, read
     * in a document without one, is its own path.
     */
    private function filePath(string $spelled, ?string $reader): string
    {
        if (!str_contains($spelled, '/') && !str_contains((string)$reader, '/')) {
            return $spelled;
        }
        $directory = str_contains((string)$reader, '/') ? dirname((string)$reader) : '';
        $segments = [];
        foreach (explode('/', $directory === '' ? $spelled : $directory . '/' . $spelled) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..' && $segments !== [] && end($segments) !== '..') {
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * See `filePath()`, the other way: a file named by its path from the root document's directory, as a
     * document `$reader` spells it — `./` before a path that goes down, `../` for each directory up.
     */
    private function spelledRelativeTo(string $file, ?string $reader): string
    {
        if (!str_contains($file, '/') && !str_contains((string)$reader, '/')) {
            return $file;
        }
        $from = str_contains((string)$reader, '/') ? explode('/', dirname((string)$reader)) : [];
        $to = explode('/', $file);
        while ($from !== [] && count($to) > 1 && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }
        $spelled = str_repeat('../', count($from)) . implode('/', $to);

        return str_starts_with($spelled, '../') ? $spelled : './' . $spelled;
    }

    /**
     * M merged with S — null when a keyword on both sides disagrees, a keyword would land beside a
     * neighbour that reads it, or the merge would move what must stay put.
     *
     * @param array<array-key, mixed> $first
     * @param array<array-key, mixed> $second
     * @return array<array-key, mixed>|null
     */
    private function merged(array $first, array $second, bool $nullableChecked = true): ?array
    {
        if ($second === []) {
            return $first;
        }
        if ($first === []) {
            return array_intersect(array_keys($second), self::UNMERGEABLE_KEYWORDS) === [] ? $second : null;
        }
        $firstKeys = array_keys($first);
        $secondKeys = array_keys($second);
        if (array_intersect([...$firstKeys, ...$secondKeys], self::UNMERGEABLE_KEYWORDS) !== []) {
            return null;
        }
        foreach (self::INTERACTING_GROUPS as $group) {
            if (array_intersect($firstKeys, $group) !== [] && array_intersect($secondKeys, $group) !== []) {
                if (array_intersect($firstKeys, $group) !== array_intersect($secondKeys, $group)) {
                    return null;
                }
            }
        }
        if ($this->splitsABooleanBound(first: $first, second: $second)) {
            return null;
        }
        // A 3.0 `nullable` on the inner side widens only what it stands beside: next to an outer
        // assertion it would widen that one too.
        if ($nullableChecked && ($first['nullable'] ?? null) === true && !$this->onlyAnnotations($second)) {
            return null;
        }
        if ($nullableChecked && ($second['nullable'] ?? null) === true && $this->openApi30 && $this->composesOrRefers($first)) {
            return null;
        }
        $merged = $first;
        foreach ($second as $keyword => $value) {
            // Prose disagreeing says nothing about a value: the outer side's — the use site's — is kept.
            // Left unmerged, `{allOf: [{$ref: X, description: a}], description: b}` as a union member
            // was no longer the reference its branch is matched by, and runtime and both Laravel modes
            // refused every payload ("Unsupported type").
            if (array_key_exists($keyword, $merged) && $merged[$keyword] !== $value && !in_array($keyword, self::PROSE_KEYWORDS, true)) {
                return null;
            }
            $merged[$keyword] = $value;
        }

        return $merged;
    }

    /**
     * Whether a 3.0 boolean `exclusiveMinimum` / `exclusiveMaximum` and the bound it modifies would
     * come from different sides.
     *
     * @param array<array-key, mixed> $first
     * @param array<array-key, mixed> $second
     */
    private function splitsABooleanBound(array $first, array $second): bool
    {
        foreach (['minimum' => 'exclusiveMinimum', 'maximum' => 'exclusiveMaximum'] as $bound => $exclusive) {
            foreach ([[$first, $second], [$second, $first]] as [$one, $other]) {
                if (is_bool($one[$exclusive] ?? null) && !array_key_exists($bound, $one) && array_key_exists($bound, $other)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Rule 3's shape: a two-member union, one member `{type: null}`, nothing but annotations beside it.
     *
     * @param array<array-key, mixed> $schema
     * @return array{op: string, other: array<array-key, mixed>}|null
     */
    private function nullPair(array $schema): ?array
    {
        foreach (self::UNIONS as $op) {
            $members = $schema[$op] ?? null;
            if (!is_array($members) || count($members) !== 2 || !array_is_list($members)) {
                continue;
            }
            foreach (array_keys($schema) as $keyword) {
                if ($keyword !== $op && !$this->annotates($keyword)) {
                    return null;
                }
            }
            foreach ([0, 1] as $index) {
                if ($members[$index] === ['type' => 'null'] && is_array($members[1 - $index])) {
                    return ['op' => $op, 'other' => $members[1 - $index]];
                }
            }
        }

        return null;
    }

    /**
     * Whether no value of the schema is null: a non-null `type` (and no 3.0 `nullable`), an `enum` or
     * `const` without null, an `allOf` member that cannot be null, or a `$ref` to such a schema — with
     * `$unions`, also a union no member of which can be null.
     *
     * @param array<array-key, mixed> $schema
     */
    private function cannotBeNull(array $schema, string $file = '', int $hops = 0, bool $unions = false): bool
    {
        if ($hops > self::MAX_ALIAS_HOPS || ($schema['nullable'] ?? null) === true) {
            return false;
        }
        $type = $schema['type'] ?? null;
        if ((is_string($type) && $type !== 'null') || (is_array($type) && $type !== [] && !in_array('null', $type, true))) {
            return true;
        }
        if ($this->refusesNull($schema)) {
            return true;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            if (is_array($member) && $this->cannotBeNull(schema: $member, file: $file, hops: $hops + 1, unions: $unions)) {
                return true;
            }
        }
        if ($unions) {
            foreach (self::UNIONS as $keyword) {
                $members = $schema[$keyword] ?? null;
                if (!is_array($members) || $members === []) {
                    continue;
                }
                // A union no member of which can be null cannot be null either.
                $nullFree = true;
                foreach ($members as $member) {
                    $nullFree = $nullFree && is_array($member) && $this->cannotBeNull(schema: $member, file: $file, hops: $hops + 1, unions: true);
                }
                if ($nullFree) {
                    return true;
                }
            }
        }
        $ref = $schema['$ref'] ?? null;
        if (!is_string($ref)) {
            return false;
        }
        $hash = strpos($ref, '#');
        if ($hash === false || !str_starts_with(substr($ref, $hash), self::LOCAL_PREFIX)) {
            return false;
        }
        $target = $hash === 0 ? $file : substr($ref, 0, $hash);
        $name = substr($ref, $hash + strlen(self::LOCAL_PREFIX));
        $body = $this->documents[$target]['components']['schemas'][$name] ?? null;

        return is_array($body) && $this->cannotBeNull(schema: $body, file: $target, hops: $hops + 1, unions: $unions);
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private function refusesNull(array $schema): bool
    {
        foreach (['enum', 'const'] as $keyword) {
            if (!array_key_exists($keyword, $schema)) {
                continue;
            }
            $value = $schema[$keyword];
            if ($keyword === 'const' ? $value !== null : (!is_array($value) || !in_array(null, $value, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the schema composes, refers or negates — a 3.0 `nullable` moved beside it would have
     * to reach into what it holds.
     *
     * @param array<array-key, mixed> $schema
     */
    private function composesOrRefers(array $schema): bool
    {
        return array_intersect(array_keys($schema), [...self::COMPOSITIONS, 'not', '$ref', 'if']) !== [];
    }

    private function isScalarType(mixed $type): bool
    {
        if (is_string($type)) {
            return in_array($type, self::SCALAR_TYPES, true);
        }
        if (!is_array($type) || !array_is_list($type) || $type === []) {
            return false;
        }
        $scalars = 0;
        foreach ($type as $member) {
            if ($member === 'null') {
                continue;
            }
            if (!is_string($member) || !in_array($member, self::SCALAR_TYPES, true)) {
                return false;
            }
            $scalars++;
        }

        return $scalars === 1;
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private function onlyAnnotations(array $schema): bool
    {
        foreach (array_keys($schema) as $keyword) {
            if (!$this->annotates($keyword) && $keyword !== 'nullable') {
                return false;
            }
        }

        return true;
    }

    /**
     * What a reference wrapper carries beside its `$ref`: annotations, and in 3.0 a `nullable`. Beside an
     * asserting keyword (`{$ref: X, minProperties: 1}`) the reference stays as written: the generator
     * checks such a keyword on the bare spelling and loses it on the wrapped one in several positions.
     * In 3.1 `nullable` is no keyword: the generator would read the wrapper as nullable, the bare
     * reference it does not.
     *
     * @param array<array-key, mixed> $schema
     */
    private function onlyReferenceAnnotations(array $schema): bool
    {
        return $this->onlyAnnotations($schema) && ($this->openApi30 || !array_key_exists('nullable', $schema));
    }

    private function annotates(int|string $keyword): bool
    {
        return in_array($keyword, self::ANNOTATION_KEYWORDS, true) || str_starts_with((string)$keyword, 'x-');
    }

    /**
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private function without(array $schema, string $keyword): array
    {
        $rest = [];
        foreach ($schema as $key => $value) {
            if ($key !== $keyword) {
                $rest[$key] = $value;
            }
        }

        return $rest;
    }
}
