<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use Closure;
use DateTimeImmutable;
use Generator;
use JsonSerializable;
use OpenapiPhpDtoGenerator\Contract\DtoDeserializerInterface;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

use function array_diff_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function class_exists;
use function count;
use function explode;
use function gettype;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_callable;
use function is_finite;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function json_last_error_msg;
use function method_exists;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function strtolower;

/**
 * Builds a DTO from a request, a decoded value or a stream of them: the runtime mode's public entry point.
 *
 * The work is shared with collaborators this class alone asks, all but the last holding no state of a request:
 * {@see DtoClassMetadata} (what a class declares, cached per process), {@see DtoRequestReader} (where a
 * value comes from and what its style spells), {@see DtoScalarCasting} (scalars, enums, dates and the
 * sentences they are refused with), {@see DtoUnionSchema} (a union's members and discriminators),
 * {@see DtoWireJudge} (the wire schema's verdict) and, one per call, {@see DtoUnionTrial} (a union's members
 * tried in turn, its nested objects hydrated once). This class keeps the walk itself — building a class, its
 * nested objects, lists and values — and the state one call keeps while it runs.
 *
 * @phpstan-import-type ParamMeta from DtoClassMetadata
 */
final class DtoDeserializer implements DtoDeserializerInterface
{
    private readonly DtoClassMetadata $metadata;

    private readonly DtoScalarCasting $scalars;

    private readonly DtoRequestReader $reader;

    private readonly DtoUnionSchema $unions;

    private readonly DtoWireJudge $judge;

    /**
     * The union trials of the call this copy serves — see {@see forOneCall()}: a fresh one per call, made when
     * the call first meets a union ({@see unionTrial()}); a call that meets none never pays for one.
     */
    private ?DtoUnionTrial $unionTrial = null;

    /**
     * Whether the values being cast come from a body this class decoded itself. It decodes with every
     * JSON object kept a `stdClass`, so an empty PHP array there can only be the JSON array `[]`:
     * refused where an object is asked for, and no object to the object keywords. A value handed in
     * already decoded ({@see deserializeValue()}) may be `{}` decoded associatively, and keeps the
     * old reading. Saved and restored around each body, so a nested call leaves it as it was.
     */
    private bool $jsonShapesKnown = false;

    /**
     * Whether this is the copy one public call runs on — see {@see forOneCall()}.
     */
    private bool $servingOneCall = false;

    /**
     * @param DtoJudgedObjects|null $judgedObjects opt-in: where a DTO built from a JSON body its wire schema
     *     accepted is noted, so a {@see DtoNormalizer} handed the same one does not judge it again — see
     *     {@see DtoJudgedObjects}. Without it nothing is noted.
     */
    public function __construct(
        ?DtoValidatorInterface $constraintValidator = null,
        private readonly ?DtoJudgedObjects $judgedObjects = null,
    ) {
        $constraintValidator ??= new DtoValidator();
        $this->metadata = new DtoClassMetadata();
        $this->scalars = new DtoScalarCasting();
        $this->reader = new DtoRequestReader(constraintValidator: $constraintValidator, metadata: $this->metadata, scalars: $this->scalars);
        $this->unions = new DtoUnionSchema(metadata: $this->metadata, scalars: $this->scalars);
        $this->judge = new DtoWireJudge(constraintValidator: $constraintValidator, metadata: $this->metadata);
    }

    /**
     * The copy of this service one public call runs on, so the state a call keeps while it runs — the
     * flags above and its union trials — is that call's alone.
     *
     * A container hands one instance to every request, and in Swoole two of them run as coroutines that
     * switch at I/O. The deserializer does one read: a class's source, for its `use` imports, the first
     * time a nested class is met. A request that started while another waited on that read and outlived
     * it went on with the state the other one put back: a JSON `[]` for an object was taken for `{}`.
     * The caches stay shared: they are static, and the collaborators — the judge with its validators among
     * them — hold no state of a call and are shared by the copy.
     */
    private function forOneCall(): self
    {
        if ($this->servingOneCall) {
            return $this;
        }
        // Built once on the shared instance, so every copy shares them and the rule caches they keep.
        $this->judge->prepareReadings();
        $call = clone $this;
        $call->servingOneCall = true;
        $call->unionTrial = null;

        return $call;
    }

    private function unionTrial(): DtoUnionTrial
    {
        return $this->unionTrial ??= new DtoUnionTrial(metadata: $this->metadata, scalars: $this->scalars, unions: $this->unions, judge: $this->judge);
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return T
     */
    public function deserialize(Request $request, string $dtoClass): object
    {
        if (!$this->servingOneCall) {
            return $this->forOneCall()->deserialize(request: $request, dtoClass: $dtoClass);
        }
        $this->reader->convertParametersToAttributes($request);

        $reflection = $this->metadata->reflectionOf($dtoClass);
        if ($reflection->isInterface() || $reflection->isAbstract()) {
            /** @var T $member */
            $member = $this->deserializeUnionBody(request: $request, unionClass: $dtoClass);

            return $member;
        }

        $this->refuseNonJsonBodyOfJsonOnlyClass(request: $request, reflection: $reflection, dtoClass: $dtoClass);

        // The raw query string is only needed by `allowReserved` parameters, which most documents
        // never declare — parsing it eagerly cost every request a second pass over the query string
        // (measured: +50% on a small DTO with a ten-parameter query). Hence a memoized provider:
        // built at most once per request, and only if a parameter actually asks for it.
        /** @var array<string, mixed>|null $rawQueryData */
        $rawQueryData = null;
        $rawQueryProvider = function () use ($request, &$rawQueryData): array {
            return $rawQueryData ??= $this->reader->getRawQueryData($request);
        };

        // Pre-fetch the remaining request data sources once — avoids N per-parameter allocations.
        // The body is decoded here, its JSON objects kept as `stdClass`: an empty array in it can only
        // be `[]` — see `$jsonShapesKnown`.
        $outerShapesKnown = $this->jsonShapesKnown;
        $this->jsonShapesKnown = true;
        try {
            // A class that reads nothing from the body leaves it alone, whatever its shape.
            $bodyData = $this->metadata->dtoMetaOf(reflection: $reflection, dtoClass: $dtoClass)['readsBody'] ? $this->reader->getBodyData($request) : [];
            // Only a JSON body: a form or multipart body arrives as strings the building walk reads by
            // each field's encoding, which the wire schema does not describe.
            // A concrete base is judged as the subtype its tag names, and built as it: none of the
            // subtype's fields the judge accepted is dropped — and it is the subtype's properties another
            // source may fill.
            $besideTheBody = $this->valuesBesideTheBody(request: $request, dtoClass: $dtoClass);
            $builtClass = $this->subtypeTheTagNames(
                dtoClass: $dtoClass,
                bodyData: $bodyData,
                otherSources: $besideTheBody,
            );
            $otherSources = $builtClass === $dtoClass ? $besideTheBody : $this->valuesBesideTheBody(request: $request, dtoClass: $builtClass);
            $judgesTheJsonBody = $this->metadata->isJsonMediaType((string)$request->headers->get('Content-Type', ''));
            $judged = $judgesTheJsonBody && $this->judge->judgeByWireSchema(dtoClass: $dtoClass, bodyData: $bodyData, otherSources: $otherSources);
            /** @var T $dto */
            $dto = $this->deserializeInternal(
                dtoClass: $builtClass,
                bodyData: $bodyData,
                queryData: $request->query->all(),
                rawQueryProvider: $rawQueryProvider,
                formData: $request->request->all(),
                request: $request,
                bodySource: 'json',
                judged: $judged,
                bodyIsJson: $judgesTheJsonBody,
            );
            // The whole body accepted by the wire schema of the very class built: noted, where the caller asked
            // and the DTO writes a body that schema judges alike — see `DtoJudgedObjects`.
            if ($judged && $builtClass === $dtoClass) {
                $this->judgedObjects?->remember(dto: $dto, body: $bodyData);
            }
        } finally {
            $this->jsonShapesKnown = $outerShapesKnown;
        }

        return $dto;
    }

    /**
     * The class a body of `$dtoClass` is built as: a concrete discriminated base (`Vehicle`, with
     * `discriminator.mapping` to `Car`) is the subclass its tag names, as its wire schema judged the body —
     * the class a property typed with the base is built as too. A tag that names no subclass leaves the
     * class as it is.
     *
     * The tag is read where the tag property itself is filled from — a request attribute first, then the
     * body, then the query, the form or an upload ({@see valuesBesideTheBody()}) — so the subclass it picks
     * is the one whose tag the built object holds. Read off the body alone, the route `/vehicles/{kind}` with
     * `kind=car` beside the body `{"kind": "bike"}` built a `Bike` holding `car`, its `Car` fields dropped
     * unjudged; it builds the `Car` the attribute names, judged as one, and the body is still judged whole as
     * the `Bike` it names.
     *
     * @param class-string $dtoClass
     * @param array<string, mixed> $bodyData
     * @param array{attributes: array<array-key, mixed>, fallbacks: array<array-key, mixed>} $otherSources
     * @return class-string
     */
    private function subtypeTheTagNames(string $dtoClass, array $bodyData, array $otherSources): string
    {
        if (!is_callable([$dtoClass, 'getDiscriminatorPropertyName']) || !is_callable([$dtoClass, 'getDiscriminatorMapping'])) {
            return $dtoClass;
        }
        $tag = $dtoClass::getDiscriminatorPropertyName();
        $mapping = $dtoClass::getDiscriminatorMapping();
        $value = null;
        if (is_string($tag)) {
            $value = match (true) {
                array_key_exists($tag, $otherSources['attributes']) => $otherSources['attributes'][$tag],
                array_key_exists($tag, $bodyData) => $bodyData[$tag],
                default => $otherSources['fallbacks'][$tag] ?? null,
            };
        }
        $subtype = is_array($mapping) && (is_string($value) || is_int($value)) ? ($mapping[(string)$value] ?? null) : null;

        if (!is_string($subtype) || !class_exists($subtype) || !is_subclass_of($subtype, $dtoClass)) {
            return $dtoClass;
        }

        return $subtype;
    }

    /**
     * What the request carries for the class's properties outside its body, by the property's wire name: a
     * request attribute (a path placeholder, a route parameter) under `attributes` — it outranks the body —
     * and a query value, a form field or an uploaded file under `fallbacks`, read where the body leaves the
     * property out. A class whose body is JSON only reads none of the latter three.
     *
     * @param class-string $dtoClass
     * @return array{attributes: array<array-key, mixed>, fallbacks: array<array-key, mixed>}
     */
    private function valuesBesideTheBody(Request $request, string $dtoClass): array
    {
        $classMeta = $this->metadata->metaOf($dtoClass);
        $names = $classMeta['requestFieldNames'];

        return [
            'attributes' => array_intersect_key($request->attributes->all(), $names),
            'fallbacks' => $classMeta['jsonOnlyBody']
                ? []
                : array_intersect_key($request->query->all() + $request->request->all() + $request->files->all(), $names),
        ];
    }

    /**
     * A class the document accepts as a JSON body only refuses a request that carries a body in any
     * other media type. `deserializeInternal()` already reads such a class from the JSON body alone, so
     * a form post found its required fields missing — but a class whose fields are ALL optional came
     * out as an empty DTO, and the endpoint accepted a post it never declared (a cross-site form among
     * them). The rule is the one a union body follows: a body is there — raw content, form fields or
     * uploads — and its Content-Type is not JSON. No body at all (a GET, an empty POST) is still an
     * empty object, and a body decoded upstream (`PREDECODED_BODY_ATTRIBUTE`) is taken as given.
     *
     * @param ReflectionClass<object> $reflection
     * @param class-string $dtoClass
     */
    private function refuseNonJsonBodyOfJsonOnlyClass(Request $request, ReflectionClass $reflection, string $dtoClass): void
    {
        if (!$this->metadata->dtoMetaOf(reflection: $reflection, dtoClass: $dtoClass)['jsonOnlyBody']) {
            return;
        }

        $contentType = (string)$request->headers->get('Content-Type', '');
        if ($this->metadata->isJsonMediaType($contentType) || is_array($request->attributes->get(DtoRequestReader::PREDECODED_BODY_ATTRIBUTE))) {
            return;
        }

        if ($request->getContent() === '' && $request->request->count() === 0 && $request->files->count() === 0) {
            return;
        }

        // The client is told what to send, not which PHP class reads it (5.3.7): the class name is the
        // server's own vocabulary, and the response is the client's.
        throw new RuntimeException(sprintf(
            'The body must be application/json, got Content-Type %s.',
            $contentType === '' ? 'absent' : sprintf('"%s"', $contentType),
        ));
    }

    /**
     * A body that IS a union — a discriminated base's abstract class, or a union interface — built as
     * the member the payload names, exactly as a property typed by the union is: the tag picks the
     * member, or the members are matched one by one. Reflection-building the union itself was a PHP
     * `Error` ("Cannot instantiate abstract class") or "has no constructor" for every payload. A union
     * interface names its members in `OPENAPI_UNION_CONSTRAINTS`; one that cannot (a member of two
     * unions) is refused as before.
     *
     * @param class-string $unionClass
     */
    private function deserializeUnionBody(Request $request, string $unionClass): object
    {
        $content = $request->getContent();
        $contentType = (string)$request->headers->get('Content-Type', '');
        if ($content !== '' && !$this->metadata->isJsonMediaType($contentType)) {
            throw new RuntimeException('The body must be application/json.');
        }
        $decoded = $content === '' ? new stdClass() : json_decode(DtoServiceSupport::withoutByteOrderMark($content), false);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Json is not valid: ' . json_last_error_msg());
        }
        if (!$decoded instanceof stdClass) {
            throw new RuntimeException('JSON body must be an object, got ' . gettype($decoded));
        }

        $constraints = $this->unions->unionInterfaceConstraintsOf($unionClass);
        if ($constraints === [] && interface_exists($unionClass)) {
            throw new RuntimeException("DTO {$unionClass} has no constructor.");
        }

        $outerShapesKnown = $this->jsonShapesKnown;
        $this->jsonShapesKnown = true;
        try {
            $verdict = $this->judge->wireVerdictOf(value: $decoded, type: $unionClass, subject: 'body', nullable: false, decodedHere: true);
            if ($verdict->refuses()) {
                $refusals = $verdict->refusals();
                throw DtoVerdict::exceptionOf(DtoWireJudge::renamedRefusals(
                    messages: array_column($refusals, 'message'),
                    violations: array_column($refusals, 'violation'),
                    rename: fn(string $subject): string => $this->judge->namedAsAField(error: $subject),
                ));
            }
            $member = $this->castArrayItemValue(
                itemValue: $decoded,
                arrayItemType: $unionClass,
                itemPath: 'body',
                source: 'json',
                judged: $verdict->accepts(),
                itemConstraints: $constraints,
            );
        } catch (ValidationFailedException $refused) {
            throw $refused;
        } catch (RuntimeException $e) {
            throw new RuntimeException(DtoVerdict::reportOf(explode("\n", $e->getMessage())), previous: $e);
        } finally {
            $this->jsonShapesKnown = $outerShapesKnown;
        }
        if (!is_object($member)) {
            throw new RuntimeException('The body matches no member of the union.');
        }

        return $member;
    }

    /**
     * Deserializes a top-level JSON array request body (e.g. a bulk endpoint whose
     * `requestBody` schema is `type: array`) into a list of items, one per element.
     *
     * The standard {@see deserialize()} entry point requires the JSON root to be an
     * object; a collection body has an array root instead, so it needs this dedicated
     * path. `$itemType` is the OpenAPI items type and may be a scalar keyword
     * (`int`/`float`/`string`/`bool`), an enum class, a DTO class (discriminator
     * aware) or `DateTimeImmutable`; each element is cast and validated exactly like a
     * nested array item. An empty array yields `[]`.
     *
     * `$itemsNullable` mirrors `items: {nullable: true}`; `$itemTemporalFormat` mirrors the items
     * `format` — 'Y-m-d' for `format: date`, null for date-time. A bare `$itemType` has no owning
     * DTO property to infer either from, so both are passed in.
     *
     * The return type follows `$itemsNullable`, so leaving it off keeps the elements non-null for
     * your static analysis and turning it on forces you to null-check them. Keep the `$itemType`
     * condition OUTERMOST — nesting the other way loses the template binding and degrades T to
     * `object`.
     *
     * @template T of object
     * @param class-string<T>|string $itemType
     * @return ($itemType is class-string<T>
     *     ? ($itemsNullable is true ? array<int, T|null> : array<int, T>)
     *     : array<int, mixed>)
     */
    public function deserializeCollection(
        Request $request,
        string $itemType,
        bool $itemsNullable = false,
        ?string $itemTemporalFormat = null,
    ): array {
        if (!$this->servingOneCall) {
            return $this->forOneCall()->deserializeCollection(
                request: $request,
                itemType: $itemType,
                itemsNullable: $itemsNullable,
                itemTemporalFormat: $itemTemporalFormat,
            );
        }
        $content = $request->getContent();
        if ($content === '') {
            return [];
        }

        $contentType = (string)$request->headers->get('Content-Type', '');
        if (!$this->metadata->isJsonMediaType($contentType)) {
            throw new RuntimeException('Collection body must be application/json.');
        }

        // Decode without assoc so JSON objects stay stdClass — lets each element reuse
        // the same object/array distinction the per-item caster relies on.
        $decoded = json_decode(DtoServiceSupport::withoutByteOrderMark($content), false);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Json is not valid: ' . json_last_error_msg());
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('JSON body must be an array, got ' . gettype($decoded));
        }

        $result = [];
        // The verdict of the whole body: each element's failures named by its index, at most as many as a
        // refusal lists.
        $verdict = DtoVerdict::accepted();
        // A list of a union interface's members: the interface names them, as an owner would.
        $itemConstraints = $this->unions->unionInterfaceConstraintsOf($itemType);
        // Decoded here, so an empty array in it is `[]` — see `$jsonShapesKnown`.
        $outerShapesKnown = $this->jsonShapesKnown;
        $this->jsonShapesKnown = true;
        try {
            foreach ($decoded as $index => $element) {
                $built = $this->judgedElement(
                    value: $element,
                    type: $itemType,
                    path: (string)$index,
                    nullable: $itemsNullable,
                    temporalFormat: $itemTemporalFormat,
                    itemConstraints: $itemConstraints,
                );
                if (!$built['verdict']->refuses()) {
                    $result[] = $built['value'];

                    continue;
                }
                $verdict = $verdict->with(value: $built['verdict'], prefix: sprintf('element %d: ', $index));
                // The stop {@see castArrayItems()} makes, for the same reason: the body is refused either
                // way, and each further element would burn the backtrack limit again — or add a failure
                // to a report that is full.
                if ($verdict->aborted() || $verdict->full()) {
                    break;
                }
            }
        } finally {
            $this->jsonShapesKnown = $outerShapesKnown;
        }

        if ($verdict->refuses()) {
            // The same text as the report, and each failure as data beside it.
            throw $verdict->exception();
        }

        return $result;
    }

    /**
     * Reads a body that is a stream of JSON values, one value at a time as it comes in: JSON lines
     * (`application/x-ndjson`, `application/jsonl`) — a value per line — or a JSON text sequence
     * (`application/json-seq`, RFC 7464) — a value after each record separator, `0x1E`. The body is
     * read from its stream, never held whole, and each value is cast and validated as one element of
     * {@see deserializeCollection()} is. The generator emits the value's class from the media type's
     * OpenAPI 3.2 `itemSchema`.
     *
     * Yields each item keyed by its position, from 1: its line number for JSON lines — blank lines
     * are skipped and still counted — and its record number for a sequence. A value that is not JSON,
     * or does not fit `$itemType`, stops the read with a RuntimeException naming it (`Line 12: …`,
     * `Record 3: …`); the items before it have been handed over already, so wrap the loop in a
     * transaction where they must not count on their own. An empty body yields nothing.
     *
     * @template T of object
     * @param class-string<T>|string $itemType
     * @return ($itemType is class-string<T>
     *     ? ($itemsNullable is true ? Generator<int, T|null, mixed, void> : Generator<int, T, mixed, void>)
     *     : Generator<int, mixed, mixed, void>)
     */
    public function deserializeStream(
        Request $request,
        string $itemType,
        bool $itemsNullable = false,
        ?string $itemTemporalFormat = null,
    ): Generator {
        if (!$this->servingOneCall) {
            yield from $this->forOneCall()->deserializeStream(
                request: $request,
                itemType: $itemType,
                itemsNullable: $itemsNullable,
                itemTemporalFormat: $itemTemporalFormat,
            );

            return;
        }

        $contentType = (string)$request->headers->get('Content-Type', '');
        // A PSR-7 body comes as the reads of its own stream, a Symfony one as a PHP stream: one splitter for both.
        $blocks = $request instanceof DtoStreamBodySource
            ? $request->blocks()
            : DtoStreamReader::blocksOfResource($request->getContent(true));
        $label = strtolower(DtoStreamReader::positionLabel($contentType));
        $itemConstraints = $this->unions->unionInterfaceConstraintsOf($itemType);
        foreach (DtoStreamReader::values(blocks: $blocks, contentType: $contentType) as $position => $decoded) {
            // Decoded here, so an empty array in it is `[]` — see `$jsonShapesKnown`.
            $outerShapesKnown = $this->jsonShapesKnown;
            $this->jsonShapesKnown = true;
            try {
                $built = $this->judgedElement(
                    value: $decoded,
                    type: $itemType,
                    path: (string)$position,
                    nullable: $itemsNullable,
                    temporalFormat: $itemTemporalFormat,
                    itemConstraints: $itemConstraints,
                );
            } finally {
                $this->jsonShapesKnown = $outerShapesKnown;
            }
            if ($built['verdict']->refuses()) {
                throw DtoVerdict::accepted()
                    ->with(value: $built['verdict'], prefix: sprintf('%s %d: ', $label, $position))
                    ->exception(previous: $built['verdict']->cause() ?? $built['verdict']->exception());
            }

            yield $position => $built['value'];
        }
    }

    /**
     * Deserializes a single already-decoded JSON value into $type, bypassing the Request.
     *
     * The same cast one element of a collection body goes through, reachable on its own:
     * $data is a value produced by json_decode($json, false) — stdClass for an object, a
     * list for an array, a scalar otherwise — and $type may be a scalar keyword, an enum
     * class, a DTO class (discriminator aware) or DateTimeImmutable.
     *
     * An empty PHP array is read as the empty OBJECT here: a caller that decoded associatively
     * hands `{}` over that way, and nothing tells it from `[]`. A body {@see deserialize()} or
     * {@see deserializeCollection()} decodes itself refuses `[]` where an object is asked for.
     *
     * {@see deserializeCollection()} aggregates every element error into one exception, so
     * a single bad element fails the whole body. A batch endpoint that must accept the good
     * elements and report the bad ones by index calls this per element instead and catches
     * each RuntimeException itself.
     *
     * $path names the value in every error message, so pass the element's position ('3',
     * 'items.3') when there is one; the default reads `param "value"`.
     *
     * $nullable and $temporalFormat are the per-value form of the two on
     * {@see deserializeCollection()}, and the return type follows $nullable the same way.
     *
     * Errors on this path read `Required parameter "value.id" not found in request.` — there is no
     * request here; the text comes from the shared core, where it is correct. Read it as "in the
     * payload".
     *
     * @template T of object
     * @param class-string<T>|string $type
     * @return ($type is class-string<T> ? ($nullable is true ? T|null : T) : mixed)
     */
    public function deserializeValue(
        mixed $data,
        string $type,
        string $path = 'value',
        bool $nullable = false,
        ?string $temporalFormat = null,
    ): mixed {
        if (!$this->servingOneCall) {
            return $this->forOneCall()->deserializeValue(
                data: $data,
                type: $type,
                path: $path,
                nullable: $nullable,
                temporalFormat: $temporalFormat,
            );
        }

        // Handed in decoded by the caller, maybe associatively: read as the validator reads any payload.
        $verdict = $this->judge->wireVerdictOf(value: $data, type: $type, subject: sprintf('param "%s"', $path), nullable: $nullable, decodedHere: false);
        if ($verdict->refuses()) {
            throw $verdict->exception();
        }

        return $this->castArrayItemValue(
            itemValue: $data,
            arrayItemType: $type,
            itemPath: $path,
            source: 'json',
            judged: $verdict->accepts(),
            itemsNullable: $nullable,
            arrayItemTemporalFormat: $temporalFormat,
            itemConstraints: $this->unions->unionInterfaceConstraintsOf($type),
        );
    }

    /**
     * One element of a list this class decoded itself — of a collection body or a stream body: judged by its
     * wire schema, then built, both as {@see deserializeValue()} does. A refusal of either is not thrown but
     * returned as the element's verdict, which the list joins to its own; the element's value is then null.
     * The verdict is ABORTED where the regex engine gave up on a check of the element's wire schema: that is
     * the only judge of it — building judges nothing ({@see assertJudgedByAWireSchema()}), and the one check
     * building asks of a value it already holds, which accepted member of a union to keep
     * ({@see memberTheJudgeTook()}), refuses nothing.
     *
     * @param array<string, mixed> $itemConstraints
     * @return array{verdict: DtoVerdict, value: mixed}
     */
    private function judgedElement(mixed $value, string $type, string $path, bool $nullable, ?string $temporalFormat, array $itemConstraints): array
    {
        try {
            $verdict = $this->judge->wireVerdictOf(value: $value, type: $type, subject: sprintf('param "%s"', $path), nullable: $nullable, decodedHere: true);
            if ($verdict->refuses()) {
                return ['verdict' => $verdict, 'value' => null];
            }

            // Reuse the array-item caster so scalars, enums, datetimes and DTOs
            // (with discriminator support) all behave like nested array elements.
            return ['verdict' => $verdict, 'value' => $this->castArrayItemValue(
                itemValue: $value,
                arrayItemType: $type,
                itemPath: $path,
                source: 'json',
                judged: $verdict->accepts(),
                itemsNullable: $nullable,
                arrayItemTemporalFormat: $temporalFormat,
                itemConstraints: $itemConstraints,
            )];
        } catch (RuntimeException $failure) {
            return ['verdict' => DtoVerdict::ofFailure(failure: $failure, aborted: false), 'value' => null];
        }
    }

    /**
     * Deserializes a nested DTO directly from an already-split array, bypassing the
     * Symfony Request entirely. A nested object has no path/query/form/file sources of its own
     * — this avoids allocating a fresh Request + initialize() for every nested object.
     *
     * `$source` is where the OUTER value came from, and it decides how the fields are read. A JSON
     * body carries its own types, so `"1"` stays a string there. Everything else — a deepObject
     * `?rng[lo]=1`, a `r=1,g=2` path or header object, a form body's `s[lo]=1` — reaches here as
     * strings, because a URL, a header and a form field have no other type. Reading those as JSON
     * refused every typed field one level down (`rng.lo expects int, got string`), while the same
     * value one level up was converted. So a non-JSON source keeps its conversion all the way in;
     * it travels as `form`, the one string source with no style of its own, so no path or query
     * style rule meant for the parameter is applied a second time to its fields.
     *
     * @template T of object
     * @param array<string, mixed> $data
     * @param class-string<T> $dtoClass
     * @return T
     */
    private function deserializeFromArray(array $data, string $dtoClass, string $source, bool $judged): object
    {
        /** @var T $dto */
        $dto = $this->deserializeInternal(
            dtoClass: $dtoClass,
            bodyData: $data,
            queryData: [],
            rawQueryProvider: static fn(): array => [],
            formData: [],
            request: null,
            bodySource: $source === 'json' ? 'json' : 'form',
            judged: $judged,
        );

        return $dto;
    }

    /**
     * The body keys the class declares no parameter for, kept with their values where the schema lets them
     * be, and the errors hydrating such a value as a generated class reported.
     *
     * @param ReflectionClass<object> $reflection
     * @param array<string, true> $requestFieldNames
     * @param array<string, mixed> $bodyData
     * @return array{undeclared: array<string, mixed>, errors: list<string>}
     */
    private function undeclaredBodyKeys(ReflectionClass $reflection, array $requestFieldNames, array $bodyData, string $bodySource, bool $judged): array
    {
        // `additionalProperties: false` closes the object. Runtime mode is the one mode holding the
        // RAW body at this point, so it is the one mode that can see a key the schema never
        // declared — a hydrating mode drops it on the way into a typed property and never learns it
        // was there. Only body keys are compared: query, header and cookie carry their own keys by
        // definition, and the document does not close those.
        $closingConstraints = $this->metadata->resolveOpenApiObjectConstraints($reflection);
        $undeclared = [];
        $errors = [];
        $extraPropertySchema = $closingConstraints['additionalProperties'] ?? null;

        // A key matched by `patternProperties` is NOT additional — JSON Schema evaluates the
        // patterns before deciding, and `DtoValidator` has said so all along for a nested object.
        // The root check here compared against the declared parameters alone, so a document
        // pairing `additionalProperties: false` with `patternProperties` had its own conformant
        // payload refused: `{"s":"a","x_ok":"b"}` against `^x_` came back with
        // `Unknown property "x_ok"`. A false rejection, and the one shape where being strict is
        // simply wrong.
        $patterns = [];
        $declaredPatterns = $closingConstraints['patternProperties'] ?? null;
        if (is_array($declaredPatterns)) {
            // A pattern that reads as an integer ("1") is an int key: kept as the string it is.
            foreach (array_keys($declaredPatterns) as $pattern) {
                $patterns[] = (string)$pattern;
            }
        }

        // A key `patternProperties` names is kept as sent, as one `additionalProperties: {schema}`
        // admits: written back, the object is the one received. Dropped, it could stop matching the
        // schema it matched — `minProperties`, a union branch that needed it — and read back as another.
        if ($extraPropertySchema === false || is_array($extraPropertySchema) || $patterns !== []) {
            // No guard on the key type: a JSON key that looks like an integer arrives as one
            // (`{"0":…}` becomes `0`), and `%s` renders it the way the client wrote it.
            foreach (array_keys($bodyData) as $bodyKey) {
                if (array_key_exists($bodyKey, $requestFieldNames)) {
                    continue;
                }

                if ($this->bodyKeyMatchesPattern($bodyKey, $patterns)) {
                    $undeclared[$bodyKey] = $bodyData[$bodyKey];
                    continue;
                }

                // A schema rather than `false`: the undeclared key is allowed, its value must match,
                // and the DTO keeps it — see `withUndeclaredProperties()`.
                if (is_array($extraPropertySchema)) {
                    $extraDtoClass = $extraPropertySchema['x-php-dto'] ?? null;
                    if (is_string($extraDtoClass) && $bodyData[$bodyKey] === null && ($extraPropertySchema['nullable'] ?? null) === true) {
                        // The component admits null: nothing to hydrate.
                    } elseif (is_string($extraDtoClass) && class_exists($extraDtoClass)) {
                        // A generated class checks the value itself, at every depth it holds itself.
                        try {
                            $hydrated = $this->castArrayItemValue(
                                itemValue: $bodyData[$bodyKey],
                                arrayItemType: $extraDtoClass,
                                // A digit key arrives as an int, whatever the array is typed as.
                                itemPath: "{$bodyKey}",
                                source: $bodySource,
                                judged: $judged,
                            );
                            // A PHP array spells every empty object `[]`, at any depth: kept as given,
                            // the inner ones went out as JSON lists. The class writes them as it reads them.
                            if (is_array($bodyData[$bodyKey]) && $hydrated instanceof JsonSerializable) {
                                $extraValue = json_decode(json_encode($hydrated, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), flags: JSON_THROW_ON_ERROR);
                            }
                        } catch (RuntimeException $extraException) {
                            $errors[] = $extraException->getMessage();
                        }
                    }
                    $undeclared[$bodyKey] = $this->keptExtraValue(value: $extraValue ?? $bodyData[$bodyKey], schema: $extraPropertySchema);
                    $extraValue = null;
                    continue;
                }

                // A key the schema does not allow was refused by the wire schema before building.
            }
        }

        return ['undeclared' => $undeclared, 'errors' => $errors];
    }

    /**
     * Shared deserialization core. `$request` is null for nested array deserialization
     * (no path attributes or uploaded files in that case).
     *
     * @param array<string, mixed> $bodyData
     * @param array<string, mixed> $queryData
     * @param Closure(): array<string, mixed> $rawQueryProvider raw (plus-preserving) query data,
     *        built on first use — see `deserialize()`
     * @param array<string, mixed> $formData
     * @param class-string $dtoClass
     * @param string $bodySource what a `$bodyData` value is cast as: `json` for a body, `form` for
     *        the fields of a nested object that came from a string source — see `deserializeFromArray()`
     * @param bool $bodyIsJson whether `$bodyData` is a request's JSON body — see `judgeRequestByWireSchema()`
     */
    private function deserializeInternal(
        string $dtoClass,
        array $bodyData,
        array $queryData,
        Closure $rawQueryProvider,
        array $formData,
        ?Request $request,
        string $bodySource,
        bool $judged,
        bool $bodyIsJson = false,
    ): object {
        // Build (or retrieve from cache) all class-level metadata so that the
        // expensive reflection + file-reading work is done only on the very first
        // deserialization of a given DTO class within this PHP worker process.
        // The cached ReflectionClass travels in it: one lookup per object built.
        $classMeta = $this->metadata->metaOf($dtoClass);
        $reflection = $classMeta['reflection'];

        // A body the document accepts as JSON only is read from the JSON body only. The lookup below
        // otherwise falls back to the query string and the form fields for a key the body lacks —
        // right for a class nothing says more about, and a hole for this one: a cross-site
        // `<form method="post">` is a CORS "simple" request, sent with the victim's cookies and no
        // preflight, and it filled an endpoint whose only declared body was `application/json`,
        // defeating the "we only take JSON" CSRF defence. With no other source, such a request now
        // fails as what it is — a JSON body that is not there. Clearing both is safe because the
        // class binds nothing to the query (`jsonOnlyBody` excludes any bound parameter); path
        // attributes still lead, as they do for every class. Uploaded files go with the form fields
        // they arrive beside: a JSON body holds no file, and a property typed as one (`format:
        // binary`) was otherwise filled by the same cross-site multipart post.
        $readsUploadedFiles = true;
        if ($request !== null && $classMeta['jsonOnlyBody']) {
            $queryData = [];
            $formData = [];
            $readsUploadedFiles = false;
        }
        if ($queryData !== []) {
            $queryData = $this->reader->withoutEmptyOptionalQueryValues(queryData: $queryData, params: $classMeta['params']);
        }

        if (!$classMeta['hasConstructor']) {
            throw new RuntimeException(
                message: "DTO {$dtoClass} has no constructor.",
            );
        }
        DtoWireJudge::assertJudgedByAWireSchema(dtoClass: $dtoClass, judged: $judged, declaresRules: $classMeta['declaresRules']);

        $args = [];
        $providedParamSources = [];
        /** @var array<string, true> $jsonObjectFields */
        $jsonObjectFields = [];

        ['undeclared' => $undeclared, 'errors' => $undeclaredErrors] = $this->undeclaredBodyKeys(
            reflection: $reflection,
            requestFieldNames: $classMeta['requestFieldNames'],
            bodyData: $bodyData,
            bodySource: $bodySource,
            judged: $judged,
        );
        // What building this object failed with, held as data and turned into text once, when it is thrown;
        // null while nothing has failed — the common case asks nothing of a verdict.
        $verdict = null;
        foreach ($undeclaredErrors as $undeclaredError) {
            $verdict = ($verdict ?? DtoVerdict::accepted())->withSentence($undeclaredError);
        }

        // A class whose every property is a plain body field — no bound source, no serialization
        // style, no delimiter, no content/form decoding, no empty-value rule. Computed once per
        // class; see `buildDtoMeta()`.
        $plainBodyOnly = $classMeta['plainBodyOnly'];

        // The generated straight-line hydrator, when this class has one AND the body is provably the
        // only source this request carries. It holds structure only — every decision about a VALUE
        // travels back here through the closure, so the two routes cannot disagree. Placed AFTER the
        // closed-object check and seeded with whatever it found: an undeclared key is a property of
        // the PAYLOAD, not of any one value, so neither route should have to rediscover it.
        // The generated hydrator casts as JSON, so it is for a JSON body only.
        // A request its wire schema has not judged yet is judged below, over the decoded values: the hydrator
        // builds without asking, and an empty optional query value (`?qty=`), dropped above, left the query
        // empty for a body nothing had judged.
        $verdictStillDue = $request !== null && !$judged && is_callable([$dtoClass, 'getOpenApiSchema']);
        if ($plainBodyOnly && $bodySource === 'json' && $queryData === [] && $formData === [] && !$verdictStillDue) {
            $fast = $this->resolveFastHydrator($reflection, $classMeta, $request, $bodyData, judged: $judged);
            if ($fast !== null) {
                try {
                    return $this->withUndeclaredKeysNoted(
                        dto: $this->withUndeclaredProperties(dto: $fast($verdict?->messages() ?? []), undeclared: $undeclared),
                        bodyData: $bodyData,
                        requestFieldNames: $classMeta['requestFieldNames'],
                    );
                } catch (RuntimeException $e) {
                    throw $this->judge->withUnreadableBodyHint($e, $request, $bodyData, $queryData, $formData);
                }
            }
        }

        // Parsed at most once each, and only if some array-typed parameter actually reads that
        // source.
        /** @var array<string, list<string>>|null $queryValueLists */
        $queryValueLists = null;
        /** @var array<string, list<string>>|null $reservedQueryValueLists */
        $reservedQueryValueLists = null;
        // `false` is the memoized "this body cannot be recovered from" — distinct from `null`,
        // which still means "not looked at yet".
        /** @var array<string, list<string>>|false|null $formValueLists */
        $formValueLists = null;

        $decodedParams = [];
        foreach ($classMeta['params'] as $paramMeta) {
            $decoded = $this->reader->decodedParam(
                paramMeta: $paramMeta,
                plainBodyOnly: $plainBodyOnly,
                bodyData: $bodyData,
                queryData: $queryData,
                rawQueryProvider: $rawQueryProvider,
                formData: $formData,
                request: $request,
                bodySource: $bodySource,
                readsUploadedFiles: $readsUploadedFiles,
                queryValueLists: $queryValueLists,
                reservedQueryValueLists: $reservedQueryValueLists,
                formValueLists: $formValueLists,
            );
            if (is_string($decoded)) {
                $verdict = ($verdict ?? DtoVerdict::accepted())->withSentence($decoded);
                // Keep positional arg alignment; the collected error aborts before use.
                $decodedParams[] = null;

                continue;
            }
            $decodedParams[] = $decoded;
        }

        // The request judged whole, by the class's wire schema, over the values just decoded — before
        // anything is built. See {@see judgeRequestByWireSchema()}.
        $judgesTheRequest = $request !== null && is_callable([$dtoClass, 'getOpenApiRequestSchema']);
        // A body-only class the JSON judgement did not settle: posted as a form or multipart — its fields
        // arrive as text, as parameters do, an upload as a file — or a JSON body some of whose properties
        // the query string or the form fields supply. Judged the same way, over the values each source gave.
        $judgesTheForm = !$judgesTheRequest && $request !== null && is_callable([$dtoClass, 'getOpenApiSchema']);
        if (!$judged && ($judgesTheRequest || $judgesTheForm)) {
            $this->judge->refuseUnlessWireSchemaAccepts(
                dtoClass: $dtoClass,
                params: $classMeta['params'],
                decodedParams: $decodedParams,
                keyedByPhpName: $judgesTheRequest,
                decoding: $verdict ?? DtoVerdict::accepted(),
                bodyData: $bodyData,
                queryData: $queryData,
                formData: $formData,
                request: $request,
                bodyIsJson: $bodyIsJson,
            );
            // Building only holds the values now, as for a body the wire schema accepted.
            $judged = true;
        }

        foreach ($classMeta['params'] as $paramIndex => $paramMeta) {
            $requestFieldName = $paramMeta['requestFieldName'];
            $decodedParam = $decodedParams[$paramIndex];
            if ($decodedParam === null) {
                // Keep positional arg alignment; the collected error aborts before use.
                $args[] = null;
                continue;
            }
            ['rawValue' => $rawValue, 'rawWasProvided' => $rawWasProvided, 'rawSource' => $rawSource, 'castSource' => $castSource] = $decodedParam;

            if ($paramMeta['readOnly']) {
                if ($paramMeta['hasDefaultValue']) {
                    $args[] = $paramMeta['defaultValue'];
                } elseif ($paramMeta['allowsNull']) {
                    $args[] = null;
                } else {
                    $verdict = ($verdict ?? DtoVerdict::accepted())->withSentence(sprintf(
                        'Parameter "%s" is readOnly and non-nullable with no default value.',
                        $requestFieldName,
                    ));
                    $args[] = null;
                }
                continue;
            }

            if (!$rawWasProvided && $paramMeta['hasDefaultValue']) {
                $args[] = $paramMeta['defaultValue'];
                continue;
            }

            // Missing optional parameter should not raise an error.
            if (!$rawWasProvided && !$paramMeta['isRequired']) {
                // A non-nullable optional param with no default cannot accept null —
                // pushing null would make newInstanceArgs() throw an opaque TypeError, so
                // surface a clear validation error instead.
                if (!$paramMeta['allowsNull']) {
                    $verdict = ($verdict ?? DtoVerdict::accepted())->withSentence(sprintf(
                        'Optional parameter "%s" is non-nullable with no default value and was not provided.',
                        $requestFieldName,
                    ));
                }
                $args[] = null;
                continue;
            }

            // Cast the pre-resolved raw value to the declared type.
            try {
                if (count($paramMeta['typeNames']) === 1) {
                    // Optional missing params were already handled above, so a missing
                    // value here always belongs to a required parameter — even when the
                    // PHP type is nullable (required + nullable means the key must be
                    // present, its value may be null).
                    if (!$rawWasProvided) {
                        throw new RuntimeException(
                            message: "Required parameter \"{$requestFieldName}\" not found in request.",
                        );
                    }
                    $value = $this->castValue(
                        value: $rawValue,
                        paramName: $requestFieldName,
                        typeName: $paramMeta['typeNames'][0],
                        allowsNull: $paramMeta['allowsNull'],
                        source: $castSource,
                        judged: $judged,
                        arrayItemType: $paramMeta['arrayItemType'],
                        paramPath: $requestFieldName,
                        schemaAllowsNull: $paramMeta['schemaAllowsNull'],
                        temporalFormat: $paramMeta['temporalFormat'],
                        openApiFormat: $paramMeta['openApiFormat'],
                        allowsAssociativeArray: $paramMeta['allowsAssociativeArray'],
                        alsoAllowsJsonList: $paramMeta['alsoAllowsJsonList'],
                        arrayItemsNullable: $paramMeta['arrayItemsNullable'],
                        arrayItemTemporalFormat: $paramMeta['arrayItemTemporalFormat'],
                        nestedArrayItemType: $paramMeta['nestedArrayItemType'],
                        nestedArrayItemsNullable: $paramMeta['nestedArrayItemsNullable'],
                        constraints: is_array($paramMeta['fieldConstraints']) ? $paramMeta['fieldConstraints'] : [],
                    );
                } else {
                    $value = $this->castDecodedUnionParam(paramMeta: $paramMeta, rawValue: $rawValue, rawWasProvided: $rawWasProvided, castSource: $castSource, reflection: $reflection, judged: $judged);
                }
            } catch (RuntimeException $e) {
                // Collect errors and use null as placeholder so we can continue validating other params.
                $verdict = ($verdict ?? DtoVerdict::accepted())->withFailure($e);
                $args[] = null;
                continue;
            }

            $args[] = $value;
            if ($this->isJsonObjectHeldAsList(cast: $value, raw: $rawValue)) {
                $jsonObjectFields[$paramMeta['name']] = true;
            }

            if ($rawWasProvided) {
                $providedParamSources[$paramMeta['name']] = $rawSource;
            }
        }

        if ($verdict !== null && $verdict->refuses()) {
            throw $this->judge->withUnreadableBodyHint(
                exception: new RuntimeException($verdict->report()),
                request: $request,
                bodyData: $bodyData,
                queryData: $queryData,
                formData: $formData,
            );
        }

        $dto = $reflection->newInstanceArgs($args);
        DtoServiceSupport::rememberJsonObjects($dto, $jsonObjectFields);

        // The `<property>Provided` flags: whether the request carried the field. The constructor cannot
        // tell for a parameter with a default, which it receives either way.
        foreach ($classMeta['params'] as $paramMeta) {
            $paramName = $paramMeta['name'];
            if (($prop = $classMeta['providedProperties'][$paramName] ?? null) !== null) {
                $prop->setValue($dto, array_key_exists($paramName, $providedParamSources));
            }
        }

        return $this->withUndeclaredKeysNoted(
            dto: $this->withUndeclaredProperties(dto: $dto, undeclared: $undeclared),
            bodyData: $bodyData,
            requestFieldNames: $classMeta['requestFieldNames'],
        );
    }

    /**
     * One decoded parameter whose type is a union, cast to the member the value is.
     *
     * @param ParamMeta $paramMeta
     * @param ReflectionClass<object> $reflection
     */
    private function castDecodedUnionParam(array $paramMeta, mixed $rawValue, bool $rawWasProvided, string $castSource, ReflectionClass $reflection, bool $judged): mixed
    {
        $requestFieldName = $paramMeta['requestFieldName'];
        return $this->unionTrial()->castUnionValue(
            castValue: $this->castValue(...),
            paramName: $requestFieldName,
            typeNames: $this->unions->discriminatedUnionMember(typeNames: $paramMeta['typeNames'], value: $rawValue, constraints: $paramMeta['fieldConstraints']),
            rawValue: $rawValue,
            rawWasProvided: $rawWasProvided,
            exactlyOne: $this->unions->unionMustMatchExactlyOne($paramMeta['fieldConstraints']),
            unionConstraints: is_array($paramMeta['fieldConstraints']) ? $paramMeta['fieldConstraints'] : [],
            rawSource: $castSource,
            judged: $judged,
            arrayItemType: $paramMeta['arrayItemType'],
            schemaAllowsNull: $paramMeta['schemaAllowsNull'],
            dtoReflection: $reflection,
            openApiFormat: $paramMeta['openApiFormat'],
            allowsAssociativeArray: $paramMeta['allowsAssociativeArray'],
            alsoAllowsJsonList: $paramMeta['alsoAllowsJsonList'],
            arrayItemsNullable: $paramMeta['arrayItemsNullable'],
            arrayItemTemporalFormat: $paramMeta['arrayItemTemporalFormat'],
            nestedArrayItemType: $paramMeta['nestedArrayItemType'],
            nestedArrayItemsNullable: $paramMeta['nestedArrayItemsNullable'],
        );
    }

    /**
     * `$dto`, with the body keys it declares no property for noted beside it — see
     * {@see DtoServiceSupport::rememberUndeclaredKeysSent()}. A `required` name the class lacks is
     * then met by the key that was sent, instead of being refused because the built object cannot
     * hold it.
     *
     * @param array<array-key, mixed> $bodyData
     * @param array<string, true> $requestFieldNames
     */
    private function withUndeclaredKeysNoted(object $dto, array $bodyData, array $requestFieldNames): object
    {
        $sent = array_diff_key($bodyData, $requestFieldNames);
        if ($sent !== []) {
            DtoServiceSupport::rememberUndeclaredKeysSent($dto, $sent);
        }

        return $dto;
    }

    /**
     * The keys `additionalProperties: {schema}` admitted beside the declared ones, handed to a DTO
     * generated to keep them. A class generated before it, or one without such a schema, has no
     * `withUndeclaredProperties()` and keeps nothing, as before.
     *
     * @param array<array-key, mixed> $undeclared
     */
    private function withUndeclaredProperties(object $dto, array $undeclared): object
    {
        if ($undeclared === [] || !method_exists($dto, 'withUndeclaredProperties')) {
            return $dto;
        }

        $kept = $dto->withUndeclaredProperties($undeclared);

        return is_object($kept) ? $kept : $dto;
    }

    /**
     * @param array<array-key, mixed> $constraints the field's constraints, which name the members of a union interface
     */
    private function castValue(
        mixed $value,
        string $paramName,
        string $typeName,
        bool $allowsNull,
        string $source,
        bool $judged,
        ?string $arrayItemType = null,
        ?string $paramPath = null,
        bool $schemaAllowsNull = false,
        ?string $temporalFormat = null,
        ?string $openApiFormat = null,
        bool $allowsAssociativeArray = false,
        bool $arrayItemsNullable = false,
        ?string $arrayItemTemporalFormat = null,
        ?string $nestedArrayItemType = null,
        bool $nestedArrayItemsNullable = false,
        bool $alsoAllowsJsonList = false,
        array $constraints = [],
    ): mixed {
        $paramPath ??= $paramName;
        if ($value === null) {
            $this->scalars->refuseNullUnlessAllowed(
                paramPath: $paramPath,
                typeName: $typeName,
                source: $source,
                allowsNull: $allowsNull,
                schemaAllowsNull: $schemaAllowsNull,
            );

            return null;
        }

        // Free-form value (schema-less property → `mixed`): accept any non-null value as-is. A JSON
        // object stays stdClass: as an array `{}` became `[]` and `{"0":"x"}` a list on the way back.
        if ($typeName === 'mixed') {
            return $value;
        }

        // JSON should stay strict: no implicit scalar conversions.
        if ($source === 'json') {
            if ($typeName === 'int') {
                return $this->scalars->castJsonInt(value: $value, paramPath: $paramPath);
            }

            if ($typeName === 'float') {
                return $this->scalars->castJsonFloat(value: $value, paramPath: $paramPath);
            }

            if ($typeName === 'string') {
                if (!is_string($value)) {
                    throw new RuntimeException(
                        message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'string', value: $value),
                    );
                }

                return $value;
            }

            if ($typeName === 'bool') {
                if (!is_bool($value)) {
                    throw new RuntimeException(
                        message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'bool', value: $value),
                    );
                }
                return $value;
            }
        }

        // Handle scalar types
        if ($typeName === 'int') {
            if (!$this->scalars->isStrictIntValue($value)) {
                throw new RuntimeException(
                    message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'int', value: $value),
                );
            }

            return (int)$value;
        }

        if ($typeName === 'float') {
            return $this->scalars->castTextFloat(value: $value, paramPath: $paramPath);
        }

        if ($typeName === 'string') {
            if (is_array($value) || $value instanceof stdClass || is_object($value)) {
                throw new RuntimeException(
                    message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'string', value: $value),
                );
            }

            return (string)$value;
        }

        if ($typeName === 'bool') {
            return $this->scalars->castTextBool(value: $value, paramPath: $paramPath);
        }

        if ($typeName === 'array') {
            return $this->castArrayValue(
                value: $value,
                paramPath: $paramPath,
                source: $source,
                arrayItemType: $arrayItemType,
                allowsAssociativeArray: $allowsAssociativeArray,
                alsoAllowsJsonList: $alsoAllowsJsonList,
                arrayItemsNullable: $arrayItemsNullable,
                arrayItemTemporalFormat: $arrayItemTemporalFormat,
                nestedArrayItemType: $nestedArrayItemType,
                nestedArrayItemsNullable: $nestedArrayItemsNullable,
                constraints: $constraints,
                judged: $judged,
            );
        }

        return $this->castClassValue(
            value: $value,
            typeName: $typeName,
            paramPath: $paramPath,
            source: $source,
            schemaAllowsNull: $schemaAllowsNull,
            temporalFormat: $temporalFormat,
            constraints: $constraints,
            judged: $judged,
        );
    }

    /**
     * A list or a map: the container checked for its wire shape, then its items cast.
     *
     * @param array<array-key, mixed> $constraints
     * @return array<array-key, mixed>
     */
    private function castArrayValue(
        mixed $value,
        string $paramPath,
        string $source,
        ?string $arrayItemType,
        bool $allowsAssociativeArray,
        bool $alsoAllowsJsonList,
        bool $arrayItemsNullable,
        ?string $arrayItemTemporalFormat,
        ?string $nestedArrayItemType,
        bool $nestedArrayItemsNullable,
        array $constraints,
        bool $judged,
    ): array {
        if ($source === 'json') {
            $value = $this->jsonContainerAsArray(
                value: $value,
                paramPath: $paramPath,
                allowsAssociativeArray: $allowsAssociativeArray,
                alsoAllowsJsonList: $alsoAllowsJsonList,
            );
        } elseif (!is_array($value)) {
            throw new RuntimeException(
                message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'array', value: $value),
            );
        }

        if ($arrayItemType === null) {
            return $value;
        }

        return $this->castArrayItems(
            items: $value,
            arrayItemType: $arrayItemType,
            paramPath: $paramPath,
            source: $source,
            judged: $judged,
            itemsNullable: $arrayItemsNullable,
            arrayItemTemporalFormat: $arrayItemTemporalFormat,
            nestedArrayItemType: $nestedArrayItemType,
            nestedArrayItemsNullable: $nestedArrayItemsNullable,
            itemConstraints: DtoUnionSchema::containerItemConstraints($constraints),
        );
    }

    /**
     * A JSON container as a PHP array, refused where its wire shape — array or object — is not the one
     * the schema declares.
     *
     * @return array<array-key, mixed>
     */
    private function jsonContainerAsArray(
        mixed $value,
        string $paramPath,
        bool $allowsAssociativeArray,
        bool $alsoAllowsJsonList,
    ): array {
        // Remembered BEFORE the conversion: `{"0":1,"1":2}` is a JSON object and decodes to a
        // PHP list, so after `stdClassToArray()` it is indistinguishable from `[1,2]`.
        $cameInAsJsonObject = $value instanceof stdClass;

        if ($value instanceof stdClass) {
            if (!$allowsAssociativeArray) {
                throw new RuntimeException(
                    message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'array', value: 'object'),
                );
            }
            $value = $this->reader->stdClassToArray($value);
        }

        if (!is_array($value)) {
            throw new RuntimeException(
                message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'array', value: $value),
            );
        }

        if (!array_is_list($value) && !$allowsAssociativeArray) {
            throw new RuntimeException(
                message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'array', value: 'object'),
            );
        }

        // The mirror case: `type: object` means a JSON OBJECT, and a JSON array decoded into a
        // list would silently become a map keyed 0..n-1. Here — unlike after hydration — the two
        // are still distinguishable, so the wire shape is checked at the source. An empty array
        // is refused only in a body decoded here, where `{}` would have stayed a `stdClass`;
        // a pre-decoded value reports `{}` exactly that way.
        // A union naming an array branch beside the object one takes either.
        if (
            $allowsAssociativeArray
            && !$alsoAllowsJsonList
            && !$cameInAsJsonObject
            && array_is_list($value)
            && ($value !== [] || $this->jsonShapesKnown)
        ) {
            throw new RuntimeException(
                message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'object', value: 'array'),
            );
        }

        return $value;
    }

    /**
     * A value whose declared type is a class: a date, an uploaded file, an enum, a nested DTO or a
     * union interface.
     *
     * @param array<array-key, mixed> $constraints the field's constraints, which name the members of a union interface
     */
    private function castClassValue(
        mixed $value,
        string $typeName,
        string $paramPath,
        string $source,
        bool $schemaAllowsNull,
        ?string $temporalFormat,
        array $constraints,
        bool $judged,
    ): mixed {
        // Object/class kinds: resolved once per type (cached), avoiding enum_exists()/
        // class_exists() on every value. Scalars are already handled above.
        $kind = $this->metadata->resolveTypeKind($typeName);

        if ($kind === 'datetime') {
            if ($value instanceof DateTimeImmutable) {
                return $value;
            }
            if (is_string($value)) {
                return $this->scalars->parseDateTimeStrict(
                    value: $value,
                    paramPath: $paramPath,
                    temporalFormat: $temporalFormat,
                );
            }
            throw new RuntimeException(
                message: $this->scalars->finalizeParamMessage("param \"{$paramPath}\" expects a date string, got {$this->scalars->getTypeString($value)}"),
            );
        }

        if ($kind === 'file') {
            if ($value instanceof UploadedFile) {
                return $value;
            }
            throw new RuntimeException('Expected UploadedFile but got something else.');
        }

        if ($kind === 'enum') {
            return $this->scalars->castToEnum(value: $value, enumClass: $typeName, paramPath: $paramPath, source: $source);
        }

        if ($kind === 'dto') {
            return $this->castNestedDto(value: $value, typeName: $typeName, paramPath: $paramPath, source: $source, judged: $judged);
        }

        // Once the wire schema judged the body, building needs a class that HOLDS the value, and the interface
        // names every class it can be built as. The property's constraints may name fewer — a branch spelled
        // out inline there (`{type: object}`) is no member class — and `{"a": 1}` for `oneOf: [{type: object},
        // {properties: {a: {type: string}}}]` was built as the one class it does not fit.
        $union = $judged && $this->unions->unionInterfaceConstraintsOf($typeName) !== []
            ? $this->unions->unionMembersFromConstraints(typeName: $typeName, constraints: $this->unions->unionInterfaceConstraintsOf($typeName))
            : null;
        $union ??= $this->unions->unionMembersFromConstraints(typeName: $typeName, constraints: $constraints);
        if ($union !== null) {
            return $this->unionTrial()->castUnionValue(
                castValue: $this->castValue(...),
                paramName: $paramPath,
                typeNames: $union['members'],
                rawValue: $value,
                rawWasProvided: true,
                rawSource: $source,
                judged: $judged,
                arrayItemType: null,
                schemaAllowsNull: $schemaAllowsNull,
                dtoReflection: null,
                openApiFormat: null,
                allowsAssociativeArray: false,
                exactlyOne: $union['exactlyOne'],
                unionConstraints: $union['constraints'],
            );
        }

        throw new RuntimeException(
            message: "Unsupported type: {$typeName}",
        );
    }

    /**
     * A nested DTO built from a JSON object or an array of its fields, as the subtype its
     * discriminator names.
     */
    private function castNestedDto(mixed $value, string $typeName, string $paramPath, string $source, bool $judged): object
    {
        $decodedObject = $value instanceof stdClass ? $value : null;
        if ($value instanceof stdClass) {
            $value = $this->reader->stdClassToArray($value);
        } elseif (is_array($value) && ($value !== [] || ($source === 'json' && $this->jsonShapesKnown)) && array_is_list($value)) {
            // Same rule as a map: a nested object is a JSON OBJECT, and a JSON array reaching here
            // used to be deserialized as one — every key missing, so a schema with no required
            // property accepted `[1,2]` as an object. `[]` is left alone only where it may be `{}`:
            // in a pre-decoded value, not in a body decoded here — see `$jsonShapesKnown`.
            throw new RuntimeException(
                message: $this->scalars->expectsTypeMessage(paramPath: $paramPath, expectedType: 'object', value: 'array'),
            );
        }
        if (is_array($value)) {
            $targetDtoClass = $this->unions->resolveDiscriminatorTargetClass(
                baseClass: $typeName,
                value: $value,
                paramPath: $paramPath,
            ) ?? $typeName;
            // Recursively deserialize nested DTO.
            // $targetDtoClass existence already guaranteed: resolveDiscriminatorTargetClass()
            // either throws on unknown class, or returns null and we fall back to $typeName
            // (already validated by the 'dto' kind resolution above).
            /** @var class-string<object> $targetDtoClass */
            return $this->hydrateNestedObject(
                decoded: $decodedObject,
                data: $value,
                dtoClass: $targetDtoClass,
                source: $source,
                paramPath: $paramPath,
                judged: $judged,
            );
        }
        throw new RuntimeException(
            message: $this->scalars->finalizeParamMessage(
                // No class name: it is the server's vocabulary (5.3.7).
                message: "param \"{$paramPath}\": Cannot deserialize nested DTO from non-array value",
            ),
        );
    }

    /**
     * @param array<array-key, mixed> $items
     * @param array<array-key, mixed> $itemConstraints
     * @return array<array-key, mixed>
     */
    private function castArrayItems(
        array $items,
        string $arrayItemType,
        string $paramPath,
        string $source,
        bool $judged,
        bool $itemsNullable = false,
        ?string $arrayItemTemporalFormat = null,
        ?string $nestedArrayItemType = null,
        bool $nestedArrayItemsNullable = false,
        array $itemConstraints = [],
    ): array {
        $normalized = [];
        // The members' failures, each named by its own path, and cut where a refusal stops listing them.
        // Null while no member has failed.
        $verdict = null;
        $isJson = $source === 'json';
        foreach ($items as $index => $itemValue) {
            if ($isJson && self::isJsonScalarAlready($arrayItemType, $itemValue)) {
                $normalized[$index] = $itemValue;
                continue;
            }

            $itemPath = $paramPath . '.' . $index;
            try {
                $normalized[$index] = $this->castArrayItemValue(
                    itemValue: $itemValue,
                    arrayItemType: $arrayItemType,
                    itemPath: $itemPath,
                    source: $source,
                    judged: $judged,
                    itemsNullable: $itemsNullable,
                    arrayItemTemporalFormat: $arrayItemTemporalFormat,
                    nestedArrayItemType: $nestedArrayItemType,
                    nestedArrayItemsNullable: $nestedArrayItemsNullable,
                    itemConstraints: $itemConstraints,
                );
            } catch (RuntimeException $e) {
                // Line by line, and only as many as the report has room for: a member's failures
                // added as one group took the list past the limit. A full report judges no further
                // member — the value is refused either way. A regex give-up needs no stop of its own
                // here: the wire schema judged the value before it was built and stopped at it there.
                $verdict = ($verdict ?? DtoVerdict::accepted())->with(value: DtoVerdict::ofFailure(failure: $e, aborted: false), prefix: '');
                if ($verdict->full()) {
                    break;
                }
            }
        }

        if ($verdict !== null && $verdict->refuses()) {
            throw new RuntimeException(implode("\n", DtoServiceSupport::finalizeMessages($verdict->messages(), 'param "')));
        }

        return $normalized;
    }

    /**
     * Whether a decoded JSON value already IS the scalar type it is to be cast to — the one case where
     * {@see castValue()} returns it untouched. Asked first on the two hottest paths, a body field and
     * a list element, so the common value skips a fifteen-argument call to learn nothing. Anything
     * else (a null, `42.0` for an int, an int for a float, a mismatch) still takes the full cast, which
     * keeps every conversion and every message where it was.
     */
    private static function isJsonScalarAlready(string $typeName, mixed $value): bool
    {
        return match ($typeName) {
            'int' => is_int($value),
            'string' => is_string($value),
            'bool' => is_bool($value),
            // INF is a float, and not one the wire can carry back: it goes to the full cast to be refused.
            'float' => is_float($value) && is_finite($value),
            default => false,
        };
    }

    /**
     * @param array<array-key, mixed> $itemConstraints
     */
    private function castArrayItemValue(
        mixed $itemValue,
        string $arrayItemType,
        string $itemPath,
        string $source,
        bool $judged,
        bool $itemsNullable = false,
        ?string $arrayItemTemporalFormat = null,
        ?string $nestedArrayItemType = null,
        bool $nestedArrayItemsNullable = false,
        array $itemConstraints = [],
    ): mixed {
        // A null element is accepted only when the items schema declares it nullable
        // (items: {nullable: true} or type containing null); otherwise it falls through
        // to the per-kind casts, which reject it with a clear type error.
        // A `mixed` item is the empty schema `{}`, and null is one of the values it admits; the
        // constraints still judge it. Refusing it here sent `{"j": null}` back as "expects mixed".
        if ($itemValue === null && ($itemsNullable || $arrayItemType === 'mixed')) {
            return null;
        }

        // A union of classes (`Cat|Dog`): the tag the item's constraints map picks the member to build,
        // as it does for a property typed so; with no tag, each member is tried as the union says.
        if (str_contains($arrayItemType, '|')) {
            return $this->castArrayItemOfClassUnion(itemValue: $itemValue, arrayItemType: $arrayItemType, itemPath: $itemPath, source: $source, itemsNullable: $itemsNullable, itemConstraints: $itemConstraints, judged: $judged);
        }

        // Type kind resolved once per type (cached) instead of enum_exists()/class_exists()
        // per array element.
        $kind = $this->metadata->resolveTypeKind($arrayItemType);

        if (in_array($kind, ['int', 'float', 'string', 'bool', 'array', 'list', 'container', 'mixed'], true)) {
            return $this->castValue(
                value: $itemValue,
                paramName: $itemPath,
                // `list` and `container` are not PHP types: they are this method's names for the shape,
                // and the cast that follows is the `array` one either way.
                typeName: in_array($kind, ['list', 'container'], true) ? 'array' : $arrayItemType,
                allowsNull: false,
                source: $source,
                judged: $judged,
                // NOT $arrayItemType: that one names THIS item, and forwarding it would cast the
                // item's own elements to the container they sit in. What belongs here is the type the
                // nested generic was holding — the `Tag` of `array<array<Tag>>` — which the item type
                // dropped when it collapsed to a shape. Null below that hop, and the declaration says
                // `mixed` there, which stays true.
                arrayItemType: $nestedArrayItemType,
                paramPath: $itemPath,
                arrayItemsNullable: $nestedArrayItemsNullable,
                // An `array` item is the MAP form — a list of maps is `array<array<string, V>>` — and
                // JSON decodes a map to stdClass, so the item must accept one and must not be a JSON
                // array. A `list` item is the opposite: `array<array<int>>` items arrive as JSON
                // arrays, and it is `resolveTypeKind()` that tells the two apart now.
                allowsAssociativeArray: $kind === 'array' || $kind === 'container',
                // A bare `array` item names no shape, so a JSON array is as good as an object: forced
                // into the map form, `{"ka": ["blue"]}` was refused as "expects object, got array".
                alsoAllowsJsonList: $kind === 'container',
            );
        }

        if ($kind === 'file') {
            if (!$itemValue instanceof UploadedFile) {
                throw new RuntimeException(
                    message: $this->scalars->expectsTypeMessage(paramPath: $itemPath, expectedType: 'UploadedFile', value: $itemValue),
                );
            }
            return $itemValue;
        }

        if ($kind === 'enum') {
            return $this->scalars->castToEnum(value: $itemValue, enumClass: $arrayItemType, paramPath: $itemPath, source: $source);
        }

        if ($kind === 'datetime') {
            if ($itemValue instanceof DateTimeImmutable) {
                return $itemValue;
            }
            if (!is_string($itemValue)) {
                throw new RuntimeException(
                    message: $this->scalars->expectsTypeMessage(paramPath: $itemPath, expectedType: 'date string', value: $itemValue),
                );
            }
            // Array items carry the temporal format resolved from the items schema
            // (e.g. format: date → 'Y-m-d'); null means full date-time is expected.
            return $this->scalars->parseDateTimeStrict(value: $itemValue, paramPath: $itemPath, temporalFormat: $arrayItemTemporalFormat);
        }

        if ($kind === 'dto') {
            $decodedObject = $itemValue instanceof stdClass ? $itemValue : null;
            if ($itemValue instanceof stdClass) {
                $itemValue = $this->reader->stdClassToArray($itemValue);
            } elseif (is_array($itemValue) && ($itemValue !== [] || ($source === 'json' && $this->jsonShapesKnown)) && array_is_list($itemValue)) {
                // The rule the single nested DTO already follows: a JSON array is not an object. Items
                // and `deserializeValue()` took `[1,2]` as an empty DTO and dropped the numbers. `[]`
                // stays allowed where it may be `{}` — a pre-decoded value, not a body decoded here.
                throw new RuntimeException(
                    message: $this->scalars->expectsTypeMessage(paramPath: $itemPath, expectedType: 'object', value: 'array'),
                );
            }
            if (!is_array($itemValue)) {
                throw new RuntimeException(
                    message: $this->scalars->expectsTypeMessage(paramPath: $itemPath, expectedType: 'object', value: $itemValue),
                );
            }

            // resolveDiscriminatorTargetClass already uses $itemPath in its messages — don't re-wrap
            $targetClass = $this->unions->resolveDiscriminatorTargetClass(baseClass: $arrayItemType, value: $itemValue, paramPath: $itemPath, mustExtendBase: false) ?? $arrayItemType;
            if (!class_exists($targetClass)) {
                throw new RuntimeException(
                    message: "Discriminator mapping for \"{$itemPath}\" points to unknown class \"{$targetClass}\".",
                );
            }

            /** @var class-string<object> $targetClass */
            return $this->hydrateNestedObject(
                decoded: $decodedObject,
                data: $itemValue,
                dtoClass: $targetClass,
                source: $source,
                paramPath: $itemPath,
                judged: $judged,
            );
        }

        return $this->castArrayItemOfUnionInterface(itemValue: $itemValue, arrayItemType: $arrayItemType, itemPath: $itemPath, source: $source, itemConstraints: $itemConstraints, judged: $judged);
    }

    /**
     * An array item typed as a union of classes (`Cat|Dog`), built as the member the value is.
     *
     * @param array<array-key, mixed> $itemConstraints
     */
    private function castArrayItemOfClassUnion(mixed $itemValue, string $arrayItemType, string $itemPath, string $source, bool $itemsNullable, array $itemConstraints, bool $judged): mixed
    {
        $members = explode('|', $arrayItemType);

        return $this->unionTrial()->castUnionValue(
            castValue: $this->castValue(...),
            paramName: $itemPath,
            typeNames: $this->unions->discriminatedUnionMember(typeNames: $members, value: $itemValue, constraints: $itemConstraints),
            rawValue: $itemValue,
            rawWasProvided: true,
            rawSource: $source,
            judged: $judged,
            arrayItemType: null,
            schemaAllowsNull: $itemsNullable,
            dtoReflection: null,
            openApiFormat: null,
            allowsAssociativeArray: false,
            exactlyOne: $this->unions->unionMustMatchExactlyOne($itemConstraints),
            unionConstraints: $itemConstraints,
        );
    }

    /**
     * An array item typed as a union interface, built as one of the classes its constraints name; any
     * other item type is one this deserializer does not know.
     *
     * @param array<array-key, mixed> $itemConstraints
     */
    private function castArrayItemOfUnionInterface(mixed $itemValue, string $arrayItemType, string $itemPath, string $source, array $itemConstraints, bool $judged): mixed
    {
        $union = $this->unions->unionMembersFromConstraints(typeName: $arrayItemType, constraints: $itemConstraints);
        // As for a property (see `castValue()`): an item whose constraints were spelled out names no member
        // class, and the interface names the classes the item can be built as, once the body was judged.
        if ($union === null && $judged && $this->unions->unionInterfaceConstraintsOf($arrayItemType) !== []) {
            $union = $this->unions->unionMembersFromConstraints(typeName: $arrayItemType, constraints: $this->unions->unionInterfaceConstraintsOf($arrayItemType));
        }
        if ($union !== null) {
            return $this->unionTrial()->castUnionValue(
                castValue: $this->castValue(...),
                paramName: $itemPath,
                typeNames: $union['members'],
                rawValue: $itemValue,
                rawWasProvided: true,
                rawSource: $source,
                judged: $judged,
                arrayItemType: null,
                schemaAllowsNull: false,
                dtoReflection: null,
                openApiFormat: null,
                allowsAssociativeArray: false,
                exactlyOne: $union['exactlyOne'],
                unionConstraints: $union['constraints'],
            );
        }

        throw new RuntimeException(
            message: "Cannot deserialize array item at \"{$itemPath}\": unknown type \"{$arrayItemType}\".",
        );
    }

    /**
     * One nested object hydrated as `$dtoClass`, its errors reported under `$paramPath`.
     *
     * Inside a union trial the outcome — the DTO, or the refusal — is remembered for the decoded
     * object it came from, or for the position of an array, and reused when another branch above
     * asks the same question; see {@see DtoUnionTrial::hydrateOnce()}. The refusal
     * is kept WITHOUT the path, which belongs to the asker.
     *
     * @template T of object
     * @param array<string, mixed> $data
     * @param class-string<T> $dtoClass
     * @return T
     */
    private function hydrateNestedObject(
        ?stdClass $decoded,
        array $data,
        string $dtoClass,
        string $source,
        string $paramPath,
        bool $judged,
    ): object {
        if ($this->unionTrial === null || !$this->unionTrial->isOpen()) {
            try {
                return $this->deserializeFromArray(data: $data, dtoClass: $dtoClass, source: $source, judged: $judged);
            } catch (RuntimeException $e) {
                throw new RuntimeException(
                    message: $this->scalars->prependParamPath(message: $e->getMessage(), prefix: $paramPath),
                    previous: $e,
                );
            }
        }

        return $this->unionTrial()->hydrateOnce(
            decoded: $decoded,
            data: $data,
            dtoClass: $dtoClass,
            source: $source,
            paramPath: $paramPath,
            judged: $judged,
            build: $this->deserializeFromArray(...),
        );
    }

    /**
     * The generated straight-line hydrator for this class, or null when it cannot be used here.
     *
     * Null whenever anything but the body could supply a value: an uploaded file, or a
     * router-verified request attribute carrying one of the declared names. Both outrank or join
     * the body in `resolveRawRequestValue()`, and the generated method sees only the body.
     *
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed> $classMeta
     * @param array<string, mixed> $bodyData
     * @return (callable(array<int, string>): object)|null
     */
    private function resolveFastHydrator(
        ReflectionClass $reflection,
        array $classMeta,
        ?Request $request,
        array $bodyData,
        bool $judged,
    ): ?callable {
        $className = $reflection->getName();

        // Built once per class: the reflection check and the name map. Doing this per CALL was
        // measured to eat more than half the win — the point of the fast path is that nothing is
        // rediscovered on the hot path. The closure itself is NOT cached: it casts through THIS
        // deserializer and validates with THIS instance's validator, and a per-class cache would
        // hand every later instance the first one's validator. Allocating a closure is not what
        // the measurement was about.
        $meta = $classMeta['fastCast'];
        if ($meta === null) {
            return null;
        }

        /** @var array<string, true> $jsonObjectFields */
        $jsonObjectFields = [];
        $cast = $this->buildFastCast(reflection: $reflection, byName: $meta['byName'], jsonObjectFields: $jsonObjectFields, judged: $judged);

        // Anything but the body could supply a value: an uploaded file, or a router-verified
        // request attribute carrying one of the declared names. Both outrank or join the body in
        // `resolveRawRequestValue()`, and the generated method sees only the body.
        if ($request !== null) {
            if ($request->files->count() > 0) {
                return null;
            }
            foreach ($classMeta['params'] as $paramMeta) {
                if ($request->attributes->has($paramMeta['requestFieldName'])) {
                    return null;
                }
            }
        }

        // `hydrateFast()` is emitted only for eligible classes, so PHPStan cannot see it on the
        // `class-string<object>` this method holds; `buildFastCast()` has already proved the method
        // exists and is declared on this very class.
        /** @var callable(array<string, mixed>, Closure, array<int, string>): object $hydrator */
        $hydrator = [$className, 'hydrateFast'];

        return static function (array $errors) use ($hydrator, $bodyData, $cast, &$jsonObjectFields): object {
            $dto = $hydrator($bodyData, $cast, $errors);
            DtoServiceSupport::rememberJsonObjects($dto, $jsonObjectFields);

            return $dto;
        };
    }

    /**
     * The casting closure for one class, bound to THIS deserializer.
     *
     * Everything the general loop decides about one value lives here: the cast, its failure wording,
     * and the OpenAPI field constraints. The generated method never inspects a value, so the two
     * routes have nothing to disagree about.
     *
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed> $byName
     * @param array<string, true> $jsonObjectFields filled with the fields an empty JSON object went into as `[]`
     */
    private function buildFastCast(ReflectionClass $reflection, array $byName, array &$jsonObjectFields, bool $judged): Closure
    {
        return function (string $name, mixed $value, array &$errors) use ($byName, $reflection, &$jsonObjectFields, $judged): mixed {
            $paramMeta = $byName[$name];
            try {
                if (count($paramMeta['typeNames']) === 1 && self::isJsonScalarAlready($paramMeta['typeNames'][0], $value)) {
                    $cast = $value;
                } else {
                    $cast = count($paramMeta['typeNames']) === 1
                        ? $this->castValue(
                            value: $value,
                            paramName: $name,
                            typeName: $paramMeta['typeNames'][0],
                            allowsNull: $paramMeta['allowsNull'],
                            source: 'json',
                            judged: $judged,
                            arrayItemType: $paramMeta['arrayItemType'],
                            paramPath: $name,
                            schemaAllowsNull: $paramMeta['schemaAllowsNull'],
                            temporalFormat: $paramMeta['temporalFormat'],
                            openApiFormat: $paramMeta['openApiFormat'],
                            allowsAssociativeArray: $paramMeta['allowsAssociativeArray'],
                            alsoAllowsJsonList: $paramMeta['alsoAllowsJsonList'],
                            arrayItemsNullable: $paramMeta['arrayItemsNullable'],
                            arrayItemTemporalFormat: $paramMeta['arrayItemTemporalFormat'],
                            nestedArrayItemType: $paramMeta['nestedArrayItemType'],
                            nestedArrayItemsNullable: $paramMeta['nestedArrayItemsNullable'],
                            constraints: is_array($paramMeta['fieldConstraints']) ? $paramMeta['fieldConstraints'] : [],
                        )
                        : $this->unionTrial()->castUnionValue(
                            castValue: $this->castValue(...),
                            paramName: $name,
                            typeNames: $this->unions->discriminatedUnionMember(typeNames: $paramMeta['typeNames'], value: $value, constraints: $paramMeta['fieldConstraints']),
                            rawValue: $value,
                            rawWasProvided: true,
                            exactlyOne: $this->unions->unionMustMatchExactlyOne($paramMeta['fieldConstraints']),
                            unionConstraints: is_array($paramMeta['fieldConstraints']) ? $paramMeta['fieldConstraints'] : [],
                            rawSource: 'json',
                            judged: $judged,
                            arrayItemType: $paramMeta['arrayItemType'],
                            schemaAllowsNull: $paramMeta['schemaAllowsNull'],
                            dtoReflection: $reflection,
                            openApiFormat: $paramMeta['openApiFormat'],
                            allowsAssociativeArray: $paramMeta['allowsAssociativeArray'],
                            alsoAllowsJsonList: $paramMeta['alsoAllowsJsonList'],
                            arrayItemsNullable: $paramMeta['arrayItemsNullable'],
                            arrayItemTemporalFormat: $paramMeta['arrayItemTemporalFormat'],
                            nestedArrayItemType: $paramMeta['nestedArrayItemType'],
                            nestedArrayItemsNullable: $paramMeta['nestedArrayItemsNullable'],
                        );
                }
            } catch (RuntimeException $e) {
                foreach (explode("\n", $e->getMessage()) as $message) {
                    $errors[] = $message;
                }

                return null;
            }
            if ($this->isJsonObjectHeldAsList(cast: $cast, raw: $value)) {
                $jsonObjectFields[$paramMeta['name']] = true;
            }

            return $cast;
        };
    }

    /**
     * Whether a body key is claimed by one of the object's `patternProperties`.
     *
     * Uses the validator's delimiter handling so an escaped delimiter means the same thing during
     * hydration and validation. An invalid pattern matches nothing instead of raising.
     *
     * The key is typed `string|int` because that is what a decoded body hands back: a JSON key of
     * digits (`{"0":…}`) becomes an int the moment PHP holds the array, whatever the PHPDoc says.
     *
     * @param array<int, string> $patterns the raw JSON Schema patterns, undelimited
     */
    private function bodyKeyMatchesPattern(string|int $key, array $patterns): bool
    {
        $subject = (string)$key;

        foreach ($patterns as $pattern) {
            $regex = DtoSchemaKeywords::delimitPattern($pattern);
            set_error_handler(static fn(): bool => true);
            try {
                $matched = preg_match($regex, $subject) === 1;
            } finally {
                restore_error_handler();
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a JSON object went into a field as a PHP list, which reads as a JSON array from then on —
     * `{}` as `[]`, `{"0": 1}` as `[1]` — noted in {@see DtoServiceSupport::rememberJsonObjects()} so
     * that the write-back says the object again.
     */
    private function isJsonObjectHeldAsList(mixed $cast, mixed $raw): bool
    {
        return $raw instanceof stdClass && is_array($cast) && array_is_list($cast);
    }

    /**
     * An extra value whose schema is an object, as an object: a PHP array payload spells `{}` as `[]`,
     * and kept as it came, the value was written back as a JSON list.
     *
     * @param array<array-key, mixed> $schema
     */
    private function keptExtraValue(mixed $value, array $schema): mixed
    {
        $isObject = array_key_exists('x-php-dto', $schema) || ($schema['type'] ?? null) === 'object';

        return $isObject && is_array($value) && array_is_list($value) ? (object)$value : $value;
    }
}
