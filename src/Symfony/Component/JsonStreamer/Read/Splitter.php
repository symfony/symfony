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

use Symfony\Component\JsonStreamer\Exception\InvalidStreamException;
use Symfony\Component\JsonStreamer\Exception\RuntimeException;

/**
 * Splits collections to retrieve the offset and length of each element.
 *
 * Only the structure of the split collection is validated. Elements are validated when decoded.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 */
final class Splitter
{
    private const CHUNK_LENGTH = 65536;
    private const MAX_DEPTH = 512;
    // nested collections smaller than this are read again rather than tracked
    private const MIN_TRACKED_LENGTH = 512;
    // 64-bit format codes are not available on 32-bit PHP
    private const PACK_FORMAT = 8 === \PHP_INT_SIZE ? 'q2' : 'l2';
    private const PACK_SIZE = 2 * \PHP_INT_SIZE;
    private const WHITESPACES = " \t\n\r";
    private const DELIMITERS = " \t\n\r\"{}[],:";
    private const NESTED_STRINGS_PATTERN = '/(?:[^"{}\[\]]++|"(?:[^"\\\\]++|\\\\.)*+")*+/As';

    private const EXPECT_VALUE = 1;
    private const EXPECT_VALUE_OR_END = 2;
    private const EXPECT_KEY = 3;
    private const EXPECT_KEY_OR_END = 4;
    private const EXPECT_COLON = 5;
    private const EXPECT_SEPARATOR = 6;
    private const EXPECT_END = 7;

    private static ?array $hashOptions = null;

    /**
     * @param resource   $stream
     * @param array|null $nested what a previous split returned about the collection, to track and skip its nested collections, for internal use only
     *
     * @return \Iterator<int, array{0: int, 1: int, 2?: array}>|null
     */
    public static function splitList($stream, int $offset = 0, ?int $length = null, ?array $nested = null): ?\Iterator
    {
        return self::split($stream, $offset, $length, false, $nested);
    }

    /**
     * @param resource   $stream
     * @param array|null $nested what a previous split returned about the collection, to track and skip its nested collections, for internal use only
     *
     * @return \Iterator<array-key, array{0: int, 1: int, 2?: array}>|null
     */
    public static function splitCollection($stream, int $offset = 0, ?int $length = null, ?array $nested = null): ?\Iterator
    {
        return self::split($stream, $offset, $length, null, $nested);
    }

    /**
     * @param resource   $stream
     * @param array|null $nested what a previous split returned about the collection, to track and skip its nested collections, for internal use only
     *
     * @return \Iterator<string, array{0: int, 1: int, 2?: array}>|null
     */
    public static function splitDict($stream, int $offset = 0, ?int $length = null, ?array $nested = null): ?\Iterator
    {
        return self::split($stream, $offset, $length, true, $nested);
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
        return '[' === self::getFirstChar($stream, $offset, $length);
    }

    /**
     * Splits a collection and decodes each of its elements with "json_decode".
     *
     * @param resource $stream
     *
     * @return \Iterator<array-key, mixed>|null
     *
     * @internal
     */
    public static function decodeCollection($stream, int $offset, ?int $length, ?bool $dict): ?\Iterator
    {
        return self::split($stream, $offset, $length, $dict, null, true);
    }

    /**
     * Tells if the keys of a valid JSON object are "0", "1", and so on, which "json_decode" turns into a list.
     *
     * @param resource $stream
     *
     * @internal
     */
    public static function hasListKeys($stream, int $offset, ?int $length, array $nested): bool
    {
        $index = 0;

        try {
            foreach (self::splitDict($stream, $offset, $length, $nested) ?? [] as $key => $boundaries) {
                if ((string) $index++ !== $key) {
                    return false;
                }
            }
        } catch (InvalidStreamException) {
            // unlike the splitter, "json_decode" accepts duplicated keys
            return array_is_list(Decoder::decodeStream($stream, $offset, $length));
        }

        return true;
    }

    /**
     * @param resource $stream
     */
    private static function split($stream, int $offset, ?int $length, ?bool $dict, ?array $nested, bool $decode = false): ?\Iterator
    {
        // non-seekable streams cannot be read twice, so their root is checked eagerly
        if (stream_get_meta_data($stream)['seekable']) {
            $opening = self::getFirstChar($stream, $offset, $length);

            if ((($dict ?? '{' === $opening) ? '{' : '[') === $opening) {
                return self::scan($stream, $offset, $length, $nested, $opening, $decode);
            }
        }

        $scan = self::scan($stream, $offset, $length, $nested, null, $decode);
        $opening = $scan->current();

        if ('null' === $opening) {
            $scan->next();

            return null;
        }

        if ((($dict ?? '{' === $opening) ? '{' : '[') !== $opening) {
            // "json_encode()" writes an empty dict as "[]"
            if ($dict && '[' === $opening) {
                $scan->next();

                if (!$scan->valid()) {
                    return new \EmptyIterator();
                }
            }

            // scalars are not read entirely, so a malformed one is reported by its first char
            $message = match ($opening[0]) {
                '{' => 'Unexpected JSON object, expected a JSON array.',
                '[' => 'Unexpected JSON array, expected a JSON object.',
                '"' => match ($dict) {
                    true => 'Unexpected JSON string, expected a JSON object.',
                    false => 'Unexpected JSON string, expected a JSON array.',
                    null => 'Unexpected JSON string, expected a JSON array or object.',
                },
                't', 'f' => match ($dict) {
                    true => 'Unexpected JSON boolean, expected a JSON object.',
                    false => 'Unexpected JSON boolean, expected a JSON array.',
                    null => 'Unexpected JSON boolean, expected a JSON array or object.',
                },
                '-', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' => match ($dict) {
                    true => 'Unexpected JSON number, expected a JSON object.',
                    false => 'Unexpected JSON number, expected a JSON array.',
                    null => 'Unexpected JSON number, expected a JSON array or object.',
                },
                default => 'JSON is not valid.',
            };

            throw new InvalidStreamException($message);
        }

        return self::createBoundaries($scan);
    }

    /**
     * @param \Generator<array-key|null, mixed> $scan
     */
    private static function createBoundaries(\Generator $scan): \Iterator
    {
        for ($scan->next(); $scan->valid(); $scan->next()) {
            yield $scan->key() => $scan->current();
        }
    }

    /**
     * @param resource $stream
     */
    private static function getFirstChar($stream, int $offset, ?int $length): ?string
    {
        while (null === $length || $length > 0) {
            if (false === $chunk = stream_get_contents($stream, min(64, $length ?? 64), $offset)) {
                throw new RuntimeException('Failed to read JSON stream.');
            }

            if ('' === $chunk) {
                return null;
            }

            if (($i = strspn($chunk, self::WHITESPACES)) < \strlen($chunk)) {
                return $chunk[$i];
            }

            $offset += $i;
            $length = null === $length ? null : $length - $i;
        }

        return null;
    }

    /**
     * Yields the boundaries or decoded values of the root collection elements, preceded by the root token if $opening is null.
     *
     * When $nested is given, the boundaries of each element come with the description of the element, see createTracker().
     *
     * @param resource $stream
     *
     * @return \Generator<array-key|null, mixed>
     */
    private static function scan($stream, int $offset, ?int $length, ?array $nested = null, ?string $opening = null, bool $decode = false): \Generator
    {
        $decodeFromChunk = $decode && null !== $opening;
        $depth = $index = 0;
        $expected = self::EXPECT_VALUE;
        $inString = $escaping = false;
        $dict = false;
        $rootToken = $rawKey = $key = null;
        $keys = $closers = [];
        $valueStart = 0;
        $tracker = null !== $nested ? self::createTracker($nested) : null;
        $element = [];

        foreach (null !== ($skipped = $tracker['skipped'] ?? null) ? self::getChunksAround($stream, $offset, $length, $skipped[0], $skipped[1]) : self::getChunks($stream, $offset, $length) as $chunkOffset => $chunk) {
            $chunkLength = \strlen($chunk);
            $i = 0;

            while ($i < $chunkLength) {
                if ($inString) {
                    if ($escaping) {
                        if (null !== $rawKey) {
                            $rawKey .= $chunk[$i];
                        }

                        $escaping = false;
                        ++$i;

                        continue;
                    }

                    $span = strcspn($chunk, '"\\', $i);
                    if (null !== $rawKey) {
                        $rawKey .= substr($chunk, $i, $span);
                    }

                    if (($i += $span) >= $chunkLength) {
                        break;
                    }

                    if ('\\' === $chunk[$i++]) {
                        if (null !== $rawKey) {
                            $rawKey .= '\\';
                        }

                        $escaping = true;

                        continue;
                    }

                    $inString = false;

                    if (null !== $rawKey) {
                        $key = self::decodeKey($rawKey);
                        // keys of a PHP array can be chosen to share a bucket, hashes with a random seed cannot
                        $keyHash = hash('xxh128', $key, true, self::$hashOptions ??= ['seed' => random_int(\PHP_INT_MIN, \PHP_INT_MAX)]);

                        if (isset($keys[$keyHash])) {
                            throw new InvalidStreamException(\sprintf('Got "%s" dict key twice.', $rawKey));
                        }

                        $keys[$keyHash] = true;
                        $rawKey = null;
                        $expected = self::EXPECT_COLON;
                    }

                    continue;
                }

                if (null !== $rootToken) {
                    $span = strcspn($chunk, self::DELIMITERS, $i);
                    $rootToken .= substr($chunk, $i, $span);

                    // the only valid scalar root for a collection is "null", so any other is yielded for "split()" to report it
                    if (\strlen($rootToken) > 4) {
                        yield $rootToken;

                        return;
                    }

                    if (($i += $span) >= $chunkLength) {
                        break;
                    }

                    yield $rootToken;

                    $rootToken = null;
                    $expected = self::EXPECT_END;

                    continue;
                }

                if ($depth > 1) {
                    if (($i += strcspn($chunk, '"{}[]', $i)) >= $chunkLength) {
                        break;
                    }
                } elseif (1 === $depth) {
                    $span = strcspn($chunk, '"{}[],:', $i);

                    if ($span && ($whitespaces = strspn($chunk, self::WHITESPACES, $i, $span)) < $span) {
                        $start = $i + $whitespaces;

                        if (self::EXPECT_VALUE === $expected || self::EXPECT_VALUE_OR_END === $expected) {
                            $valueStart = $chunkOffset + $start;
                            $expected = self::EXPECT_SEPARATOR;
                        } elseif (self::EXPECT_KEY === $expected || self::EXPECT_KEY_OR_END === $expected) {
                            throw new InvalidStreamException(\sprintf('Expected dict key, but got "%s".', self::getToken($chunk, $start)));
                        } elseif (self::EXPECT_SEPARATOR !== $expected) {
                            throw new InvalidStreamException(\sprintf('Unexpected "%s" token.', self::getToken($chunk, $start)));
                        }
                    }

                    if (($i += $span) >= $chunkLength) {
                        break;
                    }
                } else {
                    if (($i += strspn($chunk, self::WHITESPACES, $i)) >= $chunkLength) {
                        break;
                    }

                    if (null !== $opening && self::EXPECT_VALUE === $expected && $opening !== $chunk[$i]) {
                        throw new InvalidStreamException('JSON is not valid.');
                    }

                    if (false === strpbrk($chunk[$i], '"{}[],:')) {
                        if (self::EXPECT_END === $expected) {
                            throw new InvalidStreamException(\sprintf('Expected end, but got "%s".', self::getToken($chunk, $i)));
                        }

                        $rootToken = '';

                        continue;
                    }
                }

                $char = $chunk[$i];
                $position = $chunkOffset + $i++;

                if ($depth > 1) {
                    if ('"' === $char) {
                        // skip the string and everything up to the next bracket in one go (following complete strings included);
                        // a string cut by the chunk end, or a PCRE failure, falls back to the string state
                        if (preg_match(self::NESTED_STRINGS_PATTERN, $chunk, $matches, 0, $i - 1) && '' !== $matches[0]) {
                            $i += \strlen($matches[0]) - 1;
                        } else {
                            $inString = true;
                        }
                    } elseif ('{' !== $char && '[' !== $char) {
                        if (array_pop($closers) !== $char) {
                            throw new InvalidStreamException(\sprintf('Unexpected "%s" token.', $char));
                        }

                        --$depth;

                        if (null !== $tracker) {
                            $element = self::closeCollection($tracker, $position) ?? $element;
                        }
                    } elseif (++$depth >= self::MAX_DEPTH) {
                        throw new InvalidStreamException(\sprintf('Maximum stack depth of %d exceeded.', self::MAX_DEPTH));
                    } else {
                        $closers[] = '{' === $char ? '}' : ']';

                        if (null !== $tracker) {
                            $tracker['starts'][] = $position;
                        }
                    }

                    continue;
                }

                if (0 === $depth) {
                    if (self::EXPECT_END === $expected && '"' === $char) {
                        throw new InvalidStreamException(\sprintf('Expected end, but got "%s".', self::getToken($chunk, $i - 1)));
                    }

                    if (self::EXPECT_END === $expected || !\in_array($char, ['{', '[', '"'], true)) {
                        throw new InvalidStreamException(\sprintf('Unexpected "%s" token.', $char));
                    }

                    if (null === $opening) {
                        yield $char;
                    }

                    if ('"' === $char) {
                        return;
                    }

                    $depth = 1;
                    $dict = '{' === $char;
                    $expected = $dict ? self::EXPECT_KEY_OR_END : self::EXPECT_VALUE_OR_END;

                    continue;
                }

                switch ($char) {
                    case '"':
                        if (self::EXPECT_KEY === $expected || self::EXPECT_KEY_OR_END === $expected) {
                            $rawKey = '';
                        } elseif (self::EXPECT_VALUE === $expected || self::EXPECT_VALUE_OR_END === $expected) {
                            $valueStart = $position;
                            $expected = self::EXPECT_SEPARATOR;
                        } else {
                            throw new InvalidStreamException(\sprintf('Unexpected "%s" token.', self::getToken($chunk, $i - 1)));
                        }

                        $inString = true;

                        break;

                    case '{':
                    case '[':
                        if (self::EXPECT_VALUE !== $expected && self::EXPECT_VALUE_OR_END !== $expected) {
                            throw new InvalidStreamException(\sprintf('Unexpected "%s" token.', $char));
                        }

                        $valueStart = $position;
                        $expected = self::EXPECT_SEPARATOR;
                        $depth = 2;
                        $closers = ['{' === $char ? '}' : ']'];

                        if (null !== $tracker) {
                            $tracker['starts'][] = $position;
                        }

                        break;

                    case '}':
                    case ']':
                        if (($dict ? '}' : ']') !== $char || !\in_array($expected, [self::EXPECT_SEPARATOR, self::EXPECT_VALUE_OR_END, self::EXPECT_KEY_OR_END], true)) {
                            throw new InvalidStreamException(\sprintf('Unexpected "%s" token.', $char));
                        }

                        if (self::EXPECT_SEPARATOR === $expected) {
                            yield ($dict ? $key : $index++) => $decode
                                ? ($decodeFromChunk && $valueStart >= $chunkOffset ? Decoder::decodeStreamContents(substr($chunk, $valueStart - $chunkOffset, $position - $valueStart)) : Decoder::decodeStream($stream, $valueStart, $position - $valueStart))
                                : (null !== $tracker ? [$valueStart, $position - $valueStart, $element] : [$valueStart, $position - $valueStart]);
                        }

                        $depth = 0;
                        $expected = self::EXPECT_END;

                        break;

                    case ',':
                        if (self::EXPECT_SEPARATOR !== $expected) {
                            throw new InvalidStreamException(\sprintf('Unexpected "%s" token.', $char));
                        }

                        yield ($dict ? $key : $index++) => $decode
                            ? ($decodeFromChunk && $valueStart >= $chunkOffset ? Decoder::decodeStreamContents(substr($chunk, $valueStart - $chunkOffset, $position - $valueStart)) : Decoder::decodeStream($stream, $valueStart, $position - $valueStart))
                            : (null !== $tracker ? [$valueStart, $position - $valueStart, $element] : [$valueStart, $position - $valueStart]);

                        $expected = $dict ? self::EXPECT_KEY : self::EXPECT_VALUE;
                        $element = [];

                        break;

                    case ':':
                        if (self::EXPECT_COLON !== $expected) {
                            throw new InvalidStreamException(\sprintf('Unexpected "%s" token.', $char));
                        }

                        $expected = self::EXPECT_VALUE;

                        break;
                }
            }
        }

        if (null !== $rootToken) {
            yield $rootToken;

            $expected = self::EXPECT_END;
        }

        if ($depth > 0 || $inString || self::EXPECT_END !== $expected) {
            throw new InvalidStreamException('Unterminated JSON.');
        }
    }

    /**
     * Tracks the collections nested in a split collection, so that splitting them in turn skips what was read already.
     *
     * A tracked collection is described by a heavy path.
     * This path lists the largest collection nested in the tracked collection, then the largest collection nested in the previous entry, and so on.
     * The heavy path is packed as [offset, length] entries, from the deepest to the shallowest.
     * The description also gives the count of the entries that belong to the collection.
     * Splitting the collection skips its shallowest entry, which is then described by the same heavy path without its last entry.
     *
     * Only the offsets of the open collections are kept for each level.
     * The other values are kept only for the levels where a nested collection was closed already, so that deep collections cost little.
     *
     * @param array{0: string, 1: int}|array{} $nested
     *
     * @return array{skipped: array{0: int, 1: int, 2: string, 3: int}|null, starts: list<int>, paths: array<int, string>, lengths: array<int, int>}
     */
    private static function createTracker(array $nested): array
    {
        return ['skipped' => self::getSkippedCollection($nested), 'starts' => [], 'paths' => [], 'lengths' => []];
    }

    /**
     * @param array{skipped: array{0: int, 1: int, 2: string, 3: int}|null, starts: list<int>, paths: array<int, string>, lengths: array<int, int>} $tracker
     *
     * @return array{0: string, 1: int}|null the description of the collection when it is an element of the split one
     */
    private static function closeCollection(array &$tracker, int $position): ?array
    {
        $level = \count($tracker['starts']) - 1;
        $start = array_pop($tracker['starts']);
        $path = $tracker['paths'][$level] ?? '';
        unset($tracker['paths'][$level], $tracker['lengths'][$level]);

        if (null !== $tracker['skipped'] && $start === $tracker['skipped'][0]) {
            return [$tracker['skipped'][2], $tracker['skipped'][3] - 1];
        }

        if (0 === $level) {
            return [$path, intdiv(\strlen($path), self::PACK_SIZE)];
        }

        if (($length = $position + 1 - $start) >= self::MIN_TRACKED_LENGTH && $length > ($tracker['lengths'][$level - 1] ?? 0)) {
            $tracker['paths'][$level - 1] = $path.pack(self::PACK_FORMAT, $start, $length);
            $tracker['lengths'][$level - 1] = $length;
        }

        return null;
    }

    /**
     * @param array{0: string, 1: int}|array{} $nested
     *
     * @return array{0: int, 1: int, 2: string, 3: int}|null the offset and the length of the collection to skip, then the heavy path and the count of its entries
     */
    private static function getSkippedCollection(array $nested): ?array
    {
        if (!($nested[1] ?? 0)) {
            return null;
        }

        return [...array_values(unpack(self::PACK_FORMAT, $nested[0], ($nested[1] - 1) * self::PACK_SIZE)), $nested[0], $nested[1]];
    }

    private static function decodeKey(string $rawKey): string
    {
        // on failure, preg_match() returns false, so the key is decoded
        if (0 === preg_match('/[^\x20-\x5B\x5D-\x7E]/', $rawKey)) {
            return $rawKey;
        }

        if (!\is_string($key = json_decode('"'.$rawKey.'"'))) {
            throw new InvalidStreamException(\sprintf('Expected dict key, but got ""%s"".', $rawKey));
        }

        return $key;
    }

    private static function getToken(string $chunk, int $offset): string
    {
        return substr($chunk, $offset, max(1, strcspn($chunk, self::WHITESPACES.',:{}[]', $offset + 1) + 1));
    }

    /**
     * Reads the chunks up to the opening bracket of the skipped collection, then from its closing bracket, so that the collection looks empty.
     *
     * @param resource $stream
     *
     * @return \Generator<int, string>
     */
    private static function getChunksAround($stream, int $offset, ?int $length, int $skippedOffset, int $skippedLength): \Generator
    {
        $closing = $skippedOffset + $skippedLength - 1;

        yield from self::getChunks($stream, $offset, $skippedOffset + 1 - $offset);
        yield from self::getChunks($stream, $closing, null === $length ? null : $offset + $length - $closing);
    }

    /**
     * @param resource $stream
     *
     * @return \Generator<int, string>
     */
    private static function getChunks($stream, int $offset, ?int $length): \Generator
    {
        $infiniteLength = null === $length;
        $toReadLength = $length;

        if (stream_get_meta_data($stream)['seekable']) {
            rewind($stream);
        }

        while (($infiniteLength && !feof($stream)) || $toReadLength > 0) {
            if (false === $chunk = stream_get_contents($stream, $infiniteLength ? self::CHUNK_LENGTH : min(self::CHUNK_LENGTH, $toReadLength), $offset)) {
                throw new RuntimeException('Failed to read JSON stream.');
            }

            if ('' === $chunk) {
                break;
            }

            yield $offset => $chunk;

            $toReadLength -= \strlen($chunk);
            $offset += \strlen($chunk);
        }
    }
}
