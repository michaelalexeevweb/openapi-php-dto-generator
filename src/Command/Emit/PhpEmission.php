<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Rendering\GlobalFunctionImports;
use OpenapiPhpDtoGenerator\Command\Rendering\QualifiedNameImports;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Target\Emission\Syntax;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * How generated PHP is written, for one run: the Twig environment and its filters, the file pass every
 * rendered template goes through (blank lines, imports), string and number literals, docblock text,
 * whether a library class may be named by its short name in a namespace of the run, and how a type or
 * class name is spelled from a namespace (with the imports it needs).
 *
 * Made per run with the run's config, state and placement (`DtoGenerator::beginRun()`), so its Twig
 * filters close over this run's target and nothing else.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class PhpEmission
{
    /** @var array<string, list<string>> lowercased short name => the generated names spelled so */
    private array $foldedClassNames = [];

    private int $foldedClassNameCount = -1;

    private ?Environment $twig = null;

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly SchemaRegistryView $view,
        private readonly SchemaPlacement $placement,
    ) {
    }

    /**
     * The last segment of a class name, which is how an emitted file spells a class it has imported.
     */
    public static function shortClassName(string $type): string
    {
        $parts = explode('\\', $type);

        return end($parts);
    }

    /**
     * The single-quoted PHP literal for a value, quotes included — the ONE spelling every renderer and
     * every template goes through (templates via the `php_string` Twig filter).
     *
     * It is one function because it was three, and they disagreed: the Laravel helper escaped every
     * backslash, the yii3 renderer escaped only the quote in one place and both in another, and four
     * literals escaped nothing at all. A schema property named `it's` then produced a file that did not
     * parse — in runtime and yii3 modes.
     */
    public function phpStringLiteral(string $value): string
    {
        return "'" . self::escapeSingleQuoted($value) . "'";
    }

    /**
     * Escapes a string for a single-quoted PHP literal using the minimal form: in single quotes
     * only `\` and `'` are special, and a backslash is literal unless it precedes another
     * backslash or a quote (or terminates the string). Emitting `\\` for every backslash is valid
     * but php-cs-fixer's string_implicit_backslashes rule strips the redundant ones — producing
     * this minimal form up front keeps generated code a fixed point of that rule.
     */
    public static function escapeSingleQuoted(string $value): string
    {
        $result = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($char === "'") {
                $result .= "\\'";
            } elseif ($char === '\\') {
                $next = $i + 1 < $length ? $value[$i + 1] : '';
                $result .= ($next === '\\' || $next === "'" || $next === '') ? '\\\\' : '\\';
            } else {
                $result .= $char;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function renderPhpTemplate(string $templateName, array $context): string
    {
        $content = $this->renderTwig($templateName, $context);
        // Every class generated into the file's namespace owns its short name there, whether this file
        // mentions it or not: no import may take it, or a sibling's class is shadowed by a library one.
        $namespace = preg_match('/^namespace ([\w\\\]+);$/m', $content, $declared) === 1 ? $declared[1] : '';

        return GlobalFunctionImports::apply(
            php: QualifiedNameImports::apply(
                php: self::normalizeEmittedBlankLines(rtrim($content) . "\n"),
                reservedShortNames: $this->generatedClassNamesIn($namespace),
            ),
        );
    }

    /**
     * The two blank-line rules every emitted file obeys, applied once instead of per template.
     *
     * A conditional block that emits nothing still leaves its separator behind, and the templates have
     * enough of those that chasing the whitespace tag by tag is how one gets fixed and the next four
     * appear. Only whitespace tokens outside literals and comments are rewritten:
     *
     *   - never two blank lines in a row;
     *   - never a blank line right before a closing brace.
     *
     * They are exactly what `EmittedCodeSpacingTest` checks, so a template can be edited without also
     * having to reason about which of its neighbours happened to be skipped.
     */
    public static function normalizeEmittedBlankLines(string $php): string
    {
        $tokens = token_get_all($php);
        $result = '';
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                $result .= $token;
                continue;
            }
            $text = $token[1];
            if ($token[0] === T_WHITESPACE) {
                $text = (string)preg_replace("/\n{3,}/", "\n\n", $text);
                if (($tokens[$index + 1] ?? null) === '}') {
                    $text = (string)preg_replace("/\n[ \t]*\n([ \t]*)$/", "\n$1", $text);
                }
            }
            $result .= $text;
        }

        return $result;
    }

    /**
     * Document text as it may stand on one docblock line. Descriptions were folded onto one line where
     * they were read; `format`, `pattern`, a wire name were not, and a line break in them started a new
     * docblock line — one that begins with `@` is a TAG to every static analyser, so a `format` of
     * `x\n * @var \Other` rewrote the type a reviewer saw. Folding here, in the one filter every
     * docblock interpolation goes through, covers the text no reader thought of. Only the breaks are
     * folded: a run of spaces inside a pattern is part of what it says.
     */
    private function docBlockText(string $value): string
    {
        // `\R` under `/u` is every line break a phpDoc parser may split on, U+2028 and U+2029 included.
        // Text that is not UTF-8 has no such characters, and the byte-wise breaks are folded instead.
        $folded = preg_replace('/[ \t]*\R[ \t]*/u', ' ', $value)
            ?? str_replace(["\r\n", "\r", "\n", "\v", "\f"], ' ', $value);

        return str_replace('*/', '* /', $folded);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function renderTwig(string $templateName, array $context): string
    {
        return $this->getTwig()->render($templateName, $context);
    }

    private function getTwig(): Environment
    {
        if ($this->twig instanceof Environment) {
            return $this->twig;
        }

        $loader = new FilesystemLoader(__DIR__ . '/../../../templates');
        $this->twig = new Environment(loader: $loader, options: [
            'strict_variables' => true,
            'autoescape' => false,
            'cache' => false,
            'trim_blocks' => true,
            'lstrip_blocks' => true,
        ]);

        // A template writes `'{{ name|php_string }}'` and gets the SAME escaping the renderers use.
        // Before this each template spelled the rule itself — `|replace({'\\':'\\\\','\'':'\\\''})` in about
        // thirty places, only the quote half in the yii3 one, and nothing at all in four literals —
        // so a property named `it's` produced a file that did not parse in runtime and yii3 modes.
        // One filter is the only way the answer cannot differ between two templates.
        $this->twig->addFilter(new TwigFilter(
            name: 'php_string',
            callable: fn(string $value): string => self::escapeSingleQuoted($value),
        ));

        $this->twig->addFilter(new TwigFilter(
            name: 'php_doc',
            callable: fn(string $value): string => $this->docBlockText($value),
        ));

        // The emitted syntax is the run's target's: `syntax('arrayPredicates')` asks the profile's slot by
        // name, and `|chainable_new` spells an instantiation a member is read off — `(new Foo($x))`, or
        // `new Foo($x)` where the target has PHP 8.4. Read at render time, so every run gets its own.
        $this->twig->addFunction(new TwigFunction(
            name: 'syntax',
            callable: fn(string $feature): bool => $this->config->emitterProfile->syntax->uses($feature),
        ));

        // The attribute line above a method that returns a changed copy: `#[\NoDiscard]` where the target
        // has PHP 8.5, otherwise nothing.
        $this->twig->addFunction(new TwigFunction(
            name: 'copy_result_attribute',
            callable: fn(): string => $this->config->emitterProfile->copyResult->attribute(),
        ));

        $this->twig->addFilter(new TwigFilter(
            name: 'chainable_new',
            callable: fn(string $instantiation): string => $this->config->emitterProfile->syntax->uses(Syntax::NEW_WITHOUT_PARENTHESES)
                ? $instantiation
                : '(' . $instantiation . ')',
        ));

        return $this->twig;
    }

    /**
     * @param array<int, string> $useStatements collects the import when one is safe to add
     *
     * @return string the short name, or the fully qualified name when the document owns that name
     */
    public function libraryClassRef(string $fqcn, string $namespace, array &$useStatements): string
    {
        $shortName = self::shortClassName($fqcn);
        if ($this->namespaceDeclaresClass($shortName, $namespace)) {
            return '\\' . $fqcn;
        }

        $useStatements[] = $fqcn;

        return $shortName;
    }

    /**
     * The import half of {@see libraryClassRef()}, for a class a TEMPLATE names in full: the import is
     * written when no class of the document owns the short name, and the rendered file's import pass
     * then shortens the full name to it. Otherwise that pass gives the class an alias of its own.
     *
     * Not left to that pass alone: a docblock mentioning the short name — "This FormRequest is
     * auto-generated" — counts as a use of it there, and would cost the class an alias it does not need.
     *
     * @param array<int, string> $useStatements
     */
    public function importLibraryClass(string $fqcn, string $namespace, array &$useStatements): void
    {
        if (!$this->namespaceDeclaresClass(self::shortClassName($fqcn), $namespace)) {
            $useStatements[] = $fqcn;
        }
    }

    /**
     * Whether a class the generator itself emits into this namespace already owns that name.
     *
     * Compared the way PHP compares class names, ignoring case: the document's `stdClass` is generated
     * as `StdClass`, and `use stdClass;` beside `class StdClass` is the same fatal as an exact match.
     */
    public function namespaceDeclaresClass(string $shortName, string $namespace): bool
    {
        // Keyed by lowercased short name: a lookup, not a scan of every class per reference.
        foreach ($this->generatedClassNamesByFoldedName()[strtolower($shortName)] ?? [] as $declared) {
            if (array_key_exists($declared, $this->view->dtoSchemas()) && ($this->view->schemaNamespaces()[$declared] ?? $this->view->baseNamespace()) === $namespace) {
                return true;
            }
            if (array_key_exists($declared, $this->view->enumSchemas()) && ($this->view->enumNamespaces()[$declared] ?? $this->view->baseNamespace()) === $namespace) {
                return true;
            }
        }

        return false;
    }

    /**
     * The generated classes and enums that live in `$namespace`, by the name their file declares.
     *
     * @return list<string>
     */
    public function generatedClassNamesIn(string $namespace): array
    {
        $names = [];
        foreach ($this->generatedClassNamesByFoldedName() as $folded => $spellings) {
            if ($this->namespaceDeclaresClass($folded, $namespace)) {
                $names[] = $spellings[0];
            }
        }

        return $names;
    }

    /**
     * Every generated class and enum name, grouped by its lowercased spelling.
     *
     * Rebuilt when the number of known classes changes: the generator only ever adds to
     * `$dtoSchemas` and `$enumSchemas` within a run, and a new run starts with a new emission, so the index
     * starts over with them.
     *
     * @return array<string, list<string>>
     */
    private function generatedClassNamesByFoldedName(): array
    {
        $known = count($this->view->dtoSchemas()) + count($this->view->enumSchemas());
        if ($known !== $this->foldedClassNameCount) {
            $this->foldedClassNames = [];
            foreach ([...array_keys($this->view->dtoSchemas()), ...array_keys($this->view->enumSchemas())] as $name) {
                $this->foldedClassNames[strtolower($name)][] = $name;
            }
            $this->foldedClassNameCount = $known;
        }

        return $this->foldedClassNames;
    }

    /** The Twig environment, if a template was rendered this run. */
    public function builtTwig(): ?Environment
    {
        return $this->twig;
    }

    public static function numericLiteral(int|float $value): string
    {
        // The smallest integer has no literal: `-9223372036854775808` is unary minus on a number one
        // past PHP_INT_MAX, which PHP has already read as a float. Emitted bare, it was a float default
        // on an `int` parameter — a fatal on load — and an int-backed enum case that never resolved.
        if ($value === PHP_INT_MIN) {
            return '(-' . PHP_INT_MAX . ' - 1)';
        }

        if (is_int($value)) {
            return (string)$value;
        }

        $rendered = json_encode($value);

        return is_string($rendered) ? $rendered : (string)$value;
    }

    /**
     * @param array<int, string> $imports
     */
    public function appendImportForClass(
        array &$imports,
        string $className,
        string $currentNamespace,
        string $currentClassName,
    ): void {
        $typeNamespace = $this->placement->getClassNamespace($className);
        if ($typeNamespace === null || $typeNamespace === '' || $typeNamespace === $currentNamespace || $className === $currentClassName) {
            return;
        }

        $imports[] = $typeNamespace . '\\' . $className;
    }

    /**
     * @param array<int, SchemaProperty> $properties
     * @param array<string> $unionTypes
     * @param array{propertyName: string, mapping: array<array-key, string>}|null $discriminator
     * @return array<int, string>
     */
    public function collectGeneratedClassImports(
        string $namespace,
        string $className,
        array $properties,
        ?string $extends,
        array $unionTypes,
        ?array $discriminator,
    ): array {
        $imports = [];

        if ($extends !== null) {
            $this->appendImportForClass(
                imports: $imports,
                className: $extends,
                currentNamespace: $namespace,
                currentClassName: $className,
            );
        }

        foreach ($unionTypes as $unionType) {
            $this->appendImportForClass(
                imports: $imports,
                className: $unionType,
                currentNamespace: $namespace,
                currentClassName: $className,
            );
        }

        // The union interfaces this class implements (a member) or extends (a nested union interface):
        // a member a referenced document's run writes into another namespace names an interface of
        // THIS run's namespace, and without the import `implements Shape` resolved next to the member.
        foreach ($this->view->unionInterfacesByClass()[$className] ?? [] as $unionInterface) {
            $this->appendImportForClass(
                imports: $imports,
                className: $unionInterface,
                currentNamespace: $namespace,
                currentClassName: $className,
            );
        }

        foreach ($properties as $property) {
            foreach ($this->extractReferencedClassNamesFromType($property['type']) as $typeClass) {
                $this->appendImportForClass(
                    imports: $imports,
                    className: $typeClass,
                    currentNamespace: $namespace,
                    currentClassName: $className,
                );
            }
        }

        if ($discriminator !== null) {
            foreach ($discriminator['mapping'] as $targetClass) {
                $this->appendImportForClass(
                    imports: $imports,
                    className: $targetClass,
                    currentNamespace: $namespace,
                    currentClassName: $className,
                );
            }
        }

        sort($imports);

        return array_values(array_unique($imports));
    }

    /**
     * The generated classes — DTOs and enums — a property type names at any depth. What a mode's import
     * collector has to `use` beyond the property's own class and item class: the value class of a map of
     * maps (`array<string, array<string, Tile>>`) is neither, and from another namespace it went
     * unimported in every mode.
     *
     * @return array<int, string>
     */
    public function generatedClassesNamedByType(string $type): array
    {
        return array_values(array_filter(
            array: $this->extractReferencedClassNamesFromType($type),
            callback: fn(string $class): bool => array_key_exists($class, $this->view->dtoSchemas())
                || array_key_exists($class, $this->view->enumSchemas()),
        ));
    }

    /**
     * Every class a property type names, however deep: `?Tile`, `Tile|Shade`, `array<string, Tile>`,
     * `array<string, array<string, Tile>>`, `array<array<Tile>>`.
     *
     * It used to strip `array<`, `>` and `?` and split on `|`, which left `string, Tile` for a map — no
     * class at all — and `string, string, Tile` for a map of maps. A map of maps whose values are a class
     * from ANOTHER namespace therefore got no `use`: the docblock and the hydration code named `Tile`, and
     * PHP resolved it in the current namespace. A map of one level only escaped because the item type is
     * imported on another path. Reading the type as identifiers covers every nesting at once.
     *
     * @return array<int, string>
     */
    private function extractReferencedClassNamesFromType(string $type): array
    {
        preg_match_all('/[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*/', $type, $identifiers);
        $result = [];

        $notGenerated = ['int', 'float', 'string', 'bool', 'array', 'mixed', 'null', 'DateTimeImmutable', 'UploadedFile'];
        foreach ($identifiers[0] as $identifier) {
            if (in_array($identifier, $notGenerated, true)) {
                continue;
            }

            $result[] = $identifier;
        }

        return array_values(array_unique($result));
    }

    public function formatClassNameForNamespace(string $className, string $currentNamespace): string
    {
        $typeNamespace = $this->placement->getClassNamespace($className);

        return ($typeNamespace === null || $typeNamespace === '' || $typeNamespace === $currentNamespace)
            ? $className
            : $className;
    }

    public function formatPhpTypeForNamespace(string $type, string $currentNamespace): string
    {
        $splitResult = preg_split('/\|/', $type);
        $parts = $splitResult !== false ? $splitResult : [];
        $formatted = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if (
                $part === '' || in_array(
                    needle: $part,
                    haystack: ['int', 'float', 'string', 'bool', 'array', 'mixed', 'null', 'DateTimeImmutable', 'UploadedFile'],
                    strict: true,
                )
            ) {
                $formatted[] = $part;
                continue;
            }

            $formatted[] = $this->formatClassNameForNamespace($part, $currentNamespace);
        }

        return implode('|', $formatted);
    }

    public function formatDocblockTypeForNamespace(string $type, string $currentNamespace): string
    {
        if (str_starts_with($type, 'array<') && str_ends_with($type, '>')) {
            $inner = substr($type, 6, -1);
            return 'array<' . $this->formatPhpTypeForNamespace($inner, $currentNamespace) . '>';
        }

        return $this->formatPhpTypeForNamespace($type, $currentNamespace);
    }

    /**
     * @param array<int, SchemaProperty> $properties
     */
    public function needsDateTimeImmutableImport(array $properties): bool
    {
        foreach ($properties as $property) {
            $type = $property['type'];
            if ($type === 'DateTimeImmutable' || str_contains($type, 'DateTimeImmutable')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, SchemaProperty> $properties
     */
    public function needsUploadedFileImport(array $properties): bool
    {
        foreach ($properties as $property) {
            $type = $property['type'];
            if ($type === 'UploadedFile' || str_contains($type, 'UploadedFile')) {
                return true;
            }
        }

        return false;
    }
}
