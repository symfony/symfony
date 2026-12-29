<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\String\Tests;

use Symfony\Component\String\AbstractString;
use Symfony\Component\String\CodePointString;

class CodePointStringTest extends AbstractUnicodeTestCase
{
    protected static function createFromString(string $string): AbstractString
    {
        return new CodePointString($string);
    }

    public static function provideLength(): array
    {
        return array_merge(
            parent::provideLength(),
            [
                // 8 instead of 5 if it were processed as a grapheme cluster
                [8, 'अनुच्छेद'],
            ]
        );
    }

    public static function provideBytesAt(): array
    {
        return array_merge(
            parent::provideBytesAt(),
            [
                [[0x61], "Spa\u{0308}ßchen", 2],
                [[0xCC, 0x88], "Spa\u{0308}ßchen", 3],
                [[0xE0, 0xA5, 0x8D], 'नमस्ते', 3],
            ]
        );
    }

    public static function provideCodePointsAt(): array
    {
        return array_merge(
            parent::provideCodePointsAt(),
            [
                [[0x61], "Spa\u{0308}ßchen", 2],
                [[0x0308], "Spa\u{0308}ßchen", 3],
                [[0x1F600], "😀a\u{0308}", -3],
                [[0x61], "😀a\u{0308}", -2],
                [[0x0308], "😀a\u{0308}", -1],
                [[0x094D], 'नमस्ते', 3],
            ]
        );
    }

    public static function provideEndsWith(): array
    {
        return array_merge(
            parent::provideEndsWith(),
            [
                [true, "a\r\n", "\n"],
                [true, "xq\u{0301}", "\u{0301}"],
                [true, "\u{1F469}\u{200D}\u{1F4BB}", "\u{1F4BB}"],
                [true, "\u{1F1EB}\u{1F1F7}", "\u{1F1F7}"],
            ]
        );
    }

    public static function provideTrimStart(): array
    {
        return array_merge(
            parent::provideTrimStart(),
            [
                ["\u{0301}a", "q\u{0301}a", 'q'],
                ["\u{0301}x", "  \u{0301}x", null],
            ]
        );
    }
}
