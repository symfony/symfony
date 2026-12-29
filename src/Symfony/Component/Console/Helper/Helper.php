<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Helper;

use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\String\UnicodeString;

/**
 * Helper is the base class for all helper classes.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class Helper implements HelperInterface
{
    protected ?HelperSet $helperSet = null;

    public function setHelperSet(?HelperSet $helperSet): void
    {
        $this->helperSet = $helperSet;
    }

    public function getHelperSet(): ?HelperSet
    {
        return $this->helperSet;
    }

    /**
     * Returns the width of a string, using mb_strwidth if it is available.
     * The width is how many characters positions the string will use.
     */
    public static function width(?string $string): int
    {
        $string ??= '';

        if ('' === $string) {
            return 0;
        }

        // Fast path for ASCII-only strings (no multi-byte, no control chars except common ones)
        if (!preg_match('/[^\x20-\x7E]/', $string)) {
            return \strlen($string);
        }

        // Single PCRE call: returns null if string is not valid UTF-8
        if (null !== $clean = preg_replace('/[\p{Cc}\x7F]++/u', '', $string, -1, $count)) {
            return (new UnicodeString($clean))->width(false) + $count;
        }

        if (false === $encoding = mb_detect_encoding($string, null, true)) {
            return \strlen($string);
        }

        return mb_strwidth($string, $encoding);
    }

    /**
     * Returns the length of a string, using mb_strlen if it is available.
     * The length is related to how many bytes the string will use.
     */
    public static function length(?string $string): int
    {
        $string ??= '';

        // every ASCII byte is a grapheme, except "\r\n" which is a single one; false means invalid UTF-8
        if (0 === $match = preg_match('/[^\x00-\x0C\x0E-\x7F]/u', $string)) {
            return \strlen($string);
        }

        if ($match) {
            return (new UnicodeString($string))->length();
        }

        if (false === $encoding = mb_detect_encoding($string, null, true)) {
            return \strlen($string);
        }

        return mb_strlen($string, $encoding);
    }

    /**
     * Returns the subset of a string, using mb_substr if it is available.
     */
    public static function substr(?string $string, int $from, ?int $length = null): string
    {
        $string ??= '';

        if (0 === $match = preg_match('/[^\x00-\x0C\x0E-\x7F]/u', $string)) {
            return substr($string, $from, $length);
        }

        if ($match) {
            return (new UnicodeString($string))->slice($from, $length);
        }

        if (false === $encoding = mb_detect_encoding($string, null, true)) {
            return substr($string, $from, $length);
        }

        return mb_substr($string, $from, $length, $encoding);
    }

    /**
     * Returns the beginning of a string that fits in the given number of columns.
     *
     * @internal
     */
    public static function substrToWidth(?string $string, int $width): string
    {
        $substring = self::substr($string, 0, $width);

        if ($width <= 0 || self::width($substring) <= $width) {
            return $substring;
        }

        // the width grows with the length: search the longest beginning that fits
        $min = 0;
        $max = $width - 1;
        while ($min < $max) {
            $length = ($min + $max + 1) >> 1;
            if (self::width(self::substr($string, 0, $length)) <= $width) {
                $min = $length;
            } else {
                $max = $length - 1;
            }
        }

        return self::substr($string, 0, $min);
    }

    public static function formatTime(int|float $secs, int $precision = 1): string
    {
        $ms = (int) ($secs * 1000);
        $secs = (int) floor($secs);

        if (0 === $ms) {
            return '< 1 ms';
        }

        static $timeFormats = [
            [1, 'ms'],
            [1000, 's'],
            [60000, 'min'],
            [3600000, 'h'],
            [86_400_000, 'd'],
        ];

        $times = [];
        foreach ($timeFormats as $index => $format) {
            $milliSeconds = isset($timeFormats[$index + 1]) ? $ms % $timeFormats[$index + 1][0] : $ms;

            if (isset($times[$index - $precision])) {
                unset($times[$index - $precision]);
            }

            if (0 === $milliSeconds) {
                continue;
            }

            $unitCount = ($milliSeconds / $format[0]);
            $times[$index] = $unitCount.' '.$format[1];

            if ($ms === $milliSeconds) {
                break;
            }

            $ms -= $milliSeconds;
        }

        return implode(', ', array_reverse($times));
    }

    public static function formatMemory(int $memory): string
    {
        if ($memory < 0 && \PHP_INT_MIN !== $memory) {
            return '-'.self::formatMemory(-$memory);
        }

        if ($memory >= 1024 * 1024 * 1024) {
            return \sprintf('%.1f GiB', $memory / 1024 / 1024 / 1024);
        }

        if ($memory >= 1024 * 1024) {
            return \sprintf('%.1f MiB', $memory / 1024 / 1024);
        }

        if ($memory >= 1024) {
            return \sprintf('%d KiB', $memory / 1024);
        }

        return \sprintf('%d B', $memory);
    }

    public static function removeDecoration(OutputFormatterInterface $formatter, ?string $string): string
    {
        $string ??= '';

        if (!str_contains($string, '<') && !str_contains($string, "\033") && !str_contains($string, '\\>') && !str_contains($string, "\0")) {
            return $string;
        }

        $isDecorated = $formatter->isDecorated();
        $formatter->setDecorated(false);
        try {
            // remove <...> formatting
            $string = $formatter->format($string);
            // remove already formatted characters
            $string = preg_replace("/\033\[[^m]*m/", '', $string ?? '');
            // remove terminal hyperlinks
            $string = preg_replace('/\\033]8;[^;]*;[^\\033]*\\033\\\\/', '', $string ?? '');
        } finally {
            $formatter->setDecorated($isDecorated);
        }

        return $string;
    }
}
