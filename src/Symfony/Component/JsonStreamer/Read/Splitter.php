<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Read;

use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;

/**
 * Splits collections to retrieve the offset and length of each element.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 */
final class Splitter
{
    private const NESTING_CHARS = ['{' => true, '[' => true];
    // nested collections smaller than this are read again rather than tracked
    private const MIN_TRACKED_LENGTH = 512;
    // 64-bit format codes are not available on 32-bit PHP
    private const PACK_FORMAT = 8 === \PHP_INT_SIZE ? 'q3' : 'l3';
    private const PACK_SIZE = 3 * \PHP_INT_SIZE;
    private const UNNESTING_CHARS = ['}' => true, ']' => true];

    private static ?Lexer $lexer = null;

    /**
     * @param resource   $stream
     * @param array|null $nested what a previous split returned about the collection, to track and skip its nested collections, for internal use only
     */
    public static function splitList($stream, int $offset = 0, ?int $length = null, ?array $nested = null): ?\Iterator
    {
        $lexer = self::$lexer ??= new Lexer();
        $tokens = $lexer->getTokens($stream, $offset, $length, null !== ($skipped = self::getSkippedCollection($nested)) ? [$skipped[0], $skipped[1]] : null);

        if ('null' === $tokens->current()[0] && 1 === iterator_count($tokens)) {
            return null;
        }

        return self::createListBoundaries($tokens, $nested);
    }

    /**
     * Splits either a list or a dict, depending on the JSON value.
     *
     * @param resource   $stream
     * @param array|null $nested what a previous split returned about the collection, to track and skip its nested collections, for internal use only
     */
    public static function splitCollection($stream, int $offset = 0, ?int $length = null, ?array $nested = null): ?\Iterator
    {
        $lexer = self::$lexer ??= new Lexer();
        $tokens = $lexer->getTokens($stream, $offset, $length, null !== ($skipped = self::getSkippedCollection($nested)) ? [$skipped[0], $skipped[1]] : null);

        if ('null' === $tokens->current()[0] && 1 === iterator_count($tokens)) {
            return null;
        }

        return '[' === $tokens->current()[0] ? self::createListBoundaries($tokens, $nested) : self::createDictBoundaries($tokens, $nested);
    }

    /**
     * @param resource   $stream
     * @param array|null $nested what a previous split returned about the collection, to track and skip its nested collections, for internal use only
     */
    public static function splitDict($stream, int $offset = 0, ?int $length = null, ?array $nested = null): ?\Iterator
    {
        $lexer = self::$lexer ??= new Lexer();
        $tokens = $lexer->getTokens($stream, $offset, $length, null !== ($skipped = self::getSkippedCollection($nested)) ? [$skipped[0], $skipped[1]] : null);

        if ('null' === $tokens->current()[0] && 1 === iterator_count($tokens)) {
            return null;
        }

        return self::createDictBoundaries($tokens, $nested);
    }

    /**
     * @param \Iterator<array{0: string, 1: int}> $tokens
     *
     * @return \Iterator<array{0: int, 1: int, 2?: array}>
     */
    private static function createListBoundaries(\Iterator $tokens, ?array $nested = null): \Iterator
    {
        $level = 0;
        $frames = null !== $nested ? self::createTracker($nested) : [];
        $element = [];

        foreach ($tokens as $i => $token) {
            if (0 === $i) {
                continue;
            }

            [$value, $position] = $token;
            $offset ??= $position;

            if (isset(self::NESTING_CHARS[$value])) {
                ++$level;

                if (null !== $nested) {
                    self::openCollection($frames, $position);
                }

                continue;
            }

            if (isset(self::UNNESTING_CHARS[$value])) {
                --$level;

                if (null !== $nested && $frames['starts']) {
                    $element = self::closeCollection($frames, $position) ?? $element;
                }

                continue;
            }

            if (0 !== $level) {
                continue;
            }

            if (',' === $value) {
                if (($length = $position - $offset) > 0) {
                    yield null !== $nested ? [$offset, $length, $element] : [$offset, $length];
                }

                $offset = null;
                $element = [];
            }
        }

        if (-1 !== $level || !isset($value, $offset, $position) || ']' !== $value) {
            throw new UnexpectedValueException('JSON is not valid.');
        }

        if (($length = $position - $offset) > 0) {
            yield null !== $nested ? [$offset, $length, $element] : [$offset, $length];
        }
    }

    /**
     * @param \Iterator<array{0: string, 1: int}> $tokens
     *
     * @return \Iterator<string, array{0: int, 1: int, 2?: array}>
     */
    private static function createDictBoundaries(\Iterator $tokens, ?array $nested = null): \Iterator
    {
        $level = 0;
        $offset = 0;
        $firstValueToken = false;
        $key = null;
        $frames = null !== $nested ? self::createTracker($nested) : [];
        $element = [];

        foreach ($tokens as $i => $token) {
            if (0 === $i) {
                continue;
            }

            $value = $token[0];
            $position = $token[1];

            if ($firstValueToken) {
                $firstValueToken = false;
                $offset = $position;
            }

            if (isset(self::NESTING_CHARS[$value])) {
                ++$level;

                if (null !== $nested) {
                    self::openCollection($frames, $position);
                }

                continue;
            }

            if (isset(self::UNNESTING_CHARS[$value])) {
                --$level;

                if (null !== $nested && $frames['starts']) {
                    $element = self::closeCollection($frames, $position) ?? $element;
                }

                continue;
            }

            if (0 !== $level) {
                continue;
            }

            if (':' === $value) {
                $firstValueToken = true;

                continue;
            }

            if (',' === $value) {
                if (null !== $key && ($length = $position - $offset) > 0) {
                    yield $key => null !== $nested ? [$offset, $length, $element] : [$offset, $length];
                }

                $key = null;
                $element = [];

                continue;
            }

            if (null === $key) {
                $key = json_decode($value);
            }
        }

        // "json_encode()" writes an empty dict as "[]"
        if (-1 !== $level || !isset($value, $position) || ('}' !== $value && 1 !== $i)) {
            throw new UnexpectedValueException('JSON is not valid.');
        }

        if (null !== $key && ($length = $position - $offset) > 0) {
            yield $key => null !== $nested ? [$offset, $length, $element] : [$offset, $length];
        }
    }

    /**
     * Tells if a JSON value is a list rather than an object, without reading it entirely.
     *
     * @param resource $stream
     *
     * @internal
     */
    public static function isList($stream, int $offset, ?int $length): bool
    {
        $lexer = self::$lexer ??= new Lexer();

        return '[' === $lexer->getTokens($stream, $offset, $length)->current()[0];
    }

    /**
     * Tells if the keys of a JSON object are "0", "1", and so on, which "json_decode" turns into a list.
     *
     * @param resource $stream
     *
     * @internal
     */
    public static function hasListKeys($stream, int $offset, ?int $length, array $nested): bool
    {
        $index = 0;

        foreach (self::splitDict($stream, $offset, $length, $nested) ?? [] as $key => $boundaries) {
            if ((string) $index++ !== $key) {
                return false;
            }
        }

        return true;
    }

    /**
     * The collections nested in a split one are tracked to be skipped when they are split in turn,
     * as reading them again at each level would make the cost grow with the depth.
     *
     * A tracked collection is described by its heavy path, the largest collection nested in it, then the largest one
     * nested in that one, and so on, packed as [offset, length, depth] from the deepest to the shallowest, along with
     * the count of packed entries that belong to it and its own depth. Splitting it skips the shallowest entry,
     * which is then described by the same heavy path, without its last entry.
     *
     * Only the offsets of the open collections are kept for each level, the other values only for the levels
     * where a nested collection was closed already, so that deep collections cost little.
     *
     * @param array{0: string, 1: int, 2: int}|array{} $nested
     *
     * @return array{skipped: list<int|string>|null, starts: list<int>, paths: array<int, string>, lengths: array<int, int>, depths: array<int, int>}
     */
    private static function createTracker(array $nested): array
    {
        return ['skipped' => self::getSkippedCollection($nested), 'starts' => [], 'paths' => [], 'lengths' => [], 'depths' => []];
    }

    /**
     * @param array{skipped: list<int|string>|null, starts: list<int>, paths: array<int, string>, lengths: array<int, int>, depths: array<int, int>} $tracker
     */
    private static function openCollection(array &$tracker, int $position): void
    {
        $tracker['starts'][] = $position;
    }

    /**
     * @param array{skipped: list<int|string>|null, starts: list<int>, paths: array<int, string>, lengths: array<int, int>, depths: array<int, int>} $tracker
     *
     * @return array{0: string, 1: int, 2: int}|null the description of the collection when it is an element of the split one
     */
    private static function closeCollection(array &$tracker, int $position): ?array
    {
        $level = \count($tracker['starts']) - 1;
        $start = array_pop($tracker['starts']);
        $path = $tracker['paths'][$level] ?? '';
        $depth = ($tracker['depths'][$level] ?? 0) + 1;
        unset($tracker['paths'][$level], $tracker['lengths'][$level], $tracker['depths'][$level]);

        if (null !== $tracker['skipped'] && $start === $tracker['skipped'][0]) {
            return [$tracker['skipped'][3], $tracker['skipped'][4] - 1, $tracker['skipped'][2]];
        }

        if (0 === $level) {
            return [$path, intdiv(\strlen($path), self::PACK_SIZE), $depth];
        }

        $parent = $level - 1;
        $tracker['depths'][$parent] = max($tracker['depths'][$parent] ?? 0, $depth);

        if (($length = $position + 1 - $start) >= self::MIN_TRACKED_LENGTH && $length > ($tracker['lengths'][$parent] ?? 0)) {
            $path .= pack(self::PACK_FORMAT, $start, $length, $depth);
            $tracker['paths'][$parent] = $path;
            $tracker['lengths'][$parent] = $length;
        }

        return null;
    }

    /**
     * @return list<int|string>|null the offset, the length and the depth of the collection to skip, then the heavy path and the count of its entries
     */
    private static function getSkippedCollection(?array $nested): ?array
    {
        if (!($nested[1] ?? 0)) {
            return null;
        }

        return [...array_values(unpack(self::PACK_FORMAT, $nested[0], ($nested[1] - 1) * self::PACK_SIZE)), $nested[0], $nested[1]];
    }
}
