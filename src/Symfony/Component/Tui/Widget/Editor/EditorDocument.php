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
use Symfony\Component\Tui\Widget\Util\KillRing;
use Symfony\Component\Tui\Widget\Util\Line;
use Symfony\Component\Tui\Widget\Util\StringUtils;

/**
 * Multi-line text buffer with cursor, undo/redo, and kill ring.
 *
 * Pure model: no rendering, no terminal I/O, no scroll/viewport logic.
 * The EditorWidget orchestrates input → document → viewport → render.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @internal
 */
final class EditorDocument
{
    private const int MAX_UNDO_BYTES = 32 * 1024 * 1024;

    /** @var string[] */
    private array $lines = [''];
    private int $cursorLine = 0;
    private int $cursorCol = 0;

    private KillRing $killRing;

    /** @var array{int, int}|null The column on screen that moves by rows aim at, and the width it was measured for; any other move or edit resets it */
    private ?array $rowMove = null;

    // Undo/Redo
    /** @var array<int, array{lines: string[], cursor_line: int, cursor_col: int}> */
    private array $undoStack = [];
    /** @var array<int, array{lines: string[], cursor_line: int, cursor_col: int}> */
    private array $redoStack = [];
    private int $undoStackBytes = 0;

    // Character jump mode
    private ?string $jumpMode = null; // 'forward' or 'backward'

    // Paste handling
    private int $pasteCount = 0;
    /** @var array<array{marker: string, content: string}> */
    private array $pasteMarkers = [];

    private ?int $maxLength = null;

    public function __construct(?KillRing $killRing = null)
    {
        $this->killRing = $killRing ?? new KillRing();
    }

    // --- Accessors ---

    /**
     * @return string[]
     */
    public function getLines(): array
    {
        return $this->lines;
    }

    public function getCursorLine(): int
    {
        return $this->cursorLine;
    }

    public function getCursorCol(): int
    {
        return $this->cursorCol;
    }

    public function setCursorLine(int $line): void
    {
        $this->rowMove = null;
        $this->cursorLine = $line;
    }

    public function setCursorCol(int $col): void
    {
        $this->rowMove = null;
        $this->cursorCol = $this->columnOnCurrentLine($col);
    }

    public function getKillRing(): KillRing
    {
        return $this->killRing;
    }

    /**
     * Get paste markers for large pastes.
     *
     * @return array<array{marker: string, content: string}>
     */
    public function getPasteMarkers(): array
    {
        return $this->pasteMarkers;
    }

    public function getText(): string
    {
        return $this->expandPasteMarkers(implode("\n", $this->lines));
    }

    public function getMaxLength(): ?int
    {
        return $this->maxLength;
    }

    /**
     * Limits the number of characters (grapheme clusters) that insertions can bring the text to, see getText().
     */
    public function setMaxLength(?int $maxLength): void
    {
        $this->maxLength = $maxLength;
    }

    // --- Character Jump Mode ---

    public function getJumpMode(): ?string
    {
        return $this->jumpMode;
    }

    public function setJumpMode(?string $mode): void
    {
        $this->jumpMode = $mode;
    }

    // --- Text Mutation ---

    public function setText(string $text): bool
    {
        $this->rowMove = null;
        $text = StringUtils::sanitizeUtf8($text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = StringUtils::stripControlBytes($text);
        $lines = '' === $text ? [''] : explode("\n", $text);
        $needsReset = $lines !== $this->lines || 0 !== $this->cursorLine || 0 !== $this->cursorCol;

        $this->lines = $lines;
        $this->cursorLine = 0;
        $this->cursorCol = 0;
        $this->undoStack = [];
        $this->undoStackBytes = 0;
        $this->redoStack = [];
        $this->killRing->resetAll();
        $this->pasteMarkers = [];
        $this->pasteCount = 0;

        return $needsReset;
    }

    public function insertText(string $text): bool
    {
        $text = $this->fit(StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($text)));
        if ('' === $text) {
            return false;
        }

        $this->rowMove = null;
        $this->pushUndoSnapshot();
        $this->killRing->resetAction();

        $this->insertTextAtCursor($text);

        return true;
    }

    public function insertNewLine(): bool
    {
        if ('' === $this->fit("\n")) {
            return false;
        }

        $this->rowMove = null;
        $this->pushUndoSnapshot();
        $this->killRing->resetAction();

        $currentLine = $this->lines[$this->cursorLine];
        $beforeCursor = substr($currentLine, 0, $this->cursorCol);
        $afterCursor = substr($currentLine, $this->cursorCol);

        $this->lines[$this->cursorLine] = $beforeCursor;
        array_splice($this->lines, $this->cursorLine + 1, 0, [$afterCursor]);

        ++$this->cursorLine;
        $this->cursorCol = 0;

        return true;
    }

    public function deleteCharBackward(): bool
    {
        $this->rowMove = null;
        if (0 === $this->cursorCol && 0 === $this->cursorLine) {
            return false;
        }

        $this->pushUndoSnapshot();
        $this->killRing->resetAction();

        if ($this->cursorCol > 0) {
            $line = $this->currentLine();
            $line->moveCursorLeft();
            $this->deleteUpTo($this->columnOutsidePasteMarkers($line->getCursor()));
        } elseif ($this->cursorLine > 0) {
            // Merge with previous line
            $currentLine = $this->lines[$this->cursorLine];
            $prevLine = $this->lines[$this->cursorLine - 1];

            $this->cursorCol = \strlen($prevLine);
            $this->lines[$this->cursorLine - 1] = $prevLine.$currentLine;

            array_splice($this->lines, $this->cursorLine, 1);
            --$this->cursorLine;
        }

        return true;
    }

    public function deleteCharForward(): bool
    {
        $this->rowMove = null;
        $currentLine = $this->lines[$this->cursorLine];

        if ($this->cursorCol >= \strlen($currentLine) && $this->cursorLine >= \count($this->lines) - 1) {
            return false;
        }

        $this->pushUndoSnapshot();
        $this->killRing->resetAction();

        if ($this->cursorCol < \strlen($currentLine)) {
            $line = $this->currentLine();
            $line->moveCursorRight();
            $this->deleteUpTo($this->columnOutsidePasteMarkers($line->getCursor()));
        } elseif ($this->cursorLine < \count($this->lines) - 1) {
            // Merge with next line
            $nextLine = $this->lines[$this->cursorLine + 1];
            $this->lines[$this->cursorLine] = $currentLine.$nextLine;
            array_splice($this->lines, $this->cursorLine + 1, 1);
        }

        return true;
    }

    public function deleteLine(): bool
    {
        $this->rowMove = null;
        if (1 === \count($this->lines) && '' === $this->lines[0]) {
            return false;
        }

        $this->pushUndoSnapshot();
        $this->killRing->resetAction();

        if (\count($this->lines) > 1) {
            array_splice($this->lines, $this->cursorLine, 1);
            if ($this->cursorLine >= \count($this->lines)) {
                --$this->cursorLine;
            }
        } else {
            $this->lines = [''];
        }

        $this->cursorCol = $this->columnOnCurrentLine($this->cursorCol);

        return true;
    }

    public function deleteToLineEnd(): bool
    {
        $this->rowMove = null;
        $line = $this->currentLine();
        if ('' === $deletedText = $line->deleteToEnd()) {
            return false;
        }

        $this->pushUndoSnapshot();
        $this->killRing->add($this->expandPasteMarkers($deletedText), false);
        $this->applyLine($line);

        return true;
    }

    public function deleteToLineStart(): bool
    {
        $this->rowMove = null;
        $line = $this->currentLine();
        if ('' === $deletedText = $line->deleteToStart()) {
            return false;
        }

        $this->pushUndoSnapshot();
        $this->killRing->add($this->expandPasteMarkers($deletedText), true);
        $this->applyLine($line);

        return true;
    }

    public function deleteWordBackward(): bool
    {
        $this->rowMove = null;
        if (0 === $this->cursorCol) {
            return $this->deleteCharBackward();
        }

        $this->pushUndoSnapshot();

        $line = $this->currentLine();
        $line->moveWordBackward();
        $deletedText = $this->deleteUpTo($this->columnOutsidePasteMarkers($line->getCursor()));
        $this->killRing->add($this->expandPasteMarkers($deletedText), true);

        return true;
    }

    public function deleteWordForward(): bool
    {
        $this->rowMove = null;
        $currentLine = $this->lines[$this->cursorLine];

        if ($this->cursorCol >= \strlen($currentLine)) {
            return $this->deleteCharForward();
        }

        $this->pushUndoSnapshot();

        $line = $this->currentLine();
        $line->moveWordForward();
        $deletedText = $this->deleteUpTo($this->columnOutsidePasteMarkers($line->getCursor()));
        $this->killRing->add($this->expandPasteMarkers($deletedText), false);

        return true;
    }

    // --- Cursor Navigation ---

    public function moveToLineStart(): bool
    {
        $this->killRing->resetAction();
        $this->rowMove = null;
        if (0 !== $this->cursorCol) {
            $this->cursorCol = 0;

            return true;
        }

        return false;
    }

    public function moveToLineEnd(): bool
    {
        $this->killRing->resetAction();
        $this->rowMove = null;
        if ($this->cursorCol !== $lineLength = \strlen($this->lines[$this->cursorLine])) {
            $this->cursorCol = $lineLength;

            return true;
        }

        return false;
    }

    public function moveCursorUp(int $columns = \PHP_INT_MAX): bool
    {
        return $this->moveCursorByRows(-1, $columns);
    }

    public function moveCursorDown(int $columns = \PHP_INT_MAX): bool
    {
        return $this->moveCursorByRows(1, $columns);
    }

    /**
     * Move the cursor to the start or the end of its line, from the first or the last row, and keep the column that moves by rows aim at.
     */
    public function moveToLineEdgeByRows(bool $end): bool
    {
        if ($this->cursorCol === $col = $end ? \strlen($this->lines[$this->cursorLine]) : 0) {
            return false;
        }
        $this->cursorCol = $col;

        return true;
    }

    /**
     * Move the cursor over the rows that the lines take once wrapped, and keep its column on screen, also over shorter rows.
     *
     * @param int $rows    Number of rows, negative to move up
     * @param int $columns Width the lines are wrapped to
     */
    public function moveCursorByRows(int $rows, int $columns): bool
    {
        $this->killRing->resetAction();
        $line = $this->cursorLine;
        $chunks = TextWrapper::wrapLineIntoChunks($this->lines[$line], $columns);
        $row = 0;
        while (isset($chunks[$row + 1]) && $this->cursorCol >= $chunks[$row]['end_index']) {
            ++$row;
        }
        if ($columns !== ($this->rowMove[1] ?? null)) {
            $this->rowMove = [AnsiUtils::visibleWidth(substr($chunks[$row]['text'], 0, $this->cursorCol - $chunks[$row]['start_index'])), $columns];
        }
        // The row of the cursor can be shorter than this column: go back to it on the next row that reaches it
        $column = $this->rowMove[0];

        $startRow = $row;
        $row += $rows;
        while ($row < 0 && $line > 0) {
            $chunks = TextWrapper::wrapLineIntoChunks($this->lines[--$line], $columns);
            $row += \count($chunks);
        }
        while ($row >= \count($chunks) && $line < \count($this->lines) - 1) {
            $row -= \count($chunks);
            $chunks = TextWrapper::wrapLineIntoChunks($this->lines[++$line], $columns);
        }
        $row = max(0, min($row, \count($chunks) - 1));

        if ($line === $this->cursorLine && $row === $startRow) {
            return false;
        }

        ['text' => $text, 'start_index' => $start] = $chunks[$row];
        $col = $start;
        $graphemes = grapheme_str_split($text) ?: [];
        if (isset($chunks[$row + 1])) {
            // The end of a row that wraps is the start of the next one
            array_pop($graphemes);
        }
        foreach ($graphemes as $grapheme) {
            if (0 > $column -= AnsiUtils::visibleWidth($grapheme)) {
                break;
            }
            $col += \strlen($grapheme);
        }

        if (null !== $range = $this->pasteMarkerRange($this->lines[$line], $col)) {
            // Going down, a marker that starts on a row above is already passed
            $col = $range[$rows > 0 && $range[0] < $start ? 1 : 0];
        }

        $this->cursorLine = $line;
        $this->cursorCol = $col;

        return true;
    }

    public function moveCursorLeft(): bool
    {
        $this->killRing->resetAction();
        $this->rowMove = null;
        $line = $this->currentLine();
        if ($line->moveCursorLeft()) {
            $this->cursorCol = $this->columnOutsidePasteMarkers($line->getCursor());

            return true;
        }

        if ($this->cursorLine > 0) {
            --$this->cursorLine;
            $this->cursorCol = \strlen($this->lines[$this->cursorLine]);

            return true;
        }

        return false;
    }

    public function moveCursorRight(): bool
    {
        $this->killRing->resetAction();
        $this->rowMove = null;
        $line = $this->currentLine();
        if ($line->moveCursorRight()) {
            $this->cursorCol = $this->columnOutsidePasteMarkers($line->getCursor());

            return true;
        }

        if ($this->cursorLine < \count($this->lines) - 1) {
            ++$this->cursorLine;
            $this->cursorCol = 0;

            return true;
        }

        return false;
    }

    public function moveWordBackwards(): bool
    {
        $this->rowMove = null;
        $this->killRing->resetAction();
        $oldLine = $this->cursorLine;
        $oldCol = $this->cursorCol;

        if (0 === $this->cursorCol) {
            if ($this->cursorLine > 0) {
                --$this->cursorLine;
                $this->cursorCol = \strlen($this->lines[$this->cursorLine]);
            }

            return $this->cursorLine !== $oldLine || $this->cursorCol !== $oldCol;
        }

        $line = $this->currentLine();
        $line->moveWordBackward();
        $this->cursorCol = $this->columnOutsidePasteMarkers($line->getCursor());

        return $this->cursorLine !== $oldLine || $this->cursorCol !== $oldCol;
    }

    public function moveWordForwards(): bool
    {
        $this->rowMove = null;
        $this->killRing->resetAction();
        $oldLine = $this->cursorLine;
        $oldCol = $this->cursorCol;

        if ($this->cursorCol >= \strlen($this->lines[$this->cursorLine])) {
            if ($this->cursorLine < \count($this->lines) - 1) {
                ++$this->cursorLine;
                $this->cursorCol = 0;
            }

            return $this->cursorLine !== $oldLine || $this->cursorCol !== $oldCol;
        }

        $line = $this->currentLine();
        $line->moveWordForward();
        $this->cursorCol = $this->columnOutsidePasteMarkers($line->getCursor());

        return $this->cursorLine !== $oldLine || $this->cursorCol !== $oldCol;
    }

    /**
     * Jump to the first occurrence of a character in the specified direction.
     * Multi-line search. Case-sensitive. Skips the current cursor position.
     */
    public function jumpToChar(string $char, string $direction): bool
    {
        $this->rowMove = null;
        $this->killRing->resetAction();
        $isForward = 'forward' === $direction;
        $lineCount = \count($this->lines);

        $end = $isForward ? $lineCount : -1;
        $step = $isForward ? 1 : -1;

        for ($lineIdx = $this->cursorLine; $lineIdx !== $end; $lineIdx += $step) {
            $line = $this->lines[$lineIdx];
            $isCurrentLine = $lineIdx === $this->cursorLine;

            if ($isCurrentLine) {
                if ($isForward) {
                    $nextByteOffset = $this->cursorCol;
                    grapheme_extract($line, 1, \GRAPHEME_EXTR_COUNT, $nextByteOffset, $nextByteOffset);
                    $idx = strpos($line, $char, $nextByteOffset);
                } else {
                    $haystack = 0 === $this->cursorCol ? false : substr($line, 0, $this->cursorCol);
                    $idx = false !== $haystack ? strrpos($haystack, $char) : false;
                }
            } else {
                $idx = $isForward ? strpos($line, $char) : strrpos($line, $char);
            }

            // The text of a paste marker is not part of the document
            while (false !== $idx && null !== $range = $this->pasteMarkerRange($line, $idx)) {
                $idx = $isForward ? strpos($line, $char, $range[1]) : strrpos(substr($line, 0, $range[0]), $char);
            }

            if (false !== $idx) {
                $this->cursorLine = $lineIdx;
                $this->cursorCol = $idx;

                return true;
            }
        }

        return false;
    }

    // --- Undo/Redo ---

    public function undo(): bool
    {
        $this->rowMove = null;
        if (!$this->undoStack) {
            return false;
        }

        $this->redoStack[] = $this->createSnapshot();

        $snapshot = array_pop($this->undoStack);
        $this->undoStackBytes -= self::snapshotBytes($snapshot);
        $this->restoreSnapshot($snapshot);
        $this->killRing->resetAll();

        return true;
    }

    public function redo(): bool
    {
        $this->rowMove = null;
        if (!$this->redoStack) {
            return false;
        }

        $snapshot = $this->createSnapshot();
        $this->undoStack[] = $snapshot;
        $this->undoStackBytes += self::snapshotBytes($snapshot);

        $snapshot = array_pop($this->redoStack);
        $this->restoreSnapshot($snapshot);
        $this->killRing->resetAll();

        return true;
    }

    // --- Kill Ring ---

    public function yank(): bool
    {
        $this->rowMove = null;
        if ('' === $text = $this->fit($this->killRing->peek() ?? '')) {
            return false;
        }

        $this->pushUndoSnapshot();

        $startLine = $this->cursorLine;
        $startCol = $this->cursorCol;

        $this->insertTextAtCursor($text);

        $this->killRing->recordYank([
            'start_line' => $startLine,
            'start_col' => $startCol,
            'end_line' => $this->cursorLine,
            'end_col' => $this->cursorCol,
        ]);

        return true;
    }

    public function yankPop(): bool
    {
        $this->rowMove = null;
        if (!$this->killRing->canYankPop()) {
            return false;
        }

        $this->pushUndoSnapshot();
        $lines = $this->lines;
        $this->deleteYankedText();

        $text = $this->killRing->rotate();
        if (null === $text) {
            return false;
        }

        $startLine = $this->cursorLine;
        $startCol = $this->cursorCol;

        $this->insertTextAtCursor($this->fit($text));

        $this->killRing->recordYank([
            'start_line' => $startLine,
            'start_col' => $startCol,
            'end_line' => $this->cursorLine,
            'end_col' => $this->cursorCol,
        ]);

        if (null !== $this->maxLength && $lines === $this->lines) {
            // Both texts were cut to the same characters: there is nothing to undo
            $this->undoStackBytes -= self::snapshotBytes(array_pop($this->undoStack));

            return false;
        }

        return true;
    }

    // --- Paste Handling ---

    /**
     * Handle pasted content.
     *
     * Large pastes (>10 lines) create a marker for efficient display.
     */
    public function handlePaste(string $content): bool
    {
        $this->rowMove = null;
        $content = str_replace(["\r\n", "\r"], "\n", StringUtils::decodeCtrlLetterKeys(StringUtils::sanitizeUtf8($content)));
        $content = $this->fit(StringUtils::stripControlBytes($content));

        if ('' === $content) {
            return false;
        }

        $lines = explode("\n", $content);

        // For large pastes, create a marker
        if (\count($lines) > 10) {
            ++$this->pasteCount;
            $id = bin2hex(random_bytes(8));
            $marker = \sprintf('[paste #%d +%d lines <%s>]', $this->pasteCount, \count($lines), $id);
            $this->pasteMarkers[] = ['marker' => $marker, 'content' => $content];
            $content = $marker;
        }

        // One paste is one edit: take a single snapshot and insert the whole
        // content in one go, so a later undo takes all of it back at once.
        $this->pushUndoSnapshot();
        $this->killRing->resetAction();

        $this->insertTextAtCursor($content);

        return true;
    }

    // --- Internal ---

    /**
     * Cuts a text to insert at the cursor to what the maximum length leaves room for.
     */
    private function fit(string $text): string
    {
        if (null === $this->maxLength || '' === $text) {
            return $text;
        }

        $line = $this->lines[$this->cursorLine];
        $before = implode("\n", [...\array_slice($this->lines, 0, $this->cursorLine), substr($line, 0, $this->cursorCol)]);
        $after = implode("\n", [substr($line, $this->cursorCol), ...\array_slice($this->lines, $this->cursorLine + 1)]);

        // A paste marker counts for its content, also when the text brings a copy of it
        return StringUtils::cutToLength($this->expandPasteMarkers($text), $this->expandPasteMarkers($before), $this->expandPasteMarkers($after), $this->maxLength);
    }

    private function insertTextAtCursor(string $text): void
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $text);

        if (1 === \count($lines)) {
            $currentLine = $this->lines[$this->cursorLine];
            $this->lines[$this->cursorLine] = substr($currentLine, 0, $this->cursorCol)
                .$text
                .substr($currentLine, $this->cursorCol);
            $this->cursorCol += \strlen($text);

            return;
        }

        $currentLine = $this->lines[$this->cursorLine];
        $before = substr($currentLine, 0, $this->cursorCol);
        $after = substr($currentLine, $this->cursorCol);

        $last = \count($lines) - 1;
        $cursorCol = \strlen($lines[$last]);
        $lines[0] = $before.$lines[0];
        $lines[$last] .= $after;
        array_splice($this->lines, $this->cursorLine, 1, $lines);

        $this->cursorLine += $last;
        $this->cursorCol = $cursorCol;
    }

    /**
     * Bring a byte offset onto the current line, and onto a character
     * boundary within it.
     *
     * The cursor is a byte offset into one line, so carrying it to another
     * line means clamping it to that line's length -- and a length is not a
     * boundary. Landing between the bytes of a character leaves the next
     * insert or delete free to cut it in half, which takes the whole document
     * out of UTF-8.
     */
    private function columnOnCurrentLine(int $col): int
    {
        $line = $this->lines[$this->cursorLine] ?? '';

        if ($col <= 0) {
            return 0;
        }

        if ($col >= $length = \strlen($line)) {
            return $length;
        }

        $offset = 0;
        foreach (grapheme_str_split($line) ?: [] as $grapheme) {
            if ($offset + \strlen($grapheme) > $col) {
                break;
            }
            $offset += \strlen($grapheme);
        }

        return $this->pasteMarkerRange($line, $offset)[0] ?? $offset;
    }

    /**
     * Keep a move from the cursor to the given column, on the current line, from ending inside a paste marker.
     *
     * The marker stands for the pasted content only as long as it is whole. The move goes over it when it starts next to it
     * or when only whitespace lies in between, and stops at its nearest edge otherwise.
     */
    private function columnOutsidePasteMarkers(int $col): int
    {
        $line = $this->lines[$this->cursorLine];
        if (null === $range = $this->pasteMarkerRange($line, $col)) {
            return $col;
        }

        [$start, $end] = $range;

        if ($col < $this->cursorCol) {
            return preg_match('/\S/u', substr($line, $end, $this->cursorCol - $end)) ? $end : $start;
        }

        return preg_match('/\S/u', substr($line, $this->cursorCol, $start - $this->cursorCol)) ? $start : $end;
    }

    /**
     * @return array{int, int}|null The start and end offsets of the paste marker that has the given offset strictly inside it
     */
    private function pasteMarkerRange(string $line, int $offset): ?array
    {
        foreach ($this->pasteMarkers as ['marker' => $marker]) {
            $length = \strlen($marker);
            $start = strpos($line, $marker, min(\strlen($line), max(0, $offset - $length + 1)));

            if (false !== $start && $start < $offset) {
                return [$start, $start + $length];
            }
        }

        return null;
    }

    /**
     * Delete the text between the cursor and the given column of the current line, and return it.
     */
    private function deleteUpTo(int $col): string
    {
        $line = $this->lines[$this->cursorLine];
        $start = min($this->cursorCol, $col);
        $end = max($this->cursorCol, $col);

        $this->lines[$this->cursorLine] = substr($line, 0, $start).substr($line, $end);
        $this->cursorCol = $start;

        return substr($line, $start, $end - $start);
    }

    private function currentLine(): Line
    {
        return new Line($this->lines[$this->cursorLine], $this->cursorCol);
    }

    private function applyLine(Line $line): void
    {
        $this->lines[$this->cursorLine] = $line->getText();
        $this->cursorCol = $line->getCursor();
    }

    private function pushUndoSnapshot(): void
    {
        $snapshot = $this->createSnapshot();
        $this->undoStack[] = $snapshot;
        $this->undoStackBytes += self::snapshotBytes($snapshot);

        if (\count($this->undoStack) > 100) {
            $this->undoStackBytes -= self::snapshotBytes(array_shift($this->undoStack));
        }

        while ($this->undoStackBytes > self::MAX_UNDO_BYTES && \count($this->undoStack) > 1) {
            $this->undoStackBytes -= self::snapshotBytes(array_shift($this->undoStack));
        }

        $this->redoStack = [];
    }

    /**
     * @param array{lines: string[], cursor_line: int, cursor_col: int} $snapshot
     */
    private static function snapshotBytes(array $snapshot): int
    {
        $bytes = 0;
        foreach ($snapshot['lines'] as $line) {
            $bytes += \strlen($line);
        }

        return $bytes;
    }

    /**
     * @return array{lines: string[], cursor_line: int, cursor_col: int}
     */
    private function createSnapshot(): array
    {
        return [
            'lines' => $this->lines,
            'cursor_line' => $this->cursorLine,
            'cursor_col' => $this->cursorCol,
        ];
    }

    /**
     * @param array{lines: string[], cursor_line: int, cursor_col: int} $snapshot
     */
    private function restoreSnapshot(array $snapshot): void
    {
        $this->lines = $snapshot['lines'];
        $this->cursorLine = $snapshot['cursor_line'];
        $this->cursorCol = $snapshot['cursor_col'];
    }

    private function deleteYankedText(): void
    {
        if (null === $range = $this->killRing->getLastYankRange()) {
            return;
        }

        $startLine = $range['start_line'];
        $startCol = $range['start_col'];
        $endLine = $range['end_line'];
        $endCol = $range['end_col'];

        if ($startLine === $endLine) {
            $line = $this->lines[$startLine];
            $this->lines[$startLine] = substr($line, 0, $startCol)
                .substr($line, $endCol);
        } else {
            $startText = substr($this->lines[$startLine], 0, $startCol);
            $endText = substr($this->lines[$endLine], $endCol);
            $this->lines[$startLine] = $startText.$endText;

            $removeCount = $endLine - $startLine;
            array_splice($this->lines, $startLine + 1, $removeCount);
        }

        $this->cursorLine = $startLine;
        $this->cursorCol = $startCol;
    }

    private function expandPasteMarkers(string $text): string
    {
        if (!$this->pasteMarkers) {
            return $text;
        }

        $replacements = [];
        foreach ($this->pasteMarkers as $pasteMarker) {
            $replacements[$pasteMarker['marker']] = $pasteMarker['content'];
        }

        return strtr($text, $replacements);
    }
}
