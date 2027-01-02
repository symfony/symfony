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

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Exception\LogicException;
use Symfony\Component\Tui\Exception\RenderException;
use Symfony\Component\Tui\Terminal\TerminalInterface;

/**
 * Handles efficient terminal output with differential rendering.
 *
 * Accepts rendered lines (the composited screen state) and writes them
 * to the terminal with minimal updates using line-level diffing.
 *
 * This class is responsible for:
 * - Tracking screen state (previous lines, cursor position)
 * - Computing minimal updates between frames
 * - Writing ANSI sequences to the terminal
 * - Managing cursor position for differential rendering
 *
 * @experimental
 *
 * @internal
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class ScreenWriter
{
    private const RESET_CURSOR_COLOR = "\x1b]112\x07";

    private ?LineBufferInterface $previousLines = null;
    private int $previousWidth = 0;
    private int $hardwareCursorRow = 0;
    private int $maxLinesRendered = 0;
    /** Number of lines left on the screen when the rendering state was cleared, until the next write repaints the screen */
    private int $resetLineCount = 0;
    /** Number of leading lines whose current content already reached the scrollback */
    private int $scrollbackLineCount = 0;
    /** Whether the screen was cleared, so that the content starts on its first row */
    private bool $screenCleared = false;
    /** Whether the scrollback ends with the lines above the screen, without stale or repeated rows */
    private bool $scrollbackMatchesLines = false;
    private bool $showHardwareCursor = true;
    private int $scrollOffset = 0;
    private readonly bool $committedRegions;
    private int $previousHeight = 0;
    private int $splitContentLineCount = 0;
    private int $committedLineCount = 0;
    private int $liveRowOffset = 0;
    /** Whether the rows on the screen have to be written again on the next frame */
    private bool $screenStale = false;

    /** @var array{row: int, col: int, shape: int, color: ?string}|null */
    private ?array $previousCursorPos = null;
    private ?string $cursorColor = null;
    private readonly LineBufferDiffer $lineBufferDiffer;

    public function __construct(
        private readonly TerminalInterface $terminal,
        ?LineBufferDiffer $lineBufferDiffer = null,
        bool $committedRegions = false,
    ) {
        $this->lineBufferDiffer = $lineBufferDiffer ?? new LineBufferDiffer();
        $this->committedRegions = $committedRegions && !$terminal->isVirtual();
    }

    public function setShowHardwareCursor(bool $enabled): void
    {
        if ($this->showHardwareCursor === $enabled) {
            return;
        }

        $this->showHardwareCursor = $enabled;

        if (!$enabled) {
            $this->terminal->hideCursor();
        }
    }

    /**
     * Set the scroll offset (lines from bottom).
     *
     * When the content exceeds the viewport, the viewport normally shows
     * the bottom portion. A positive scroll offset shifts the viewport
     * up by that many lines.
     * Scroll offsets are not supported with committed regions and must be zero.
     */
    public function setScrollOffset(int $offset): void
    {
        if ($this->committedRegions && 0 !== $offset) {
            throw new LogicException('Scroll offsets are not supported with committed regions.');
        }

        if ($this->scrollOffset !== $offset = max(0, $offset)) {
            $this->scrollOffset = $offset;
            $this->reset();
        }
    }

    /**
     * Get the current scroll offset.
     */
    public function getScrollOffset(): int
    {
        return $this->scrollOffset;
    }

    /**
     * First row of the next frame whose content is still read.
     *
     * The rows above it reached the scrollback and are only read again by a replay, which starts at the first row.
     */
    public function getFirstRequiredRow(): int
    {
        if (!$this->committedRegions || null === $this->previousLines) {
            return 0;
        }

        if (0 !== $this->previousWidth && ($this->previousWidth !== $this->terminal->getColumns() || $this->previousHeight !== $this->terminal->getRows())) {
            return 0;
        }

        return $this->scrollbackLineCount;
    }

    /**
     * Map a frame row to its last displayed row, without clipping off-screen rows.
     */
    public function getDisplayedRow(int $row): int
    {
        if (!$this->committedRegions) {
            return $row;
        }

        return $row < $this->committedLineCount ? $row - $this->scrollbackLineCount : $row + $this->liveRowOffset;
    }

    public function writeFrame(LineBufferInterface $lines, int $committedLineCount = 0, int $transientRowCount = 0): void
    {
        if ($this->committedRegions) {
            $this->writeSplitFrame($lines, $committedLineCount, $transientRowCount);

            return;
        }

        if ($this->scrollOffset > 0) {
            $totalLines = \count($lines);
            $rows = $this->terminal->getRows();
            if ($totalLines > $rows) {
                $maxOffset = $totalLines - $rows;
                $effectiveOffset = min($this->scrollOffset, $maxOffset);
                $startLine = $totalLines - $rows - $effectiveOffset;
                $lines = new ArrayLineBuffer($lines->slice($startLine, $rows));
            }
        }

        $changedRange = null === $this->previousLines ? null : $this->lineBufferDiffer->findChangedRange($lines, $this->previousLines);
        $cursorPos = match (true) {
            null === $this->previousLines => $this->findCursorPosition($lines),
            null === $changedRange => $this->previousCursorPos,
            null === $this->previousCursorPos && \count($lines) === \count($this->previousLines) => $this->findCursorPosition($lines, $changedRange['first'], $changedRange['last']),
            default => $this->findCursorPosition($lines),
        };

        if (null !== $this->previousLines && $this->previousWidth === $this->terminal->getColumns() && null === $changedRange) {
            $this->positionHardwareCursor($cursorPos, \count($lines));
            $this->previousLines = $lines;
            $this->previousCursorPos = $cursorPos;

            return;
        }

        $this->writeInternal($lines, $cursorPos, $changedRange['first'] ?? 0, $changedRange['last'] ?? \count($lines) - 1);
        $this->previousLines = $lines;
        $this->previousCursorPos = $cursorPos;
    }

    /**
     * Clear rendering state, forcing a full re-render on next write.
     *
     * The scroll offset is preserved so that a forced re-render does not
     * jump back to the bottom of the content.
     */
    public function reset(): void
    {
        $this->resetLineCount = max($this->resetLineCount, $this->getState()['line_count']);
        $this->previousLines = null;
        $this->previousCursorPos = null;
        $this->previousWidth = -1; // -1 triggers widthChanged
        $this->maxLinesRendered = 0;
    }

    /**
     * Give the cursor the shape and the color it has outside of the TUI.
     */
    public function restoreCursor(): void
    {
        $this->terminal->write("\x1b[0 q".(null !== $this->cursorColor ? self::RESET_CURSOR_COLOR : ''));
        $this->cursorColor = null;
    }

    /**
     * Forget what was drawn, so that the next write draws everything from the cursor on, without clearing the screen.
     *
     * Others may have written to the terminal since: what they left on the screen and in the scrollback is kept,
     * even after a resize, unless a full repaint was already due.
     */
    public function restart(): void
    {
        if (-1 !== $this->previousWidth) {
            // The scrollback offset still applies unless the size changed while stopped.
            $width = $this->previousWidth;
            $this->reset();
            $this->previousWidth = $this->committedRegions ? $width : 0;
        }

        $this->resetLineCount = 0;
        if ($this->committedRegions) {
            $this->hardwareCursorRow = 0;
            $this->screenStale = false;
        }
    }

    /**
     * Repaint on the next write without replaying: the rows on the screen are written again where they are
     * and the rows already in the scrollback are left alone.
     */
    public function repaintScreen(): void
    {
        if (!$this->committedRegions) {
            $this->reset();

            return;
        }

        $this->screenStale = true;
    }

    /**
     * Follows the rows that Termux moves between the screen and the scrollback when only its height changes.
     *
     * On shrink, Termux first drops the blank rows below the cursor, then moves the top rows into the scrollback.
     * On growth, it brings rows back from the scrollback, then adds blank rows at the bottom.
     * When the rows it moves cannot be known, the next write repaints the whole screen.
     */
    public function followTermuxHeightChange(int $previousRows, int $rows): void
    {
        if ($this->committedRegions) {
            $this->reset();

            return;
        }

        // Lines above the screen; until the content fills the screen, the rows above it are unknown unless the screen was cleared
        $top = $this->maxLinesRendered - $previousRows;
        if ($top < 0 && $this->screenCleared) {
            $top = 0;
        }

        if (null === $this->previousLines || $top < 0 || !$this->scrollbackMatchesLines || $this->hardwareCursorRow < $top || (!$this->screenCleared && $rows - $previousRows > $top)) {
            $this->reset();

            return;
        }

        // Termux drops the blank rows below the cursor first on shrink, but cuts the bottom rows: when a non-blank row lies below a blank one,
        // two height changes coalesced into one SIGWINCH would not move the same rows as the single change seen here
        $blankRows = 0;
        $lineCount = \count($this->previousLines);
        $nonBlankBelow = false;
        for ($row = $previousRows - 1; $row > $this->hardwareCursorRow - $top; --$row) {
            $line = $top + $row < $lineCount ? $this->previousLines->getLine($top + $row) : '';
            if ('' !== trim(AnsiUtils::stripAnsiCodes($line), ' ') || AnsiUtils::containsImage($line)) {
                $nonBlankBelow = true;
            } elseif ($nonBlankBelow) {
                $this->reset();

                return;
            } else {
                ++$blankRows;
            }
        }

        if ($rows < $previousRows) {
            $shift = max(0, $previousRows - $rows - $blankRows);
            $top += $shift;
            // A cursor moved above the screen is put back on its first row, away from the cursor position kept for an unchanged frame
            if ($this->hardwareCursorRow < $top) {
                $this->hardwareCursorRow = $top;
                $this->previousCursorPos = null;
            }
        } else {
            $top -= min($rows - $previousRows, $top);
        }

        $this->maxLinesRendered = $top + $rows;
        $this->scrollbackLineCount = $top;

        // Lines dropped below the screen have to be written again
        if (\count($this->previousLines) > $this->maxLinesRendered) {
            $this->previousLines = new ArrayLineBuffer($this->previousLines->slice(0, $this->maxLinesRendered));
        }
    }

    /**
     * Get the final cursor position for cleanup when stopping.
     * In split mode, line_count excludes rows retained only to erase old content.
     *
     * @return array{line_count: int, cursor_row: int}
     */
    public function getState(): array
    {
        return [
            'line_count' => null === $this->previousLines ? $this->resetLineCount : ($this->committedRegions ? $this->splitContentLineCount : \count($this->previousLines)),
            'cursor_row' => $this->hardwareCursorRow,
        ];
    }

    /**
     * Paint a committed prefix and a live region without ever scrolling live rows.
     * In this mode previousLines and hardwareCursorRow are viewport-relative.
     */
    private function writeSplitFrame(LineBufferInterface $lines, int $committed, int $transient): void
    {
        $rows = $this->terminal->getRows();
        $columns = $this->terminal->getColumns();
        $liveCount = \count($lines) - $committed;
        $buffer = "\x1b[?2026h\x1b[?25l";
        $stale = $this->screenStale;
        $screen = $stale ? [] : ($this->previousLines?->toArray() ?? []);
        $this->screenStale = false;

        // A shortened prefix invalidates the old scrollback offset: replay it
        // so newly committed lines are not hidden behind that obsolete offset.
        // A change in height can shift committed rows too, when a widget above them fills the available space.
        $sizeChanged = 0 !== $this->previousWidth && ($this->previousWidth !== $columns || $this->previousHeight !== $rows);
        if ($committed < $this->scrollbackLineCount || $sizeChanged) {
            // After restart() the cursor is our new origin. Forget the old offset, not the output written while stopped.
            if (null !== $this->previousLines || -1 === $this->previousWidth) {
                $buffer .= "\x1b[2J\x1b[3J\x1b[H";
                $this->hardwareCursorRow = 0;
                $this->maxLinesRendered = 0;
            }
            $this->scrollbackLineCount = 0;
            $screen = [];
        }
        $target = max($this->scrollbackLineCount, $committed - ($rows - min($liveCount - $transient, $rows)));

        // Grow from the original cursor row. Until we own a full screen this
        // can move shell output, but no application row, into scrollback.
        $height = min($rows, max($this->maxLinesRendered, max(0, $committed - $this->scrollbackLineCount) + min($liveCount, $rows)));
        if ($height > $this->maxLinesRendered) {
            $bottom = max(0, $this->maxLinesRendered - 1);
            $buffer .= $this->moveToRow($bottom);
            $buffer .= str_repeat("\r\n", $height - max(1, $this->maxLinesRendered));
            $this->hardwareCursorRow = $height - 1;
            $this->maxLinesRendered = $height;
        }

        // A popup may cover the next committed lines. Restore precisely the
        // rows about to leave the screen before pushing them, in bounded chunks.
        while ($this->scrollbackLineCount < $target) {
            $chunk = min($rows, $target - $this->scrollbackLineCount);
            for ($row = 0; $row < $chunk; ++$row) {
                $line = $lines->getLine($this->scrollbackLineCount + $row);
                if (($screen[$row] ?? null) !== $line) {
                    $buffer .= $this->moveToRow($row)."\r\x1b[2K".$this->prepareLine($line);
                    $screen[$row] = $line;
                }
            }
            $buffer .= $this->moveToRow($rows - 1).str_repeat("\r\n", $chunk);
            $screen = array_pad(\array_slice($screen, $chunk), $rows, '');
            $this->scrollbackLineCount += $chunk;
        }

        $visible = max(0, $committed - $this->scrollbackLineCount);
        $frame = array_pad($lines->slice($this->scrollbackLineCount, $visible), $height, '');
        $firstLiveLine = max($committed, \count($lines) - $rows);
        $live = $lines->slice($firstLiveLine, min($liveCount, $rows));
        // Keep the live rows next to the committed ones, covering them only when the popup needs the space.
        $start = min($visible, $height - \count($live));
        $this->committedLineCount = $committed;
        $this->liveRowOffset = $start - $firstLiveLine;
        array_splice($frame, $start, \count($live), $live);
        $this->splitContentLineCount = $start + \count($live);
        // Rows below a frame shorter than the screen are not ours either, but nothing else repaints them.
        // Erase from the second column: tmux moves the screen into scrollback when erasing from the top-left corner.
        if ($stale && $height < $rows) {
            $buffer .= $this->moveToRow(max(0, $height - 1))."\r \x1b[J";
        }
        foreach ($frame as $row => $line) {
            if (($screen[$row] ?? null) !== $line) {
                $buffer .= $this->moveToRow($row)."\r\x1b[2K".$this->prepareLine($line);
            }
        }
        if ($this->hardwareCursorRow >= $this->splitContentLineCount) {
            $buffer .= $this->moveToRow(max(0, $this->splitContentLineCount - 1))."\r";
        }
        $this->terminal->write($buffer);
        $this->resetLineCount = 0;
        $this->previousLines = new ArrayLineBuffer($frame);
        $cursor = $this->findCursorPosition(new ArrayLineBuffer($live));
        if (null !== $cursor) {
            $cursor['row'] += $start;
        }
        $this->positionHardwareCursor($cursor, $height);
        $this->terminal->write("\x1b[?2026l");
        $this->previousWidth = $columns;
        $this->previousHeight = $rows;
    }

    private function moveToRow(int $row): string
    {
        $delta = $row - $this->hardwareCursorRow;
        $this->hardwareCursorRow = $row;

        return 0 === $delta ? '' : "\x1b[".abs($delta).($delta > 0 ? 'B' : 'A');
    }

    /**
     * Internal write implementation.
     *
     * @param array{row: int, col: int, shape: int, color: ?string}|null $cursorPos
     */
    private function writeInternal(LineBufferInterface $lines, ?array $cursorPos, int $firstChanged, int $lastChanged): void
    {
        $columns = $this->terminal->getColumns();
        $rows = $this->terminal->getRows();

        // Width changed - need full re-render
        $widthChanged = 0 !== $this->previousWidth && $this->previousWidth !== $columns;

        // First render or width changed
        if (null === $this->previousLines || $widthChanged) {
            $this->fullRender($lines, $cursorPos, $widthChanged);

            return;
        }

        $lineCount = \count($lines);

        // Changed lines have to reach the scrollback again when they scroll out
        $this->scrollbackLineCount = min($this->scrollbackLineCount, $firstChanged);

        // Overflowing content that shrinks moves every visible line up, which
        // cannot be expressed by erasing the trailing ones.
        if (!$this->terminal->isVirtual() && \count($this->previousLines) > $rows && $lineCount < \count($this->previousLines)) {
            $this->redrawViewport($lines, $cursorPos, $rows);

            return;
        }

        if ($firstChanged >= $lineCount) {
            $this->handleDeletedLines($lines, $cursorPos, $rows);

            return;
        }

        // Check if firstChanged is outside the viewport
        $viewportTop = $this->terminal->isVirtual() ? 0 : max(0, $this->maxLinesRendered - $rows);

        if ($firstChanged < $viewportTop) {
            $this->fullRender($lines, $cursorPos, true);

            return;
        }

        // Growing past the bottom of the screen scrolls its top lines out, and some of them are already in the scrollback
        if (!$this->terminal->isVirtual() && $viewportTop < $this->scrollbackLineCount && $lineCount > $viewportTop + $rows) {
            $this->redrawViewport($lines, $cursorPos, $rows);

            return;
        }

        // Differential render
        $this->differentialRender($lines, $cursorPos, $firstChanged, $lastChanged, $columns);
    }

    /**
     * Writes all lines to the terminal from scratch.
     *
     * This is only used for the first render and for cases where incremental
     * updates are not possible. For subsequent renders where changed lines are
     * within the viewport, differentialRender() is used instead.
     *
     * When $clear is false, the output is appended from the current cursor
     * position (used for the very first render when the screen is already
     * empty).
     *
     * When $clear is true, the screen is erased and the cursor is moved home
     * before writing. The consequence is that the display resets and starts
     * from the top of the screen, which is a small caveat of the algorithm
     * used. $clear must be true in three cases:
     *
     *  - On terminal resize: a line may have been split into 2 lines by the
     *    terminal, making it impossible to update the display incrementally.
     *  - When changed lines are outside the viewport: there is no way to
     *    address lines that have scrolled out of the visible area.
     *  - When too many trailing lines were deleted: if the number of lines to
     *    erase exceeds the terminal height, clearing is more efficient than
     *    erasing them one by one.
     *
     * @param array{row: int, col: int, shape: int, color: ?string}|null $cursorPos
     */
    private function fullRender(LineBufferInterface $newLines, ?array $cursorPos, bool $clear): void
    {
        $buffer = "\x1b[?2026h\x1b[?25l"; // Begin synchronized output with the cursor hidden

        if ($clear) {
            $buffer .= "\x1b[2J\x1b[3J\x1b[H"; // Clear screen, clear scrollback, and home
        }

        $first = true;
        foreach ($newLines as $line) {
            if (!$first) {
                $buffer .= "\r\n";
            }
            $buffer .= $this->prepareLine($line);
            $first = false;
        }

        $this->terminal->write($buffer);
        $this->resetLineCount = 0;
        $this->hardwareCursorRow = max(0, \count($newLines) - 1);
        $this->scrollbackMatchesLines = true;
        $this->screenCleared = $clear;

        if ($clear) {
            $this->maxLinesRendered = \count($newLines);
        } else {
            $this->maxLinesRendered = max($this->maxLinesRendered, \count($newLines));
        }
        $this->scrollbackLineCount = max(0, \count($newLines) - $this->terminal->getRows());

        $this->positionHardwareCursor($cursorPos, \count($newLines));
        $this->terminal->write("\x1b[?2026l"); // Publish the content and the restored cursor together
        $this->previousWidth = $this->terminal->getColumns();
    }

    /**
     * Redraws the bottom of the content over the whole screen.
     *
     * The scrollback is kept, so the lines that scrolled out stay reachable.
     * Rows are erased one by one instead of clearing the screen, because tmux moves a cleared screen into the scrollback (its default scroll-on-clear option).
     * Lines already in the scrollback are painted in place and only the next ones scroll there, so that none reaches it twice.
     *
     * @param array{row: int, col: int, shape: int, color: ?string}|null $cursorPos
     */
    private function redrawViewport(LineBufferInterface $newLines, ?array $cursorPos, int $rows): void
    {
        $lineCount = \count($newLines);
        $first = min(max(0, $lineCount - $rows), $this->scrollbackLineCount);
        $lines = array_map($this->prepareLine(...), $newLines->slice($first, $lineCount - $first));

        $buffer = "\x1b[?2026h\x1b[?25l\x1b[H\x1b[2K"; // Begin synchronized output with the cursor hidden, home and erase the first row
        $buffer .= implode("\r\n\x1b[2K", array_pad($lines, $rows, ''));

        // Back to the last line of the content
        if (0 < $up = $rows - max(1, \count($lines))) {
            $buffer .= "\x1b[{$up}A";
        }

        $this->terminal->write($buffer);
        $this->scrollbackMatchesLines = false;
        $this->hardwareCursorRow = max(0, $lineCount - 1);
        $this->maxLinesRendered = $lineCount;
        $this->scrollbackLineCount = max($this->scrollbackLineCount, $lineCount - $rows);

        $this->positionHardwareCursor($cursorPos, $lineCount);
        $this->terminal->write("\x1b[?2026l"); // Publish the content and the restored cursor together
        $this->previousWidth = $this->terminal->getColumns();
    }

    /**
     * @param array{row: int, col: int, shape: int, color: ?string}|null $cursorPos
     */
    private function handleDeletedLines(LineBufferInterface $newLines, ?array $cursorPos, int $height): void
    {
        $previousLineCount = \count($this->previousLines ?? throw new LogicException('Previous lines are not available.'));
        $buffer = "\x1b[?2026h\x1b[?25l"; // Begin synchronized output with the cursor hidden

        $targetRow = max(0, \count($newLines) - 1);
        $lineDiff = $targetRow - $this->hardwareCursorRow;

        if ($lineDiff > 0) {
            $buffer .= "\x1b[{$lineDiff}B";
        } elseif ($lineDiff < 0) {
            $buffer .= "\x1b[".(-$lineDiff).'A';
        }

        $buffer .= "\r";

        $extraLines = $previousLineCount - \count($newLines);

        if ($extraLines > $height) {
            $this->fullRender($newLines, $cursorPos, true);

            return;
        }

        $newLineCount = \count($newLines);

        if ($newLineCount > 0) {
            $buffer .= "\x1b[1B";
        }

        for ($i = 0; $i < $extraLines; ++$i) {
            $buffer .= "\r\x1b[2K";
            if ($i < $extraLines - 1) {
                $buffer .= "\x1b[1B";
            }
        }

        $moveUp = $extraLines + ($newLineCount > 0 ? 0 : -1);
        if ($moveUp > 0) {
            $buffer .= "\x1b[{$moveUp}A";
        }

        $this->terminal->write($buffer);
        $this->hardwareCursorRow = $targetRow;

        $this->positionHardwareCursor($cursorPos, \count($newLines));
        $this->terminal->write("\x1b[?2026l"); // Publish the content and the restored cursor together
        $this->previousWidth = $this->terminal->getColumns();
    }

    /**
     * @param array{row: int, col: int, shape: int, color: ?string}|null $cursorPos
     */
    private function differentialRender(LineBufferInterface $newLines, ?array $cursorPos, int $firstChanged, int $lastChanged, int $width): void
    {
        $previousLineCount = \count($this->previousLines ?? throw new LogicException('Previous lines are not available.'));
        $buffer = "\x1b[?2026h\x1b[?25l"; // Begin synchronized output with the cursor hidden

        // Move cursor to first changed line. Line feeds instead of downward cursor
        // motion, which clamps at the last row: on the bottom of the screen they
        // scroll, which is how content that grew past it reaches the scrollback.
        $lineDiff = $firstChanged - $this->hardwareCursorRow;
        if ($lineDiff > 0) {
            $buffer .= str_repeat("\n", $lineDiff);
        } elseif ($lineDiff < 0) {
            $buffer .= "\x1b[".(-$lineDiff).'A';
        }

        $buffer .= "\r";

        // Render changed lines
        $renderEnd = min($lastChanged, \count($newLines) - 1);

        for ($i = $firstChanged; $i <= $renderEnd; ++$i) {
            if ($i > $firstChanged) {
                $buffer .= "\r\n";
            }
            $buffer .= "\x1b[2K";

            $line = $this->prepareLine($newLines->getLine($i));
            $lineWidth = null;
            $lineLength = \strlen($line);

            if (!preg_match('/[^\x20-\x7E]/', $line)) {
                $lineWidth = $lineLength;
            } elseif (!AnsiUtils::containsImage($line)) {
                $lineWidth = AnsiUtils::visibleWidth($line);
            }

            if (null !== $lineWidth && $lineWidth > $width) {
                // Restore the cursor and end synchronized output before throwing so the
                // terminal is left neither in buffered mode nor without a cursor
                if ($this->showHardwareCursor) {
                    $buffer .= "\x1b[?25h";
                }
                $buffer .= "\x1b[?2026l";
                $this->terminal->write($buffer);

                $this->hardwareCursorRow = $i;
                $this->resetLineCount = max($previousLineCount, $i + 1);
                // Force a full re-render with screen clear on next call
                // since the screen is now in a partially updated state
                $this->previousLines = null;
                $this->previousWidth = -1;

                // Strip ANSI codes for readable debug output
                $plainLine = preg_replace('/\x1b(?:\[[0-9;]*[a-zA-Z]|\][^\x07]*\x07)/', '', $line);
                $preview = mb_substr($plainLine, 0, 100);

                throw new RenderException(\sprintf("Rendered line %d exceeds terminal width (%d > %d).\nLine preview: \"%s\"%s.", $i, $lineWidth, $width, $preview, mb_strlen($plainLine) > 100 ? '...' : ''), $i, $lineWidth, $width);
            }

            $buffer .= $line;
        }

        $finalCursorRow = $renderEnd;

        if ($previousLineCount > \count($newLines)) {
            $extraLines = $previousLineCount - \count($newLines);
            $buffer .= str_repeat("\r\n\x1b[2K", $extraLines);
            $buffer .= "\x1b[{$extraLines}A";
        }

        $this->terminal->write($buffer);

        $this->hardwareCursorRow = $finalCursorRow;
        $this->maxLinesRendered = max($this->maxLinesRendered, \count($newLines));
        $this->scrollbackLineCount = max($this->scrollbackLineCount, $this->maxLinesRendered - $this->terminal->getRows());

        $this->positionHardwareCursor($cursorPos, \count($newLines));
        $this->terminal->write("\x1b[?2026l"); // Publish the content and the restored cursor together
        $this->previousWidth = $this->terminal->getColumns();
    }

    /**
     * @return array{row: int, col: int, shape: int, color: ?string}|null
     */
    private function findCursorPosition(LineBufferInterface $lines, ?int $firstRow = null, ?int $lastRow = null): ?array
    {
        $firstVisibleRow = max(0, \count($lines) - $this->terminal->getRows());
        $firstRow = max($firstVisibleRow, $firstRow ?? $firstVisibleRow);
        $lastRow = min(\count($lines) - 1, $lastRow ?? \count($lines) - 1);

        for ($row = $lastRow; $row >= $firstRow; --$row) {
            $line = $lines->getLine($row);
            $markerIndex = strpos($line, AnsiUtils::CURSOR_MARKER_PREFIX);
            if (false === $markerIndex || false === $endIndex = strpos($line, "\x07", $markerIndex)) {
                continue;
            }

            [$shape, $color] = explode(';', substr($line, $markerIndex + \strlen(AnsiUtils::CURSOR_MARKER_PREFIX), $endIndex - $markerIndex - \strlen(AnsiUtils::CURSOR_MARKER_PREFIX)), 2) + [1 => null];

            return ['row' => $row, 'col' => AnsiUtils::visibleWidth(substr($line, 0, $markerIndex)), 'shape' => (int) $shape, 'color' => $color];
        }

        return null;
    }

    private function prepareLine(string $line): string
    {
        if (str_contains($line, "\t")) {
            $line = self::expandTabs($line);
        }

        if (!str_contains($line, "\x1b")) {
            return $line;
        }

        $markerIndex = strpos($line, AnsiUtils::CURSOR_MARKER_PREFIX);
        if (false !== $markerIndex && false !== $endIndex = strpos($line, "\x07", $markerIndex)) {
            $line = substr($line, 0, $markerIndex).substr($line, $endIndex + 1);
        }

        if (!str_contains($line, "\x1b") || AnsiUtils::containsImage($line)) {
            return $line;
        }

        return str_contains($line, "\x1b]8;") ? $line.AnsiUtils::SEGMENT_RESET : $line."\x1b[0m";
    }

    /**
     * Replace tabs outside escape sequences with the spaces the layout counted for them.
     *
     * A terminal moves a tab to its next tab stop instead, which can push the rest of the line past the right edge and make the terminal wrap it.
     */
    private static function expandTabs(string $line): string
    {
        $spaces = str_repeat(' ', AnsiUtils::TAB_WIDTH);
        if (!str_contains($line, "\x1b")) {
            return str_replace("\t", $spaces, $line);
        }

        $result = '';
        $length = \strlen($line);
        for ($i = 0; $i < $length;) {
            if ("\x1b" === $line[$i] && null !== $code = AnsiUtils::extractAnsiCode($line, $i)) {
                $result .= $code['code'];
                $i += $code['length'];
                continue;
            }

            $text = strcspn($line, "\x1b", $i + 1) + 1;
            $result .= str_replace("\t", $spaces, substr($line, $i, $text));
            $i += $text;
        }

        return $result;
    }

    /**
     * Position the hardware cursor, set its shape and color, and manage visibility.
     *
     * @param array{row: int, col: int, shape: int, color: ?string}|null $cursorPos
     */
    private function positionHardwareCursor(?array $cursorPos, int $totalLines): void
    {
        if (null === $cursorPos || $totalLines <= 0) {
            $this->terminal->hideCursor();

            return;
        }

        $targetRow = max(0, min($cursorPos['row'], $totalLines - 1));
        $targetCol = max(0, $cursorPos['col']);

        $rowDelta = $targetRow - $this->hardwareCursorRow;
        $buffer = '';

        if ($rowDelta > 0) {
            $buffer .= "\x1b[{$rowDelta}B";
        } elseif ($rowDelta < 0) {
            $buffer .= "\x1b[".(-$rowDelta).'A';
        }

        // Move to absolute column (1-indexed)
        $buffer .= "\x1b[".($targetCol + 1).'G';

        // Set cursor shape via DECSCUSR (Set Cursor Style)
        $buffer .= "\x1b[".$cursorPos['shape'].' q';

        if ($cursorPos['color'] !== $this->cursorColor) {
            $this->cursorColor = $cursorPos['color'];
            $buffer .= null !== $this->cursorColor ? "\x1b]12;".$this->cursorColor."\x07" : self::RESET_CURSOR_COLOR;
        }

        $this->terminal->write($buffer);

        $this->hardwareCursorRow = $targetRow;

        if ($this->showHardwareCursor) {
            $this->terminal->showCursor();
        } else {
            $this->terminal->hideCursor();
        }
    }
}
