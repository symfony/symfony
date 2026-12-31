<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Widget;

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\CancelEvent;
use Symfony\Component\Tui\Event\ChangeEvent;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\CursorShape;
use Symfony\Component\Tui\Widget\Util\Line;
use Symfony\Component\Tui\Widget\Util\StringUtils;

/**
 * Single-line text input with horizontal scrolling.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class InputWidget extends AbstractWidget implements FocusableInterface
{
    use BracketedPasteTrait;
    use FocusableTrait;
    use KeybindingsTrait;

    private const int MAX_UNDO_BYTES = 32 * 1024 * 1024;

    private Line $line;
    /** @var list<Line> */
    private array $undoStack = [];
    /** @var list<Line> */
    private array $redoStack = [];
    private string $prompt = '> ';
    private bool $submitted = false;
    private string $placeholder = '';
    private bool $readOnly = false;
    private bool $masked = false;
    private ?int $maxLength = null;
    /** @var list<string> */
    private array $suggestions = [];

    public function __construct(
        ?Keybindings $keybindings = null,
    ) {
        if (null !== $keybindings) {
            $this->setKeybindings($keybindings);
        }
        $this->line = new Line();
    }

    /**
     * @param callable(SubmitEvent): void $callback
     *
     * @return $this
     */
    public function onSubmit(callable $callback): static
    {
        return $this->on(SubmitEvent::class, $callback);
    }

    /**
     * @param callable(CancelEvent): void $callback
     *
     * @return $this
     */
    public function onCancel(callable $callback): static
    {
        return $this->on(CancelEvent::class, $callback);
    }

    /**
     * @param callable(ChangeEvent): void $callback
     *
     * @return $this
     */
    public function onChange(callable $callback): static
    {
        return $this->on(ChangeEvent::class, $callback);
    }

    public function getValue(): string
    {
        return $this->line->getText();
    }

    /**
     * Check if the input was submitted (Enter pressed) vs cancelled (Escape pressed).
     */
    public function wasSubmitted(): bool
    {
        return $this->submitted;
    }

    /**
     * Sets the prompt text rendered before the input field.
     *
     * The prompt is stored verbatim and rendered as-is. See {@see TextWidget}
     * for the raw-passthrough contract: sanitize untrusted input upstream via
     * {@see StringUtils::stripControlBytes()}.
     *
     * @return $this
     */
    public function setPrompt(string $prompt): static
    {
        if ($this->prompt !== $prompt) {
            $this->prompt = $prompt;
            $this->invalidate();
        }

        return $this;
    }

    public function getPrompt(): string
    {
        return $this->prompt;
    }

    /**
     * Sets the hint drawn while the value is empty, styled by the "placeholder" element.
     *
     * @return $this
     */
    public function setPlaceholder(string $placeholder): static
    {
        $placeholder = StringUtils::singleLine($placeholder);
        if ($this->placeholder !== $placeholder) {
            $this->placeholder = $placeholder;
            $this->invalidate();
        }

        return $this;
    }

    public function getPlaceholder(): string
    {
        return $this->placeholder;
    }

    /**
     * A read-only input keeps the focus and its cursor, and ignores edits and pastes, undo and redo included.
     *
     * @return $this
     */
    public function setReadOnly(bool $readOnly = true): static
    {
        if ($this->readOnly !== $readOnly) {
            $this->readOnly = $readOnly;
            $this->invalidate();
        }

        return $this;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /**
     * Limits the number of characters (grapheme clusters) that typing and pasting can bring the value to.
     *
     * A value given to setValue() is not limited, nor one brought back by undo or redo.
     *
     * @param int|null $maxLength null for no limit
     *
     * @return $this
     */
    public function setMaxLength(?int $maxLength): static
    {
        $maxLength = null !== $maxLength ? max(0, $maxLength) : null;
        if ($this->maxLength !== $maxLength) {
            $this->maxLength = $maxLength;
            $this->invalidate();
        }

        return $this;
    }

    public function getMaxLength(): ?int
    {
        return $this->maxLength;
    }

    /**
     * A masked input draws a bullet for each character of its value, like a password prompt.
     *
     * Word movements and deletions go to the start or the end of the value, as stopping at its words would reveal them.
     * getValue() and the events still give the value itself.
     *
     * @return $this
     */
    public function setMasked(bool $masked = true): static
    {
        if ($this->masked !== $masked) {
            $this->masked = $masked;
            $this->invalidate();
        }

        return $this;
    }

    public function isMasked(): bool
    {
        return $this->masked;
    }

    /**
     * Sets the values to suggest while the user types.
     *
     * The rest of the first suggestion that starts with the value, ignoring case, is drawn after the cursor, styled by
     * the "suggestion" element. Tab, or Right at the end of the value, replaces the value with that suggestion.
     *
     * Suggestions longer than the maximum length are skipped; a masked or read-only input suggests nothing.
     *
     * @param list<string> $suggestions
     *
     * @return $this
     */
    public function setSuggestions(array $suggestions): static
    {
        $suggestions = array_map(StringUtils::singleLine(...), array_values($suggestions));
        if ($this->suggestions !== $suggestions) {
            $this->suggestions = $suggestions;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getSuggestions(): array
    {
        return $this->suggestions;
    }

    /**
     * Returns what the current suggestion adds to the value, or null when there is none.
     */
    public function getCompletion(): ?string
    {
        return null !== ($suggestion = $this->findSuggestion()) ? mb_substr($suggestion, mb_strlen($this->line->getText())) : null;
    }

    /**
     * @return $this
     */
    public function setValue(string $value): static
    {
        $value = StringUtils::stripControlBytes(str_replace(["\r\n", "\r", "\n"], '', StringUtils::sanitizeUtf8($value)));
        // When setting a new value, move cursor to the end of the string
        $newCursor = \strlen($value);
        $this->undoStack = [];
        $this->redoStack = [];
        if ($this->line->getText() !== $value || $this->line->getCursor() !== $newCursor) {
            $this->line->setText($value);
            $this->line->setCursor($newCursor);
            $this->invalidate();
        }

        return $this;
    }

    public function setFocused(bool $focused): static
    {
        if ($this->focused !== $focused) {
            $this->focused = $focused;
            $this->invalidate();
            $this->getContext()?->requestRender();
        }

        return $this;
    }

    public function handleInput(string $data): void
    {
        if (null !== $this->onInput && ($this->onInput)($data)) {
            return;
        }

        $before = clone $this->line;

        try {
            // Handle bracketed paste mode
            if (null !== ($pastedText = $this->processBracketedPaste($data)) && !$this->readOnly) {
                $this->handlePaste($pastedText);
                $before = clone $this->line;
            }

            // Nothing left to route once the paste bytes are peeled off; an
            // empty chunk is not a keystroke and not text to insert.
            if ('' === $data) {
                return;
            }

            $kb = $this->getKeybindings();

            // Cancel
            if ($kb->matches($data, 'select_cancel')) {
                $this->submitted = false;
                $this->dispatch(new CancelEvent($this));

                return;
            }

            // Submit
            if ($kb->matches($data, 'submit') || "\n" === $data) {
                $this->submitted = true;
                $this->dispatch(new SubmitEvent($this, $this->line->getText()));

                return;
            }

            // Undo/Redo
            if ($kb->matches($data, 'undo')) {
                if (!$this->readOnly && $this->undoStack) {
                    $this->redoStack[] = $this->line;
                    $this->line = array_pop($this->undoStack);
                    $this->notifyChange();
                }

                return;
            }

            if ($kb->matches($data, 'redo')) {
                if (!$this->readOnly && $this->redoStack) {
                    $this->undoStack[] = $this->line;
                    $this->line = array_pop($this->redoStack);
                    $this->notifyChange();
                }

                return;
            }

            // Deletion (line-level, then word-level, then char-level)
            if ($kb->matches($data, 'delete_to_line_start')) {
                if (!$this->readOnly && '' !== $this->line->deleteToStart()) {
                    $this->notifyEdit($before);
                }

                return;
            }

            if ($kb->matches($data, 'delete_to_line_end')) {
                if (!$this->readOnly && '' !== $this->line->deleteToEnd()) {
                    $this->notifyEdit($before);
                }

                return;
            }

            if ($kb->matches($data, 'delete_word_backward')) {
                if (!$this->readOnly && '' !== ($this->masked ? $this->line->deleteToStart() : $this->line->deleteWordBackward())) {
                    $this->notifyEdit($before);
                }

                return;
            }

            if ($kb->matches($data, 'delete_char_backward')) {
                if (!$this->readOnly && $this->line->deleteCharBackward()) {
                    $this->notifyEdit($before);
                }

                return;
            }

            if ($kb->matches($data, 'delete_char_forward')) {
                if (!$this->readOnly && $this->line->deleteCharForward()) {
                    $this->notifyEdit($before);
                }

                return;
            }

            // Suggestion
            if (($kb->matches($data, 'accept_suggestion') || $kb->matches($data, 'cursor_right')) && $this->line->getCursor() === \strlen($before->getText()) && null !== $suggestion = $this->findSuggestion()) {
                $this->line->setText($suggestion);
                $this->line->moveCursorToEnd();
                $this->notifyEdit($before);

                return;
            }

            // Cursor movement
            if ($kb->matches($data, 'cursor_left')) {
                $this->line->moveCursorLeft();

                return;
            }

            if ($kb->matches($data, 'cursor_right')) {
                $this->line->moveCursorRight();

                return;
            }

            if ($kb->matches($data, 'cursor_line_start')) {
                $this->line->moveCursorToStart();

                return;
            }

            if ($kb->matches($data, 'cursor_line_end')) {
                $this->line->moveCursorToEnd();

                return;
            }

            if ($kb->matches($data, 'cursor_word_left')) {
                $this->masked ? $this->line->moveCursorToStart() : $this->line->moveWordBackward();

                return;
            }

            if ($kb->matches($data, 'cursor_word_right')) {
                $this->masked ? $this->line->moveCursorToEnd() : $this->line->moveWordForward();

                return;
            }

            // Regular character input
            $data = $kb->getParser()->decodePrintable($data) ?? $data;
            if (!$this->readOnly && !StringUtils::hasControlChars($data)) {
                $data = $this->fit(StringUtils::sanitizeUtf8($data));
                if ('' === $data) {
                    return;
                }

                $this->line->insert($data);
                $this->notifyEdit($before);
            }
        } finally {
            if ($this->line->getText() === $before->getText() && $this->line->getCursor() !== $before->getCursor()) {
                $this->invalidate();
            }
        }
    }

    /**
     * @return string[]
     */
    public function render(RenderContext $context): array
    {
        $columns = $context->getColumns();
        $prompt = $this->prompt;
        $availableColumns = $columns - AnsiUtils::visibleWidth($prompt);

        if ($availableColumns <= 0) {
            return [AnsiUtils::truncateToWidth($prompt, $columns, '', true)];
        }

        $value = $this->line->getText();
        $cursor = $this->line->getCursor();
        $cursorStyle = $this->resolveElement('cursor');
        $marker = $this->isFocused() ? AnsiUtils::cursorMarker($cursorStyle->getCursorShape() ?? CursorShape::Block, $cursorStyle->getColor()) : '';

        if ('' === $value && '' !== $this->placeholder) {
            // The cursor is on the first character of the placeholder
            $placeholder = AnsiUtils::truncateToWidth($this->placeholder, $availableColumns, '');

            return [$prompt.$marker.$this->applyElement('placeholder', $placeholder).str_repeat(' ', $availableColumns - AnsiUtils::visibleWidth($placeholder))];
        }

        // A suggestion can only be taken with the focus and the cursor at the end
        $completion = $this->isFocused() && $cursor === \strlen($value) ? $this->getCompletion() : null;

        // Each printable ASCII byte occupies exactly one column.
        if (!$this->masked && null === $completion && !preg_match('/[^\x20-\x7E]/', $value)) {
            $length = \strlen($value);
            $atEnd = $cursor === $length;
            $scrollColumns = $availableColumns - (int) $atEnd;
            $halfColumns = intdiv($scrollColumns, 2);
            $start = 0;
            if ($length >= $availableColumns && $cursor >= $halfColumns) {
                $start = $cursor > $length - $halfColumns ? $length - $scrollColumns : $cursor - $halfColumns;
            }

            $visible = substr($value, $start, $scrollColumns);
            $offset = $cursor - $start;
            $text = substr($visible, 0, $offset).$marker.($visible[$offset] ?? ' ').substr($visible, $offset + 1);
            $padding = str_repeat(' ', max(0, $availableColumns - \strlen($visible) - (int) !isset($visible[$offset])));

            return [$prompt.$text.$padding];
        }

        // Split into graphemes for width-aware scrolling
        $graphemes = grapheme_str_split($value) ?: [];

        // Find cursor grapheme index from byte offset
        $cursorGraphemeIndex = \count($graphemes);
        $bytePos = 0;
        foreach ($graphemes as $i => $g) {
            if ($cursor < $bytePos + \strlen($g)) {
                $cursorGraphemeIndex = $i;
                break;
            }
            $bytePos += \strlen($g);
        }

        if ($this->masked) {
            $graphemes = array_fill(0, \count($graphemes), '•');
            $value = implode('', $graphemes);
            $bytePos = $cursorGraphemeIndex * \strlen('•');
        }

        $totalWidth = AnsiUtils::visibleWidth($value);

        if ($totalWidth < $availableColumns) {
            $visibleGraphemes = $graphemes;
            $cursorVisibleIndex = $cursorGraphemeIndex;
        } else {
            // Horizontal scrolling in grapheme/display-width space
            $atEnd = $cursorGraphemeIndex === \count($graphemes);
            $scrollColumns = $atEnd ? $availableColumns - 1 : $availableColumns;
            $halfColumns = (int) floor($scrollColumns / 2);

            // Reuse the full width when the prefix covers the entire value.
            $widthBeforeCursor = $bytePos === \strlen($value) ? $totalWidth : AnsiUtils::visibleWidth(substr($value, 0, $bytePos));

            if ($widthBeforeCursor < $halfColumns) {
                // Cursor near start, take graphemes from the beginning that fit
                $visibleGraphemes = self::takeGraphemesByWidth($graphemes, 0, $scrollColumns);
                $cursorVisibleIndex = $cursorGraphemeIndex;
            } elseif ($widthBeforeCursor > $totalWidth - $halfColumns) {
                // Cursor near end, take graphemes from the end that fit
                $visibleGraphemes = self::takeGraphemesFromEndByWidth($graphemes, $scrollColumns);
                $startIndex = \count($graphemes) - \count($visibleGraphemes);
                $cursorVisibleIndex = $cursorGraphemeIndex - $startIndex;
            } else {
                // Cursor in middle, center around cursor
                [$visibleGraphemes, $startIndex] = self::takeGraphemesCenteredByWidth($graphemes, $cursorGraphemeIndex, $scrollColumns);
                $cursorVisibleIndex = $cursorGraphemeIndex - $startIndex;
            }
        }

        // Build before/at/after cursor from visible graphemes
        $beforeCursor = implode('', \array_slice($visibleGraphemes, 0, $cursorVisibleIndex));
        $atCursor = $visibleGraphemes[$cursorVisibleIndex] ?? ' ';
        $afterCursor = implode('', \array_slice($visibleGraphemes, $cursorVisibleIndex + 1));

        if (null !== $completion) {
            $completion = AnsiUtils::truncateToWidth($completion, $availableColumns - AnsiUtils::visibleWidth($beforeCursor), '');
            $textWithCursor = $beforeCursor.$marker.$this->applyElement('suggestion', $completion);
        } else {
            $textWithCursor = $beforeCursor.$marker.$atCursor.$afterCursor;
        }

        // Pad to width
        $visualLength = AnsiUtils::visibleWidth($textWithCursor);
        $padding = str_repeat(' ', max(0, $availableColumns - $visualLength));

        $line = $prompt.$textWithCursor.$padding;

        return [$line];
    }

    /**
     * @return array<string, string[]>
     */
    protected static function getDefaultKeybindings(): array
    {
        return [
            'cursor_left' => [Key::LEFT, 'ctrl+b'],
            'cursor_right' => [Key::RIGHT, 'ctrl+f'],
            'cursor_word_left' => ['alt+left', 'ctrl+left', 'alt+b'],
            'cursor_word_right' => ['alt+right', 'ctrl+right', 'alt+f'],
            'cursor_line_start' => [Key::HOME, 'ctrl+a'],
            'cursor_line_end' => [Key::END, 'ctrl+e'],
            'delete_char_backward' => [Key::BACKSPACE, 'shift+backspace'],
            'delete_char_forward' => [Key::DELETE, 'ctrl+d', 'shift+delete'],
            'delete_word_backward' => ['ctrl+w', 'alt+backspace'],
            'delete_to_line_start' => ['ctrl+u'],
            'delete_to_line_end' => ['ctrl+k'],
            'undo' => ['ctrl+-'],
            'redo' => ['ctrl+shift+z'],
            'accept_suggestion' => [Key::TAB],
            'submit' => [Key::ENTER],
            'select_cancel' => [Key::ESCAPE, 'ctrl+c'],
        ];
    }

    /**
     * Take graphemes from $startIndex forward that fit within $maxWidth display columns.
     *
     * @param string[] $graphemes
     *
     * @return string[]
     */
    private static function takeGraphemesByWidth(array $graphemes, int $startIndex, int $maxWidth): array
    {
        $result = [];
        $width = 0;
        for ($i = $startIndex; $i < \count($graphemes); ++$i) {
            $gw = AnsiUtils::visibleWidth($graphemes[$i]);
            if ($width + $gw > $maxWidth) {
                break;
            }
            $result[] = $graphemes[$i];
            $width += $gw;
        }

        return $result;
    }

    /**
     * Take graphemes from the end that fit within $maxWidth display columns.
     *
     * @param string[] $graphemes
     *
     * @return string[]
     */
    private static function takeGraphemesFromEndByWidth(array $graphemes, int $maxWidth): array
    {
        $result = [];
        $width = 0;
        for ($i = \count($graphemes) - 1; $i >= 0; --$i) {
            $gw = AnsiUtils::visibleWidth($graphemes[$i]);
            if ($width + $gw > $maxWidth) {
                break;
            }
            array_unshift($result, $graphemes[$i]);
            $width += $gw;
        }

        return $result;
    }

    /**
     * Take graphemes centered around $centerIndex that fit within $maxWidth display columns.
     *
     * @param string[] $graphemes
     *
     * @return array{string[], int} The visible graphemes and the start index in the original array
     */
    private static function takeGraphemesCenteredByWidth(array $graphemes, int $centerIndex, int $maxWidth): array
    {
        $halfWidth = (int) floor($maxWidth / 2);

        // Expand left from center until we reach halfWidth
        $startIndex = $centerIndex;
        $leftWidth = 0;
        while ($startIndex > 0) {
            $gw = AnsiUtils::visibleWidth($graphemes[$startIndex - 1]);
            if ($leftWidth + $gw > $halfWidth) {
                break;
            }
            --$startIndex;
            $leftWidth += $gw;
        }

        // Take graphemes from startIndex that fit within maxWidth
        return [self::takeGraphemesByWidth($graphemes, $startIndex, $maxWidth), $startIndex];
    }

    private function handlePaste(string $text): void
    {
        // Pasted bytes are untrusted: a paste can carry escape sequences that
        // would be replayed verbatim to the terminal on the next render.
        $cleanText = StringUtils::decodeCtrlLetterKeys(StringUtils::sanitizeUtf8($text));
        // Clean pasted text - remove newlines
        $cleanText = str_replace(["\r\n", "\r", "\n"], '', $cleanText);
        $cleanText = $this->fit(StringUtils::stripControlBytes($cleanText));

        if ('' === $cleanText) {
            return;
        }

        $before = clone $this->line;
        $this->line->insert($cleanText);
        $this->notifyEdit($before);
    }

    /**
     * Returns the first suggestion that extends the value, ignoring case.
     */
    private function findSuggestion(): ?string
    {
        $value = $this->line->getText();
        if (!$this->suggestions || '' === $value || $this->masked || $this->readOnly) {
            return null;
        }

        $prefix = mb_convert_case($value, \MB_CASE_FOLD_SIMPLE);
        $prefixLength = mb_strlen($value);
        $length = (int) grapheme_strlen($value);

        foreach ($this->suggestions as $suggestion) {
            if (!str_starts_with(mb_convert_case($suggestion, \MB_CASE_FOLD_SIMPLE), $prefix) || $prefixLength === mb_strlen($suggestion)) {
                continue;
            }

            // An accent that combines with the last character makes it another one
            if (mb_substr($suggestion, $prefixLength) !== grapheme_substr($suggestion, $length)) {
                continue;
            }

            if (null === $this->maxLength || grapheme_strlen($suggestion) <= $this->maxLength) {
                return $suggestion;
            }
        }

        return null;
    }

    /**
     * Cuts a text to insert at the cursor to what the maximum length leaves room for.
     */
    private function fit(string $text): string
    {
        if (null === $this->maxLength) {
            return $text;
        }

        $value = $this->line->getText();
        $cursor = $this->line->getCursor();

        return StringUtils::cutToLength($text, substr($value, 0, $cursor), substr($value, $cursor), $this->maxLength);
    }

    private function notifyEdit(Line $before): void
    {
        $this->undoStack[] = $before;
        $this->redoStack = [];

        $bytes = array_sum(array_map(static fn (Line $line) => \strlen($line->getText()), $this->undoStack));
        while (\count($this->undoStack) > 100 || ($bytes > self::MAX_UNDO_BYTES && \count($this->undoStack) > 1)) {
            $bytes -= \strlen(array_shift($this->undoStack)->getText());
        }

        $this->notifyChange();
    }

    private function notifyChange(): void
    {
        $this->invalidate();
        $this->dispatch(new ChangeEvent($this, $this->line->getText()));
    }
}
