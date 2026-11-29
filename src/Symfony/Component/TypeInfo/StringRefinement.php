<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo;

/**
 * A PHPStan string pseudo-type, such as "non-empty-string" or "class-string".
 *
 * @author Martin Rademacher <mano@radebatz.net>
 */
enum StringRefinement: string
{
    case NonEmptyString = 'non-empty-string';
    case NonFalsyString = 'non-falsy-string';
    case TruthyString = 'truthy-string';
    case NumericString = 'numeric-string';
    case DecimalIntString = 'decimal-int-string';
    case NonDecimalIntString = 'non-decimal-int-string';
    case LowercaseString = 'lowercase-string';
    case NonEmptyLowercaseString = 'non-empty-lowercase-string';
    case UppercaseString = 'uppercase-string';
    case NonEmptyUppercaseString = 'non-empty-uppercase-string';
    case CallableString = 'callable-string';
    case ClassString = 'class-string';
    case InterfaceString = 'interface-string';
    case TraitString = 'trait-string';
    case EnumString = 'enum-string';
    case LiteralString = 'literal-string';
    case NonEmptyLiteralString = 'non-empty-literal-string';
    case HtmlEscapedString = 'html-escaped-string';

    /**
     * Pseudo-types that cannot be checked at runtime, such as "literal-string", accept any string.
     */
    public function accepts(string $value): bool
    {
        return match ($this) {
            self::NonEmptyString => '' !== $value,
            self::NonFalsyString, self::TruthyString => '' !== $value && '0' !== $value,
            self::NumericString => is_numeric($value),
            self::DecimalIntString => self::isDecimalInt($value),
            self::NonDecimalIntString => !self::isDecimalInt($value),
            self::LowercaseString => strtolower($value) === $value,
            self::NonEmptyLowercaseString => '' !== $value && strtolower($value) === $value,
            self::UppercaseString => strtoupper($value) === $value,
            self::NonEmptyUppercaseString => '' !== $value && strtoupper($value) === $value,
            self::CallableString => \is_callable($value),
            self::ClassString => class_exists($value) || interface_exists($value),
            self::InterfaceString => interface_exists($value),
            self::TraitString => trait_exists($value),
            self::EnumString => enum_exists($value),
            self::NonEmptyLiteralString => '' !== $value,
            self::LiteralString, self::HtmlEscapedString => true,
        };
    }

    /**
     * Whether the pseudo-type names a class-like type, and can be narrowed to one, such as "class-string<Foo>".
     */
    public function isClassLike(): bool
    {
        return self::ClassString === $this || self::InterfaceString === $this || self::EnumString === $this;
    }

    /**
     * Whether PHP would turn the string into an integer when used as an array key, such as "42" but not "042".
     */
    private static function isDecimalInt(string $value): bool
    {
        return (string) (int) $value === $value;
    }
}
