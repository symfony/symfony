<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Render;

/**
 * The leading children of a vertical container that lie entirely in the scrollback.
 *
 * The Renderer keeps one per container and extends it as more rows reach the scrollback, reading each child's cached lines once.
 * The children are not rendered again while none of them is invalidated.
 * Only committed rows are skipped: the walk resumes at the first child with transient or uncommitted rows.
 *
 * @experimental
 *
 * @internal
 */
final class SkippedPrefix
{
    /** Number of leading children accounted for, hidden ones without a stale rectangle included. */
    public int $scanned = 0;

    /** Rows the skipped children occupy, the gaps between them included. */
    public int $height = 0;
    public int $maxVisibleWidth = 0;

    /** @var list<LineBufferInterface> Lines of each skipped child, with the gap that precedes it */
    public array $parts = [];

    /** The rows of a gap between two skipped children, as wide as the container: the same buffer serves every gap. */
    public ?ArrayLineBuffer $gapBuffer = null;

    /**
     * @param array{?string, ?string} $colors The colors the skipped children inherit from the container
     */
    public function __construct(
        public readonly int $columns,
        public readonly int $rows,
        public readonly int $top,
        public readonly int $left,
        public readonly int $gap,
        public readonly int $generation,
        public readonly array $colors,
    ) {
    }

    /**
     * The skipped rows, read from the children's lines only when something asks for them.
     */
    public function lines(): LineBufferInterface
    {
        return new DeferredLineBuffer($this, \count($this->parts), $this->height, $this->maxVisibleWidth);
    }
}
