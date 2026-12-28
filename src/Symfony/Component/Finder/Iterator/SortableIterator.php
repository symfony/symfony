<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Finder\Iterator;

/**
 * SortableIterator applies a sort on a given Iterator.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @implements \IteratorAggregate<string, \SplFileInfo>
 */
class SortableIterator implements \IteratorAggregate
{
    public const SORT_BY_NONE = 0;
    public const SORT_BY_NAME = 1;
    public const SORT_BY_TYPE = 2;
    public const SORT_BY_ACCESSED_TIME = 3;
    public const SORT_BY_CHANGED_TIME = 4;
    public const SORT_BY_MODIFIED_TIME = 5;
    public const SORT_BY_NAME_NATURAL = 6;
    public const SORT_BY_NAME_CASE_INSENSITIVE = 7;
    public const SORT_BY_NAME_NATURAL_CASE_INSENSITIVE = 8;
    public const SORT_BY_EXTENSION = 9;
    public const SORT_BY_SIZE = 10;

    /** @var \Traversable<string, \SplFileInfo> */
    private \Traversable $iterator;
    private \Closure|int $sort;
    /** The flags of asort() when $sort returns the key of a file, null when it compares two files */
    private ?int $sortFlags = null;
    /** @var array<int, string> */
    private array $sortKeys = [];

    /**
     * @param \Traversable<string, \SplFileInfo> $iterator
     * @param int|callable                       $sort     The sort type (SORT_BY_NAME, SORT_BY_TYPE, or a PHP callback)
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(\Traversable $iterator, int|callable $sort, private readonly bool $reverseOrder = false)
    {
        $this->iterator = $iterator;
        $order = $reverseOrder ? -1 : 1;
        $path = static fn (\SplFileInfo $file) => $file->getRealPath() ?: $file->getPathname();

        // reading the key of each file once is much faster than reading it for each comparison
        [$key, $this->sortFlags] = match ($sort) {
            self::SORT_BY_NAME => [$path, \SORT_STRING],
            self::SORT_BY_NAME_NATURAL => [$path, \SORT_NATURAL],
            self::SORT_BY_NAME_CASE_INSENSITIVE => [$path, \SORT_STRING | \SORT_FLAG_CASE],
            self::SORT_BY_NAME_NATURAL_CASE_INSENSITIVE => [$path, \SORT_NATURAL | \SORT_FLAG_CASE],
            self::SORT_BY_ACCESSED_TIME => [static fn (\SplFileInfo $file) => $file->getATime(), \SORT_NUMERIC],
            self::SORT_BY_CHANGED_TIME => [static fn (\SplFileInfo $file) => $file->getCTime(), \SORT_NUMERIC],
            self::SORT_BY_MODIFIED_TIME => [static fn (\SplFileInfo $file) => $file->getMTime(), \SORT_NUMERIC],
            self::SORT_BY_EXTENSION => [static fn (\SplFileInfo $file) => $file->getExtension(), \SORT_NATURAL],
            self::SORT_BY_SIZE => [static fn (\SplFileInfo $file) => $file->getSize(), \SORT_NUMERIC],
            default => [null, null],
        };

        if ($key) {
            $this->sort = $key;
        } elseif (self::SORT_BY_TYPE === $sort) {
            $sortKeys = &$this->sortKeys;
            $this->sort = static function (\SplFileInfo $a, \SplFileInfo $b) use ($order, $path, &$sortKeys) {
                if ($a->isDir() && $b->isFile()) {
                    return -$order;
                } elseif ($a->isFile() && $b->isDir()) {
                    return $order;
                }

                return $order * strcmp($sortKeys[spl_object_id($a)] ??= $path($a), $sortKeys[spl_object_id($b)] ??= $path($b));
            };
        } elseif (self::SORT_BY_NONE === $sort) {
            $this->sort = $order;
        } elseif (\is_callable($sort)) {
            $this->sort = $reverseOrder ? static fn (\SplFileInfo $a, \SplFileInfo $b) => -$sort($a, $b) : $sort(...);
        } else {
            throw new \InvalidArgumentException('The SortableIterator takes a PHP callable or a valid built-in sort algorithm as an argument.');
        }
    }

    public function getIterator(): \Traversable
    {
        if (1 === $this->sort) {
            yield from $this->iterator;

            return;
        }

        $keys = $values = [];
        foreach ($this->iterator as $key => $value) {
            $keys[] = $key;
            $values[] = $value;
        }

        if (-1 === $this->sort) {
            for ($i = \count($values) - 1; $i >= 0; --$i) {
                yield $keys[$i] => $values[$i];
            }

            return;
        }

        // a single file doesn't need a key, and reading its size or time could fail
        if (null !== $this->sortFlags && isset($values[1])) {
            $sortKeys = array_map($this->sort, $values);
            $this->reverseOrder ? arsort($sortKeys, $this->sortFlags) : asort($sortKeys, $this->sortFlags);

            foreach ($sortKeys as $i => $sortKey) {
                yield $keys[$i] => $values[$i];
            }

            return;
        }

        try {
            uasort($values, $this->sort);
        } finally {
            $this->sortKeys = [];
        }

        foreach ($values as $i => $v) {
            yield $keys[$i] => $v;
        }
    }
}
