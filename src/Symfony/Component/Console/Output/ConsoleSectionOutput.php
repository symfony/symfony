<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Output;

use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Terminal;

/**
 * @author Pierre du Plessis <pdples@gmail.com>
 * @author Gabriel Ostrolucký <gabriel.ostrolucky@gmail.com>
 */
class ConsoleSectionOutput extends StreamOutput
{
    private array $content = [];
    private int $lines = 0;
    /** @var int[] the number of rows that each line of the content takes in the terminal */
    private array $heights = [];
    private array $sections;
    private Terminal $terminal;
    private int $maxHeight = 0;

    /**
     * @param resource               $stream
     * @param ConsoleSectionOutput[] $sections
     */
    public function __construct($stream, array &$sections, int $verbosity, bool $decorated, OutputFormatterInterface $formatter)
    {
        parent::__construct($stream, $verbosity, $decorated, $formatter);
        array_unshift($sections, $this);
        $this->sections = &$sections;
        $this->terminal = new Terminal();
    }

    /**
     * Defines a maximum number of lines for this section.
     *
     * When more lines are added, the section will automatically scroll to the
     * end (i.e. remove the first lines to comply with the max height).
     */
    public function setMaxHeight(int $maxHeight): void
    {
        // when changing max height, clear output of current section and redraw again with the new height
        $visibleHeight = $this->getVisibleLines()[1];
        $this->maxHeight = $maxHeight;
        $existingContent = $this->popStreamContentUntilCurrentSection($visibleHeight);

        $visibleContent = $this->getVisibleContent();
        parent::doWrite($visibleContent, '' !== $visibleContent && !str_ends_with($visibleContent, \PHP_EOL));
        parent::doWrite($existingContent, false);
    }

    /**
     * Clears previous output for this section.
     *
     * @param int $lines Number of lines to clear. If null, then the entire output of this section is cleared
     */
    public function clear(?int $lines = null): void
    {
        if (!$this->content || !$this->isDecorated() || (null !== $lines && $lines <= 0)) {
            return;
        }

        $visibleHeight = $this->getVisibleLines()[1];

        if ($lines) {
            array_splice($this->content, -$lines);
            foreach (array_splice($this->heights, -$lines) as $height) {
                $lines += $height - 1;
            }
        } else {
            $lines = $this->lines;
            $this->content = [];
            $this->heights = [];
        }

        $previousLines = $this->lines;

        // callers may ask to clear more lines than this section tracks (e.g. ProgressBar
        // counts "\n"-separated lines while addContent() splits on PHP_EOL), so keep the
        // counter from going negative, which would break the max-height bookkeeping
        $this->lines = max(0, $this->lines - $lines);

        if ($this->maxHeight && $previousLines > $this->maxHeight) {
            // the section was scrolled: redraw it to show the lines that are visible again
            $erasedContent = $this->popStreamContentUntilCurrentSection($visibleHeight);
            parent::doWrite($this->getVisibleContent(), false);
            parent::doWrite($erasedContent, false);

            return;
        }

        parent::doWrite($this->popStreamContentUntilCurrentSection($this->maxHeight ? min($this->maxHeight, $lines) : $lines), false);
    }

    /**
     * Overwrites the previous output with a new message.
     */
    public function overwrite(string|iterable $message): void
    {
        if (!$this->content || !$this->isDecorated()) {
            $this->writeln($message);

            return;
        }

        // Replace own content and write everything in a single cursor-up + erase
        // pass, to avoid the flicker (and the line-eating artifacts on some
        // terminals) caused by calling clear() then writeln() back-to-back.
        $visibleHeight = $this->getVisibleLines()[1];
        $this->content = [];
        $this->heights = [];
        $this->lines = 0;

        if (!is_iterable($message)) {
            $message = [$message];
        }

        foreach ($message as $line) {
            $this->addContent($this->getFormatter()->format($line) ?? '', true);
        }

        $erasedContent = $this->popStreamContentUntilCurrentSection($visibleHeight);

        parent::doWrite($this->getVisibleContent(), false);
        parent::doWrite($erasedContent, false);
    }

    public function getContent(): string
    {
        return implode('', $this->content);
    }

    public function getVisibleContent(): string
    {
        return implode('', $this->getVisibleLines()[0]);
    }

    /**
     * @internal
     */
    public function addContent(string $input, bool $newline = true): int
    {
        $width = $this->terminal->getWidth();
        $lines = explode(\PHP_EOL, $input);
        $linesAdded = 0;
        $count = \count($lines) - 1;
        foreach ($lines as $i => $lineContent) {
            // re-add the line break (that has been removed in the above `explode()` for
            // - every line that is not the last line
            // - if $newline is required, also add it to the last line
            if ($i < $count || $newline) {
                $lineContent .= \PHP_EOL;
            }

            // skip line if there is no text (or newline for that matter)
            if ('' === $lineContent) {
                continue;
            }

            // For the first line, check if the previous line (last entry of `$this->content`)
            // needs to be continued (i.e. does not end with a line break).
            if (0 === $i
                && (false !== $lastLine = end($this->content))
                && !str_ends_with($lastLine, \PHP_EOL)
            ) {
                // deduct the line count of the previous line
                $this->lines -= array_pop($this->heights);
                // concatenate previous and new line
                $lineContent = $lastLine.$lineContent;
                // replace last entry of `$this->content` with the new expanded line
                $this->content[array_key_last($this->content)] = $lineContent;
            } else {
                // otherwise just add the new content
                $this->content[] = $lineContent;
            }

            $linesAdded += $this->heights[] = $this->getDisplayHeight($lineContent, $width);
        }

        $this->lines += $linesAdded;

        return $linesAdded;
    }

    /**
     * @internal
     */
    public function addNewLineOfInputSubmit(): void
    {
        $this->content[] = \PHP_EOL;
        $this->heights[] = 1;
        ++$this->lines;
    }

    protected function doWrite(string $message, bool $newline): void
    {
        // Simulate newline behavior for consistent output formatting, avoiding extra logic
        if (!$newline && str_ends_with($message, \PHP_EOL)) {
            $message = substr($message, 0, -\strlen(\PHP_EOL));
            $newline = true;
        }

        if (!$this->isDecorated()) {
            parent::doWrite($message, $newline);

            return;
        }

        if ('' === $message && !$newline) {
            return;
        }

        // Check if the previous line (last entry of `$this->content`) needs to be continued
        // (i.e. does not end with a line break). In which case, it needs to be erased first.
        $deleteLastLine = ($lastLine = end($this->content) ?: '') && !str_ends_with($lastLine, \PHP_EOL);
        $linesToClear = $deleteLastLine ? end($this->heights) : 0;
        $visibleHeight = $this->getVisibleLines()[1];

        $this->addContent($message, $newline);

        if ($this->maxHeight > 0 && $this->lines > $this->maxHeight) {
            // on overflow, clear the lines displayed so far and redraw the section (to remove the first lines)
            $erasedContent = $this->popStreamContentUntilCurrentSection($visibleHeight);
            $visibleContent = $this->getVisibleContent();
            parent::doWrite($visibleContent, !str_ends_with($visibleContent, \PHP_EOL));
            parent::doWrite($erasedContent, false);

            return;
        }

        $erasedContent = $this->popStreamContentUntilCurrentSection($linesToClear);

        // if the last line was removed, re-print its content together with the new content.
        // otherwise, just print the new content.
        parent::doWrite($deleteLastLine ? $lastLine.$message : $message, true);
        parent::doWrite($erasedContent, false);
    }

    /**
     * Returns the last lines that fit in the max height, and the number of rows they take in the terminal.
     *
     * @return array{string[], int}
     */
    private function getVisibleLines(): array
    {
        if (!$this->maxHeight || $this->lines <= $this->maxHeight) {
            return [$this->content, $this->lines];
        }

        // the last line is always visible, even when it is higher than the section
        $first = \count($this->content) - 1;
        $height = $this->heights[$first];
        while ($height < $this->maxHeight && $height + $this->heights[$first - 1] <= $this->maxHeight) {
            $height += $this->heights[--$first];
        }

        return [\array_slice($this->content, $first), $height];
    }

    /**
     * At initial stage, cursor is at the end of stream output. This method makes cursor crawl upwards until it hits
     * current section. Then it erases content it crawled through. Optionally, it erases part of current section too.
     */
    private function popStreamContentUntilCurrentSection(int $numberOfLinesToClearFromCurrentSection = 0): string
    {
        $numberOfLinesToClear = $numberOfLinesToClearFromCurrentSection;
        $erasedContent = [];

        foreach ($this->sections as $section) {
            if ($section === $this) {
                break;
            }

            $numberOfLinesToClear += $section->getVisibleLines()[1];
            if ('' !== $sectionContent = $section->getVisibleContent()) {
                if (!str_ends_with($sectionContent, \PHP_EOL)) {
                    $sectionContent .= \PHP_EOL;
                }
                $erasedContent[] = $sectionContent;
            }
        }

        if ($numberOfLinesToClear > 0) {
            // move cursor up n lines
            parent::doWrite(\sprintf("\x1b[%dA", $numberOfLinesToClear), false);
            // erase to end of screen
            parent::doWrite("\x1b[0J", false);
        }

        return implode('', array_reverse($erasedContent));
    }

    /**
     * Returns the number of rows that a line takes in a terminal.
     *
     * @internal
     */
    public static function getDisplayHeight(string $line, int $width): int
    {
        if ($width <= 0) {
            return 1;
        }

        // the line break must not count as a column, or a line as wide as the terminal would count as two
        if (str_ends_with($line, \PHP_EOL)) {
            $line = substr($line, 0, -\strlen(\PHP_EOL));
        }

        // formatting the line again would remove literal tags, so only the ANSI sequences are removed
        $line = preg_replace(['/\e\[[^m]*m/', '/\e]8;[^;]*;[^\e]*\e\\\\/'], '', $line);
        $lineWidth = Helper::width(str_replace("\t", '        ', $line));

        if ($lineWidth <= $width || !preg_match('/[\t\x80-\xFF]/', $line) || !preg_match('//u', $line)) {
            return (int) ceil($lineWidth / $width) ?: 1;
        }

        // a wide character that does not fit at the end of a row is moved to the next one
        $rows = 1;
        $column = 0;
        $offset = 0;
        $widths = [];
        while (false !== $char = grapheme_extract($line, 1, \GRAPHEME_EXTR_COUNT, $offset, $offset)) {
            if ("\t" === $char) {
                // a tab moves the cursor to the next multiple of 8 columns, but never past the last column
                $column = min($column - $column % 8 + 8, $width - 1);
                continue;
            }

            $charWidth = $widths[$char] ??= Helper::width($char);
            if ($column + $charWidth > $width) {
                ++$rows;
                $column = 0;
            }
            $column += $charWidth;
        }

        return $rows;
    }
}
