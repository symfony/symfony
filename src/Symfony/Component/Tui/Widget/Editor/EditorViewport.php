<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Widget\Editor;

use Symfony\Component\Tui\Ansi\TextWrapper;

/**
 * Manages scroll offset and viewport calculations for the editor.
 *
 * Owns the scroll offset and computes which logical lines are visible
 * in the terminal viewport, accounting for word-wrap. Also handles
 * mouse cursor placement (display-row → logical line+col mapping).
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @internal
 */
final class EditorViewport
{
    private int $scrollOffset = 0;

    /** Number of rows hidden at the top of the line at the scroll offset */
    private int $scrollRow = 0;

    public function getScrollOffset(): int
    {
        return $this->scrollOffset;
    }

    public function reset(): void
    {
        $this->scrollOffset = 0;
        $this->scrollRow = 0;
    }

    /**
     * Scroll by as few rows as needed to show the cursor, and return viewport parameters.
     *
     * A line that wraps can be shown in part: it is then counted as a visible line, and also as a line above or below.
     *
     * @param string[] $lines              Document lines
     * @param int      $cursorLine         Current cursor line
     * @param int      $cursorCol          Current cursor column
     * @param int      $maxDisplayRows     Maximum display rows available
     * @param int      $columns            Terminal columns
     * @param bool     $verticallyExpanded Whether to fill all available rows
     * @param int      $minVisibleLines    Minimum visible lines
     *
     * @return array{scroll_offset: int, scroll_row: int, visible_line_count: int, lines_above: int, lines_below: int}
     */
    public function computeViewport(array $lines, int $cursorLine, int $cursorCol, int $maxDisplayRows, int $columns, bool $verticallyExpanded, int $minVisibleLines): array
    {
        $totalLines = \count($lines);
        $cursorChunks = TextWrapper::wrapLineIntoChunks($lines[$cursorLine], $columns);

        // Wrapping a long line takes time: do it once per line
        $rowCounts = [$cursorLine => \count($cursorChunks)];
        $countRows = static function (int $line) use ($lines, $columns, &$rowCounts): int {
            return $rowCounts[$line] ??= \count(TextWrapper::wrapLineIntoChunks($lines[$line], $columns));
        };

        // The text or the width can have changed since the last call
        $this->scrollOffset = max(0, min($this->scrollOffset, $totalLines - 1));
        $this->scrollRow = min($this->scrollRow, $countRows($this->scrollOffset) - 1);

        $cursorRow = 0;
        foreach ($cursorChunks as $row => $chunk) {
            if ($cursorCol >= $chunk['start_index']) {
                $cursorRow = $row;
            }
        }

        // The first row can't be below the cursor, nor so far above that the cursor is past the last row
        $highest = self::moveUp($cursorLine, $cursorRow, $maxDisplayRows - 1, $countRows);
        [$this->scrollOffset, $this->scrollRow] = min([$cursorLine, $cursorRow], max($highest, [$this->scrollOffset, $this->scrollRow]));

        // Don't leave rows empty below the text while others are hidden above, e.g. after a deletion
        $lastRow = $countRows($totalLines - 1) - 1;
        $lowest = self::moveUp($totalLines - 1, $lastRow, $maxDisplayRows - 1, $countRows);
        [$this->scrollOffset, $this->scrollRow] = min($lowest, [$this->scrollOffset, $this->scrollRow]);

        $displayRows = -$this->scrollRow;
        $visibleLineCount = 0;
        for ($i = $this->scrollOffset; $i < $totalLines && $displayRows < $maxDisplayRows; ++$i) {
            $displayRows += $countRows($i);
            ++$visibleLineCount;
        }
        $linesBelow = $totalLines - $this->scrollOffset - $visibleLineCount + ($displayRows > $maxDisplayRows ? 1 : 0);

        // Once the content is shown down to its end, empty rows make up the minimum lines, as far as there is room
        if (!$verticallyExpanded && !$linesBelow) {
            $visibleLineCount += max(0, min($minVisibleLines, $maxDisplayRows) - $displayRows);
        }

        return [
            'scroll_offset' => $this->scrollOffset,
            'scroll_row' => $this->scrollRow,
            'visible_line_count' => $visibleLineCount,
            'lines_above' => $this->scrollOffset + ($this->scrollRow ? 1 : 0),
            'lines_below' => $linesBelow,
        ];
    }

    /**
     * @param \Closure(int): int $countRows
     *
     * @return array{int, int} The line, and the row in that line
     */
    private static function moveUp(int $line, int $row, int $rows, \Closure $countRows): array
    {
        while ($rows > $row) {
            if (0 === $line) {
                return [0, 0];
            }
            $rows -= $row + 1;
            $row = $countRows(--$line) - 1;
        }

        return [$line, $row - $rows];
    }
}
