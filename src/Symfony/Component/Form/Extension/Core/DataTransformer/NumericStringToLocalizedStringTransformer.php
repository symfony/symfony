<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Extension\Core\DataTransformer;

use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * Transforms between a numeric string and a localized number, without losing the digits that a float cannot hold.
 *
 * Numbers that a float holds exactly are handled by the given transformer.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 *
 * @implements DataTransformerInterface<numeric-string, string>
 *
 * @internal
 */
final class NumericStringToLocalizedStringTransformer implements DataTransformerInterface
{
    // a float holds 15 significant digits
    private const FLOAT_DIGITS = 15;

    // the maximum fraction digits of the DECIMAL style, used when the formatter does not tell them
    private const DEFAULT_MAX_FRACTION_DIGITS = 3;

    public function __construct(
        private readonly NumberToLocalizedStringTransformer $transformer,
        private readonly ?int $scale = null,
        private readonly bool $grouping = false,
        private readonly int $roundingMode = \NumberFormatter::ROUND_HALFUP,
        private readonly ?string $locale = null,
    ) {
    }

    public function transform(mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        if (!\is_string($value) || !is_numeric($value)) {
            throw new TransformationFailedException('Expected a numeric string.');
        }

        if (null !== $formatted = $this->formatDecimalString($value)) {
            return $formatted;
        }

        return $this->transformer->transform((float) $value);
    }

    public function reverseTransform(mixed $value): ?string
    {
        // validates the value and parses the numbers that a float holds
        if (null === $number = $this->transformer->reverseTransform($value)) {
            return null;
        }

        if (null !== $decimal = $this->parseDecimalString($value)) {
            return $decimal;
        }

        if ($this->scale > 0) {
            return number_format((float) $number, $this->scale, '.', '');
        }

        return (string) $number;
    }

    /**
     * Formats a decimal string that has more significant digits than a float holds, null when a float holds it.
     */
    private function formatDecimalString(string $value): ?string
    {
        if (null === $decimal = self::splitDecimalString($value)) {
            return null;
        }

        [$negative, $integer, $fraction] = $decimal;

        $formatter = $this->createNumberFormatter();

        if (null !== $this->scale) {
            $maxFractionDigits = $minFractionDigits = $this->scale;
        } else {
            $maxFractionDigits = $formatter->getAttribute(\NumberFormatter::MAX_FRACTION_DIGITS);
            $maxFractionDigits = \is_int($maxFractionDigits) ? $maxFractionDigits : self::DEFAULT_MAX_FRACTION_DIGITS;
            $minFractionDigits = 0;
        }

        [$integer, $fraction] = $this->roundDecimalString($negative, $integer, $fraction, $maxFractionDigits);

        // the formatter only handles the integer part, which must fit in an integer
        if ((string) (int) $integer !== $integer) {
            return null;
        }

        $fraction = str_pad(rtrim($fraction, '0'), $minFractionDigits, '0');
        $negative = $negative && '' !== trim($integer.$fraction, '0');

        $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, 0);
        $formattedInteger = $formatter->format((int) $integer);
        $digits = $this->getLocalizedDigits();
        $suffix = '';

        if ($negative) {
            // the minus sign of the locale, and where it goes
            [$prefix, $suffix] = explode($digits[1], $formatter->format(-1), 2);
            $formattedInteger = $prefix.$formattedInteger.$suffix;
        }

        if ('' !== $fraction) {
            $formattedFraction = $formatter->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL).strtr($fraction, $digits);
            $formattedInteger = substr($formattedInteger, 0, \strlen($formattedInteger) - \strlen($suffix)).$formattedFraction.$suffix;
        }

        return str_replace(["\xc2\xa0", "\xe2\x80\xaf"], ' ', $formattedInteger);
    }

    /**
     * Turns a localized number that has more significant digits than a float holds into a decimal string, null when a float holds it.
     */
    private function parseDecimalString(string $value): ?string
    {
        if (preg_match_all('/\p{Nd}/u', $value) <= self::FLOAT_DIGITS) {
            return null;
        }

        $formatter = $this->createNumberFormatter();

        // spaces and bidi marks are left out of the value and of the symbols, as the form trims the marks before the minus sign
        $ignored = [' ', "\t", "\n", "\r", "\0", "\x0b", "\xc2\xa0", "\xe2\x80\xaf", "\u{200E}", "\u{200F}", "\u{061C}"];
        $value = str_replace($ignored, '', $value);

        if ($this->grouping) {
            $value = str_replace(str_replace($ignored, '', $formatter->getSymbol(\NumberFormatter::GROUPING_SEPARATOR_SYMBOL)), '', $value);
        }

        $value = strtr($value, array_flip($this->getLocalizedDigits()) + [
            str_replace($ignored, '', $formatter->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL)) => '.',
            str_replace($ignored, '', $formatter->getSymbol(\NumberFormatter::MINUS_SIGN_SYMBOL)) => '-',
            str_replace($ignored, '', $formatter->getSymbol(\NumberFormatter::PLUS_SIGN_SYMBOL)) => '+',
        ]);

        if (null === $decimal = self::splitDecimalString($value)) {
            return null;
        }

        [$negative, $integer, $fraction] = $decimal;

        if (null === $this->scale) {
            $fraction = rtrim($fraction, '0');
        } else {
            [$integer, $fraction] = $this->roundDecimalString($negative, $integer, $fraction, $this->scale);
            $fraction = str_pad($fraction, $this->scale, '0');
        }

        $negative = $negative && '' !== trim($integer.$fraction, '0');

        return ($negative ? '-' : '').$integer.('' !== $fraction ? '.'.$fraction : '');
    }

    /**
     * Splits a plain decimal string that has more significant digits than a float holds, null for any other value.
     *
     * @return array{bool, string, string}|null The sign, the integer part without leading zeros and the fraction digits
     */
    private static function splitDecimalString(string $value): ?array
    {
        if (!preg_match('/^([-+]?)(\d*)(?:\.(\d*))?$/D', $value, $matches) || '' === $matches[2].($matches[3] ?? '')) {
            return null;
        }

        $integer = ltrim($matches[2], '0') ?: '0';
        $fraction = $matches[3] ?? '';

        if (\strlen(ltrim($integer.rtrim($fraction, '0'), '0')) <= self::FLOAT_DIGITS) {
            return null;
        }

        return ['-' === $matches[1], $integer, $fraction];
    }

    /**
     * Rounds a decimal string to the given number of fraction digits, according to the configured rounding mode.
     *
     * @return array{string, string} The integer part and the fraction digits
     */
    private function roundDecimalString(bool $negative, string $integer, string $fraction, int $scale): array
    {
        if (\strlen($fraction) <= $scale) {
            return [$integer, $fraction];
        }

        $dropped = substr($fraction, $scale);
        $fraction = substr($fraction, 0, $scale);

        if ('' === trim($dropped, '0')) {
            return [$integer, $fraction];
        }

        $half = (int) $dropped[0] <=> 5;

        if (0 === $half && '' !== trim(substr($dropped, 1), '0')) {
            $half = 1;
        }

        $increment = match ($this->roundingMode) {
            \NumberFormatter::ROUND_CEILING => !$negative,
            \NumberFormatter::ROUND_FLOOR => $negative,
            \NumberFormatter::ROUND_UP => true,
            \NumberFormatter::ROUND_DOWN => false,
            \NumberFormatter::ROUND_HALFEVEN => 1 === $half || (0 === $half && 1 === (int) substr($integer.$fraction, -1) % 2),
            \NumberFormatter::ROUND_HALFDOWN => 1 === $half,
            default => 0 <= $half,
        };

        if (!$increment) {
            return [$integer, $fraction];
        }

        $digits = $integer.$fraction;

        for ($i = \strlen($digits) - 1; $i >= 0 && '9' === $digits[$i]; --$i) {
            $digits[$i] = '0';
        }

        $digits = $i < 0 ? '1'.$digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);

        return [substr($digits, 0, \strlen($digits) - $scale) ?: '0', substr($digits, \strlen($digits) - $scale)];
    }

    /**
     * @return array<int, string> The digits of the locale, indexed by their value
     */
    private function getLocalizedDigits(): array
    {
        $formatter = $this->createNumberFormatter();
        $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, 0);
        $formatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);

        $digits = [];
        for ($i = 0; $i <= 9; ++$i) {
            $digits[$i] = $formatter->format($i);
        }

        return $digits;
    }

    private function createNumberFormatter(): \NumberFormatter
    {
        $formatter = new \NumberFormatter($this->locale ?? \Locale::getDefault(), \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::ROUNDING_MODE, $this->roundingMode);
        $formatter->setAttribute(\NumberFormatter::GROUPING_USED, $this->grouping);

        return $formatter;
    }
}
