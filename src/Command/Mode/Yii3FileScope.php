<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use Closure;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;

/**
 * The yii3 file being rendered, as `Yii3Emitter` and its helpers spell framework classes into it: the
 * namespace it lives in (a document class of the same short name forces the fully qualified spelling),
 * the class whose rules it writes, and whether every framework class is spelled out (while a trait is
 * rendered, whose bytes may not depend on the document's class names).
 *
 * The one piece of mutable state the yii3 helpers share. Set by `Yii3Emitter` (`enterClass()`) and
 * `Yii3Traits` (`fullyQualified()`), read by the rest; it asks nothing back. Made with the emitter.
 *
 * @internal
 */
final class Yii3FileScope
{
    /** Rules that live under `Rule\Date\`, not directly under `Rule\`. */
    public const array DATE_NAMESPACE_RULES = ['Date', 'DateTime', 'Time'];

    /**
     * The framework classes this mode's emitted code names, by the short name it uses for them.
     *
     * A document may call a schema `Result`, `Data`, `Query` or `Nested` — ordinary words for an API —
     * and the emitted file would then carry `use Yiisoft\Validator\Result;` beside `class Result`,
     * which does not load at all, or let the import shadow the document's class in a sibling file.
     * {@see PhpEmission::libraryClassRef()}
     */
    public const array LIBRARY_CLASSES = [
        'AbstractInput' => 'Yiisoft\Input\Http\AbstractInput',
        'BackedEnum' => 'BackedEnum',
        'Callback' => 'Yiisoft\Validator\Rule\Callback',
        'Collection' => 'Yiisoft\Hydrator\Attribute\Parameter\Collection',
        'Data' => 'Yiisoft\Hydrator\Attribute\Parameter\Data',
        'DataSetInterface' => 'Yiisoft\Validator\DataSetInterface',
        'DateTimeImmutable' => 'DateTimeImmutable',
        'DateTimeInterface' => 'DateTimeInterface',
        'JsonSerializable' => 'JsonSerializable',
        'ObjectParser' => 'Yiisoft\Validator\Helper\ObjectParser',
        'Query' => 'Yiisoft\Input\Http\Attribute\Parameter\Query',
        'ReflectionProperty' => 'ReflectionProperty',
        'Request' => 'Yiisoft\Input\Http\Attribute\Parameter\Request',
        'Result' => 'Yiisoft\Validator\Result',
        'RulesProviderInterface' => 'Yiisoft\Validator\RulesProviderInterface',
        'ToArrayOfStrings' => 'Yiisoft\Hydrator\Attribute\Parameter\ToArrayOfStrings',
        'ToDateTime' => 'Yiisoft\Hydrator\Attribute\Parameter\ToDateTime',
        'UploadedFileInterface' => 'Psr\Http\Message\UploadedFileInterface',
        'UploadedFiles' => 'Yiisoft\Input\Http\Attribute\Parameter\UploadedFiles',
        'Validate' => 'Yiisoft\Hydrator\Validator\Attribute\Validate',
        'ValidationContext' => 'Yiisoft\Validator\ValidationContext',
        'WhenEmpty' => 'Yiisoft\Validator\EmptyCondition\WhenEmpty',
        'WhenNull' => 'Yiisoft\Validator\EmptyCondition\WhenNull',
    ];

    /**
     * The namespace the yii3 file being rendered lives in, for {@see lib()}.
     *
     * State rather than a parameter because the library short names it answers about are named in a
     * dozen places across the yii3 renderer, several of them deep inside string builders that have no
     * business carrying a namespace through.
     *
     * THE INVARIANT: `Yii3Emitter::renderYii3DtoClass()` sets it (`enterClass()`) before anything reads
     * it, and every caller of `lib()` is reached from there. An empty value therefore means "not
     * rendering", and `namespaceDeclaresClass()` answers false for it — the short name is used, which is
     * the correct answer for a document that declares no colliding schema. Whoever calls `lib()` from a
     * new entry point must set this first, or the collision check silently stops finding collisions.
     */
    private string $renderNamespace = '';

    /**
     * The class whose properties are being rendered: whether its values arrive as JSON decides between
     * the strict and the text reading of a scalar, see `Yii3NativeRules::readsJsonScalars()`.
     */
    private string $rulesOwner = '';

    /**
     * Set while a trait is rendered: its bytes may not depend on the document's class names, so every
     * library class is spelled out and left to the trait file's own imports.
     */
    private bool $libFullyQualified = false;

    public function __construct(
        private readonly PhpEmission $emission,
    ) {
    }

    /** Enters the class `renderYii3DtoClass()` renders: the namespace its file lives in, and the class itself. */
    public function enterClass(string $namespace, string $owner): void
    {
        $this->renderNamespace = $namespace;
        $this->rulesOwner = $owner;
    }

    public function renderNamespace(): string
    {
        return $this->renderNamespace;
    }

    public function rulesOwner(): string
    {
        return $this->rulesOwner;
    }

    /**
     * Renders with every library class spelled fully qualified, as a trait must be.
     *
     * @param Closure(): string $render
     */
    public function fullyQualified(Closure $render): string
    {
        $this->libFullyQualified = true;
        try {
            return $render();
        } finally {
            $this->libFullyQualified = false;
        }
    }

    /**
     * How the file being rendered must spell a framework class: its short name, or fully qualified
     * when the document owns that name.
     *
     * Answers for every name in {@see LIBRARY_CLASSES}, and for a `Yiisoft\Validator\Rule\*`
     * rule, whose short name is the attribute the emitted code writes.
     */
    public function lib(string $shortName, ?string $fqcn = null): string
    {
        $fqcn ??= self::LIBRARY_CLASSES[$shortName] ?? $shortName;

        return $this->libFullyQualified || $this->emission->namespaceDeclaresClass($shortName, $this->renderNamespace)
            ? '\\' . $fqcn
            : $shortName;
    }

    public function ruleClass(string $rule): string
    {
        return in_array($rule, self::DATE_NAMESPACE_RULES, true)
            ? 'Yiisoft\Validator\Rule\Date\\' . $rule
            : 'Yiisoft\Validator\Rule\\' . $rule;
    }
}
