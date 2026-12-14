<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Finder;

/**
 * Gitignore matches against text.
 *
 * @author Michael Voříšek <vorismi3@fel.cvut.cz>
 * @author Ahmed Abdou <mail@ahmd.io>
 */
class Gitignore
{
    // git's character classes only match ASCII characters, and its "space" class matches neither vertical tabs nor form feeds
    private const CHARACTER_CLASSES = [
        'alnum' => '0-9A-Za-z',
        'alpha' => 'A-Za-z',
        'blank' => '\t\x20',
        'cntrl' => '\x00-\x1F\x7F',
        'digit' => '0-9',
        'graph' => '\x21-\x7E',
        'lower' => 'a-z',
        'print' => '\x20-\x7E',
        'punct' => '\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E',
        'space' => '\t\n\r\x20',
        'upper' => 'A-Z',
        'xdigit' => '0-9A-Fa-f',
    ];

    // an item of a bracket expression: a [:class:], or a character optionally followed by "-" and the end of a range
    private const BRACKET_ITEM = '(?>\[:[^\]]*:\]|(?:\\\\.|[^\\\\])(?:-(?:\\\\.|[^\\\\\]]))?)';

    /**
     * Returns a regexp which is the equivalent of the gitignore pattern.
     *
     * Format specification: https://git-scm.com/docs/gitignore#_pattern_format
     */
    public static function toRegex(string $gitignoreFileContent): string
    {
        return self::buildRegex($gitignoreFileContent, false);
    }

    public static function toRegexMatchingNegatedPatterns(string $gitignoreFileContent): string
    {
        return self::buildRegex($gitignoreFileContent, true);
    }

    private static function buildRegex(string $gitignoreFileContent, bool $inverted): string
    {
        // git skips a UTF-8 BOM at the start of the file
        $gitignoreLines = preg_split('~^\xEF\xBB\xBF|\r\n?|\n~', $gitignoreFileContent);

        $res = self::lineToRegex('');
        $alternatives = [];
        foreach ($gitignoreLines as $line) {
            // only a line starting with "#" is a comment, and only trailing spaces are stripped
            if (str_starts_with($line, '#')) {
                continue;
            }

            $line = preg_replace('~(?<!\\\\)((?:\\\\\\\\)*+) +$~', '$1', $line);

            if (str_starts_with($line, '!')) {
                $line = substr($line, 1);
                $isNegative = true;
            } else {
                $isNegative = false;
            }

            if ('' !== $line) {
                if ($isNegative xor $inverted) {
                    // a negative pattern only cancels the patterns before it, so it opens a new nesting level
                    $res = '(?!'.self::lineToRegex($line).'$)'.self::alternate($res, $alternatives);
                } else {
                    $alternatives[] = self::lineToRegex($line);
                }
            }
        }

        return '~^(?:'.self::alternate($res, $alternatives).')~s';
    }

    /**
     * Consecutive patterns share a single group, so deep nesting stays proportional to the number of negative patterns.
     *
     * @param list<string> $alternatives
     */
    private static function alternate(string $res, array &$alternatives): string
    {
        if (!$alternatives) {
            return $res;
        }

        $regex = '(?:'.$res.'|'.implode('|', $alternatives).')';
        $alternatives = [];

        return $regex;
    }

    private static function lineToRegex(string $gitignoreLine): string
    {
        if ('' === $gitignoreLine) {
            return '$f'; // always false
        }

        $slashPos = strpos($gitignoreLine, '/');
        if (false !== $slashPos && \strlen($gitignoreLine) - 1 !== $slashPos) {
            if (0 === $slashPos) {
                $gitignoreLine = substr($gitignoreLine, 1);
            }
            $isAbsolute = true;
        } else {
            $isAbsolute = false;
        }

        $regex = '';
        // bracket expressions are read as git's wildmatch.c does: a "]" right after "[", "[!" or "[^" is a character, not the end
        foreach (preg_split('~(\\\\.|\[[!^]?+'.self::BRACKET_ITEM.'(?:(?!\])'.self::BRACKET_ITEM.')*+\])~s', $gitignoreLine, -1, \PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
            if (!($i % 2)) {
                if (str_contains($part, '[') || str_ends_with($part, '\\')) {
                    return '$f'; // an unterminated bracket expression or a trailing backslash never matches
                }
                $regex .= preg_quote($part, '~');
            } elseif ('\\' === $part[0]) {
                // escaped characters are written in hex so that the replacements below leave them alone
                $regex .= \sprintf('\x%02X', \ord($part[1]));
            } elseif (null === $part = self::bracketToRegex($part)) {
                return '$f'; // an unknown character class never matches
            } else {
                $regex .= $part;
            }
        }
        // consecutive asterisks only match slashes when they form a whole path segment
        $regex = preg_replace('~(?<=^|/|\\\\x2F)(?:(?:\\\\\*){2,}(/|$|(?=\\\\x2F)))+~', '(?:(?:(?!//).(?<!//))+$1)?', $regex);
        $regex = preg_replace('~(?:\\\\\*)+~', '[^/]*', $regex);
        $regex = preg_replace('~\\\\\?~', '[^/]', $regex);

        return ($isAbsolute ? '' : '(?:[^/]+/)*')
            .$regex
            .(!str_ends_with($gitignoreLine, '/') ? '(?:$|/)' : '');
    }

    /**
     * Reads a bracket expression as git's wildmatch.c does, or returns null when it uses an unknown character class.
     *
     * A range that ends before its start only matches its start, and no bracket expression matches a slash.
     */
    private static function bracketToRegex(string $bracket): ?string
    {
        $isNegated = '!' === $bracket[1] || '^' === $bracket[1];
        $isKnown = true;

        $class = preg_replace_callback('~\[:([^\]]*):\]|(\\\\?+.)(?:-(\\\\?+.))?~s', static function (array $m) use (&$isKnown): string {
            if (!isset($m[2])) {
                $isKnown = $isKnown && isset(self::CHARACTER_CLASSES[$m[1]]);

                return self::CHARACTER_CLASSES[$m[1]] ?? '';
            }

            $from = \ord($m[2][-1]);
            $to = isset($m[3]) ? \ord($m[3][-1]) : $from;

            return $from < $to ? \sprintf('\x%02X-\x%02X', $from, $to) : \sprintf('\x%02X', $from);
        }, substr($bracket, $isNegated ? 2 : 1, -1));

        return $isKnown ? '(?!/)['.($isNegated ? '^' : '').$class.']' : null;
    }
}
