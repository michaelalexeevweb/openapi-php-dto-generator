<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use Closure;
use JsonException;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

use function array_diff_key;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_key_last;
use function array_map;
use function array_values;
use function count;
use function explode;
use function gettype;
use function implode;
use function in_array;
use function ini_get;
use function is_array;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function json_last_error_msg;
use function method_exists;
use function parse_str;
use function preg_match;
use function preg_match_all;
use function rawurldecode;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use function urldecode;

/**
 * Where a parameter's value comes from in a request and what it spells: the decoded body, the query string
 * and form fields re-read raw where PHP's parser loses something (repeated keys, `allowReserved`, renamed
 * names), cookies and headers as sent, request attributes; and the OpenAPI serialization styles undone —
 * `form`, `simple`, `label`, `matrix`, `spaceDelimited`, `pipeDelimited`, `deepObject`, `content`.
 * Reads; casts nothing.
 *
 * @phpstan-import-type ParamMeta from DtoClassMetadata
 *
 * @internal
 */
final class DtoRequestReader
{
    /** A request attribute a caller puts an already decoded body under: taken as the body, as given. */
    public const string PREDECODED_BODY_ATTRIBUTE = '__opg_predecoded_body_data';

    /** The sources that carry a value as text: what a number put there by PHP is read as. */
    private const array TEXT_SOURCES = ['path', 'query', 'querystring', 'header', 'cookie', 'form'];

    /**
     * The characters PHP's request parser turns into `_` in a top-level name, for `$_GET`, `$_POST`
     * and `$_COOKIE` alike: `page.size` arrives as `page_size`.
     */
    private const string PHP_RENAMED_NAME_CHARACTERS = '. ';

    /**
     * PHP's own defaults for the two input limits the raw re-reads honour, for an ini that reports
     * none — see `inputPairs()` and `assignRawQueryValue()`.
     */
    private const int DEFAULT_MAX_INPUT_VARS = 1000;

    private const int DEFAULT_MAX_INPUT_NESTING_LEVEL = 64;

    public function __construct(
        private readonly DtoValidatorInterface $constraintValidator,
        private readonly DtoClassMetadata $metadata,
        private readonly DtoScalarCasting $scalars,
    ) {
    }

    /**
     * The deserializer reads path parameters from the request attribute bag. Some Request
     * implementations instead expose them on a route object via a `route()->parameters()` API
     * (e.g. frameworks built on top of the Symfony Request) and leave the attribute bag untouched.
     * Mirror those into the attribute bag so path params resolve the same way everywhere.
     *
     * Detected purely by duck-typing (`method_exists`) so no extra package is required: a plain
     * Symfony Request has no `route()` method and this is a single no-op check. Existing attributes
     * are never overwritten — a value already in the bag keeps precedence.
     */
    public function convertParametersToAttributes(Request $request): void
    {
        if (!method_exists($request, 'route')) {
            return;
        }

        $route = $request->route();
        if (!is_object($route) || !method_exists($route, 'parameters')) {
            return;
        }

        $parameters = $route->parameters();
        if (!is_array($parameters)) {
            return;
        }

        foreach ($parameters as $name => $value) {
            if (is_string($name) && !$request->attributes->has($name)) {
                $request->attributes->set($name, $value);
            }
        }
    }

    /**
     * One constructor parameter's raw value, read from where the request carries it and decoded from the
     * way it was serialized — or the error that stops it, as the message to report.
     *
     * @param ParamMeta $paramMeta
     * @param array<string, mixed> $bodyData
     * @param array<string, mixed> $queryData
     * @param Closure(): array<string, mixed> $rawQueryProvider
     * @param array<string, mixed> $formData
     * @param array<string, list<string>>|null $queryValueLists parsed on first use, kept for the next parameter
     * @param array<string, list<string>>|null $reservedQueryValueLists parsed on first use, kept for the next parameter
     * @param array<string, list<string>>|false|null $formValueLists parsed on first use; `false` when the body cannot be recovered from
     * @return array{rawValue: mixed, rawWasProvided: bool, rawSource: string, castSource: string}|string
     */
    public function decodedParam(
        array $paramMeta,
        bool $plainBodyOnly,
        array $bodyData,
        array $queryData,
        Closure $rawQueryProvider,
        array $formData,
        ?Request $request,
        string $bodySource,
        bool $readsUploadedFiles,
        ?array &$queryValueLists,
        ?array &$reservedQueryValueLists,
        array|false|null &$formValueLists,
    ): array|string {
        $requestFieldName = $paramMeta['requestFieldName'];

        $rawSource = '';
        $rawWasProvided = false;
        if ($plainBodyOnly) {
            $rawValue = $this->plainBodyRawValue(
                request: $request,
                requestFieldName: $requestFieldName,
                bodyData: $bodyData,
                queryData: $queryData,
                formData: $formData,
                wasProvided: $rawWasProvided,
                source: $rawSource,
                bodySource: $bodySource,
                readsUploadedFiles: $readsUploadedFiles,
            );
        } else {
            $rawValue = $this->resolveRawRequestValue(
                request: $request,
                paramName: $requestFieldName,
                bodyData: $bodyData,
                queryData: $queryData,
                rawQueryProvider: $rawQueryProvider,
                formData: $formData,
                sourceConstraint: $paramMeta['sourceConstraint'],
                allowReserved: $paramMeta['allowReserved'],
                wasProvided: $rawWasProvided,
                source: $rawSource,
                bodySource: $bodySource,
                readsUploadedFiles: $readsUploadedFiles,
            );
        }

        if ($rawWasProvided && $rawSource === 'cookie') {
            $rawValue = $this->cookieValueAsSent(
                request: $request,
                paramMeta: $paramMeta,
                requestFieldName: $requestFieldName,
                rawValue: $rawValue,
            );
        }

        // The value as sent, before a list reads `?ids=` as `[]`: `allowEmptyValue: false` judges that one.
        $sentEmpty = $rawWasProvided && $rawValue === '';
        if ($request !== null && $rawWasProvided && ($rawSource === 'query' || $rawSource === 'form') && is_string($rawValue)) {
            $rawValue = $this->repeatedKeyValues(
                request: $request,
                paramMeta: $paramMeta,
                requestFieldName: $requestFieldName,
                rawValue: $rawValue,
                rawSource: $rawSource,
                queryValueLists: $queryValueLists,
                reservedQueryValueLists: $reservedQueryValueLists,
                formValueLists: $formValueLists,
            );
        }

        // What the CAST treats the value as. It is the source, except for a JSON-content parameter:
        // once decoded that value is JSON and must be cast as strictly as the body — a query
        // source would accept `"42"` for an integer. `$rawSource` keeps the provenance flags.
        $castSource = $rawSource;

        // A number put into the request by PHP — `Request::create(parameters: ['flag' => 0])`, a sub-request —
        // is read as the text HTTP would have carried: `0` is `"0"`, so it is `false` to a boolean and
        // `"7"` to a string, as on the wire. Only JSON keeps its numbers.
        if ($rawWasProvided && in_array($castSource, self::TEXT_SOURCES, true)) {
            $rawValue = self::spelledAsText($rawValue);
        }

        // Every branch in there is gated on a parameter source, a serialization style or a
        // delimiter. `plainBodyOnly` means the class declares none of those, so not one of
        // them can fire — skipping the group is a tautology, not an assumption.
        if (!$plainBodyOnly) {
            $error = $this->decodeSerializedParam(
                paramMeta: $paramMeta,
                rawValue: $rawValue,
                castSource: $castSource,
                rawWasProvided: $rawWasProvided,
                rawSource: $rawSource,
                sentEmpty: $sentEmpty,
            );
            if ($error !== null) {
                return $error;
            }
        }

        if ($paramMeta['untypedListItems'] !== null && $castSource !== 'json' && is_array($rawValue) && array_is_list($rawValue)) {
            $rawValue = $this->textListItems(items: $rawValue, itemSchema: $paramMeta['untypedListItems']);
        }

        return ['rawValue' => $rawValue, 'rawWasProvided' => $rawWasProvided, 'rawSource' => $rawSource, 'castSource' => $castSource];
    }

    /**
     * The raw value of a property of a class that binds no parameter source.
     *
     * The SAME five checks `resolveRawRequestValue()` makes, in the same order, minus its
     * source-bound branch. Kept as its own list rather than guarded by preconditions on purpose: an
     * earlier attempt enumerated "when is the body the only source" and missed `$request->files`,
     * which is exactly the kind of silent behaviour change this shape cannot produce.
     * `plainBodyOnly` guarantees `sourceConstraint === null` for every property, so the resolver's
     * first branch — the only one omitted here — is unreachable.
     *
     * @param array<string, mixed> $bodyData
     * @param array<string, mixed> $queryData
     * @param array<string, mixed> $formData
     */
    private function plainBodyRawValue(
        ?Request $request,
        string $requestFieldName,
        array $bodyData,
        array $queryData,
        array $formData,
        bool &$wasProvided,
        string &$source,
        string $bodySource,
        bool $readsUploadedFiles,
    ): mixed {
        if ($request !== null && $request->attributes->has($requestFieldName)) {
            $wasProvided = true;
            $source = 'path';

            return $request->attributes->get($requestFieldName);
        }
        if (array_key_exists($requestFieldName, $bodyData)) {
            $wasProvided = true;
            $source = $bodySource;

            return $bodyData[$requestFieldName];
        }
        if ($readsUploadedFiles && $request !== null && $request->files->has($requestFieldName)) {
            // Files before query, for the reason spelled out in `resolveRawRequestValue()`:
            // a query string is never an upload, so `?avatar=x` must not stand in for the
            // multipart `avatar`. The two routes MUST agree, which is why the same swap is made
            // in both — an earlier fix that touched only the resolver left this branch taking
            // the query string, and the measurement did not budge.
            $wasProvided = true;
            $source = 'files';

            return $request->files->get($requestFieldName);
        }
        if (array_key_exists($requestFieldName, $queryData)) {
            $wasProvided = true;
            $source = 'query';

            return $queryData[$requestFieldName];
        }
        if (array_key_exists($requestFieldName, $formData)) {
            $wasProvided = true;
            $source = 'form';

            return $formData[$requestFieldName];
        }

        return null;
    }

    /**
     * A cookie's value as the `Cookie` header spells it, and an empty list for a list cookie sent
     * with no value.
     *
     * @param ParamMeta $paramMeta
     */
    private function cookieValueAsSent(?Request $request, array $paramMeta, string $requestFieldName, mixed $rawValue): mixed
    {
        // OAS 3.2 `style: cookie` sends a value as RFC 6265 spells it — never percent-encoded — and
        // an exploded list by repeating the name: `ids=1; ids=2`. `$_COOKIE`, and Symfony's cookie
        // bag with it, decodes every value and keeps only the first repeat, so both are read back
        // from the `Cookie` header itself. A request without the header — one built from a cookie
        // bag — has only the bag's value to offer.
        if ($request !== null && $paramMeta['parameterStyle'] === 'cookie') {
            $headerValues = $this->findRawCookieValues(request: $request, name: $requestFieldName);
            if ($paramMeta['arrayItemType'] !== null && !$paramMeta['allowsAssociativeArray'] && $paramMeta['parameterExplode'] === true) {
                $rawValue = $headerValues !== [] ? $headerValues : (is_string($rawValue) ? [$rawValue] : $rawValue);
                if ($rawValue === ['']) {
                    $rawValue = [];
                }
            } elseif ($headerValues !== []) {
                $rawValue = $headerValues[0];
            }
        }

        // A cookie list in the default `form` style sent with no value is the empty list, as `?ids=` is
        // in a query (RFC 6570): it was refused as no list at all, where laravel read it as `[]` (5.3.3).
        if (
            $rawValue === ''
            && ($paramMeta['parameterStyle'] === null || $paramMeta['parameterStyle'] === 'form')
            && ($paramMeta['arrayItemType'] !== null || $paramMeta['untypedListItems'] !== null)
            && !$paramMeta['allowsAssociativeArray']
        ) {
            $rawValue = [];
        }

        return $rawValue;
    }

    /**
     * Every value a repeated key carried, for a list parameter in the default serialization; the
     * value itself for any other.
     *
     * OpenAPI's DEFAULT array serialization is `style: form, explode: true` — the key
     * REPEATED: `?ids=1&ids=2` in a query string, `tags=a&tags=b` in a form body. PHP does
     * not keep the repeats. `$_GET` and `$_POST` — and Symfony's `$request->query` and
     * `$request->request`, which read them — are built the way `parse_str()` builds them,
     * where the LAST occurrence wins, so the value arrives as the string `"2"`. Only PHP's
     * own `ids[]=1&ids[]=2` spelling arrayifies, and that spelling is a PHP convention no
     * OpenAPI document can state. So a conformant client — anything generated from the
     * spec — sent the documented form and got back `expects array, got string`.
     *
     * The repeats are still in the raw text (the QUERY_STRING, or the body for a urlencoded
     * form), so they are read back from there for exactly this shape: an array-typed
     * parameter with no delimiter to split on (`form`+`explode: true`, or a class that
     * declares no styles at all). Excluded on purpose:
     *   - a SCALAR parameter keeps `parse_str()` semantics (`?page=1&page=2` is 2). The
     *     document cannot say which repeat was meant, and a list would break its cast;
     *   - a MAP (`allowsAssociativeArray`) and `deepObject` arrive through the bracket
     *     spelling, already arrayified — re-reading would double them;
     *   - a delimited style (`form`+`explode: false`, `spaceDelimited`, `pipeDelimited`,
     *     `simple`) carries its elements in ONE value and is split by its delimiter instead;
     *   - a MULTIPART body, whose parts Symfony has already separated — see
     *     {@see getFormValueLists()}.
     * A single occurrence still yields a one-element list, which is what the style means;
     * a valueless `?ids=` yields the empty array, matching what the delimiter branch does
     * with `''`.
     *
     * @param ParamMeta $paramMeta
     * @param string $rawSource `query` or `form`
     * @param array<string, list<string>>|null $queryValueLists parsed on first use, kept for the next parameter
     * @param array<string, list<string>>|null $reservedQueryValueLists parsed on first use, kept for the next parameter
     * @param array<string, list<string>>|false|null $formValueLists parsed on first use; `false` when the body cannot be recovered from
     * @return string|list<string>
     */
    private function repeatedKeyValues(
        Request $request,
        array $paramMeta,
        string $requestFieldName,
        string $rawValue,
        string $rawSource,
        ?array &$queryValueLists,
        ?array &$reservedQueryValueLists,
        array|false|null &$formValueLists,
    ): string|array {
        if (
            ($paramMeta['arrayItemType'] === null && $paramMeta['untypedListItems'] === null)
            || $paramMeta['allowsAssociativeArray']
            || $paramMeta['arrayDelimiter'] !== null
            || ($paramMeta['parameterStyle'] !== null && $paramMeta['parameterStyle'] !== 'form')
        ) {
            return $rawValue;
        }

        if ($rawSource === 'query') {
            if ($paramMeta['allowReserved']) {
                $reservedQueryValueLists ??= $this->getQueryValueLists($request, allowReserved: true);
                $lists = $reservedQueryValueLists;
            } else {
                $queryValueLists ??= $this->getQueryValueLists($request);
                $lists = $queryValueLists;
            }
        } else {
            $formValueLists ??= $this->getFormValueLists($request) ?? false;
            $lists = $formValueLists === false ? null : $formValueLists;
        }

        if ($lists === null) {
            return $rawValue;
        }

        $values = $lists[$requestFieldName] ?? [$rawValue];

        return $values === [''] ? [] : $values;
    }

    /**
     * Decodes a provided value from the way its parameter serialized it — form string, JSON content,
     * path style, delimited list — and returns the message of the error that stops it, if one does.
     *
     * @param ParamMeta $paramMeta
     */
    private function decodeSerializedParam(
        array $paramMeta,
        mixed &$rawValue,
        string &$castSource,
        bool $rawWasProvided,
        string $rawSource,
        bool $sentEmpty,
    ): ?string {
        $requestFieldName = $paramMeta['requestFieldName'];

        // OpenAPI allowEmptyValue (query parameters only). The metadata is tri-state: `false`
        // means the spec explicitly forbids `?flag=`, `true` explicitly permits it, and a
        // missing entry means the spec is silent — those keep the historical behaviour of
        // casting the empty string (e.g. `?verified=` -> false for a bool).
        if (
            $sentEmpty
            && $rawSource === 'query'
            && $paramMeta['allowEmptyValue'] === false
        ) {
            return sprintf('Parameter "%s" does not allow an empty value.', $requestFieldName);
        }

        // OAS 3.2 `in: querystring` described with a form media type: the raw query string is
        // parsed into the array the schema expects.
        if ($rawWasProvided && $paramMeta['formEncodedString'] && is_string($rawValue)) {
            parse_str($rawValue, $parsedQueryString);
            $rawValue = $parsedQueryString;
        }

        // content: application/json parameter: the raw value is a JSON document encoded as
        // a string. Decode it before casting so an object/array schema validates against the
        // parsed structure rather than the literal string.
        if ($rawWasProvided && $paramMeta['contentJson'] && is_string($rawValue)) {
            // A JSON `in: querystring` value arrives percent-encoded inside the URL.
            if ($rawSource === 'querystring') {
                $rawValue = rawurldecode($rawValue);
            }

            try {
                // Objects stay stdClass, so `{"0":1}` is still an object and `[1]` a list.
                $rawValue = json_decode($rawValue, flags: JSON_THROW_ON_ERROR);
                $castSource = 'json';
            } catch (JsonException) {
                return sprintf('Parameter "%s" must be valid JSON.', $requestFieldName);
            }
        }

        // OpenAPI path serialization styles (matrix/label) embed the value in the path
        // segment itself. Decode those raw strings before normal type casting.
        if ($rawWasProvided && $castSource !== 'json' && is_string($rawValue)) {
            try {
                $rawValue = $this->normalizeSerializedParameterValue(
                    rawValue: $rawValue,
                    paramName: $requestFieldName,
                    source: $rawSource,
                    paramMeta: $paramMeta,
                    parameterStyle: $paramMeta['parameterStyle'],
                    parameterExplode: $paramMeta['parameterExplode'],
                );
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }
        }

        // OpenAPI delimited-array serialization: a single query/header/cookie string
        // (e.g. "1,2,3" or "1 2 3") is split into elements per the parameter's style.
        // Already-arrayified values (form+explode repeated keys, deepObject brackets)
        // skip this and are cast as-is.
        if (
            $rawWasProvided
            && $castSource !== 'json'
            && $paramMeta['arrayDelimiter'] !== null
            && is_string($rawValue)
        ) {
            $rawValue = $rawValue === ''
                ? []
                : explode($paramMeta['arrayDelimiter'], $rawValue);

            // For non-string scalar item types, whitespace around delimiters (e.g.
            // "1, 2, 3") is insignificant — trim so strict int/float/bool/enum casts
            // accept it. String items are left untouched (their whitespace is data).
            $itemType = $paramMeta['arrayItemType'];
            if (
                $itemType !== null
                && in_array($this->metadata->resolveTypeKind($itemType), ['int', 'float', 'bool', 'enum'], true)
            ) {
                $rawValue = array_map(trim(...), $rawValue);
            }
        }

        return null;
    }

    /**
     * The query without the empty values (`?tint=`) of the optional parameters the empty text is no value of —
     * an enum, a number, a boolean, a date, a string whose schema refuses `""`: such a parameter is not sent,
     * as a form's empty filter means (`DtoParts::emptyQueryValueIsNotSent()` for the framework modes). 5.3.1
     * and before refused `?tint=` for an enum. A string `""` is valid for keeps it, a list reads `?ids=` as `[]`, and
     * `allowEmptyValue`, where stated, decides instead: `false` refuses the empty value, `true` keeps it as a value.
     *
     * @param array<array-key, mixed> $queryData
     * @param list<array<string, mixed>> $params
     * @return array<array-key, mixed>
     */
    public function withoutEmptyOptionalQueryValues(array $queryData, array $params): array
    {
        if (!in_array('', $queryData, true)) {
            return $queryData;
        }
        $notSent = [];
        foreach ($params as $param) {
            $name = $param['requestFieldName'] ?? null;
            $typeNames = is_array($param['typeNames'] ?? null) ? $param['typeNames'] : [];
            if (
                !(is_string($name) || is_int($name))
                || ($queryData[$name] ?? null) !== ''
                || !in_array($param['sourceConstraint'] ?? null, [null, 'query'], true)
                || ($param['isRequired'] ?? true) !== false
                || ($param['allowEmptyValue'] ?? null) !== null
                || $typeNames === []
                || array_intersect($typeNames, ['mixed', 'array', 'iterable']) !== []
            ) {
                continue;
            }
            // A string the empty text is a value of keeps it; one its `format`, `pattern` or `minLength`
            // refuses `""` by — a uuid filter — is not sent (5.3.3).
            $constraints = is_array($param['fieldConstraints'] ?? null) ? $param['fieldConstraints'] : [];
            if (in_array('string', $typeNames, true) && $this->constraintValidator->readingScalarsFromStrings()->validate('value', '', $constraints) === []) {
                continue;
            }
            $notSent[$name] = true;
        }
        if ($notSent === []) {
            return $queryData;
        }
        $kept = [];
        foreach ($queryData as $key => $value) {
            if (!array_key_exists($key, $notSent)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    /**
     * Decodes matrix/label path serialization into native PHP values before type casting.
     *
     * Matrix and label styles are the only OpenAPI styles that need manual path-segment
     * parsing here; query deepObject already arrives from Symfony as a nested array.
     *
     * @param array{typeNames: list<string>, allowsAssociativeArray: bool, arrayItemType: string|null} $paramMeta
     */
    private function normalizeSerializedParameterValue(
        string $rawValue,
        string $paramName,
        string $source,
        array $paramMeta,
        ?string $parameterStyle,
        ?bool $parameterExplode,
    ): mixed {
        // An OBJECT in `simple` or non-exploded `form` style is one comma list: `role,admin,name,Rex`
        // alternates key and value, exploded `simple` spells pairs `role=admin,name=Rex`. Left to the
        // array delimiter below, a map became the list of its tokens and a DTO did not hydrate.
        // Exploded `form` spreads the keys over the query itself, so there is no value to parse here.
        // OAS 3.2 `cookie` is `form` spelled as a `Cookie` header, and its object reads the same way.
        if (
            ($parameterStyle === 'simple' || (in_array($parameterStyle, ['form', 'cookie'], true) && $parameterExplode !== true))
            && $this->parameterExpectsAssociativeValue($paramMeta)
        ) {
            return $this->parseDelimitedObjectValue(rawValue: $rawValue, keyValuePairs: $parameterStyle === 'simple' && $parameterExplode === true)
                ?? throw new RuntimeException($this->scalars->finalizeParamMessage(
                    message: "param \"{$paramName}\" expects an object serialized as comma-separated key/value pairs",
                ));
        }

        if ($source !== 'path' || !is_string($parameterStyle)) {
            return $rawValue;
        }

        if (!in_array($parameterStyle, ['matrix', 'label'], true)) {
            return $rawValue;
        }

        $expectsAssociative = $this->parameterExpectsAssociativeValue($paramMeta);
        $expectsArray = !$expectsAssociative && ($paramMeta['arrayItemType'] ?? null) !== null;

        if (!$expectsArray && !$expectsAssociative) {
            return $this->stripSerializedScalarPrefix($rawValue, $paramName, $parameterStyle);
        }

        $tokens = $this->splitSerializedPathTokens($rawValue, $parameterStyle, $parameterExplode === true);
        if ($tokens === []) {
            return [];
        }

        if ($expectsAssociative) {
            return $this->parseSerializedPathAssociativeValue(
                tokens: $this->stripParameterNameFromFirstToken($tokens, $paramName, $parameterExplode === true),
                paramName: $paramName,
            );
        }

        return $this->parseSerializedPathListValue($tokens, $paramName);
    }

    /**
     * The comma spelling of an object; null when the string cannot be one — an odd token count, a
     * pair without `=`, an empty key.
     *
     * @return array<string, string>|null
     */
    private function parseDelimitedObjectValue(string $rawValue, bool $keyValuePairs): ?array
    {
        if ($rawValue === '') {
            return [];
        }

        $tokens = explode(',', $rawValue);
        $object = [];
        if ($keyValuePairs) {
            foreach ($tokens as $token) {
                $pair = explode('=', $token, 2);
                if (count($pair) !== 2 || $pair[0] === '') {
                    return null;
                }
                $object[$pair[0]] = $pair[1];
            }

            return $object;
        }

        if (count($tokens) % 2 !== 0) {
            return null;
        }
        for ($i = 0, $count = count($tokens); $i < $count; $i += 2) {
            if ($tokens[$i] === '') {
                return null;
            }
            $object[$tokens[$i]] = $tokens[$i + 1];
        }

        return $object;
    }

    /**
     * @param array{typeNames: list<string>, allowsAssociativeArray: bool} $paramMeta
     */
    private function parameterExpectsAssociativeValue(array $paramMeta): bool
    {
        if ($paramMeta['allowsAssociativeArray'] === true) {
            return true;
        }

        foreach ($paramMeta['typeNames'] as $typeName) {
            if ($this->metadata->resolveTypeKind($typeName) === 'dto') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function splitSerializedPathTokens(
        string $rawValue,
        string $parameterStyle,
        bool $explode,
    ): array {
        // Strip style prefix: matrix (;), label (.)
        // Do NOT strip a `<paramName>.=` / `<paramName>.,` prefix — those are not array/object
        // prefixes, which is why the parameter name is not needed here at all.
        $value = match (true) {
            $parameterStyle === 'matrix' && str_starts_with($rawValue, ';') => substr($rawValue, 1),
            $parameterStyle === 'label' && str_starts_with($rawValue, '.') => substr($rawValue, 1),
            default => $rawValue,
        };

        if ($value === '') {
            return [];
        }

        $delimiter = match ($parameterStyle) {
            'matrix' => $explode ? ';' : ',',
            'label' => $explode ? '.' : ',',
            default => ',',
        };

        // Split by delimiter; preserve empty strings (important for minItems/maxItems validation)
        return explode($delimiter, $value);
    }

    private function stripSerializedScalarPrefix(string $rawValue, string $paramName, string $parameterStyle): string
    {
        $value = match (true) {
            $parameterStyle === 'matrix' && str_starts_with($rawValue, ';') => substr($rawValue, 1),
            $parameterStyle === 'label' && str_starts_with($rawValue, '.') => substr($rawValue, 1),
            default => $rawValue,
        };

        return match (true) {
            str_starts_with($value, $paramName . '=') => substr($value, strlen($paramName . '=')),
            str_starts_with($value, $paramName . ',') => substr($value, strlen($paramName . ',')),
            default => $value,
        };
    }

    /**
     * A NON-exploded matrix/label object carries the parameter name once, in front of the first key:
     * `;id=kind,dog,name,Rex` (RFC 6570 matrix expansion). Left in place, `id=kind` looks like an
     * explicit key/value pair, so the whole object collapsed to `['id' => 'kind']` and every real
     * pair was thrown away.
     *
     * Only for `explode: false`: in the exploded spelling (`;kind=dog;name=Rex`) each token already
     * IS a pair, and a key that happens to match the parameter name must not be stripped.
     *
     * @param list<string> $tokens
     * @return list<string>
     */
    private function stripParameterNameFromFirstToken(array $tokens, string $paramName, bool $explode): array
    {
        if ($explode || $tokens === []) {
            return $tokens;
        }

        $prefix = $paramName . '=';
        if (!str_starts_with($tokens[0], $prefix)) {
            return $tokens;
        }

        $tokens[0] = substr($tokens[0], strlen($prefix));

        return $tokens;
    }

    /**
     * @param list<string> $tokens
     * @return array<string, mixed>
     */
    private function parseSerializedPathAssociativeValue(array $tokens, string $paramName): array
    {
        $result = [];
        $hasExplicitKeys = false;

        // First pass: look for key=value pairs (empty tokens are preserved)
        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }
            $pair = explode('=', $token, 2);
            if (count($pair) === 2) {
                $hasExplicitKeys = true;
                [$key, $value] = $pair;
                if ($key !== '') {
                    $result[$key] = $value;
                }
            }
        }

        if ($hasExplicitKeys) {
            return $result;
        }

        // Second pass: pair up consecutive tokens (skip empty tokens)
        $nonEmptyTokens = array_values(array_filter($tokens, static fn(string $t): bool => $t !== ''));
        for ($i = 0, $count = count($nonEmptyTokens); $i < $count - 1; $i += 2) {
            $key = $nonEmptyTokens[$i];
            $value = $nonEmptyTokens[$i + 1] ?? null;
            if ($value !== null) {
                $result[$key] = $value;
            }
        }

        if ($result !== []) {
            return $result;
        }

        return [$paramName => implode(',', $tokens)];
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private function parseSerializedPathListValue(array $tokens, string $paramName): array
    {
        if ($tokens === []) {
            return [];
        }

        $values = [];
        foreach ($tokens as $token) {
            if ($token === '') {
                // Preserve empty strings for count validation (minItems/maxItems)
                $values[] = '';
                continue;
            }

            // Check if this token has paramName=value pattern
            // (happens in explode mode: ;paramName=val1;paramName=val2)
            if (str_contains($token, '=')) {
                $pair = explode('=', $token, 2);
                if ($pair[0] === $paramName) {
                    // This is our parameter's value, strip the key
                    $values[] = $pair[1];
                    continue;
                }
            }

            // Otherwise, keep the token as-is (it's a plain value, not key=value)
            $values[] = $token;
        }

        return $values;
    }

    /**
     * The value with every number in it as its text spelling, the way a URL, a header or a form carries
     * it; anything else is left as it is.
     */
    private static function spelledAsText(mixed $value): mixed
    {
        if (is_int($value)) {
            return (string)$value;
        }
        if (is_float($value)) {
            $text = json_encode($value);

            return $text === false ? $value : $text;
        }
        if (is_array($value)) {
            return array_map(self::spelledAsText(...), $value);
        }

        return $value;
    }

    /**
     * Resolves the raw value for a single parameter from the request, honouring the
     * declared OpenAPI source when one is known. Sets $wasProvided and $source by reference.
     *
     * Resolution modes:
     *  - $sourceConstraint !== null: the property is bound to one OpenAPI source (path/
     *    query/header/cookie) and is read ONLY from there — a same-named body field cannot
     *    shadow it, and header/cookie are never consulted for any other property.
     *  - otherwise (request-body / plain component-schema field): the permissive waterfall
     *    path → JSON → query → files → form (preserves pre-existing behaviour). Header and
     *    cookie are intentionally absent here so they only ever feed their bound params.
     *    `$readsUploadedFiles` is false for a JSON-only body, whose caller also empties the query
     *    and form data, leaving path → JSON.
     *
     * @param array<string, mixed> $bodyData
     * @param array<string, mixed> $queryData
     * @param Closure(): array<string, mixed> $rawQueryProvider
     * @param array<string, mixed> $formData
     */
    private function resolveRawRequestValue(
        ?Request $request,
        string $paramName,
        array $bodyData,
        array $queryData,
        Closure $rawQueryProvider,
        array $formData,
        ?string $sourceConstraint,
        bool $allowReserved,
        bool &$wasProvided,
        string &$source,
        string $bodySource,
        bool $readsUploadedFiles,
    ): mixed {
        if ($sourceConstraint !== null) {
            return $this->resolveFromBoundSource(
                request: $request,
                paramName: $paramName,
                sourceConstraint: $sourceConstraint,
                queryData: $queryData,
                rawQueryProvider: $rawQueryProvider,
                allowReserved: $allowReserved,
                wasProvided: $wasProvided,
                source: $source,
            );
        }

        // Path attributes carry router-verified values and must take highest precedence
        // to prevent a malicious request body from overriding trusted path parameters.
        // ($request is null for nested array deserialization — JSON body only.)
        if ($request !== null && $request->attributes->has($paramName)) {
            $wasProvided = true;
            $source = 'path';
            return $request->attributes->get($paramName);
        }

        if (array_key_exists($paramName, $bodyData)) {
            $wasProvided = true;
            $source = $bodySource;
            return $bodyData[$paramName];
        }

        // An UPLOADED FILE wins over a query string of the same name, and only for that case is the
        // waterfall order stepped over. `POST /upload?avatar=ignored` with `avatar` also present in the
        // multipart body took the query string, handed a `string` to a property typed `UploadedFile` and
        // died with `expects UploadedFile, got string` — a request the document describes perfectly.
        // Nothing else changes order: a query value still beats a form field, because for a scalar the
        // document cannot say which one was meant, while for a file it can — a query string is never a
        // file.
        if ($readsUploadedFiles && $request !== null && $request->files->has($paramName)) {
            $wasProvided = true;
            $source = 'files';
            return $request->files->get($paramName);
        }

        if (array_key_exists($paramName, $queryData)) {
            $wasProvided = true;
            $source = 'query';
            return $queryData[$paramName];
        }

        if (array_key_exists($paramName, $formData)) {
            $wasProvided = true;
            $source = 'form';
            return $formData[$paramName];
        }

        $wasProvided = false;
        $source = '';
        return null;
    }

    /**
     * Reads a parameter strictly from its declared OpenAPI source.
     * ($request is null for nested array deserialization, where only body data exists,
     * so path/query/header/cookie-bound params are simply absent.)
     *
     * @param array<string, mixed> $queryData
     * @param Closure(): array<string, mixed> $rawQueryProvider
     */
    private function resolveFromBoundSource(
        ?Request $request,
        string $paramName,
        string $sourceConstraint,
        array $queryData,
        Closure $rawQueryProvider,
        bool $allowReserved,
        bool &$wasProvided,
        string &$source,
    ): mixed {
        if ($sourceConstraint === 'querystring') {
            // OAS 3.2: the value is the whole query string. An absent query string counts as
            // "not provided" so optional parameters keep their default.
            // The raw server value keeps the string exactly as sent; getQueryString() normalizes it
            // (it appends `=` to a valueless key, which would corrupt a JSON payload).
            $queryString = $request?->server->get('QUERY_STRING');
            if (!is_string($queryString) || $queryString === '') {
                $queryString = $request?->getQueryString();
            }
            if ($queryString === null || $queryString === '') {
                $wasProvided = false;
                $source = '';
                return null;
            }

            $wasProvided = true;
            $source = 'querystring';
            return $queryString;
        }

        if ($sourceConstraint === 'query') {
            $sourceData = $allowReserved ? ($rawQueryProvider)() : $queryData;

            if (array_key_exists($paramName, $sourceData)) {
                $wasProvided = true;
                $source = 'query';
                return $sourceData[$paramName];
            }

            // `$request->query` is built by `parse_str()`, which files `page.size` and `a b` under
            // `page_size` and `a_b` — a name PHP made up, not the one the document declares, so the
            // parameter came back "not found" or silently empty. The raw query string still has the
            // name as sent; it is parsed only on this miss, and only for a name PHP would rename.
            if ($request !== null && strpbrk($paramName, self::PHP_RENAMED_NAME_CHARACTERS) !== false) {
                $unrenamed = $this->getRawQueryData(request: $request, preservePlus: $allowReserved);
                if (array_key_exists($paramName, $unrenamed)) {
                    $wasProvided = true;
                    $source = 'query';
                    return $unrenamed[$paramName];
                }
            }

            $wasProvided = false;
            $source = '';
            return null;
        }

        if ($request !== null) {
            if ($sourceConstraint === 'path' && $request->attributes->has($paramName)) {
                $wasProvided = true;
                $source = 'path';
                return $request->attributes->get($paramName);
            }

            if ($sourceConstraint === 'header' && $request->headers->has($paramName)) {
                $wasProvided = true;
                $source = 'header';
                return $request->headers->get($paramName);
            }

            if ($sourceConstraint === 'cookie' && $request->cookies->has($paramName)) {
                $wasProvided = true;
                $source = 'cookie';
                return $request->cookies->get($paramName);
            }

            // `$_COOKIE` is renamed the way `$_GET` is (see the query branch above); the `Cookie`
            // header is not.
            if ($sourceConstraint === 'cookie' && strpbrk($paramName, self::PHP_RENAMED_NAME_CHARACTERS) !== false) {
                $cookieValue = $this->findCookieInHeader(request: $request, name: $paramName);
                if ($cookieValue !== null) {
                    $wasProvided = true;
                    $source = 'cookie';
                    return $cookieValue;
                }
            }
        }

        $wasProvided = false;
        $source = '';
        return null;
    }

    /**
     * The text items of a list whose item has no PHP type (a union of scalars), each as the value the item
     * schema takes it as: the first of its readings as an integer, a number, a boolean that the schema accepts,
     * else the text — what the request's judge read it as.
     *
     * @param list<mixed> $items
     * @param array<string, mixed> $itemSchema
     * @return list<mixed>
     */
    private function textListItems(array $items, array $itemSchema): array
    {
        return array_map(
            callback: function (mixed $item) use ($itemSchema): mixed {
                if (!is_string($item)) {
                    return $item;
                }
                foreach (['integer', 'number', 'boolean'] as $type) {
                    $read = DtoServiceSupport::scalarFromString($item, $type);
                    if ($read !== $item && $this->constraintValidator->validate('item', $read, $itemSchema) === []) {
                        return $read;
                    }
                }

                return $item;
            },
            array: $items,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getBodyData(Request $request): array
    {
        $preDecoded = $request->attributes->get(self::PREDECODED_BODY_ATTRIBUTE);
        if (is_array($preDecoded)) {
            return $preDecoded;
        }

        $content = $request->getContent();
        if ($content === '') {
            return [];
        }

        $contentType = (string)$request->headers->get('Content-Type', '');
        if (!$this->metadata->isJsonMediaType($contentType)) {
            return [];
        }

        // Decode without assoc flag so JSON objects become stdClass,
        // allowing us to distinguish {} (object) from [] (array).
        $decoded = json_decode(DtoServiceSupport::withoutByteOrderMark($content), false);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Json is not valid: ' . json_last_error_msg());
        }

        if (!$decoded instanceof stdClass) {
            throw new RuntimeException(
                message: 'JSON body must be an object, got ' . gettype($decoded),
            );
        }

        return $this->stdClassToArray($decoded);
    }

    /**
     * Every occurrence of each bare query key, in order: `?ids=1&ids=2` → `['ids' => ['1', '2']]`.
     *
     * `parse_str()` — and therefore `$_GET` and `$request->query` — keeps only the last, which
     * loses OpenAPI's default array serialization entirely. This reads the repeats back off the raw
     * QUERY_STRING for the one caller that needs them (see the deserialize() loop).
     *
     * Bracketed keys are skipped: `ids[]=1&ids[]=2` is PHP's own spelling and `parse_str()` has
     * already built that array, so collecting it again would double it. Decoding normally matches
     * `$request->query`; allowReserved instead preserves literal plus signs, like getRawQueryData().
     *
     * @return array<string, list<string>>
     */
    private function getQueryValueLists(Request $request, bool $allowReserved = false): array
    {
        return self::collectRepeatedValues((string)$request->server->get('QUERY_STRING', ''), $allowReserved);
    }

    /**
     * The same, for an `application/x-www-form-urlencoded` BODY.
     *
     * A form body is the same `key=value&key=value` text as a query string, and PHP loses repeats
     * there for the same reason — `$_POST` is built by the same parser. The Encoding Object gives a
     * form-encoded array the same default as a query one, `style: form, explode: true`, so
     * `tags=a&tags=b` is the documented spelling and was refused with `expects array, got string`.
     *
     * Only urlencoded, and NULL for anything else — which the caller reads as "leave the value
     * alone", not as "no repeats found". A multipart body is not `&`-separated pairs but parts with
     * boundaries, already separated by Symfony into `$request->request` and `$request->files`;
     * nothing here would parse it. Returning the empty list for it would be worse than doing
     * nothing: the caller falls back to wrapping the single value it has, so a multipart field that
     * really was repeated would come back as a one-element array — the last part, silently, where
     * the reader used to get a loud `expects array, got string`. Quiet truncation is the one
     * outcome worth avoiding here.
     *
     * @return array<string, list<string>>|null
     */
    private function getFormValueLists(Request $request): ?array
    {
        $contentType = strtolower(trim(explode(';', (string)$request->headers->get('Content-Type', ''))[0]));
        if ($contentType !== 'application/x-www-form-urlencoded') {
            return null;
        }

        return self::collectRepeatedValues($request->getContent());
    }

    /**
     * Every occurrence of each bare key in one `a=1&b=2` string, in order.
     *
     * Query and form callers share the same pair handling. Only allowReserved query parameters
     * preserve literal plus signs; ordinary query parameters and urlencoded bodies decode spaces.
     *
     * @return array<string, list<string>>
     */
    private static function collectRepeatedValues(string $encoded, bool $allowReserved = false): array
    {
        if ($encoded === '') {
            return [];
        }

        $lists = [];
        foreach (self::inputPairs($encoded) as $pair) {
            $eqPos = strpos($pair, '=');
            $key = $eqPos === false ? $pair : substr($pair, 0, $eqPos);
            if (str_contains($key, '[')) {
                continue;
            }

            $value = $eqPos === false ? '' : substr($pair, $eqPos + 1);
            // `allowReserved` is about the VALUE; a parameter name is decoded the way a form decodes it.
            $decodedKey = urldecode($key);
            $lists[$decodedKey][] = $allowReserved ? rawurldecode($value) : urldecode($value);
        }

        return $lists;
    }

    /**
     * The `&`-separated pairs of a query string or urlencoded body, as far as PHP itself reads them.
     *
     * Both re-reads above walk text PHP has already parsed once, into `$_GET` or `$_POST`, and that
     * parser stops after `max_input_vars` pairs — the limit exists because array keys are hashed
     * without a random seed, so a client can send thousands of keys sharing one bucket and make
     * every insert walk all the others. The raw body knows no limit: a 2 MB form of colliding names
     * cost seconds of CPU here, while PHP's own parse of the same body stopped at the limit. The
     * re-read stops at the same pair, so it costs what PHP allowed and sees what PHP saw — a pair
     * PHP dropped is not one the caller ever had.
     *
     * Empty pairs (`a=1&&b=2`) are skipped and not counted, as PHP skips them. Walked with `strpos()`
     * rather than `explode()`: a body of nothing but `&` would otherwise become an array of millions
     * of empty strings before the first one was looked at.
     *
     * @return list<string>
     */
    private static function inputPairs(string $encoded): array
    {
        $limit = (int)ini_get('max_input_vars');
        if ($limit <= 0) {
            $limit = self::DEFAULT_MAX_INPUT_VARS;
        }

        $pairs = [];
        $length = strlen($encoded);
        $offset = 0;
        while ($offset < $length && count($pairs) < $limit) {
            $end = strpos($encoded, '&', $offset);
            if ($end === false) {
                $end = $length;
            }
            if ($end > $offset) {
                $pairs[] = substr($encoded, $offset, $end - $offset);
            }
            $offset = $end + 1;
        }

        return $pairs;
    }

    /**
     * The value of one cookie, read from the `Cookie` header under the name it was sent with.
     *
     * PHP keeps the FIRST of two same-named cookies — the most specific path, by the order browsers
     * send them — and decodes the value as a form value; both are mirrored so the two readings agree.
     */
    private function findCookieInHeader(Request $request, string $name): ?string
    {
        foreach (explode(';', (string)$request->headers->get('cookie', '')) as $pair) {
            $eqPos = strpos($pair, '=');
            if ($eqPos !== false && urldecode(trim(substr($pair, 0, $eqPos))) === $name) {
                return urldecode(trim(substr($pair, $eqPos + 1)));
            }
        }

        return null;
    }

    /**
     * Every value of one cookie as the `Cookie` header carries it — OAS 3.2 `style: cookie`, where
     * neither the name nor the value is percent-encoded — in the order sent.
     *
     * @return list<string>
     */
    private function findRawCookieValues(Request $request, string $name): array
    {
        $values = [];
        foreach (explode(';', (string)$request->headers->get('cookie', '')) as $pair) {
            $eqPos = strpos($pair, '=');
            if ($eqPos !== false && trim(substr($pair, 0, $eqPos)) === $name) {
                $values[] = trim(substr($pair, $eqPos + 1));
            }
        }

        return $values;
    }

    /**
     * Parses the raw query string, keeping every parameter name exactly as sent.
     *
     * With `$preservePlus` a literal plus sign in a value stays a plus — the allowReserved reading.
     * Without it a value decodes the way `$request->query` decodes it, and the only difference left
     * is the names: `parse_str()` renames `page.size` to `page_size`, this does not.
     *
     * @return array<string, mixed>
     */
    public function getRawQueryData(Request $request, bool $preservePlus = true): array
    {
        $queryString = (string)$request->server->get('QUERY_STRING', '');
        if ($queryString === '') {
            return [];
        }

        // Parse query string while preserving + signs in values (allowReserved support).
        // Use rawurldecode to preserve encoded plus signs (%2B) and allow literal + in values.
        $result = [];
        foreach (self::inputPairs($queryString) as $pair) {
            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                // No value: ?key → key => ''
                $this->assignRawQueryValue($result, urldecode($pair), '');
                continue;
            }

            $this->assignRawQueryValue(
                result: $result,
                // The name decodes as in a form (`+` is a space); only the value keeps a literal `+`.
                key: urldecode(substr($pair, 0, $eqPos)),
                value: $preservePlus ? rawurldecode(substr($pair, $eqPos + 1)) : urldecode(substr($pair, $eqPos + 1)),
            );
        }

        return $this->normalizeParsedQueryData($result);
    }

    /**
     * Places one raw query pair, following the bracket path in its key.
     *
     * This has to agree with `parse_str()` — the default (non-`allowReserved`) source is Symfony's
     * own query bag — because the two must differ ONLY in how `+` is decoded, never in the shape
     * they produce. The earlier version matched brackets with a greedy regex, so it saw
     * `foo[bar][baz]` as one key `foo[bar]` with subkey `baz`: nesting deeper than one level came out
     * with a bracket inside a key name. Every level is now walked.
     *
     * `foo[]` appends, `foo[k]` sets a key, `foo[a][b]` nests, and a key with no closing bracket is
     * kept verbatim (as `parse_str()` also refuses to interpret it).
     *
     * @param array<string, mixed> $result
     */
    private function assignRawQueryValue(array &$result, string $key, string $value): void
    {
        $bracketPos = strpos($key, '[');
        if ($bracketPos === false) {
            $result[$key] = $value;

            return;
        }

        $baseKey = substr($key, 0, $bracketPos);
        $path = substr($key, $bracketPos);

        // Only the LEADING run of well-formed groups is a path; `parse_str()` ignores whatever
        // follows (`weird[a]x[b]` is `weird => [a => …]`), and turns a `[` that opens nothing into
        // an underscore (`noclose[a` is `noclose_a`).
        if (preg_match('/^((?:\[[^\[\]]*\])+)/', $path, $leading) !== 1) {
            $result[str_replace('[', '_', $key)] = $value;

            return;
        }

        preg_match_all('/\[([^\[\]]*)\]/', $leading[1], $matches);
        /** @var array<int, string> $segments an empty segment means "append" */
        $segments = $matches[1];

        // PHP drops a variable nested deeper than `max_input_nesting_level` — the whole name, with
        // whatever earlier pairs had already put under it — so `$request->query` does not have it.
        // The re-read drops it too: the two readings must differ in how `+` decodes, not in shape.
        $nestingLimit = (int)ini_get('max_input_nesting_level');
        if (count($segments) > ($nestingLimit > 0 ? $nestingLimit : self::DEFAULT_MAX_INPUT_NESTING_LEVEL)) {
            $result = array_diff_key($result, [$baseKey => true]);

            return;
        }

        /** @var array<array-key, mixed> $cursor */
        $cursor = &$result;
        $cursorKey = $baseKey;

        foreach ($segments as $segment) {
            if (!is_array($cursor[$cursorKey] ?? null)) {
                // A scalar already sitting here is replaced by the container it turns out to be —
                // `?a=1&a[b]=2` ends up as `a => [b => 2]`, which is what parse_str() does too.
                $cursor[$cursorKey] = [];
            }
            $cursor = &$cursor[$cursorKey];

            if ($segment === '') {
                $cursor[] = null;
                /** @var int $lastKey */
                $lastKey = array_key_last($cursor);
                $cursorKey = $lastKey;
                continue;
            }

            $cursorKey = $segment;
        }

        $cursor[$cursorKey] = $value;
    }

    /**
     * Walks the parsed tree so the nested arrays carry a declared type.
     *
     * It used to SKIP non-string keys, which silently emptied every list: `?foo[]=1&foo[]=2` reached
     * an `allowReserved` parameter as `[]`, because `foo`'s members are integer-keyed. Integer keys
     * are kept now; only the top level is string-keyed, and that holds by construction (a query
     * parameter always has a name).
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function normalizeParsedQueryData(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[$key] = is_array($value) ? $this->normalizeParsedQueryData($value) : $value;
        }

        return $result;
    }

    /**
     * Converts stdClass tree to array, but keeps stdClass leaves as-is
     * so castValue can detect JSON objects vs JSON arrays.
     *
     * @return array<string, mixed>
     */
    public function stdClassToArray(stdClass $obj): array
    {
        $result = [];
        foreach ((array)$obj as $key => $value) {
            if ($value instanceof stdClass) {
                $result[$key] = $value;
                continue;
            }

            if (is_array($value)) {
                $result[$key] = $this->normalizeArrayValues($value);
                continue;
            }

            $result[$key] = $value;
        }
        return $result;
    }

    /**
     * @param array<mixed> $arr
     * @return array<mixed>
     */
    private function normalizeArrayValues(array $arr): array
    {
        foreach ($arr as $k => $v) {
            if ($v instanceof stdClass) {
                // Keep as stdClass so castValue can flag it as object
                $arr[$k] = $v;
            } elseif (is_array($v)) {
                $arr[$k] = $this->normalizeArrayValues($v);
            }
        }
        return $arr;
    }
}
