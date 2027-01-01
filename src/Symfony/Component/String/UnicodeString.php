<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\String;

use Symfony\Component\String\Exception\ExceptionInterface;
use Symfony\Component\String\Exception\InvalidArgumentException;

/**
 * Represents a string of Unicode grapheme clusters encoded as UTF-8.
 *
 * A letter followed by combining characters (accents typically) form what Unicode defines
 * as a grapheme cluster: a character as humans mean it in written texts. This class knows
 * about the concept and won't split a letter apart from its combining accents. It also
 * ensures all string comparisons happen on their canonically-composed representation,
 * ignoring e.g. the order in which accents are listed when a letter has many of them.
 *
 * @see https://unicode.org/reports/tr15/
 *
 * @author Nicolas Grekas <p@tchwork.com>
 * @author Hugo Hamon <hugohamon@neuf.fr>
 *
 * @throws ExceptionInterface
 */
class UnicodeString extends AbstractUnicodeString
{
    /**
     * Matches the chars that grapheme_strpos() and the like can ignore, e.g. U+200B, and a few more.
     */
    private const IGNORABLE_CHARS = '/[^\p{L}\p{N}\p{P}\p{S}\p{Zs}\t-\r]|[\p{Lm}\x{180A}\x{1CD3}\x{FE73}]/u';

    public function __construct(string $string = '')
    {
        if ('' === $string || normalizer_is_normalized($this->string = $string)) {
            return;
        }

        if (false === $string = normalizer_normalize($string)) {
            throw new InvalidArgumentException('Invalid UTF-8 string.');
        }

        $this->string = $string;
    }

    public function append(string ...$suffix): static
    {
        $str = clone $this;
        $str->string = $this->string.(1 >= \count($suffix) ? ($suffix[0] ?? '') : implode('', $suffix));

        if (normalizer_is_normalized($str->string)) {
            return $str;
        }

        if (false === $string = normalizer_normalize($str->string)) {
            throw new InvalidArgumentException('Invalid UTF-8 string.');
        }

        $str->string = $string;

        return $str;
    }

    public function camel(): static
    {
        return parent::camel()->renormalize();
    }

    public function chunk(int $length = 1): array
    {
        if (1 > $length) {
            throw new InvalidArgumentException('The chunk length must be greater than zero.');
        }

        if ('' === $this->string) {
            return [];
        }

        if (\strlen($this->string) <= $length) {
            return [clone $this];
        }

        $rx = '/(';
        while (65535 < $length) {
            $rx .= '\X{65535}';
            $length -= 65535;
        }
        $rx .= '\X{'.$length.'})/u';

        $str = clone $this;
        $chunks = [];

        foreach (preg_split($rx, $this->string, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) as $chunk) {
            $str->string = $chunk;
            $chunks[] = clone $str;
        }

        return $chunks;
    }

    public function endsWith(string|iterable|AbstractString $suffix): bool
    {
        if ($suffix instanceof AbstractString) {
            $suffix = $suffix->string;
        } elseif (!\is_string($suffix)) {
            return parent::endsWith($suffix);
        }

        $form = null === $this->ignoreCase ? \Normalizer::NFD : \Normalizer::NFC;
        normalizer_is_normalized($suffix, $form) ?: $suffix = normalizer_normalize($suffix, $form);

        if ('' === $suffix || false === $suffix) {
            return false;
        }

        // Case variants can differ in byte length, e.g. "ß" and "ẞ"
        $length = \strlen($this->ignoreCase ? mb_substr(ltrim(substr($this->string, -4 * \strlen($suffix)), "\x80..\xBF"), -mb_strlen($suffix, 'UTF-8'), null, 'UTF-8') : $suffix);

        if (false === $grapheme = grapheme_extract($this->string, $length, \GRAPHEME_EXTR_MAXBYTES, \strlen($this->string) - $length)) {
            $grapheme = '';
        }

        if ($this->ignoreCase) {
            return 0 === mb_stripos($grapheme, $suffix, 0, 'UTF-8');
        }

        return $suffix === $grapheme;
    }

    public function equalsTo(string|iterable|AbstractString $string): bool
    {
        if ($string instanceof AbstractString) {
            $string = $string->string;
        } elseif (!\is_string($string)) {
            return parent::equalsTo($string);
        }

        $form = null === $this->ignoreCase ? \Normalizer::NFD : \Normalizer::NFC;
        normalizer_is_normalized($string, $form) ?: $string = normalizer_normalize($string, $form);

        if ('' !== $string && false !== $string && $this->ignoreCase) {
            return mb_strlen($string, 'UTF-8') === mb_strlen($this->string, 'UTF-8')
                && 0 === mb_stripos($this->string, $string, 0, 'UTF-8')
                && 0 === mb_stripos($string, $this->string, 0, 'UTF-8');
        }

        return $string === $this->string;
    }

    public function folded(bool $compat = true): static
    {
        return parent::folded($compat)->renormalize();
    }

    public function indexOf(string|iterable|AbstractString $needle, int $offset = 0): ?int
    {
        if ($needle instanceof AbstractString) {
            $needle = $needle->string;
        } elseif (!\is_string($needle)) {
            return parent::indexOf($needle, $offset);
        }

        $form = null === $this->ignoreCase ? \Normalizer::NFD : \Normalizer::NFC;
        normalizer_is_normalized($needle, $form) ?: $needle = normalizer_normalize($needle, $form);

        if ('' === $needle || false === $needle) {
            return null;
        }

        try {
            $i = $this->ignoreCase ? grapheme_stripos($this->string, $needle, $offset) : grapheme_strpos($this->string, $needle, $offset);
        } catch (\ValueError) {
            return null;
        }

        if ($this->ignoreCase || !preg_match(self::IGNORABLE_CHARS, $needle) && !preg_match(self::IGNORABLE_CHARS, $this->string)) {
            return false === $i ? null : $i;
        }

        // grapheme_strpos() ignored some chars, so its result can be wrong
        return $this->findGraphemes($this->string, $needle, \strlen(grapheme_substr($this->string, 0, $offset)));
    }

    public function indexOfLast(string|iterable|AbstractString $needle, int $offset = 0): ?int
    {
        if ($needle instanceof AbstractString) {
            $needle = $needle->string;
        } elseif (!\is_string($needle)) {
            return parent::indexOfLast($needle, $offset);
        }

        $form = null === $this->ignoreCase ? \Normalizer::NFD : \Normalizer::NFC;
        normalizer_is_normalized($needle, $form) ?: $needle = normalizer_normalize($needle, $form);

        if ('' === $needle || false === $needle) {
            return null;
        }

        $string = $this->string;

        if (0 > $offset) {
            // workaround https://bugs.php.net/74264
            if (0 > $offset += grapheme_strlen($needle)) {
                $string = grapheme_substr($string, 0, max(-2147483648, $offset));
            }
            $offset = 0;
        }

        try {
            $i = $this->ignoreCase ? grapheme_strripos($string, $needle, $offset) : grapheme_strrpos($string, $needle, $offset);
        } catch (\ValueError) {
            return null;
        }

        if ($this->ignoreCase || !preg_match(self::IGNORABLE_CHARS, $needle) && !preg_match(self::IGNORABLE_CHARS, $string)) {
            return false === $i ? null : $i;
        }

        // grapheme_strrpos() ignored some chars, so its result can be wrong
        return $this->findGraphemes($string, $needle, \strlen(grapheme_substr($string, 0, $offset)), true);
    }

    public function join(array $strings, ?string $lastGlue = null): static
    {
        $str = parent::join($strings, $lastGlue);
        normalizer_is_normalized($str->string) ?: $str->string = normalizer_normalize($str->string);

        return $str;
    }

    public function length(): int
    {
        return grapheme_strlen($this->string);
    }

    public function localeLower(string $locale): static
    {
        return parent::localeLower($locale)->renormalize();
    }

    public function localeTitle(string $locale): static
    {
        return parent::localeTitle($locale)->renormalize();
    }

    public function localeUpper(string $locale): static
    {
        return parent::localeUpper($locale)->renormalize();
    }

    public function lower(): static
    {
        return parent::lower()->renormalize();
    }

    public function normalize(int $form = self::NFC): static
    {
        $str = clone $this;

        if (\in_array($form, [self::NFC, self::NFKC], true)) {
            normalizer_is_normalized($str->string, $form) ?: $str->string = normalizer_normalize($str->string, $form);
        } elseif (!\in_array($form, [self::NFD, self::NFKD], true)) {
            throw new InvalidArgumentException('Unsupported normalization form.');
        } elseif (!normalizer_is_normalized($str->string, $form)) {
            $str->string = normalizer_normalize($str->string, $form);
            $str->ignoreCase = null;
        }

        return $str;
    }

    public function prepend(string ...$prefix): static
    {
        $str = clone $this;
        $str->string = (1 >= \count($prefix) ? ($prefix[0] ?? '') : implode('', $prefix)).$this->string;

        if (normalizer_is_normalized($str->string)) {
            return $str;
        }

        if (false === $string = normalizer_normalize($str->string)) {
            throw new InvalidArgumentException('Invalid UTF-8 string.');
        }

        $str->string = $string;

        return $str;
    }

    public function repeat(int $multiplier): static
    {
        return parent::repeat($multiplier)->renormalize();
    }

    public function replace(string $from, string $to): static
    {
        $str = clone $this;
        normalizer_is_normalized($from) ?: $from = normalizer_normalize($from);

        if ('' !== $from && false !== $from) {
            $string = $str->string;
            $result = '';
            $offset = 0;

            while (isset($string[$offset]) && false !== $i = $this->searchFrom($string, $from, $offset, $length)) {
                $result .= substr($string, $offset, $i - $offset).$to;
                $offset = $i + $length;
            }

            $str->string = $result.substr($string, $offset);

            if (normalizer_is_normalized($str->string)) {
                return $str;
            }

            if (false === $string = normalizer_normalize($str->string)) {
                throw new InvalidArgumentException('Invalid UTF-8 string.');
            }

            $str->string = $string;
        }

        return $str;
    }

    public function replaceMatches(string $fromRegexp, string|callable $to): static
    {
        $str = parent::replaceMatches($fromRegexp, $to);
        normalizer_is_normalized($str->string) ?: $str->string = normalizer_normalize($str->string);

        return $str;
    }

    public function reverse(): static
    {
        return parent::reverse()->renormalize();
    }

    public function slice(int $start = 0, ?int $length = null): static
    {
        $str = clone $this;

        // grapheme_substr() accepts only 32-bit offsets and lengths
        $start = max(-2147483648, min($start, 2147483647));
        $length = max(-2147483648, min($length ?? 2147483647, 2147483647));
        $str->string = (string) grapheme_substr($this->string, $start, $length);

        return $str;
    }

    public function snake(): static
    {
        return parent::snake()->renormalize();
    }

    public function splice(string $replacement, int $start = 0, ?int $length = null): static
    {
        $str = clone $this;

        $start = $start ? \strlen(grapheme_substr($this->string, 0, max(-2147483648, min($start, 2147483647)))) : 0;
        $length = $length ? \strlen(grapheme_substr(substr($this->string, $start), 0, max(-2147483648, min($length, 2147483647)))) : $length;
        $str->string = substr_replace($this->string, $replacement, $start, $length ?? 2147483647);

        if (normalizer_is_normalized($str->string)) {
            return $str;
        }

        if (false === $string = normalizer_normalize($str->string)) {
            throw new InvalidArgumentException('Invalid UTF-8 string.');
        }

        $str->string = $string;

        return $str;
    }

    public function split(string $delimiter, ?int $limit = null, ?int $flags = null): array
    {
        if (1 > $limit ??= 2147483647) {
            throw new InvalidArgumentException('Split limit must be a positive integer.');
        }

        if ('' === $delimiter) {
            throw new InvalidArgumentException('Split delimiter is empty.');
        }

        if (null !== $flags) {
            return parent::split($delimiter.'u', $limit, $flags);
        }

        normalizer_is_normalized($delimiter) ?: $delimiter = normalizer_normalize($delimiter);

        if (false === $delimiter) {
            throw new InvalidArgumentException('Split delimiter is not a valid UTF-8 string.');
        }

        $str = clone $this;
        $offset = 0;
        $chunks = [];

        while (1 < $limit && false !== $i = $this->searchFrom($this->string, $delimiter, $offset, $length)) {
            $str->string = substr($this->string, $offset, $i - $offset);
            $chunks[] = clone $str;
            $offset = $i + $length;
            --$limit;
        }

        $str->string = substr($this->string, $offset);
        $chunks[] = clone $str;

        return $chunks;
    }

    public function startsWith(string|iterable|AbstractString $prefix): bool
    {
        if ($prefix instanceof AbstractString) {
            $prefix = $prefix->string;
        } elseif (!\is_string($prefix)) {
            return parent::startsWith($prefix);
        }

        $form = null === $this->ignoreCase ? \Normalizer::NFD : \Normalizer::NFC;
        normalizer_is_normalized($prefix, $form) ?: $prefix = normalizer_normalize($prefix, $form);

        if ('' === $prefix || false === $prefix) {
            return false;
        }

        if (false === $grapheme = grapheme_extract($this->string, mb_strlen($prefix, 'UTF-8'), \GRAPHEME_EXTR_MAXCHARS)) {
            $grapheme = '';
        }

        if ($this->ignoreCase) {
            return 0 === mb_stripos($grapheme, $prefix, 0, 'UTF-8');
        }

        return $prefix === $grapheme;
    }

    public function title(bool $allWords = false): static
    {
        return parent::title($allWords)->renormalize();
    }

    public function trimPrefix($prefix): static
    {
        if (\is_array($prefix) || $prefix instanceof \Traversable) {
            return parent::trimPrefix($prefix);
        }

        if ($prefix instanceof AbstractString) {
            $prefix = $prefix->string;
        } else {
            $prefix = (string) $prefix;
        }

        if (!normalizer_is_normalized($prefix, \Normalizer::NFC)) {
            $prefix = normalizer_normalize($prefix, \Normalizer::NFC);
        }

        return parent::trimPrefix($prefix);
    }

    public function trimSuffix($suffix): static
    {
        if (\is_array($suffix) || $suffix instanceof \Traversable) {
            return parent::trimSuffix($suffix);
        }

        if ($suffix instanceof AbstractString) {
            $suffix = $suffix->string;
        } else {
            $suffix = (string) $suffix;
        }

        if (!normalizer_is_normalized($suffix, \Normalizer::NFC)) {
            $suffix = normalizer_normalize($suffix, \Normalizer::NFC);
        }

        return parent::trimSuffix($suffix);
    }

    public function upper(): static
    {
        return parent::upper()->renormalize();
    }

    public function wordwrap(int $width = 75, string $break = "\n", bool $cut = false): static
    {
        return parent::wordwrap($width, $break, $cut)->renormalize();
    }

    public function __unserialize(array $data): void
    {
        if ($wakeup = self::class !== (new \ReflectionMethod($this, '__wakeup'))->class && self::class === (new \ReflectionMethod($this, '__unserialize'))->class) {
            trigger_deprecation('symfony/string', '7.4', 'Implementing "%s::__wakeup()" is deprecated, use "__unserialize()" instead.', get_debug_type($this));
        }

        if (($data['string'] ?? null) instanceof \Stringable || ($data["\0*\0string"] ?? null) instanceof \Stringable) {
            throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
        }

        try {
            if (\in_array(array_keys($data), [['string'], ["\0*\0string"]], true)) {
                $this->string = $data['string'] ?? $data["\0*\0string"];

                if ($wakeup) {
                    $this->__wakeup();
                }

                return;
            }

            trigger_deprecation('symfony/string', '7.4', 'Passing more than just key "string" to "%s::__unserialize()" is deprecated, populate properties in "%s::__unserialize()" instead.', self::class, get_debug_type($this));

            \Closure::bind(function ($data) use ($wakeup) {
                foreach ($data as $key => $value) {
                    $this->{("\0" === $key[0] ?? '') ? substr($key, 1 + strrpos($key, "\0")) : $key} = $value;
                }

                if ($wakeup) {
                    $this->__wakeup();
                }
            }, $this, static::class)($data);
        } finally {
            if (!$wakeup) {
                normalizer_is_normalized($this->string) ?: $this->string = normalizer_normalize($this->string);
            }
        }
    }

    /**
     * @deprecated since Symfony 7.4, will be replaced by `__unserialize()` in 8.0
     */
    public function __wakeup(): void
    {
        trigger_deprecation('symfony/string', '7.4', 'Calling "%s::__wakeup()" is deprecated, use "__unserialize()" instead.', get_debug_type($this));

        if (!\is_string($this->string)) {
            throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
        }

        normalizer_is_normalized($this->string) ?: $this->string = normalizer_normalize($this->string);
    }

    public function __clone()
    {
        if (null === $this->ignoreCase) {
            normalizer_is_normalized($this->string) ?: $this->string = normalizer_normalize($this->string);
        }

        $this->ignoreCase = false;
    }

    /**
     * Returns the byte offset of the first occurrence of $needle in $haystack and sets $length to its length in bytes.
     */
    private function search(string $haystack, string $needle, ?int &$length = null): int|false
    {
        if (false === $i = $this->ignoreCase ? grapheme_stripos($haystack, $needle) : grapheme_strpos($haystack, $needle)) {
            return false;
        }

        $offset = \strlen(grapheme_substr($haystack, 0, $i));
        $length = \strlen($needle);
        $match = substr($haystack, $offset, $length);

        // On non-ASCII strings, grapheme_strpos() ignores characters like U+200B.
        // Its match can then differ from $needle, or start after the first characters of $needle.
        // Without ext-intl, a match that starts inside a grapheme is reported at the next grapheme.
        if (!$this->ignoreCase) {
            if ($needle === $match) {
                return $offset;
            }

            $previous = $i ? \strlen(grapheme_substr($haystack, 0, $i - 1)) : 0;

            return strpos($haystack, $needle, max(0, min($offset + 1 - $length, $previous + 1)));
        }

        if (0 === strcasecmp($needle, $match) || (preg_match('//u', $match) && (
            mb_convert_case($needle, \MB_CASE_FOLD_SIMPLE, 'UTF-8') === mb_convert_case($match, \MB_CASE_FOLD_SIMPLE, 'UTF-8')
            || (0 === grapheme_stripos($needle, $match) && 0 === grapheme_stripos($match, $needle))
        ))) {
            return $offset;
        }

        $previous = $i ? mb_strlen(grapheme_substr($haystack, 0, $i - 1), 'UTF-8') : 0;
        $i = mb_strlen(substr($haystack, 0, $offset), 'UTF-8');

        if (false === $i = mb_stripos($haystack, $needle, max(0, min($i + 1 - mb_strlen($needle, 'UTF-8'), $previous + 1)), 'UTF-8')) {
            return false;
        }

        $length = \strlen(mb_substr($haystack, $i, mb_strlen($needle, 'UTF-8'), 'UTF-8'));

        return \strlen(mb_substr($haystack, 0, $i, 'UTF-8'));
    }

    /**
     * Returns the byte offset of the first occurrence of $needle in $haystack, starting at byte $offset, and sets $length to its length in bytes.
     */
    private function searchFrom(string $haystack, string $needle, int $offset, ?int &$length = null): int|false
    {
        // Searching in all that's left of $haystack costs a pass over it for each match.
        // Search in a window instead, and double it until the match ends in its first half,
        // since grapheme_strpos() looks at the chars that follow a match before accepting it.
        for ($size = 256 + 2 * \strlen($needle); $offset + $size < \strlen($haystack); $size *= 2) {
            for ($end = $offset + $size; 0x80 === (0xC0 & \ord($haystack[$end])); --$end) {
                // Don't cut a UTF-8 char
            }

            $window = substr($haystack, $offset, $end - $offset);

            if (false !== ($i = $this->search($window, $needle, $length)) && 2 * ($i + $length) <= \strlen($window)) {
                return $offset + $i;
            }
        }

        return false === ($i = $this->search(substr($haystack, $offset), $needle, $length)) ? false : $offset + $i;
    }

    /**
     * Returns the grapheme index of the first occurrence of $needle that starts and ends on grapheme boundaries,
     * from byte $offset on, or of the last one when $reverse is true.
     */
    private function findGraphemes(string $string, string $needle, int $offset, bool $reverse = false): ?int
    {
        $length = \strlen($needle);
        $boundaries = null;
        $i = $reverse ? strrpos($string, $needle, $offset) : strpos($string, $needle, $offset);

        while (false !== $i) {
            if (null === $boundaries) {
                // Check the first occurrence without listing the graphemes of $string
                $j = grapheme_strlen(substr($string, 0, $i));
                $k = grapheme_strlen(substr($string, 0, $i + $length));

                if ($i === \strlen(grapheme_substr($string, 0, $j)) && $i + $length === \strlen(grapheme_substr($string, 0, $k))) {
                    return $j;
                }

                $boundaries = [0 => 0];

                for ($next = 0, $j = 0; isset($string[$next]) && false !== grapheme_extract($string, 1, \GRAPHEME_EXTR_COUNT, $next, $next);) {
                    $boundaries[$next] = ++$j;
                }
            } elseif (isset($boundaries[$i], $boundaries[$i + $length])) {
                return $boundaries[$i];
            }

            if (!$reverse) {
                $i = strpos($string, $needle, $i + 1);
            } elseif ($offset < $i && false !== $i = strrpos($string, $needle, $i - 1 - \strlen($string))) {
                $i = $offset <= $i ? $i : false;
            } else {
                $i = false;
            }
        }

        return null;
    }

    private function renormalize(): static
    {
        // Without chars from U+0300 (combining accents, Hangul jamo...), a string is always in NFC
        if (preg_match('/[\xCC-\xFF]/', $this->string) && !normalizer_is_normalized($this->string)) {
            $this->string = normalizer_normalize($this->string);
        }

        return $this;
    }
}
