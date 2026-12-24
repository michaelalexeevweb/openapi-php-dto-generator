<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use Throwable;

/**
 * The shape every refusal's violations keep (`tests/Runtime/ViolationShapeInvariantTest` on a fixed list),
 * asked of every refusal a soak meets on its way, at no cost of its own: one violation per line of the message,
 * each a known code, a subject that is a path (`param "f".0`, `body.a`) and never a sentence, a `message()` that
 * is the line it stands beside — less the `Element <n>: ` / `Line <n>: ` / `Record <n>: ` a list or a stream
 * names its member with — and `not_allowed` only where some schema of the document is `false` (`not: {}`).
 *
 * 5.4 refused a scalar element its cast could not read with the whole lowercased line as the subject of a
 * `not_allowed` failure; none of the soaks looked at the violations, so none saw it.
 */
final class ViolationShape
{
    /**
     * A path — `param "f".0.a`, `field "x"`, `body.a` — and, for a `propertyNames` failure, the key it names after
     * it (`param "f" key "x1"`): the subject there is the key, not the value under it.
     */
    public const string SUBJECT_PATTERN = '/^(?:(?:param|field) "(?:[^"\\\]|\\\.)*"|body)(?:\.(?:"(?:[^"\\\]|\\\.)*"|[^\s."]+))*(?: key "(?:[^"\\\]|\\\.)*")?$/';

    /** @var array<string, true> the namespaces one of whose classes' schemas holds a `false` schema */
    private static array $namespacesHoldingFalse = [];

    /**
     * What is wrong with the violations of this refusal, one line each — none for a refusal that is no
     * `ValidationFailedException` (a body that is no JSON) or whose violations are well-formed.
     *
     * @param bool|null $schemaHoldsFalse whether the schema judged holds a `false` somewhere; null: read it from
     *        the generated classes of `$class`'s namespace
     * @return list<string>
     */
    public static function problems(Throwable $refusal, ?string $class = null, ?bool $schemaHoldsFalse = null): array
    {
        if (!$refusal instanceof ValidationFailedException) {
            return [];
        }
        $lines = explode("\n", $refusal->getMessage());
        $violations = $refusal->violations();
        $problems = [];
        if (count($lines) !== count($violations)) {
            $problems[] = sprintf('%d message lines, %d violations: %s', count($lines), count($violations), self::clip($refusal->getMessage()));
        }
        foreach ($violations as $index => $violation) {
            $line = $lines[$index] ?? '';
            if (!in_array($violation->error, ValidationError::cases(), true)) {
                $problems[] = sprintf('an unknown code — %s', self::clip($line));
            }
            if (preg_match(self::SUBJECT_PATTERN, $violation->subject) !== 1) {
                $problems[] = sprintf('subject %s is no path — %s', json_encode($violation->subject), self::clip($line));
            }
            $said = (string)preg_replace('/^(?:Element|Line|Record) \d+: /', '', $line);
            if (self::comparable($said) !== self::comparable($violation->message())) {
                $problems[] = sprintf('message() %s beside the line %s', json_encode($violation->message()), json_encode($line));
            }
            if ($violation->error === ValidationError::NotAllowed && !($schemaHoldsFalse ?? self::namespaceHoldsFalse($class))) {
                $problems[] = sprintf('not_allowed where no schema is false — %s', self::clip($line));
            }
        }

        return $problems;
    }

    /**
     * Whether a schema holds a `false` subschema — what a `not_allowed` stands for: spelled `false` (also as a
     * member, `allOf: [false]`), or as a `not` of the schema that takes everything, `not: {}` or `not: true`
     * (the runtime reads `true` as `{}`, and `not` of it is the refusal `false` is). A `not` of anything else,
     * an annotation-only schema included, is `matches_not`.
     */
    public static function holdsFalse(mixed $schema): bool
    {
        $encoded = (string)json_encode($schema);
        if (str_contains($encoded, 'false') || str_contains($encoded, '"not":{}') || str_contains($encoded, '"not":[]')) {
            return true;
        }

        return self::holdsNotTrue($schema);
    }

    private static function holdsNotTrue(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (array_key_exists('not', $node) && ($node['not'] === true || $node['not'] === [])) {
            return true;
        }
        foreach ($node as $child) {
            if (self::holdsNotTrue($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a class loaded from that namespace holds a `false` schema. A class is loaded when first used, so
     * only a yes is kept: a later refusal may come from a class not loaded yet.
     */
    private static function namespaceHoldsFalse(?string $class): bool
    {
        if ($class === null) {
            return true;
        }
        $namespace = substr($class, 0, (int)strrpos($class, '\\'));
        if (self::$namespacesHoldingFalse[$namespace] ?? false) {
            return true;
        }
        foreach (get_declared_classes() as $declared) {
            if (str_starts_with($declared, $namespace . '\\') && method_exists($declared, 'getOpenApiSchema') && self::holdsFalse($declared::getOpenApiSchema())) {
                self::$namespacesHoldingFalse[$namespace] = true;

                return true;
            }
        }

        return false;
    }

    /** A sentence without its full stop and with its first letter as the template writes it. */
    private static function comparable(string $sentence): string
    {
        return lcfirst((string)preg_replace('/\.$/', '', $sentence));
    }

    private static function clip(string $text): string
    {
        return mb_substr($text, 0, 200);
    }
}
