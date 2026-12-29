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

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\TextWrapper;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\CursorShape;
use Symfony\Component\Tui\Style\Style;

/**
 * Renders editor content lines with cursor and word-wrap.
 *
 * This is a stateless helper: all state (document content, cursor position,
 * scroll offset) is passed in from the EditorWidget.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @internal
 */
final class EditorRenderer
{
    /**
     * Render the full editor output: borders + content lines + padding.
     *
     * @param string[]                                                                                                $lines              Document lines
     * @param array{scroll_offset: int, scroll_row: int, visible_line_count: int, lines_above: int, lines_below: int} $viewport           Viewport parameters
     * @param int                                                                                                     $cursorLine         Current cursor line
     * @param int                                                                                                     $cursorCol          Current cursor column
     * @param int                                                                                                     $columns            Terminal columns
     * @param int                                                                                                     $maxDisplayRows     Maximum display rows
     * @param bool                                                                                                    $verticallyExpanded Whether to fill all rows
     * @param bool                                                                                                    $focused            Whether the editor has focus
     * @param CursorShape                                                                                             $cursorShape        Cursor shape
     * @param Style                                                                                                   $frameStyle         Style for borders
     * @param Color|null                                                                                              $cursorColor        Cursor color, or null for the one of the terminal
     * @param int|null                                                                                                $scrollLeft         Columns scrolled past on the left, each line on one row; null to wrap the lines
     * @param bool                                                                                                    $framed             Whether to draw the borders
     *
     * @return string[]
     */
    public function render(array $lines, array $viewport, int $cursorLine, int $cursorCol, int $columns, int $maxDisplayRows, bool $verticallyExpanded, bool $focused, CursorShape $cursorShape, Style $frameStyle, ?Color $cursorColor = null, ?int $scrollLeft = null, bool $framed = true): array
    {
        $result = [];

        // Top border (with scroll indicator if scrolled down)
        if ($framed) {
            $result[] = $this->renderFrameRow($viewport['lines_above'], '↑', $columns, $frameStyle);
        }

        // Render visible lines
        $contentRows = [];
        for ($i = 0; $i < $viewport['visible_line_count']; ++$i) {
            $lineIndex = $viewport['scroll_offset'] + $i;
            $line = $lines[$lineIndex] ?? '';
            $isCursorLine = $lineIndex === $cursorLine;

            foreach ($this->renderLine($line, $isCursorLine, $cursorCol, $columns, $cursorShape, $cursorColor, $focused, $scrollLeft) as $renderedLine) {
                $contentRows[] = $renderedLine;
            }
        }

        // The first and the last lines can be shown in part
        $contentRows = \array_slice($contentRows, $viewport['scroll_row'], $maxDisplayRows);

        $displayRowsRendered = \count($contentRows);
        foreach ($contentRows as $contentRow) {
            $result[] = $contentRow;
        }

        // In fill mode, pad with empty rows to fill the allocated space
        if ($verticallyExpanded && $displayRowsRendered < $maxDisplayRows) {
            $emptyLine = str_repeat(' ', $columns);
            for ($i = $displayRowsRendered; $i < $maxDisplayRows; ++$i) {
                $result[] = $emptyLine;
            }
        }

        // Bottom border (with scroll indicator if more content below)
        if ($framed) {
            $result[] = $this->renderFrameRow($viewport['lines_below'], '↓', $columns, $frameStyle);
        }

        return $result;
    }

    /**
     * Render one frame row, carrying the count of lines hidden in that
     * direction when there are any.
     */
    private function renderFrameRow(int $hiddenLines, string $arrow, int $columns, Style $frameStyle): string
    {
        if ($hiddenLines < 1) {
            return $frameStyle->apply(str_repeat('─', max(0, $columns)));
        }

        // The indicator has a width of its own, and a pane can be narrower
        // than that. Padding it out to the frame is only half the job: what
        // does not fit has to come off, or the row runs past the box and the
        // Renderer rejects it.
        $indicator = \sprintf('─── %s %d more ', $arrow, $hiddenLines);
        $indicatorWidth = AnsiUtils::visibleWidth($indicator);

        if ($indicatorWidth > $columns) {
            return $frameStyle->apply(AnsiUtils::truncateToWidth($indicator, $columns, ''));
        }

        return $frameStyle->apply($indicator.str_repeat('─', $columns - $indicatorWidth));
    }

    /**
     * Render a logical line, possibly wrapped into multiple display lines.
     *
     * @return string[] The display lines (one or more if wrapped)
     */
    private function renderLine(string $line, bool $isCursorLine, int $cursorCol, int $columns, CursorShape $cursorShape, ?Color $cursorColor, bool $focused, ?int $scrollLeft): array
    {
        $chunks = null === $scrollLeft ? TextWrapper::wrapLineIntoChunks($line, $columns) : [self::sliceLine($line, $scrollLeft, $columns)];

        $result = [];
        $chunkCount = \count($chunks);

        foreach ($chunks as $i => $chunk) {
            $chunkText = $chunk['text'];
            $displayLine = rtrim($chunkText);
            $isLastChunk = $i === $chunkCount - 1;

            // Determine if the cursor is in this chunk
            $hasCursor = false;
            $cursorPosInChunk = 0;

            if ($isCursorLine) {
                if ($isLastChunk) {
                    // Scrolling sideways follows the cursor, which can be inside a character cut on the left
                    if ($cursorCol >= $chunk['start_index'] || null !== $scrollLeft) {
                        $hasCursor = true;
                        $cursorPosInChunk = max(0, $cursorCol - $chunk['start_index']);
                    }
                } elseif ($cursorCol >= $chunk['start_index'] && $cursorCol < $chunk['end_index']) {
                    $hasCursor = true;
                    $cursorPosInChunk = $cursorCol - $chunk['start_index'];
                }
            }

            if ($hasCursor) {
                $displayLine = $this->renderCursorInChunk($chunkText, $cursorPosInChunk, $columns, $cursorShape, $cursorColor, $focused);
            }

            // A grapheme cannot be split, so a chunk still overflows when one
            // character is wider than the whole box (a CJK glyph in a
            // one-column pane, a joined emoji in four). The Renderer rejects
            // an over-wide line, so cut what does not fit.
            $visibleWidth = AnsiUtils::visibleWidth($displayLine);
            if ($visibleWidth > $columns) {
                $displayLine = AnsiUtils::truncateToWidth($displayLine, $columns, '');
                $visibleWidth = AnsiUtils::visibleWidth($displayLine);
            }

            // Pad to width
            $padding = max(0, $columns - $visibleWidth);

            $result[] = $displayLine.str_repeat(' ', $padding);
        }

        return $result;
    }

    /**
     * Get the columns in view of a line scrolled sideways, as a chunk.
     *
     * A wide character cut on the left leaves spaces, counted in the start index for byte offsets in the line to match.
     *
     * @return array{text: string, start_index: int, end_index: int}
     */
    private static function sliceLine(string $line, int $scrollLeft, int $columns): array
    {
        if (!preg_match('/[^\x20-\x7E]/', $line)) {
            $start = min($scrollLeft, \strlen($line));
            $text = substr($line, $start, $columns);

            return ['text' => $text, 'start_index' => $start, 'end_index' => $start + \strlen($text)];
        }

        $text = '';
        $start = null;
        $byte = 0;
        $column = 0;
        foreach (grapheme_str_split($line) ?: [] as $grapheme) {
            $width = AnsiUtils::visibleWidth($grapheme);
            if ($column + $width > $scrollLeft + $columns) {
                break;
            }
            if ($column >= $scrollLeft) {
                $start ??= $byte - \strlen($text);
                $text .= $grapheme;
            } elseif ($column + $width > $scrollLeft) {
                $text = str_repeat(' ', $column + $width - $scrollLeft);
            }
            $column += $width;
            $byte += \strlen($grapheme);
        }

        return ['text' => $text, 'start_index' => $start ?? $byte - \strlen($text), 'end_index' => $byte];
    }

    /**
     * Render a chunk of text with the cursor marker inserted at the given byte position.
     */
    private function renderCursorInChunk(string $chunkText, int $cursorPosInChunk, int $columns, CursorShape $cursorShape, ?Color $cursorColor, bool $focused): string
    {
        $atCursor = '';
        $afterCursor = '';
        $beforeCursor = '';
        $cursorCharIndex = 0;

        $isAscii = 0 <= $cursorPosInChunk && !preg_match('/[^\x20-\x7E]/', $chunkText);

        if (!$isAscii && false !== $graphemes = grapheme_str_split($chunkText)) {
            $bytePos = 0;
            $found = false;
            foreach ($graphemes as $index => $grapheme) {
                $graphemeBytes = \strlen($grapheme);
                if ($cursorPosInChunk < $bytePos) {
                    $cursorCharIndex = $index;
                    $found = true;
                    break;
                }
                if ($cursorPosInChunk < $bytePos + $graphemeBytes) {
                    $cursorCharIndex = $index;
                    $found = true;
                    break;
                }
                $bytePos += $graphemeBytes;
            }
            if (!$found || !isset($graphemes[$cursorCharIndex])) {
                $cursorCharIndex = \count($graphemes);
            }

            $beforeCursor = implode('', \array_slice($graphemes, 0, $cursorCharIndex));
            if (isset($graphemes[$cursorCharIndex])) {
                $atCursor = $graphemes[$cursorCharIndex];
                $afterCursor = implode('', \array_slice($graphemes, $cursorCharIndex + 1));
            }
        } else {
            $beforeCursor = substr($chunkText, 0, $cursorPosInChunk);
            $afterCursor = $cursorPosInChunk < \strlen($chunkText) ? substr($chunkText, $cursorPosInChunk + 1) : '';
            $atCursor = $chunkText[$cursorPosInChunk] ?? '';
        }

        $marker = $focused ? AnsiUtils::cursorMarker($cursorShape, $cursorColor) : '';

        if ('' !== $afterCursor || '' !== $atCursor) {
            // Cursor is on a character
            return $beforeCursor.$marker.$atCursor.$afterCursor;
        }

        // Cursor is at the end of the line
        if ($columns > ($isAscii ? \strlen($beforeCursor) : AnsiUtils::visibleWidth($beforeCursor))) {
            // Room for cursor after the text
            return $beforeCursor.$marker.' ';
        }

        // Full width, place cursor on the last grapheme that takes a column
        if ($isAscii && '' !== $beforeCursor) {
            return substr($beforeCursor, 0, -1).$marker.substr($beforeCursor, -1);
        }

        if ($graphemesFallback = grapheme_str_split($beforeCursor)) {
            $lastGraphemes = '';
            do {
                $lastGraphemes = array_pop($graphemesFallback).$lastGraphemes;
            } while ($graphemesFallback && 0 === AnsiUtils::visibleWidth($lastGraphemes));

            return implode('', $graphemesFallback).$marker.$lastGraphemes;
        }

        return $beforeCursor;
    }
}
