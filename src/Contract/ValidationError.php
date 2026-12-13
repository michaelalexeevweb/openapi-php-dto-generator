<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Contract;

/**
 * Every way a value can fail its schema, as a stable code — the case's value (`type`, `required`, …) — and
 * the sentence it is reported with by default ({@see template()}), a `sprintf()` format whose first `%s` is
 * the subject (`param "f"`, `param "f".0.g`, `body`).
 *
 * Two interpreters judge a value by a schema — `DtoValidator` in runtime mode, and the trait the framework
 * modes emit — and a client must read one message whichever of them answered. `DtoValidator` formats these
 * templates; the emitted trait cannot depend on this package, so the generator writes
 * `ValidationError::Case->template()` in the code it emits and {@see inline()} replaces each with the
 * template's text when the trait file is written. Change a sentence here and both say it.
 */
enum ValidationError: string
{
    case Type = 'type';
    case AssociativeArray = 'associative_array';
    case IntegerRange = 'integer_range';
    case FiniteNumber = 'finite_number';
    case FormatInteger = 'format_integer';
    case FormatRange = 'format_range';
    case ExclusiveMinimum = 'exclusive_minimum';
    case Minimum = 'minimum';
    case ExclusiveMaximum = 'exclusive_maximum';
    case Maximum = 'maximum';
    case MultipleOf = 'multiple_of';
    case MinLength = 'min_length';
    case MaxLength = 'max_length';
    case NotInEnum = 'not_in_enum';
    case NotConst = 'not_const';
    case NotAllowed = 'not_allowed';
    case MatchesNot = 'matches_not';
    case FalseSchema = 'false_schema';
    case ClassBranch = 'class_branch';
    case Binary = 'binary';
    case SeveralOneOfBranches = 'several_one_of_branches';
    case NoBranch = 'no_branch';
    case NoBranchExpected = 'no_branch_expected';
    case DiscriminatorValue = 'discriminator_value';
    case DiscriminatorClass = 'discriminator_class';
    case NotAnObject = 'not_an_object';
    case Pattern = 'pattern';
    case InvalidPattern = 'invalid_pattern';
    case InvalidUtf8 = 'invalid_utf8';
    case Format = 'format';
    case ContentEncoding = 'content_encoding';
    case ContentMediaType = 'content_media_type';
    case MinProperties = 'min_properties';
    case MaxProperties = 'max_properties';
    case Required = 'required';
    case DependentRequired = 'dependent_required';
    case NotNull = 'not_null';
    case AdditionalProperty = 'additional_property';
    case UnevaluatedProperty = 'unevaluated_property';
    case MinItems = 'min_items';
    case MaxItems = 'max_items';
    case UniqueItems = 'unique_items';
    case MinContains = 'min_contains';
    case MaxContains = 'max_contains';
    case UnevaluatedItem = 'unevaluated_item';
    case EqualityLimit = 'equality_limit';
    case NotChecked = 'not_checked';
    case KeyNotChecked = 'key_not_checked';
    case Unreadable = 'unreadable';

    /**
     * The sentence this failure is reported with: a `sprintf()` format, the subject first.
     */
    public function template(): string
    {
        return match ($this) {
            self::Type => '%s must be of type %s',
            self::AssociativeArray => '%s must be a JSON array (list with sequential keys), got an associative array',
            self::IntegerRange => '%s must be within integer range (%s to %s), got %s',
            self::FiniteNumber => '%s must be a finite number',
            self::FormatInteger => '%s must be an integer (%s)',
            self::FormatRange => '%s must be within %s range (%s to %s)',
            self::ExclusiveMinimum => '%s must be greater than %s',
            self::Minimum => '%s must be greater than or equal to %s',
            self::ExclusiveMaximum => '%s must be less than %s',
            self::Maximum => '%s must be less than or equal to %s',
            self::MultipleOf => '%s must be a multiple of %s',
            self::MinLength => '%s length must be at least %s characters',
            self::MaxLength => '%s length must be at most %s characters',
            self::NotInEnum => '%s must be one of: %s',
            self::NotConst => '%s must equal %s',
            self::NotAllowed => '%s is not allowed by the schema',
            self::MatchesNot => "%s must not match the 'not' schema",
            self::FalseSchema => '%s must not be present',
            self::ClassBranch => '%s must be %s',
            self::Binary => '%s expects binary data, got %s',
            self::SeveralOneOfBranches => '%s matches more than one allowed oneOf branch',
            self::NoBranch => '%s does not match any %s branch',
            self::NoBranchExpected => '%s does not match any %s branch (expected %s, got %s)',
            self::DiscriminatorValue => '%s discriminator %s must be one of: %s',
            self::DiscriminatorClass => '%s discriminator %s must match concrete class',
            self::NotAnObject => '%s must be an object',
            self::Pattern => '%s must match pattern %s',
            self::InvalidPattern => '%s has invalid regex pattern in schema: %s',
            self::InvalidUtf8 => '%s contains invalid UTF-8 characters',
            self::Format => '%s must match format %s',
            self::ContentEncoding => '%s is not valid %s-encoded content',
            self::ContentMediaType => '%s is not valid %s content',
            self::MinProperties => '%s must have at least %s %s',
            self::MaxProperties => '%s must have at most %s %s',
            self::Required => '%s is required',
            self::DependentRequired => '%s is required when %s is present',
            self::NotNull => '%s must not be null',
            self::AdditionalProperty => '%s has additional property "%s" which is not allowed',
            self::UnevaluatedProperty => '%s has unevaluated property "%s" which is not allowed',
            self::MinItems => '%s must contain at least %s items',
            self::MaxItems => '%s must contain at most %s items',
            self::UniqueItems => '%s must contain unique items',
            self::MinContains => "%s must contain at least %s item(s) matching the 'contains' schema",
            self::MaxContains => "%s must contain at most %s item(s) matching the 'contains' schema",
            self::UnevaluatedItem => '%s has an unevaluated item at index %s which is not allowed',
            self::EqualityLimit => '%s: JSON equality traversal exceeds its limits',
            self::NotChecked => '%s could not be checked: %s %s',
            self::KeyNotChecked => '%s key "%s" could not be checked: %s %s',
            // A value its parameter style or its encoding could not decode: the sentence says why, whole.
            self::Unreadable => '%2$s',
        };
    }

    /**
     * `ValidationError::Case->template()` in emitted PHP, qualified or not, each replaced by the template's text as a
     * single-quoted literal — what the trait the framework modes emit says, word for word, with no
     * dependency on this package. A name that is no case is left alone, so a typo fails where the trait is
     * loaded.
     */
    public static function inline(string $php): string
    {
        return (string)preg_replace_callback(
            pattern: '/(?:\\\?(?:[A-Za-z_][A-Za-z0-9_]*\\\)+)?\bValidationError::([A-Z][A-Za-z0-9]*)->template\(\)/',
            callback: static function (array $match): string {
                foreach (self::cases() as $case) {
                    if ($case->name === $match[1]) {
                        return var_export($case->template(), true);
                    }
                }

                return $match[0];
            },
            subject: $php,
        );
    }
}
