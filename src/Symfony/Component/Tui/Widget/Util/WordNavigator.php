<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Widget\Util;

use Symfony\Component\Tui\Ansi\AnsiUtils;

/**
 * Grapheme-aware word navigation for text editing.
 *
 * Provides cursor movement logic: skip whitespace, then skip a punctuation run
 * or a word run. Both InputWidget and EditorWidget delegate to this class for
 * within-line word navigation.
 *
 * @experimental
 *
 * @internal
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class WordNavigator
{
    // Printable ASCII characters matched by AnsiUtils::isPunctuation().
    private const string ASCII_PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\\]^`{|}~';

    /**
     * Returns the new cursor position after moving one word backward within
     * the given text. The cursor is a byte offset.
     *
     * Algorithm: skip trailing whitespace, then skip a punctuation run or a
     * word-character run.
     */
    public static function skipWordBackward(string $text, int $cursor): int
    {
        if (0 === $cursor) {
            return 0;
        }

        $beforeCursor = substr($text, 0, $cursor);
        if (0 < $cursor && $cursor <= \strlen($text) && !preg_match('/[^\x20-\x7E]/', $beforeCursor)) {
            while (0 < $cursor && ' ' === $text[$cursor - 1]) {
                --$cursor;
            }

            if (0 === $cursor) {
                return 0;
            }

            $punctuation = str_contains(self::ASCII_PUNCTUATION, $text[$cursor - 1]);
            while (0 < $cursor && ' ' !== $text[$cursor - 1] && $punctuation === str_contains(self::ASCII_PUNCTUATION, $text[$cursor - 1])) {
                --$cursor;
            }

            return $cursor;
        }

        if (false === $graphemes = grapheme_str_split($beforeCursor)) {
            return $cursor;
        }

        $newCursor = $cursor;

        // Skip trailing whitespace
        while ($graphemes && AnsiUtils::isWhitespace(end($graphemes))) {
            $newCursor -= \strlen(array_pop($graphemes));
        }

        if ($graphemes) {
            /** @var string $lastGrapheme */
            $lastGrapheme = end($graphemes);
            if (AnsiUtils::isPunctuation($lastGrapheme)) {
                // Skip punctuation run
                while ($graphemes && AnsiUtils::isPunctuation(end($graphemes))) {
                    $newCursor -= \strlen(array_pop($graphemes));
                }
            } else {
                // Skip word run
                $cjk = self::isCjk($lastGrapheme);
                while ($graphemes
                    && !AnsiUtils::isWhitespace(end($graphemes))
                    && !AnsiUtils::isPunctuation(end($graphemes))
                    && $cjk === self::isCjk(end($graphemes))) {
                    $newCursor -= \strlen(array_pop($graphemes));
                }
            }
        }

        return max(0, $newCursor);
    }

    /**
     * Returns the new cursor position after moving one word forward within
     * the given text. The cursor is a byte offset.
     *
     * Algorithm: skip leading whitespace, then skip a punctuation run or a
     * word-character run.
     */
    public static function skipWordForward(string $text, int $cursor): int
    {
        $textLength = \strlen($text);
        if ($cursor >= $textLength) {
            return $cursor;
        }

        if (0 <= $cursor && !preg_match('/[^\x20-\x7E]/', $text, offset: $cursor)) {
            $cursor += strspn($text, ' ', $cursor);
            if ($cursor === $textLength) {
                return $cursor;
            }

            return $cursor + (str_contains(self::ASCII_PUNCTUATION, $text[$cursor])
                ? strspn($text, self::ASCII_PUNCTUATION, $cursor)
                : strcspn($text, ' '.self::ASCII_PUNCTUATION, $cursor));
        }

        if (false === $graphemes = grapheme_str_split(substr($text, $cursor))) {
            return $cursor;
        }

        $newCursor = $cursor;
        $index = 0;
        $count = \count($graphemes);

        // Skip leading whitespace
        while ($index < $count && AnsiUtils::isWhitespace($graphemes[$index])) {
            $newCursor += \strlen($graphemes[$index]);
            ++$index;
        }

        if ($index < $count) {
            if (AnsiUtils::isPunctuation($graphemes[$index])) {
                // Skip punctuation run
                while ($index < $count && AnsiUtils::isPunctuation($graphemes[$index])) {
                    $newCursor += \strlen($graphemes[$index]);
                    ++$index;
                }
            } else {
                // Skip word run
                $cjk = self::isCjk($graphemes[$index]);
                while ($index < $count) {
                    $segment = $graphemes[$index];
                    if (AnsiUtils::isWhitespace($segment) || AnsiUtils::isPunctuation($segment) || $cjk !== self::isCjk($segment)) {
                        break;
                    }
                    $newCursor += \strlen($segment);
                    ++$index;
                }
            }
        }

        return $newCursor;
    }

    /**
     * A CJK word ends where the text switches to another script.
     *
     * For instance, "hello世界" and "API를" both hold two words, as with Unicode word boundaries.
     */
    private static function isCjk(string $grapheme): bool
    {
        return preg_match('/^[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}]/u', $grapheme);
    }
}
