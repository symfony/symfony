<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\Parser\Tokenizer;

/**
 * CSS selector tokenizer escaping applier.
 *
 * This component is a port of the Python cssselect library,
 * which is copyright Ian Bicking, @see https://github.com/SimonSapin/cssselect.
 *
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 *
 * @internal
 */
class TokenizerEscaping
{
    public function __construct(
        private readonly TokenizerPatterns $patterns,
    ) {
    }

    public function escapeUnicode(string $value): string
    {
        if (!str_contains($value, '\\')) {
            return $value;
        }

        return $this->replaceEscapeSequences($this->patterns->getUnescapePattern(), $value);
    }

    public function escapeUnicodeAndNewLine(string $value): string
    {
        if (!str_contains($value, '\\')) {
            return $value;
        }

        return $this->replaceEscapeSequences($this->patterns->getStringUnescapePattern(), $value);
    }

    private function replaceEscapeSequences(string $pattern, string $value): string
    {
        return preg_replace_callback($pattern, static function ($match) {
            if ('' === ($match[1] ?? '')) {
                return $match[2] ?? '';
            }

            $c = hexdec($match[1]);

            if (!$c || 0x10FFFF < $c || 0xD800 <= $c && 0xDFFF >= $c) {
                return "\u{FFFD}";
            }
            if (0x80 > $c) {
                return \chr($c);
            }
            if (0x800 > $c) {
                return \chr(0xC0 | $c >> 6).\chr(0x80 | $c & 0x3F);
            }
            if (0x10000 > $c) {
                return \chr(0xE0 | $c >> 12).\chr(0x80 | $c >> 6 & 0x3F).\chr(0x80 | $c & 0x3F);
            }

            return \chr(0xF0 | $c >> 18).\chr(0x80 | $c >> 12 & 0x3F).\chr(0x80 | $c >> 6 & 0x3F).\chr(0x80 | $c & 0x3F);
        }, $value);
    }
}
