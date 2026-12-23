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
use Symfony\Component\Form\Exception\UnexpectedTypeException;

/**
 * Transforms between a normalized format (integer or float) and a percentage value.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 * @author Florian Eckerstorfer <florian@eckerstorfer.org>
 *
 * @implements DataTransformerInterface<int|float, string>
 */
class PercentToLocalizedStringTransformer implements DataTransformerInterface
{
    public const FRACTIONAL = 'fractional';
    public const INTEGER = 'integer';

    /** @var array<string, \NumberFormatter> */
    private static array $sharedFormatters = [];
    /** @var array<class-string, bool> */
    private static array $canShareFormatters = [];

    protected static array $types = [
        self::FRACTIONAL,
        self::INTEGER,
    ];

    private string $type;
    private int $scale;

    /**
     * @see self::$types for a list of supported types
     *
     * @param int  $roundingMode A value from \NumberFormatter, such as \NumberFormatter::ROUND_HALFUP
     * @param bool $html5Format  Use an HTML5 specific format, see https://www.w3.org/TR/html51/sec-forms.html#date-time-and-number-formats
     *
     * @throws UnexpectedTypeException if the given value of type is unknown
     */
    public function __construct(
        ?int $scale = null,
        ?string $type = null,
        private int $roundingMode = \NumberFormatter::ROUND_HALFUP,
        private bool $html5Format = false,
    ) {
        $type ??= self::FRACTIONAL;

        if (!\in_array($type, self::$types, true)) {
            throw new UnexpectedTypeException($type, implode('", "', self::$types));
        }

        $this->type = $type;
        $this->scale = $scale ?? 0;
    }

    public function transform(mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        if (!is_numeric($value)) {
            throw new TransformationFailedException('Expected a numeric.');
        }

        if (self::FRACTIONAL == $this->type) {
            $value *= 100;
        }

        $formatter = $this->getSharedNumberFormatter();
        $value = $formatter->format($value);

        if (intl_is_failure($formatter->getErrorCode())) {
            throw new TransformationFailedException($formatter->getErrorMessage());
        }

        // replace the UTF-8 non break spaces
        return $value;
    }

    public function reverseTransform(mixed $value): int|float|null
    {
        if (!\is_string($value)) {
            throw new TransformationFailedException('Expected a string.');
        }

        if ('' === $value) {
            return null;
        }

        $position = 0;
        $formatter = $this->getSharedNumberFormatter();
        $groupSep = $formatter->getSymbol(\NumberFormatter::GROUPING_SEPARATOR_SYMBOL);
        $decSep = $formatter->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        $grouping = $formatter->getAttribute(\NumberFormatter::GROUPING_USED);

        if (false !== mb_stripos($value, $formatter->getSymbol(\NumberFormatter::NAN_SYMBOL))) {
            throw new TransformationFailedException('"NaN" is not a valid number.');
        }

        if ('.' !== $decSep && (!$grouping || '.' !== $groupSep)) {
            $value = str_replace('.', $decSep, $value);
        }

        if (',' !== $decSep && (!$grouping || ',' !== $groupSep)) {
            $value = str_replace(',', $decSep, $value);
        }

        if (str_contains($value, $decSep) || false !== stripos($value, 'e-')) {
            $type = \NumberFormatter::TYPE_DOUBLE;
        } else {
            $type = \PHP_INT_SIZE === 8 ? \NumberFormatter::TYPE_INT64 : \NumberFormatter::TYPE_INT32;
        }

        try {
            // replace normal spaces so that the formatter can read them
            $result = @$formatter->parse($parsedValue = str_replace(' ', "\xc2\xa0", $value), $type, $position);
        } catch (\IntlException $e) {
            throw new TransformationFailedException($e->getMessage(), 0, $e);
        }

        if (intl_is_failure($formatter->getErrorCode())) {
            throw new TransformationFailedException($formatter->getErrorMessage(), $formatter->getErrorCode());
        }

        if (\is_float($result) && is_infinite($result)) {
            throw new TransformationFailedException('I don\'t have a clear idea what infinity looks like.');
        }

        if (self::FRACTIONAL == $this->type) {
            $result /= 100;
        }

        if (\PHP_VERSION_ID >= 80511 || (\PHP_VERSION_ID >= 80426 && \PHP_VERSION_ID < 80500)) {
            // NumberFormatter::parse() returns a position in bytes as of PHP 8.4.26 and 8.5.11;
            // spaces were replaced by two-byte non-breaking spaces, which keeps the position in characters valid in $value
            $position = mb_strlen(substr($parsedValue, 0, $position), 'UTF-8');
        }

        if (\function_exists('mb_detect_encoding') && false !== $encoding = mb_detect_encoding($value, null, true)) {
            $length = mb_strlen($value, $encoding);
            $remainder = mb_substr($value, $position, $length, $encoding);
        } else {
            $length = \strlen($value);
            $remainder = substr($value, $position, $length);
        }

        // After parsing, position holds the index of the character where the
        // parsing stopped
        if ($position < $length) {
            // Check if there are unrecognized characters at the end of the
            // number (excluding whitespace characters)
            $remainder = trim($remainder, " \t\n\r\0\x0b\xc2\xa0");

            if ('' !== $remainder) {
                throw new TransformationFailedException(\sprintf('The number contains unrecognized characters: "%s".', $remainder));
            }
        }

        return $this->round($result);
    }

    /**
     * Returns a preconfigured \NumberFormatter instance.
     */
    protected function getNumberFormatter(): \NumberFormatter
    {
        // Values used in HTML5 number inputs should be formatted as in "1234.5", ie. 'en' format without grouping,
        // according to https://www.w3.org/TR/html51/sec-forms.html#date-time-and-number-formats
        $formatter = new \NumberFormatter($this->html5Format ? 'en' : \Locale::getDefault(), \NumberFormatter::DECIMAL);

        if ($this->html5Format) {
            $formatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);
        }

        $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, $this->scale);

        $formatter->setAttribute(\NumberFormatter::ROUNDING_MODE, $this->roundingMode);

        return $formatter;
    }

    /**
     * Returns a formatter shared by the transformers that have the same configuration.
     *
     * The formatter is not shared when a child class creates it, so that nothing can change it.
     */
    private function getSharedNumberFormatter(): \NumberFormatter
    {
        if (!(self::$canShareFormatters[static::class] ??= self::class === (new \ReflectionMethod(static::class, 'getNumberFormatter'))->class)) {
            return $this->getNumberFormatter();
        }

        $key = implode("\0", [$this->html5Format ? 'en' : \Locale::getDefault(), (int) $this->html5Format, $this->scale, $this->roundingMode]);

        if (!isset(self::$sharedFormatters[$key]) && \count(self::$sharedFormatters) >= 64) {
            unset(self::$sharedFormatters[array_key_first(self::$sharedFormatters)]);
        }

        return self::$sharedFormatters[$key] ??= $this->getNumberFormatter();
    }

    /**
     * Rounds a number according to the configured scale and rounding mode.
     */
    private function round(int|float $number): int|float
    {
        // shift number to maintain the correct scale during rounding
        $roundingCoef = 10 ** $this->scale;

        if (self::FRACTIONAL === $this->type) {
            $roundingCoef *= 100;
        }

        if (1 === $roundingCoef && \is_float($number) && ($number >= \PHP_INT_MAX || $number <= -\PHP_INT_MAX)) {
            throw new TransformationFailedException('I don\'t have a clear idea what infinity looks like.');
        }

        // a float has 15 significant digits, so a shifted number of 1e15 or more has no decimals left to round
        if (abs($number * $roundingCoef) >= 1e15) {
            return 1 === $roundingCoef ? (int) $number : (float) $number;
        }

        // keep 15 significant digits to avoid rounding errors, similar to bcmul()
        $number = (float) \sprintf('%.15H', $number * $roundingCoef);

        $number = match ($this->roundingMode) {
            \NumberFormatter::ROUND_CEILING => ceil($number),
            \NumberFormatter::ROUND_FLOOR => floor($number),
            \NumberFormatter::ROUND_UP => $number > 0 ? ceil($number) : floor($number),
            \NumberFormatter::ROUND_DOWN => $number > 0 ? floor($number) : ceil($number),
            \NumberFormatter::ROUND_HALFEVEN => round($number, 0, \PHP_ROUND_HALF_EVEN),
            \NumberFormatter::ROUND_HALFUP => round($number, 0, \PHP_ROUND_HALF_UP),
            \NumberFormatter::ROUND_HALFDOWN => round($number, 0, \PHP_ROUND_HALF_DOWN),
        };

        return 1 === $roundingCoef ? (int) $number : $number / $roundingCoef;
    }
}
